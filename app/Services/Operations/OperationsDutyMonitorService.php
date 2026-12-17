<?php

namespace App\Services\Operations;

use App\Models\OperationsAttentionItem;
use App\Models\OperationsMonitorProfile;
use App\Models\ShiftAssignment;
use App\Models\StaffingCase;
use App\Models\User;
use App\Models\WorkTimeEntry;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsTransaction;
use App\Support\Operations\PersonalSchedule;
use App\Support\Operations\PlanningLocks;
use App\Support\Operations\WorkforcePlanningSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OperationsDutyMonitorService
{
    public const LABELS = ['planned' => 'Geplant', 'start_due' => 'Startmeldung ausstehend', 'start_missing' => 'Startmeldung fehlt', 'running' => 'Im Dienst', 'end_overdue' => 'Endmeldung fehlt', 'ended' => 'Beendet', 'day_review' => 'Tagesbeleg ausstehend', 'not_performed' => 'Ausgefallen', 'unconfigured' => 'Toleranz offen', 'needs_review' => 'Veröffentlichungsstand prüfen'];

    public const OVERDUE_STATES = ['start_missing', 'end_overdue'];

    /** Zustände, die oben stehen, weil jemand handeln muss. */
    public const ACTION_STATES = ['start_missing', 'end_overdue', 'needs_review'];

    /**
     * Kennzahlen der Lageübersicht. Jeder Dienststand gehört zu genau einer Kennzahl,
     * damit die Kennzahlen zusammen die Zahl der Dienste ergeben.
     */
    public const BUCKETS = [
        'start_missing' => 'start_missing', 'end_overdue' => 'end_overdue', 'running' => 'running',
        'planned' => 'planned', 'start_due' => 'planned', 'unconfigured' => 'planned',
        'ended' => 'ended', 'day_review' => 'ended', 'not_performed' => 'ended',
        'needs_review' => 'review',
    ];

    public const BUCKET_LABELS = ['start_missing' => 'Startmeldung fehlt', 'end_overdue' => 'Endmeldung fehlt', 'running' => 'Im Dienst', 'planned' => 'Geplant', 'ended' => 'Beendet', 'review' => 'Stand prüfen'];

    /**
     * Zahl der Dienste je Kennzahl.
     *
     * @return array<string, int>
     */
    public static function summary(Collection $rows): array
    {
        $summary = array_fill_keys(array_keys(self::BUCKET_LABELS), 0);
        foreach ($rows as $row) {
            $summary[self::BUCKETS[data_get($row, 'state')] ?? 'review']++;
        }

        return $summary;
    }

    /**
     * Restzeit eines Dienstes gegen die Serverzeit, auf die Minute:
     * „beginnt in 3:40 Std“, „noch 6:25 Std“, „seit 20 Min“.
     *
     * @return array{label: string, tone: string}
     */
    public static function remaining(string $state, ?\DateTimeInterface $startsAt, ?\DateTimeInterface $endsAt, ?\DateTimeInterface $now = null): array
    {
        if (! $startsAt || ! $endsAt) {
            return ['label' => '', 'tone' => 'slate'];
        }
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC');
        $startsAt = CarbonImmutable::instance($startsAt);
        $endsAt = CarbonImmutable::instance($endsAt);
        $since = fn (CarbonImmutable $moment): string => self::duration((int) floor(max(0, $now->getTimestamp() - $moment->getTimestamp()) / 60));
        $until = fn (CarbonImmutable $moment): string => self::duration((int) ceil(max(0, $moment->getTimestamp() - $now->getTimestamp()) / 60));

        return match ($state) {
            'start_missing' => ['label' => 'seit '.$since($startsAt), 'tone' => 'red'],
            'end_overdue' => ['label' => 'seit '.$since($endsAt), 'tone' => 'red'],
            'start_due' => ['label' => 'fällig seit '.$since($startsAt), 'tone' => 'amber'],
            'unconfigured' => ['label' => 'Beginn vor '.$since($startsAt), 'tone' => 'slate'],
            'running' => $now->lt($endsAt) ? ['label' => 'noch '.$until($endsAt), 'tone' => 'slate'] : ['label' => 'Ende seit '.$since($endsAt), 'tone' => 'amber'],
            'planned' => ['label' => 'beginnt in '.$until($startsAt), 'tone' => 'slate'],
            default => ['label' => '', 'tone' => 'slate'],
        };
    }

    /** 20 Min · 3:40 Std · 3 Tg. (Abkürzung, weil sie in jedem Fall stimmt: „seit 3 Tg.“, „noch 3 Tg.“) */
    public static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' Min';
        }
        if ($minutes < 48 * 60) {
            return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).' Std';
        }

        return intdiv($minutes, 1440).' Tg.';
    }

    public static function periodError(string $from, string $until): ?string
    {
        $rules = ['from' => 'required|date_format:Y-m-d', 'until' => 'required|date_format:Y-m-d|after_or_equal:from'];
        if (Validator::make(compact('from', 'until'), $rules)->fails()) {
            return 'Bitte einen gültigen Zeitraum wählen. Das Ende muss am oder nach dem Beginn liegen.';
        }
        if (CarbonImmutable::parse($from, 'UTC')->addDays(30)->toDateString() < $until) {
            return 'Bitte höchstens 31 Kalendertage auswählen.';
        }

        return null;
    }

    public function ready(): bool
    {
        return Schema::hasColumns('operations_monitor_profiles', ['id', 'name', 'start_grace_minutes', 'end_grace_minutes', 'responsible_user_id', 'auto_cases', 'is_active', 'revision', 'approved_by', 'created_at', 'updated_at']) && Schema::hasColumns('operations_attention_locks', ['key']) && app(OperationsReminderService::class)->ready();
    }

    public function saveProfile(array $data, User $actor, ?int $id = null, ?int $revision = null): OperationsMonitorProfile
    {
        $actor = User::findOrFail($actor->id);
        app(PersonnelScopeService::class)->authorizeGlobal($actor, 'operations.rules.manage');
        abort_unless($this->ready(), 503);
        $data = Validator::make($data, ['name' => 'required|string|max:100', 'start_grace_minutes' => 'required|integer|min:0|max:1440', 'end_grace_minutes' => 'required|integer|min:0|max:1440', 'responsible_user_id' => 'required|integer|exists:users,id', 'auto_cases' => 'required|boolean', 'is_active' => 'required|boolean'])->validate();
        OperationsAccess::authorize(User::findOrFail($data['responsible_user_id']), 'operations.manage');

        return OperationsTransaction::run(function () use ($data, $actor, $id, $revision) {
            DB::table('operations_attention_locks')->insertOrIgnore(['key' => 'monitor-profiles']);
            DB::table('operations_attention_locks')->where('key', 'monitor-profiles')->lockForUpdate()->first();
            User::lockForUpdate()->findOrFail($actor->id);
            $profiles = OperationsMonitorProfile::orderBy('id')->lockForUpdate()->get();
            $record = $id ? $profiles->firstWhere('id', $id) : new OperationsMonitorProfile;
            abort_unless($record, 404);
            if ($id && $record->revision !== $revision) {
                throw ValidationException::withMessages(['workflow' => 'Leitstellenprofil wurde geändert.']);
            }
            if ($data['is_active']) {
                foreach ($profiles->where('is_active', true) as $other) {
                    if ($other->id !== $id) {
                        $other->forceFill(['is_active' => false, 'revision' => $other->revision + 1])->save();
                    }
                }
            }
            $record->fill($data + ['approved_by' => $actor->id]);
            $record->revision = $id ? $record->revision + 1 : 1;
            $record->save();
            app(OperationsAuditService::class)->record($record, $actor, 'monitor.profile.saved');

            return $record;
        }, 3);
    }

    /** A missing server receipt is not proof of absence, particularly offline. */
    public function board(User $actor, string $from, string $until): Collection
    {
        OperationsAccess::authorize(User::findOrFail($actor->id), 'operations.manage');
        OperationsAccess::requireReady();
        if ($error = self::periodError($from, $until)) {
            throw ValidationException::withMessages(['until' => $error]);
        }
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $start = CarbonImmutable::parse($from, $zone);
        $end = CarbonImmutable::parse($until, $zone)->addDay();
        $profile = $this->ready() ? OperationsMonitorProfile::where('is_active', true)->first() : null;

        $assignments = ShiftAssignment::where('status', 'confirmed')->whereHas('shift', fn ($q) => $q->whereNotIn('status', ['cancelled', 'completed'])->where('published_revision', '>', 0)->whereColumn('shifts.published_revision', 'shift_assignments.plan_revision')->where(fn ($q) => $q->whereColumn('shifts.revision', '!=', 'shifts.published_revision')->orWhere(fn ($q) => $q->during($start, $end))))
            ->with(['shift', 'user', 'timeEntry'])->get();
        $reports = $this->dayDutyReports($assignments);

        return $assignments->map(fn ($assignment) => $this->row($assignment, $profile, $reports[$assignment->id] ?? null))
            ->filter(fn ($row) => $row !== null && ($row['state'] === 'needs_review' || ($row['starts_at']->lt($end) && $row['ends_at']->gt($start))))
            ->sortBy(fn ($row) => [in_array($row['state'], ['start_missing', 'end_overdue', 'needs_review'], true) ? 0 : 1, $row['starts_at']?->timestamp ?? PHP_INT_MAX])->values();
    }

    private function caseKey(OperationsMonitorProfile $profile, int $assignmentId, int $revision, string $state): string
    {
        return hash('sha256', 'monitor:'.$profile->id.':'.$assignmentId.':'.$revision.':'.$state);
    }

    /** Resolve the currently displayed overdue rows in one query. */
    public function casesForPage(Collection $page): Collection
    {
        $keys = $page->pluck('monitor_case_key')->filter();
        if ($keys->isEmpty()) {
            return collect();
        }

        return OperationsAttentionItem::where('recipient_user_id', $page->first(fn ($row) => isset($row->monitor_case_key))->monitor_recipient)
            ->where('operations_attention_items.kind', 'monitor_case')->whereIn('source_key', $keys)
            ->join('staffing_cases', 'staffing_cases.id', '=', 'operations_attention_items.record_id')
            ->pluck('operations_attention_items.record_id', 'source_key');
    }

    public function escalate(int $assignmentId, int $planRevision, User $actor): StaffingCase
    {
        $actor = User::findOrFail($actor->id);
        OperationsAccess::authorize($actor, 'operations.manage');
        abort_unless($this->ready(), 503);

        return OperationsTransaction::run(function () use ($assignmentId, $planRevision, $actor) {
            $assignment = ShiftAssignment::findOrFail($assignmentId);
            PlanningLocks::acquire([$assignment->shift_id], [$assignment->user_id]);
            $assignment = ShiftAssignment::where('status', 'confirmed')->with(['shift.order.customer', 'user', 'timeEntry'])->lockForUpdate()->findOrFail($assignmentId);
            $profile = OperationsMonitorProfile::where('is_active', true)->lockForUpdate()->firstOrFail();
            if ($assignment->plan_revision !== $planRevision || $assignment->shift->published_revision !== $planRevision || in_array($assignment->shift->status->value, ['cancelled', 'completed'], true)) {
                throw ValidationException::withMessages(['workflow' => 'Dienststand wurde geändert.']);
            }
            $reports = $this->dayDutyReports(collect([$assignment]));
            $row = $this->row($assignment, $profile, $reports[$assignment->id] ?? null);
            if (! $row || ! in_array($row['state'], self::OVERDUE_STATES, true)) {
                throw ValidationException::withMessages(['workflow' => 'Es liegt keine überfällige Meldung vor.']);
            }
            $key = $this->caseKey($profile, $assignment->id, $planRevision, $row['state']);
            $existing = OperationsAttentionItem::where('recipient_user_id', $profile->responsible_user_id)->where('source_key', $key)->first();
            if ($existing) {
                return StaffingCase::findOrFail($existing->record_id);
            }
            $case = app(WorkforcePlanningService::class)->openCase([
                'shift_id' => $assignment->shift_id, 'shift_assignment_id' => $assignment->id, 'kind' => $row['state'] === 'end_overdue' ? 'relief' : 'callout',
                'responsible_id' => $profile->responsible_user_id, 'due_at' => now('UTC')->format('Y-m-d\TH:i'), 'timezone' => 'UTC',
                'note' => $row['state'] === 'end_overdue' ? 'Endmeldung fehlt. Rückfrage und tatsächlichen Dienststand prüfen.' : 'Startmeldung fehlt. Kontakt und Offline-Synchronisation prüfen.',
            ], $actor);
            OperationsAttentionItem::create(['recipient_user_id' => $profile->responsible_user_id, 'subject_user_id' => $assignment->user_id, 'source_key' => $key, 'kind' => 'monitor_case', 'headline' => $row['title'].' · Meldung prüfen', 'module' => 'workforce-planning', 'record_id' => $case->id, 'source_revision' => $planRevision, 'due_at' => now()->utc()]);

            return $case;
        }, 3);
    }

    public function runScheduled(): int
    {
        if (! $this->ready() || ! WorkforcePlanningSchema::ready()) {
            return 0;
        }
        $profile = OperationsMonitorProfile::where('is_active', true)->where('auto_cases', true)->first();
        if (! $profile) {
            return 0;
        }
        $actor = User::find($profile->responsible_user_id);
        if (! $actor || ! $actor->status || ! $actor->can('operations.manage')) {
            return 0;
        }
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $count = 0;
        foreach ($this->board($actor, now($zone)->subDay()->toDateString(), now($zone)->toDateString()) as $row) {
            if (! in_array($row['state'], self::OVERDUE_STATES, true)) {
                continue;
            }
            try {
                $case = $this->escalate($row['assignment_id'], $row['plan_revision'], $actor);
                if ($case->wasRecentlyCreated) {
                    $count++;
                }
            } catch (ValidationException|ModelNotFoundException $error) {
                continue;
            }
        }

        return $count;
    }

    private function dayDutyReports(Collection $assignments): array
    {
        $reports = [];
        foreach ($assignments->filter(fn ($assignment) => ! $assignment->timeEntry)->keyBy('id')->chunk(120) as $batch) {
            $ids = $batch->keys()->all();
            $entries = WorkTimeEntry::whereNull('shift_assignment_id')->whereIn('user_id', $batch->pluck('user_id')->unique())
                ->where(function ($query) use ($ids) {
                    $query->whereHas('dutyStarts', fn ($events) => $events->whereIn('data->assignment_id', $ids));
                    foreach ($ids as $id) {
                        $query->orWhereJsonContains('plan_snapshot->day_review->assignment_ids', (int) $id);
                    }
                })->with(['dutyStarts' => fn ($events) => $events->orderBy('occurred_at')->orderBy('id')])->get();

            foreach ($entries as $entry) {
                $lastMarker = $entry->dutyStarts->last();
                foreach ($entry->dutyStarts as $marker) {
                    $id = $marker->data['assignment_id'] ?? null;
                    if ($batch->get($id)?->user_id === $entry->user_id) {
                        $reports[$id] ??= ['start' => $marker->occurred_at, 'end' => null,
                            'state' => $entry->ends_at || $marker->id !== $lastMarker->id ? 'day_review' : 'running'];
                    }
                }
                foreach ($entry->plan_snapshot['day_review']['duties'] ?? [] as $duty) {
                    $id = $duty['assignment_id'];
                    if ($batch->get($id)?->user_id === $entry->user_id) {
                        $reports[$id] = ['start' => $duty['performed'] ? CarbonImmutable::parse($duty['starts_at']) : null,
                            'end' => $duty['performed'] ? CarbonImmutable::parse($duty['ends_at']) : null,
                            'state' => $duty['performed'] ? 'ended' : 'not_performed'];
                    }
                }
            }
        }

        return $reports;
    }

    private function row(ShiftAssignment $assignment, ?OperationsMonitorProfile $profile, ?array $report): ?array
    {
        $window = app(PersonalSchedule::class)->publishedWindow($assignment);
        $entry = $assignment->timeEntry;
        $actualStart = $report['start'] ?? $entry?->starts_at;
        $actualEnd = $report['end'] ?? $entry?->ends_at;
        if (! $window) {
            return ['id' => 'duty-'.$assignment->id, 'assignment_id' => $assignment->id, 'user_id' => $assignment->user_id, 'user_name' => $assignment->user?->name, 'title' => 'Freigegebener Dienststand fehlt', 'starts_at' => null, 'ends_at' => null, 'actual_start' => $actualStart, 'actual_end' => $actualEnd, 'plan_revision' => $assignment->plan_revision, 'state' => 'needs_review', 'status' => self::LABELS['needs_review'], 'shift_id' => $assignment->shift_id,
                'bucket' => 'review', 'remaining' => '', 'remaining_tone' => 'slate'];
        }
        $now = CarbonImmutable::now('UTC');
        $state = match (true) {
            ($report['state'] ?? null) === 'running' && $now->gte($window['ends_at']) => 'day_review',
            $report !== null => $report['state'],
            $entry?->ends_at !== null => 'ended',
            $entry !== null && $profile !== null && $now->gt($window['ends_at']->addMinutes($profile->end_grace_minutes)) => 'end_overdue',
            $entry !== null => 'running',
            $now->lt($window['starts_at']) => 'planned',
            ! $profile => 'unconfigured',
            $now->gt($window['starts_at']->addMinutes($profile->start_grace_minutes)) => 'start_missing',
            default => 'start_due',
        };
        $remaining = self::remaining($state, $window['starts_at'], $window['ends_at'], $now);

        return ['bucket' => self::BUCKETS[$state], 'remaining' => $remaining['label'], 'remaining_tone' => $remaining['tone'], 'id' => 'duty-'.$assignment->id, 'assignment_id' => $assignment->id, 'user_id' => $assignment->user_id, 'user_name' => $assignment->user?->name, 'title' => $window['title'],
            'starts_at' => $window['starts_at'], 'ends_at' => $window['ends_at'], 'actual_start' => $actualStart, 'actual_end' => $actualEnd,
            'monitor_case_key' => $profile && in_array($state, self::OVERDUE_STATES, true) ? $this->caseKey($profile, $assignment->id, $assignment->plan_revision, $state) : null,
            'monitor_recipient' => $profile?->responsible_user_id,
            'plan_revision' => $assignment->plan_revision, 'state' => $state, 'status' => self::LABELS[$state], 'shift_id' => $assignment->shift_id];
    }
}
