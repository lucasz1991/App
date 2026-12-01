<?php

namespace App\Services\DeviceManagement\Desktop;

use App\Enums\AccountProvider;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceDesktopClient;
use App\Models\EmployeeIdentityAccount;
use App\Models\OutlookDesktopPairing;
use App\Models\User;
use App\Support\OutlookAddin\OutlookAddinConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

final class OutlookDesktopSetupService
{
    public const MIN_VERSION = '0.2.3';

    public const SESSION_REQUEST = 'railtime_outlook_setup_request';

    private const SETUP_MINUTES = 20;

    public function __construct(
        private readonly OutlookDesktopPairingService $pairings,
        private readonly DeviceDesktopService $clients,
        private readonly DeviceClientReleaseService $releases,
    ) {}

    private function ready(): bool
    {
        return $this->pairings->ready() && Schema::hasColumns('outlook_desktop_pairings', [
            'setup_identity_id', 'setup_downloaded_at', 'setup_challenge', 'setup_grant_expires_at',
        ]);
    }

    private function allowed(User $user): bool
    {
        return $user->isActive() && $user->email_verified_at !== null
            && in_array($user->role, ['staff', 'admin'], true) && ! $user->isSuperAdmin();
    }

    public function release(): ?array
    {
        $release = $this->releases->current();

        return $release && version_compare($release['version'], self::MIN_VERSION, '>=') ? $release : null;
    }

    public function available(User $user): bool
    {
        return $this->allowed($user) && $this->ready() && $this->release() !== null;
    }

    public function start(User $user, EmployeeIdentityAccount $identity): array
    {
        abort_unless($this->available($user), 503, 'Die automatische Outlook-Einrichtung ist gerade nicht verfügbar.');

        return DB::transaction(function () use ($user, $identity): array {
            $employee = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($this->allowed($employee), 403);
            $this->assertIdentity($identity->id, $employee->id);
            $recent = OutlookDesktopPairing::query()->where('user_id', $user->id)
                ->whereNotNull('setup_identity_id')->where('created_at', '>=', now()->subMinutes(10))->count();
            abort_if($recent >= OutlookDesktopPairingService::REQUESTS_PER_WINDOW, 429);

            $key = 'rtop_'.$this->base64url(random_bytes(32));
            $pairing = OutlookDesktopPairing::query()->create([
                'user_id' => $employee->id, 'setup_identity_id' => $identity->id,
                'status' => 'pending', 'key_hash' => hash('sha256', $key),
                'expires_at' => now()->addMinutes(self::SETUP_MINUTES),
            ]);
            $origin = app(OutlookAddinConfiguration::class)->baseUrl();
            $download = $origin.route('desktop-app.outlook-start', ['pairing' => $pairing->public_id], absolute: false)
                .'#'.$this->downloadGrant($pairing);

            return ['id' => $pairing->public_id, 'kind' => 'setup', 'pairingKey' => $key,
                'url' => $download,
                'expiresAt' => $pairing->expires_at->toIso8601String(), 'pollAfterMs' => 5000];
        }, 3);
    }

    public function downloadFor(?User $browserUser, string $id, #[\SensitiveParameter] string $grant, bool $sameSession): array
    {
        $release = $this->release();
        abort_unless($release !== null, 503);

        return DB::transaction(function () use ($browserUser, $id, $grant, $sameSession, $release): array {
            $pairing = $this->browserRequest($browserUser, $id);
            $startedInThisBrowser = $sameSession && $pairing->setup_downloaded_at !== null;
            $validOutlookGrant = $pairing->setup_downloaded_at === null && $pairing->created_at->gte(now()->subMinutes(5))
                && hash_equals($this->downloadGrant($pairing), $grant);
            abort_unless($startedInThisBrowser || $validOutlookGrant, 403, 'Der Outlook-Download ist abgelaufen oder wurde in einem anderen Browser gestartet.');
            if ($pairing->setup_downloaded_at === null) {
                $pairing->forceFill(['setup_downloaded_at' => now()])->save();
            }

            return $release;
        }, 3);
    }

    public function authorizeBrowser(?User $browserUser, string $id, string $challenge): string
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $challenge), 404);

        return DB::transaction(function () use ($browserUser, $id, $challenge): string {
            $pairing = $this->browserRequest($browserUser, $id);
            abort_unless($pairing->setup_downloaded_at !== null, 403);
            $grant = $this->derive('grant', $pairing->public_id, $challenge);
            $pairing->forceFill([
                'nonce_hash' => hash('sha256', $grant), 'setup_challenge' => $challenge,
                'setup_grant_expires_at' => now()->addMinutes(2),
            ])->save();

            return 'railtime-client://outlook-setup?n='.$grant;
        }, 3);
    }

    public function redeem(#[\SensitiveParameter] array $input, #[\SensitiveParameter] ?string $clientToken): array
    {
        abort_unless($this->ready(), 503);
        $data = Validator::make($input, [
            'grant' => ['required', 'string', 'regex:'.OutlookDesktopPairingService::NONCE_PATTERN],
            'verifier' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'client_instance_id' => ['required', 'uuid'],
            'client_version' => ['required', 'string', 'regex:'.DeviceDesktopService::VERSION_PATTERN],
            'device_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'],
        ])->validate();
        $nonceHash = hash('sha256', $data['grant']);
        $challenge = hash('sha256', $data['verifier']);

        return DB::transaction(function () use ($data, $nonceHash, $challenge, $clientToken): array {
            $pairing = OutlookDesktopPairing::query()->where('nonce_hash', $nonceHash)
                ->whereNotNull('setup_identity_id')->lockForUpdate()->first();
            abort_unless($pairing && $pairing->expires_at->isFuture()
                && $pairing->setup_grant_expires_at?->isFuture() && hash_equals($pairing->setup_challenge ?? '', $challenge)
                && in_array($pairing->status, ['pending', 'paired'], true), 403, 'Diese Outlook-Einrichtung ist abgelaufen oder gehört zu einer anderen App.');
            $employee = User::query()->findOrFail($pairing->user_id);
            abort_unless($this->allowed($employee), 403);
            $this->assertIdentity($pairing->setup_identity_id, $employee->id);
            $instance = strtolower($data['client_instance_id']);
            if ($clientToken !== null) {
                return $this->clients->withAuthenticated($clientToken, function (DeviceDesktopClient $client) use ($pairing, $instance): array {
                    $owner = DeviceAssignment::query()->active()->whereKey($client->device_assignment_id)->value('user_id');
                    abort_unless((int) $owner === (int) $pairing->user_id && $client->instance_id === $instance, 403, 'Outlook und RailTime gehören zu unterschiedlichen Konten.');
                    abort_unless($pairing->status === 'pending' || (int) $pairing->client_id === (int) $client->id, 409);
                    $this->pair($pairing, $client);

                    return ['connected' => true];
                }, requireManagement: false, allowOutlookApp: true);
            }

            $token = 'rtdc_'.$this->derive('client', $pairing->public_id, $instance, $challenge);
            if ($pairing->status === 'paired') {
                // Same installation can retry a response lost after the database commit.
                return $this->clients->withAuthenticated($token, function (DeviceDesktopClient $client, Device $device) use ($pairing, $token): array {
                    abort_unless((int) $pairing->client_id === (int) $client->id, 403);

                    return $this->clients->outlookAppCredentials($client, $device, $token);
                }, requireManagement: false, allowOutlookApp: true);
            }

            [$client, $credentials] = $this->clients->connectOutlookApp($employee, $pairing->setup_identity_id, $data, $token);
            $this->pair($pairing, $client);

            return $credentials;
        }, 3);
    }

    private function browserRequest(?User $browserUser, string $id): OutlookDesktopPairing
    {
        abort_unless($this->ready(), 503);
        $pairing = OutlookDesktopPairing::query()->where('public_id', $id)
            ->whereNotNull('setup_identity_id')->where('status', 'pending')->where('expires_at', '>', now())
            ->lockForUpdate()->firstOrFail();
        abort_if($browserUser && (int) $browserUser->id !== (int) $pairing->user_id, 403, 'Outlook und RailTime gehören zu unterschiedlichen Konten.');
        $employee = User::query()->findOrFail($pairing->user_id);
        abort_unless($this->allowed($employee), 403);
        $this->assertIdentity($pairing->setup_identity_id, $employee->id);

        return $pairing;
    }

    private function downloadGrant(OutlookDesktopPairing $pairing): string
    {
        return $this->derive('download', $pairing->public_id, $pairing->key_hash);
    }

    private function assertIdentity(int $identity, int $user): void
    {
        abort_unless(EmployeeIdentityAccount::query()->whereKey($identity)->where('user_id', $user)
            ->forProvider(AccountProvider::Microsoft365)->active()->exists(), 403, 'Das Outlook-Firmenkonto ist nicht mehr mit RailTime verbunden.');
    }

    private function pair(OutlookDesktopPairing $pairing, DeviceDesktopClient $client): void
    {
        if ($pairing->status === 'paired') {
            return;
        }
        $pairing->forceFill(['status' => 'paired', 'client_id' => $client->id,
            'confirmed_at' => now(), 'paired_at' => now(), 'last_used_at' => now()])->save();
        activity('device-management')->performedOn($client)->event('device-desktop.outlook-paired')
            ->withProperties(['client_id' => $client->public_id, 'pairing_id' => $pairing->public_id])->log('Outlook-App verbunden');
    }

    private function derive(string $purpose, string ...$values): string
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503, 'Der RailTime-Anwendungsschlüssel fehlt.');

        return $this->base64url(hash_hmac('sha256', implode(':', ['railtime-outlook-setup', $purpose, ...$values]), $key, true));
    }

    private function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
