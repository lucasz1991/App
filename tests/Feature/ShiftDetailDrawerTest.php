<?php

namespace Tests\Feature;

use App\Livewire\Operations\ShiftManagement;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Support\Operations\OperationsPages;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class ShiftDetailDrawerTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private User $admin;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        config(['app.timezone' => 'UTC', 'operations.display_timezone' => 'Europe/Berlin']);
        $this->travelTo(now()->setDate(2027, 5, 12)->startOfDay());
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $customer = Customer::create(['company_name' => 'Testkorridor', 'is_active' => true]);
        $order = Order::create([
            'customer_id' => $customer->id, 'title' => 'Korridorleistung', 'service_type' => 'Tf',
            'status' => 'confirmed', 'priority' => 'normal', 'timezone' => 'Europe/Berlin',
            'starts_at' => '2027-05-10 00:00:00', 'ends_at' => '2027-05-20 23:00:00',
            'required_staff' => 3, 'created_by' => $this->admin->id,
        ]);
        $this->shift = Shift::create([
            'order_id' => $order->id, 'title' => 'Detaildienst', 'role_name' => 'Tf',
            'timezone' => 'Europe/Berlin', 'starts_at' => '2027-05-12 08:00:00',
            'ends_at' => '2027-05-12 16:00:00', 'required_staff' => 1, 'status' => 'open',
            'location_name' => 'Hamburg', 'created_by' => $this->admin->id,
        ]);
    }

    public function test_opening_details_keeps_the_current_planning_context_without_redirect_or_data_changes(): void
    {
        $original = $this->shift->fresh()->getRawOriginal();

        Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('setView', 'table')
            ->set('rangeFrom', '2027-05-17')->set('rangeTo', '2027-05-18')
            ->set('orderFilter', (string) $this->shift->order_id)
            ->set('statusFilter', 'draft')->set('attentionFilter', 'unpublished')
            ->set('search', 'Nicht sichtbarer Dienst')
            ->call('openDetails', $this->shift->id)
            ->assertNoRedirect()
            ->assertSet('detailOpen', true)
            ->assertSet('selectedShiftId', $this->shift->id)
            ->assertSet('viewMode', 'table')
            ->assertSet('rangeFrom', '2027-05-17')->assertSet('rangeTo', '2027-05-18')
            ->assertSet('orderFilter', (string) $this->shift->order_id)
            ->assertSet('statusFilter', 'draft')->assertSet('attentionFilter', 'unpublished')
            ->assertSet('search', 'Nicht sichtbarer Dienst')
            ->assertViewHas('selectedShift', fn ($selected) => $selected->is($this->shift));

        $this->assertSame($original, $this->shift->fresh()->getRawOriginal());
    }

    public function test_detail_requests_reauthorize_after_the_component_was_mounted(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class);
        $employee = User::factory()->create(['role' => 'staff', 'status' => true]);
        $this->actingAs($employee);

        $component->call('openDetails', $this->shift->id)->assertForbidden();
    }

    public function test_disabled_administrators_cannot_request_shift_details(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class);
        $this->admin->update(['status' => false]);
        $this->actingAs($this->admin->fresh());

        $component->call('openDetails', $this->shift->id)->assertForbidden();
    }

    public function test_missing_shift_is_not_treated_as_successfully_loaded_details(): void
    {
        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('openDetails', $this->shift->id + 999);
    }

    public function test_deleted_shift_is_not_treated_as_successfully_loaded_details(): void
    {
        $id = $this->shift->id;
        $this->shift->delete();
        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('openDetails', $id);
    }

    public function test_existing_shift_deep_link_still_opens_the_detail_panel(): void
    {
        Livewire::actingAs($this->admin)->withQueryParams(['shift' => $this->shift->id])
            ->test(ShiftManagement::class)
            ->assertNoRedirect()
            ->assertSet('detailOpen', true)
            ->assertSet('selectedShiftId', $this->shift->id)
            ->assertSet('viewMode', 'timeline');
    }

    public function test_table_and_card_details_use_the_locally_controlled_drawer_and_its_own_loader(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class);

        foreach (['table', 'day'] as $view) {
            $component->call('setView', $view);
            $document = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            try {
                $document->loadHTML($component->html());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $xpath = new \DOMXPath($document);
            $root = $xpath->query('//*[@data-operations-shift-management]')->item(0);
            $this->assertSame('rtShiftDetailDrawer', $root->getAttribute('x-data'));
            $this->assertStringContainsString('openShiftDetail(', $root->getAttribute('x-on:operations-shift-detail-request.window'));

            $drawer = $xpath->query("//*[starts-with(@id, 'shift-plan-detail-') and @data-rt-modal-shell]")->item(0);
            $this->assertNotNull($drawer);
            $wrapper = $xpath->query('ancestor::*[@x-init][1]', $drawer)->item(0);
            $this->assertNotNull($wrapper, substr($document->saveHTML($drawer->parentNode->parentNode), 0, 900));
            $this->assertStringContainsString("\$watch('detailVisible'", $wrapper->getAttribute('x-init'));
            $this->assertStringContainsString("\$watch('show'", $wrapper->getAttribute('x-init'));
            $content = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' rt-modal-content ')]", $drawer)->item(0);
            $this->assertNotNull($content);
            $this->assertFalse($content->hasAttribute('data-rt-modal-body'));
            $this->assertSame(1, $xpath->query('.//*[@data-shift-detail-loading]', $content)->length);
            $this->assertSame(1, $xpath->query('.//*[@data-shift-detail-error]', $content)->length);

            $triggerClass = $view === 'table' ? 'rt-table-record__title' : 'rt-disposition-shift';
            $trigger = $xpath->query("//button[contains(concat(' ', normalize-space(@class), ' '), ' {$triggerClass} ')]")->item(0);
            $this->assertNotNull($trigger);
            $this->assertStringContainsString('operations-shift-detail-request', $trigger->getAttribute('x-on:click'));
            $this->assertFalse($trigger->hasAttribute('wire:click'));
        }
    }

    public function test_editing_from_the_detail_panel_keeps_the_shift_open_and_returns_after_cancel_and_save(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('openDetails', $this->shift->id)
            ->call('editShift', $this->shift->id)
            ->assertSet('formOpen', true)->assertSet('detailOpen', true)
            ->assertSeeHtml('data-panel-mode="form"')
            ->call('closeShiftForm')
            ->assertSet('formOpen', false)->assertSet('detailOpen', true)
            ->assertSet('editingShiftId', null)
            ->assertDontSeeHtml('data-panel-mode="form"');

        $component->call('editShift', $this->shift->id)
            ->set('title', 'Detaildienst geändert')
            ->call('saveShift')
            ->assertHasNoErrors()
            ->assertSet('formOpen', false)->assertSet('detailOpen', true)
            ->assertSet('selectedShiftId', $this->shift->id)
            ->assertSee('Detaildienst geändert');

        $this->assertSame('Detaildienst geändert', $this->shift->fresh()->title);
    }

    public function test_closing_a_new_shift_form_does_not_open_a_detail(): void
    {
        Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('createShift')
            ->assertSet('formOpen', true)->assertSet('detailOpen', false)
            ->assertSeeHtml('data-panel-mode="form"')
            ->call('closeShiftForm')
            ->assertSet('formOpen', false)->assertSet('detailOpen', false);
    }

    public function test_form_errors_mark_their_tab_and_switch_to_it(): void
    {
        Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('openDetails', $this->shift->id)
            ->call('editShift', $this->shift->id)
            ->set('endsAt', '2027-05-12T07:00')
            ->call('saveShift')
            ->assertHasErrors('endsAt')
            ->assertSet('formOpen', true)->assertSet('detailOpen', true)
            ->assertSeeHtml("x-init=\"tab = 'time'\"")
            ->assertSeeHtml('rt-ops-panel__alert');
    }

    public function test_opening_a_shift_drops_validation_errors_left_by_a_closed_form(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('createShift')
            ->call('saveShift')
            ->assertHasErrors('title');

        // Clientseitig per Esc geschlossen: der Server erfährt formOpen=false erst mit der nächsten Anfrage.
        $component->set('formOpen', false)
            ->call('openDetails', $this->shift->id)
            ->assertHasNoErrors();
    }

    public function test_overview_states_time_and_place_as_text_in_display_timezone_and_keeps_the_map_collapsed(): void
    {
        $this->shift->update([
            // The UTC date is still the 12th, while the complete shift falls on the 13th in Berlin.
            'starts_at' => CarbonImmutable::parse('2027-05-12 22:30:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2027-05-13 21:30:00', 'UTC'),
            'location_name' => null,
        ]);
        $this->shift->order->update(['location_name' => 'Betriebshof', 'city' => 'München', 'country' => 'DE']);

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('openDetails', $this->shift->id)
            ->assertViewHas('selectedShift', fn (Shift $shift) => $shift->relationLoaded('order'));
        $xpath = $this->panelXPath($component->html());
        $overview = $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="overview"]')->item(0);
        $this->assertNotNull($overview);

        // Phase 6: Zeit und Ort stehen als zwei Textzeilen da – kein Monatskalender mehr in der Übersicht.
        $this->assertSame(0, $xpath->query('.//figure[contains(concat(" ", normalize-space(@class), " "), " rt-event-mini-calendar ")]', $overview)->length);
        $whenWhere = $xpath->query('.//*[@data-shift-overview-when-where]', $overview)->item(0);
        $this->assertNotNull($whenWhere);
        $time = $xpath->query('.//time[@data-shift-overview-time]', $whenWhere)->item(0);
        $this->assertNotNull($time);
        $this->assertStringContainsString('13.05.2027 · 00:30–23:30', $time->textContent);
        $this->assertStringNotContainsString('12.05.2027', $whenWhere->textContent);
        $this->assertStringContainsString('23 Std.', $whenWhere->textContent);
        $place = $xpath->query('.//*[@data-shift-overview-place]', $whenWhere)->item(0);
        $this->assertNotNull($place);
        $this->assertSame('Betriebshof', trim($place->textContent));
        $this->assertStringContainsString('München', $whenWhere->textContent);
        $this->assertStringContainsString('Stadtmitte · ungefähr', $whenWhere->textContent);

        // Die Karte bleibt erreichbar, aber eingeklappt.
        $map = $xpath->query('.//details[@data-shift-detail-map]', $whenWhere)->item(0);
        $this->assertNotNull($map);
        $this->assertFalse($map->hasAttribute('open'));
        $this->assertStringContainsString('Karte anzeigen', $xpath->query('./summary', $map)->item(0)->textContent);
        $this->assertSame(1, $xpath->query('.//figure[@data-map-state="located"]//*[@data-location-marker]', $map)->length);
    }

    public function test_overview_lists_the_crew_first_with_names_and_response_state(): void
    {
        $this->shift->update(['required_staff' => 3]);
        $confirmed = User::factory()->create(['name' => 'Carla Bestätigt', 'role' => 'staff', 'status' => true]);
        $requested = User::factory()->create(['name' => 'Rolf Angefragt', 'role' => 'staff', 'status' => true]);
        $declined = User::factory()->create(['name' => 'Dora Abgelehnt', 'role' => 'staff', 'status' => true]);
        $respondedAt = CarbonImmutable::parse('2027-05-10 14:12:00');
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $requested->id, 'status' => 'requested', 'assigned_by' => $this->admin->id]);
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $confirmed->id, 'status' => 'confirmed', 'assigned_by' => $this->admin->id, 'responded_at' => $respondedAt]);
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $declined->id, 'status' => 'declined', 'assigned_by' => $this->admin->id]);

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id);
        $xpath = $this->panelXPath($component->html());
        $overview = $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="overview"]')->item(0);
        $this->assertNotNull($overview);

        // Die Besetzung ist der erste Abschnitt der Übersicht, vor Zeit & Ort und Auftrag.
        $groups = $xpath->query('./section', $overview);
        $this->assertTrue($groups->item(0)->hasAttribute('data-shift-overview-crew'));
        $this->assertTrue($groups->item(1)->hasAttribute('data-shift-overview-when-where'));
        $this->assertTrue($groups->item(2)->hasAttribute('data-shift-parent-context'));

        $crew = $groups->item(0);
        $text = preg_replace('/\s+/', ' ', $crew->textContent);
        $this->assertStringContainsString('2 von 3 eingeplant', $text);
        $people = $xpath->query('.//li[@data-state]', $crew);
        $this->assertSame(['confirmed', 'requested', 'open'], array_map(fn ($node) => $node->getAttribute('data-state'), iterator_to_array($people)));
        // Stand der Antwort mit Zeitpunkt in der Anzeige-Zeitzone.
        $shown = $respondedAt->setTimezone('Europe/Berlin');
        $this->assertStringContainsString('Carla Bestätigt', $people->item(0)->textContent);
        $this->assertStringContainsString('bestätigt am '.$shown->format('d.m.').' um '.$shown->format('H:i'), $people->item(0)->textContent);
        $this->assertStringContainsString('Rolf Angefragt', $people->item(1)->textContent);
        $this->assertStringContainsString('angefragt · Antwort offen', $people->item(1)->textContent);
        $this->assertStringContainsString('1 Platz offen', $people->item(2)->textContent);
        // Abgelehnte belegen keinen Platz – sie stehen im Reiter Besetzung, nicht in der Übersicht.
        $this->assertStringNotContainsString('Dora Abgelehnt', $text);
        $this->assertSame(1, $xpath->query('.//button[@data-shift-overview-staffing]', $crew)->length);
    }

    public function test_detail_footer_carries_the_labelled_edit_action_and_the_header_only_closes(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id);
        $xpath = $this->panelXPath($component->html());
        $detail = $xpath->query('//*[@data-panel-mode="detail"]')->item(0);
        $this->assertNotNull($detail);

        // Kopf: Art als Kennwort, Kennzeile und Status; als Aktion nur „Schließen“.
        $header = $xpath->query('.//header[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__header--keyed ")]', $detail)->item(0);
        $this->assertNotNull($header);
        $this->assertSame('Schicht', trim($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__eyebrow ")]', $header)->item(0)->textContent));
        $this->assertSame(1, $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__keyline ")]', $header)->length);
        $this->assertSame(1, $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__status ")]', $header)->length);
        $this->assertSame(0, $xpath->query('.//*[@data-shift-detail-edit]', $header)->length);
        $this->assertSame(1, $xpath->query('.//button[@data-dialog-close]', $header)->length);

        // Fuß: „Bearbeiten“ als beschrifteter Hauptknopf, ganz rechts.
        $actions = $xpath->query('.//footer[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__footer--linked ")]/*[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__footer-actions ")]', $detail)->item(0);
        $this->assertNotNull($actions);
        $buttons = $xpath->query('./button', $actions);
        $edit = $buttons->item($buttons->length - 1);
        $this->assertTrue($edit->hasAttribute('data-shift-detail-edit'));
        $this->assertSame('editShift('.$this->shift->id.')', $edit->getAttribute('wire:click'));
        $this->assertSame('Bearbeiten', trim($edit->textContent));
        $this->assertSame('Schließen', trim($buttons->item($buttons->length - 2)->textContent));
    }

    public function test_overview_does_not_invent_a_map_marker_for_an_unknown_shift_location(): void
    {
        $this->shift->update(['location_name' => 'Einsatzstelle ohne Ortsangabe']);
        $this->shift->order->update(['location_name' => 'Betriebshof', 'city' => 'Hamburg', 'country' => 'DE']);

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id);
        $xpath = $this->panelXPath($component->html());
        $map = $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="overview"]//figure[@data-map-state]')->item(0);
        $this->assertNotNull($map);
        $this->assertSame('unknown', $map->getAttribute('data-map-state'));
        $this->assertSame(0, $xpath->query('.//*[@data-location-marker]', $map)->length);
        $this->assertStringContainsString('Einsatzstelle ohne Ortsangabe', $map->textContent);
    }

    public function test_grouped_and_timeline_drawers_show_the_parent_and_total_sibling_shifts_outside_current_filters(): void
    {
        $order = $this->shift->order;
        $outsidePeriod = $this->shift->replicate(['public_id']);
        $outsidePeriod->forceFill(['title' => 'Weitere Woche', 'starts_at' => '2027-05-19 08:00:00', 'ends_at' => '2027-05-19 16:00:00'])->save();
        $cancelled = $this->shift->replicate(['public_id']);
        $cancelled->forceFill(['title' => 'Stornierte Schicht', 'status' => 'cancelled'])->save();
        $deleted = $this->shift->replicate(['public_id']);
        $deleted->save();
        $deleted->delete();
        $otherOrder = $order->replicate(['public_id', 'order_number']);
        $otherOrder->title = 'Anderer Auftrag';
        $otherOrder->save();
        $unrelated = $this->shift->replicate(['public_id']);
        $unrelated->order_id = $otherOrder->id;
        $unrelated->save();
        $before = $order->fresh()->getRawOriginal();

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->set('rangeFrom', '2027-05-12')->set('rangeTo', '2027-05-12');
        foreach (['orders', 'timeline'] as $view) {
            $component->call('setView', $view)->call('openDetails', $this->shift->id)
                ->assertNoRedirect()
                ->assertViewHas('selectedShift', fn (Shift $shift) => $shift->order->is($order) && (int) $shift->order->shifts_count === 3)
                ->assertViewHas('shifts', fn ($shifts) => $shifts->every(fn (Shift $shift) => ! array_key_exists('shifts_count', $shift->order->getAttributes())));
            $xpath = $this->panelXPath($component->html());
            $context = $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="overview"]//*[@data-shift-parent-context]')->item(0);
            $this->assertNotNull($context);
            foreach (['Auftrag / Leistung', $order->title, $order->order_number, 'Testkorridor', '3 Schichten insgesamt'] as $label) {
                $this->assertStringContainsString($label, preg_replace('/\s+/', ' ', $context->textContent));
            }
            $this->assertSame(1, $xpath->query('//*[@data-shift-parent-context]')->length);
        }
        $this->assertSame($before, $order->fresh()->getRawOriginal());
    }

    public function test_parent_links_use_native_authorized_destinations_and_parent_values_are_escaped(): void
    {
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        $order = $this->shift->order;
        $order->update(['title' => '<img src=x onerror=alert(1)>', 'order_number' => '<script>Auftrag</script>']);
        $order->customer->update(['company_name' => '<svg onload=alert(2)>']);

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id);
        $xpath = $this->panelXPath($component->html());
        $context = $xpath->query('//*[@data-shift-parent-context]')->item(0);
        $this->assertNotNull($context);
        foreach ([$order->title, $order->order_number, '<svg onload=alert(2)>', '1 Schicht insgesamt'] as $label) {
            $this->assertStringContainsString($label, preg_replace('/\s+/', ' ', $context->textContent));
        }
        $this->assertSame(0, $xpath->query('.//img | .//script | .//svg', $context)->length);
        foreach ([
            'data-shift-parent-order-link' => ['view' => 'orders', 'section' => 'overview', 'order' => $order->id],
            'data-shift-parent-shifts-link' => ['view' => 'shifts', 'section' => 'plan', 'order' => $order->id],
        ] as $attribute => $parameters) {
            // Phase 6: Verweise stehen im Fuß des Fensters (links), nicht mehr im Auftragsblock.
            $this->assertSame(0, $xpath->query('.//a', $context)->length);
            $link = $xpath->query('//*[@data-panel-mode="detail"]//footer//nav[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__footer-links ")]//a[@'.$attribute.']')->item(0);
            $this->assertNotNull($link);
            $this->assertSame(OperationsPages::url('cases', $parameters), $link->getAttribute('href'));
            $this->assertTrue($link->hasAttribute('wire:navigate'));
        }
    }

    public function test_parent_context_avoids_links_when_native_workspace_is_unavailable_or_parent_was_deleted(): void
    {
        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id)
            ->assertViewHas('nativeOperations', false);
        $xpath = $this->panelXPath($component->html());
        $context = $xpath->query('//*[@data-shift-parent-context]')->item(0);
        $this->assertNotNull($context);
        $this->assertStringContainsString('Korridorleistung', $context->textContent);
        $this->assertSame(0, $xpath->query('.//a', $context)->length);
        $this->assertSame(0, $xpath->query('//*[@data-panel-mode="detail"]//footer//a')->length);

        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        $this->shift->order->delete();
        $component->call('openDetails', $this->shift->id)->assertViewHas('nativeOperations', true)
            ->assertViewHas('selectedShift', fn (Shift $shift) => $shift->order === null);
        $xpath = $this->panelXPath($component->html());
        $context = $xpath->query('//*[@data-shift-parent-context]')->item(0);
        $this->assertNotNull($context);
        $this->assertStringContainsString('Zugehöriger Auftrag nicht verfügbar.', $context->textContent);
        $this->assertSame(0, $xpath->query('.//a', $context)->length);
        $this->assertSame(0, $xpath->query('//*[@data-panel-mode="detail"]//footer//a')->length);
        $this->assertStringNotContainsString('Schichten insgesamt', $context->textContent);
    }

    public function test_native_staffing_and_feedback_share_one_tab_with_existing_assignment_actions(): void
    {
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        $this->shift->forceFill(['revision' => 1, 'published_revision' => 1, 'required_staff' => 3])->save();
        $assignments = collect(['requested', 'confirmed', 'declined', 'cancelled'])->mapWithKeys(function (string $status): array {
            $assignment = ShiftAssignment::create([
                'shift_id' => $this->shift->id,
                'user_id' => User::factory()->create(['role' => 'staff', 'status' => true])->id,
                'status' => $status, 'assigned_by' => $this->admin->id,
            ]);
            $assignment->forceFill(['plan_revision' => 1])->save();

            return [$status => $assignment];
        });

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)->call('openDetails', $this->shift->id);
        $xpath = $this->panelXPath($component->html());
        $tabs = $xpath->query('//*[@data-panel-mode="detail"]//*[@role="tablist"]')->item(0);
        $this->assertNotNull($tabs);
        $staffingTab = $xpath->query('.//*[@data-panel-tab="staffing"]', $tabs)->item(0);
        $this->assertNotNull($staffingTab);
        $this->assertStringContainsString('Besetzung & Rückmeldungen', $staffingTab->textContent);
        $this->assertStringContainsString('2/3', $staffingTab->textContent);
        $this->assertSame(0, $xpath->query('.//*[@data-panel-tab="feedback"]', $tabs)->length);
        $this->assertSame(0, $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="feedback"]')->length);

        $staffing = $xpath->query('//*[@data-panel-mode="detail"]//*[@data-panel-section="staffing"]')->item(0);
        $this->assertNotNull($staffing);
        $this->assertStringContainsString('Rückmeldungen', $staffing->textContent);
        $this->assertStringContainsString('2 von 3 Plätzen reserviert', $staffing->textContent);
        $this->assertStringContainsString('1 Platz zu besetzen', $staffing->textContent);
        foreach (['Angefragt', 'Bestätigt', 'Abgelehnt', 'Noch nicht geöffnet', 'Mitarbeitende finden'] as $label) {
            $this->assertStringContainsString($label, $staffing->textContent);
        }
        foreach (['requested', 'confirmed'] as $status) {
            $this->assertSame(1, $xpath->query('.//button[@*[name()="wire:click"]="removeAssignment('.$assignments[$status]->id.')"]', $staffing)->length);
        }
        foreach (['declined', 'cancelled'] as $status) {
            $this->assertSame(0, $xpath->query('.//button[@*[name()="wire:click"]="removeAssignment('.$assignments[$status]->id.')"]', $staffing)->length);
        }
        $this->assertSame(0, $xpath->query('.//button[@*[name()="wire:click"]="assignEmployee"]', $staffing)->length);
        $this->assertSame(0, $xpath->query('.//*[@id="assignment-employee"]', $staffing)->length);
        $this->assertSame(1, $xpath->query('.//button[@*[name()="wire:click"]="loadStaffingCandidates"]', $staffing)->length);
        $this->assertStringContainsString('Eignung wird geprüft', $staffing->textContent);
    }

    public function test_legacy_staffing_keeps_its_single_label_and_removal_action_without_native_feedback(): void
    {
        // The minimal isolated fixture deliberately omits the native operations extension.
        $assignment = ShiftAssignment::create([
            'shift_id' => $this->shift->id,
            'user_id' => User::factory()->create(['role' => 'staff', 'status' => true])->id,
            'status' => 'confirmed', 'assigned_by' => $this->admin->id,
        ]);

        $component = Livewire::actingAs($this->admin)->test(ShiftManagement::class)
            ->call('setView', 'table')->call('openDetails', $this->shift->id)
            ->assertViewHas('nativeOperations', false);
        $xpath = $this->panelXPath($component->html());
        $detail = $xpath->query('//*[@data-panel-mode="detail"]')->item(0);
        $this->assertNotNull($detail);
        $tab = $xpath->query('.//*[@data-panel-tab="staffing"]', $detail)->item(0);
        $this->assertNotNull($tab);
        $this->assertStringContainsString('Besetzung', $tab->textContent);
        $this->assertStringNotContainsString('Rückmeldungen', $detail->textContent);
        $this->assertSame(0, $xpath->query('.//*[@data-panel-tab="feedback" or @data-panel-section="feedback"]', $detail)->length);
        $staffing = $xpath->query('.//*[@data-panel-section="staffing"]', $detail)->item(0);
        $this->assertNotNull($staffing);
        $this->assertSame(1, $xpath->query('.//button[@*[name()="wire:click"]="removeAssignment('.$assignment->id.')"]', $staffing)->length);
        $this->assertSame(1, $xpath->query('.//button[@*[name()="wire:click"]="assignEmployee"]', $staffing)->length);
    }

    private function panelXPath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new \DOMXPath($document);
    }
}
