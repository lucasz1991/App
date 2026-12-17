<?php

namespace App\Livewire\Operations;

use App\Models\AvailabilityPeriod;
use App\Models\EmployeeAvailability;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftOffer;
use App\Models\ShiftTransferRequest;
use App\Models\StaffingCase;
use App\Models\User;
use App\Models\WorkforcePool;
use App\Services\Operations\StaffEligibilityService;
use App\Services\Operations\WorkforcePlanningService;
use App\Support\Operations\DutyPeriodLabel;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\WorkforcePlanningSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class WorkforcePlanning extends Component
{
    use WithPagination;

    #[Locked]
    public bool $personal = false;

    #[Locked]
    public string $tab = 'wishes';

    #[Locked]
    public string $modal = '';

    #[Locked]
    public ?int $recordId = null;

    #[Locked]
    public ?int $revision = null;

    #[Locked]
    public ?int $planRevision = null;

    /** Datensatz, an dem planRevision gelesen wurde (Dienst im Angebot, eigene Zuweisung bei der Übergabe). */
    #[Locked]
    public ?int $planSubjectId = null;

    /** Gewählter Tauschdienst samt Planstand; beides führt der Server, nie das Formular. */
    #[Locked]
    public ?int $swapAssignmentId = null;

    #[Locked]
    public ?int $swapPlanRevision = null;

    public bool $formOpen = false;

    public array $form = [];

    #[Locked]
    public bool $embedded = false;

    public function mount(bool $personal = false, string $tab = '', bool $embedded = false, array $context = []): void
    {
        $this->personal = $personal;
        $this->access();
        $this->embedded = $embedded;
        if ($tab !== '') {
            $this->setTab($tab);
        }
        if (isset($context['record'])) {
            $type = $context['record_type'] ?? '';
            $kind = match (true) {
                $this->tab === 'cases' && $type === 'staffing-case' => 'case',
                $this->tab === 'periods' && $type === 'availability-period' => 'period',
                $this->tab === 'transfers' && $type === 'shift-transfer' => 'review-transfer',
                default => abort(404),
            };
            if ($kind === 'review-transfer') {
                // Direktsprung aus der Leitstelle. Die Rechte prüft edit() wie beim Klick in der Liste;
                // eine unbekannte oder bereits entschiedene Übergabe zeigt still nur die Liste.
                abort_if($this->personal, 403);
                $record = ShiftTransferRequest::find((int) $context['record']);
                if (! $record || $record->status !== 'pending') {
                    return;
                }
            } else {
                $record = ($kind === 'case' ? StaffingCase::query() : AvailabilityPeriod::query())->findOrFail((int) $context['record']);
                abort_if(isset($context['shift']) && (int) ($record->shift_id ?? 0) !== (int) $context['shift'], 404);
            }
            abort_if(isset($context['revision']) && (int) $record->revision !== (int) $context['revision'], 409, 'Der Vorgang wurde geändert.');
            $this->edit($kind, $record->id);
        }
    }

    private function access(): void
    {
        $actor = auth()->user();
        abort_unless($actor, 403);
        if ($this->personal) {
            OperationsAccess::own($actor, $actor->id);
        } else {
            OperationsAccess::authorize($actor, 'operations.manage');
        }
        WorkforcePlanningSchema::requireReady();
    }

    public function setTab(string $tab): void
    {
        $this->access();
        abort_unless(in_array($tab, $this->personal ? ['wishes', 'offers', 'transfers'] : ['pools', 'wishes', 'periods', 'offers', 'transfers', 'cases'], true), 422);
        $this->tab = $tab;
        $this->resetPage();
    }

    public function edit(string $kind, ?int $id = null): void
    {
        $this->access();
        abort_unless(in_array($kind, $this->personal ? ['wish', 'transfer'] : ['pool', 'period', 'offer', 'case', 'review-transfer'], true), 403);
        $record = null;
        if ($id) {
            $record = match ($kind) {
                'wish' => EmployeeAvailability::where('user_id', auth()->id())->findOrFail($id),
                'pool' => WorkforcePool::findOrFail($id),
                'period' => AvailabilityPeriod::findOrFail($id),
                'case' => StaffingCase::findOrFail($id),
                'review-transfer' => ShiftTransferRequest::findOrFail($id),
                default => abort(422),
            };
        }
        if ($kind === 'review-transfer') {
            abort_unless($record, 422);
            if ($record->status !== 'pending') {
                throw ValidationException::withMessages(['workflow' => 'Anfrage wurde bereits bearbeitet.']);
            }
        }
        $this->modal = $kind;
        $this->recordId = $id;
        $this->revision = null;
        $this->planRevision = null;
        $this->planSubjectId = null;
        $this->swapAssignmentId = null;
        $this->swapPlanRevision = null;
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $this->form = match ($kind) {
            'wish' => ['kind' => 'available', 'from' => now($zone)->toDateString(), 'until' => now($zone)->toDateString(), 'weekdays' => [1, 2, 3, 4, 5, 6, 7], 'whole_day' => true, 'start_time' => '', 'end_time' => '', 'timezone' => $zone, 'availability_period_id' => '', 'preferred_pool_id' => '', 'note' => '', 'late_reason' => ''],
            'pool' => ['name' => '', 'kind' => 'regular', 'location_name' => '', 'responsible_id' => '', 'is_active' => true, 'user_ids' => []],
            'period' => ['name' => '', 'from' => now($zone)->toDateString(), 'until' => now($zone)->addWeek()->toDateString(), 'due_at' => now($zone)->addDay()->format('Y-m-d\TH:i'), 'timezone' => $zone],
            'offer' => ['shift_id' => '', 'user_ids' => [], 'expires_at' => now($zone)->addDay()->format('Y-m-d\TH:i'), 'timezone' => $zone],
            'transfer' => ['source_id' => '', 'target_user_id' => '', 'target_id' => '', 'note' => ''],
            // Die Zeitzone liegt eingeklappt unter „Weitere Angaben“ und ist deshalb immer vorbelegt.
            'case' => ['shift_id' => '', 'shift_assignment_id' => '', 'kind' => 'failure', 'responsible_id' => auth()->id(), 'due_at' => now($zone)->addHour()->format('Y-m-d\TH:i'), 'timezone' => $zone, 'note' => ''],
            // Freigeben oder Ablehnen kommt als Knopf (decideTransfer), nicht als Formularfeld.
            default => ['note' => ''],
        };
        if ($record) {
            $this->revision = $record->revision;
            if (in_array($kind, ['wish', 'pool', 'period'], true)) {
                foreach (array_keys($this->form) as $key) {
                    if (in_array($key, ['from', 'until'], true)) {
                        $this->form[$key] = $record->$key->toDateString();
                    } elseif ($key === 'due_at') {
                        $this->form[$key] = $record->due_at->setTimezone($record->timezone)->format('Y-m-d\TH:i');
                    } elseif ($key === 'user_ids') {
                        $this->form[$key] = $record->users()->pluck('users.id')->all();
                    } else {
                        $this->form[$key] = $record->$key ?? ($this->form[$key] ?? '');
                    }
                }
            } elseif ($kind === 'case') {
                $this->form = ['note' => '', 'action' => 'contact', 'user_id' => '', 'channel' => 'phone', 'handed_over_at' => '', 'timezone' => $zone];
            }
        }
        $this->formOpen = true;
        $this->resetValidation();
    }

    public function updatedForm($value, ?string $key = null): void
    {
        $this->access();
        if ($key === null) {
            // Das Formular wurde als Ganzes ersetzt: gemerkte Planstände gelten nicht mehr.
            $this->planRevision = $this->planSubjectId = $this->swapAssignmentId = $this->swapPlanRevision = null;
        } elseif ($key === 'shift_id' && ! $this->personal && $this->modal === 'offer') {
            $shift = filled($value) ? Shift::findOrFail((int) $value) : null;
            $this->planRevision = $shift?->revision;
            $this->planSubjectId = $shift?->id;
            $this->form['user_ids'] = [];
        } elseif ($key === 'shift_id' && ! $this->personal && $this->modal === 'case' && ! $this->recordId) {
            // Die betroffene Zuweisung gehört immer zum gewählten Dienst.
            $this->form['shift_assignment_id'] = '';
        } elseif ($key === 'source_id' && $this->personal && $this->modal === 'transfer') {
            $source = filled($value) ? ShiftAssignment::where('user_id', auth()->id())->findOrFail((int) $value) : null;
            $this->planRevision = $source?->plan_revision;
            $this->planSubjectId = $source?->id;
            if ($this->swapAssignmentId && ! $this->swapAssignments()->contains('id', $this->swapAssignmentId)) {
                $this->clearSwap();
            }
        } elseif ($key === 'target_user_id' && $this->personal && $this->modal === 'transfer') {
            $this->clearSwap();
        } elseif ($key === 'target_id' && $this->personal && $this->modal === 'transfer') {
            $swap = filled($value) ? $this->swapAssignments()->firstWhere('id', (int) $value) : null;
            if (filled($value) && ! $swap) {
                $this->clearSwap();
                throw ValidationException::withMessages(['form.target_id' => 'Dieser Dienst steht für einen Tausch nicht zur Auswahl.']);
            }
            // Der Planstand wird beim Auswählen gemerkt und beim Absenden serverseitig geprüft.
            $this->swapAssignmentId = $swap?->id;
            $this->swapPlanRevision = $swap?->plan_revision;
        }
    }

    private function clearSwap(): void
    {
        $this->form['target_id'] = '';
        $this->swapAssignmentId = null;
        $this->swapPlanRevision = null;
    }

    /**
     * Dienste, die die gewählte Person tauschen kann: bestätigt, veröffentlicht, unverändert
     * und in der Zukunft – dieselbe Menge, die requestTransfer() annimmt.
     */
    private function swapAssignments(): Collection
    {
        $targetUserId = (int) ($this->form['target_user_id'] ?? 0);
        if (! $this->personal || $this->modal !== 'transfer' || $targetUserId < 1 || $targetUserId === (int) auth()->id() || ! User::dutyStaff()->whereKey($targetUserId)->exists()) {
            return collect();
        }
        $sourceShiftId = filled($this->form['source_id'] ?? null) ? ShiftAssignment::where('user_id', auth()->id())->whereKey((int) $this->form['source_id'])->value('shift_id') : null;

        return ShiftAssignment::where('user_id', $targetUserId)->where('status', 'confirmed')
            ->when($sourceShiftId, fn ($q) => $q->where('shift_id', '!=', $sourceShiftId))
            ->whereHas('shift', fn ($q) => $q->notCancelled()->whereColumn('revision', 'published_revision')->where('published_revision', '>', 0)->where('starts_at', '>', now()->utc()))
            ->with(['shift', 'user'])->get()
            ->filter(fn (ShiftAssignment $assignment) => $assignment->plan_revision === $assignment->shift->published_revision)
            ->sortBy(fn (ShiftAssignment $assignment) => $assignment->shift->starts_at)->values();
    }

    /** Zuweisungen, die ein neuer Fall betreffen kann: die belegten Einsatzplätze des gewählten Dienstes. */
    private function caseAssignments(int $shiftId): Collection
    {
        return $shiftId < 1 ? collect() : ShiftAssignment::where('shift_id', $shiftId)->blocking()->with(['shift', 'user'])->orderBy('id')->get();
    }

    private function assignmentLabel(ShiftAssignment $assignment): string
    {
        return ($assignment->user?->name ?? 'Unbekannt').' · '.$assignment->shift->title.' · '.DutyPeriodLabel::make($assignment->shift->starts_at, $assignment->shift->ends_at, $assignment->shift->timezone);
    }

    /** Meldungen der Dienste an das passende Formularfeld hängen, damit sie dort erscheinen. */
    private function atFields(callable $work): mixed
    {
        try {
            return $work();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(function ($messages, $key) {
                $key = $key === 'ids' ? 'user_ids' : $key;

                return [array_key_exists(explode('.', $key)[0], $this->form) ? 'form.'.$key : $key => $messages];
            })->all());
        }
    }

    public function save(WorkforcePlanningService $service): void
    {
        $this->access();
        // Über Übergaben entscheiden ausschließlich die Knöpfe „Freigeben“ und „Ablehnen“ (decideTransfer).
        if ($this->modal === 'review-transfer') {
            return;
        }
        $data = $this->form;
        foreach (['availability_period_id', 'preferred_pool_id', 'responsible_id', 'target_id', 'shift_assignment_id', 'user_id'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === '') {
                $data[$key] = null;
            }
        }
        if ($this->personal) {
            if ($this->modal === 'wish') {
                $data['weekdays'] = array_map('intval', $data['weekdays']);
                $this->atFields(fn () => $service->saveWish($this->recordId, $this->revision, $data, auth()->user()));
            } elseif ($this->modal === 'transfer') {
                $this->validate(
                    ['form.source_id' => 'required|integer', 'form.target_user_id' => 'required|integer', 'form.note' => 'nullable|string|max:1000'],
                    ['form.source_id.*' => 'Bitte einen eigenen Dienst wählen.', 'form.target_user_id.*' => 'Bitte wählen, wer den Dienst übernimmt.', 'form.note.*' => 'Die Notiz darf höchstens 1000 Zeichen lang sein.'],
                );
                $source = ShiftAssignment::where('user_id', auth()->id())->findOrFail((int) $data['source_id']);
                abort_unless($this->planRevision !== null && $this->planSubjectId === $source->id, 422);
                $swapId = filled($data['target_id'] ?? null) ? (int) $data['target_id'] : null;
                // Der Tauschdienst muss zur Auswahl gehören; sein Planstand stammt vom Auswählen, nie aus dem Formular.
                if ($swapId !== null && ($this->swapAssignmentId !== $swapId || $this->swapPlanRevision === null || ! $this->swapAssignments()->contains('id', $swapId))) {
                    throw ValidationException::withMessages(['form.target_id' => 'Dieser Dienst steht für einen Tausch nicht zur Auswahl. Bitte neu wählen.']);
                }
                $this->atFields(fn () => $service->requestTransfer($source->id, $this->planRevision, (int) $data['target_user_id'], $swapId, $swapId ? $this->swapPlanRevision : null, $data['note'] ?? '', auth()->user()));
            } else {
                abort(403);
            }
        } else {
            if ($this->modal === 'offer' && ($this->planRevision === null || $this->planSubjectId !== (int) ($data['shift_id'] ?? 0))) {
                // Ohne gewählten Dienst gibt es keinen Planstand, gegen den das Angebot geprüft werden könnte.
                throw ValidationException::withMessages(['form.shift_id' => 'Bitte einen veröffentlichten Dienst wählen.']);
            }
            if ($this->modal === 'case' && ! $this->recordId && ($data['shift_assignment_id'] ?? null) !== null
                && ! $this->caseAssignments((int) ($data['shift_id'] ?? 0))->contains('id', (int) $data['shift_assignment_id'])) {
                throw ValidationException::withMessages(['form.shift_assignment_id' => 'Die gewählte Zuweisung gehört nicht zum Dienst.']);
            }
            $this->atFields(fn () => match ($this->modal) {
                'pool' => $service->savePool($this->recordId, $this->revision, $data, auth()->user()),
                'period' => $service->savePeriod($this->recordId, $this->revision, $data, auth()->user()),
                'offer' => $service->offer((int) $data['shift_id'], (int) $this->planRevision, array_map('intval', $data['user_ids']), $data['expires_at'], $data['timezone'], auth()->user()),
                'case' => $this->recordId ? $service->updateCase($this->recordId, $this->revision, $data['action'], $data, auth()->user()) : $service->openCase($data, auth()->user()),
                default => abort(422),
            });
        }
        $this->resetValidation();
        $this->formOpen = false;
        $this->dispatch('operations-plan-changed');
    }

    /** Entscheidung über eine Übergabe oder einen Tausch. Ablehnen verlangt eine Begründung. */
    public function decideTransfer(bool $approve, WorkforcePlanningService $service): void
    {
        $this->access();
        abort_unless(! $this->personal && $this->modal === 'review-transfer' && $this->recordId && $this->revision !== null, 403);
        $this->resetValidation();
        $this->validate(
            ['form.note' => ($approve ? 'nullable' : 'required|min:5').'|string|max:1000'],
            ['form.note.required' => 'Ablehnen geht nur mit Begründung.', 'form.note.min' => 'Die Begründung braucht mindestens 5 Zeichen.', 'form.note.max' => 'Die Begründung darf höchstens 1000 Zeichen lang sein.', 'form.note.string' => 'Die Begründung muss Text sein.'],
        );
        $this->atFields(fn () => $service->reviewTransfer($this->recordId, $this->revision, $approve, trim((string) ($this->form['note'] ?? '')), auth()->user()));
        $this->resetValidation();
        $this->formOpen = false;
        $this->dispatch('operations-plan-changed');
    }

    /** Kontext für den Prüfdialog: Dienst, Beteiligte, Notiz und das Ergebnis der vorhandenen Prüfungen. */
    private function transferReview(): ?array
    {
        if ($this->personal || ! $this->formOpen || $this->modal !== 'review-transfer' || ! $this->recordId) {
            return null;
        }
        $request = ShiftTransferRequest::with(['source.shift', 'source.user', 'target.shift', 'target.user', 'targetUser'])->find($this->recordId);
        if (! $request || ! $request->source?->shift) {
            return null;
        }
        $duty = fn (ShiftAssignment $assignment, ?User $taker, string $takerNote) => [
            'title' => $assignment->shift->title,
            'when' => DutyPeriodLabel::make($assignment->shift->starts_at, $assignment->shift->ends_at, $assignment->shift->timezone),
            'meta' => collect([$assignment->shift->role_name, $assignment->shift->location_name])->filter()->implode(' · '),
            'from' => $assignment->user, 'to' => $taker, 'toNote' => $takerNote,
        ];
        $swap = $request->target?->shift !== null;
        $duties = [$duty($request->source, $request->targetUser, $swap ? 'übernimmt · hat dem Tausch zugestimmt' : 'übernimmt · hat zugestimmt')];
        if ($swap) {
            $duties[] = $duty($request->target, $request->source->user, 'übernimmt im Gegenzug');
        }

        return [
            'swap' => $swap,
            'duties' => $duties,
            'note' => trim((string) $request->note),
            'requestedBy' => $request->source->user?->name,
            'requestedAt' => $request->created_at ? DutyPeriodLabel::moment($request->created_at) : null,
            // Wer selbst beteiligt ist, darf nicht entscheiden (reviewTransfer lehnt das ab).
            'ownRequest' => in_array((int) auth()->id(), [(int) $request->source->user_id, (int) $request->target_user_id], true),
            'checks' => app(WorkforcePlanningService::class)->transferReviewChecks($request, auth()->user()),
        ];
    }

    /** Kontext für die Bearbeitung eines Falls: Dienst, betroffene Person, Meldung und bisherige Kontakte. */
    private function caseContext(): ?array
    {
        if ($this->personal || ! $this->formOpen || $this->modal !== 'case' || ! $this->recordId) {
            return null;
        }
        $case = StaffingCase::with('shift')->find($this->recordId);
        if (! $case || ! $case->shift) {
            return null;
        }
        $zone = config('operations.display_timezone', 'Europe/Berlin');
        $affected = $case->shift_assignment_id ? ShiftAssignment::with('user')->find($case->shift_assignment_id) : null;
        $contacts = collect($case->contacts ?? [])->take(-5)->reverse()->values();
        $names = User::whereKey($contacts->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');

        return [
            'title' => $case->shift->title,
            'when' => DutyPeriodLabel::make($case->shift->starts_at, $case->shift->ends_at, $case->shift->timezone),
            'meta' => collect([$case->shift->role_name, $case->shift->location_name])->filter()->implode(' · '),
            'kind' => ['failure' => 'Ausfall', 'relief' => 'Ablösung', 'reserve' => 'Bereitschaft', 'callout' => 'Abruf'][$case->kind] ?? 'Fall',
            'status' => $case->status,
            'statusLabel' => ['open' => 'Offen', 'escalated' => 'Eskaliert', 'resolved' => 'Gelöst'][$case->status] ?? $case->status,
            'due' => DutyPeriodLabel::moment($case->due_at, $zone),
            'overdue' => $case->due_at->isPast() && $case->status !== 'resolved',
            'affected' => $affected?->user,
            'responsible' => User::find($case->responsible_id)?->name,
            'note' => trim((string) $case->note),
            'contacts' => $contacts->map(fn (array $contact) => [
                'at' => isset($contact['at']) ? DutyPeriodLabel::moment(\Carbon\CarbonImmutable::parse($contact['at']), $zone) : '',
                'who' => $names[$contact['user_id'] ?? 0] ?? null,
                'channel' => ['phone' => 'Telefon', 'email' => 'E-Mail', 'portal' => 'Portal', 'chat' => 'Chat'][$contact['channel'] ?? ''] ?? null,
                'note' => (string) ($contact['note'] ?? ''),
            ])->all(),
        ];
    }

    public function removeWish(WorkforcePlanningService $service): void
    {
        $this->access();
        abort_unless($this->personal && $this->modal === 'wish' && $this->recordId, 403);
        $service->removeWish($this->recordId, $this->revision, $this->form['late_reason'] ?? '', auth()->user());
        $this->formOpen = false;
    }

    public function offerResponse(int $id, int $revision, string $status, WorkforcePlanningService $service): void
    {
        $this->access();
        abort_unless($this->personal, 403);
        $service->respondOffer($id, $revision, $status, auth()->user());
    }

    public function reviewOffer(int $id, int $revision, bool $approve, WorkforcePlanningService $service): void
    {
        $this->access();
        abort_if($this->personal, 403);
        $service->reviewOffer($id, $revision, $approve, auth()->user());
        $this->dispatch('operations-plan-changed');
    }

    public function transferResponse(int $id, int $revision, string $action, WorkforcePlanningService $service): void
    {
        $this->access();
        abort_unless($this->personal && in_array($action, ['accept', 'decline', 'withdraw'], true), 403);
        if ($action === 'withdraw') {
            $service->withdrawTransfer($id, $revision, auth()->user());
        } else {
            $service->respondTransfer($id, $revision, $action === 'accept', auth()->user());
        }
    }

    public function render()
    {
        $this->access();
        $employeeId = auth()->id();
        $query = match ($this->tab) {
            'pools' => WorkforcePool::with('users')->withCount('users')->orderBy('name'),
            'wishes' => EmployeeAvailability::with('user')->when($this->personal, fn ($q) => $q->where('user_id', $employeeId))->orderByDesc('from'),
            'periods' => AvailabilityPeriod::orderByDesc('from'),
            'offers' => ShiftOffer::with(['shift.order', 'responses.user'])->when($this->personal, fn ($q) => $q->whereJsonContains('invited_user_ids', $employeeId)->whereHas('shift', fn ($q) => $q->whereColumn('revision', 'published_revision')->where('published_revision', '>', 0)->where('starts_at', '>', now()->utc())->whereNotIn('status', ['draft', 'cancelled', 'completed', 'in_progress'])))->latest(),
            'transfers' => ShiftTransferRequest::with(['source.shift', 'source.user', 'target.shift', 'targetUser'])->when($this->personal, fn ($q) => $q->where(fn ($q) => $q->where('target_user_id', $employeeId)->orWhereHas('source', fn ($q) => $q->where('user_id', $employeeId))))->latest(),
            'cases' => StaffingCase::with('shift')->latest(),
        };
        $items = $query->paginate(20);
        $items->getCollection()->each(fn ($item) => $item->setAttribute('personal_view', $this->personal));
        $people = User::dutyStaff()->orderBy('name')->get();
        $periods = AvailabilityPeriod::where('until', '>=', now()->subYear()->toDateString())->orderByDesc('from')->limit(24)->get();
        $wishPeriodId = filter_var($this->form['availability_period_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $wishPeriod = $this->personal && $this->modal === 'wish' && $this->formOpen && $wishPeriodId
            ? AvailabilityPeriod::find($wishPeriodId) : null;
        if ($wishPeriod && ! $periods->contains('id', $wishPeriod->id)) {
            $periods->push($wishPeriod);
        }
        $wishLate = $wishPeriod !== null && ! $wishPeriod->due_at->isFuture();
        $periods->each(fn ($period) => $period->setAttribute('submission_state', app(WorkforcePlanningService::class)->periodStatus($period, auth()->user()))->setAttribute('personal_view', $this->personal));
        $shifts = $this->personal ? collect() : Shift::notCancelled()->where('ends_at', '>', now()->utc())->orderBy('starts_at')->limit(200)->get();
        $ownAssignments = $this->personal ? ShiftAssignment::where('user_id', $employeeId)->where('status', 'confirmed')->whereHas('shift', fn ($q) => $q->notCancelled()->whereColumn('revision', 'published_revision')->where('published_revision', '>', 0)->where('starts_at', '>', now()->utc()))->with('shift')->orderBy('id')->get() : collect();
        $candidateIssues = [];
        $candidateWishes = [];
        if (! $this->personal && $this->formOpen && $this->modal === 'offer' && ! empty($this->form['shift_id'])) {
            $shift = Shift::findOrFail($this->form['shift_id']);
            $candidateIssues = app(StaffEligibilityService::class)->assessMany($shift, $people);
            $candidateWishes = $people->mapWithKeys(fn ($person) => [$person->id => app(WorkforcePlanningService::class)->wishSummary($shift, $person)['state']])->all();
        }
        $submissions = collect();
        if (! $this->personal && $this->modal === 'period' && $this->recordId && $this->formOpen) {
            $period = AvailabilityPeriod::findOrFail($this->recordId);
            $submitted = EmployeeAvailability::where('availability_period_id', $period->id)->pluck('user_id')->unique();
            $submissions = $people->map(fn ($person) => (object) ['id' => $person->id, 'name' => $person->name, 'status_label' => $submitted->contains($person->id) ? 'Eingereicht' : ($period->due_at->isPast() ? 'Überfällig' : 'Offen')]);
        }

        $caseAssignments = ! $this->personal && $this->formOpen && $this->modal === 'case' && ! $this->recordId
            ? $this->caseAssignments((int) ($this->form['shift_id'] ?? 0))->map(fn (ShiftAssignment $assignment) => ['id' => $assignment->id, 'label' => $this->assignmentLabel($assignment)])->all() : [];
        $swapOptions = $this->personal && $this->formOpen && $this->modal === 'transfer'
            ? $this->swapAssignments()->map(fn (ShiftAssignment $assignment) => ['id' => $assignment->id, 'label' => $this->assignmentLabel($assignment)])->all() : [];

        return view('livewire.operations.workforce-planning', ['transferReview' => $this->transferReview(), 'caseContext' => $this->caseContext(), 'caseAssignments' => $caseAssignments, 'swapOptions' => $swapOptions, 'wishLate' => $wishLate, 'items' => $items, 'people' => $people, 'periods' => $periods, 'shifts' => $shifts, 'ownAssignments' => $ownAssignments, 'candidateIssues' => $candidateIssues, 'candidateWishes' => $candidateWishes, 'submissions' => $submissions, 'pools' => WorkforcePool::where('is_active', true)->orderBy('name')->get(), 'managers' => User::where('status', true)->get()->filter(fn ($user) => Gate::forUser($user)->allows('operations.manage'))]);
    }
}
