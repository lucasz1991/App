<?php

namespace App\Services\DeviceManagement\Desktop;

use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceManagement\DeviceManagementSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Freigegebener Installer der RailTime-App für Windows. Liegt im privaten Speicher, nie unter public/,
 * und wird nur angemeldeten Mitarbeitern über einen Controller ausgeliefert. Hochladen darf nur ein
 * Superadmin; der Server merkt sich Version, SHA-256 und ob die Datei eine Authenticode-Signatur trägt.
 */
final class DeviceClientReleaseService
{
    public const MAX_BYTES = 50 * 1024 * 1024;

    public const STABLE_VERSION = '/\A(?:0|[1-9][0-9]{0,5})(?:\.(?:0|[1-9][0-9]{0,5})){2}\z/';

    private const SETTING_TYPE = 'device_management';

    private const SETTING_KEY = 'client_release';

    private const DRAFT_KEY = 'client_release_draft';

    private const DIRECTORY = 'device-client/releases';

    public function __construct(private readonly DeviceManagementSettings $settings) {}

    public function canManage(?User $user): bool
    {
        return $user !== null && $user->isActive() && $user->isSuperAdmin() && $user->email_verified_at !== null
            && Gate::forUser($user)->allows('settings.manage');
    }

    public function current(): ?array
    {
        return $this->read(self::SETTING_KEY);
    }

    public function draft(): ?array
    {
        return $this->read(self::DRAFT_KEY);
    }

    private function read(string $key): ?array
    {
        $value = Setting::getValueUncached(self::SETTING_TYPE, $key);
        $release = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : null);
        if (! is_array($release) || ! isset($release['version'], $release['sha256'], $release['path'], $release['size'])) {
            return null;
        }
        if (! preg_match(DeviceDesktopService::VERSION_PATTERN, (string) $release['version'])
            || ! preg_match('/\A[a-f0-9]{64}\z/', (string) $release['sha256'])
            || (string) $release['path'] !== self::DIRECTORY.'/'.$release['sha256'].'.exe') {
            return null;
        }

        return ['version' => (string) $release['version'], 'sha256' => (string) $release['sha256'], 'size' => (int) $release['size'],
            'signed' => (bool) ($release['signed'] ?? false), 'uploaded_at' => (string) ($release['uploaded_at'] ?? ''), 'path' => (string) $release['path'],
            'signature' => (string) ($release['signature'] ?? ''), 'automatic' => ($release['automatic'] ?? false) === true];
    }

    public function available(): bool
    {
        $release = $this->current();

        return $release !== null && $this->availableArtifact($release);
    }

    public function availableArtifact(array $release): bool
    {
        return Storage::disk($this->settings->artifactDisk())->exists($release['path']);
    }

    public function store(string $sourcePath, string $version, User $actor): array
    {
        abort_unless($this->canManage($actor), 403);
        $release = $this->artifact($sourcePath, trim($version)) + ['uploaded_by' => $actor->id];
        DB::transaction(function () use ($release): void {
            $this->lockChannel();
            Setting::setValue(self::SETTING_TYPE, self::SETTING_KEY, $release);
        }, 3);
        activity('device-management')->causedBy($actor)->event('device-desktop.release-uploaded')
            ->withProperties(['version' => $release['version'], 'sha256' => $release['sha256'], 'signed' => $release['signed']])
            ->log('RailTime-App-Installer hochgeladen');

        return $release;
    }

    public function stageFromBuild(string $sourcePath, string $version, string $signature, string $sha256): array
    {
        abort_unless(preg_match(self::STABLE_VERSION, $version), 422, 'Ungültige Release-Version.');
        $actualHash = hash_file('sha256', $sourcePath);
        abort_unless(is_string($actualHash) && hash_equals($actualHash, $sha256)
            && app(DeviceClientUpdateSignature::class)->valid($sourcePath, $version, $signature), 422, 'Release-Signatur oder Prüfsumme ungültig.');
        $release = $this->artifact($sourcePath, $version) + ['signature' => $signature];

        return DB::transaction(function () use ($release, $version): array {
            $this->lockChannel();
            $current = $this->current();
            $draft = $this->draft();
            abort_if($current && version_compare($current['version'], $version, '>='), 409, 'Diese oder eine neuere Version ist bereits freigegeben.');
            if ($draft && version_compare($draft['version'], $version, '>=')) {
                abort_unless($draft['version'] === $version && hash_equals($draft['sha256'], $release['sha256']), 409, 'Ein anderer Entwurf für diese oder eine neuere Version liegt bereits vor.');

                return $draft;
            }
            Setting::setValue(self::SETTING_TYPE, self::DRAFT_KEY, $release);
            activity('device-management')->event('device-desktop.release-staged')
                ->withProperties(['version' => $version, 'sha256' => $release['sha256']])->log('Signierter GitHub-Entwurf angelegt');

            return $release;
        }, 3);
    }

    public function publishDraft(string $sha256, bool $automatic, User $actor): array
    {
        abort_unless($this->canManage($actor), 403);

        return DB::transaction(function () use ($sha256, $automatic, $actor): array {
            $this->lockChannel();
            $release = $this->draft();
            $current = $this->current();
            abort_unless($release && $release['signature'] !== '' && hash_equals($release['sha256'], $sha256)
                && $this->availableArtifact($release)
                && (! $current || version_compare($release['version'], $current['version'], '>')), 409, 'Der Release-Entwurf ist nicht mehr aktuell.');
            $release['automatic'] = $automatic;
            $release['uploaded_at'] = now()->toIso8601String();
            $release['uploaded_by'] = $actor->id;
            Setting::setValue(self::SETTING_TYPE, self::SETTING_KEY, $release);
            Setting::setValue(self::SETTING_TYPE, self::DRAFT_KEY, null);
            activity('device-management')->causedBy($actor)->event('device-desktop.release-published')
                ->withProperties(['version' => $release['version'], 'sha256' => $sha256, 'automatic' => $automatic])->log('Signierter Windows-Release freigegeben');

            return $release;
        }, 3);
    }

    public function setAutomaticUpdates(string $sha256, bool $enabled, User $actor): void
    {
        abort_unless($this->canManage($actor), 403);
        DB::transaction(function () use ($sha256, $enabled, $actor): void {
            $this->lockChannel();
            $release = $this->current();
            abort_unless($release && $release['signature'] !== '' && hash_equals($release['sha256'], $sha256)
                && $this->availableArtifact($release), 409, 'Die Freigabe wurde zwischenzeitlich geändert.');
            Setting::setValue(self::SETTING_TYPE, self::SETTING_KEY, array_replace($release, ['automatic' => $enabled]));
            activity('device-management')->causedBy($actor)->event('device-desktop.update-mode-changed')
                ->withProperties(['version' => $release['version'], 'automatic' => $enabled])->log('Automatische Client-Updates geändert');
        }, 3);
    }

    private function lockChannel(): void
    {
        Setting::query()->firstOrCreate(['type' => self::SETTING_TYPE, 'key' => self::SETTING_KEY]);

        Setting::query()->where('type', self::SETTING_TYPE)->where('key', self::SETTING_KEY)->lockForUpdate()->firstOrFail();
    }

    private function artifact(string $sourcePath, string $version): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['releaseFile' => $message]);
        if (! preg_match(DeviceDesktopService::VERSION_PATTERN, $version)) {
            throw ValidationException::withMessages(['releaseVersion' => 'Bitte eine gültige Versionsnummer angeben, z. B. 0.2.0.']);
        }
        $size = @filesize($sourcePath);
        if (! is_int($size) || $size < 64 * 1024 || $size > self::MAX_BYTES) {
            $fail('Der Installer ist leer oder größer als 50 MB.');
        }
        $handle = fopen($sourcePath, 'rb');
        $head = $handle ? (string) fread($handle, 2) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($head !== 'MZ') {
            $fail('Das ist kein Windows-Programm (.exe).');
        }
        $disk = $this->settings->artifactDisk();
        if (config("filesystems.disks.{$disk}.visibility") !== 'private') {
            $fail('Der Speicher für Geräte-Dateien muss privat konfiguriert sein.');
        }
        $sha256 = hash_file('sha256', $sourcePath);
        $path = self::DIRECTORY.'/'.$sha256.'.exe';
        $stream = fopen($sourcePath, 'rb');
        if (! $stream) {
            $fail('Der Installer konnte nicht gelesen werden.');
        }
        try {
            if (! Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->put($path, $stream)) {
                $fail('Der Installer konnte nicht gespeichert werden.');
            }
        } finally {
            fclose($stream);
        }

        return ['version' => $version, 'sha256' => $sha256, 'size' => $size, 'signed' => $this->hasAuthenticode($sourcePath),
            'uploaded_at' => now()->toIso8601String(), 'path' => $path];
    }

    public function download(): StreamedResponse
    {
        $release = $this->current();
        abort_unless($release !== null, 404);

        return $this->downloadArtifact($release);
    }

    public function downloadArtifact(array $release, bool $forOutlookSetup = false): StreamedResponse
    {
        $disk = Storage::disk($this->settings->artifactDisk());
        abort_unless($disk->exists($release['path']), 404);

        $prefix = $forOutlookSetup ? 'RailTime-Outlook-Setup-' : 'RailTime-Setup-';

        return $disk->download($release['path'], $prefix.$release['version'].'.exe', [
            'Content-Type' => 'application/vnd.microsoft.portable-executable',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Ob der PE-Kopf ein Sicherheitsverzeichnis (Authenticode) enthält. Prüft nicht die Vertrauenskette. */
    public function hasAuthenticode(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return false;
        }
        try {
            fseek($handle, 0x3C);
            $offset = unpack('V', (string) fread($handle, 4))[1] ?? 0;
            if ($offset <= 0 || $offset > 4096) {
                return false;
            }
            fseek($handle, $offset);
            if (fread($handle, 4) !== "PE\0\0") {
                return false;
            }
            fseek($handle, $offset + 24);
            $magic = unpack('v', (string) fread($handle, 2))[1] ?? 0;
            $directory = match ($magic) {
                0x10B => $offset + 24 + 96 + 4 * 8,
                0x20B => $offset + 24 + 112 + 4 * 8,
                default => 0,
            };
            if ($directory === 0) {
                return false;
            }
            fseek($handle, $directory);
            $entry = unpack('Vaddress/Vsize', (string) fread($handle, 8));

            return is_array($entry) && $entry['address'] > 0 && $entry['size'] > 8;
        } finally {
            fclose($handle);
        }
    }
}
