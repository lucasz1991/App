<?php

namespace App\Livewire\Operations;

use App\Livewire\Concerns\InteractsWithPersonQuickActions;
use App\Livewire\Concerns\ResetsPageOnFilterChange;
use App\Models\AbsenceRequest;
use App\Models\OperationsMonitorProfile;
use App\Models\OperationsReminderPreference;
use App\Models\ShiftAssignment;
use App\Models\ShiftTransferRequest;
use App\Models\StaffingCase;
use App\Models\User;
use App\Models\WorkTimeEntry;
use App\Services\Operations\OperationsDutyMonitorService;
use App\Services\Operations\OperationsReminderService;
use App\Services\Operations\PersonnelScopeService;
use App\Services\Operations\PersonnelWorkflowService;
use App\Services\Operations\UnifiedOperationsInboxService;
use App\Services\Operations\WorkforceAccountService;
use App\Services\Operations\WorkTimeService;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsPages;
use App\Support\Operations\WorkforcePlanningSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class AttentionCenter extends Component
{
    // Der Direktanruf kommt aus dem gemeinsamen Baustein der Personen-Schnellansicht. Von außen
    // erreichbar ist hier nur callEmployee(); die übrigen Aktionen des Bausteins bleiben intern.
    use InteractsWithPersonQuickActions {
        startDirectCall as protected;
        openDirectChat as protected;
        openMessage as protected;
    }
    use ResetsPageOnFilterChange;
    use WithPagination;

    /** Filter-Marken der Leitstelle. Die Kennzahlen filtern zusätzlich nach einem einzelnen Dienststand. */
    public const DUTY_FILTERS = ['all' => 'Alle', 'overdue' => 'Handlungsbedarf', 'running' => 'Im Dienst', 'planned' => 'Geplant', 'ended' => 'Beendet'];

    /** Filter-Marken der Arbeitsliste. */
    public const INBOX_FILTERS = ['all' => 'Alle', 'due' => 'Heute fällig', 'approvals' => 'Freigaben', 'intake' => 'Eingang prüfen', 'no_due' => 'Ohne Frist'];

    #[Locked]
    public bool $personal = false;

    #[Locked]
    public string $mode = 'inbox';

    #[Locked]
    public string $tab = 'inbox';

    #[Locked]
    public ?int $recordId = null;

    #[Locked]
    public ?int $revision = null;

    #[Locked]
    public ?int $subjectId = null;

    /** Erinnerungen: Formular im Dialog. Leitstelle: Bearbeiten-Zustand im Seitenpanel „Toleranzen“. */
    public bool $formOpen = false;

    public array $form = [];

    public string $from = '';

    public string $until = '';

    public string $search = '';

    #[Locked]
    public string $dutyFilter = 'all';

    #[Locked]
    public string $inboxFilter = 'all';

    /** Seitenpanel „Toleranzen“ der Leitstelle. Was darin steht, prüft render() gegen das Recht. */
    public bool $profilesOpen = false;

    /** Seitenpanel „Details“ zu einem Dienst der Leitstelle. */
    public bool $dutyOpen = false;

    #[Locked]
    public ?int $dutyId = null;

    /**
     * Seitenpanel „Entscheiden“ der Arbeitsliste: Freigaben, die nur Ja oder Nein brauchen, fallen hier,
     * ohne die Liste zu verlassen. Welcher Eintrag offen ist, legt nur der Server fest.
     */
    public bool $decisionOpen = false;

    #[Locked]
    public ?string $decisionId = null;

    /** Stand des Eintrags beim Öffnen – wer inzwischen anders entschieden hat, gewinnt. */
    #[Locked]
    public ?int $decisionRevision = null;

    public string $decisionNote = '';

    #[Locked]
    public bool $embedded = false;

    #[Locked]
    public ?int $shiftId = null;

    /** Ein zweiter Klick auf dieselbe Marke oder Kennzahl zeigt wieder alle Dienste. */
    public function setDutyFilter(string $filter): void
    {
        $this->access();
        abort_unless($this->tab === 'board' && in_array($filter, ['all', 'overdue', 'start_missing', 'end_overdue', 'running', 'planned', 'ended', 'review'], true), 422);
        $this->dutyFilter = $filter !== 'all' && $this->dutyFilter === $filter ? 'all' : $filter;
        $this->resetPage();
    }

    public function setInboxFilter(string $filter): void
    {
        $this->access();
        abort_unless($this->tab === 'inbox' && isset(self::INBOX_FILTERS[$filter]), 422);
        $this->inboxFilter = $filter !== 'all' && $this->inboxFilter === $filter ? 'all' : $filter;
        $this->resetPage();
    }

    /** Zeitraum aus dem Datumsknopf der Werkzeugzeile. Die Grenzen prüft periodError() beim Anzeigen. */
    public function applyPeriod(string $from, string $until): void
    {
        $this->access();
        abort_unless($this->tab === 'board', 422);
        foreach ([$from, $until] as $day) {
            abort_unless(preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) === 1, 422);
        }
        $this->from = $from;
        $this->until = $until;
        $this->resetPage();
    }

    public function showToday(): void
    {
        $today = now(config('operations.display_timezone', 'Europe/Berlin'))->toDateString();
        $this->applyPeriod($today, $today);
    }

    public function mount(bool $personal = false, string $mode = 'inbox', string $initialTab = '', bool $embedded = false, array $context = []): void
    {
        $this->personal = $personal;
        abort_unless(in_array($mode, ['inbox', 'monitor'], true) && (! $personal || $mode === 'inbox'), 422);
        $this->mode = $mode;
        $this->tab = $mode === 'monitor' ? 'board' : 'inbox';
        $this->from = now(config('operations.display_timezone'))->toDateString();
        $this->until = $this->from;
        $this->access();
        $this->embedded = $embedded;
        if ($initialTab !== '') {
            $this->setTab($initialTab);
        }
        if (isset($context['shift'])) {
            abort_unless($mode === 'monitor' && auth()->user()->can('operations.manage'), 403);
            $shift = \App\Models\Shift::findOrFail((int) $context['shift']);
            $this->shiftId = $shift->id;
            $this->from = $shift->starts_at->timezone(config('operations.display_timezone'))->toDateString();
            $this->until = $shift->ends_at->timezone(config('operations.display_timezone'))->toDateString();
        }
    }

    private function access(): void
    {
        $actor = User::findOrFail(auth()->id());
        if ($this->personal) {
            OperationsAccess::own($actor, $actor->id);
        } else {
            OperationsAccess::authorize($actor, $this->mode === 'monitor' ? 'operations.manage' : 'operations.inbox.view');
        }
        OperationsAccess::requireReady();
    }

    public function setTab(string $tab): void
    {
        $this->access();
        abort_unless(in_array($tab, $this->mode === 'monitor' ? ['board', 'profiles'] : ['inbox', 'reminders'], true), 422);
        if ($tab === 'reminders') {
            abort_unless(app(OperationsReminderService::class)->ready(), 503);
            if (! $this->personal) {
                OperationsAccess::authorize(auth()->user(), 'employees.master-data.edit');
            }
        }
        if ($tab === 'profiles') {
            // „Toleranzen“ sind Einstellungen und keine eigene Ansicht: Der Dienststand bleibt stehen,
            // die Profile öffnen sich im Seitenpanel. Verweise auf den früheren Bereich landen ebenfalls dort.
            $this->tab = 'board';
            $this->resetPage();
            $this->openProfiles();

            return;
        }
        $this->tab = $tab;
        $this->resetPage();
    }

    public function openProfiles(): void
    {
        $this->access();
        abort_unless($this->mode === 'monitor' && $this->tab === 'board', 422);
        abort_unless(app(OperationsDutyMonitorService::class)->ready(), 503);
        app(PersonnelScopeService::class)->authorizeGlobal(auth()->user(), 'operations.rules.manage');
        $this->reset(['formOpen', 'recordId', 'revision', 'form', 'dutyOpen', 'dutyId']);
        $this->resetValidation();
        $this->profilesOpen = true;
    }

    public function closeProfiles(): void
    {
        $this->reset(['profilesOpen', 'formOpen', 'recordId', 'revision', 'form']);
        $this->resetValidation();
    }

    /** Zurück vom Bearbeiten zur Liste der Profile, ohne das Seitenpanel zu schließen. */
    public function cancelForm(): void
    {
        $this->reset(['formOpen', 'recordId', 'revision', 'subjectId', 'form']);
        $this->resetValidation();
    }

    /** „Details“ einer Zeile: Dienst, Meldungen und nächste Schritte im Seitenpanel. */
    public function openDuty(int $assignmentId): void
    {
        $this->access();
        abort_unless(! $this->personal && $this->mode === 'monitor' && $this->tab === 'board', 422);
        $this->reset(['profilesOpen', 'formOpen', 'recordId', 'revision', 'form']);
        $this->dutyId = $assignmentId;
        $this->dutyOpen = true;
    }

    public function closeDuty(): void
    {
        $this->reset(['dutyOpen', 'dutyId']);
    }

    /**
     * „Anrufen“ startet einen Sprachanruf über das Anruf-Modul der App. Ist die Person dort
     * nicht erreichbar, bleibt es bei einem Hinweis statt einer Fehlerseite.
     */
    public function callEmployee(int $userId)
    {
        $this->access();
        abort_unless(! $this->personal && $this->mode === 'monitor', 403);
        $viewer = auth()->user();
        abort_unless($viewer->isAdmin() || $viewer->hasRbacPermission('calls.start'), 403);
        if ($this->callableIds(collect([$userId]))->isEmpty()) {
            $this->dispatch('swal:toast', type: 'error', text: 'Diese Person ist über die App nicht erreichbar.');

            return null;
        }

        return $this->startDirectCall($userId, 'voice');
    }

    /** Personen, die der Anmeldende über die App anrufen darf. */
    private function callableIds(Collection $userIds): Collection
    {
        $viewer = auth()->user();
        $userIds = $userIds->filter()->unique()->reject(fn ($id) => (int) $id === (int) $viewer->id);
        if ($this->personal || $userIds->isEmpty() || ! ($viewer->isAdmin() || $viewer->hasRbacPermission('calls.start'))) {
            return collect();
        }

        return User::with('currentTeam')->where('status', true)->whereIn('id', $userIds)->get()
            ->filter(fn (User $user) => $user->isAdmin() || $user->hasRbacPermission('calls.join'))->pluck('id');
    }

    protected function pageResetProperties(): array
    {
        return ['search', 'from', 'until'];
    }

    public function openItem(string $id): void
    {
        $this->access();
        if ($this->decidesHere($id)) {
            $item = app(UnifiedOperationsInboxService::class)->items(auth()->user())->firstWhere('id', $id);
            abort_unless($item, 404);
            $this->showDecision($item);

            return;
        }
        $this->openItemPage($id);
    }

    /** Sprung in das zuständige Modul – für alles, was mehr als Freigeben oder Ablehnen braucht. */
    public function openItemPage(string $id): void
    {
        $this->access();
        $url = app(UnifiedOperationsInboxService::class)->destination($id, auth()->user(), $this->personal);
        // Aus der Arbeitsliste der Disposition führt der Seitenkopf des Ziels wieder hierher zurück.
        if (! $this->personal && $this->mode === 'inbox') {
            $url .= (str_contains($url, '?') ? '&' : '?').'back=attention';
        }
        $this->redirect($url, navigate: true);
    }

    public function closeDecision(): void
    {
        $this->access();
        $this->decisionOpen = false;
        $this->decisionId = $this->decisionRevision = null;
        $this->decisionNote = '';
        $this->resetErrorBag(['decisionNote', 'decision']);
    }

    /**
     * Gibt den offenen Eintrag frei oder lehnt ihn ab. Rechte, Zuständigkeit und Bearbeitungsstand
     * prüfen die Dienste der Module selbst; hier fällt nur die Wahl. Danach rückt der nächste Eintrag nach.
     */
    public function decide(bool $approve): void
    {
        $this->access();
        abort_unless($this->decisionOpen && $this->decisionId !== null && $this->decidesHere($this->decisionId), 422);
        $actor = auth()->user();
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $id = $this->decisionId;
        $list = $this->inboxList($actor, $zone);
        $item = app(UnifiedOperationsInboxService::class)->items($actor)->firstWhere('id', $id);
        if (! $item) {
            $this->closeDecision();
            session()->flash('operations.saved', 'Der Eintrag wurde bereits bearbeitet.');

            return;
        }
        $time = str_starts_with($id, 'time-');
        $note = trim($this->decisionNote);
        $this->resetErrorBag(['decisionNote', 'decision']);
        if (! $approve && mb_strlen($note) < 5) {
            $this->addError('decisionNote', $time ? 'Bitte begründen Sie die Rückgabe (mindestens 5 Zeichen).' : 'Bitte begründen Sie die Ablehnung (mindestens 5 Zeichen).');

            return;
        }
        try {
            if ($time) {
                app(WorkTimeService::class)->review((int) $item->record_id, (int) $this->decisionRevision, $approve, $note, $actor);
            } else {
                app(PersonnelWorkflowService::class)->absence(AbsenceRequest::findOrFail($item->record_id), (int) $this->decisionRevision, $approve ? 'approve' : 'reject', $note, $actor);
            }
        } catch (ValidationException $exception) {
            // Meldungen der Dienste gehören ins Fenster: zur Begründung oder zur Entscheidung.
            foreach ($exception->errors() as $key => $messages) {
                $this->addError($key === 'note' ? 'decisionNote' : 'decision', $messages[0]);
            }

            return;
        }
        $subject = filled($item->subject ?? null) ? ' · '.$item->subject : '';
        session()->flash('operations.saved', ($time ? ($approve ? 'Zeitmeldung freigegeben' : 'Zeitmeldung zur Korrektur zurückgegeben') : (($item->title ?? 'Antrag').($approve ? ' freigegeben' : ' abgelehnt'))).$subject.'.');
        // Nächster Eintrag derselben Sicht: der folgende, sonst der erste verbliebene.
        $ids = $list->pluck('id')->filter(fn ($entry) => $this->decidesHere((string) $entry))->values();
        $position = $ids->search($id);
        $next = $position === false ? null : ($ids->get($position + 1) ?? $ids->reject(fn ($entry) => $entry === $id)->first());
        $nextItem = $next ? app(UnifiedOperationsInboxService::class)->items($actor)->firstWhere('id', $next) : null;
        $nextItem ? $this->showDecision($nextItem) : $this->closeDecision();
    }

    /** Nur die Arbeitsliste der Disposition entscheidet am Ort – und nur Freigaben ohne weitere Angaben. */
    private function decidesHere(string $id): bool
    {
        return ! $this->personal && $this->mode === 'inbox'
            && (str_starts_with($id, 'absence-') || str_starts_with($id, 'approval-') || str_starts_with($id, 'time-'));
    }

    private function showDecision(object $item): void
    {
        $this->decisionId = (string) $item->id;
        $this->decisionRevision = (int) ($item->revision ?? 1);
        $this->decisionNote = '';
        $this->resetErrorBag(['decisionNote', 'decision']);
        $this->decisionOpen = true;
    }

    /** Die Arbeitsliste so, wie sie gerade gefiltert und durchsucht ist. */
    private function inboxList(User $actor, string $zone): Collection
    {
        $today = now($zone)->toDateString();
        $needle = mb_strtolower(mb_substr($this->search, 0, 100));

        return app(UnifiedOperationsInboxService::class)->items($actor)
            ->filter(fn ($row) => $needle === '' || str_contains(mb_strtolower(($row->title ?? '').' '.($row->subject ?? '')), $needle))
            ->filter(fn ($row) => $this->inboxMatches($row, $this->inboxFilter, $today, $zone))
            ->values();
    }

    /**
     * Was im Entscheidungsfenster steht: worum es geht, wen es betrifft, und was der Freigabe im Weg steht.
     * Der Eintrag stammt aus der eigenen Arbeitsliste – wer ihn dort nicht sieht, bekommt hier nichts.
     */
    private function decisionContext(Collection $inbox, Collection $visible, string $zone): ?array
    {
        $item = $inbox->firstWhere('id', $this->decisionId);
        if (! $item) {
            return null;
        }
        $ids = $visible->pluck('id')->filter(fn ($entry) => $this->decidesHere((string) $entry))->values();
        $position = $ids->search($item->id);
        $base = ['id' => (string) $item->id, 'person' => $item->subject ?: '—', 'position' => $position === false ? null : $position + 1, 'total' => $ids->count(), 'hints' => [], 'duties' => []];
        if (str_starts_with((string) $item->id, 'time-')) {
            $entry = WorkTimeEntry::with('user')->find($item->record_id);
            if (! $entry) {
                return null;
            }
            $start = $entry->starts_at->setTimezone($zone);
            $end = $entry->ends_at?->setTimezone($zone);

            return ['kind' => 'time', 'eyebrow' => 'Zeitfreigabe', 'title' => $entry->contextLabel(), 'person' => $entry->user?->name ?? $base['person'],
                'rows' => array_filter([
                    'Mitarbeiter' => $entry->user?->name,
                    'Dienst' => $entry->contextLabel(),
                    'Zeit' => $start->format('d.m.Y H:i').' – '.($end ? ($end->isSameDay($start) ? $end->format('H:i') : $end->format('d.m.Y H:i')) : 'offen'),
                    'Pause' => OperationsDutyMonitorService::duration(intdiv((int) $entry->pause_seconds, 60)),
                    'Arbeitszeit' => $end ? OperationsDutyMonitorService::duration(intdiv($entry->netSeconds(), 60)) : null,
                    'Notiz' => $entry->note,
                ], fn ($value) => filled($value)),
                'hints' => array_map(fn ($warning) => $warning.' – die Freigabe braucht eine Begründung.', app(WorkTimeService::class)->warnings($entry)),
                'approve' => 'Freigeben', 'reject' => 'Zurückgeben', 'note_label' => 'Begründung', 'note_hint' => 'Pflicht bei Rückgabe und bei Abweichungen.'] + $base;
        }
        $request = AbsenceRequest::with('user')->find($item->record_id);
        if (! $request) {
            return null;
        }
        $kind = ['vacation' => 'Urlaub', 'unavailable' => 'Nicht verfügbar', 'other' => 'Abwesenheit', 'sick' => 'Krankmeldung'][$request->kind] ?? 'Abwesenheit';
        $start = $request->starts_at->setTimezone($request->timezone ?: $zone);
        $end = $request->ends_at->setTimezone($request->timezone ?: $zone);
        // Ganztägige Zeiträume als Datum: das Ende um Mitternacht gehört noch zum Vortag.
        $allDay = $start->format('H:i') === '00:00' && in_array($end->format('H:i'), ['00:00', '23:59'], true);
        $lastDay = $allDay && $end->format('H:i') === '00:00' && $end->greaterThan($start) ? $end->subDay() : $end;
        $period = $allDay
            ? ($start->isSameDay($lastDay) ? $start->format('d.m.Y') : $start->format('d.m.Y').' – '.$lastDay->format('d.m.Y')).' · '.(($days = (int) $start->startOfDay()->diffInDays($lastDay->startOfDay()) + 1) === 1 ? '1 Tag' : $days.' Tage')
            : $start->format('d.m.Y H:i').' – '.($end->isSameDay($start) ? $end->format('H:i') : $end->format('d.m.Y H:i'));
        $duties = ShiftAssignment::blocking()->where('user_id', $request->user_id)
            ->whereHas('shift', fn ($query) => $query->notCancelled()->during($request->starts_at, $request->ends_at))->with('shift')->limit(6)->get()
            ->map(fn ($assignment) => $assignment->shift->title.' · '.$assignment->shift->starts_at->setTimezone($zone)->format('d.m. H:i').' – '.$assignment->shift->ends_at->setTimezone($zone)->format('H:i'))->all();
        $balance = null;
        if ($request->kind === 'vacation') {
            $account = app(WorkforceAccountService::class)->vacationBalance((int) $request->user_id, now($zone));
            if ($account['configured'] && $account['available'] !== null) {
                $balance = ($account['unit'] === 'minutes'
                    ? OperationsDutyMonitorService::duration((int) $account['available'])
                    // Tage führt das Konto in Hundertsteln (wie die Kontenübersicht): 2800 = 28 Tage, 2850 = 28,5 Tage.
                    : rtrim(rtrim(number_format($account['available'] / 100, 2, ',', '.'), '0'), ',').' Tage').' verfügbar';
            }
        }

        return ['kind' => 'absence', 'eyebrow' => 'Abwesenheitsfreigabe', 'title' => $kind, 'person' => $request->user?->name ?? $base['person'],
            'rows' => array_filter([
                'Mitarbeiter' => $request->user?->name,
                'Art' => $kind.((float) ($request->vacation_fraction ?? 1) === 0.5 ? ' (halber Tag)' : ''),
                'Zeitraum' => $period,
                'Urlaubskonto' => $balance,
                'Notiz' => $request->note,
            ], fn ($value) => filled($value)),
            'duties' => $duties,
            'hints' => $duties ? ['Im Zeitraum sind Dienste zugewiesen. Sie müssen vor der Freigabe umgeplant werden.'] : [],
            'approve' => 'Freigeben', 'reject' => 'Ablehnen', 'note_label' => 'Begründung', 'note_hint' => 'Pflicht beim Ablehnen.'] + $base;
    }

    public function markRead(int $id, int $revision): void
    {
        $this->access();
        app(OperationsReminderService::class)->markRead($id, $revision, auth()->user());
    }

    public function refreshReminders(): void
    {
        $this->access();
        abort_unless($this->personal, 403);
        app(OperationsReminderService::class)->syncUser(auth()->user());
    }

    #[On('personal-request-answered')]
    public function refreshPersonalRequests(): void
    {
        $this->access();
        if (! $this->personal || $this->mode !== 'inbox' || $this->tab !== 'inbox') {
            $this->skipRender();

            return;
        }
        $this->resetPage();
    }

    public function edit(?int $id = null): void
    {
        $this->access();
        $profiles = $this->mode === 'monitor' && $this->profilesOpen;
        abort_unless($profiles || $this->tab === 'reminders', 422);
        $this->recordId = $id;
        $this->revision = null;
        $this->subjectId = $this->personal ? auth()->id() : null;
        if ($profiles) {
            abort_unless(app(OperationsDutyMonitorService::class)->ready(), 503);
            app(PersonnelScopeService::class)->authorizeGlobal(auth()->user(), 'operations.rules.manage');
            $this->form = ['name' => '', 'start_grace_minutes' => 5, 'end_grace_minutes' => 15, 'responsible_user_id' => auth()->id(), 'auto_cases' => false, 'is_active' => false];
            if ($id) {
                $record = OperationsMonitorProfile::findOrFail($id);
                $this->revision = $record->revision;
                $this->form = $record->only(array_keys($this->form));
            }
        } else {
            if (! $this->personal) {
                app(PersonnelScopeService::class)->visibleUserIds(auth()->user(), 'employees.master-data.edit');
            }
            $this->form = ['user_id' => $this->subjectId, 'kind' => 'punch_start', 'lead_minutes' => 30, 'quiet_from' => '', 'quiet_until' => '', 'timezone' => config('operations.display_timezone', 'Europe/Berlin'), 'is_active' => false];
            if ($id) {
                $query = OperationsReminderPreference::query();
                if ($this->personal) {
                    $query->where('user_id', auth()->id());
                } else {
                    app(PersonnelScopeService::class)->applyRelatedQuery($query, auth()->user(), 'employees.master-data.edit');
                }
                $record = $query->findOrFail($id);
                $this->subjectId = $record->user_id;
                $this->revision = $record->revision;
                $this->form = $record->only(array_keys($this->form));
            }
        }
        $this->formOpen = true;
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->access();
        if ($this->mode === 'monitor' && $this->profilesOpen) {
            app(OperationsDutyMonitorService::class)->saveProfile($this->form, auth()->user(), $this->recordId, $this->revision);
        } else {
            abort_unless($this->tab === 'reminders', 422);
            $this->validate(['form.user_id' => 'required|integer|exists:users,id']);
            $target = User::where('role', 'staff')->where('status', true)->findOrFail($this->personal ? auth()->id() : ($this->subjectId ?? $this->form['user_id']));
            app(OperationsReminderService::class)->savePreference($target, $this->form, auth()->user(), $this->recordId, $this->revision);
        }
        $this->reset(['formOpen', 'recordId', 'revision', 'subjectId', 'form']);
        session()->flash('operations.saved', 'Gespeichert.');
    }

    public function escalate(int $assignmentId, int $planRevision): void
    {
        $this->access();
        abort_unless(! $this->personal && $this->mode === 'monitor', 403);
        $case = app(OperationsDutyMonitorService::class)->escalate($assignmentId, $planRevision, auth()->user());
        session()->flash('operations.saved', $case->wasRecentlyCreated ? 'Prüffall #'.$case->id.' angelegt.' : 'Prüffall #'.$case->id.' besteht bereits.');
    }

    /** Einträge der Arbeitsliste je Filter-Marke. */
    private function inboxMatches(object $item, string $filter, string $today, string $zone): bool
    {
        // Eingänge: Posteingang der Disposition und Anfragen aus dem Kundenportal.
        $intake = ($item->module ?? '') === 'ai-intake' || str_starts_with((string) $item->id, 'portal-');

        return match ($filter) {
            'due' => $item->due_at !== null && $item->due_at->setTimezone($zone)->toDateString() <= $today,
            'no_due' => $item->due_at === null,
            'intake' => $intake,
            'approvals' => ! $intake && in_array((string) $item->status, ['pending', 'requested', 'submitted', 'review', 'needs_review'], true),
            default => true,
        };
    }

    /**
     * „Jetzt handeln“: fehlende Meldungen, offene Störungen und wartende Übernahmen an einer Stelle.
     *
     * @return array{total: int, entries: array<int, array<string, mixed>>}
     */
    private function actNow(Collection $board, User $actor, string $zone): array
    {
        $entries = [];
        $missing = $board->whereIn('state', OperationsDutyMonitorService::ACTION_STATES)->values();
        foreach ($missing->take(4) as $row) {
            $entries[] = ['type' => 'duty', 'tone' => 'red', 'icon' => 'fa-user-clock', 'title' => $row->status, 'subject' => trim($row->user_name.' · '.$row->title, ' ·'), 'meta' => $row->remaining, 'row' => $row];
        }
        $total = $missing->count();
        $views = WorkforcePlanningSchema::ready() ? OperationsPages::views($actor, 'duty') : [];
        if (isset($views['cases'])) {
            $cases = StaffingCase::whereIn('status', ['open', 'escalated'])->with('shift')->orderBy('due_at');
            $total += (clone $cases)->count();
            foreach ($cases->limit(3)->get() as $case) {
                $overdue = $case->due_at->isPast();
                $entries[] = ['type' => 'link', 'tone' => $overdue ? 'red' : 'amber', 'icon' => 'fa-exclamation-triangle',
                    'title' => 'Störung: '.(['failure' => 'Ausfall', 'relief' => 'Ablösung', 'reserve' => 'Bereitschaft', 'callout' => 'Abruf'][$case->kind] ?? 'Prüffall'),
                    'subject' => $case->shift?->title ?: 'Dienst nicht verfügbar',
                    'meta' => ($overdue ? 'Frist überschritten · ' : 'Frist ').$case->due_at->setTimezone($zone)->format('d.m. H:i'),
                    'action' => 'Bearbeiten', 'url' => OperationsPages::url('duty', ['view' => 'cases', 'record_type' => 'staffing-case', 'record' => $case->id])];
            }
        }
        if (isset($views['transfers'])) {
            $transfers = ShiftTransferRequest::where('status', 'pending')->with(['source.shift', 'source.user', 'targetUser'])->orderBy('created_at');
            $total += (clone $transfers)->count();
            foreach ($transfers->limit(3)->get() as $transfer) {
                $entries[] = ['type' => 'link', 'tone' => 'blue', 'icon' => 'fa-exchange-alt',
                    'title' => ($transfer->target_assignment_id ? 'Tausch' : 'Übernahme').': Freigabe ausstehend',
                    'subject' => trim(($transfer->source?->user?->name ?? '—').' → '.($transfer->targetUser?->name ?? '—')),
                    'meta' => $transfer->source?->shift?->title,
                    'action' => 'Prüfen', 'url' => OperationsPages::url('duty', ['view' => 'transfers', 'record_type' => 'shift-transfer', 'record' => $transfer->id])];
            }
        }

        return ['total' => $total, 'entries' => $entries];
    }

    public function render()
    {
        $this->access();
        $actor = auth()->user();
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $today = now($zone)->toDateString();
        $preferencesReady = app(OperationsReminderService::class)->ready();
        $profilesReady = app(OperationsDutyMonitorService::class)->ready();
        $periodError = $this->tab === 'board' ? OperationsDutyMonitorService::periodError($this->from, $this->until) : null;
        $items = match ($this->tab) {
            'inbox' => app(UnifiedOperationsInboxService::class)->items($actor, $this->personal),
            'board' => $periodError ? collect() : app(OperationsDutyMonitorService::class)->board($actor, $this->from, $this->until)->map(fn ($row) => (object) (['id' => (int) $row['assignment_id']] + $row)),
            'reminders' => $preferencesReady ? ($this->personal ? OperationsReminderPreference::where('user_id', $actor->id) : app(PersonnelScopeService::class)->applyRelatedQuery(OperationsReminderPreference::query(), $actor, 'employees.master-data.edit'))->orderBy('kind')->get() : collect(),
            default => collect(),
        };
        if ($this->shiftId && $this->tab === 'board') {
            $items = $items->filter(fn ($item) => (int) ($item->shift_id ?? 0) === $this->shiftId);
        }
        $canCreateCase = $this->tab === 'board' && $profilesReady && WorkforcePlanningSchema::ready();
        $canManageProfiles = $this->mode === 'monitor' && $profilesReady && $actor->can('operations.rules.manage');
        // „Jetzt handeln“ und das Detail-Panel zeigen die Lage des Zeitraums, unabhängig von Suche und Filter.
        $actNow = $this->tab === 'board' && ! $periodError ? $this->actNow($items, $actor, $zone) : ['total' => 0, 'entries' => []];
        $duty = $this->tab === 'board' && $this->dutyOpen && $this->dutyId ? $items->firstWhere('assignment_id', $this->dutyId) : null;
        $inbox = $this->tab === 'inbox' ? $items : collect();
        if (filled($this->search)) {
            $items = $items->filter(fn ($row) => str_contains(mb_strtolower(($row->title ?? $row->name ?? OperationsReminderService::KINDS[$row->kind] ?? '').' '.($row->subject ?? $row->user_name ?? '')), mb_strtolower(mb_substr($this->search, 0, 100))));
        }
        $dutyCounts = $summary = $inboxCounts = [];
        if ($this->tab === 'board') {
            $summary = OperationsDutyMonitorService::summary($items);
            $dutyCounts = ['all' => $items->count(), 'overdue' => $summary['start_missing'] + $summary['end_overdue'] + $summary['review'],
                'running' => $summary['running'], 'planned' => $summary['planned'], 'ended' => $summary['ended']];
            $items = match ($this->dutyFilter) {
                'all' => $items,
                'overdue' => $items->whereIn('state', OperationsDutyMonitorService::ACTION_STATES),
                default => $items->where('bucket', $this->dutyFilter),
            };
        } elseif ($this->tab === 'inbox' && ! $this->personal) {
            foreach (array_keys(self::INBOX_FILTERS) as $key) {
                $inboxCounts[$key] = $items->filter(fn ($item) => $this->inboxMatches($item, $key, $today, $zone))->count();
            }
            $items = $items->filter(fn ($item) => $this->inboxMatches($item, $this->inboxFilter, $today, $zone));
        }
        $decision = $this->decisionOpen && $this->decisionId !== null && $this->decidesHere($this->decisionId) ? $this->decisionContext($inbox, $items, $zone) : null;
        $decidesHere = ! $this->personal && $this->mode === 'inbox';
        $items = $items->map(function ($item) {
            $item->view_tab = $this->tab;

            return $item;
        });
        $page = $this->getPage();
        $items = new LengthAwarePaginator($items->forPage($page, 25)->values(), $items->count(), 25, $page, ['path' => request()->url()]);
        $caseRows = $items->getCollection()->concat(collect($actNow['entries'])->pluck('row')->filter())->concat($duty ? [$duty] : []);
        $pageCases = $canCreateCase ? app(OperationsDutyMonitorService::class)->casesForPage($caseRows) : collect();
        $callableIds = $this->tab === 'board' ? $this->callableIds($caseRows->pluck('user_id')) : collect();
        $users = $this->personal || $this->tab !== 'reminders' || ! $this->formOpen ? collect() : ($actor->can('employees.master-data.edit') ? app(PersonnelScopeService::class)->applyUsers(User::where('role', 'staff')->where('status', true), $actor, 'employees.master-data.edit')->orderBy('name')->get(['id', 'name']) : collect());
        $showProfiles = $this->profilesOpen && $canManageProfiles;
        $profiles = $showProfiles ? OperationsMonitorProfile::orderBy('is_active', 'desc')->orderBy('name')->get() : collect();
        $managers = $showProfiles && $this->formOpen ? User::where('status', true)->get(['id', 'name', 'role', 'status', 'current_team_id'])->filter(fn ($user) => $user->can('operations.manage')) : collect();

        return view('livewire.operations.attention-center', compact('items', 'users', 'managers', 'preferencesReady', 'profilesReady', 'dutyCounts', 'summary', 'inboxCounts', 'periodError', 'canCreateCase', 'canManageProfiles', 'pageCases', 'callableIds', 'decision', 'decidesHere', 'actNow', 'duty', 'profiles', 'showProfiles', 'zone', 'today'));
    }
}
