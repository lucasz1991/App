<?php

namespace App\Services\DeviceManagement\Desktop;

use App\Models\Device;
use App\Models\DeviceDesktopClient;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceManagement\DeviceManagementSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fernwartungs-Agent des eigenen MeshCentral-Servers (MeshAgent für Windows).
 *
 * Kein fremder Dienst: Der Agent verbindet sich ausschließlich mit dem selbst betriebenen
 * MeshCentral. RailTime verteilt genau eine von einem Superadmin hochgeladene Datei, festgelegt
 * über ihre SHA-256-Prüfsumme, und nur an Firmengeräte, deren Richtlinie „Fernwartung“ erlaubt.
 * Die RailTime-App lädt die Datei vom RailTime-Server, prüft Größe und Prüfsumme, fragt den
 * Mitarbeiter und startet die Installation über die Windows-Rückfrage. Eine einzelne Sitzung
 * braucht weiterhin die Zustimmung des Mitarbeiters ({@see RemoteSupportService}).
 */
final class DeviceSupportAgentService
{
    public const CAPABILITY = 'support_agent';

    /** Richtlinienschlüssel je verbundener App. */
    public const POLICY = 'allow_remote_support';

    public const MIN_BYTES = 64 * 1024;

    public const MAX_BYTES = 20 * 1024 * 1024;

    /** Kleinbuchstaben, Ziffern, Punkt, Bindestrich; mindestens ein Punkt wird zusätzlich verlangt. */
    public const HOST_PATTERN = '/\A[a-z0-9](?:[a-z0-9.-]{2,251})[a-z0-9]\z/';

    /** Kennung, die der Agent in der Windows-Registrierung ablegt: MeshCentral-Schreibweise oder hexadezimal. */
    public const NODE_ID_PATTERN = '/\A(?:[A-Za-z0-9@$]{64}|[0-9A-Fa-f]{96})\z/';

    private const SETTING_TYPE = 'device_management';

    private const SETTING_KEY = 'support_agent';

    private const DIRECTORY = 'device-client/support-agent';

    public function __construct(private readonly DeviceManagementSettings $settings) {}

    public function canManage(?User $user): bool
    {
        return $user !== null && $user->isActive() && $user->isSuperAdmin() && $user->email_verified_at !== null
            && Gate::forUser($user)->allows('settings.manage');
    }

    /** @return array{sha256: string, size: int, server: string, path: string, uploaded_at: string, server_verified: bool}|null */
    public function current(): ?array
    {
        $value = Setting::getValueUncached(self::SETTING_TYPE, self::SETTING_KEY);
        $agent = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : null);
        if (! is_array($agent) || ! isset($agent['sha256'], $agent['size'], $agent['server'], $agent['path'])) {
            return null;
        }
        $size = (int) $agent['size'];
        if (! preg_match('/\A[a-f0-9]{64}\z/', (string) $agent['sha256'])
            || (string) $agent['path'] !== self::DIRECTORY.'/'.$agent['sha256'].'.exe'
            || ! $this->validHost((string) $agent['server'])
            || $size < self::MIN_BYTES || $size > self::MAX_BYTES) {
            return null;
        }

        return ['sha256' => (string) $agent['sha256'], 'size' => $size, 'server' => (string) $agent['server'],
            'path' => (string) $agent['path'], 'uploaded_at' => (string) ($agent['uploaded_at'] ?? ''),
            'server_verified' => ($agent['server_verified'] ?? false) === true];
    }

    /** Freigegebene Datei vorhanden und im privaten Speicher auffindbar. */
    public function available(): bool
    {
        $agent = $this->current();

        return $agent !== null && Storage::disk($this->settings->artifactDisk())->exists($agent['path']);
    }

    /**
     * Nimmt den Agenten auf, den der Superadmin im eigenen MeshCentral für die Gerätegruppe
     * heruntergeladen hat. `$server` ist die Adresse dieses MeshCentral; steht in der Datei eine
     * andere Adresse, wird sie abgelehnt.
     */
    public function store(string $sourcePath, string $server, bool $confirmedWithoutAddress, User $actor): array
    {
        abort_unless($this->canManage($actor), 403);
        $server = strtolower(trim($server));
        if (! $this->validHost($server)) {
            throw ValidationException::withMessages(['supportAgentServer' => 'Bitte die Adresse des eigenen MeshCentral angeben, z. B. support.app.rail-time.de (ohne https:// und ohne Pfad).']);
        }
        $fail = fn (string $message) => throw ValidationException::withMessages(['supportAgentFile' => $message]);
        $size = @filesize($sourcePath);
        if (! is_int($size) || $size < self::MIN_BYTES || $size > self::MAX_BYTES) {
            $fail('Die Datei ist leer oder größer als 20 MB.');
        }
        $content = (string) file_get_contents($sourcePath);
        if (strlen($content) !== $size || ! str_starts_with($content, 'MZ')) {
            $fail('Das ist kein Windows-Programm (.exe).');
        }
        $embedded = $this->embeddedServer($content);
        if ($embedded !== null && $embedded !== $server) {
            $fail('Dieser Agent verbindet sich mit „'.$embedded.'“, angegeben ist „'.$server.'“. Bitte den Agenten aus dem eigenen MeshCentral verwenden.');
        }
        if ($embedded === null && ! $confirmedWithoutAddress) {
            $fail('In der Datei steht keine lesbare Serveradresse. Bitte den Agenten im eigenen MeshCentral unter „Agent hinzufügen“ für Windows herunterladen. Stammt die Datei sicher von dort, die Bestätigung darunter ankreuzen.');
        }
        $disk = $this->settings->artifactDisk();
        if (config("filesystems.disks.{$disk}.visibility") !== 'private') {
            $fail('Der Speicher für Geräte-Dateien muss privat konfiguriert sein.');
        }
        $sha256 = hash('sha256', $content);
        $path = self::DIRECTORY.'/'.$sha256.'.exe';
        if (! Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->put($path, $content)) {
            $fail('Die Datei konnte nicht gespeichert werden.');
        }
        $agent = ['sha256' => $sha256, 'size' => $size, 'server' => $server, 'path' => $path,
            'uploaded_at' => now()->toIso8601String(), 'uploaded_by' => $actor->id, 'server_verified' => $embedded !== null];
        DB::transaction(function () use ($agent): void {
            Setting::query()->firstOrCreate(['type' => self::SETTING_TYPE, 'key' => self::SETTING_KEY]);
            Setting::query()->where('type', self::SETTING_TYPE)->where('key', self::SETTING_KEY)->lockForUpdate()->firstOrFail();
            Setting::setValue(self::SETTING_TYPE, self::SETTING_KEY, $agent);
        }, 3);
        activity('device-management')->causedBy($actor)->event('device-desktop.support-agent-released')
            ->withProperties(['sha256' => $sha256, 'server' => $server, 'server_verified' => $agent['server_verified']])
            ->log('Fernwartungs-Agent freigegeben');

        return $agent;
    }

    /** Verteilung beenden: Die Apps entfernen den Agenten, den sie selbst eingerichtet haben. */
    public function withdraw(User $actor): void
    {
        abort_unless($this->canManage($actor), 403);
        $previous = $this->current();
        Setting::setValue(self::SETTING_TYPE, self::SETTING_KEY, null);
        activity('device-management')->causedBy($actor)->event('device-desktop.support-agent-withdrawn')
            ->withProperties(['sha256' => $previous['sha256'] ?? null])->log('Verteilung des Fernwartungs-Agenten beendet');
    }

    /**
     * Was die App für dieses Gerät tun soll. Der Aufrufer fragt nur, wenn der Schalter für die
     * RailTime-App offen ist und die App die Fähigkeit meldet; sonst sagt der Server nichts und
     * die App lässt alles, wie es ist.
     *
     * @param  array<string, mixed>  $policy  wirksame Richtlinie aus dem Abgleich
     * @return array{state: 'present', sha256: string, size: int, server: string}|array{state: 'absent'}
     */
    public function plan(Device $device, array $policy): array
    {
        $agent = ($policy[self::POLICY] ?? false) === true && $device->ownership === 'corporate' ? $this->current() : null;
        if ($agent === null || ! Storage::disk($this->settings->artifactDisk())->exists($agent['path'])) {
            return ['state' => 'absent'];
        }

        return ['state' => 'present', 'sha256' => $agent['sha256'], 'size' => $agent['size'], 'server' => $agent['server']];
    }

    /** Liefert genau die Datei, die im Plan dieses Geräts steht. */
    public function download(Device $device, array $policy, string $sha256): StreamedResponse
    {
        $plan = $this->plan($device, $policy);
        abort_unless($plan['state'] === 'present' && hash_equals($plan['sha256'], $sha256), 404);
        $agent = $this->current();
        abort_unless($agent !== null, 404);

        return Storage::disk($this->settings->artifactDisk())->download($agent['path'], 'railtime-fernwartung.exe', [
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-RailTime-Sha256' => $agent['sha256'],
        ]);
    }

    /**
     * Stand laut letzter Meldung der App, für die Anzeige.
     *
     * @return array{state: string, running: bool|null, managed: bool, node_id: string|null}|null
     */
    public function reported(DeviceDesktopClient $client): ?array
    {
        $report = is_array($client->last_report[self::CAPABILITY] ?? null) ? $client->last_report[self::CAPABILITY] : null;
        if ($report === null || ! in_array($report['state'] ?? null, ['absent', 'installed', 'declined', 'failed'], true)) {
            return null;
        }

        return ['state' => $report['state'], 'running' => is_bool($report['running'] ?? null) ? $report['running'] : null,
            'managed' => is_string($report['sha256'] ?? null), 'node_id' => $this->nodeId($report['node_id'] ?? null)];
    }

    /** Gemeldete Kennung in der Schreibweise von MeshCentral (64 Zeichen), sonst null. */
    public function nodeId(mixed $reported): ?string
    {
        if (! is_string($reported) || ! preg_match(self::NODE_ID_PATTERN, $reported)) {
            return null;
        }
        if (strlen($reported) === 64) {
            return $reported;
        }
        $binary = hex2bin($reported);

        return $binary === false ? null : strtr(base64_encode($binary), ['+' => '@', '/' => '$']);
    }

    /** Serveradresse, die MeshCentral beim Herunterladen in den Agenten schreibt (MeshServer=wss://…). */
    public function embeddedServer(string $content): ?string
    {
        if (! preg_match('~MeshServer=wss://([A-Za-z0-9.-]{4,253})(?::[0-9]{1,5})?/~', $content, $match)) {
            return null;
        }
        $host = strtolower($match[1]);

        return $this->validHost($host) ? $host : null;
    }

    private function validHost(string $host): bool
    {
        return preg_match(self::HOST_PATTERN, $host) === 1 && str_contains($host, '.') && ! str_contains($host, '..');
    }
}
