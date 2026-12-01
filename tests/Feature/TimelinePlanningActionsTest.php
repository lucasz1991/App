<?php

namespace Tests\Feature;

use App\Livewire\Operations\ShiftManagement;
use App\Livewire\Operations\StaffTimeline;
use App\Models\AbsenceRequest;
use App\Models\Customer;
use App\Models\EmployeeAvailability;
use App\Models\EmployeeWorkModel;
use App\Models\OperationsRuleProfile;
use App\Models\Order;
use App\Models\PersonnelTraining;
use App\Models\PersonnelTrainingParticipant;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Operations\TimelinePlanningSuggestionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class TimelinePlanningActionsTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private User $manager;

    private User $anna;

    private User $ben;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        (require database_path('migrations/2026_09_17_180000_create_operations_planning_extensions.php'))->up();
        Schema::table('shifts', fn (Blueprint $table) => $table->json('disposition_details')->nullable());
        (require database_path('migrations/2026_10_04_120000_create_workforce_personnel_foundations.php'))->up();
        (require database_path('migrations/2026_10_04_122000_create_workforce_planning_tables.php'))->up();
        config(['app.timezone' => 'UTC', 'operations.display_timezone' => 'Europe/Berlin']);
        $this->travelTo(CarbonImmutable::parse('2027-05-12T07:00:00+02:00'));
        $this->manager = User::factory()->create(['name' => 'Disposition QA', 'role' => 'admin', 'status' => true]);
        $this->anna = User::factory()->create(['name' => 'Anna Alpha', 'role' => 'staff', 'status' => true]);
        $this->ben = User::factory()->create(['name' => 'Ben Beta', 'role' => 'staff', 'status' => true]);
        OperationsRuleProfile::create(['name' => 'Gepflegte Regeln', 'minimum_rest_minutes' => 0, 'maximum_shift_minutes' => 720, 'break_after_minutes' => 360, 'minimum_break_minutes' => 30, 'is_active' => true, 'created_by' => $this->manager->id, 'approved_at' => now()->utc()]);
        $customer = Customer::create(['company_name' => 'Rail QA', 'is_active' => true]);
        $order = Order::create(['customer_id' => $customer->id, 'title' => 'Kundenleistung', 'status' => 'confirmed', 'priority' => 'normal', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-05-10T00:00', 'ends_at' => '2027-05-17T00:00', 'required_staff' => 2, 'created_by' => $this->manager->id]);
        $this->shift = Shift::create(['order_id' => $order->id, 'title' => 'Offener Donnerstag', 'role_name' => 'Tf', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-05-13T08:00', 'ends_at' => '2027-05-13T16:00', 'required_staff' => 1, 'planned_break_minutes' => 30, 'status' => 'draft', 'created_by' => $this->manager->id, 'revision' => 1, 'published_revision' => 0]);
    }

    private function timeline(bool $enabled = true)
    {
        return Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-05-10', 'until' => '2027-05-16', 'planningEnabled' => $enabled]);
    }

    private function timelineXPath($timeline): \DOMXPath
    {
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$timeline->html());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    private function timelineDay(\DOMXPath $xpath, User $user, string $date): \DOMElement
    {
        $cells = $xpath->query('//div[@*[name()="wire:key"]="staff-day-'.$user->id.'-'.$date.'"]');
        $this->assertSame(1, $cells->length);

        return $cells->item(0);
    }

    private function eligibleFocusDates(\DOMXPath $xpath, User $user): array
    {
        $cells = $xpath->query('//div[@*[name()="wire:key"]="staff-track-'.$user->id.'"]//div[contains(concat(" ", normalize-space(@class), " "), " rt-personnel-timeline-day ")][@data-focus-fit="eligible"]');

        return array_map(fn (\DOMElement $cell) => $cell->getAttribute('data-timeline-date'), iterator_to_array($cells));
    }

    public function test_cell_actions_are_opt_in_and_suggestions_default_off(): void
    {
        $this->timeline(false)->assertDontSee('data-timeline-cell-action', false)->assertDontSee('data-timeline-proposal', false)->call('toggleSuggestions')->assertForbidden();
        $this->timeline()->assertSee('data-timeline-cell-action', false)->assertSee('data-timeline-planner', false)->assertDontSee('data-timeline-modal-host', false)->assertSet('showSuggestions', false)->assertDontSee('data-timeline-proposal', false);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_distribution_sidebar_drives_suggestions_and_focus_without_bottom_legend(): void
    {
        $timeline = Livewire::actingAs($this->manager)->test(StaffTimeline::class, [
            'from' => '2027-05-10', 'until' => '2027-05-16', 'planningEnabled' => true, 'searchInHeader' => true,
        ])->assertDontSee('data-timeline-suggestions-switch', false)
            ->assertDontSee('$wire.showSuggestions', false)
            ->assertDontSee('rt-timeline-suggestion-legend', false);
        $timeline->assertSee("rtTimelinePlanning('".$timeline->instance()->getId()."')", false);

        $timeline->dispatch('operations-timeline-distribution', open: true, shiftId: null)->assertSet('showSuggestions', true)
            ->assertSet('focusShiftId', null)
            ->assertSee('data-timeline-proposal', false)
            ->assertDontSee('rt-timeline-suggestion-legend', false)
            ->assertDontSee('Wunsch / verfügbar');
        // Gewählte Schicht: Tag und passende Zeilen markiert, Einteilen-Ziel je geeigneter Person.
        $timeline->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->assertSet('focusShiftId', $this->shift->id)
            ->assertSee('data-timeline-focus-shift-id="'.$this->shift->id.'"', false)
            ->assertSee('rt-timeline-focus-target', false)
            ->assertSee('data-focus="true"', false)
            ->assertSee('data-focus-fit="eligible"', false);
        $timeline->dispatch('operations-timeline-distribution', open: false, shiftId: $this->shift->id)
            ->assertSet('showSuggestions', false)->assertSet('focusShiftId', null)
            ->assertSee('data-timeline-focus-shift-id=""', false)
            ->assertDontSee('data-timeline-proposal', false)
            ->assertDontSee('rt-timeline-focus-target', false);

        $styles = file_get_contents(resource_path('css/timeline-planning-actions.css'));
        $this->assertStringNotContainsString('rt-timeline-suggestion-legend', $styles);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $styles);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_selected_shift_uses_eligible_day_cells_and_a_read_only_time_preview(): void
    {
        $timeline = $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->assertSet('focusShiftId', $this->shift->id)
            ->assertSet('assignmentOpen', false)
            ->assertSet('planningShiftId', null);
        $xpath = $this->timelineXPath($timeline);
        $focus = $timeline->viewData('focus');

        foreach ([$this->anna, $this->ben] as $user) {
            $this->assertSame(['2027-05-13'], $this->eligibleFocusDates($xpath, $user));
            $cell = $this->timelineDay($xpath, $user, '2027-05-13');
            $targets = $xpath->query('./button[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-focus-target ")]', $cell);
            $this->assertSame(1, $targets->length);
            $target = $targets->item(0);
            $this->assertStringContainsString('rt-timeline-cell-action', $target->getAttribute('class'));
            $this->assertTrue($target->hasAttribute('data-timeline-proposal'));
            $this->assertFalse($target->hasAttribute('data-timeline-cell-action'), 'Selected-shift cells must not trigger generic hover eligibility requests.');
            $this->assertSame('true', $target->getAttribute('data-focus'));
            $this->assertSame((string) $user->id, $target->getAttribute('data-user'));
            $this->assertSame('2027-05-13', $target->getAttribute('data-date'));
            $this->assertSame((string) $this->shift->id, $target->getAttribute('data-shift'));
            $this->assertSame((string) $this->shift->fresh()->revision, $target->getAttribute('data-revision'));
            $this->assertSame('windowContentLoading', $target->getAttribute('x-bind:disabled'));
            $this->assertSame('dialog', $target->getAttribute('aria-haspopup'));
            $this->assertStringContainsString($user->name, $target->getAttribute('aria-label'));
            $this->assertStringContainsString($this->shift->title, $target->getAttribute('aria-label'));
            $this->assertSame('', trim($target->textContent), 'The full-cell target must not display a permanent Einteilen badge.');

            $track = $xpath->query('//div[@*[name()="wire:key"]="staff-track-'.$user->id.'"]')->item(0);
            $previews = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-focus-preview ")]', $track);
            $this->assertSame(1, $previews->length);
            $this->assertStringContainsString('rt-personnel-timeline-time', $previews->item(0)->getAttribute('class'));
            $this->assertStringContainsString($focus['event']['timeline_label'], $previews->item(0)->textContent);
            $overlays = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-focus ")][@aria-hidden="true"]', $track);
            $this->assertSame(1, $overlays->length);
            $durations = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-focus-duration ")]', $track);
            $this->assertSame(count($focus['event']['time_segments']), $durations->length);
            foreach ($focus['event']['time_segments'] as $index => $segment) {
                $this->assertSame(1, preg_match('/left:([0-9.]+)%;width:([0-9.]+)%/', $durations->item($index)->getAttribute('style'), $geometry));
                $this->assertEqualsWithDelta($segment['left_percent'], (float) $geometry[1], 0.000001);
                $this->assertEqualsWithDelta($segment['width_percent'], (float) $geometry[2], 0.000001);
            }

            $ordinary = $this->timelineDay($xpath, $user, '2027-05-14');
            $this->assertFalse($ordinary->hasAttribute('data-focus-fit'));
            $this->assertSame(1, $xpath->query('./button[@data-timeline-cell-action]', $ordinary)->length);
        }
        $this->assertSame(0, $xpath->query('//button[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-proposal ")][@data-shift="'.$this->shift->id.'"]')->length, 'The selected shift must not also appear as a permanently visible blue proposal.');
        $styles = file_get_contents(resource_path('css/shift-distribution-panel.css'));
        $this->assertSame(1, preg_match('/\.rt-timeline-focus\s*\{([^}]*)\}/', $styles, $base));
        $this->assertStringContainsString('visibility: hidden', $base[1]);
        $this->assertStringContainsString('opacity: 0', $base[1]);
        $this->assertStringContainsString('pointer-events: none', $base[1]);
        $this->assertStringContainsString(".rt-personnel-timeline-track:has(.rt-personnel-timeline-day[data-focus-fit='eligible']:hover, .rt-timeline-focus-target:focus-visible) .rt-timeline-focus", $styles);
        $this->assertStringContainsString(".rt-personnel-timeline[data-content-loading='true'] .rt-timeline-focus { visibility: hidden; opacity: 0; }", $styles);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_blocked_staff_has_no_selected_shift_day_tint_or_time_preview(): void
    {
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'vacation', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $timeline = $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->assertViewHas('focus', fn ($focus) => $focus['candidates']->keys()->all() === [$this->anna->id]);
        $xpath = $this->timelineXPath($timeline);

        $this->assertSame(['2027-05-13'], $this->eligibleFocusDates($xpath, $this->anna));
        $this->assertSame([], $this->eligibleFocusDates($xpath, $this->ben));
        $blocked = $this->timelineDay($xpath, $this->ben, '2027-05-13');
        $this->assertFalse($blocked->hasAttribute('data-focus-fit'));
        $this->assertSame(0, $xpath->query('./button[@data-focus="true"]', $blocked)->length);
        $this->assertSame(1, $xpath->query('./button[@data-timeline-cell-action]', $blocked)->length);
        $track = $xpath->query('//div[@*[name()="wire:key"]="staff-track-'.$this->ben->id.'"]')->item(0);
        $this->assertSame(0, $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rt-timeline-focus-preview ")]', $track)->length);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_selected_overnight_shift_tints_only_half_open_intersecting_day_cells(): void
    {
        foreach ([['06:00', ['2027-05-13', '2027-05-14']], ['00:00', ['2027-05-13']]] as [$end, $expectedDates]) {
            $this->shift->forceFill([
                'starts_at' => CarbonImmutable::parse('2027-05-13T22:00:00+02:00'),
                'ends_at' => CarbonImmutable::parse('2027-05-14T'.$end.':00+02:00'),
                'planned_break_minutes' => $end === '00:00' ? 0 : 30,
            ])->save();
            $timeline = $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id);
            $xpath = $this->timelineXPath($timeline);
            foreach ([$this->anna, $this->ben] as $user) {
                $this->assertSame($expectedDates, $this->eligibleFocusDates($xpath, $user));
                foreach ($expectedDates as $date) {
                    $this->assertSame(1, $xpath->query('./button[@data-timeline-proposal][@data-focus="true"]', $this->timelineDay($xpath, $user, $date))->length);
                }
                $after = $this->timelineDay($xpath, $user, $end === '00:00' ? '2027-05-14' : '2027-05-15');
                $this->assertFalse($after->hasAttribute('data-focus-fit'), 'A midnight endpoint is excluded from the following day.');
                $this->assertSame(0, $xpath->query('./button[@data-focus="true"]', $after)->length);
            }
            $this->assertSame(0, ShiftAssignment::count());
        }
    }

    public function test_closing_distribution_or_disabling_planning_removes_selected_shift_cells_and_preview(): void
    {
        $timeline = $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->assertSee('rt-timeline-focus-preview', false)
            ->dispatch('operations-timeline-distribution', open: false, shiftId: $this->shift->id)
            ->assertSet('focusShiftId', null)
            ->assertDontSee('rt-timeline-focus-target', false)
            ->assertDontSee('rt-timeline-focus-preview', false);
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame([], $this->eligibleFocusDates($xpath, $this->anna));
        $this->assertSame([], $this->eligibleFocusDates($xpath, $this->ben));

        foreach ([['planningEnabled' => false], ['planningEnabled' => true, 'absencesOnly' => true]] as $mode) {
            $disabled = Livewire::actingAs($this->manager)->test(StaffTimeline::class, array_merge([
                'from' => '2027-05-10', 'until' => '2027-05-16', 'focusShiftId' => $this->shift->id,
            ], $mode))->assertDontSee('rt-timeline-focus-target', false)->assertDontSee('rt-timeline-focus-preview', false);
            $disabledXPath = $this->timelineXPath($disabled);
            $this->assertSame([], $this->eligibleFocusDates($disabledXPath, $this->anna));
            $this->assertSame([], $this->eligibleFocusDates($disabledXPath, $this->ben));
        }
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_distribution_focus_intent_is_emitted_only_by_native_item_click_and_not_hover_or_focus(): void
    {
        $panel = file_get_contents(resource_path('views/livewire/operations/partials/pending-distribution.blade.php'));
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($panel);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($dom);
        $items = $xpath->query('//button[contains(concat(" ", normalize-space(@class), " "), " rt-shift-distribution__item ")]');
        $this->assertGreaterThan(0, $items->length);
        foreach ($items as $item) {
            if (! str_contains($item->getAttribute('wire:click'), 'selectDistributionShift')) {
                continue;
            }
            $this->assertStringContainsString('operations-timeline-distribution-focus', $item->getAttribute('x-on:click'));
            $this->assertStringContainsString('owner:', $item->getAttribute('x-on:click'));
            $this->assertStringContainsString('shiftId:', $item->getAttribute('x-on:click'));
            $this->assertStringContainsString('selected:', $item->getAttribute('x-on:click'));
            foreach ($item->attributes as $attribute) {
                $this->assertDoesNotMatchRegularExpression('/(?:mouse(?:enter|over)|pointer(?:enter|over)|focus(?:in)?)(?:[.:-]|$)/', $attribute->name);
            }
        }
        $this->assertStringContainsString('x-on:operations-timeline-distribution-focus.window="requestDistributionFocus($event.detail)"', file_get_contents(resource_path('views/livewire/operations/staff-timeline.blade.php')));
        $this->assertStringContainsString('x-on:pointerdown="cancelDistributionFocus()" x-on:keydown="cancelDistributionFocus()"', file_get_contents(resource_path('views/livewire/operations/staff-timeline.blade.php')));
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_focus_candidate_only_prepares_and_rechecks_ranking_and_revision(): void
    {
        $revision = (int) $this->shift->fresh()->revision;
        $timeline = $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id);
        $timeline->call('openFocusCandidate', $this->shift->id, $this->anna->id, $revision)
            ->assertSet('assignmentOpen', true)->assertSee('Offener Donnerstag');
        $this->assertSame(0, ShiftAssignment::count());
        $this->timeline()->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->call('openFocusCandidate', $this->shift->id, $this->anna->id, $revision + 5)
            ->assertHasErrors('workflow')->assertSet('assignmentOpen', false);
        // Nur die im Panel gewählte Schicht darf über die Zeitleiste vorbereitet werden.
        $this->timeline()->call('openFocusCandidate', $this->shift->id, $this->anna->id, $revision)->assertStatus(422);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_click_and_selection_only_prepare_then_explicit_confirmation_assigns_requested(): void
    {
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13')->assertSet('assignmentOpen', true)->assertSee('Offener Donnerstag')->assertSee('Auswählen');
        $this->assertSame(0, ShiftAssignment::count());
        $timeline->call('selectCellShift', $this->shift->id, 1)->assertSet('planningRevision', 1)->assertSet('assignmentStatus', 'requested')->assertSee('Einteilen');
        $this->assertSame(0, ShiftAssignment::count());
        $timeline->call('confirmAssignment')->assertSet('assignmentOpen', false)->assertDispatched('operations-plan-changed');
        $assignment = ShiftAssignment::firstOrFail();
        $this->assertSame($this->ben->id, $assignment->user_id);
        $this->assertSame('requested', $assignment->status->value);
        $this->assertSame(0, $this->shift->fresh()->published_revision);
    }

    public function test_assignment_planner_has_native_dialog_context_radios_and_an_explicit_loading_footer(): void
    {
        Http::preventStrayRequests();
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13');
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(1, $xpath->query('//article[@data-fit="suitable"]//button[@*[name()="wire:click"]="selectCellShift('.$this->shift->id.',1)"]')->length);
        $this->assertSame(0, ShiftAssignment::count());

        $timeline->call('selectCellShift', $this->shift->id, 1)->assertHasNoErrors()
            ->assertSee('Ben Beta')->assertSee('Offener Donnerstag')->assertSee('13.05. 08:00 – 13.05. 16:00')->assertSee('Rail QA');
        $xpath = $this->timelineXPath($timeline);
        $planner = $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," rt-timeline-planner ")]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $planner);
        $this->assertSame('plannerLoading', $planner->getAttribute('x-bind:aria-busy'));
        $this->assertTrue($planner->hasAttribute('data-rt-dropdown-keep-open'));
        $this->assertSame(1, $xpath->query('ancestor::div[@role="dialog"][@aria-label="Schicht einteilen"]', $planner)->length);
        $this->assertSame(1, $xpath->query('.//strong[@data-dropdown-initial-focus][@tabindex="-1"]', $planner)->length);
        $this->assertSame('close(true)', $xpath->query('.//button[@aria-label="Schichtauswahl schließen"]', $planner)->item(0)->getAttribute('x-on:click'));
        $this->assertSame(1, $xpath->query('.//div[@data-timeline-planner-results][@*[name()="x-show.important"]="plannerReady && !plannerLoading && !plannerError"]', $planner)->length);

        $form = $xpath->query('.//form[@*[name()="wire:submit"]="confirmAssignment"]', $planner)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);
        $fieldset = $xpath->query('./fieldset', $form)->item(0);
        $this->assertSame('Zuweisung', trim($xpath->query('./legend', $fieldset)->item(0)->textContent));
        $this->assertSame('confirmAssignment,backToCellChoices', $fieldset->getAttribute('wire:target'));
        $this->assertSame('disabled', $fieldset->getAttribute('wire:loading.attr'));
        $this->assertSame(1, $xpath->query('.//p[@id="'.$fieldset->getAttribute('aria-describedby').'"]', $fieldset)->length);
        $radios = $xpath->query('.//input[@type="radio"]', $fieldset);
        $this->assertSame(2, $radios->length);
        $this->assertSame(['requested', 'confirmed'], array_map(fn (\DOMElement $radio) => $radio->getAttribute('value'), iterator_to_array($radios)));
        foreach ($radios as $radio) {
            $this->assertSame('assignmentStatus', $radio->getAttribute('wire:model'));
            $this->assertSame('timeline-assignment-status-'.$timeline->instance()->getId(), $radio->getAttribute('name'));
            $this->assertTrue($radio->hasAttribute('required'));
            $this->assertSame(1, $xpath->query('parent::label/span/strong', $radio)->length);
        }
        $this->assertTrue($radios->item(0)->hasAttribute('checked'));
        $this->assertFalse($radios->item(1)->hasAttribute('checked'));
        $this->assertSame(0, $xpath->query('.//select', $form)->length);
        $footer = $xpath->query('./footer', $form)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $footer);
        $confirm = $xpath->query('./button[@type="submit"]', $footer)->item(0);
        $this->assertStringContainsString('rt-ui-button-primary', $confirm->getAttribute('class'));
        $this->assertSame('disabled', $confirm->getAttribute('wire:loading.attr'));
        $this->assertFalse($confirm->hasAttribute('disabled'));
        $this->assertSame(1, $xpath->query('./span[@*[name()="wire:loading.inline-flex"]][@*[name()="wire:target"]="confirmAssignment"]', $confirm)->length);
        $this->assertSame(1, $xpath->query('./button[@type="button"][@*[name()="wire:click"]="backToCellChoices"]', $footer)->length);
        $this->assertSame(0, ShiftAssignment::count(), 'Rendering and changing presentation never assigns a person.');

        $timeline->set('assignmentStatus', 'confirmed');
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(1, $xpath->query('//input[@type="radio"][@value="confirmed"][@checked]')->length);
        $this->assertSame(0, $xpath->query('//input[@type="radio"][@value="requested"][@checked]')->length);
        $timeline->set('assignmentStatus', 'cancelled')->call('confirmAssignment')->assertHasErrors('assignmentStatus');
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(1, $xpath->query('//fieldset//p[@role="alert"]')->length);
        $this->assertSame(0, ShiftAssignment::count());
        $timeline->call('backToCellChoices')->assertSet('planningShiftId', null)->assertSee('Auswählen')->assertDontSee('rt-timeline-planner__confirm', false);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_assignment_planner_keeps_blocked_reasons_empty_feedback_and_native_workflow_errors_visible(): void
    {
        Http::preventStrayRequests();
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'vacation', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13');
        $xpath = $this->timelineXPath($timeline);
        $choice = $xpath->query('//article[@data-fit="blocked"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $choice);
        $this->assertSame(0, $xpath->query('.//button', $choice)->length);
        $this->assertGreaterThan(0, $xpath->query('.//ul/li', $choice)->length);
        foreach ($timeline->viewData('choices')->first()->issues as $issue) {
            $this->assertStringContainsString($issue['message'], $choice->textContent);
        }
        $timeline->call('selectCellShift', $this->shift->id, 1)->assertHasErrors('workflow');
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(1, $xpath->query('//p[@role="alert"][contains(concat(" ",normalize-space(@class)," ")," rt-timeline-planner__error ")]')->length);
        $timeline->call('openCell', $this->ben->id, '2027-05-14')->assertSee('Keine offenen Schichten an diesem Tag.');
        $this->assertSame(0, ShiftAssignment::count());

        $source = file_get_contents(resource_path('views/livewire/operations/staff-timeline.blade.php'));
        $styles = file_get_contents(resource_path('css/timeline-planning-actions.css'));
        $this->assertStringContainsString('rt-timeline-planner__reasons', $source);
        $this->assertStringContainsString('@foreach($planningReasons as $reason)<li>{{ $reason }}</li>@endforeach', $source);
        $this->assertStringContainsString('.rt-timeline-planner__close { display: grid; flex: 0 0 44px; width: 44px; height: 44px;', $styles);
        $this->assertMatchesRegularExpression('/\.rt-timeline-planner__footer\s*\{[^}]*position: sticky;[^}]*bottom: 0;/', $styles);
        $this->assertStringContainsString('.rt-timeline-planner__status-option:has(input:focus-visible)', $styles);
        $this->assertStringContainsString('@media (max-width: 399px)', $styles);
        $reducedMotion = substr($styles, strrpos($styles, '@media (prefers-reduced-motion: reduce)'));
        $this->assertMatchesRegularExpression('/\.rt-timeline-planner__confirm \.fa-spinner-third[^}]*\{\s*animation: none;/', $reducedMotion);
    }

    public function test_distribution_sidebar_assigns_directly_moves_on_and_rejects_full_or_stale_shifts(): void
    {
        $next = Shift::create(['order_id' => $this->shift->order_id, 'title' => 'Offener Freitag', 'role_name' => 'Tf', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-05-14T08:00', 'ends_at' => '2027-05-14T16:00', 'required_staff' => 1, 'planned_break_minutes' => 30, 'status' => 'draft', 'created_by' => $this->manager->id, 'revision' => 1, 'published_revision' => 0]);
        $revision = (int) $this->shift->fresh()->revision;
        $panel = Livewire::actingAs($this->manager)->withQueryParams(['distribution' => '1'])->test(ShiftManagement::class)->assertSet('distributionOpen', true)
            ->call('selectDistributionShift', $this->shift->id)->assertSet('distributionShiftId', $this->shift->id)
            ->assertDispatched('operations-timeline-distribution', open: true, shiftId: $this->shift->id);
        $this->assertSame(0, ShiftAssignment::count());
        // Status nur aus den reservierenden Werten.
        $panel->set('distributionStatus', 'declined')->call('assignFromDistribution', $this->shift->id, $this->ben->id, $revision)->assertHasErrors('distributionStatus');
        $this->assertSame(0, ShiftAssignment::count());
        $panel->set('distributionStatus', 'requested')->call('assignFromDistribution', $this->shift->id, $this->ben->id, $revision)
            ->assertHasNoErrors()->assertDispatched('operations-plan-changed')
            ->assertSet('distributionShiftId', $next->id);
        $assignment = ShiftAssignment::sole();
        $this->assertSame([$this->ben->id, 'requested'], [$assignment->user_id, $assignment->status->value]);
        // Voll besetzt: keine zweite Einteilung über einen alten Panelstand.
        $panel->call('assignFromDistribution', $this->shift->id, $this->anna->id, $revision)->assertHasErrors('distribution');
        $panel->set('distributionStatus', 'confirmed')->call('assignFromDistribution', $next->id, $this->anna->id, (int) $next->fresh()->revision + 3)->assertHasErrors('distribution');
        $this->assertSame(1, ShiftAssignment::count());
        $panel->call('assignFromDistribution', $next->id, $this->anna->id, (int) $next->fresh()->revision)->assertHasNoErrors();
        $this->assertSame('confirmed', ShiftAssignment::where('shift_id', $next->id)->sole()->status->value);
        $panel->call('toggleDistribution')->assertSet('distributionOpen', false)->assertSet('distributionShiftId', null)
            ->assertDispatched('operations-timeline-distribution', open: false, shiftId: null)
            ->call('assignFromDistribution', $next->id, $this->ben->id, 1)->assertStatus(422);
        $this->assertSame(2, ShiftAssignment::count());
    }

    public function test_header_suggestion_slider_has_two_positions_without_changing_the_shared_primitive(): void
    {
        $styles = file_get_contents(resource_path('css/timeline-planning-actions.css'));
        $selector = '.rt-timeline-suggestions-toggle .rt-ui-toggle--label-inside';
        $rule = function (string $target) use ($styles): string {
            $this->assertSame(1, preg_match('/'.preg_quote($target, '/').'\s*\{([^}]*)\}/', $styles, $matches));

            return $matches[1];
        };
        $control = $rule($selector.' .rt-ui-toggle-control');
        $track = $rule($selector.' .rt-ui-toggle-control::after');
        $knob = $rule($selector.' .rt-ui-toggle-control::before');
        $activeTrack = $rule($selector.' input:checked + .rt-ui-toggle-control::after');
        $activeKnob = $rule($selector.' input:checked + .rt-ui-toggle-control::before');

        $this->assertStringContainsString('--rt-toggle-knob: 18px', $control);
        $this->assertStringContainsString('--rt-toggle-travel: 16px', $control);
        $this->assertStringNotContainsString('--rt-toggle-travel: 0', $control);
        $this->assertStringContainsString('height: 44px', $control);
        $this->assertStringContainsString('padding: 0 6px 0 54px', $control);
        foreach ([$track, $activeTrack] as $state) {
            $this->assertStringContainsString('width: 38px', $state);
            $this->assertStringContainsString('height: 22px', $state);
            $this->assertStringContainsString('transform: translateY(-50%)', $state);
            $this->assertStringContainsString('border: 0', $state);
        }
        $this->assertStringContainsString('var(--rt-shell-muted, #637188)', $track);
        $this->assertStringContainsString('var(--rt-shell-accent, #e4002b)', $activeTrack);
        $this->assertStringContainsString('z-index: 2', $knob);
        $this->assertStringContainsString('background: var(--rt-surface, #fff)', $activeKnob);
        $this->assertStringContainsString('transform 180ms', $knob);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\)\s*\{\s*'.preg_quote($selector, '/').' \.rt-ui-toggle-control::before,\s*'.preg_quote($selector, '/').' \.rt-ui-toggle-control::after\s*\{\s*transition: none;\s*\}/', $styles);

        $sharedStyles = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('transform: translate(var(--rt-toggle-travel), -50%)', $sharedStyles);
        $this->assertStringContainsString('--rt-toggle-travel: 1.25rem', $sharedStyles);
        $this->assertStringNotContainsString('rt-timeline-suggestions-toggle', $sharedStyles);
    }

    public function test_blocked_person_sees_reason_without_selection_or_ghost(): void
    {
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'vacation', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $this->timeline()->call('openCell', $this->ben->id, '2027-05-13')->assertViewHas('choices', fn ($choices) => $choices->count() === 1 && ! $choices->first()->eligible)
            ->assertDontSee('Auswählen')->call('selectCellShift', $this->shift->id, 1)->assertHasErrors('workflow')->assertSet('planningShiftId', null);
        $this->timeline()->call('toggleSuggestions')->assertViewHas('planningPreview', fn ($preview) => $preview['proposals']->pluck('user.id')->all() === [$this->anna->id]);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_stale_selection_and_stale_confirm_are_rejected(): void
    {
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13');
        $this->shift->forceFill(['revision' => 2])->save();
        $timeline->call('selectCellShift', $this->shift->id, 1)->assertHasErrors('workflow')->assertSet('planningShiftId', null);
        $timeline->call('selectCellShift', $this->shift->id, 2)->assertHasNoErrors();
        $this->shift->forceFill(['revision' => 3])->save();
        $timeline->call('confirmAssignment')->assertHasErrors('workflow');
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_concurrent_fill_or_new_absence_cannot_be_overridden_by_confirmation(): void
    {
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13')->call('selectCellShift', $this->shift->id, 1);
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'unavailable', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $timeline->call('confirmAssignment')->assertHasErrors('workflow');
        $this->assertSame(0, ShiftAssignment::count());
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $this->anna->id, 'status' => 'requested', 'assigned_by' => $this->manager->id]);
        $timeline->call('confirmAssignment')->assertHasErrors('workflow');
        $this->assertSame(1, ShiftAssignment::count());
    }

    public function test_ghost_click_is_read_only_and_rechecks_ranking_and_revision(): void
    {
        EmployeeAvailability::create(['user_id' => $this->ben->id, 'kind' => 'preferred', 'from' => '2027-05-13', 'until' => '2027-05-13', 'weekdays' => [4], 'whole_day' => true, 'timezone' => 'Europe/Berlin']);
        $timeline = $this->timeline()->call('toggleSuggestions')->assertSee('data-timeline-proposal', false)->call('openSuggestion', $this->shift->id, $this->ben->id, 1)->assertSet('planningUserId', $this->ben->id)->assertSee('Wunschdienst');
        $this->assertSame(0, ShiftAssignment::count());
        $timeline->set('assignmentOpen', false);
        $this->shift->forceFill(['revision' => 2])->save();
        $timeline->call('openSuggestion', $this->shift->id, $this->ben->id, 1)->assertHasErrors('workflow')->assertSet('assignmentOpen', false);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_open_sidebar_defers_proposals_and_reuses_the_preview_until_the_plan_changes(): void
    {
        $previews = new \ArrayObject(['count' => 0]);
        $this->app->bind(TimelinePlanningSuggestionService::class, fn () => new class($previews) extends TimelinePlanningSuggestionService
        {
            public function __construct(private \ArrayObject $previews) {}

            public function preview(string $from, string $until, User $actor): array
            {
                $this->previews['count']++;

                return parent::preview($from, $until, $actor);
            }
        });
        EmployeeAvailability::create(['user_id' => $this->ben->id, 'kind' => 'preferred', 'from' => '2027-05-13', 'until' => '2027-05-13', 'weekdays' => [4], 'whole_day' => true, 'timezone' => 'Europe/Berlin']);
        // Mit offenem Seitenpanel geöffnet: Plan sofort, Vorschläge erst per wire:init.
        $timeline = Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-05-10', 'until' => '2027-05-16', 'planningEnabled' => true, 'showSuggestions' => true])
            ->assertSet('suggestionsReady', false)
            ->assertSee('wire:init="loadSuggestions"', false)
            ->assertDontSee('data-timeline-proposal', false);
        $this->assertSame(0, $previews['count']);
        $timeline->call('loadSuggestions')->assertSet('suggestionsReady', true)
            ->assertSee('data-timeline-proposal', false)->assertDontSee('data-timeline-suggestions-pending', false);
        $this->assertSame(1, $previews['count']);
        // Fokuswechsel und Klick rechnen die Vorschau nicht neu.
        $timeline->dispatch('operations-timeline-distribution', open: true, shiftId: $this->shift->id)
            ->call('openSuggestion', $this->shift->id, $this->ben->id, 1)->assertSet('assignmentOpen', true);
        $this->assertSame(1, $previews['count']);
        // Eigene Planänderung: neuer Stand.
        $timeline->set('assignmentOpen', false)->dispatch('operations-plan-changed')->assertSet('previewVersion', 1);
        $this->assertSame(2, $previews['count']);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_a_remembered_proposal_is_rechecked_against_new_absences(): void
    {
        EmployeeAvailability::create(['user_id' => $this->ben->id, 'kind' => 'preferred', 'from' => '2027-05-13', 'until' => '2027-05-13', 'weekdays' => [4], 'whole_day' => true, 'timezone' => 'Europe/Berlin']);
        $timeline = $this->timeline()->call('toggleSuggestions')->assertSee('data-timeline-proposal', false)
            ->call('openSuggestion', $this->shift->id, $this->ben->id, 1)->assertSet('assignmentOpen', true)->set('assignmentOpen', false);
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'vacation', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $timeline->call('openSuggestion', $this->shift->id, $this->ben->id, 1)->assertHasErrors('workflow')->assertSet('assignmentOpen', false);
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_proposals_and_repeated_switches_never_change_real_event_geometry(): void
    {
        $existing = $this->shift->replicate(['public_id']);
        $existing->starts_at = '2027-05-14T08:00';
        $existing->ends_at = '2027-05-14T16:00';
        $existing->save();
        ShiftAssignment::create(['shift_id' => $existing->id, 'user_id' => $this->anna->id, 'status' => 'confirmed', 'assigned_by' => $this->manager->id]);
        $geometry = fn ($rows) => json_encode($rows->map(fn ($row) => ['id' => $row['user']->id, 'events' => $row['events'], 'lanes' => $row['lane_count'], 'days' => $row['days']])->all());
        $before = '';
        $timeline = $this->timeline()->assertViewHas('rows', function ($rows) use (&$before, $geometry) {
            $before = $geometry($rows);

            return true;
        });
        foreach ([true, false, true, false] as $state) {
            $timeline->call('toggleSuggestions')->assertSet('showSuggestions', $state)->assertViewHas('rows', function ($rows) use ($before, $geometry) {
                $this->assertSame($before, $geometry($rows));

                return true;
            });
        }
        $this->assertSame(1, ShiftAssignment::count());
        $css = file_get_contents(resource_path('css/timeline-planning-actions.css'));
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $css);
        $this->assertStringContainsString("[data-in-view='true']", $css);
        // Suggestions must stay outside event layout, not freeze the whole controller:
        // staff-timeline.test.js separately checks real lane geometry and scroll behavior.
        $this->assertMatchesRegularExpression('/\.rt-timeline-proposals\s*\{[^}]*position:\s*absolute/', $css);
        $this->assertStringContainsString("track.querySelectorAll('.rt-personnel-timeline-event')", file_get_contents(resource_path('js/staff-timeline.js')));
    }

    public function test_search_and_load_more_preserve_preview_and_cell_keys(): void
    {
        for ($i = 0; $i < 25; $i++) {
            User::factory()->create(['name' => 'QA Staff '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'role' => 'staff', 'status' => true]);
        }
        $this->timeline()->call('toggleSuggestions')->call('loadMore')->assertViewHas('users', fn ($users) => $users->count() === 27)->set('search', 'Ben Beta')
            ->assertViewHas('users', fn ($users) => $users->count() === 1)->assertSee('staff-day-'.$this->ben->id.'-2027-05-13', false)->assertSet('showSuggestions', true);
    }

    public function test_bad_date_unknown_user_and_absence_only_cannot_prepare_assignment(): void
    {
        $this->timeline()->call('openCell', $this->ben->id, '2027-05-20')->assertStatus(422);
        Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-05-10', 'until' => '2027-05-16', 'planningEnabled' => true, 'absencesOnly' => true])
            ->assertDontSee('data-timeline-cell-action', false)->call('toggleSuggestions')->assertForbidden();
    }

    public function test_unknown_person_never_prepares_an_assignment(): void
    {
        $this->timeline()
            ->call('previewCell', 999999, '2027-05-13')->assertOk()
            ->assertReturned(fn ($result) => $result['label'] === 'Nicht einteilbar')
            ->call('openCell', 999999, '2027-05-13')->assertOk()->assertReturned(false)
            ->assertSet('assignmentOpen', false)->assertSet('planningUserId', null);
    }

    public function test_an_existing_assignment_remains_visible_after_the_employee_loses_planning_eligibility(): void
    {
        (require database_path('migrations/2026_10_06_100000_create_planning_enhancements.php'))->up();
        (require database_path('migrations/2026_11_23_190000_create_duty_activities.php'))->up();
        $team = Team::forceCreate(['name' => 'Mitarbeiter', 'personal_team' => false, 'user_id' => $this->manager->id]);
        $team->users()->attach([$this->anna->id, $this->ben->id]);
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $this->anna->id, 'status' => 'confirmed', 'assigned_by' => $this->manager->id]);

        $timeline = $this->timeline();
        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(1, $xpath->query('./button[@data-timeline-cell-action]', $this->timelineDay($xpath, $this->anna, '2027-05-13'))->length);

        $team->users()->detach($this->anna->id);
        $timeline->call('previewCell', $this->anna->id, '2027-05-13')->assertOk()
            ->assertReturned(fn ($result) => $result['label'] === 'Nicht einteilbar')
            ->call('openCell', $this->anna->id, '2027-05-13')->assertOk()->assertReturned(false)
            ->assertDispatched('swal:toast', type: 'warning', text: 'Die Person ist aktuell nicht für neue Zuteilungen verfügbar.')
            ->assertSet('assignmentOpen', false)->assertSee('Offener Donnerstag');

        $xpath = $this->timelineXPath($timeline);
        $this->assertSame(0, $xpath->query('./button[@data-timeline-cell-action]', $this->timelineDay($xpath, $this->anna, '2027-05-13'))->length);
        $this->assertSame(1, $xpath->query('./button[@data-timeline-cell-action]', $this->timelineDay($xpath, $this->ben, '2027-05-13'))->length);
        $timeline->call('openCell', $this->ben->id, '2027-05-13')->assertOk()->assertReturned(true)
            ->assertSet('assignmentOpen', true)->assertSet('planningUserId', $this->ben->id);
        $this->assertSame(1, ShiftAssignment::count());
    }

    public function test_closed_order_or_actual_start_after_selection_is_rechecked_inside_lock_boundary(): void
    {
        $timeline = $this->timeline()->call('openCell', $this->ben->id, '2027-05-13')->call('selectCellShift', $this->shift->id, 1);
        $this->shift->order->update(['status' => 'completed']);
        $timeline->call('confirmAssignment')->assertHasErrors('workflow');
        $this->assertSame(0, ShiftAssignment::count());
        $this->shift->order->update(['status' => 'confirmed']);
        $this->travelTo(CarbonImmutable::parse('2027-05-13T08:01:00+02:00'));
        $timeline->call('confirmAssignment')->assertHasErrors('workflow');
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_targets_are_locked_and_status_cannot_accept_non_reserving_values(): void
    {
        $this->timeline()->call('openCell', $this->ben->id, '2027-05-13')->call('selectCellShift', $this->shift->id, 1)->set('assignmentStatus', 'cancelled')->call('confirmAssignment')->assertHasErrors('assignmentStatus');
        $this->assertSame(0, ShiftAssignment::count());
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->timeline()->set('planningUserId', $this->ben->id);
    }

    public function test_repeated_dst_hour_keeps_offsets_in_choices_and_confirmation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-10-30T07:00:00+02:00'));
        $this->shift->forceFill(['starts_at' => CarbonImmutable::parse('2027-10-31T02:45:00+02:00'), 'ends_at' => CarbonImmutable::parse('2027-10-31T02:15:00+01:00'), 'planned_break_minutes' => 0])->save();
        Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-10-30', 'until' => '2027-11-01', 'planningEnabled' => true])
            ->call('openCell', $this->ben->id, '2027-10-31')->assertViewHas('choices', fn ($choices) => str_contains($choices->first()->period, '+02:00') && str_contains($choices->first()->period, '+01:00'))
            ->call('selectCellShift', $this->shift->id, 1)->assertSee('31.10. 02:45 +02:00')->assertSee('31.10. 02:15 +01:00');
        $this->assertSame(0, ShiftAssignment::count());
    }

    public function test_hover_is_read_only_and_reports_suitable_blocked_and_empty_without_opening(): void
    {
        $timeline = $this->timeline()->call('previewCell', $this->ben->id, '2027-05-13')
            ->assertReturned(['state' => 'suitable', 'label' => '1 passend', 'detail' => 'Vorläufig geprüft · zum Auswählen klicken'])
            ->assertSet('assignmentOpen', false)->assertSet('planningUserId', null);
        AbsenceRequest::create(['user_id' => $this->ben->id, 'kind' => 'vacation', 'status' => 'approved', 'starts_at' => '2027-05-13T00:00', 'ends_at' => '2027-05-14T00:00', 'timezone' => 'Europe/Berlin']);
        $timeline->call('previewCell', $this->ben->id, '2027-05-13')
            ->assertReturned(['state' => 'blocked', 'label' => 'Keine passende Schicht', 'detail' => 'Details und Konfliktgründe per Klick anzeigen.']);
        $timeline->call('previewCell', $this->ben->id, '2027-05-14')
            ->assertReturned(['state' => 'empty', 'label' => 'Keine offenen Dienste', 'detail' => 'Für diesen Tag ist nichts zu verteilen.']);
        $this->assertSame(0, ShiftAssignment::count());
        $this->timeline(false)->call('previewCell', $this->ben->id, '2027-05-13')->assertForbidden();
        $this->timeline()->call('previewCell', $this->ben->id, '2027-06-13')->assertStatus(422);
    }

    public function test_workload_uses_real_daily_targets_and_never_infers_from_profile_prose(): void
    {
        $this->ben->profile()->create(['weekly_working_hours' => '40 Stunden']);
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $this->ben->id, 'status' => 'requested', 'assigned_by' => $this->manager->id]);
        $this->timeline()->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['target'] === null && $rows[$this->ben->id]['ratio'] === null && $rows[$this->ben->id]['requested'] === 450.0);
        $model = EmployeeWorkModel::create(['user_id' => $this->ben->id, 'name' => 'QA', 'status' => 'active', 'starts_on' => '2027-05-10', 'timezone' => 'Europe/Berlin', 'weekly_target_minutes' => 2400, 'daily_minutes' => [1 => 480, 2 => 480, 3 => 480, 4 => 480, 5 => 480, 6 => 0, 7 => 0], 'created_by' => $this->manager->id]);
        $this->timeline()->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['target'] === 2400 && $rows[$this->ben->id]['percent'] === 19);
        Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-05-13', 'until' => '2027-05-13', 'planningEnabled' => true])
            ->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['target'] === 480 && $rows[$this->ben->id]['percent'] === 94);
        $model->update(['ends_on' => '2027-05-12']);
        $this->timeline()->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['target'] === null && $rows[$this->ben->id]['missing_days'] === 4);
    }

    public function test_workload_counts_training_and_true_dst_duration_without_inventing_clipped_breaks(): void
    {
        $this->shift->forceFill(['starts_at' => CarbonImmutable::parse('2027-10-30T22:00+02:00'), 'ends_at' => CarbonImmutable::parse('2027-10-31T06:00+01:00')])->save();
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $this->ben->id, 'status' => 'confirmed', 'assigned_by' => $this->manager->id]);
        $training = PersonnelTraining::create(['title' => 'QA Training', 'starts_at' => '2027-10-31T12:00', 'ends_at' => '2027-10-31T14:00', 'timezone' => 'Europe/Berlin', 'capacity' => 1, 'created_by' => $this->manager->id]);
        PersonnelTrainingParticipant::create(['personnel_training_id' => $training->id, 'user_id' => $this->ben->id, 'status' => 'confirmed', 'created_by' => $this->manager->id]);
        Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-10-30', 'until' => '2027-10-31', 'planningEnabled' => true])
            ->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['confirmed'] === 510.0 && $rows[$this->ben->id]['training'] === 120.0 && $rows[$this->ben->id]['planned'] === 630.0);
        Livewire::actingAs($this->manager)->test(StaffTimeline::class, ['from' => '2027-10-31', 'until' => '2027-10-31', 'planningEnabled' => true])
            ->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['confirmed'] === 420.0 && $rows[$this->ben->id]['clipped_breaks']);
    }

    public function test_known_zero_target_warns_about_planned_hours_without_inventing_a_percentage(): void
    {
        EmployeeWorkModel::create(['user_id' => $this->ben->id, 'name' => 'QA zero', 'status' => 'active', 'starts_on' => '2027-05-10', 'timezone' => 'Europe/Berlin', 'weekly_target_minutes' => 0, 'daily_minutes' => array_fill(1, 7, 0), 'created_by' => $this->manager->id]);
        ShiftAssignment::create(['shift_id' => $this->shift->id, 'user_id' => $this->ben->id, 'status' => 'requested', 'assigned_by' => $this->manager->id]);
        $this->timeline()->assertViewHas('workloads', fn ($rows) => $rows[$this->ben->id]['target'] === 0 && $rows[$this->ben->id]['percent'] === null && $rows[$this->ben->id]['state'] === 'over');
    }
}
