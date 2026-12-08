<?php

namespace App\Livewire\Devices;

use App\Enums\DevicePlatform;
use App\Models\Device;
use App\Models\DeviceDesktopClient;
use App\Models\DeviceProviderLink;
use App\Models\User;
use App\Services\DeviceManagement\Desktop\DeviceClientReleaseService;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use App\Services\DeviceManagement\Desktop\DeviceSoftwareService;
use App\Services\DeviceManagement\Desktop\DeviceSupportAgentService;
use App\Services\DeviceManagement\DeviceManagementSettings;
use App\Services\DeviceManagement\DeviceProviderLinkService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class DeviceDesktopClients extends Component
{
    use WithFileUploads;

    /** Installer der RailTime-App (nur Superadmin). */
    public $releaseFile = null;

    public string $releaseVersion = '';

    /** Fernwartungs-Agent des eigenen MeshCentral (nur Superadmin). */
    public $supportAgentFile = null;

    public string $supportAgentServer = '';

    public bool $supportAgentConfirmed = false;

    public string $devicePublicId = '';

    #[Locked]
    public ?string $clientPublicId = null;

    #[Locked]
    public ?string $pairingToken = null;

    #[Locked]
    public ?string $pairingExpiresAt = null;

    public bool $endpointConfirmed = false;

    public bool $revokeConfirmed = false;

    public array $policy = [];

    public string $packageId = '';

    public string $packageVersion = '';

    public string $notificationTitle = '';

    public string $notificationBody = '';

    public string $justification = '';

    #[Locked]
    public string $notice = '';

    public function mount(): void
    {
        $this->actor();
        $this->policy = app(DeviceDesktopService::class)->defaults();
    }

    public function selectClient(string $publicId): void
    {
        $this->actor();
        $client = DeviceDesktopClient::query()->where('public_id', $publicId)->firstOrFail();
        $this->reset('pairingToken', 'pairingExpiresAt', 'revokeConfirmed', 'notice');
        $this->clientPublicId = $client->public_id;
        // Ältere gespeicherte Richtlinien kennen neuere Schalter noch nicht.
        $defaults = app(DeviceDesktopService::class)->defaults();
        $this->policy = array_replace($defaults, array_intersect_key($client->policy ?? [], $defaults));
        $this->resetValidation();
    }

    public function issuePairing(DeviceDesktopService $clients): void
    {
        $actor = $this->actor();
        $this->validate(['devicePublicId' => ['required', 'uuid'], 'endpointConfirmed' => ['accepted']]);
        $device = Device::query()->where('public_id', $this->devicePublicId)->firstOrFail();
        $issued = $clients->issue($device, $actor, $this->endpointConfirmed);
        $this->clientPublicId = $issued['client']->public_id;
        $this->policy = $clients->defaults();
        $this->pairingToken = $issued['enrollment_token'];
        $this->pairingExpiresAt = $issued['expires_at'];
        $this->endpointConfirmed = false;
        $this->notice = 'Einmalcode erstellt. Nur vertraulich an den zugewiesenen Mitarbeiter übergeben; niemals in Tickets oder E-Mails protokollieren.';
    }

    public function dismissPairing(): void
    {
        $this->actor();
        $this->reset('pairingToken', 'pairingExpiresAt');
    }

    public function savePolicy(DeviceDesktopService $clients): void
    {
        $clients->savePolicy($this->selected(), $this->policy, $this->actor());
        $this->notice = 'Clientrichtlinie gespeichert. Lokale Benutzer- und Betriebssystemzustimmung bleibt erforderlich.';
    }

    public function queueSoftware(DeviceDesktopService $clients): void
    {
        $clients->queueJob($this->selected(), 'install_software', [
            'package_id' => trim($this->packageId), 'version' => trim($this->packageVersion),
        ], $this->justification, $this->actor());
        $this->notice = 'Softwareauftrag vorgemerkt. Ausführung erst bei freigegebenen Aufträgen an die RailTime-App, frischem Clientabgleich und lokaler Bestätigung; maximal 30 Minuten gültig.';
    }

    public function queueNotification(DeviceDesktopService $clients): void
    {
        $clients->queueJob($this->selected(), 'notification', [
            'title' => trim($this->notificationTitle), 'body' => trim($this->notificationBody),
        ], $this->justification, $this->actor());
        $this->notice = 'Mitteilung vorgemerkt; Zustellung erst beim nächsten freigegebenen Clientabgleich. Kein Offline-Push.';
    }

    public function queueOfficeTrust(string $action, DeviceDesktopService $clients): void
    {
        $clients->queueJob($this->selected(), DeviceDesktopService::OFFICE_TRUST, ['action' => $action], $this->justification, $this->actor());
        $this->notice = $action === 'remove'
            ? 'Entfernen des Office-Vertrauens vorgemerkt. Der Mitarbeiter bestätigt es am Gerät.'
            : 'Office-Vertrauen vorgemerkt. Der Mitarbeiter bestätigt es am Gerät; danach öffnet Excel Dateien aus dem Ordner „RailTime\\Listen“ in seinem Benutzerordner ohne Makrosperre.';
    }

    public function uploadRelease(DeviceClientReleaseService $releases): void
    {
        $actor = $this->actor();
        abort_unless($releases->canManage($actor), 403);
        $this->validate(['releaseFile' => ['required', 'file', 'max:'.(int) (DeviceClientReleaseService::MAX_BYTES / 1024)], 'releaseVersion' => ['required', 'string', 'max:40']], [
            'releaseFile.required' => 'Bitte den Installer (.exe) auswählen.',
            'releaseFile.max' => 'Der Installer darf höchstens 50 MB groß sein.',
        ]);
        $release = $releases->store($this->releaseFile->getRealPath(), $this->releaseVersion, $actor);
        $this->reset('releaseFile', 'releaseVersion');
        $this->notice = 'Installer '.$release['version'].' freigegeben'.($release['signed'] ? ' (enthält eine Signatur)' : ' (ohne Signatur – Windows warnt beim Start)').'. Mitarbeiter laden ihn unter „Meine Geräte“ herunter.';
    }

    public function uploadSupportAgent(DeviceSupportAgentService $agents): void
    {
        $actor = $this->actor();
        abort_unless($agents->canManage($actor), 403);
        $this->validate([
            'supportAgentFile' => ['required', 'file', 'max:'.(int) (DeviceSupportAgentService::MAX_BYTES / 1024)],
            'supportAgentServer' => ['required', 'string', 'max:253'],
        ], [
            'supportAgentFile.required' => 'Bitte den Agenten (.exe) aus dem eigenen MeshCentral auswählen.',
            'supportAgentFile.max' => 'Der Agent darf höchstens 20 MB groß sein.',
            'supportAgentServer.required' => 'Bitte die Adresse des eigenen MeshCentral angeben.',
        ]);
        $agent = $agents->store($this->supportAgentFile->getRealPath(), $this->supportAgentServer, $this->supportAgentConfirmed, $actor);
        $this->reset('supportAgentFile', 'supportAgentConfirmed');
        $this->supportAgentServer = $agent['server'];
        $this->notice = 'Fernwartungs-Agent für '.$agent['server'].' freigegeben. Firmen-PCs mit dem Recht „Fernwartung“ richten ihn beim nächsten Abgleich ein; der Mitarbeiter bestätigt am PC.';
    }

    public function withdrawSupportAgent(DeviceSupportAgentService $agents): void
    {
        $agents->withdraw($this->actor());
        $this->notice = 'Verteilung des Fernwartungs-Agenten beendet. Die RailTime-App entfernt den Agenten, den sie selbst eingerichtet hat; Windows fragt dabei am PC nach.';
    }

    /** Übernimmt die vom PC gemeldete Kennung als Support-Verknüpfung zum eigenen MeshCentral. */
    public function linkSupportNode(DeviceProviderLinkService $links, DeviceSupportAgentService $agents): void
    {
        $actor = $this->actor();
        $client = $this->selected()->load('device');
        $report = $agents->reported($client);
        abort_unless($client->device !== null && $client->status === 'active' && ($report['node_id'] ?? null) !== null, 422);
        $links->link($client->device, 'meshcentral', DeviceProviderLink::ROLE_SUPPORT, $report['node_id'], $actor);
        $this->notice = 'Gerät mit der vom PC gemeldeten Kennung verknüpft. Bitte in MeshCentral prüfen, dass der Eintrag zu diesem PC gehört.';
    }

    public function publishUpdate(string $sha256, bool $automatic, DeviceClientReleaseService $releases): void
    {
        $release = $releases->publishDraft($sha256, $automatic, $this->actor());
        $this->notice = $automatic
            ? 'Version '.$release['version'].' für automatische Updates auf verbundenen Firmen-PCs freigegeben.'
            : 'Version '.$release['version'].' als Installer unter „Meine Geräte“ freigegeben.';
    }

    public function setAutomaticUpdates(string $sha256, bool $enabled, DeviceClientReleaseService $releases): void
    {
        $releases->setAutomaticUpdates($sha256, $enabled, $this->actor());
        $this->notice = $enabled ? 'Automatische Updates für verbundene Firmen-PCs aktiv.' : 'Automatische Updates pausiert. Der Installer bleibt verfügbar.';
    }

    public function revoke(DeviceDesktopService $clients): void
    {
        $this->validate(['revokeConfirmed' => ['accepted']]);
        $clients->revoke($this->selected(), $this->actor());
        $this->reset('pairingToken', 'pairingExpiresAt', 'revokeConfirmed');
        $this->notice = 'Clientzugang und offene Einladungen widerrufen; noch offene Aufträge abgebrochen. Bereits laufende lokale Prozesse werden dadurch nicht beendet.';
    }

    private function selected(): DeviceDesktopClient
    {
        $this->actor();

        return DeviceDesktopClient::query()->where('public_id', $this->clientPublicId)->firstOrFail();
    }

    private function actor(): User
    {
        $user = auth()->user()?->fresh();
        abort_unless($user?->isActive() && $user->email_verified_at !== null, 403);
        Gate::forUser($user)->authorize('devices.view');
        app(DeviceDesktopService::class)->assertStorageReady();

        return $user;
    }

    public function render()
    {
        $this->actor();
        $clients = DeviceDesktopClient::query()->with(['device', 'assignment.user:id,name'])->latest()->limit(200)->get();
        $selected = $this->clientPublicId ? $this->selected()->load(['device', 'assignment.user:id,name']) : null;
        $jobs = $selected ? $selected->jobs()->latest()->limit(20)->get() : collect();
        // Wie im Client-Abruf: Aufträge aus dem Programmverzeichnis sperren den Arbeitsbereich nicht.
        $softwareReady = app(DeviceSoftwareService::class)->ready();
        $setupBlocked = $selected && $selected->jobs()->where('type', 'install_software')
            ->when($softwareReady, fn ($query) => $query->where('origin', 'manual'))->where('status', '!=', 'succeeded')->exists();
        $devices = Device::query()->forPlatform(DevicePlatform::Windows)->operational()
            ->whereHas('assignments', fn ($query) => $query->active())
            ->with('activeAssignment.user:id,name')->orderBy('display_name')->limit(250)->get();
        $commandsEnabled = app(DeviceManagementSettings::class)->desktopClientCommandsEnabled(fresh: true);

        $releases = app(DeviceClientReleaseService::class);
        $release = $releases->current();
        $canManageRelease = $releases->canManage(auth()->user());
        $releaseDraft = $canManageRelease ? $releases->draft() : null;

        $agents = app(DeviceSupportAgentService::class);
        $supportAgent = $agents->current();
        $supportAgentAvailable = $supportAgent !== null && $agents->available();
        $canManageSupportAgent = $agents->canManage(auth()->user());
        $agentReport = $selected ? $agents->reported($selected) : null;
        $supportLink = $selected?->device?->providerLinkFor('meshcentral');

        return view('livewire.devices.device-desktop-clients', compact('clients', 'selected', 'jobs', 'devices', 'commandsEnabled', 'setupBlocked', 'softwareReady', 'release', 'canManageRelease', 'releaseDraft',
            'supportAgent', 'supportAgentAvailable', 'canManageSupportAgent', 'agentReport', 'supportLink'))
            ->layout('layouts.master');
    }
}
