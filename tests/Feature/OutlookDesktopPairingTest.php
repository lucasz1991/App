<?php

namespace Tests\Feature;

use App\Enums\AccountProvider;
use App\Livewire\Devices\DeviceDesktopClients;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceDesktopClient;
use App\Models\EmployeeIdentityAccount;
use App\Models\OutlookDesktopPairing;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceManagement\Desktop\DeviceClientReleaseService;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use App\Services\DeviceManagement\DeviceManagementSettings;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Stufe 4: Outlook-Add-in erkennt die RailTime-App und koppelt genau diesen PC; Installer aus dem privaten Speicher. */
class OutlookDesktopPairingTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private const CLIENT = '22222222-2222-4222-8222-222222222222';

    private const OBJECT = '33333333-3333-4333-8333-333333333333';

    private ?string $privateKey = null;

    private User $admin;

    private User $employee;

    private Device $device;

    private DeviceDesktopService $clients;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('private');
        config()->set('broadcasting.default', 'null');
        config(['outlook_addin.enabled' => true, 'outlook_addin.deployed' => true,
            'outlook_addin.addin_id' => self::CLIENT, 'outlook_addin.base_url' => 'https://example.test',
            'outlook_addin.entra.tenant_id' => self::TENANT, 'outlook_addin.entra.client_id' => self::CLIENT,
            'outlook_addin.entra.audience' => self::CLIENT, 'outlook_addin.entra.scope' => 'Signature.Read',
            'outlook_addin.entra.scope_uri' => 'api://'.self::CLIENT.'/Signature.Read']);
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin', 'status' => true]);
        $this->employee = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        EmployeeIdentityAccount::query()->create(['user_id' => $this->employee->id, 'provider' => AccountProvider::Microsoft365,
            'tenant_id' => self::TENANT, 'external_id' => self::OBJECT, 'principal' => 'own@company.test',
            'email' => 'own@company.test', 'lifecycle_status' => 'active']);
        $this->device = $this->windowsDevice('Pilot Windows', $this->employee);
        $this->clients = app(DeviceDesktopService::class);
        Setting::setValue(DeviceManagementSettings::GROUP, DeviceManagementSettings::KEY, ['runtime' => ['production_commands_enabled' => false, 'desktop_client_commands_enabled' => false]]);
    }

    public function test_config_names_the_optional_endpoints_and_status_says_none_without_app(): void
    {
        $this->getJson('/outlook-addin/config.json')->assertOk()
            ->assertJsonPath('endpoints.desktopClient', 'https://example.test/api/outlook-addin/desktop-client')
            ->assertJsonPath('endpoints.desktopClientPairings', 'https://example.test/api/outlook-addin/desktop-client/pairings')
            ->assertJsonPath('urls.desktopClientInstall', 'https://example.test/railtime-app/download');

        $this->getJson('/api/outlook-addin/desktop-client', $this->headers())->assertOk()
            ->assertJsonPath('desktopClient.account', 'none')
            ->assertJsonPath('desktopClient.thisPc', 'unknown')
            ->assertJsonPath('desktopClient.installUrl', 'https://example.test/railtime-app/download')
            ->assertJsonPath('desktopClient.pairingAvailable', false);
        // Ohne App gibt es nichts zu koppeln.
        $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $this->headers())->assertStatus(409)
            ->assertJsonPath('error', 'outlook_addin_desktop_client_missing');
    }

    public function test_outlook_can_install_and_pair_the_same_employee_without_an_it_code_or_browser_login(): void
    {
        $exe = $this->publishOutlookInstaller();
        $headers = $this->headers();
        $this->getJson('/api/outlook-addin/desktop-client', $headers)
            ->assertOk()->assertJsonPath('desktopClient.setupAvailable', true);
        $this->postJson('/api/outlook-addin/desktop-client/setup', [], ['X-RailTime-Outlook-Mailbox' => 'different@company.test'] + $headers)
            ->assertForbidden();
        $pairing = $this->postJson('/api/outlook-addin/desktop-client/setup', [], $headers)
            ->assertCreated()->assertJsonPath('pairing.kind', 'setup')->json('pairing');
        $pairingHeaders = ['X-RailTime-Desktop-Pairing' => $pairing['pairingKey']] + $headers;
        $this->getJson('/api/outlook-addin/desktop-client', $pairingHeaders)
            ->assertOk()->assertJsonPath('desktopClient.thisPc', 'unknown');

        $downloadUrl = '/railtime-app/outlook/'.$pairing['id'].'/download';
        $downloadGrant = Str::afterLast($pairing['url'], '#');
        $this->get(parse_url($pairing['url'], PHP_URL_PATH))->assertOk()->assertSee('Windows-Setup herunterladen')
            ->assertDontSee($downloadGrant, false);
        $this->post($downloadUrl, ['grant' => str_repeat('N', 43)])->assertForbidden();
        $other = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $this->actingAs($other)->post($downloadUrl, ['grant' => $downloadGrant])->assertForbidden();
        $this->app['auth']->forgetGuards();

        $proof = str_repeat('a', 64);
        $resumeUrl = '/railtime-app/outlook/verbinden/'.hash('sha256', $proof);
        $this->get($resumeUrl)->assertStatus(410);
        $file = $this->post($downloadUrl, ['grant' => $downloadGrant])->assertOk()
            ->assertSessionHas('railtime_outlook_setup_request', $pairing['id']);
        $this->assertStringContainsString('RailTime-Outlook-Setup-0.2.3.exe', $file->headers->get('Content-Disposition'));
        $this->assertSame(hash('sha256', $exe), hash('sha256', $file->streamedContent()));
        $resume = $this->get($resumeUrl)->assertOk();
        $this->assertSame('no-referrer', $resume->headers->get('Referrer-Policy'));
        $matched = preg_match('/railtime-client:\/\/outlook-setup\?n=([A-Za-z0-9_-]{43})/', $resume->getContent(), $parts);
        $this->assertSame(1, $matched);
        $payload = ['grant' => $parts[1], 'verifier' => $proof, 'client_instance_id' => (string) Str::uuid(),
            'client_version' => '0.2.3', 'device_name' => 'Test-Windows-Outlook'];
        $this->postJson('/api/device-client/v1/outlook-setup', ['verifier' => str_repeat('b', 64)] + $payload)->assertForbidden();
        $this->assertDatabaseCount('device_desktop_clients', 0);

        [$otherClient, $otherToken] = $this->paired($this->windowsDevice('Fremder PC', $other));
        $this->postJson('/api/device-client/v1/outlook-setup', ['client_instance_id' => $otherClient->instance_id] + $payload,
            ['Authorization' => 'Bearer '.$otherToken])->assertForbidden();

        $registered = $this->postJson('/api/device-client/v1/outlook-setup', $payload)
            ->assertOk()->assertJsonPath('setup_ready', true)->assertJsonPath('policy.allow_software_install', false);
        $token = $registered->json('access_token');
        $this->assertStringStartsWith('rtdc_', $token);
        $this->postJson('/api/device-client/v1/outlook-setup', $payload)->assertOk()->assertJsonPath('access_token', $token);
        $this->postJson('/api/device-client/v1/outlook-setup', ['client_instance_id' => (string) Str::uuid()] + $payload)->assertUnauthorized();
        $this->assertDatabaseCount('device_desktop_clients', 2);
        $this->getJson('/api/outlook-addin/desktop-client', $pairingHeaders)->assertOk()
            ->assertJsonPath('desktopClient.thisPc', 'paired')->assertJsonPath('desktopClient.deviceName', 'Test-Windows-Outlook');
        $this->getJson('/api/outlook-addin/desktop-client', $headers)->assertOk()->assertJsonPath('desktopClient.thisPc', 'unknown');

        $deviceHeaders = ['Authorization' => 'Bearer '.$token];
        $this->postJson('/api/device-client/v1/sync', ['client_version' => '0.2.3'], $deviceHeaders)
            ->assertOk()->assertJsonPath('features', [])->assertJsonPath('jobs', []);
        $this->getJson('/api/device-client/v1/support', $deviceHeaders)->assertForbidden();
        $this->postJson('/api/device-client/v1/withdraw', ['confirmed' => true], $deviceHeaders)->assertOk();
        $this->getJson('/api/outlook-addin/desktop-client', $pairingHeaders)->assertOk()->assertJsonPath('desktopClient.thisPc', 'revoked');
    }

    public function test_another_browser_cannot_redeem_a_used_download_and_an_expired_proof_cannot_connect(): void
    {
        $this->publishOutlookInstaller();
        $pairing = $this->postJson('/api/outlook-addin/desktop-client/setup', [], $this->headers())->assertCreated()->json('pairing');
        $url = '/railtime-app/outlook/'.$pairing['id'].'/download';
        $grant = Str::afterLast($pairing['url'], '#');
        $this->post($url, ['grant' => $grant])->assertOk();
        $proof = str_repeat('c', 64);
        $resumeUrl = '/railtime-app/outlook/verbinden/'.hash('sha256', $proof);
        $page = $this->get($resumeUrl)->assertOk();
        preg_match('/railtime-client:\/\/outlook-setup\?n=([A-Za-z0-9_-]{43})/', $page->getContent(), $parts);

        $this->app['session']->forget('railtime_outlook_setup_request');
        $this->post($url, ['grant' => $grant])->assertForbidden();
        $this->get($resumeUrl)->assertStatus(410);
        $this->travel(3)->minutes();
        $this->postJson('/api/device-client/v1/outlook-setup', ['grant' => $parts[1], 'verifier' => $proof,
            'client_instance_id' => (string) Str::uuid(), 'client_version' => '0.2.3'])->assertForbidden();
        $this->assertDatabaseCount('device_desktop_clients', 0);
    }

    private function publishOutlookInstaller(): string
    {
        $exe = $this->fakeInstaller();
        $this->actingAs($this->admin);
        Livewire::test(DeviceDesktopClients::class)
            ->set('releaseFile', UploadedFile::fake()->createWithContent('RailTime_0.2.3_x64-setup.exe', $exe))
            ->set('releaseVersion', '0.2.3')
            ->call('uploadRelease')->assertHasNoErrors();
        $this->app['auth']->forgetGuards();

        return $exe;
    }

    public function test_settings_context_and_contract_are_required(): void
    {
        $headers = $this->headers();
        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Outlook-Context' => 'taskpane'] + $headers)->assertForbidden();
        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Compose-Contract' => 'old'] + $headers)->assertStatus(409);
        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Outlook-Mailbox' => 'other@company.test'] + $headers)->assertForbidden();
        $this->getJson('/api/outlook-addin/desktop-client')->assertUnauthorized();
    }

    public function test_full_pairing_flow_hands_out_the_key_once_and_recognises_this_pc(): void
    {
        [, $token] = $this->paired();
        $headers = $this->headers();
        $this->getJson('/api/outlook-addin/desktop-client', $headers)->assertOk()
            ->assertJsonPath('desktopClient.account', 'running')
            ->assertJsonPath('desktopClient.pairingAvailable', true);

        $start = $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $headers)->assertCreated();
        $id = $start->json('pairing.id');
        $url = (string) $start->json('pairing.url');
        $this->assertStringStartsWith('https://', $url);
        $nonce = Str::afterLast($url, '/');
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $nonce);
        $this->assertDatabaseMissing('outlook_desktop_pairings', ['nonce_hash' => $nonce]);

        $page = $this->get('/outlook-addin/geraet-koppeln/'.$nonce)->assertOk();
        $page->assertSee('railtime-client://pair?n='.$nonce, false);
        $page->assertSee('href="'.route('desktop-app.download').'"', false);
        $this->assertStringContainsString("script-src 'nonce-", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));

        $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$id, $headers)->assertOk()->assertJsonPath('pairing.state', 'pending');
        $this->withToken($token)->postJson('/api/device-client/v1/pairings/confirm', ['nonce' => $nonce])->assertOk()->assertJsonPath('confirmed', true);
        // Die Nonce ist verbraucht.
        $this->withToken($token)->postJson('/api/device-client/v1/pairings/confirm', ['nonce' => $nonce])->assertNotFound();
        $this->get('/outlook-addin/geraet-koppeln/'.$nonce)->assertStatus(410);

        $first = $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$id, $headers)->assertOk()
            ->assertJsonPath('pairing.state', 'paired')->assertJsonPath('pairing.deviceName', 'Pilot Windows');
        $key = (string) $first->json('pairing.pairingKey');
        $this->assertMatchesRegularExpression('/\Artop_[A-Za-z0-9_-]{43}\z/', $key);
        $second = $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$id, $headers)->assertOk()->assertJsonPath('pairing.state', 'paired');
        $this->assertNull($second->json('pairing.pairingKey'));

        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Desktop-Pairing' => $key] + $headers)->assertOk()
            ->assertJsonPath('desktopClient.thisPc', 'paired')
            ->assertJsonPath('desktopClient.deviceName', 'Pilot Windows')
            ->assertJsonPath('desktopClient.running', true);
        // Ein ausgedachter Schlüssel erkennt nichts.
        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Desktop-Pairing' => 'rtop_'.str_repeat('a', 43)] + $headers)
            ->assertOk()->assertJsonPath('desktopClient.thisPc', 'unknown');
    }

    public function test_a_pc_of_another_employee_cannot_confirm_and_the_request_is_rejected(): void
    {
        $this->paired();
        $other = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $otherDevice = $this->windowsDevice('Fremder PC', $other);
        [, $foreignToken] = $this->paired($otherDevice);
        $start = $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $this->headers())->assertCreated();
        $nonce = Str::afterLast((string) $start->json('pairing.url'), '/');

        $this->withToken($foreignToken)->postJson('/api/device-client/v1/pairings/confirm', ['nonce' => $nonce])->assertForbidden();
        $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$start->json('pairing.id'), $this->headers())
            ->assertOk()->assertJsonPath('pairing.state', 'rejected');
        $this->assertNull(OutlookDesktopPairing::query()->where('public_id', $start->json('pairing.id'))->value('client_id'));
    }

    public function test_requests_expire_and_a_revoked_client_ends_the_pairing(): void
    {
        [$client, $token] = $this->paired();
        $headers = $this->headers();
        $start = $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $headers)->assertCreated();
        $nonce = Str::afterLast((string) $start->json('pairing.url'), '/');
        $this->travel(3)->minutes();
        $this->get('/outlook-addin/geraet-koppeln/'.$nonce)->assertStatus(410);
        $this->withToken($token)->postJson('/api/device-client/v1/pairings/confirm', ['nonce' => $nonce])->assertNotFound();
        $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$start->json('pairing.id'), $headers)->assertOk()->assertJsonPath('pairing.state', 'expired');

        $key = $this->pairedKey($token);
        $this->clients->revoke($client, $this->admin);
        $this->getJson('/api/outlook-addin/desktop-client', ['X-RailTime-Desktop-Pairing' => $key] + $headers)->assertOk()
            ->assertJsonPath('desktopClient.thisPc', 'revoked')
            ->assertJsonPath('desktopClient.account', 'none');
    }

    public function test_requests_are_limited_and_unknown_ids_stay_unknown(): void
    {
        $this->paired();
        $headers = $this->headers();
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $headers)->assertCreated();
        }
        $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $headers)->assertStatus(429);
        $this->assertSame(1, OutlookDesktopPairing::query()->where('status', 'pending')->count());
        $this->getJson('/api/outlook-addin/desktop-client/pairings/'.Str::uuid(), $headers)->assertNotFound();
        $this->postJson('/api/outlook-addin/desktop-client/pairings', ['x' => 1], $headers)->assertStatus(422);
    }

    public function test_only_a_superadmin_releases_the_installer_and_employees_download_it_privately(): void
    {
        $exe = $this->fakeInstaller();
        $releases = app(DeviceClientReleaseService::class);
        $this->assertFalse($releases->canManage($this->employee));

        $this->actingAs($this->admin);
        Livewire::test(DeviceDesktopClients::class)
            ->set('releaseFile', UploadedFile::fake()->createWithContent('RailTime_0.2.0_x64-setup.exe', $exe))
            ->set('releaseVersion', '0.2.0')
            ->call('uploadRelease')->assertHasNoErrors();
        $release = $releases->current();
        $this->assertSame('0.2.0', $release['version']);
        $this->assertSame(hash('sha256', $exe), $release['sha256']);
        $this->assertFalse($release['signed']);
        Storage::disk('private')->assertExists($release['path']);

        Livewire::test(DeviceDesktopClients::class)
            ->set('releaseFile', UploadedFile::fake()->createWithContent('nope.exe', str_repeat('x', 70000)))
            ->set('releaseVersion', '0.2.1')
            ->call('uploadRelease')->assertHasErrors('releaseFile');

        $this->actingAs($this->employee);
        $this->get('/railtime-app')->assertRedirect(route('devices.mine').'#railtime-app');
        $download = $this->get('/railtime-app/download')->assertOk();
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('RailTime-Setup-0.2.0.exe', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame(hash('sha256', $exe), hash('sha256', $download->streamedContent()));
        $this->get(route('devices.mine'))->assertOk()->assertSee('RailTime-App für Windows')->assertSee('Version 0.2.0');

        $this->app['auth']->forgetGuards();
        $this->get('/railtime-app/download')->assertRedirect(route('login'));
    }

    public function test_authenticode_detection_reads_the_security_directory(): void
    {
        $releases = app(DeviceClientReleaseService::class);
        $path = tempnam(sys_get_temp_dir(), 'pe');
        file_put_contents($path, $this->fakeInstaller(signed: true));
        $this->assertTrue($releases->hasAuthenticode($path));
        file_put_contents($path, $this->fakeInstaller());
        $this->assertFalse($releases->hasAuthenticode($path));
        @unlink($path);
    }

    private function windowsDevice(string $name, User $user): Device
    {
        $device = Device::query()->create(['display_name' => $name, 'platform' => 'windows',
            'ownership' => 'corporate', 'lifecycle_status' => 'assigned', 'management_status' => 'unmanaged']);
        DeviceAssignment::query()->create(['device_id' => $device->id, 'user_id' => $user->id,
            'assigned_by' => $this->admin->id, 'assigned_at' => now(), 'status' => 'active']);

        return $device;
    }

    private function paired(?Device $device = null): array
    {
        $issued = $this->clients->issue($device ?? $this->device, $this->admin, true);
        $enrolled = $this->clients->enroll(['enrollment_token' => $issued['enrollment_token'], 'client_instance_id' => (string) Str::uuid(),
            'client_version' => '0.2.0', 'platform' => 'windows', 'device_name' => 'Reported host']);

        return [$issued['client']->fresh(), $enrolled['access_token']];
    }

    private function pairedKey(string $token): string
    {
        $start = $this->postJson('/api/outlook-addin/desktop-client/pairings', [], $this->headers())->assertCreated();
        $this->withToken($token)->postJson('/api/device-client/v1/pairings/confirm', ['nonce' => Str::afterLast((string) $start->json('pairing.url'), '/')])->assertOk();

        return (string) $this->getJson('/api/outlook-addin/desktop-client/pairings/'.$start->json('pairing.id'), $this->headers())->json('pairing.pairingKey');
    }

    /** Minimaler PE-Kopf (PE32+); mit `signed` zeigt das Sicherheitsverzeichnis auf einen Bereich. */
    private function fakeInstaller(bool $signed = false): string
    {
        $bytes = str_repeat("\0", 70000);
        $bytes = substr_replace($bytes, 'MZ', 0, 2);
        $bytes = substr_replace($bytes, pack('V', 0x80), 0x3C, 4);
        $bytes = substr_replace($bytes, "PE\0\0", 0x80, 4);
        $bytes = substr_replace($bytes, pack('v', 0x20B), 0x80 + 24, 2);
        if ($signed) {
            $bytes = substr_replace($bytes, pack('VV', 60000, 2048), 0x80 + 24 + 112 + 32, 8);
        }

        return $bytes;
    }

    private function headers(): array
    {
        if ($this->privateKey === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertTrue(openssl_pkey_export($key, $private));
            $this->privateKey = $private;
            $details = openssl_pkey_get_details($key);
            $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            Http::fake(['https://login.microsoftonline.com/'.self::TENANT.'/discovery/v2.0/keys' => Http::response(['keys' => [[
                'kty' => 'RSA', 'use' => 'sig', 'kid' => 'desktop-pairing-test', 'alg' => 'RS256',
                'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e']),
            ]]])]);
        }
        $token = JWT::encode(['aud' => self::CLIENT, 'azp' => self::CLIENT, 'iss' => 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0',
            'iat' => time() - 5, 'nbf' => time() - 5, 'exp' => time() + 3600, 'tid' => self::TENANT, 'oid' => self::OBJECT,
            'scp' => 'Signature.Read', 'preferred_username' => 'own@company.test'], $this->privateKey, 'RS256', 'desktop-pairing-test');

        return ['Authorization' => 'Bearer '.$token, 'X-RailTime-Outlook-Mailbox' => 'own@company.test',
            'X-RailTime-Compose-Contract' => 'native-signature-v1', 'X-RailTime-Outlook-Context' => 'account-settings'];
    }
}
