<?php

namespace Tests\Feature;

use App\Livewire\Admin\DeviceManagementSettings as SettingsPage;
use App\Livewire\Devices\DeviceManagement;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceDesktopClient;
use App\Models\Setting;
use App\Models\SupportCase;
use App\Models\SupportRemoteSession;
use App\Models\User;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use App\Services\DeviceManagement\Desktop\RemoteSupportService;
use App\Services\DeviceManagement\DeviceInventoryService;
use App\Services\DeviceManagement\DeviceManagementSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Etappe B aus dem Bericht „Geräte einrichten und zuordnen“: Eigentum am Gerät ist änderbar,
 * die RailTime-App hat einen eigenen Schalter, und ihr Zugang endet mit der Zuweisung.
 */
class DeviceOwnershipAndAppSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    private DeviceDesktopService $clients;

    private DeviceInventoryService $inventory;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        config()->set('broadcasting.default', 'null');
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin', 'status' => true, 'email_verified_at' => now()]);
        $this->employee = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $this->clients = app(DeviceDesktopService::class);
        $this->inventory = app(DeviceInventoryService::class);
    }

    public function test_ownership_changes_only_with_a_reason_and_is_logged(): void
    {
        $device = $this->windowsDevice($this->employee, 'byod');

        $result = $this->inventory->changeOwnership($device, 'corporate', 'Von der Firma gekauft, Anlagenverzeichnis 2026', $this->admin);

        $this->assertSame('corporate', $device->fresh()->ownership);
        $this->assertSame('byod', $result['previous']);
        $this->assertFalse($result['workplace_needs_confirmation']);
        $log = DB::table('activity_log')->where('description', 'device_ownership_changed')->first();
        $this->assertNotNull($log);
        $properties = json_decode($log->properties, true);
        $this->assertSame(['byod', 'corporate'], [$properties['from'], $properties['to']]);
        $this->assertSame('Von der Firma gekauft, Anlagenverzeichnis 2026', $properties['reason']);
        $this->assertSame($this->admin->id, (int) $log->causer_id);

        $this->assertInvalid(fn () => $this->inventory->changeOwnership($device->fresh(), 'byod', 'zu kurz', $this->admin), 'reason');
        $this->assertInvalid(fn () => $this->inventory->changeOwnership($device->fresh(), 'corporate', 'Nochmal dasselbe Eigentum setzen', $this->admin), 'ownership');
        $this->assertInvalid(fn () => $this->inventory->changeOwnership($device->fresh(), 'leased', 'Unbekannte Eigentumsart angeben', $this->admin), 'ownership');
        $this->assertSame('corporate', $device->fresh()->ownership);

        $this->expectException(AuthorizationException::class);
        $this->inventory->changeOwnership($device->fresh(), 'byod', 'Mitarbeiter ändert das Eigentum selbst', $this->employee);
    }

    public function test_entries_from_the_outlook_setup_keep_their_ownership(): void
    {
        $device = $this->windowsDevice($this->employee, 'byod');
        $device->forceFill(['metadata' => ['outlook_app_identity_id' => 7]])->save();

        $this->assertInvalid(fn () => $this->inventory->changeOwnership($device->fresh(), 'corporate', 'Soll ein Firmengerät werden', $this->admin), 'ownership');
        $this->assertSame('byod', $device->fresh()->ownership);
    }

    public function test_the_device_page_changes_ownership_and_asks_for_the_reason(): void
    {
        $device = $this->windowsDevice($this->employee, 'byod');
        $this->actingAs($this->admin);

        $page = Livewire::test(DeviceManagement::class)->call('selectDevice', $device->public_id)
            ->assertSee('Als Firmengerät führen')
            ->call('changeOwnership', 'corporate')
            ->assertHasErrors('ownershipReason');
        $this->assertSame('byod', $device->fresh()->ownership);

        $page->set('ownershipReason', 'Firmen-PC, vom Abgleich falsch als privat angelegt')
            ->call('changeOwnership', 'corporate')
            ->assertHasNoErrors()
            ->assertSet('ownershipReason', '')
            ->assertSee('Als Privatgerät führen');
        $this->assertSame('corporate', $device->fresh()->ownership);
    }

    public function test_the_app_switch_needs_no_connector_and_cannot_be_set_by_a_form_save(): void
    {
        $settings = app(DeviceManagementSettings::class);
        $this->assertFalse($settings->desktopClientCommandsEnabled(fresh: true));

        $this->actingAs($this->admin);
        $settings->setDesktopClientCommandsEnabled(true);
        $this->assertTrue($settings->desktopClientCommandsEnabled(fresh: true));
        // Der Schalter für Connectoren bleibt davon unberührt und verlangt weiter einen geprüften Connector.
        $this->assertFalse($settings->productionCommandsEnabled(fresh: true));
        try {
            $settings->setProductionCommandsEnabled(true);
            $this->fail('Ohne Connector darf der globale Schalter nicht öffnen.');
        } catch (InvalidArgumentException) {
            $this->assertFalse($settings->productionCommandsEnabled(fresh: true));
        }
        $this->assertSame('device-settings.desktop-switch-updated', DB::table('activity_log')->latest('id')->value('event'));

        $settings->setDesktopClientCommandsEnabled(false);
        $settings->saveDeployment([], ['desktop_client_commands_enabled' => true, 'production_commands_enabled' => true]);
        $this->assertFalse($settings->desktopClientCommandsEnabled(fresh: true));
        $this->assertFalse($settings->productionCommandsEnabled(fresh: true));
    }

    public function test_only_a_superadmin_flips_the_app_switch_on_the_settings_page(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(SettingsPage::class)->assertSee('Aufträge an die RailTime-App')
            ->call('setDesktopClientCommandsEnabled', true)->assertHasNoErrors();
        $this->assertTrue(app(DeviceManagementSettings::class)->desktopClientCommandsEnabled(fresh: true));

        $other = User::factory()->create(['role' => 'admin', 'status' => true, 'email_verified_at' => now()]);
        $this->actingAs($other);
        try {
            Livewire::test(SettingsPage::class)->call('setDesktopClientCommandsEnabled', false);
        } catch (\Throwable) {
            // Je nach Schutz bricht bereits das Einbinden der Seite ab.
        }
        $this->assertTrue(app(DeviceManagementSettings::class)->desktopClientCommandsEnabled(fresh: true));
    }

    public function test_the_sync_follows_the_app_switch_and_not_the_connector_switch(): void
    {
        $device = $this->windowsDevice($this->employee, 'corporate');
        [$client, $token] = $this->paired($device);
        $this->clients->savePolicy($client, ['allow_office_trust' => true] + $this->clients->defaults(), $this->admin);

        $this->gates(production: true, desktop: false);
        $this->sync($token)->assertOk()->assertJsonPath('policy.allow_office_trust', false);

        $this->gates(production: false, desktop: true);
        $this->sync($token)->assertOk()->assertJsonPath('policy.allow_office_trust', true);
    }

    public function test_changing_to_a_private_device_ends_the_company_rights_at_the_next_sync(): void
    {
        $device = $this->windowsDevice($this->employee, 'corporate');
        [$client, $token] = $this->paired($device);
        $this->clients->savePolicy($client, ['allow_office_trust' => true] + $this->clients->defaults(), $this->admin);
        $this->gates(production: false, desktop: true);
        $this->sync($token)->assertOk()->assertJsonPath('policy.allow_office_trust', true);

        $this->inventory->changeOwnership($device, 'byod', 'Gehört dem Mitarbeiter, war falsch erfasst', $this->admin);

        // Ohne bestätigtes Arbeitsplatzprofil arbeitet die App auf einem Privatgerät nicht weiter.
        $this->sync($token)->assertForbidden();
    }

    public function test_return_and_reassignment_end_the_app_access(): void
    {
        $device = $this->windowsDevice($this->employee, 'corporate');
        [$client, $token] = $this->paired($device);
        $this->gates(production: false, desktop: true);
        $case = SupportCase::query()->create(['user_id' => $this->employee->id, 'device_id' => $device->id, 'client_id' => $client->id,
            'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'category' => 'device', 'subject' => 'Drucker geht nicht', 'status' => 'open']);
        $session = app(RemoteSupportService::class)->request($case, $this->admin);
        $this->sync($token)->assertOk();

        $this->inventory->returnToInventory($device, $this->admin, 'Lager Büro');

        $client->refresh();
        $this->assertSame('revoked', $client->status);
        $this->assertNotNull($client->revoked_at);
        $this->assertSame('cancelled', $session->fresh()->status);
        $this->assertNotSame(200, $this->sync($token)->getStatusCode());
        $this->assertTrue(DB::table('activity_log')->where('event', 'device-desktop.revoked')->exists());

        // Der nächste Mitarbeiter bekommt ohne Handgriff unter „Desktopclients“ einen neuen Code.
        $next = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $this->inventory->assign($device->fresh(), $next, $this->admin);
        [$nextClient] = $this->paired($device->fresh());
        $this->assertSame('active', $nextClient->status);
        $this->assertSame(1, DeviceDesktopClient::query()->where('device_id', $device->id)->where('status', 'active')->count());

        // Weitergabe an einen dritten Mitarbeiter widerruft den Zugang des zweiten.
        $third = User::factory()->create(['role' => 'staff', 'status' => true, 'email_verified_at' => now()]);
        $this->inventory->assign($device->fresh(), $third, $this->admin);
        $this->assertSame('revoked', $nextClient->fresh()->status);
    }

    public function test_assigning_the_same_employee_again_keeps_the_access(): void
    {
        $device = $this->windowsDevice($this->employee, 'corporate');
        [$client] = $this->paired($device);

        $this->inventory->assign($device->fresh(), $this->employee, $this->admin);

        $this->assertSame('active', $client->fresh()->status);
    }

    private function assertInvalid(callable $action, string $key): void
    {
        try {
            $action();
            $this->fail('Erwartete Ablehnung.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function gates(bool $production, bool $desktop): void
    {
        // Nur der isolierte Testzustand; die Schutzprüfungen der Anwendung bleiben unberührt.
        Setting::setValue(DeviceManagementSettings::GROUP, DeviceManagementSettings::KEY,
            ['runtime' => ['production_commands_enabled' => $production, 'desktop_client_commands_enabled' => $desktop]]);
    }

    private function windowsDevice(User $user, string $ownership): Device
    {
        $device = Device::query()->create(['display_name' => 'PC '.Str::random(4), 'platform' => 'windows', 'serial_number' => 'SN-'.Str::random(8),
            'ownership' => $ownership, 'lifecycle_status' => 'assigned', 'management_status' => 'unmanaged']);
        DeviceAssignment::query()->create(['device_id' => $device->id, 'user_id' => $user->id,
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

    private function sync(string $token)
    {
        return $this->withToken($token)->postJson('/api/device-client/v1/sync', ['client_version' => '0.2.5',
            'capabilities' => ['notification'], 'report' => ['software_runner' => 'unavailable']]);
    }
}
