<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceDesktopClient;
use App\Models\User;
use App\Services\DeviceManagement\Desktop\DeviceClientReleaseService;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use App\Services\DeviceManagement\DeviceWorkplaceService;
use App\Services\DeviceManagement\WorkplaceProfileCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceClientUpdateReleaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    private Device $device;

    private string $clientToken;

    private string $uploadToken;

    private string $payload;

    private string $signature;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('sodium')) {
            $this->markTestSkipped('Die Signaturprüfung benötigt libsodium.');
        }
        Storage::fake('private');
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin', 'status' => true]);
        $this->employee = User::factory()->create(['role' => 'staff', 'status' => true]);
        $this->device = Device::query()->create(['display_name' => 'Update-Pilot', 'platform' => 'windows', 'ownership' => 'corporate',
            'lifecycle_status' => 'assigned', 'management_status' => 'unmanaged']);
        $this->assign($this->device);
        $this->clientToken = $this->pair($this->device);
        $this->uploadToken = bin2hex(random_bytes(32));
        config(['device_client_releases.upload_token_hash' => hash('sha256', $this->uploadToken)]);
        $this->payload = 'MZ'.str_repeat('synthetic NSIS fixture ', 3200);
        $key = sodium_crypto_sign_keypair();
        $keyId = random_bytes(8);
        $public = sodium_crypto_sign_publickey($key);
        $private = sodium_crypto_sign_secretkey($key);
        config(['device_client_releases.public_key' => base64_encode("untrusted comment: key\n".base64_encode('Ed'.$keyId.$public))]);
        $proof = sodium_crypto_sign_detached(sodium_crypto_generichash($this->payload, '', 64), $private);
        $comment = "timestamp:1\tfile:RailTime_0.2.2_x64-setup.exe";
        $this->signature = base64_encode(implode("\n", ['untrusted comment: signature', base64_encode('ED'.$keyId.$proof),
            'trusted comment: '.$comment, base64_encode(sodium_crypto_sign_detached($proof.$comment, $private))]));
    }

    public function test_only_approved_signed_releases_are_offered_and_pausable(): void
    {
        $sha256 = hash('sha256', $this->payload);
        $this->stage()->assertOk()->assertJson(['status' => 'draft', 'version' => '0.2.2', 'sha256' => $sha256]);
        $this->stage()->assertOk();
        $this->check('0.2.1')->assertNoContent();
        $releases = app(DeviceClientReleaseService::class);
        $releases->publishDraft($sha256, true, $this->admin);

        $download = '/api/device-client/v1/updates/download/0.2.2/'.$sha256;
        $this->check('0.2.1')->assertOk()->assertJson([
            'version' => '0.2.2', 'url' => 'https://app.rail-time.de'.$download, 'signature' => $this->signature,
        ]);
        $this->check('0.2.2')->assertNoContent();
        $this->check('0.3.0')->assertNoContent();
        $this->withToken($this->clientToken)->get($download)->assertOk()->assertStreamedContent($this->payload);
        $this->withToken($this->clientToken)->get('/api/device-client/v1/updates/download/0.2.2/'.str_repeat('0', 64))->assertNotFound();

        $private = Device::query()->create(['display_name' => 'Privater Update-Pilot', 'platform' => 'windows', 'ownership' => 'byod',
            'lifecycle_status' => 'assigned', 'management_status' => 'unmanaged']);
        $this->assign($private);
        $workplaces = app(DeviceWorkplaceService::class);
        $profile = $workplaces->configure($private, 'byod_managed', $this->admin);
        $workplaces->accept($private, $this->employee, $profile->revision, WorkplaceProfileCatalog::hash('byod_managed'), true);
        $privateToken = $this->pair($private);
        $this->withToken($privateToken)->getJson('/api/device-client/v1/updates/windows/x86_64/0.2.1')->assertNoContent();
        $this->withToken($privateToken)->get($download)->assertNotFound();
        $releases->setAutomaticUpdates($sha256, false, $this->admin);
        $this->check('0.2.1')->assertNoContent();
        $this->actingAs($this->admin)->get('/railtime-app/download')->assertOk()->assertStreamedContent($this->payload);
    }

    public function test_upload_authentication_and_signature_bind_version_and_payload(): void
    {
        $this->withToken($this->clientToken)->postJson('/api/device-client/v1/releases/draft')->assertUnauthorized();
        $this->stage(version: '0.2.3')->assertUnprocessable();
        $this->stage(bytes: $this->payload.'changed')->assertUnprocessable();
        $this->stage(signature: base64_encode('invalid signature'))->assertUnprocessable();
        $this->assertNull(app(DeviceClientReleaseService::class)->draft());
    }

    public function test_revoked_clients_and_installer_only_release_cannot_access_update(): void
    {
        $this->stage()->assertOk();
        $releases = app(DeviceClientReleaseService::class);
        $releases->publishDraft(hash('sha256', $this->payload), false, $this->admin);
        $this->check('0.2.1')->assertNoContent();
        $releases->setAutomaticUpdates(hash('sha256', $this->payload), true, $this->admin);
        $this->check('0.2.1')->assertOk();
        app(DeviceDesktopService::class)->revoke(DeviceDesktopClient::query()->sole(), $this->admin);
        $this->check('0.2.1')->assertUnauthorized();
        $this->withToken('incorrect')->getJson('/api/device-client/v1/updates/windows/x86_64/0.2.1')->assertUnauthorized();
        $this->stage()->assertConflict();
    }

    private function stage(string $version = '0.2.2', ?string $bytes = null, ?string $signature = null)
    {
        $payload = $bytes ?? $this->payload;

        return $this->withToken($this->uploadToken)->withHeader('Accept', 'application/json')->post('/api/device-client/v1/releases/draft', [
            'installer' => UploadedFile::fake()->createWithContent("RailTime_{$version}_x64-setup.exe", $payload),
            'version' => $version, 'signature' => $signature ?? $this->signature, 'sha256' => hash('sha256', $payload),
        ]);
    }

    private function check(string $version)
    {
        return $this->withToken($this->clientToken)->getJson('/api/device-client/v1/updates/windows/x86_64/'.$version);
    }

    private function assign(Device $device): void
    {
        DeviceAssignment::query()->create(['device_id' => $device->id, 'user_id' => $this->employee->id, 'assigned_by' => $this->admin->id,
            'assigned_at' => now(), 'status' => 'active']);
    }

    private function pair(Device $device): string
    {
        $clients = app(DeviceDesktopService::class);
        $issued = $clients->issue($device, $this->admin, true);

        return $clients->enroll([
            'enrollment_token' => $issued['enrollment_token'], 'client_instance_id' => (string) Str::uuid(),
            'client_version' => '0.2.1', 'platform' => 'windows',
        ])['access_token'];
    }
}
