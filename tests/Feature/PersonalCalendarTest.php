<?php

namespace Tests\Feature;

use App\Livewire\Operations\MyWork;
use App\Models\AbsenceRequest;
use App\Models\Customer;
use App\Models\OperationAudit;
use App\Models\Order;
use App\Models\PersonnelTraining;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftSection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class PersonalCalendarTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private User $employee;

    private string $compiledViews;

    private array $previousCompiledEnvironment;

    protected function setUp(): void
    {
        $this->previousCompiledEnvironment = [getenv('VIEW_COMPILED_PATH'), $_ENV['VIEW_COMPILED_PATH'] ?? null, $_SERVER['VIEW_COMPILED_PATH'] ?? null];
        $this->compiledViews = sys_get_temp_dir().'/railtime-calendar-dialog-'.bin2hex(random_bytes(8));
        mkdir($this->compiledViews, 0777, true);
        putenv('VIEW_COMPILED_PATH='.$this->compiledViews);
        $_ENV['VIEW_COMPILED_PATH'] = $_SERVER['VIEW_COMPILED_PATH'] = $this->compiledViews;
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        (require database_path('migrations/2026_07_18_000001_create_activity_log_table.php'))->up();
        $this->travelTo(CarbonImmutable::parse('2026-09-17 08:00', 'Europe/Berlin'));
        config(['operations.display_timezone' => 'Europe/Berlin']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->employee = User::factory()->create(['role' => 'staff', 'status' => true]);
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
        } finally {
            if (str_starts_with($this->compiledViews, sys_get_temp_dir().'/railtime-calendar-dialog-')) {
                File::deleteDirectory($this->compiledViews);
            }
            parent::tearDown();
            putenv($this->previousCompiledEnvironment[0] === false ? 'VIEW_COMPILED_PATH' : 'VIEW_COMPILED_PATH='.$this->previousCompiledEnvironment[0]);
            foreach (['_ENV', '_SERVER'] as $index => $environment) {
                if ($this->previousCompiledEnvironment[$index + 1] === null) {
                    unset($GLOBALS[$environment]['VIEW_COMPILED_PATH']);
                } else {
                    $GLOBALS[$environment]['VIEW_COMPILED_PATH'] = $this->previousCompiledEnvironment[$index + 1];
                }
            }
        }
    }

    private function assignment(?User $user = null, array $values = []): ShiftAssignment
    {
        $customer = Customer::create(['company_name' => 'Persönlicher Kunde', 'is_active' => true]);
        $order = Order::create(['customer_id' => $customer->id, 'title' => 'Leistung', 'status' => 'confirmed', 'priority' => 'normal', 'timezone' => 'Europe/Berlin', 'starts_at' => now(), 'ends_at' => now()->addDays(30), 'required_staff' => 1]);
        $shift = Shift::forceCreate(array_merge(['order_id' => $order->id, 'title' => 'Mein veröffentlichter Dienst', 'role_name' => 'Tf', 'location_name' => 'Hamburg', 'timezone' => 'Europe/Berlin', 'starts_at' => '2026-09-17 10:00', 'ends_at' => '2026-09-17 18:00', 'status' => 'open', 'required_staff' => 1, 'planned_break_minutes' => 30, 'revision' => 1, 'published_revision' => 1], $values));

        return ShiftAssignment::forceCreate(['user_id' => ($user ?? $this->employee)->id, 'shift_id' => $shift->id, 'status' => 'requested', 'plan_revision' => 1]);
    }

    private function absence(?User $user = null, array $values = []): AbsenceRequest
    {
        return AbsenceRequest::create(array_merge(['user_id' => ($user ?? $this->employee)->id, 'kind' => 'vacation', 'status' => 'pending', 'timezone' => 'Europe/Berlin', 'starts_at' => '2026-09-18 00:00', 'ends_at' => '2026-09-20 00:00', 'note' => 'Meine persönliche Notiz'], $values));
    }

    private function assertAgendaTimeGutter(string $html, string $day, string $eventId, array $expected): void
    {
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $gutters = $xpath->query('//section[contains(@aria-labelledby, "-'.$day.'-title")]//button[@data-personal-event="'.$eventId.'"]/span[contains(concat(" ", normalize-space(@class), " "), " rt-pcal-agenda-time ")]');
        $this->assertSame(1, $gutters->length, 'Expected one visible agenda gutter for '.$eventId.' on '.$day);
        $gutter = $gutters->item(0);
        $parts = $xpath->query('./span', $gutter);
        $actual = $parts->length > 0
            ? array_map(fn (\DOMNode $part): string => trim($part->textContent), iterator_to_array($parts))
            : [trim($gutter->textContent)];
        $this->assertSame($expected, $actual, 'Actual gutter text must show times independently of accessible labels.');
    }

    public function test_calendar_views_contain_only_own_visible_events_with_shared_controls(): void
    {
        $this->assignment();
        $ownAbsence = $this->absence();
        $other = User::factory()->create(['role' => 'staff']);
        $this->assignment($other, ['title' => 'Fremder Dienst']);
        $this->absence($other, ['note' => 'Fremde Notiz']);
        $this->assignment(null, ['title' => 'Unveröffentlicht', 'published_revision' => 0]);
        $this->absence(null, ['status' => 'rejected']);
        $test = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule');
        foreach (['day', 'week', 'month', 'list'] as $view) {
            $test->call('switchView', $view)->assertSee('Mein veröffentlichter Dienst')
                ->assertDontSee('Fremder Dienst')->assertDontSee('Fremde Notiz')->assertDontSee('Unveröffentlicht')
                ->assertSeeHtml('data-calendar-view="'.$view.'"')
                ->assertSeeHtml('personal-calendar-view-toggle')->assertSeeHtml('personal-calendar-anchor-date');
            $this->assertCount($view === 'day' ? 1 : 2, $test->viewData('calendarEvents'));
        }
        $test->call('openCalendarEvent', 'absence-'.$ownAbsence->id)->assertSet('calendarEventOpen', true)
            ->assertSee('Meine persönliche Notiz')->assertSeeHtml('role="dialog"');
    }

    public function test_week_bars_open_their_own_details_and_empty_days_remain_selectable(): void
    {
        $first = $this->assignment();
        $second = $this->assignment(null, ['title' => 'Zweiter eigener Dienst', 'starts_at' => '2026-09-17 12:00', 'ends_at' => '2026-09-17 14:00']);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('switchView', 'week');

        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$ui->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        foreach ([$first, $second] as $assignment) {
            $eventId = 'shift-'.$assignment->id;
            $bars = $xpath->query('//*[@data-calendar-bar="'.$eventId.'"]');
            $this->assertSame(1, $bars->length);
            $bar = $bars->item(0);
            $this->assertSame('button', $bar->nodeName, 'Each timed weekly event must be keyboard actionable.');
            $this->assertSame('button', $bar->getAttribute('type'));
            $this->assertSame("openCalendarEvent('".$eventId."')", $bar->getAttribute('wire:click'));
            $this->assertStringContainsString($assignment->shift->title, $bar->getAttribute('aria-label'));
            $this->assertStringContainsString('Details öffnen', $bar->getAttribute('aria-label'));
            $this->assertNotSame('true', $bar->getAttribute('aria-hidden'));
        }
        $emptyDay = $xpath->query('//button[contains(concat(" ", normalize-space(@class), " "), " rt-pcal-column-select ") and @*[name()="wire:click"]="selectCalendarDay(\'2026-09-18\')"]');
        $this->assertSame(1, $emptyDay->length, 'The day selection action must remain available behind event bars.');

        $ui->call('openCalendarEvent', 'shift-'.$second->id)->assertSet('calendarEventOpen', true)
            ->assertSet('selectedCalendarEventId', 'shift-'.$second->id)->assertSee('Zweiter eigener Dienst')
            ->call('closeCalendarEvent')->call('selectCalendarDay', '2026-09-18')
            ->assertSet('calendarEventOpen', false)->assertSet('viewMode', 'week')->assertSet('anchorDate', '2026-09-18');
    }

    public function test_paged_calendar_agendas_retain_every_event_and_native_detail_action(): void
    {
        $assignments = collect(range(0, 7))->map(fn (int $index) => $this->assignment(null, [
            'title' => 'Vollständiger eigener Dienst '.($index + 1),
            'starts_at' => CarbonImmutable::parse('2026-09-17 05:00', 'Europe/Berlin')->addHours($index),
            'ends_at' => CarbonImmutable::parse('2026-09-17 05:00', 'Europe/Berlin')->addHours($index + 1),
        ]));
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule');

        foreach (['month', 'list'] as $view) {
            $ui->call('switchView', $view)->assertSet('viewMode', $view);
            $document = new \DOMDocument;
            $document->loadHTML('<?xml encoding="UTF-8">'.$ui->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $this->assertSame(1, $xpath->query('//*[@data-calendar-agenda]//*[contains(concat(" ", normalize-space(@class), " "), " rt-viewport-pager ")]')->length);
            $this->assertSame(8, $xpath->query('//*[@data-calendar-agenda]//*[@data-viewport-item]')->length, 'Paging must keep all owned data in the bounded agenda.');
            foreach ($assignments as $assignment) {
                $buttons = $xpath->query('//*[@data-calendar-agenda]//button[@data-personal-event="shift-'.$assignment->id.'"]');
                $this->assertSame(1, $buttons->length);
                $this->assertSame("openCalendarEvent('shift-".$assignment->id."')", $buttons->item(0)->getAttribute('wire:click'));
            }
            $this->assertAgendaTimeGutter($ui->html(), '2026-09-17', 'shift-'.$assignments->last()->id, ['12:00', '13:00']);
        }

        $ui->call('openCalendarEvent', 'shift-'.$assignments->last()->id)
            ->assertSet('calendarEventOpen', true)->assertSee('Vollständiger eigener Dienst 8')
            ->call('closeCalendarEvent')->assertSet('calendarEventOpen', false)->assertSet('viewMode', 'list');
    }

    public function test_today_overview_hides_foreign_duties_and_open_day_jumps_to_the_day(): void
    {
        $this->assignment();
        $other = User::factory()->create(['role' => 'staff']);
        $this->assignment($other, ['title' => 'Fremder Dienst', 'location_name' => 'München Nord']);
        $test = Livewire::actingAs($this->employee)->test(MyWork::class)->assertSet('tab', 'today')
            ->assertDontSee('Fremder Dienst')->assertDontSee('München Nord');
        $test->call('openDay', '2026-09-18')->assertSet('tab', 'schedule')->assertSet('viewMode', 'day')->assertSet('anchorDate', '2026-09-18');
        $test->call('openDay', 'kein-datum')->assertNotFound();
    }

    public function test_navigation_date_validation_and_deep_link(): void
    {
        $test = Livewire::withQueryParams(['tab' => 'schedule'])->actingAs($this->employee)->test(MyWork::class)
            ->assertSet('tab', 'schedule')->call('switchView', 'month')->set('anchorDate', '2027-01-31')
            ->call('nextPeriod')->assertSet('anchorDate', '2027-02-28')
            ->call('previousPeriod')->assertSet('anchorDate', '2027-01-28')
            ->call('showDay', '2026-09-18')->assertSet('viewMode', 'day')
            ->call('previousPeriod')->assertSet('anchorDate', '2026-09-17')
            ->call('switchView', 'week')->call('nextPeriod')->assertSet('anchorDate', '2026-09-24')
            ->call('today')->assertSet('anchorDate', '2026-09-17');
        $test->set('anchorDate', '2026-02-31')->assertHasErrors('anchorDate');
        $test->call('today')->assertHasNoErrors('anchorDate');
        $test->call('switchView', 'bad')->assertNotFound();
    }

    public function test_details_reauthorize_own_shift_and_close_after_decline_or_withdrawal(): void
    {
        $assignment = $this->assignment();
        $absence = $this->absence();
        $test = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')
            ->call('openCalendarEvent', 'shift-'.$assignment->id)->assertSet('calendarEventOpen', true)
            ->assertSee('Dienst bestätigen')->call('respond', $assignment->id, 1, false)
            ->assertSet('calendarEventOpen', false)->assertDontSee('Mein veröffentlichter Dienst')
            ->call('openCalendarEvent', 'absence-'.$absence->id)->call('withdraw', $absence->id, 1)
            ->assertSet('calendarEventOpen', false);
        $this->assertCount(0, $test->viewData('calendarEvents'));
        $other = User::factory()->create(['role' => 'staff']);
        $foreign = $this->assignment($other);
        Livewire::actingAs($this->employee)->test(MyWork::class)->call('openCalendarEvent', 'shift-'.$foreign->id)->assertNotFound();
        $foreignAbsence = $this->absence($other);
        Livewire::actingAs($this->employee)->test(MyWork::class)->call('openCalendarEvent', 'absence-'.$foreignAbsence->id)->assertNotFound();
        Livewire::actingAs($this->employee)->test(MyWork::class)->call('openCalendarEvent', 'invalid')->assertNotFound();
    }

    public function test_stale_plan_details_keep_local_time_and_published_fields_without_actions(): void
    {
        $assignment = $this->assignment();
        $shift = $assignment->shift;
        $snapshot = $shift->only(['order_id', 'title', 'role_name', 'starts_at', 'ends_at', 'timezone', 'location_name', 'planned_break_minutes']);
        $shift->forceFill(['published_snapshot' => $snapshot, 'revision' => 2, 'title' => 'Geheimer Entwurf', 'starts_at' => now()->addMonth(), 'ends_at' => now()->addMonth()->addHours(8)])->save();
        Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')
            ->call('openCalendarEvent', 'shift-'.$assignment->id)->assertSee('Mein veröffentlichter Dienst')
            ->assertSee('10:00')->assertSee('Planänderung in Prüfung')->assertDontSee('Geheimer Entwurf')
            ->assertDontSee('Dienst bestätigen')->assertDontSee('Dienst starten')
            ->call('nextPeriod')->assertSet('calendarEventOpen', false);
        $this->assertSame(1, $shift->fresh()->published_revision);
    }

    public function test_day_ranges_cover_dst_and_exclude_exact_end_boundary(): void
    {
        foreach (['2026-03-29', '2026-10-25'] as $day) {
            $from = CarbonImmutable::parse($day, 'Europe/Berlin');
            $assignment = $this->assignment(null, ['starts_at' => $from->subHour(), 'ends_at' => $from->addDay()]);
            $test = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('showDay', $day);
            $this->assertSame(['shift-'.$assignment->id], $test->viewData('calendarEvents')->pluck('id')->all());
            $this->assertCount(1, $test->viewData('calendarDays'));
            $test->call('nextPeriod');
            $this->assertCount(0, $test->viewData('calendarEvents'));
        }
    }

    public function test_inactive_staff_and_administrators_cannot_use_personal_scope(): void
    {
        foreach ([['role' => 'staff', 'status' => false], ['role' => 'admin', 'status' => true]] as $values) {
            Livewire::actingAs(User::factory()->create($values))->test(MyWork::class)->assertForbidden();
        }
    }

    public function test_calendar_shift_uses_the_shared_dialog_with_native_actions_and_one_opening_audit(): void
    {
        $assignment = $this->assignment();
        $this->absence();
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('openCalendarEvent', 'shift-'.$assignment->id)
            ->assertSeeHtml('data-personal-request-dialog')->assertSeeHtml('data-personal-request-map')->assertSeeHtml('data-request-calendar')
            ->assertSeeHtml('wire:key="personal-calendar-shift-dialog-')->assertDontSeeHtml('wire:key="personal-calendar-other-dialog-')
            ->assertSeeHtml('data-has-activity="false"')->assertSeeHtml('data-personal-request-heading')->assertSee('Dienst bestätigen')->assertDontSeeHtml('wire:click="respondToRequest(true)"');
        $this->assertStringContainsString(".entangle('calendarEventOpen').live", html_entity_decode($ui->html(), ENT_QUOTES));
        $selected = $ui->viewData('selectedCalendarRequest');
        $this->assertFalse($selected['can_respond']);
        $this->assertSame('', $selected['notice']);
        $this->assertSame($assignment->id, $selected['row']['id']);
        $this->assertSame('requested', $selected['row']['status']);
        $this->assertSame('Hamburg', $selected['row']['location_preview']['place']);
        $this->assertCount(2, $ui->viewData('selectedCalendarContext')['events']);
        $this->assertSame(1, OperationAudit::where('action', 'assignment.opened')->where('subject_id', $assignment->id)->count());
        $assignment->forceFill(['status' => 'confirmed'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-09-17 10:15', 'Europe/Berlin'));
        $ui->call('$refresh')->assertSee('Bestätigt')->assertSee('Dienst starten')->assertDontSee('Dienst bestätigen');
        $this->assertSame('Dienst', $ui->viewData('selectedCalendarRequest')['row']['label']);
        $this->assertSame('confirmed', $ui->viewData('selectedCalendarRequest')['row']['status']);
        $this->assertSame(1, OperationAudit::where('action', 'assignment.opened')->where('subject_id', $assignment->id)->count());
        $ui->call('closeCalendarEvent')->assertSet('calendarEventOpen', false)->assertSet('selectedCalendarEventId', null)
            ->assertSeeHtml('wire:key="personal-calendar-other-dialog-')->assertDontSeeHtml('wire:key="personal-calendar-shift-dialog-');
        $this->assertNull($ui->viewData('selectedCalendarRequest'));
        $this->assertNull($ui->viewData('selectedCalendarContext'));
    }

    public function test_calendar_shift_changes_come_from_its_owned_published_revision(): void
    {
        $assignment = $this->assignment(null, ['revision' => 2, 'published_revision' => 2]);
        $assignment->forceFill(['plan_revision' => 2])->save();
        $change = ['label' => 'Einsatzort', 'before' => 'Public previous location', 'after' => 'Public released location'];
        foreach ([[1, []], [2, ['changes' => [$change]]]] as [$revision, $data]) {
            OperationAudit::create(['subject_type' => 'Shift', 'subject_id' => $assignment->shift_id, 'actor_id' => $this->employee->id, 'action' => 'shift.published', 'revision' => $revision, 'data' => $data, 'created_at' => now()]);
        }
        OperationAudit::create(['subject_type' => 'Shift', 'subject_id' => $assignment->shift_id, 'actor_id' => $this->employee->id, 'action' => 'shift.changed', 'revision' => 3, 'data' => ['changes' => [['label' => 'Private draft difference', 'before' => '', 'after' => 'Secret']]], 'created_at' => now()]);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('openCalendarEvent', 'shift-'.$assignment->id)
            ->assertSee('Was sich geändert hat')->assertSee('Public previous location')->assertSee('Public released location')->assertDontSee('Private draft difference');
        $this->assertSame([$change], $ui->viewData('selectedCalendarRequest')['changes']);
        $this->assertSame(2, $ui->viewData('selectedCalendarRequest')['row']['revision']);
    }

    public function test_calendar_service_tab_preserves_only_the_published_employee_activity(): void
    {
        (require database_path('migrations/2026_09_17_180000_create_operations_planning_extensions.php'))->up();
        $assignment = $this->assignment();
        $shift = $assignment->shift;
        $publishedSection = ['id' => 9, 'kind' => 'preparation', 'label' => 'Own published preparation', 'starts_at' => $shift->starts_at->toIso8601String(), 'ends_at' => $shift->starts_at->addHour()->toIso8601String(), 'timezone' => 'Europe/Berlin'];
        $shift->forceFill(['published_snapshot' => $shift->only(['order_id', 'title', 'role_name', 'starts_at', 'ends_at', 'timezone', 'location_name', 'planned_break_minutes']) + ['sections' => [$publishedSection]], 'revision' => 2])->save();
        ShiftSection::create(['shift_id' => $shift->id, 'kind' => 'travel', 'label' => 'Private current draft activity', 'starts_at' => $shift->starts_at, 'ends_at' => $shift->starts_at->addHour(), 'timezone' => 'Europe/Berlin']);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('openCalendarEvent', 'shift-'.$assignment->id)
            ->assertSeeHtml('data-has-activity="true"')->assertSee('Own published preparation')->assertDontSee('Private current draft activity')
            ->assertSee('Planänderung in Prüfung')->assertDontSee('Dienst bestätigen')->assertDontSee('Dienst starten');
        $this->assertFalse($ui->viewData('selectedCalendarRequest')['can_respond']);
        $this->assertSame(1, $ui->viewData('selectedCalendarRequest')['row']['revision']);
        $this->assertNotSame('', $ui->viewData('selectedCalendarRequest')['notice']);
        $this->assertStringContainsString('-activity', $ui->html());
    }

    public function test_absence_and_training_keep_their_existing_modal_without_shift_adapters(): void
    {
        (require database_path('migrations/2026_10_04_120000_create_workforce_personnel_foundations.php'))->up();
        $absence = $this->absence();
        $training = PersonnelTraining::create(['title' => 'Own personal training', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(4), 'timezone' => 'Europe/Berlin', 'capacity' => 5, 'status' => 'scheduled', 'created_by' => $this->employee->id]);
        $training->participants()->create(['user_id' => $this->employee->id, 'status' => 'confirmed', 'created_by' => $this->employee->id]);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')->call('openCalendarEvent', 'absence-'.$absence->id)
            ->assertSee('Meine persönliche Notiz')->assertSee('Antrag zurückziehen')->assertDontSeeHtml('data-personal-request-map');
        $this->assertNull($ui->viewData('selectedCalendarRequest'));
        $this->assertNull($ui->viewData('selectedCalendarContext'));
        $ui->call('openCalendarEvent', 'training-'.$training->id)->assertSee('Own personal training')->assertDontSee('Antrag zurückziehen')->assertDontSeeHtml('data-personal-request-map');
        $this->assertNull($ui->viewData('selectedCalendarRequest'));
        $this->assertNull($ui->viewData('selectedCalendarContext'));
        $this->assertSame(0, OperationAudit::where('action', 'assignment.opened')->count());
    }

    public function test_selecting_a_calendar_day_preserves_month_or_week_and_exposes_only_its_owned_published_events(): void
    {
        $this->assignment(null, ['title' => 'Own previous day']);
        $next = $this->assignment(null, ['title' => 'Own selected day', 'starts_at' => '2026-09-18 08:00', 'ends_at' => '2026-09-18 12:00']);
        $other = User::factory()->create(['role' => 'staff']);
        $this->assignment($other, ['title' => 'Foreign selected day', 'starts_at' => '2026-09-18 08:00', 'ends_at' => '2026-09-18 12:00']);
        $this->assignment(null, ['title' => 'Private selected draft', 'starts_at' => '2026-09-18 08:00', 'ends_at' => '2026-09-18 12:00', 'published_revision' => 0]);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule');
        foreach (['month', 'week'] as $view) {
            $ui->call('switchView', $view)->call('selectCalendarDay', '2026-09-18')
                ->assertSet('viewMode', $view)->assertSet('anchorDate', '2026-09-18')
                ->assertDontSee('Foreign selected day')->assertDontSee('Private selected draft');
            $selected = $ui->viewData('calendarLayout')['selected_day'];
            $this->assertSame('2026-09-18', $selected['date']->toDateString());
            $this->assertTrue($selected['selected']);
            $this->assertSame(['shift-'.$next->id], $selected['events']->pluck('id')->all());
            $this->assertSame(['shift-'.$next->id], array_map(fn (array $segment): string => $segment['event']->id, $selected['segments']));
            $ui->call('openCalendarEvent', 'shift-'.$next->id)->assertSet('calendarEventOpen', true)
                ->assertSeeHtml('data-personal-request-dialog')
                ->call('selectCalendarDay', '2026-09-19')->assertSet('calendarEventOpen', false)
                ->assertSet('selectedCalendarEventId', null)->assertSet('viewMode', $view);
            $this->assertSame([], $ui->viewData('calendarLayout')['selected_day']['segments']);
        }
    }

    public function test_calendar_day_selection_validates_dates_and_an_open_detail_reauthorizes_after_ownership_changes(): void
    {
        $assignment = $this->assignment();
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule')
            ->call('switchView', 'month')->call('openCalendarEvent', 'shift-'.$assignment->id)
            ->call('selectCalendarDay', '2026-02-31')->assertHasErrors('anchorDate')
            ->assertSet('calendarEventOpen', false)->assertSet('viewMode', 'month')
            ->call('today')->assertHasNoErrors('anchorDate')->assertSet('anchorDate', '2026-09-17')
            ->call('selectCalendarDay', '2026-09-17')->call('openCalendarEvent', 'shift-'.$assignment->id)
            ->assertSet('calendarEventOpen', true);
        $other = User::factory()->create(['role' => 'staff']);
        $assignment->forceFill(['user_id' => $other->id])->save();
        $ui->call('$refresh')->assertSet('calendarEventOpen', false)->assertSet('selectedCalendarEventId', null)
            ->assertDontSee('Mein veröffentlichter Dienst');
        $this->assertSame([], $ui->viewData('calendarLayout')['selected_day']['segments']);
        $ui->call('openCalendarEvent', 'shift-'.$assignment->id)->assertNotFound();
    }

    public function test_all_four_views_keep_real_overnight_overlap_and_all_day_data_with_native_event_actions(): void
    {
        $night = $this->assignment(null, ['title' => 'Own night duty', 'starts_at' => '2026-09-16 22:00', 'ends_at' => '2026-09-17 06:00']);
        $overlap = $this->assignment(null, ['title' => 'Own overlapping duty', 'starts_at' => '2026-09-17 05:30', 'ends_at' => '2026-09-17 08:00']);
        $later = $this->assignment(null, ['title' => 'Own later duty', 'starts_at' => '2026-09-17 11:00', 'ends_at' => '2026-09-17 13:00']);
        $boundary = $this->assignment(null, ['title' => 'Own midnight boundary', 'starts_at' => '2026-09-16 18:00', 'ends_at' => '2026-09-17 00:00']);
        $absence = $this->absence(null, ['starts_at' => '2026-09-17 00:00', 'ends_at' => '2026-09-18 00:00']);
        $ui = Livewire::actingAs($this->employee)->test(MyWork::class)->call('showTab', 'schedule');
        foreach (['day', 'week', 'month', 'list'] as $view) {
            $ui->call('switchView', $view)->assertSeeHtml('data-calendar-view="'.$view.'"');
            $layout = $ui->viewData('calendarLayout');
            $segments = collect($layout['selected_day']['segments'])->keyBy(fn (array $segment): string => $segment['event']->id);
            $this->assertCount(4, $segments);
            $this->assertArrayNotHasKey('shift-'.$boundary->id, $segments->all());
            $nightPart = $segments['shift-'.$night->id];
            $this->assertTrue($nightPart['continues_before']);
            $this->assertFalse($nightPart['continues_after']);
            $this->assertEqualsWithDelta(0, $nightPart['start_minute'], 0.00001);
            $this->assertEqualsWithDelta(360, $nightPart['end_minute'], 0.00001);
            $this->assertEqualsWithDelta(25, $nightPart['width'], 0.00001);
            $this->assertSame(2, $nightPart['display_lanes']);
            $this->assertNotSame($nightPart['display_lane'], $segments['shift-'.$overlap->id]['display_lane']);
            $this->assertSame(1, $segments['shift-'.$later->id]['display_lanes']);
            $this->assertSame(['absence-'.$absence->id], array_map(fn (array $segment): string => $segment['event']->id, $layout['selected_day']['all_day']));
            foreach ([$night, $overlap, $later] as $assignment) {
                $this->assertStringContainsString("wire:click=\"openCalendarEvent('shift-".$assignment->id."')\"", html_entity_decode($ui->html(), ENT_QUOTES));
            }
            $this->assertAgendaTimeGutter($ui->html(), '2026-09-17', 'shift-'.$night->id, ['00:00', '06:00']);
            $this->assertAgendaTimeGutter($ui->html(), '2026-09-17', 'shift-'.$overlap->id, ['05:30', '08:00']);
            $this->assertAgendaTimeGutter($ui->html(), '2026-09-17', 'absence-'.$absence->id, ['Ganztägig']);
            if ($view === 'list') {
                $this->assertAgendaTimeGutter($ui->html(), '2026-09-16', 'shift-'.$boundary->id, ['18:00', '24:00']);
            }
            $ui->call('openCalendarEvent', 'shift-'.$night->id)->assertSet('calendarEventOpen', true)
                ->assertSet('selectedCalendarEventId', 'shift-'.$night->id)->assertSeeHtml('data-personal-request-dialog')
                ->call('closeCalendarEvent')->assertSet('calendarEventOpen', false);
        }
    }
}
