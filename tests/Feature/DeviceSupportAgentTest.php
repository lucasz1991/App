<?php

namespace Tests\Feature;

use App\Livewire\Devices\DeviceDesktopClients;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceProviderLink;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use App\Services\DeviceManagement\Desktop\DeviceSupportAgentService;
use App\Services\DeviceManagement\DeviceManagementSettings;
use App\Services\DeviceManagement\DeviceWorkplaceService;
use App\Services\DeviceManagement\WorkplaceProfileCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Stufe 5: Der Fernwartungs-Agent des eigenen MeshCentral kommt nur als freigegebene Datei mit
 * fester Prüfsumme vom RailTime-Server und nur auf Firmen-PCs, deren Richtlinie es erlaubt.
 * Diese Tests installieren nichts und sprechen mit keinem Server außerhalb der Anwendung.
 */
class DeviceSupportAgentTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER = 'support.app.rail-time.de';

    private User $admin;

    private User $employee;

    private Device $device;

    private DeviceDesktopService $clients;

    private DeviceSupportAgentService $agents;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('private');
        config()->set('broadcasting.default', 'null');
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin', 'status' => true, 'email_verified_at' => now()]);
        $this->employee = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $this->device = $this->windowsDevice('corporate');
        $this->clients = app(DeviceDesktopService::class);
        $this->agents = app(DeviceSupportAgentService::class);
        $this->gate(true);
    }

    public function test_only_an_agent_of_the_own_server_is_accepted(): void
    {
        $this->assertNull($this->agents->current());
        $this->assertFalse($this->agents->available());

        // Agent eines anderen Servers.
        $this->assertRejected(fn () => $this->agents->store($this->agentFile('mesh.example.org'), self::SERVER, false, $this->admin), 'supportAgentFile');
        // Kein Windows-Programm.
        $this->assertRejected(fn () => $this->agents->store($this->file('PK'.str_repeat('x', 70000)), self::SERVER, false, $this->admin), 'supportAgentFile');
        // Zu klein für einen Agenten.
        $this->assertRejected(fn () => $this->agents->store($this->file('MZ'.str_repeat('x', 500)), self::SERVER, false, $this->admin), 'supportAgentFile');
        // Adresse mit Schema oder Pfad.
        $this->assertRejected(fn () => $this->agents->store($this->agentFile(), 'https://'.self::SERVER.'/', false, $this->admin), 'supportAgentServer');
        $this->assertRejected(fn () => $this->agents->store($this->agentFile(), 'localhost', false, $this->admin), 'supportAgentServer');
        // Ohne lesbare Adresse nur mit ausdrücklicher Bestätigung.
        $plain = $this->file('MZ'.str_repeat("\0", 70000));
        $this->assertRejected(fn () => $this->agents->store($plain, self::SERVER, false, $this->admin), 'supportAgentFile');
        $this->assertNull($this->agents->current());
        $this->assertSame([], Storage::disk('private')->allFiles());

        $agent = $this->agents->store($this->agentFile(), ' Support.App.Rail-Time.de ', false, $this->admin);
        $this->assertSame(self::SERVER, $agent['server']);
        $this->assertTrue($agent['server_verified']);
        $this->assertTrue($this->agents->available());
        Storage::disk('private')->assertExists('device-client/support-agent/'.$agent['sha256'].'.exe');
        $this->assertSame($agent['sha256'], hash('sha256', Storage::disk('private')->get($agent['path'])));
        $this->assertSame('device-desktop.support-agent-released', DB::table('activity_log')->latest('id')->value('event'));

        $unverified = $this->agents->store($plain, self::SERVER, true, $this->admin);
        $this->assertFalse($unverified['server_verified']);
        $this->assertSame($unverified['sha256'], $this->agents->current()['sha256']);
    }

    public function test_only_a_superadmin_releases_or_withdraws_the_agent(): void
    {
        $other = User::factory()->create(['role' => 'admin', 'status' => true, 'email_verified_at' => now()]);
        $this->assertFalse($this->agents->canManage($other));
        $this->assertFalse($this->agents->canManage(null));
        try {
            $this->agents->store($this->agentFile(), self::SERVER, false, $other);
            $this->fail('Nur ein Superadmin gibt den Agenten frei.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->agents->store($this->agentFile(), self::SERVER, false, $this->admin);
        try {
            $this->agents->withdraw($other);
            $this->fail('Nur ein Superadmin beendet die Verteilung.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertTrue($this->agents->available());

        $this->agents->withdraw($this->admin);
        $this->assertNull($this->agents->current());
        $this->assertSame('device-desktop.support-agent-withdrawn', DB::table('activity_log')->latest('id')->value('event'));
    }

    public function test_the_sync_names_the_agent_only_for_allowed_company_pcs_that_know_it(): void
    {
        [$client, $token] = $this->paired($this->device);
        $agent = $this->agents->store($this->agentFile(), self::SERVER, false, $this->admin);

        // Der Server nennt die Fähigkeit; eine ältere App meldet sie nicht und erfährt nichts.
        $old = $this->sync($token, ['notification'])->assertOk();
        $this->assertContains('support_agent', $old->json('features'));
        $this->assertArrayNotHasKey('support_agent', $old->json());

        // Ohne Recht in der Richtlinie: zurücknehmen.
        $this->sync($token)->assertOk()->assertJsonPath('policy.allow_remote_support', false)
            ->assertJsonPath('support_agent', ['state' => 'absent']);

        $this->allow($client);
        $this->sync($token)->assertOk()->assertJsonPath('policy.allow_remote_support', true)
            ->assertJsonPath('support_agent', ['state' => 'present', 'sha256' => $agent['sha256'], 'size' => $agent['size'], 'server' => self::SERVER]);

        // Schalter für die RailTime-App zu: der Server sagt nichts, die App lässt alles, wie es ist.
        $this->gate(false);
        $closed = $this->sync($token)->assertOk()->assertJsonPath('policy.allow_remote_support', false);
        $this->assertArrayNotHasKey('support_agent', $closed->json());
        $this->gate(true);

        // Verteilung beendet: zurücknehmen.
        $this->agents->withdraw($this->admin);
        $this->sync($token)->assertOk()->assertJsonPath('support_agent', ['state' => 'absent']);
    }

    public function test_the_download_serves_exactly_the_released_file_to_an_allowed_pc(): void
    {
        [$client, $token] = $this->paired($this->device);
        $agent = $this->agents->store($this->agentFile(), self::SERVER, false, $this->admin);
        $url = '/api/device-client/v1/support-agent/';

        // Ohne Recht in der Richtlinie gibt es die Datei nicht.
        $this->withToken($token)->get($url.$agent['sha256'])->assertNotFound();
        $this->allow($client);

        $download = $this->withToken($token)->get($url.$agent['sha256'])->assertOk();
        $this->assertSame($agent['sha256'], hash('sha256', $download->streamedContent()));
        $this->assertSame($agent['sha256'], $download->headers->get('X-RailTime-Sha256'));
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));

        $this->withToken($token)->get($url.str_repeat('a', 64))->assertNotFound();
        $this->withToken('rtdc_'.Str::random(60))->get($url.$agent['sha256'])->assertStatus(401);
        $this->get($url.$agent['sha256'], ['Authorization' => ''])->assertStatus(401);
        $this->gate(false);
        $this->withToken($token)->get($url.$agent['sha256'])->assertNotFound();
    }

    public function test_remote_support_is_a_right_for_company_pcs_only(): void
    {
        [$client] = $this->paired($this->device);
        $this->allow($client);
        $this->assertTrue($client->fresh()->policy['allow_remote_support']);

        // Ein Gerät, das nachträglich als Privatgerät geführt wird, bekommt das Recht nicht mehr.
        $private = $this->windowsDevice('corporate');
        [$privateClient] = $this->paired($private);
        $private->update(['ownership' => 'byod']);
        $workplaces = app(DeviceWorkplaceService::class);
        $profile = $workplaces->configure($private, 'byod_managed', $this->admin);
        $workplaces->accept($private, $this->employee, $profile->revision, WorkplaceProfileCatalog::hash('byod_managed'), true);
        $this->assertRejected(fn () => $this->clients->savePolicy($privateClient,
            array_replace($this->clients->defaults(), ['allow_remote_support' => true]), $this->admin), 'allow_remote_support');
        $this->assertFalse($privateClient->fresh()->policy['allow_remote_support'] ?? false);

        // Ältere Formulare ohne den Schlüssel bleiben gültig und schalten nichts frei.
        $defaults = $this->clients->defaults();
        unset($defaults['allow_remote_support']);
        $this->clients->savePolicy($client->fresh(), $defaults, $this->admin);
        $this->assertFalse($client->fresh()->policy['allow_remote_support']);
    }

    public function test_the_reported_state_is_shown_and_the_node_is_linked_by_an_admin(): void
    {
        [$client, $token] = $this->paired($this->device);
        $agent = $this->agents->store($this->agentFile(), self::SERVER, false, $this->admin);
        $this->allow($client);
        $this->assertNull($this->agents->reported($client->fresh()));

        // Der Agent legt seine Kennung hexadezimal ab; MeshCentral zeigt sie in eigener Schreibweise.
        $binary = random_bytes(48);
        $expected = strtr(base64_encode($binary), ['+' => '@', '/' => '$']);
        $this->sync($token, null, ['state' => 'installed', 'running' => true, 'sha256' => $agent['sha256'], 'node_id' => bin2hex($binary)])->assertOk();
        $report = $this->agents->reported($client->fresh());
        $this->assertSame(['state' => 'installed', 'running' => true, 'managed' => true, 'node_id' => $expected], $report);
        $this->assertSame(64, strlen($expected));
        $this->assertSame($expected, $this->agents->nodeId($expected));
        $this->assertNull($this->agents->nodeId('node//'.$expected));
        $this->assertNull($this->agents->nodeId('../etc/passwd'));

        // Unbekannte Zustände und fremde Zeichen nimmt der Abgleich nicht an.
        $this->sync($token, null, ['state' => 'installed', 'node_id' => '<script>'])->assertStatus(422);
        $this->sync($token, null, ['state' => 'running'])->assertStatus(422);
        $this->sync($token, null, ['state' => 'installed', 'path' => 'C:\\x'])->assertStatus(422);

        $this->assertDatabaseCount('device_provider_links', 0);
        Livewire::actingAs($this->admin)->test(DeviceDesktopClients::class)
            ->call('selectClient', $client->public_id)->assertSee('Gemeldete Kennung verknüpfen')
            ->call('linkSupportNode')->assertHasNoErrors();
        $this->assertDatabaseHas('device_provider_links', ['device_id' => $this->device->id, 'provider' => 'meshcentral',
            'role' => DeviceProviderLink::ROLE_SUPPORT, 'external_device_id' => $expected]);

        // Eine später abweichende Meldung ersetzt die Verknüpfung nicht still.
        $this->sync($token, null, ['state' => 'installed', 'running' => true, 'node_id' => bin2hex(random_bytes(48))])->assertOk();
        try {
            Livewire::actingAs($this->admin)->test(DeviceDesktopClients::class)
                ->call('selectClient', $client->public_id)->call('linkSupportNode')->assertHasErrors();
        } catch (ValidationException) {
            // Abgelehnt, bevor die Seite antwortet.
        }
        $this->assertSame($expected, DeviceProviderLink::query()->where('device_id', $this->device->id)->value('external_device_id'));
    }

    public function test_the_page_takes_the_agent_from_a_superadmin_and_ends_the_distribution(): void
    {
        $upload = UploadedFile::fake()->createWithContent('meshagent64-RailTime.exe', file_get_contents($this->agentFile()));
        $page = Livewire::actingAs($this->admin)->test(DeviceDesktopClients::class)->assertSee('Fernwartung')
            ->set('supportAgentFile', $upload)->call('uploadSupportAgent')->assertHasErrors('supportAgentServer');
        $this->assertNull($this->agents->current());

        $page->set('supportAgentServer', self::SERVER)->call('uploadSupportAgent')->assertHasNoErrors()->assertSee(self::SERVER);
        $this->assertTrue($this->agents->available());

        $page->call('withdrawSupportAgent')->assertHasNoErrors();
        $this->assertNull($this->agents->current());

        $other = User::factory()->create(['role' => 'admin', 'status' => true, 'email_verified_at' => now()]);
        Livewire::actingAs($other)->test(DeviceDesktopClients::class)
            ->set('supportAgentFile', UploadedFile::fake()->createWithContent('meshagent64.exe', file_get_contents($this->agentFile())))
            ->set('supportAgentServer', self::SERVER)->call('uploadSupportAgent')->assertForbidden();
        $this->assertNull($this->agents->current());
    }

    private function assertRejected(callable $action, string $key): void
    {
        try {
            $action();
            $this->fail('Erwartete Ablehnung.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function allow($client): void
    {
        $this->clients->savePolicy($client->fresh(), array_replace($this->clients->defaults(), ['allow_remote_support' => true]), $this->admin);
    }

    private function gate(bool $desktop): void
    {
        // Nur der isolierte Testzustand; der Schalter für Connectoren bleibt zu.
        Setting::setValue(DeviceManagementSettings::GROUP, DeviceManagementSettings::KEY,
            ['runtime' => ['production_commands_enabled' => false, 'desktop_client_commands_enabled' => $desktop]]);
    }

    /** Nachbildung eines Agenten: Windows-Kennung „MZ“ und die Zeile, die MeshCentral beim Herunterladen einträgt. */
    private function agentFile(string $server = self::SERVER): string
    {
        return $this->file('MZ'.str_repeat("\0", 70000)."\r\nMeshName=RailTime Pilot\r\nMeshServer=wss://{$server}:443/agent.ashx\r\n".random_bytes(16));
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rta');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    private function windowsDevice(string $ownership): Device
    {
        $device = Device::query()->create(['display_name' => 'PC '.Str::random(4), 'platform' => 'windows', 'serial_number' => 'SN-'.Str::random(8),
            'ownership' => $ownership, 'lifecycle_status' => 'assigned', 'management_status' => 'unmanaged']);
        DeviceAssignment::query()->create(['device_id' => $device->id, 'user_id' => $this->employee->id,
            'assigned_by' => $this->admin->id, 'assigned_at' => now(), 'status' => 'active']);

        return $device;
    }

    private function paired(Device $device): array
    {
        $issued = $this->clients->issue($device, $this->admin, true);
        $enrolled = $this->clients->enroll(['enrollment_token' => $issued['enrollment_token'], 'client_instance_id' => (string) Str::uuid(),
            'client_version' => '0.2.5', 'platform' => 'windows', 'device_name' => 'Reported host']);

        return [$issued['client']->fresh(), $enrolled['access_token']];
    }

    private function sync(string $token, ?array $capabilities = null, ?array $agentReport = null)
    {
        $report = ['software_runner' => 'unavailable'];
        if ($agentReport !== null) {
            $report['support_agent'] = $agentReport;
        }

        return $this->withToken($token)->postJson('/api/device-client/v1/sync', ['client_version' => '0.2.5',
            'capabilities' => $capabilities ?? ['notification', 'support_agent'], 'report' => $report]);
    }
}
