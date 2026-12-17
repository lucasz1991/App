<?php

namespace Tests\Feature;

use App\Livewire\Operations\PlanningEnhancements;
use App\Models\AvailabilityPeriod;
use App\Models\Customer;
use App\Models\OperationsRuleProfile;
use App\Models\Order;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Services\Operations\PlanningCapacityService;
use App\Support\Operations\OperationsPages;
use App\Support\Operations\PlanningOverview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

/**
 * Phase 4 „Ressourcen“: Filterzeile, Kennzahlen und Dienstliste von „Bedarf & Kapazität“
 * sowie die Kennzahlen der Übersicht „Ressourcen & Kapazität“.
 */
class PlanningCapacityOverviewTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private User $manager;

    private User $anna;

    private User $ben;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        foreach (['2026_09_15_190000_create_operations_workflow_tables.php', '2026_09_17_180000_create_operations_planning_extensions.php', '2026_10_04_120000_create_workforce_personnel_foundations.php', '2026_10_04_122000_create_workforce_planning_tables.php', '2026_10_06_100000_create_planning_enhancements.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::table('shifts', fn (Blueprint $t) => $t->json('disposition_details')->nullable());
        config(['app.timezone' => 'UTC', 'operations.display_timezone' => 'Europe/Berlin']);
        // Mittwoch: Der Vorgabezeitraum reicht von Montag, 10.05., bis Sonntag, 06.06.2027.
        $this->travelTo(CarbonImmutable::parse('2027-05-12T07:00:00+02:00'));
        $this->manager = User::factory()->create(['role' => 'admin', 'status' => true]);
        $this->anna = User::factory()->create(['name' => 'Anna Alpha', 'role' => 'staff', 'status' => true]);
        $this->ben = User::factory()->create(['name' => 'Ben Beta', 'role' => 'staff', 'status' => true]);
        OperationsRuleProfile::create(['name' => 'Freigegeben', 'minimum_rest_minutes' => 0, 'maximum_shift_minutes' => 720, 'break_after_minutes' => 360, 'minimum_break_minutes' => 30, 'is_active' => true, 'created_by' => $this->manager->id, 'approved_at' => now()->utc()]);
        $customer = Customer::create(['company_name' => 'Rail QA', 'is_active' => true]);
        $this->order = Order::create(['customer_id' => $customer->id, 'title' => 'Jahresauftrag', 'service_type' => 'Tf', 'status' => 'confirmed', 'priority' => 'normal', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-01-01T00:00', 'ends_at' => '2028-05-01T00:00', 'required_staff' => 3, 'created_by' => $this->manager->id]);
    }

    private function shift(array $extra = []): Shift
    {
        return Shift::create(array_merge(['order_id' => $this->order->id, 'title' => 'Dienst', 'role_name' => 'Tf', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-05-13T08:00', 'ends_at' => '2027-05-13T16:00', 'required_staff' => 1, 'planned_break_minutes' => 30, 'status' => 'draft', 'location_name' => 'Bremen', 'created_by' => $this->manager->id], $extra))->fresh();
    }

    /** Zwei geeignete Mitarbeiter: Bedarf 3 ergibt eine Lücke von 1, Bedarf 4 eine Lücke von 2. */
    private function seedDuties(): void
    {
        $this->shift(['title' => 'Früh ohne Lücke']);
        $this->shift(['title' => 'Mittel kleine Lücke', 'required_staff' => 3, 'starts_at' => '2027-05-14T08:00', 'ends_at' => '2027-05-14T16:00']);
        $this->shift(['title' => 'Spät große Lücke', 'required_staff' => 4, 'role_name' => 'Rb', 'location_name' => 'Hamburg', 'starts_at' => '2027-05-15T08:00', 'ends_at' => '2027-05-15T16:00']);
        $this->shift(['title' => 'Letzte kleine Lücke', 'required_staff' => 3, 'starts_at' => '2027-05-16T08:00', 'ends_at' => '2027-05-16T16:00']);
    }

    private function capacity(array $parameters = [])
    {
        return Livewire::actingAs($this->manager)->test(PlanningEnhancements::class, $parameters + ['tab' => 'capacity', 'embedded' => true]);
    }

    public function test_capacity_lists_shortfall_first_and_marks_it_as_minus_number(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->assertSet('from', '2027-05-10')->assertSet('until', '2027-06-06')
            ->assertSeeInOrder(['Spät große Lücke', 'Mittel kleine Lücke', 'Letzte kleine Lücke', 'Früh ohne Lücke'])
            ->assertSeeHtml('data-rt-res-short')
            ->assertSee('−2')->assertSee('−1')
            ->assertSee('2 Plätze fehlen')->assertSee('1 Platz fehlt')
            ->assertViewHas('capacitySummary', ['duties' => 4, 'required' => 11, 'confirmed' => 0, 'missing' => 4, 'short_duties' => 3, 'proof_risk_duties' => 0])
            ->assertViewHas('capacityPeriodLabel', '10.05. – 06.06.2027')
            ->assertSee('Dienste im Zeitraum')->assertSee('Nachweisrisiko')
            ->assertSee('Auftragsbedarf')->assertSee('Wochenkapazität');
    }

    public function test_capacity_filter_row_acts_immediately_and_sits_in_the_page_header_when_embedded(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->assertSeeHtml('data-capacity-filters')
            ->assertSeeHtml('x-teleport="[data-page-header-search]"')
            // x-ui.forms.select bindet wire:model.live als sofort wirkende Kopplung.
            ->assertSeeHtml("entangle('filters.role').live")
            ->assertSeeHtml("entangle('filters.location').live")
            ->assertSeeHtml("entangle('filters.pool_id').live")
            // Die Auswahl hält ihre Einträge als JSON am Element (Umlaute dort als \u-Folge).
            ->assertSeeHtml('T\u00e4tigkeit: Alle')->assertSeeHtml('Standort: Alle')->assertSeeHtml('Pool: Alle')
            ->assertSee('Nur Unterdeckung')
            ->assertSeeHtml('<span class="rt-res-toggle__count" aria-hidden="true">3</span>')
            ->assertSee('10.05. – 06.06.2027')
            ->assertDontSee('Aktualisieren')
            // Tätigkeit und Standort kommen aus den Diensten des Zeitraums.
            ->assertViewHas('capacityOptions', ['roles' => ['Rb', 'Tf'], 'locations' => ['Bremen', 'Hamburg']]);
        // Eigenständig eingebunden bleibt die Zeile an Ort und Stelle.
        $this->capacity(['embedded' => false])->assertSeeHtml('data-capacity-filters')->assertDontSeeHtml('x-teleport="[data-page-header-search]"');
        // Die übrigen Bereiche behalten ihr Formular mit „Aktualisieren“.
        Livewire::actingAs($this->manager)->test(PlanningEnhancements::class, ['tab' => 'fairness', 'embedded' => true])
            ->assertSee('Aktualisieren')->assertDontSeeHtml('data-capacity-filters');
    }

    public function test_filters_narrow_the_list_and_reject_values_that_are_not_offered(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->set('filters.location', 'Hamburg')
            ->assertSet('filters.location', 'Hamburg')
            ->assertSee('Spät große Lücke')->assertDontSee('Früh ohne Lücke')
            ->assertViewHas('capacitySummary', fn (array $summary) => $summary['duties'] === 1 && $summary['missing'] === 2)
            ->set('filters.location', '')
            ->set('filters.role', 'Tf')
            ->assertDontSee('Spät große Lücke')->assertSee('Früh ohne Lücke')
            // Werte außerhalb der angebotenen Listen gelten nicht.
            ->set('filters.role', 'Unbekannte Tätigkeit')->assertSet('filters.role', '')
            ->set('filters.location', '<script>')->assertSet('filters.location', '')
            ->set('filters.pool_id', 99999)->assertSet('filters.pool_id', null)
            ->assertHasNoErrors()
            ->assertViewHas('capacitySummary', fn (array $summary) => $summary['duties'] === 4);
    }

    public function test_short_only_switch_keeps_the_kpis_and_filters_the_list(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->assertSet('shortOnly', false)
            ->assertSeeHtml('aria-pressed="false"')
            ->call('toggleShortOnly')
            ->assertSet('shortOnly', true)
            ->assertSee('Spät große Lücke')->assertSee('Letzte kleine Lücke')->assertDontSee('Früh ohne Lücke')
            ->assertViewHas('capacitySummary', fn (array $summary) => $summary['duties'] === 4 && $summary['short_duties'] === 3)
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->total() === 3)
            ->call('toggleShortOnly')
            ->assertSet('shortOnly', false)->assertSee('Früh ohne Lücke');
    }

    public function test_short_only_without_shortfall_offers_the_way_back(): void
    {
        $this->shift(['title' => 'Früh ohne Lücke']);
        $this->capacity()
            ->assertSee('0')->assertDontSeeHtml('data-rt-res-short')
            ->call('toggleShortOnly')
            ->assertSee('Kein Dienst mit Unterdeckung im Zeitraum.')->assertSee('Alle Dienste zeigen')
            ->assertDontSee('Früh ohne Lücke');
    }

    public function test_duty_list_shows_pages_of_twenty_five(): void
    {
        $this->shift(['title' => 'Lücke vorn', 'required_staff' => 3, 'starts_at' => '2027-05-20T08:00', 'ends_at' => '2027-05-20T16:00']);
        foreach (range(1, 27) as $number) {
            $this->shift(['title' => 'Dienst Nummer '.$number]);
        }
        $this->capacity()
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->count() === 25 && $items->total() === 28 && $items->perPage() === 25
                && $items->getPageName() === PlanningEnhancements::CAPACITY_PAGE && $items->first()->name === 'Lücke vorn')
            ->assertSeeHtml('data-table-page-name="capacityPage"')
            ->call('gotoPage', 2, PlanningEnhancements::CAPACITY_PAGE)
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->currentPage() === 2 && $items->count() === 3)
            ->assertDontSee('Lücke vorn')
            // Eine Seite hinter dem Ende fällt auf die letzte Seite zurück.
            ->call('setPage', 99, PlanningEnhancements::CAPACITY_PAGE)
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->currentPage() === 2 && $items->count() === 3)
            // Jede Filteränderung beginnt wieder auf Seite 1.
            ->set('filters.role', 'Tf')
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->currentPage() === 1 && $items->count() === 25)
            ->call('gotoPage', 2, PlanningEnhancements::CAPACITY_PAGE)
            ->call('toggleShortOnly')
            ->assertViewHas('items', fn (LengthAwarePaginator $items) => $items->currentPage() === 1 && $items->total() === 1);
    }

    public function test_period_is_validated_before_it_is_applied(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->call('applyPeriod', '2027-06-01', '2027-06-30')
            ->assertHasNoErrors()->assertSet('from', '2027-06-01')->assertSet('until', '2027-06-30')
            ->assertViewHas('capacityPeriodLabel', '01.06. – 30.06.2027')
            ->assertViewHas('capacitySummary', fn (array $summary) => $summary['duties'] === 0)
            ->assertSee('Keine Dienste im Zeitraum.')
            ->call('applyPeriod', '01.07.2027', '2027-07-30')
            ->assertHasErrors('from')->assertSet('from', '2027-06-01')
            ->call('applyPeriod', '2027-07-10', '2027-07-01')
            ->assertHasErrors('until')->assertSet('until', '2027-06-30')
            ->call('applyPeriod', '2027-01-01', '2027-12-31')
            ->assertHasErrors('until')->assertSee('Bitte höchstens 94 Tage auswählen.')
            ->assertSet('from', '2027-06-01')->assertSet('until', '2027-06-30');
    }

    public function test_invalid_period_from_the_browser_loads_no_list_instead_of_failing(): void
    {
        $this->seedDuties();
        $this->capacity()
            ->set('from', 'kein-datum')
            ->assertOk()
            ->assertSee('Der Zeitraum ist ungültig.')
            ->assertViewHas('capacitySummary', fn (array $summary) => $summary['duties'] === 0)
            ->assertDontSee('Spät große Lücke');
    }

    public function test_new_actions_check_access_and_belong_to_the_capacity_tab(): void
    {
        Livewire::actingAs($this->anna)->test(PlanningEnhancements::class, ['tab' => 'capacity'])->assertForbidden();
        Livewire::actingAs($this->manager)->test(PlanningEnhancements::class, ['tab' => 'capacity', 'personal' => true])->assertForbidden();
        Livewire::actingAs($this->manager)->test(PlanningEnhancements::class, ['tab' => 'bundles'])->call('toggleShortOnly')->assertStatus(422);
        Livewire::actingAs($this->manager)->test(PlanningEnhancements::class, ['tab' => 'bundles'])->call('applyPeriod', '2027-06-01', '2027-06-30')->assertStatus(422);
        // „shortOnly“ ist gesperrt und nur über die geprüfte Aktion änderbar.
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $this->capacity()->set('shortOnly', true);
    }

    public function test_capacity_service_summary_matches_the_duty_rows(): void
    {
        $this->seedDuties();
        $confirmed = $this->shift(['title' => 'Bestätigter Dienst', 'starts_at' => '2027-05-17T08:00', 'ends_at' => '2027-05-17T16:00']);
        $confirmed->forceFill(['revision' => 1, 'published_revision' => 1])->save();
        ShiftAssignment::create(['shift_id' => $confirmed->id, 'user_id' => $this->anna->id, 'status' => 'confirmed', 'plan_revision' => 1, 'assigned_by' => $this->manager->id]);
        $service = app(PlanningCapacityService::class);
        $duties = $service->duties('2027-05-10', '2027-06-06', [], $this->manager);
        $matrix = $service->matrix('2027-05-10', '2027-06-06', [], $this->manager);
        $this->assertSame($matrix['duties'], $duties['rows']);
        $this->assertFalse($duties['limited']);
        $this->assertSame(['duties' => 5, 'required' => 12, 'confirmed' => 1, 'missing' => 4, 'short_duties' => 3, 'proof_risk_duties' => 0], PlanningCapacityService::summarize($duties['rows']));
        $this->assertSame(['duties' => 0, 'required' => 0, 'confirmed' => 0, 'missing' => 0, 'short_duties' => 0, 'proof_risk_duties' => 0], PlanningCapacityService::summarize([]));
    }

    public function test_overview_metrics_come_from_real_data_and_name_their_target_view(): void
    {
        $this->seedDuties();
        // Außerhalb der vier Wochen: zählt nicht.
        $this->shift(['title' => 'Später Dienst', 'required_staff' => 5, 'starts_at' => '2027-07-01T08:00', 'ends_at' => '2027-07-01T16:00']);
        AvailabilityPeriod::create(['name' => 'Juni', 'from' => '2027-06-01', 'until' => '2027-06-30', 'timezone' => 'Europe/Berlin', 'due_at' => now()->utc()->addDays(5), 'created_by' => $this->manager->id]);
        $this->assertSame(['2027-05-10', '2027-06-06'], PlanningOverview::period());
        $metrics = collect(PlanningOverview::metrics($this->manager))->keyBy('key');
        // Reisen und Partner sind in diesem Schema nicht eingerichtet: keine erfundenen Kennzahlen.
        $this->assertSame(['duties', 'shortfall', 'offers', 'periods', 'wishes'], $metrics->keys()->all());
        $this->assertSame(4, $metrics['duties']['value']);
        $this->assertSame('capacity', $metrics['duties']['view']);
        $this->assertSame(4, $metrics['shortfall']['value']);
        $this->assertTrue($metrics['shortfall']['alert']);
        $this->assertStringContainsString('in 3 Diensten', $metrics['shortfall']['hint']);
        $this->assertSame(0, $metrics['offers']['value']);
        $this->assertSame(['staff', 'offers'], [$metrics['offers']['view'], $metrics['offers']['section']]);
        $this->assertSame(1, $metrics['periods']['value']);
        $this->assertSame(0, $metrics['wishes']['value']);
        // Ohne das Recht auf die Disposition gibt es keine Zahlen.
        $this->assertSame([], PlanningOverview::metrics($this->anna));
    }

    public function test_overview_omits_metrics_of_extensions_that_are_not_installed(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::drop('shift_offer_responses');
        Schema::drop('shift_offers');
        Schema::drop('qualification_bundles');
        Schema::enableForeignKeyConstraints();
        $this->shift(['title' => 'Früh ohne Lücke', 'required_staff' => 5]);
        $this->assertSame(['overview'], array_keys(OperationsPages::views($this->manager, 'planning')));
        $metrics = PlanningOverview::metrics($this->manager);
        $this->assertSame(['duties'], array_column($metrics, 'key'));
        $this->assertSame(1, $metrics[0]['value']);
        // Die Zielansicht fehlt: Die Kachel bleibt reine Anzeige.
        $this->assertNull($metrics[0]['view']);
    }

    public function test_overview_partial_renders_kpis_with_targets_and_keeps_the_entries(): void
    {
        $this->seedDuties();
        $this->actingAs($this->manager);
        $views = OperationsPages::views($this->manager, 'planning');
        $this->assertSame(['overview', 'capacity', 'staff', 'tools'], array_keys($views));
        $html = view('livewire.operations.partials.planning-overview', ['availableViews' => $views, 'context' => []])->render();
        $this->assertStringContainsString('data-planning-overview', $html);
        foreach (['duties', 'shortfall', 'offers', 'periods', 'wishes'] as $key) {
            $this->assertStringContainsString('data-overview-kpi="'.$key.'"', $html);
        }
        $this->assertStringNotContainsString('data-overview-kpi="travel"', $html);
        // Kennzahl-Kacheln führen in ihre Ansicht.
        $this->assertStringContainsString('wire:click="selectView(&#039;capacity&#039;)"', $html);
        $this->assertStringContainsString('wire:click="selectView(&#039;staff&#039;)"', $html);
        // Die bisherigen Einstiege bleiben.
        foreach (['Bedarf im Auftrag planen', 'Aufträge öffnen', 'Schichtplan', 'Kalender', 'Auftrag auswählen und dort', 'Erweiterte Planung'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['capacity', 'staff', 'tools'] as $view) {
            $this->assertStringContainsString('wire:click="selectView(\''.$view.'\')"', $html);
        }
        $this->assertStringNotContainsString('wire:click="selectView(\'logistics\')"', $html);
        $this->assertSame(1, substr_count($html, '<span class="ops-muted">Noch nicht eingerichtet</span>'));
        $this->assertStringContainsString(e(OperationsPages::url('cases', ['view' => 'orders'])), $html);
        $this->assertStringContainsString(e(OperationsPages::url('shifts', ['view' => 'plan'])), $html);
        $this->assertStringContainsString(e(OperationsPages::url('shifts', ['view' => 'calendar'])), $html);
    }
}
