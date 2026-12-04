<?php

namespace Tests\Feature;

use App\Enums\DropboxMode;
use App\Enums\OrderStatus;
use App\Enums\ShiftStatus;
use App\Jobs\Dropbox\ProbeDropboxQueue;
use App\Jobs\Dropbox\ProcessDropboxWork;
use App\Livewire\Admin\DropboxSettings;
use App\Models\Customer;
use App\Models\DropboxAppearance;
use App\Models\DropboxConflict;
use App\Models\DropboxConnection;
use App\Models\DropboxIdentity;
use App\Models\DropboxRecord;
use App\Models\DropboxSource;
use App\Models\DropboxWorkItem;
use App\Models\EmployeeCompetencyFact;
use App\Models\EmployeeQualification;
use App\Models\OperationAudit;
use App\Models\OperationsRuleProfile;
use App\Models\Order;
use App\Models\QualificationType;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WorkTimeEntry;
use App\Services\Dropbox\ClosingService;
use App\Services\Dropbox\CompetencyRestrictions;
use App\Services\Dropbox\ConnectionManager;
use App\Services\Dropbox\DomainAdapter;
use App\Services\Dropbox\DropboxApiException;
use App\Services\Dropbox\DropboxClient;
use App\Services\Dropbox\FileSynchronizer;
use App\Services\Dropbox\HistoricalImportCompletion;
use App\Services\Dropbox\RecordExporter;
use App\Services\Dropbox\RevisionUploader;
use App\Services\Dropbox\SourceScanner;
use App\Services\Dropbox\SyncHealth;
use App\Services\Dropbox\TemplateService;
use App\Services\Dropbox\ThreeWayMerge;
use App\Services\Dropbox\WeekFileMatcher;
use App\Services\Dropbox\WorkbookPackage;
use App\Services\Dropbox\WorkbookPeopleImporter;
use App\Services\Dropbox\WorkbookReader;
use App\Services\Dropbox\WorkLedger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\Support\FakeDropboxClient;
use Tests\TestCase;

class DropboxSyncTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private DropboxConnection $connection;

    private FakeDropboxClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        (require database_path('migrations/2026_07_18_000001_create_activity_log_table.php'))->up();
        (require database_path('migrations/2026_09_22_100000_create_dropbox_sync_tables.php'))->up();
        (require database_path('migrations/2026_10_11_070000_add_last_report_to_dropbox_sources.php'))->up();
        config(['dropbox.lock_store' => 'array']);
        Queue::fake();
        Storage::fake('local');
        User::factory()->create(['id' => 1, 'role' => 'admin', 'status' => true]);
        OperationsRuleProfile::create(['name' => 'Testregeln', 'is_active' => true, 'maximum_shift_minutes' => 720, 'minimum_rest_minutes' => 0, 'break_after_minutes' => 360, 'minimum_break_minutes' => 30, 'created_by' => 1, 'approved_at' => now()]);
        $this->connection = DropboxConnection::create(['mode' => DropboxMode::Bidirectional, 'app_key' => 'key', 'app_secret' => 'secret', 'refresh_token' => 'refresh', 'account_id' => 'dbid:test', 'settings' => config('dropbox.defaults')]);
        $this->client = new FakeDropboxClient;
        $this->app->instance(DropboxClient::class, $this->client);
    }

    public function test_explicit_draft_retention_preserves_unknown_name_and_retries_after_mapping(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true]]);
        $entry = app(WorkbookReader::class)->read($this->workbook(employee: 'Person Eins / Person Zwei'), 'weekly')['rows'][0];
        $record = app(DomainAdapter::class)->create($this->connection, $entry);
        $this->assertSame(1, Shift::count());
        $this->assertSame(0, ShiftAssignment::count());
        $this->assertSame(0, Shift::first()->published_revision);
        $this->assertSame('Person Eins / Person Zwei', app(DomainAdapter::class)->current($record)['employee']);
        $this->assertNotEmpty($record->metadata['assignment_pending']);
        $this->assertSame('open', DropboxConflict::where('reason', 'assignment_pending')->first()->state);
        DropboxIdentity::where('alias', WorkbookReader::normalize('Person Eins / Person Zwei'))->update(['kind' => 'provider']);
        app(DomainAdapter::class)->apply($this->connection, $record, $entry['values']);
        $this->assertSame(1, Shift::count());
        $this->assertNull($record->fresh()->metadata['assignment_pending']);
        $this->assertSame('resolved', DropboxConflict::where('reason', 'assignment_pending')->first()->state);
    }

    public function test_explicit_draft_retention_keeps_shift_when_assignment_rules_are_missing(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true]]);
        OperationsRuleProfile::query()->delete();
        $person = User::factory()->create(['name' => 'Erika Muster', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'erika muster', 'kind' => 'employee', 'user_id' => $person->id]);
        $entry = app(WorkbookReader::class)->read($this->workbook(employee: 'Erika Muster'), 'weekly')['rows'][0];
        $record = app(DomainAdapter::class)->create($this->connection, $entry);
        $this->assertSame(1, Shift::count());
        $this->assertSame(0, ShiftAssignment::count());
        $this->assertSame(0, OperationsRuleProfile::count());
        $this->assertNotEmpty($record->metadata['assignment_pending']);
        $this->assertSame(0, Shift::first()->published_revision);
    }

    public function test_export_does_not_append_while_own_revision_is_only_partly_imported(): void
    {
        $bytes = $this->workbook();
        $source = $this->source($bytes);
        $source->update(['weeks' => ['2026-W38'], 'state' => 'processing', 'own_rev' => $source->rev, 'progress' => ['next' => 200, 'rev' => $source->rev]]);
        $entry = app(WorkbookReader::class)->read($bytes, 'weekly')['rows'][0];
        $record = app(DomainAdapter::class)->create($this->connection, $entry);
        try {
            app(RecordExporter::class)->export($this->connection, 'Shift', $record->model_id);
            $this->fail('Partial import must defer exports');
        } catch (DropboxApiException $e) {
            $this->assertSame('destination_needs_import', $e->reason);
        }
        $this->assertSame($bytes, $this->client->download($this->connection, $source->file_id)['bytes']);
        $this->assertSame(0, DropboxAppearance::count());
        $this->assertTrue(DropboxWorkItem::where('resource', 'file:'.$source->id)->exists());
    }

    public function test_existing_contact_export_queues_comparison_without_reopening_workbook_to_append(): void
    {
        $source = $this->source($this->workbook());
        $identity = DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'erika muster', 'kind' => 'employee', 'details' => ['first_name' => 'Erika', 'last_name' => 'Muster']]);
        $record = DropboxRecord::create(['connection_id' => $this->connection->id, 'domain' => 'contacts', 'model_type' => 'DropboxIdentity', 'model_id' => $identity->id]);
        DropboxAppearance::create(['source_id' => $source->id, 'record_id' => $record->id, 'sheet' => 'Mitarbeiter Übersicht', 'slot' => '3', 'locator' => [], 'baseline' => [], 'last_excel' => [], 'fingerprint' => 'existing']);
        app(RecordExporter::class)->export($this->connection, 'DropboxIdentity', $identity->id);
        $this->assertSame(0, $this->client->downloads);
        $this->assertSame(0, $this->client->uploads);
        $this->assertTrue(DropboxWorkItem::where('resource', 'file:'.$source->id)->exists());
    }

    public function test_new_contact_export_uses_confirmed_profile_names_and_normalizes_phone_whitespace(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'matrix_path' => '/Disposition/Kompetenzmatrix.xlsx']]);
        $person = User::factory()->create(['name' => 'Erika Muster', 'role' => 'staff', 'status' => true]);
        $profile = UserProfile::create(['user_id' => $person->id, 'first_name' => 'Erika', 'last_name' => 'Muster', 'phone' => ' 0123456 ']);
        $identity = DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'erika muster', 'kind' => 'employee', 'user_id' => $person->id, 'details' => ['display_name' => 'Erika Muster', 'phone' => '']]);
        $meta = $this->client->put('/Disposition/Kompetenzmatrix.xlsx', $this->matrixWorkbook());
        $source = app(SourceScanner::class)->register($this->connection, $meta);
        app(FileSynchronizer::class)->sync($this->connection, $source);
        app(RecordExporter::class)->export($this->connection, 'UserProfile', $profile->id);
        $rows = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'matrix')['rows'];
        $contact = collect($rows)->first(fn ($r) => $r['domain'] === 'contacts' && $r['locator']['subject'] === 'Erika Muster');
        $this->assertSame('0123456', $contact['values']['phone']);
        $this->assertSame(' 0123456 ', $profile->fresh()->phone);
        $this->assertTrue(DropboxAppearance::whereIn('record_id', DropboxRecord::where('model_type', 'DropboxIdentity')->where('model_id', $identity->id)->select('id'))->exists());
    }

    public function test_closed_import_export_updates_existing_file_without_appending_retrospective_copies(): void
    {
        $bytes = $this->workbook();
        $source = $this->source($bytes);
        app(FileSynchronizer::class)->sync($this->connection, $source);
        Shift::first()->update(['status' => ShiftStatus::Completed]);
        $this->client->downloads = 0;
        app(RecordExporter::class)->export($this->connection, 'Shift', Shift::first()->id);
        $this->assertSame(0, $this->client->downloads);
        $this->assertTrue(DropboxWorkItem::where('resource', 'file:'.$source->id)->exists());
    }

    public function test_configured_import_batch_resumes_without_duplicate_records(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'matrix_path' => '/Disposition/Kompetenzmatrix.xlsx', 'import_chunk_size' => 50]]);
        $package = new WorkbookPackage($this->matrixWorkbook());
        $cells = [];
        for ($row = 4; $row <= 63; $row++) {
            $cells['A'.$row] = ['value' => $row];
            $cells['B'.$row] = ['value' => 'Person-'.$row];
            $cells['C'.$row] = ['value' => 'Test'];
        }
        $package->patch(['Mitarbeiter Übersicht' => $cells]);
        $meta = $this->client->put('/Disposition/Kompetenzmatrix.xlsx', $package->bytes());
        $source = app(SourceScanner::class)->register($this->connection, $meta);
        $this->partialMock(WorkbookReader::class)->shouldReceive('read')->once()->passthru();
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->assertSame(50, DropboxRecord::count());
        $this->assertSame(50, $source->fresh()->progress['next']);
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame(62, DropboxRecord::count());
        $this->assertNull($source->fresh()->progress);
        $this->assertSame(1, $this->client->downloads);
    }

    public function test_external_revision_replaces_snapshot_and_own_verified_upload_is_reused(): void
    {
        $source = $this->source($this->workbook());
        $reader = new class extends WorkbookReader
        {
            public int $reads = 0;

            public function read(string $bytes, string $profile): array
            {
                $this->reads++;

                return parent::read($bytes, $profile);
            }
        };
        $this->app->instance(WorkbookReader::class, $reader);
        $sync = app(FileSynchronizer::class);
        $sync->sync($this->connection, $source);
        $this->assertGreaterThan(0, $this->client->uploads);
        $this->assertSame(2, $reader->reads); // Input and the writer's verified output.
        $sync->sync($this->connection, $source->fresh());
        $this->assertSame(2, $reader->reads);
        $this->assertSame(1, $this->client->downloads);

        $this->connection->update(['mode' => DropboxMode::Import]);
        $this->client->put($source->path, $this->workbook('Neue Revision'));
        $sync->sync($this->connection, $source->fresh());
        $this->assertSame(3, $reader->reads);
        $this->assertSame(2, $this->client->downloads);
        $this->assertSame('Neue Revision', Shift::firstOrFail()->notes);
    }

    public function test_unreadable_revision_snapshot_is_rebuilt_and_disconnect_purges_the_copy(): void
    {
        $this->connection->update(['mode' => DropboxMode::Import]);
        $source = $this->source($this->workbook());
        $sync = app(FileSynchronizer::class);
        $sync->sync($this->connection, $source);
        $files = Storage::disk('local')->allFiles('private/dropbox-revisions');
        $this->assertCount(1, $files);
        Storage::disk('local')->put($files[0], 'interrupted or unreadable cache');
        $sync->sync($this->connection, $source->fresh());
        $sync->sync($this->connection, $source->fresh());
        $this->assertSame(2, $this->client->downloads);
        $this->assertSame(1, Shift::count());
        app(ConnectionManager::class)->disconnect($this->connection, User::findOrFail(1));
        Storage::disk('local')->assertMissing($files[0]);
    }

    public function test_user_confirmed_historical_import_closes_shift_and_order_without_publishing_or_time_approval(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true, 'historical_completed_before' => '2026-10-09T07:00:00Z']]);
        OperationsRuleProfile::query()->delete();
        $person = User::factory()->create(['name' => 'Erika Muster', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'erika muster', 'kind' => 'employee', 'user_id' => $person->id]);
        $source = $this->source($this->workbook(employee: 'Erika Muster'));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->assertSame(ShiftStatus::Completed, Shift::first()->status);
        $this->assertSame(OrderStatus::Completed, Order::first()->status);
        $this->assertSame(0, Shift::first()->published_revision);
        $this->assertSame(1, ShiftAssignment::count());
        $this->assertSame('reported', ShiftAssignment::first()->status->value);
        $this->assertSame(0, ShiftAssignment::blocking()->count());
        $this->assertSame(0, WorkTimeEntry::count());
        $this->assertSame(0, EmployeeQualification::count());
        $this->assertNull(DropboxRecord::where('domain', 'planning')->first()->metadata['assignment_pending']);
        $cloud = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'weekly');
        $this->assertFalse($cloud['rows'][0]['values']['draft']);
        $history = Order::first()->statusHistory()->count();
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $this->assertSame($history, Order::first()->statusHistory()->count());
        $this->assertSame(1, OperationAudit::where('action', 'shift.import_history_completed')->count());
    }

    public function test_confirmed_history_preserves_future_cancelled_and_app_created_shifts(): void
    {
        $this->connection->update(['settings' => [...$this->connection->settings, 'historical_completed_before' => '2026-10-09T07:00:00Z']]);
        $entry = app(WorkbookReader::class)->read($this->workbook(), 'weekly')['rows'][0];
        foreach (['future', 'cancelled', 'app'] as $kind) {
            $values = $entry;
            if ($kind === 'future') {
                $values['values']['date'] = '2027-01-01';
            } elseif ($kind === 'cancelled') {
                $values['values']['cancelled'] = true;
            }
            $record = app(DomainAdapter::class)->create($this->connection, $values);
            if ($kind === 'app') {
                $record->update(['metadata' => []]);
            }
            app(HistoricalImportCompletion::class)->apply($record, User::findOrFail(1));
            $expected = $kind === 'cancelled' ? ShiftStatus::Cancelled : ShiftStatus::Draft;
            $this->assertSame($expected, Shift::findOrFail($record->model_id)->status);
        }
    }

    #[DataProvider('invalidBerlinShiftTimes')]
    public function test_excel_shift_time_at_dst_transition_requires_review(string $date, string $time, string $field): void
    {
        $source = $this->source($this->workbook(date: $date, time: $time));

        $summary = app(FileSynchronizer::class)->sync($this->connection, $source);

        $this->assertSame(1, $summary['conflicts']);
        $this->assertSame(0, Shift::count());
        $this->assertSame(0, $this->client->uploads);
        $conflict = DropboxConflict::where('source_id', $source->id)->where('reason', 'mapping_required')->sole();
        $this->assertArrayHasKey($field, $conflict->snapshot['messages']);
    }

    public static function invalidBerlinShiftTimes(): array
    {
        return [
            'spring start' => ['2026-03-29', '02:30–05:30', 'starts'],
            'spring end' => ['2026-03-29', '01:30–02:30', 'ends'],
            'spring overnight end' => ['2026-03-28', '23:30–02:30', 'ends'],
            'autumn start' => ['2026-10-25', '02:30–05:30', 'starts'],
            'autumn end' => ['2026-10-25', '01:30–02:30', 'ends'],
            'autumn overnight end' => ['2026-10-24', '23:30–02:30', 'ends'],
        ];
    }

    public function test_invalid_excel_time_change_holds_the_existing_shift_and_workbook(): void
    {
        $source = $this->source($this->workbook(date: '2026-03-29', time: '01:30–03:30'));
        $sync = app(FileSynchronizer::class);
        $sync->sync($this->connection, $source);
        $shift = Shift::sole();
        $uploads = $this->client->uploads;
        $invalid = $this->workbook(date: '2026-03-29', time: '01:30–02:30');
        $metadata = $this->client->put($source->path, $invalid);

        $summary = $sync->sync($this->connection, $source->fresh());

        $this->assertSame(1, $summary['conflicts']);
        $this->assertSame(1, Shift::count());
        $this->assertEquals($shift->ends_at, $shift->fresh()->ends_at);
        $this->assertSame($uploads, $this->client->uploads);
        $this->assertSame($metadata['rev'], $this->client->files[$source->path]['metadata']['rev']);
        $conflict = DropboxConflict::where('source_id', $source->id)->where('reason', 'business_rule')->sole();
        $this->assertArrayHasKey('ends', $conflict->snapshot['messages']);
    }

    #[DataProvider('validBerlinOvernightShifts')]
    public function test_excel_overnight_shift_uses_actual_utc_interval(string $date, string $time, string $startsAt, string $endsAt): void
    {
        $source = $this->source($this->workbook(date: $date, time: $time));

        $summary = app(FileSynchronizer::class)->sync($this->connection, $source);

        $this->assertSame(0, $summary['conflicts']);
        $shift = Shift::sole();
        $this->assertSame($startsAt, $shift->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame($endsAt, $shift->ends_at->utc()->format('Y-m-d H:i'));
    }

    public static function validBerlinOvernightShifts(): array
    {
        return [
            'normal overnight' => ['2026-09-15', '22:00–05:30', '2026-09-15 20:00', '2026-09-16 03:30'],
            'overnight across spring transition' => ['2026-03-28', '23:30–03:30', '2026-03-28 22:30', '2026-03-29 01:30'],
            'overnight across autumn transition' => ['2026-10-24', '23:30–03:30', '2026-10-24 21:30', '2026-10-25 02:30'],
        ];
    }

    private function workbook(string $notes = 'Anfahrt', string $employee = '', bool $personal = false, ?string $headerColor = null, string $date = '2026-09-15', string $time = '08:00–10:00/–11:30'): string
    {
        $book = new Spreadsheet;
        $main = $book->getActiveSheet()->setTitle('WTU Abrechnung + Übersicht');
        $names = [$main];
        if ($personal) {
            $names[] = $book->createSheet()->setTitle($employee);
        }
        foreach ($names as $sheet) {
            foreach (WorkbookReader::HEADERS as $col => $label) {
                $sheet->setCellValue($col.'1', $label);
            }
            $values = ['B' => 'Testbahnhof', 'C' => $date, 'D' => $time, 'E' => $employee, 'F' => 'ZUG-42', 'G' => $notes, 'H' => 'WGM', 'I' => 'Testkunde'];
            foreach ($values as $col => $value) {
                $sheet->setCellValue($col.'2', $value);
            }
            $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('dd.mm.yyyy');
            if ($headerColor) {
                $sheet->getStyle('B1')->getFill()->setFillType('solid')->getStartColor()->setARGB($headerColor);
            }
            $sheet->getComment('G2')->getText()->createTextRun('Kommentar bleibt erhalten');
        }
        $file = tempnam(sys_get_temp_dir(), 'rt-test-');
        try {
            (new Xlsx($book))->save($file);

            return file_get_contents($file);
        } finally {
            unlink($file);
            $book->disconnectWorksheets();
        }
    }

    private function source(string $bytes): DropboxSource
    {
        $meta = $this->client->put('/Disposition/Aufträge KW 38 aktuell.xlsx', $bytes);

        return DropboxSource::create(['connection_id' => $this->connection->id, 'file_id' => $meta['id'], 'path' => $meta['path_lower'], 'name' => $meta['name'], 'profile' => 'weekly', 'rev' => $meta['rev'], 'first_seen_at' => now()]);
    }

    public function test_three_way_merge_respects_each_copy_baseline_and_field_conflicts(): void
    {
        $merge = app(ThreeWayMerge::class);
        $result = $merge->merge(['note' => 'lokal', 'end' => '10:00'], [
            ['baseline' => ['note' => 'alt', 'end' => '10:00'], 'excel' => ['note' => 'alt', 'end' => '11:00']],
            ['baseline' => ['note' => 'alt', 'end' => '10:00'], 'excel' => ['note' => 'alt', 'end' => '10:00']],
        ]);
        $this->assertSame(['note' => 'lokal', 'end' => '11:00'], $result['values']);
        $this->assertEmpty($result['conflicts']);
        $this->assertArrayHasKey('note', $merge->merge(['note' => 'lokal'], [['baseline' => ['note' => 'alt'], 'excel' => ['note' => 'excel']]])['conflicts']);
    }

    public function test_week_detection_uses_iso_year_not_old_creation_dates(): void
    {
        $matcher = app(WeekFileMatcher::class);
        $this->assertSame(['week' => 3, 'year' => 2027], $matcher->match('Auftraege KW 03 2027 aktuell.xlsx'));
        $this->assertNull($matcher->match('Aufträge KW 38 (conflicted copy).xlsx'));
        $this->assertSame('2020-W53', $matcher->week('2021-01-01'));
        $this->assertNull(app(WorkbookReader::class)->date('18.05.20260'));
        $rule = 'Aufträge KW {KW} {YYYY} [aktuell].xlsx';
        $this->assertSame('Aufträge KW 03 2027.xlsx', $matcher->filename('2027-W03', $rule));
        $this->assertSame(['week' => 3, 'year' => 2027], $matcher->match('Aufträge KW 03 2027 aktuell.xlsx', $rule));
        $this->assertSame(['week' => 3, 'year' => 2027], $matcher->match($matcher->filename('2027-W03', $rule), $rule));
    }

    public function test_webhook_requires_signature_and_commits_sql_even_when_queue_is_unavailable(): void
    {
        $this->get('/api/webhooks/dropbox?challenge=abc-123')->assertOk()->assertSee('abc-123')->assertHeader('X-Content-Type-Options', 'nosniff');
        $body = '{"list_folder":{"accounts":["dbid:test"]}}';
        $this->call('POST', '/api/webhooks/dropbox', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertForbidden();
        $this->call('POST', '/api/webhooks/dropbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_DROPBOX_SIGNATURE' => hash_hmac('sha256', $body, 'secret')], $body)->assertOk();
        $this->assertSame(1, DropboxWorkItem::where('kind', 'scan')->count());
        $this->assertStringNotContainsString('secret', $this->connection->toJson());
        $this->assertNotSame('secret', DB::table('dropbox_connections')->value('app_secret'));
    }

    public function test_work_ledger_coalesces_without_postponing_or_losing_later_requests(): void
    {
        $ledger = app(WorkLedger::class);
        $first = $ledger->enqueue($this->connection, 'scan', 'scan');
        $this->travel(2)->seconds();
        $again = $ledger->enqueue($this->connection, 'scan', 'scan');
        $this->assertTrue($first->available_at->equalTo($again->available_at));
        $this->assertSame(2, $again->requested);
    }

    public function test_targeted_writer_preserves_all_untouched_package_parts_and_comments(): void
    {
        $bytes = $this->workbook();
        $package = new WorkbookPackage($bytes);
        $before = $package->partHashes();
        $package->patch(['WTU Abrechnung + Übersicht' => ['G2' => ['value' => '=Keine Formel']]]);
        $output = $package->bytes();
        $after = (new WorkbookPackage($output))->partHashes();
        $sheet = $package->sheets()['WTU Abrechnung + Übersicht'];
        foreach ($before as $part => $hash) {
            if ($part !== $sheet) {
                $this->assertSame($hash, $after[$part], $part);
            }
        }
        $this->assertSame('=Keine Formel', app(WorkbookReader::class)->read($output, 'weekly')['rows'][0]['values']['notes']);
    }

    public function test_bidirectional_import_and_export_updates_both_appearances_without_publishing_or_echo(): void
    {
        $employee = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'test person', 'kind' => 'employee', 'user_id' => $employee->id, 'details' => ['display_name' => 'Test Person']]);
        $source = $this->source($this->workbook(employee: 'Test Person', personal: true));
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        $this->assertSame(1, Shift::count());
        $this->assertSame(2, DropboxAppearance::count());
        $shift = Shift::first();
        $this->assertSame(0, $shift->published_revision);
        $this->assertSame('11:30', $shift->disposition_details['actual_end']);
        $shift->notes = 'App-Änderung';
        $shift->save();
        $this->assertTrue(DropboxWorkItem::where('resource', 'Shift:'.$shift->id)->exists());
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $bytes = $this->client->download($this->connection, $source->file_id)['bytes'];
        foreach (app(WorkbookReader::class)->read($bytes, 'weekly')['rows'] as $row) {
            $this->assertSame('App-Änderung', $row['values']['notes']);
            $this->assertTrue($row['values']['draft']);
        }
        $uploads = $this->client->uploads;
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $this->assertSame($uploads, $this->client->uploads);
    }

    public function test_preview_does_not_mutate_business_data_or_write_dropbox(): void
    {
        $source = $this->source($this->workbook());
        $result = app(FileSynchronizer::class)->sync($this->connection->fresh(), $source, true);
        $this->assertSame(1, $result['new']);
        $this->assertSame(0, Shift::count());
        $this->assertSame(0, $this->client->uploads);
    }

    public function test_transaction_rollback_removes_business_change_and_export_intent(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        $shift = Shift::first();
        $before = DropboxWorkItem::count();
        try {
            DB::transaction(function () use ($shift) {
                $shift->update(['notes' => 'rollback']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('Anfahrt', $shift->fresh()->notes);
        $this->assertSame($before, DropboxWorkItem::count());
    }

    public function test_new_app_shift_creates_clean_week_and_employee_sheet(): void
    {
        $template = app(TemplateService::class)->install($this->workbook());
        $this->connection->settings = [...$this->connection->settings, 'week_template' => $template, 'employee_template' => $template];
        $this->connection->save();
        $employee = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
        $customer = Customer::create(['company_name' => 'Testkunde', 'is_active' => true]);
        $order = Order::create(['customer_id' => $customer->id, 'title' => 'Testauftrag', 'service_type' => 'WGM', 'status' => 'requested', 'priority' => 'normal', 'starts_at' => '2026-10-01 00:00:00', 'ends_at' => '2026-10-02 00:00:00', 'timezone' => 'Europe/Berlin', 'required_staff' => 1]);
        $shift = Shift::create(['order_id' => $order->id, 'title' => 'Testdienst', 'role_name' => 'WGM', 'status' => 'draft', 'required_staff' => 1, 'starts_at' => '2026-10-01 08:00:00', 'ends_at' => '2026-10-01 10:00:00', 'timezone' => 'Europe/Berlin', 'location_name' => 'Testbahnhof']);
        ShiftAssignment::create(['shift_id' => $shift->id, 'user_id' => $employee->id, 'status' => 'requested', 'assigned_by' => 1]);
        app(RecordExporter::class)->export($this->connection->fresh(), 'Shift', $shift->id);
        $this->assertSame(1, $this->client->uploads);
        $this->assertCount(1, $this->client->files);
        $source = DropboxSource::first();
        $this->assertStringContainsString('40 2026', $source->name);
        $parsed = app(WorkbookReader::class)->read(array_values($this->client->files)[0]['bytes'], 'weekly');
        $this->assertCount(2, $parsed['rows']);
        $this->assertCount(2, $parsed['sheets']);
        $this->assertSame(2, DropboxAppearance::count());
    }

    public function test_week_relocation_keeps_mixed_workbook_rows_and_uses_iso_year_at_the_boundary(): void
    {
        [$shift, $previous] = $this->weekRelocationFixture();
        $package = new WorkbookPackage($this->client->files[$previous->path]['bytes']);
        $master = DropboxAppearance::where('source_id', $previous->id)->get()->first(fn ($appearance) => $appearance->locator['master']);
        $row = (int) $master->slot + 1;
        $package->patch([$master->sheet => [
            'B'.$row => ['value' => 'Anderer Bahnhof'], 'C'.$row => ['value' => '2027-01-05'], 'D'.$row => ['value' => '10:00–12:00'],
            'F'.$row => ['value' => 'FREMD-01'], 'H'.$row => ['value' => 'WGM'], 'I'.$row => ['value' => 'Testkunde'],
        ]]);
        $this->client->put($previous->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertSame(['2026-W53', '2027-W01'], $previous->fresh()->weeks);

        $shift->update(['starts_at' => '2027-01-04 08:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $uploads = $this->client->uploads;
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertSame($uploads, $this->client->uploads);
        $this->assertSame([], DropboxConflict::where('source_id', $previous->id)->where('state', 'open')->get()->toArray());
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $destination = DropboxSource::where('id', '!=', $previous->id)->firstOrFail();
        $this->assertStringContainsString('kw 01 2027', $destination->path);
        $this->assertSame(2, DropboxAppearance::where('source_id', $destination->id)->count());
        $this->assertSame($uploads + 1, $this->client->uploads);

        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        app(FileSynchronizer::class)->sync($this->connection, $destination->fresh());
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $this->assertSame($uploads + 2, $this->client->uploads);
        $reader = app(WorkbookReader::class);
        $old = collect($reader->read($this->client->files[$previous->path]['bytes'], 'weekly')['rows'])->pluck('values');
        $new = collect($reader->read($this->client->files[$destination->path]['bytes'], 'weekly')['rows'])->pluck('values');
        $moved = $old->where('date', '2026-12-31');
        $this->assertCount(2, $moved);
        $this->assertTrue($moved->every(fn ($values) => $values['cancelled'] && str_contains($values['cancellation'], 'nach 2027-W01 verschoben')));
        $this->assertSame('FREMD-01', $old->firstWhere('date', '2027-01-05')['train_reference']);
        $this->assertCount(2, $new);
        $this->assertTrue($new->every(fn ($values) => $values['date'] === '2027-01-04' && ! $values['cancelled']));
        $this->assertSame(ShiftStatus::Draft, $shift->fresh()->status);
        $this->assertSame('requested', $shift->assignments()->firstOrFail()->status->value);
        $this->assertSame(2, Shift::count());
    }

    public function test_week_relocation_waits_for_explicit_target_when_two_nominal_week_files_exist(): void
    {
        [$shift, $previous, $template] = $this->weekRelocationFixture();
        $shift->update(['starts_at' => '2027-01-04 08:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $bytes = app(TemplateService::class)->load($template);
        $chosen = app(SourceScanner::class)->register($this->connection, $this->client->put('/Disposition/Aufträge KW 01 2027.xlsx', $bytes));
        app(SourceScanner::class)->register($this->connection, $this->client->put('/Disposition/Aufträge KW 01 aktuell 2027.xlsx', $bytes));
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertSame(1, $this->client->uploads);
        $this->assertSame('pending_export', $previous->fresh()->state);
        $conflict = DropboxConflict::where('reason', 'destination_required')->firstOrFail();
        $this->assertSame('2027-W01', $conflict->snapshot['week']);
        $component = Livewire::actingAs(User::findOrFail(1))->test(DropboxSettings::class)
            ->call('selectConflict', $conflict->id)->set('targetSource', (string) $previous->id);
        $component->call('chooseDestination')->assertHasErrors('targetSource');
        $component->set('targetSource', (string) $chosen->id)->call('chooseDestination')->assertHasNoErrors();
        $this->assertSame('rechecking', $conflict->fresh()->state);

        app(FileSynchronizer::class)->sync($this->connection, $chosen->fresh());
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $this->assertSame(2, DropboxAppearance::where('source_id', $chosen->id)->count());
        $this->assertSame('resolved', $conflict->fresh()->state);
    }

    public function test_week_relocation_compares_new_excel_revision_before_exporting_the_new_week(): void
    {
        [$shift, $previous] = $this->weekRelocationFixture();
        $shift->update(['starts_at' => '2027-01-04 08:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $package = new WorkbookPackage($this->client->files[$previous->path]['bytes']);
        $master = DropboxAppearance::where('source_id', $previous->id)->get()->first(fn ($appearance) => $appearance->locator['master']);
        $package->patch([$master->sheet => ['G'.$master->slot => ['value' => '[ENTWURF] Aktualisierter Excel-Hinweis']]]);
        $this->client->put($previous->path, $package->bytes());

        try {
            app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
            $this->fail('Die bisherige Datei muss zuerst abgeglichen werden.');
        } catch (DropboxApiException $e) {
            $this->assertSame('relocation_source_needs_import', $e->reason);
        }
        $this->assertCount(1, $this->client->files);
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertSame([], DropboxConflict::where('source_id', $previous->id)->where('state', 'open')->get()->toArray());
        $this->assertSame('Aktualisierter Excel-Hinweis', $shift->fresh()->notes);
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $destination = DropboxSource::where('id', '!=', $previous->id)->firstOrFail();
        $new = app(WorkbookReader::class)->read($this->client->files[$destination->path]['bytes'], 'weekly')['rows'];
        $this->assertSame('Aktualisierter Excel-Hinweis', $new[0]['values']['notes']);
    }

    public function test_week_relocation_retires_previous_personal_sheet_with_notes_but_no_cancellation_column(): void
    {
        [$shift, $previous] = $this->weekRelocationFixture();
        $shift->update(['notes' => 'Vorhandener Vermerk']);
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $personal = DropboxAppearance::where('source_id', $previous->id)->get()->first(fn ($appearance) => ! $appearance->locator['master']);
        $package = new WorkbookPackage($this->client->files[$previous->path]['bytes']);
        $package->patch([$personal->sheet => ['K1' => ['value' => '']]]);
        $this->client->put($previous->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertArrayNotHasKey('cancellation', $personal->fresh()->locator['cells']);

        $shift->update(['starts_at' => '2027-01-04 08:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $shiftBefore = $shift->fresh()->getRawOriginal();
        $orderBefore = $shift->order()->firstOrFail()->getRawOriginal();
        $assignmentBefore = $shift->assignments()->firstOrFail()->getRawOriginal();
        $auditCount = OperationAudit::count();
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $destination = DropboxSource::where('id', '!=', $previous->id)->firstOrFail();
        app(FileSynchronizer::class)->sync($this->connection, $destination->fresh());
        $rows = collect(app(WorkbookReader::class)->read($this->client->files[$previous->path]['bytes'], 'weekly')['rows']);
        $row = $rows->firstWhere('sheet', $personal->sheet)['values'];
        $this->assertSame('Vorhandener Vermerk Storno: nach 2027-W01 verschoben.', $row['notes']);
        $this->assertTrue($row['cancelled']);
        $this->assertSame(2, DropboxRecord::where('model_type', 'ReportedAssignmentHistory')->where('model_id', $shift->id)->count());
        $this->assertSame($shiftBefore, $shift->fresh()->getRawOriginal());
        $this->assertSame($orderBefore, $shift->order()->firstOrFail()->getRawOriginal());
        $this->assertSame($assignmentBefore, $shift->assignments()->firstOrFail()->getRawOriginal());
        $this->assertSame($auditCount, OperationAudit::count());
    }

    public function test_week_relocation_recovers_new_master_only_workbook_after_response_loss(): void
    {
        [$shift, $previous] = $this->weekRelocationFixture(withEmployee: false);
        $this->connection->update(['settings' => [...$this->connection->settings, 'create_sheets' => false]]);
        $shift->update(['starts_at' => '2027-01-04 08:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $this->client->failAfterUpload = true;
        try {
            app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
            $this->fail('Die simulierte Antwort muss verloren gehen.');
        } catch (\RuntimeException $e) {
            $this->assertSame('network_timeout', $e->getMessage());
        }
        $this->assertSame(2, $this->client->uploads);
        $this->assertSame(0, DropboxRecord::where('model_type', 'ReportedAssignmentHistory')->count());

        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $destination = DropboxSource::where('id', '!=', $previous->id)->firstOrFail();
        $rows = app(WorkbookReader::class)->read($this->client->files[$destination->path]['bytes'], 'weekly')['rows'];
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['locator']['master']);
        $this->assertSame('2027-01-04', $rows[0]['values']['date']);
        $this->assertSame(2, $this->client->uploads);
        app(FileSynchronizer::class)->sync($this->connection, $previous->fresh());
        $this->assertSame(1, DropboxRecord::where('model_type', 'ReportedAssignmentHistory')->count());
        $this->assertSame(ShiftStatus::Draft, $shift->fresh()->status);
    }

    private function weekRelocationFixture(bool $withEmployee = true): array
    {
        $template = app(TemplateService::class)->install($this->workbook());
        $this->connection->update(['settings' => [...$this->connection->settings, 'week_template' => $template, 'employee_template' => $template]]);
        $customer = Customer::create(['company_name' => 'Testkunde', 'is_active' => true]);
        $order = Order::create(['customer_id' => $customer->id, 'title' => 'Testauftrag', 'service_type' => 'WGM', 'status' => 'requested', 'priority' => 'normal',
            'starts_at' => '2026-12-30 00:00:00', 'ends_at' => '2027-01-06 00:00:00', 'timezone' => 'Europe/Berlin', 'required_staff' => 1]);
        $shift = Shift::create(['order_id' => $order->id, 'title' => 'Testdienst', 'role_name' => 'WGM', 'status' => 'draft', 'required_staff' => 1,
            'starts_at' => '2026-12-31 08:00:00', 'ends_at' => '2026-12-31 10:00:00', 'timezone' => 'Europe/Berlin', 'location_name' => 'Testbahnhof']);
        if ($withEmployee) {
            $user = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
            DropboxIdentity::create(['connection_id' => $this->connection->id, 'user_id' => $user->id, 'alias' => 'test person', 'kind' => 'employee', 'details' => ['display_name' => 'Test Person']]);
            ShiftAssignment::create(['shift_id' => $shift->id, 'user_id' => $user->id, 'status' => 'requested', 'assigned_by' => 1]);
        }
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);

        return [$shift, DropboxSource::firstOrFail(), $template];
    }

    public function test_settings_render_and_every_action_rejects_an_ordinary_admin(): void
    {
        $super = User::find(1);
        $other = User::factory()->create(['role' => 'admin', 'status' => true]);
        $component = Livewire::actingAs($super)->test(DropboxSettings::class)
            ->assertSee('Dropbox / Excel-Synchronisierung')->assertSee('OAuth-Rücksprungadresse')->assertDontSeeHtml('@js(')->assertSet('form.app_secret', '')
            ->set('panel', 'sources')->assertSee('Bereinigte Vorlagen')->set('panel', 'activity')->assertSee('Hintergrundverarbeitung');
        $this->actingAs($other);
        $component->call('stop')->assertForbidden();
        Livewire::actingAs($other)->test(DropboxSettings::class)->assertForbidden();
        $this->actingAs($other)->get(route('dropbox.connect'))->assertForbidden();
    }

    public function test_configuration_save_stops_sync_and_invalidates_old_jobs_without_exposing_secrets(): void
    {
        $item = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan', [], 0);
        $form = [...config('dropbox.defaults'), 'app_key' => 'key', 'app_secret' => ''];
        $saved = app(ConnectionManager::class)->save($this->connection, 1, $form, User::find(1));
        $this->assertSame(DropboxMode::Off, $saved->mode);
        $this->assertSame(2, $saved->generation);
        (new ProcessDropboxWork($item->id))->handle();
        $this->assertSame(0, $this->client->downloads);
        $this->assertSame('secret', $saved->app_secret);
    }

    public function test_optional_import_automations_are_off_by_default_and_saved_independently_as_booleans(): void
    {
        $options = array_fill_keys(['historical_import_contacts', 'historical_auto_complete', 'retain_unassigned_drafts'], true);
        $untouched = ['import_chunk_size' => 123, 'historical_completed_before' => '2026-10-09T07:03:42Z', 'week_template' => ['path' => 'test.xlsx']];
        $this->connection->update(['settings' => [...array_diff_key($this->connection->settings, $options), ...$untouched]]);
        $admin = User::findOrFail(1);

        $form = Livewire::actingAs($admin)->test(DropboxSettings::class)
            ->set('panel', 'sources')
            ->assertSee('Historische Mitarbeiterkontakte übernehmen')
            ->assertSee('Importierte Entwurfsschichten nach Planende abschließen')
            ->assertSee('Entwürfe mit offener Mitarbeiterzuordnung speichern')
            ->assertSee('Arbeitszeitnachweise werden separat erfasst und geprüft.')
            ->assertSet('form.historical_import_contacts', false)
            ->assertSet('form.historical_auto_complete', false)
            ->assertSet('form.retain_unassigned_drafts', false)
            ->set('form.historical_auto_complete', '1')->call('save')->assertHasNoErrors()
            ->assertSet('form.historical_auto_complete', true);

        $saved = $this->connection->fresh();
        $this->assertSame(['historical_import_contacts' => false, 'historical_auto_complete' => true, 'retain_unassigned_drafts' => false], array_intersect_key($saved->settings, $options));
        $this->assertSame(DropboxMode::Off, $saved->mode);
        foreach ($untouched as $key => $value) {
            $this->assertSame($value, $saved->settings[$key]);
        }
        $this->assertSame('refresh', $saved->refresh_token);

        $form->set('form.historical_import_contacts', true)->set('form.retain_unassigned_drafts', 1)
            ->set('form.historical_auto_complete', '0')->call('save')->assertHasNoErrors();
        $saved = $this->connection->fresh();
        $expected = ['historical_import_contacts' => true, 'historical_auto_complete' => false, 'retain_unassigned_drafts' => true];
        $this->assertSame($expected, array_intersect_key($saved->settings, $options));

        $legacyForm = [...array_diff_key(config('dropbox.defaults'), $options), 'app_key' => $saved->app_key, 'app_secret' => ''];
        $saved = app(ConnectionManager::class)->save($saved, $saved->generation, $legacyForm, $admin);
        $this->assertSame($expected, array_intersect_key($saved->settings, $options));
        foreach ($untouched as $key => $value) {
            $this->assertSame($value, $saved->settings[$key]);
        }
    }

    public function test_worker_ignores_early_delivery_and_running_reservation(): void
    {
        $item = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan');
        $job = new ProcessDropboxWork($item->id);
        $job->handle();
        $this->assertSame(0, $item->fresh()->attempts);
        $this->assertSame(0, $item->fresh()->completed);
        $this->assertNull($this->connection->fresh()->checked_at);

        $item->update(['running_until' => $item->available_at->addSeconds(10)]);
        $this->travelTo($item->available_at);
        $job->handle();
        $this->assertSame(0, $item->fresh()->attempts);

        $this->travelTo($item->running_until->addSecond());
        $job->handle();
        $this->assertSame(1, $item->fresh()->attempts);
        $this->assertSame($item->requested, $item->fresh()->completed);
        $this->assertNull($item->fresh()->running_until);
        $this->assertNotNull($this->connection->fresh()->checked_at);
        $job->handle();
        $this->assertSame(1, $item->fresh()->attempts);
    }

    public function test_queue_heartbeat_uses_the_delivered_lane_at_start_and_finish_and_expires_without_activity(): void
    {
        $health = app(SyncHealth::class);
        $manual = (new ProcessDropboxWork(0))->onQueue('dropbox-import');
        $manual->handle();
        (new ProbeDropboxQueue('dropbox-events'))->handle();
        $this->assertSame(array_fill_keys(SyncHealth::QUEUES, false), $health->read()['workers']);

        $redis = \Mockery::mock(\Illuminate\Queue\RedisQueue::class);
        $envelope = fn ($connection, $queue) => new \Illuminate\Queue\Jobs\RedisJob($this->app, $redis, '{}', '{}', $connection, $queue);
        $connection = config('dropbox.queue_connection');
        foreach ([$envelope('other', 'dropbox-import'), $envelope($connection, 'default'), new \Illuminate\Queue\Jobs\SyncJob($this->app, '{}', $connection, 'dropbox-import')] as $job) {
            $manual->setJob($job)->handle();
        }
        $this->assertSame(array_fill_keys(SyncHealth::QUEUES, false), $health->read()['workers']);

        $item = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan', [], 0);
        $this->mock(SourceScanner::class)->shouldReceive('scan')->once()->andReturnUsing(function () use ($health) {
            $this->assertSame(['dropbox-events' => false, 'dropbox-import' => true, 'dropbox-export' => false], $health->read()['workers']);
            $this->travel(4)->minutes();
            $this->assertFalse($health->read()['workers']['dropbox-import']);
        });
        (new ProcessDropboxWork($item->id))->onQueue('dropbox-export')->setJob($envelope($connection, 'dropbox-import'))->handle();
        $this->assertSame(1, $item->fresh()->completed);
        $this->assertTrue($health->read()['workers']['dropbox-import']);
        $this->assertFalse($health->read()['workers']['dropbox-export']);
        $this->travel(4)->minutes();
        $this->assertFalse($health->read()['workers']['dropbox-import']);
        (new ProbeDropboxQueue('dropbox-events'))->setJob($envelope($connection, 'dropbox-events'))->handle();
        $this->assertTrue($health->read()['workers']['dropbox-events']);
    }

    public function test_unavailable_optional_heartbeat_write_never_blocks_a_work_item(): void
    {
        $cache = new class extends \Illuminate\Cache\ArrayStore
        {
            public int $heartbeatAttempts = 0;

            public function put($key, $value, $seconds)
            {
                if (str_starts_with($key, 'dropbox-heartbeat:')) {
                    $this->heartbeatAttempts++;
                    throw new \RuntimeException('heartbeat_write_failed');
                }

                return parent::put($key, $value, $seconds);
            }
        };
        \Illuminate\Support\Facades\Cache::extend('failing_heartbeat', fn () => \Illuminate\Support\Facades\Cache::repository($cache));
        config(['cache.stores.failing_heartbeat' => ['driver' => 'failing_heartbeat'], 'dropbox.lock_store' => 'failing_heartbeat']);
        $item = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan', [], 0);
        $job = new \Illuminate\Queue\Jobs\RedisJob($this->app, \Mockery::mock(\Illuminate\Queue\RedisQueue::class), '{}', '{}', config('dropbox.queue_connection'), 'dropbox-events');
        (new ProcessDropboxWork($item->id))->setJob($job)->handle();
        $this->assertSame(2, $cache->heartbeatAttempts);
        $this->assertSame(1, $item->fresh()->completed);
        $this->assertNull($item->fresh()->error_code);
    }

    public function test_dispatcher_does_not_redispatch_an_active_worker_lease(): void
    {
        $ledger = app(WorkLedger::class);
        $item = $ledger->enqueue($this->connection, 'scan', 'scan', [], 0);
        $item->update(['queued_until' => now()->subSecond(), 'running_until' => now()->addSeconds(10)]);

        $this->assertSame(0, $ledger->dispatch());
        Queue::assertNothingPushed();

        $this->travelTo($item->running_until->addSecond());
        $this->assertSame(1, $ledger->dispatch());
        Queue::assertPushed(ProcessDropboxWork::class, fn ($job) => $job->workId === $item->id);
    }

    public function test_same_field_conflict_holds_both_values_and_rechecks_resolution(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        Shift::first()->update(['notes' => 'App-Version']);
        $file = $this->client->download($this->connection, $source->file_id);
        $package = new WorkbookPackage($file['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['G2' => ['value' => '[ENTWURF] Excel-Version']]]);
        $this->client->put($source->path, $package->bytes());
        $before = $this->client->uploads;
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $conflict = DropboxConflict::where('reason', 'field_conflict')->firstOrFail();
        $this->assertSame('App-Version', Shift::first()->notes);
        $this->assertSame($before, $this->client->uploads);
        $component = Livewire::actingAs(User::find(1))->test(DropboxSettings::class)->call('selectConflict', $conflict->id)
            ->set('choices.notes', 'app')->call('reviewDecision')->assertSeeHtml('wire:click="applyDecision"')->call('applyDecision')->assertHasNoErrors();
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $this->assertSame('resolved', $conflict->fresh()->state);
        $rows = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'weekly')['rows'];
        $this->assertSame('App-Version', $rows[0]['values']['notes']);
    }

    public function test_timeout_after_successful_upload_recovers_without_duplicate_rows_or_overwrite(): void
    {
        $template = app(TemplateService::class)->install($this->workbook());
        $this->connection->settings = [...$this->connection->settings, 'week_template' => $template, 'employee_template' => $template];
        $this->connection->save();
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        Shift::first()->update(['notes' => 'Unklarer Upload']);
        $this->client->failAfterUpload = true;
        try {
            app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
            $this->fail('Timeout expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('network_timeout', $e->getMessage());
        }
        $uploaded = $this->client->uploads;
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $this->assertSame($uploaded, $this->client->uploads);
        $this->assertSame(1, Shift::count());
        $this->assertSame(1, DropboxAppearance::count());
    }

    public function test_preview_cursor_is_separate_from_automatic_import_and_off_never_dispatches_regular_work(): void
    {
        $this->client->put('/Disposition/Aufträge KW 38 aktuell.xlsx', $this->workbook());
        $this->connection->mode = DropboxMode::Off;
        $this->connection->save();
        app(SourceScanner::class)->scan($this->connection->fresh(), true);
        $this->assertSame(1, DB::table('dropbox_folders')->where('preview', true)->count());
        $this->assertSame(0, DB::table('dropbox_folders')->where('preview', false)->count());
        $ordinary = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan', [], 0);
        app(WorkLedger::class)->dispatch();
        $this->assertNull($ordinary->fresh()->queued_until);
    }

    public function test_missing_row_never_deletes_app_data(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        $template = app(TemplateService::class)->install($this->workbook());
        $this->client->put($source->path, app(TemplateService::class)->load($template));
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $this->assertSame(1, Shift::count());
        $this->assertTrue(DropboxConflict::where('reason', 'row_missing')->exists());
    }

    private function matrixWorkbook(): string
    {
        $book = new Spreadsheet;
        $contacts = $book->getActiveSheet()->setTitle('Mitarbeiter Übersicht');
        foreach (['B1' => 'Mitarbeiter', 'B2' => 'Nachname', 'C2' => 'Vorname', 'A3' => 1, 'B3' => 'Person', 'C3' => 'Test', 'D3' => 'WGM', 'E3' => 'test@example.invalid', 'F3' => '0123456'] as $cell => $value) {
            $contacts->setCellValue($cell, $value);
        }
        $matrix = $book->createSheet()->setTitle('Freigaben-Sperrungen');
        foreach (['B1' => 'Mitarbeiter', 'D1' => 'Testkunde', 'B2' => 'Nachname', 'C2' => 'Vorname', 'B3' => 'Person', 'C3' => 'Test'] as $cell => $value) {
            $matrix->setCellValue($cell, $value);
        }
        $matrix->getStyle('D3')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFFF0000');
        $file = tempnam(sys_get_temp_dir(), 'rt-matrix-');
        try {
            (new Xlsx($book))->save($file);

            return file_get_contents($file);
        } finally {
            unlink($file);
            $book->disconnectWorksheets();
        }
    }

    public function test_contacts_and_color_only_competency_cells_sync_both_ways_without_qualification_approval(): void
    {
        $employee = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'test person', 'kind' => 'employee', 'user_id' => $employee->id, 'details' => ['display_name' => 'Test Person']]);
        $this->connection->settings = [...$this->connection->settings, 'matrix_path' => '/Disposition/Kompetenzmatrix.xlsx'];
        $this->connection->save();
        $metadata = $this->client->put('/Disposition/Kompetenzmatrix.xlsx', $this->matrixWorkbook());
        $source = app(SourceScanner::class)->register($this->connection, $metadata);
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source);
        $fact = EmployeeCompetencyFact::where('kind', 'customer_authorization')->sole();
        $this->assertSame('FFFF0000', $fact->value['color']);
        $this->assertSame(0, EmployeeQualification::count());
        $profile = UserProfile::where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('0123456', $profile->phone);
        $profile->update(['phone' => '0987654']);
        $fact->update(['value' => ['value' => 'Freigabe gemeldet', 'color' => 'FF00B050']]);
        app(FileSynchronizer::class)->sync($this->connection->fresh(), $source->fresh());
        $rows = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'matrix')['rows'];
        $this->assertSame('0987654', collect($rows)->firstWhere('domain', 'contacts')['values']['phone']);
        $this->assertSame('FF00B050', collect($rows)->firstWhere('domain', 'competencies')['values']['color']);
        $this->assertSame(0, EmployeeQualification::count());
    }

    public function test_selected_employee_template_really_supplies_styles_and_clean_sheet_structure(): void
    {
        $template = app(TemplateService::class)->install($this->workbook(headerColor: 'FF123456'));
        $package = new WorkbookPackage($this->workbook());
        $before = $package->partHashes();
        $package->addEmployeeSheet('Neu', 'WTU Abrechnung + Übersicht', [], app(TemplateService::class)->load($template));
        $bytes = $package->bytes();
        $after = (new WorkbookPackage($bytes))->partHashes();
        $this->assertSame($before['xl/worksheets/sheet1.xml'], $after['xl/worksheets/sheet1.xml']);
        $file = tempnam(sys_get_temp_dir(), 'rt-style-');
        file_put_contents($file, $bytes);
        try {
            $book = IOFactory::load($file);
            $this->assertSame('FF123456', $book->getSheetByName('Neu')->getStyle('B1')->getFill()->getStartColor()->getARGB());
            $this->assertNull($book->getSheetByName('Neu')->getCell('B2')->getValue());
            $this->assertCount(0, $book->getSheetByName('Neu')->getComments());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }

    public function test_template_ignores_contact_sheets_before_planning_with_or_without_master(): void
    {
        foreach (['WTU Abrechnung + Übersicht', 'Mitarbeiterblatt'] as $planningTitle) {
            $file = tempnam(sys_get_temp_dir(), 'rt-mixed-template-');
            file_put_contents($file, $this->workbook(headerColor: 'FF123456'));
            $book = null;
            try {
                $book = IOFactory::load($file);
                $book->getActiveSheet()->setTitle($planningTitle);
                $contacts = $book->createSheet()->setTitle('Kontaktliste extern DL');
                $contacts->setCellValue('A3', 1);
                $contacts->setCellValue('B3', 'Kontakt darf nicht in Vorlage erscheinen');
                $book->setIndexByName('Kontaktliste extern DL', 0);
                (new Xlsx($book))->save($file);
                $template = app(TemplateService::class)->install(file_get_contents($file));
                $bytes = app(TemplateService::class)->load($template);
                $parsed = app(WorkbookReader::class)->read($bytes, 'weekly');
                $this->assertSame([], $parsed['rows']);
                $this->assertSame(['WTU Abrechnung + Übersicht'], array_keys($parsed['sheets']));
                file_put_contents($file, $bytes);
                $clean = IOFactory::load($file);
                try {
                    $this->assertSame('FF123456', $clean->getActiveSheet()->getStyle('B1')->getFill()->getStartColor()->getARGB());
                    $this->assertNull($clean->getActiveSheet()->getCell('B3')->getValue());
                } finally {
                    $clean->disconnectWorksheets();
                }
            } finally {
                $book?->disconnectWorksheets();
                unlink($file);
            }
        }
    }

    public function test_explicit_people_import_is_idempotent_and_does_not_grant_verified_logins_or_merge_compound_names(): void
    {
        $actor = User::findOrFail(1);
        $this->connection->update(['mode' => DropboxMode::Off]);
        $entries = [
            ['domain' => 'contacts', 'locator' => ['kind' => 'employee', 'subject' => 'Erika Muster'], 'values' => ['first_name' => 'Erika', 'last_name' => 'Muster', 'contact_email' => $actor->email]],
            ['domain' => 'contacts', 'locator' => ['kind' => 'provider', 'subject' => 'Externe Bahn GmbH'], 'values' => []],
        ];
        app(DomainAdapter::class)->identity($this->connection, 'Muster Erika');
        $compound = app(DomainAdapter::class)->identity($this->connection, 'Erika Muster/Andere Person');
        $service = app(WorkbookPeopleImporter::class);
        $first = $service->import($this->connection->fresh(), $entries, $actor);
        $this->assertSame(1, $first['created']);
        $employee = User::where('name', 'Erika Muster')->firstOrFail();
        $this->assertStringStartsWith('import-', $employee->email);
        $this->assertNull($employee->email_verified_at);
        $this->assertSame('staff', $employee->role);
        $this->assertSame($employee->id, DropboxIdentity::where('alias', 'muster erika')->value('user_id'));
        $this->assertSame('unresolved', $compound->fresh()->kind);
        $second = $service->import($this->connection->fresh(), $entries, $actor);
        $this->assertSame(0, $second['created']);
        $this->assertSame(2, User::count());
        $this->assertSame('admin', $actor->fresh()->role);
    }

    public function test_people_import_requires_superadmin_and_paused_sync(): void
    {
        $service = app(WorkbookPeopleImporter::class);
        try {
            $service->import($this->connection, [], User::findOrFail(1));
            $this->fail('Active synchronization must reject account provisioning.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->connection->update(['mode' => DropboxMode::Off]);
        $ordinaryAdmin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $this->expectException(HttpException::class);
        $this->expectExceptionCode(0);
        $service->import($this->connection->fresh(), [], $ordinaryAdmin);
    }

    public function test_manual_mapping_rechecks_business_contents_and_does_not_create_a_duplicate(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $package = new WorkbookPackage($this->client->download($this->connection, $source->file_id)['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['B2' => ['value' => 'Neuer Bahnhof'], 'F2' => ['value' => 'NEU'], 'H2' => ['value' => 'Neue Tätigkeit'], 'I2' => ['value' => 'Neuer Kunde']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $conflict = DropboxConflict::where('reason', 'mapping_required')->firstOrFail();
        $this->assertSame(1, Shift::count());
        Livewire::actingAs(User::find(1))->test(DropboxSettings::class)->call('selectConflict', $conflict->id)->set('targetRecord', (string) DropboxRecord::first()->id)->call('linkRow')->assertHasNoErrors();
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame(1, Shift::count());
        $this->assertSame('Neuer Bahnhof', Shift::first()->location_name, DropboxConflict::all()->toJson());
        $this->assertSame('resolved', $conflict->fresh()->state);
    }

    public function test_large_matrix_resumes_after_chunk_without_duplicate_contacts(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mitarbeiter Übersicht');
        for ($i = 1; $i <= 205; $i++) {
            $r = $i + 2;
            $sheet->setCellValue('A'.$r, $i);
            $sheet->setCellValue('B'.$r, 'Person'.$i);
            $sheet->setCellValue('C'.$r, 'Test');
        }
        $file = tempnam(sys_get_temp_dir(), 'rt-chunk-');
        try {
            (new Xlsx($book))->save($file);
            $bytes = file_get_contents($file);
        } finally {
            unlink($file);
            $book->disconnectWorksheets();
        }
        $this->connection->settings = [...$this->connection->settings, 'matrix_path' => '/Disposition/Matrix.xlsx'];
        $this->connection->save();
        $metadata = $this->client->put('/Disposition/Matrix.xlsx', $bytes);
        $source = app(SourceScanner::class)->register($this->connection, $metadata);
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->assertSame(200, DropboxRecord::count());
        $this->assertNull($source->fresh()->processed_rev);
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame(205, DropboxRecord::count());
        $this->assertSame($metadata['rev'], $source->fresh()->processed_rev);
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame(205, DropboxRecord::count());
        $this->assertSame(0, $this->client->uploads);
    }

    public function test_pending_work_is_delayed_five_seconds_and_can_recover_from_redis_failure(): void
    {
        $item = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan');
        app(WorkLedger::class)->dispatch();
        Queue::assertPushed(ProcessDropboxWork::class, fn ($job) => $job->workId === $item->id && $job->delay->equalTo($item->available_at) && $job->queue === 'dropbox-events');
        $item->update(['queued_until' => null]);
        Queue::swap(\Mockery::mock(Factory::class)->shouldReceive('connection')->andThrow(new \RuntimeException('Redis down'))->getMock());
        app(WorkLedger::class)->dispatch();
        $this->assertSame('queue_unavailable', $item->fresh()->error_code);
        $this->assertSame(0, $item->fresh()->completed);
        Queue::fake();
        app(WorkLedger::class)->dispatch();
        $this->assertNotNull($item->fresh()->queued_until);
    }

    public function test_import_only_preserves_app_edits_and_publication_removes_only_draft_marker(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->connection->update(['mode' => DropboxMode::Import]);
        Shift::first()->update(['notes' => 'Lokale Notiz']);
        $uploads = $this->client->uploads;
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame($uploads, $this->client->uploads);
        $this->assertSame('Lokale Notiz', Shift::first()->notes);
        $this->assertSame('pending_export', $source->fresh()->state);
        $this->connection->update(['mode' => DropboxMode::Bidirectional]);
        $shift = Shift::first();
        $shift->forceFill(['published_revision' => $shift->revision])->save();
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $row = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'weekly')['rows'][0];
        $this->assertFalse($row['values']['draft']);
        $this->assertSame('Lokale Notiz', $row['values']['notes']);
    }

    public function test_revision_conflict_keeps_durable_work_and_reloads_human_changes(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $old = $source->fresh()->rev;
        $human = new WorkbookPackage($this->client->download($this->connection, $source->file_id)['bytes']);
        $human->patch(['WTU Abrechnung + Übersicht' => ['G2' => ['value' => '[ENTWURF] Mensch']]]);
        $this->client->put($source->path, $human->bytes());
        try {
            app(RevisionUploader::class)->upload($this->connection, $source->path, $this->workbook('App'), $old);
            $this->fail('CAS must reject');
        } catch (DropboxApiException $e) {
            $this->assertSame('revision_conflict', $e->reason);
        }
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('Mensch', Shift::first()->notes, DropboxConflict::all()->toJson());
    }

    public function test_connection_change_cannot_resurrect_work_from_a_previous_generation(): void
    {
        $old = clone $this->connection;
        $this->connection->update(['generation' => 2, 'mode' => DropboxMode::Off]);
        $this->expectException(DropboxApiException::class);
        app(WorkLedger::class)->enqueue($old, 'scan', 'scan');
    }

    public function test_more_than_one_batch_of_obsolete_jobs_cannot_starve_current_work(): void
    {
        for ($i = 0; $i < 110; $i++) {
            app(WorkLedger::class)->enqueue($this->connection, 'export', 'Old:'.$i);
        }
        $this->connection->update(['generation' => 2]);
        $current = app(WorkLedger::class)->enqueue($this->connection, 'scan', 'scan');
        $this->assertSame(1, app(WorkLedger::class)->dispatch());
        Queue::assertPushed(ProcessDropboxWork::class, fn ($job) => $job->workId === $current->id);
    }

    public function test_closing_archives_verified_revisions_before_detaching(): void
    {
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $closing = app(ClosingService::class);
        $closing->start($this->connection, User::find(1));
        DropboxWorkItem::query()->update(['completed' => DB::raw('requested')]);
        $this->connection->update(['checked_at' => now()->addSecond()]);
        $closing->archive($this->connection->fresh(), $source->fresh());
        $archive = DB::table('dropbox_archives')->first();
        $this->assertNotNull($archive);
        $this->assertSame($this->client->download($this->connection, $source->file_id)['bytes'], $this->client->download($this->connection, $archive->archive_path)['bytes']);
        $closing->finish($this->connection->fresh());
        $this->assertSame(DropboxMode::AppOnly, $this->connection->fresh()->mode);
        $this->assertNull($this->connection->fresh()->refresh_token);
    }

    public function test_real_client_refreshes_expired_access_and_preserves_upload_cas_contract(): void
    {
        Http::preventStrayRequests();
        $this->connection->update(['access_token' => 'expired-access', 'expires_at' => now()->addHour(), 'namespace_id' => 'team-root']);
        Http::fake([
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'renewed-access', 'expires_in' => 14400]),
            'content.dropboxapi.com/2/files/upload' => Http::sequence()->push(['error_summary' => 'expired_access_token'], 401)->push(['rev' => 'new-rev']),
        ]);
        $result = (new DropboxClient)->upload($this->connection, '/Disposition/Test.xlsx', 'XLSX', 'old-rev');
        $this->assertSame('new-rev', $result['rev']);
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/files/upload')) {
                return false;
            }
            $arg = json_decode($request->header('Dropbox-API-Arg')[0], true);

            return $arg['mode'] === ['.tag' => 'update', 'update' => 'old-rev'] && $arg['strict_conflict'] === true && $arg['autorename'] === false && $request->hasHeader('Dropbox-API-Path-Root');
        });
        $this->assertSame('renewed-access', $this->connection->fresh()->access_token);
    }

    public function test_oauth_state_is_single_use_and_account_switch_starts_disabled(): void
    {
        Http::preventStrayRequests();
        $this->app->instance(DropboxClient::class, new DropboxClient);
        $response = $this->actingAs(User::find(1))->get(route('dropbox.connect'));
        $response->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['token_access_type']);
        Http::fake([
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 14400, 'scope' => implode(' ', config('dropbox.scopes'))]),
            'api.dropboxapi.com/2/users/get_current_account' => Http::response(['account_id' => 'dbid:different', 'name' => ['display_name' => 'Neu'], 'root_info' => ['root_namespace_id' => 'new-root']]),
        ]);
        $url = route('dropbox.callback').'?'.http_build_query(['state' => $query['state'], 'code' => 'once']);
        $this->get($url)->assertRedirect('/administrator/settings');
        $this->get($url)->assertForbidden();
        $this->assertSame(2, DropboxConnection::count());
        $this->assertSame(DropboxMode::Off, DropboxConnection::latest('id')->first()->mode);
        $this->assertNull($this->connection->fresh()->refresh_token);
    }

    public function test_color_block_is_used_in_eligibility_but_green_never_creates_an_approved_proof(): void
    {
        $employee = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
        $identity = DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'test person', 'kind' => 'employee', 'user_id' => $employee->id, 'details' => ['display_name' => 'Test Person']]);
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        EmployeeCompetencyFact::create(['identity_id' => $identity->id, 'kind' => 'customer_authorization', 'name' => 'Testkunde', 'scope' => 'Testkunde', 'value' => ['value' => '', 'color' => 'FFFF0000']]);
        $issues = app(CompetencyRestrictions::class)->forShift(Shift::first(), collect([$employee]));
        $this->assertSame('external_customer_block', $issues[$employee->id][0]['code']);
        $this->assertSame(0, EmployeeQualification::count());
    }

    public function test_new_app_contact_is_appended_and_unmapped_customer_is_visible(): void
    {
        $this->connection->settings = [...$this->connection->settings, 'matrix_path' => '/Disposition/Matrix.xlsx'];
        $this->connection->save();
        $source = app(SourceScanner::class)->register($this->connection, $this->client->put('/Disposition/Matrix.xlsx', $this->matrixWorkbook()));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $person = User::factory()->create(['role' => 'staff', 'status' => true]);
        $profile = UserProfile::create(['user_id' => $person->id, 'first_name' => 'Neu', 'last_name' => 'Mitarbeiter', 'phone' => '1234']);
        app(RecordExporter::class)->export($this->connection, 'UserProfile', $profile->id);
        $rows = app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'matrix')['rows'];
        $this->assertCount(2, array_filter($rows, fn ($r) => $r['domain'] === 'contacts'));
        $new = collect($rows)->first(fn ($r) => ($r['values']['first_name'] ?? '') === 'Neu');
        $this->assertSame('1234', $new['values']['phone']);
        $customer = Customer::create(['company_name' => 'Ohne Einsatz', 'is_active' => true]);
        app(RecordExporter::class)->export($this->connection, 'Customer', $customer->id);
        $this->assertTrue(DropboxConflict::where('reason', 'not_representable')->exists());
    }

    public function test_app_proof_projection_and_excel_report_never_approve_or_rewrite_proof(): void
    {
        $person = User::factory()->create(['role' => 'staff', 'status' => true]);
        $identity = DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'test person', 'kind' => 'employee', 'user_id' => $person->id]);
        $type = QualificationType::create(['name' => 'Dokument', 'is_active' => true]);
        $proof = EmployeeQualification::create(['user_id' => $person->id, 'qualification_type_id' => $type->id, 'status' => 'approved', 'valid_from' => '2026-01-01', 'valid_until' => '2026-12-31']);
        $fact = EmployeeCompetencyFact::create(['identity_id' => $identity->id, 'kind' => 'document', 'name' => 'Dokument / gültig bis', 'scope' => 'Dokument', 'value' => ['value' => '', 'color' => null], 'qualification_type_id' => $type->id, 'qualification_field' => 'valid_until']);
        app(RecordExporter::class)->export($this->connection, 'EmployeeQualification', $proof->id, true);
        $this->assertSame('', $fact->fresh()->value['value']);
        $this->assertSame('2026-12-31', json_decode(DB::table('dropbox_runs')->latest('id')->value('summary'), true)['preview_values']['value']);
        $this->assertSame(0, $this->client->uploads);
        $this->assertFalse(DropboxConflict::where('reason', 'not_representable')->exists());
        $records = app(DomainAdapter::class)->recordsFor($this->connection, 'EmployeeQualification', $proof->id);
        $this->assertSame('2026-12-31', $fact->fresh()->value['value']);
        $this->assertCount(1, $records);
        app(DomainAdapter::class)->apply($this->connection, $records->first(), ['value' => '2026-10-01', 'color' => 'FFFF0000']);
        $this->assertSame('2026-12-31', $proof->fresh()->valid_until->format('Y-m-d'));
        $this->assertSame('approved', $proof->fresh()->status);
        $proof->update(['status' => 'revoked']);
        app(DomainAdapter::class)->recordsFor($this->connection, 'EmployeeQualification', $proof->id);
        $this->assertSame('FFFF0000', $fact->fresh()->value['color']);
        $this->assertSame('', $fact->fresh()->value['value']);
    }

    public function test_app_time_end_exports_and_excel_correction_stays_an_unapproved_report(): void
    {
        $person = User::factory()->create(['name' => 'Test Person', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'test person', 'kind' => 'employee', 'user_id' => $person->id, 'details' => ['display_name' => 'Test Person']]);
        $source = $this->source($this->workbook(employee: 'Test Person', personal: true));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $assignment = ShiftAssignment::first();
        $time = WorkTimeEntry::create(['shift_assignment_id' => $assignment->id, 'user_id' => $person->id, 'status' => 'submitted', 'timezone' => 'Europe/Berlin', 'starts_at' => '2026-09-15 08:00:00', 'ends_at' => '2026-09-15 12:00:00', 'plan_snapshot' => []]);
        $this->assertTrue(DropboxWorkItem::where('resource', 'WorkTimeEntry:'.$time->id)->exists());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $package = new WorkbookPackage($this->client->download($this->connection, $source->file_id)['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['D2' => ['value' => '08:00–10:00/–12:30']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('submitted', $time->fresh()->status);
        $this->assertSame('12:00', $time->fresh()->ends_at->format('H:i'));
        $record = DropboxRecord::where('domain', 'planning')->first();
        $this->assertSame('12:30', app(DomainAdapter::class)->current($record)['actual_end']);
    }

    public function test_http_rate_limit_and_cursor_reset_have_recoverable_codes(): void
    {
        $this->connection->update(['access_token' => 'valid', 'expires_at' => now()->addHour()]);
        Http::fake(['api.dropboxapi.com/2/files/list_folder/continue' => Http::sequence()->push(['error' => ['.tag' => 'reset']], 409)->push([], 429, ['Retry-After' => '120'])]);
        foreach (['cursor_reset' => 30, 'rate_limit' => 120] as $code => $delay) {
            try {
                (new DropboxClient)->rpc($this->connection, 'files/list_folder/continue', ['cursor' => 'expired']);
                $this->fail('Exception expected');
            } catch (DropboxApiException $e) {
                $this->assertSame($code, $e->reason);
                $this->assertSame($delay, $e->retryAfter);
            }
        }
    }

    public function test_scanner_recovers_invalid_cursor_and_tracks_renamed_file_by_id(): void
    {
        $meta = $this->client->put('/Disposition/Aufträge KW 38 aktuell.xlsx', $this->workbook());
        $scanner = app(SourceScanner::class);
        $scanner->scan($this->connection);
        $source = DropboxSource::first();
        $meta['name'] = 'Auftraege KW 38 2026.xlsx';
        $meta['path_lower'] = '/disposition/auftraege kw 38 2026.xlsx';
        $scanner->register($this->connection, $meta);
        $this->assertSame(1, DropboxSource::count());
        $this->assertSame($meta['path_lower'], $source->fresh()->path);
        $this->connection->update(['access_token' => 'valid', 'expires_at' => now()->addHour()]);
        Http::fake([
            'api.dropboxapi.com/2/files/list_folder/continue' => Http::response(['error' => ['.tag' => 'reset']], 409),
            'api.dropboxapi.com/2/files/list_folder' => Http::response(['entries' => [$meta], 'cursor' => 'fresh-cursor', 'has_more' => false]),
        ]);
        $this->app->instance(DropboxClient::class, new DropboxClient);
        app(SourceScanner::class)->scan($this->connection);
        $this->assertSame('fresh-cursor', DB::table('dropbox_folders')->value('cursor'));
        $this->assertTrue(DropboxWorkItem::where('kind', 'file')->exists());
    }

    public function test_crew_replacement_with_a_concurrent_location_change_on_the_old_copy_requires_a_field_decision(): void
    {
        $this->mappedStaff('Alte Person');
        $this->mappedStaff('Neue Person');
        $source = $this->source($this->workbook(employee: 'Alte Person', personal: true));
        $sync = app(FileSynchronizer::class);
        $sync->sync($this->connection, $source);
        $record = DropboxRecord::where('model_type', 'Shift')->sole();
        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['E2' => ['value' => 'Neue Person']],
            'Alte Person' => ['B2' => ['value' => 'Anderer Bahnhof']]]);
        $this->client->put($source->path, $package->bytes());
        $uploads = $this->client->uploads;

        foreach ([true, false, false] as $preview) {
            $sync->sync($this->connection, $source->fresh(), $preview);
            $conflict = DropboxConflict::where('record_id', $record->id)->where('state', 'open')->where('reason', 'field_conflict')->sole();
            $this->assertSame(['employee', 'location'], array_keys($conflict->snapshot['fields']));
            $this->assertEqualsCanonicalizing(['Testbahnhof', 'Anderer Bahnhof'], array_column($conflict->snapshot['fields']['location'], 'excel'));
            $this->assertSame('Alte Person', $record->fresh()->metadata['employee_label']);
            $this->assertSame('Testbahnhof', Shift::findOrFail($record->model_id)->location_name);
            $this->assertSame(0, DropboxRecord::where('model_type', 'ReportedAssignmentHistory')->count());
            $this->assertSame($uploads, $this->client->uploads);
        }

        $conflict->update(['decision' => ['employee' => 'Neue Person', 'location' => 'Testbahnhof'], 'resolved_by' => 1]);
        $sync->sync($this->connection, $source->fresh());
        $this->assertSame('resolved', $conflict->fresh()->state);
        $this->assertSame('Neue Person', $record->fresh()->metadata['employee_label']);
        $this->assertSame('Testbahnhof', Shift::findOrFail($record->model_id)->location_name);
    }

    public function test_single_personal_edit_updates_the_unchanged_master_and_an_app_edit_still_reaches_both_copies(): void
    {
        $this->mappedStaff('Test Person');
        $source = $this->source($this->workbook(employee: 'Test Person', personal: true));
        $sync = app(FileSynchronizer::class);
        $sync->sync($this->connection, $source);
        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['Test Person' => ['G2' => ['value' => 'Geänderte Abstellung']]]);
        $this->client->put($source->path, $package->bytes());
        $sync->sync($this->connection, $source->fresh());
        $shift = Shift::sole();
        $this->assertSame('Geänderte Abstellung', $shift->notes);
        foreach (['Geänderte Abstellung', 'Anweisung aus der App'] as $notes) {
            $shift->update(['notes' => $notes]);
            $sync->sync($this->connection, $source->fresh());
            $bytes = $this->client->downloadSource($this->connection, $source->fresh())['bytes'];
            $rows = app(WorkbookReader::class)->read($bytes, 'weekly')['rows'];
            $this->assertSame([$notes, $notes], array_column(array_column($rows, 'values'), 'notes'));
            $this->assertSame(0, DropboxConflict::where('state', 'open')->where('reason', 'field_conflict')->count());
        }
    }

    public function test_excel_employee_change_retires_old_copy_and_creates_the_correct_new_personal_sheet(): void
    {
        foreach (['Alte Person', 'Neue Person'] as $name) {
            $person = User::factory()->create(['name' => $name, 'role' => 'staff', 'status' => true]);
            DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => mb_strtolower($name), 'kind' => 'employee', 'user_id' => $person->id, 'details' => ['display_name' => $name]]);
        }
        $template = app(TemplateService::class)->install($this->workbook());
        $this->connection->update(['settings' => [...$this->connection->settings, 'employee_template' => $template]]);
        $source = $this->source($this->workbook(employee: 'Alte Person', personal: true));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $package = new WorkbookPackage($this->client->download($this->connection, $source->file_id)['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['E2' => ['value' => 'Neue Person']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        app(RecordExporter::class)->export($this->connection, 'Shift', Shift::first()->id);
        $rows = collect(app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'weekly')['rows']);
        $this->assertTrue($rows->firstWhere('sheet', 'Alte Person')['values']['cancelled']);
        $this->assertSame('Neue Person', $rows->firstWhere('sheet', 'Neue Person')['values']['employee']);
        $this->assertSame('Neue Person', $rows->firstWhere('sheet', 'WTU Abrechnung + Übersicht')['values']['employee']);
        $this->assertSame(1, Shift::count());
    }

    public function test_excel_cancellation_of_one_assignment_does_not_cancel_the_other_employee(): void
    {
        $people = [];
        foreach (['Erste Person', 'Zweite Person'] as $name) {
            $person = User::factory()->create(['name' => $name, 'role' => 'staff', 'status' => true]);
            $people[] = $person;
            DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => mb_strtolower($name), 'kind' => 'employee', 'user_id' => $person->id, 'details' => ['display_name' => $name]]);
        }
        $template = app(TemplateService::class)->install($this->workbook());
        $this->connection->update(['settings' => [...$this->connection->settings, 'employee_template' => $template]]);
        $source = $this->source($this->workbook(employee: 'Erste Person', personal: true));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $shift = Shift::first();
        $second = ShiftAssignment::create(['shift_id' => $shift->id, 'user_id' => $people[1]->id, 'status' => 'requested', 'assigned_by' => 1]);
        app(RecordExporter::class)->export($this->connection, 'Shift', $shift->id);
        $package = new WorkbookPackage($this->client->download($this->connection, $source->file_id)['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['K2' => ['value' => 'Storno']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('requested', $second->fresh()->status->value);
        $this->assertNotSame('cancelled', $shift->fresh()->status->value);
        $rows = collect(app(WorkbookReader::class)->read($this->client->download($this->connection, $source->file_id)['bytes'], 'weekly')['rows']);
        $this->assertTrue($rows->firstWhere('sheet', 'Erste Person')['values']['cancelled'], DropboxConflict::all()->toJson());
        $this->assertFalse($rows->firstWhere('sheet', 'Zweite Person')['values']['cancelled']);
    }

    public function test_roster_import_binds_existing_confirmation_without_reasking_or_reassigning(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14T12:00:00+02:00'));
        $person = $this->mappedStaff('Bestehende Besatzung');
        $this->mappedStaff('Andere Besatzung');
        $source = $this->source($this->workbook());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $shift = Shift::firstOrFail();
        $assignment = ShiftAssignment::create(['shift_id' => $shift->id, 'user_id' => $person->id,
            'status' => 'confirmed', 'assigned_by' => 1, 'responded_at' => now(), 'note' => 'Manuelle Entscheidung']);
        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['E2' => ['value' => 'Bestehende Besatzung']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame($assignment->id, DropboxRecord::where('domain', 'planning')->firstOrFail()->assignment_id);
        $this->assertSame('confirmed', $assignment->fresh()->status->value);
        $this->assertSame('Manuelle Entscheidung', $assignment->fresh()->note);
        $this->assertSame(0, OperationAudit::where('action', 'assignment.saved')->count());

        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['E2' => ['value' => 'Andere Besatzung']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('confirmed', $assignment->fresh()->status->value);
        $this->assertSame(1, ShiftAssignment::count());
        $this->assertTrue(DropboxConflict::where('reason', 'business_rule')->where('state', 'open')->exists());
    }

    public function test_roster_import_preserves_assignment_cancellation_without_cancelling_its_shift(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14T12:00:00+02:00'));
        $this->mappedStaff('Bestehende Besatzung');
        $source = $this->source($this->workbook(employee: 'Bestehende Besatzung'));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $assignment = ShiftAssignment::firstOrFail();
        $assignment->update(['status' => 'cancelled', 'responded_at' => now(), 'note' => 'Manuell storniert']);

        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['G2' => ['value' => 'Unabhängiger Excel-Hinweis']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('Unabhängiger Excel-Hinweis', Shift::firstOrFail()->notes);
        $this->assertSame(ShiftStatus::Draft, Shift::firstOrFail()->status);
        $this->assertSame('cancelled', $assignment->fresh()->status->value);
        $this->assertSame('Manuell storniert', $assignment->fresh()->note);

        $package = new WorkbookPackage($this->client->downloadSource($this->connection, $source->fresh())['bytes']);
        $package->patch(['WTU Abrechnung + Übersicht' => ['K2' => ['value' => '']]]);
        $this->client->put($source->path, $package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('cancelled', $assignment->fresh()->status->value);
        $this->assertSame(ShiftStatus::Draft, Shift::firstOrFail()->status);
        $this->assertTrue(DropboxConflict::where('reason', 'business_rule')->where('state', 'open')->exists());
        $this->assertSame(1, OperationAudit::where('action', 'assignment.saved')->count());
    }

    public function test_roster_import_does_not_pick_active_namesake_or_infer_from_provider_alias(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14T12:00:00+02:00'));
        User::factory()->create(['name' => 'Gleiche Person', 'role' => 'staff', 'status' => true]);
        User::factory()->create(['name' => 'Gleiche Person', 'role' => 'staff', 'status' => false]);
        User::factory()->create(['name' => 'Andere Person', 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'person, andere', 'kind' => 'provider', 'details' => ['display_name' => 'Person, Andere']]);
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true]]);
        $package = new WorkbookPackage($this->workbook(employee: 'Gleiche Person'));
        $package->patch(['WTU Abrechnung + Übersicht' => [
            'B3' => ['value' => 'Anderer Bahnhof'], 'C3' => ['value' => '2026-09-16'], 'D3' => ['value' => '08:00–10:00'],
            'E3' => ['value' => 'Andere Person'], 'H3' => ['value' => 'WGM'], 'I3' => ['value' => 'Testkunde'],
        ]]);
        $source = $this->source($package->bytes());
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->assertSame(2, Shift::count());
        $this->assertSame(0, ShiftAssignment::count());
        $this->assertSame(2, DropboxIdentity::whereIn('alias', ['gleiche person', 'andere person'])->whereNull('user_id')->count());
        $this->assertSame(2, DropboxConflict::where('reason', 'assignment_pending')->where('state', 'open')->count());
    }

    private function mappedStaff(string $name): User
    {
        $person = User::factory()->create(['name' => $name, 'role' => 'staff', 'status' => true]);
        DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => WorkbookReader::normalize($name), 'kind' => 'employee', 'user_id' => $person->id, 'details' => ['display_name' => $name]]);

        return $person;
    }

    public function test_provider_contact_resolves_an_existing_unbound_planning_placeholder_without_staffing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-23T12:00:00+02:00'));
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true, 'historical_auto_complete' => true]]);
        $source = $this->source($this->workbook(employee: 'Synthetischer Dienstleister GmbH'));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $shift = Shift::firstOrFail();
        $this->assertSame(ShiftStatus::Completed, $shift->status);
        $this->assertSame('unresolved', DropboxIdentity::firstOrFail()->kind);
        $this->assertSame(1, DropboxConflict::where('reason', 'assignment_pending')->where('state', 'open')->count());

        $bytes = $this->withProviderContact($this->client->downloadSource($this->connection, $source->fresh())['bytes'], 'Synthetischer Dienstleister GmbH');
        $this->client->put($source->path, $bytes);
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('provider', DropboxIdentity::sole()->kind);
        $this->assertNull(DropboxIdentity::sole()->user_id);
        $this->assertSame(ShiftStatus::Completed, $shift->fresh()->status);
        $this->assertSame(1, Shift::count());
        $this->assertSame(0, ShiftAssignment::count());
        $this->assertSame(0, WorkTimeEntry::count());
        $this->assertFalse(DropboxConflict::whereIn('reason', ['assignment_pending', 'mapping_required'])->where('state', 'open')->exists());
        $parsed = app(WorkbookReader::class)->read($this->client->downloadSource($this->connection, $source->fresh())['bytes'], 'weekly');
        $this->assertSame('Synthetischer Dienstleister GmbH', collect($parsed['rows'])->firstWhere('domain', 'planning')['values']['employee']);
        $this->assertSame('provider', collect($parsed['rows'])->firstWhere('domain', 'contacts')['locator']['kind']);

        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame(1, DropboxRecord::where('domain', 'contacts')->count());
    }

    public function test_provider_contact_does_not_override_a_conflicting_employee_identity(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14T12:00:00+02:00'));
        $employee = $this->mappedStaff('Bestehender Mitarbeiter');
        $bytes = $this->withProviderContact($this->workbook(employee: 'Bestehender Mitarbeiter'), 'Mitarbeiter, Bestehender');
        $source = $this->source($bytes);
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $identity = DropboxIdentity::sole();
        $this->assertSame('employee', $identity->kind);
        $this->assertSame($employee->id, $identity->user_id);
        $assignment = ShiftAssignment::sole();
        $this->assertSame('requested', $assignment->status->value);
        $this->assertSame($employee->id, $assignment->user_id);
        $this->assertSame(1, DropboxConflict::where('reason', 'mapping_required')->where('state', 'open')->count());
        $this->assertSame(0, DropboxRecord::where('domain', 'contacts')->count());
    }

    public function test_provider_contact_preserves_a_stored_employee_role_without_a_user_link(): void
    {
        $identity = DropboxIdentity::create(['connection_id' => $this->connection->id, 'alias' => 'bisherige zuordnung', 'kind' => 'unresolved']);
        DropboxRecord::create(['connection_id' => $this->connection->id, 'domain' => 'contacts', 'model_type' => 'DropboxIdentity', 'model_id' => $identity->id, 'metadata' => ['kind' => 'employee']]);
        $source = $this->source($this->withProviderContact($this->workbook(), 'Bisherige Zuordnung'));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $this->assertSame('unresolved', $identity->fresh()->kind);
        $this->assertNull($identity->fresh()->user_id);
        $this->assertSame('employee', DropboxRecord::where('domain', 'contacts')->sole()->metadata['kind']);
        $this->assertSame(1, DropboxConflict::where('reason', 'mapping_required')->where('state', 'open')->count());
    }

    public function test_new_staff_mapping_rechecks_pending_historical_rows_from_an_earlier_chunk(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-23T12:00:00+02:00'));
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true, 'historical_auto_complete' => true]]);
        $source = $this->source($this->workbook(employee: 'Belegte Historienperson'));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $pending = DropboxConflict::where('reason', 'assignment_pending')->where('state', 'open')->sole();
        $person = User::factory()->create(['name' => 'Belegte Historienperson', 'role' => 'staff', 'status' => false]);
        DropboxIdentity::sole()->update(['user_id' => $person->id, 'kind' => 'employee']);
        $source->refresh()->update(['state' => 'processing', 'progress' => ['rev' => $source->rev, 'next' => 1]]);

        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $assignment = ShiftAssignment::sole();
        $this->assertSame($person->id, $assignment->user_id);
        $this->assertSame('reported', $assignment->status->value);
        $this->assertSame('resolved', $pending->fresh()->state);
        $this->assertSame(0, WorkTimeEntry::count());
        $this->assertSame(1, OperationAudit::where('action', 'assignment.import_reported')->count());
    }

    private function withProviderContact(string $bytes, string $label): string
    {
        $package = new WorkbookPackage($bytes);
        $package->addEmployeeSheet('Kontaktliste Extern DL', 'WTU Abrechnung + Übersicht', ['B1' => ['value' => 'Name']]);
        $package->patch(['Kontaktliste Extern DL' => ['A3' => ['value' => 1], 'B3' => ['value' => $label]]]);

        return $package->bytes();
    }

    public function test_provider_role_is_resolved_while_the_conflicting_reported_end_stays_open(): void
    {
        [$source, $shift, $record, $pending] = $this->providerFieldConflictFixture();
        $details = $shift->disposition_details;
        $revision = $shift->revision;
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());

        $this->assertSame('resolved', $pending->fresh()->state);
        $this->assertNull($record->fresh()->metadata['assignment_pending']);
        $this->assertSame(ShiftStatus::Completed, $shift->fresh()->status);
        $this->assertSame($revision, $shift->fresh()->revision);
        $this->assertSame([...$details, 'provider_label' => 'Dienst Test GmbH'], $shift->fresh()->disposition_details);
        $conflict = DropboxConflict::where('record_id', $record->id)->where('reason', 'field_conflict')->where('state', 'open')->sole();
        $this->assertSame(['actual_end'], array_keys($conflict->snapshot['fields']));
        $this->assertSame(0, ShiftAssignment::count());
        $this->assertSame(0, WorkTimeEntry::count());

        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());
        $this->assertSame('open', $conflict->fresh()->state);
        $this->assertSame($revision, $shift->fresh()->revision);
    }

    public function test_provider_role_stays_open_when_one_source_also_disagrees_on_cancellation(): void
    {
        [$source, $shift, $record, $pending] = $this->providerFieldConflictFixture(cancelInMaster: true);
        app(FileSynchronizer::class)->sync($this->connection, $source->fresh());

        $this->assertSame('open', $pending->fresh()->state);
        $this->assertArrayNotHasKey('provider_label', $shift->fresh()->disposition_details);
        $this->assertSame(ShiftStatus::Completed, $shift->fresh()->status);
        $this->assertTrue(DropboxConflict::where('record_id', $record->id)->where('reason', 'field_conflict')->where('state', 'open')->exists());
    }

    private function providerFieldConflictFixture(bool $cancelInMaster = false): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-23T12:00:00+02:00'));
        $this->connection->update(['settings' => [...$this->connection->settings, 'retain_unassigned_drafts' => true, 'historical_auto_complete' => true]]);
        $label = 'Dienst Test GmbH';
        $source = $this->source($this->workbook(employee: $label, personal: true));
        app(FileSynchronizer::class)->sync($this->connection, $source);
        $shift = Shift::sole();
        $record = DropboxRecord::where('domain', 'planning')->sole();
        $pending = DropboxConflict::where('reason', 'assignment_pending')->where('state', 'open')->sole();
        $bytes = $this->withProviderContact($this->client->downloadSource($this->connection, $source->fresh())['bytes'], $label);
        $package = new WorkbookPackage($bytes);
        $master = ['D2' => ['value' => '08:00–10:00/–11:40']];
        if ($cancelInMaster) {
            $master['K2'] = ['value' => 'Storno'];
        }
        $package->patch(['WTU Abrechnung + Übersicht' => $master, $label => ['D2' => ['value' => '08:00–10:00/–11:50']]]);
        $this->client->put($source->path, $package->bytes());

        return [$source, $shift, $record, $pending];
    }
}
