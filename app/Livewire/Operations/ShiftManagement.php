<?php

namespace App\Livewire\Operations;

use App\Enums\OrderStatus;
use App\Enums\ShiftAssignmentStatus;
use App\Enums\ShiftStatus;
use App\Livewire\Concerns\Operations\FiltersShiftPlanning;
use App\Livewire\Concerns\Operations\SupportsOperationsUi;
use App\Livewire\Concerns\Operations\SupportsPlanningTravel;
use App\Livewire\Concerns\Operations\SupportsServiceTableSelection;
use App\Livewire\Concerns\Operations\SupportsShiftStaffing;
use App\Livewire\Concerns\ResetsPageOnFilterChange;
use App\Livewire\Concerns\SortsTable;
use App\Models\Customer;
use App\Models\OperationAudit;
use App\Models\Order;
use App\Models\QualificationType;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Services\Operations\PlanChangeService;
use App\Services\Operations\PlanningTravelDisplay;
use App\Services\Operations\PlanPublicationService;
use App\Services\Operations\ShiftAssignmentExceptionService;
use App\Services\Operations\ShiftAssignmentService;
use App\Services\Operations\ShiftSchedulingService;
use App\Services\Operations\ShiftStaffingCandidates;
use App\Services\Operations\StaffRegionalPreferenceService;
use App\Services\Operations\TimelinePlanningSuggestionService;
use App\Services\Routing\TravelAssessmentService;
use App\Support\Operations\GermanyMap;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsDateTime;
use App\Support\Operations\OperationsTransaction;
use App\Support\Operations\OrderSelection;
use App\Support\Operations\PlanningLocks;
use App\Support\Operations\ShiftCardData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class ShiftManagement extends Component
{
    use FiltersShiftPlanning;
    use SupportsOperationsUi;
    use SupportsPlanningTravel;
    use SupportsServiceTableSelection;
    use SupportsShiftStaffing;
    use ResetsPageOnFilterChange;
    use SortsTable;
    use WithPagination;

    public string $attentionFilter = 'all';

    #[Locked]
    public ?int $selectedServiceId = null;

    #[Locked]
    public int $serviceDetailVersion = 0;

    #[Locked]
    public string $serviceSortBy = 'period';

    #[Locked]
    public string $serviceSortDir = 'asc';

    public int $servicePerPage = 50;

    protected function serviceSelectionAvailable(): bool
    {
        return $this->viewMode === 'orders';
    }

    protected function serviceSelectionState(): array
    {
        return [$this->viewMode, $this->customerFilter, $this->orderFilter, $this->search, $this->statusFilter,
            $this->attentionFilter, $this->rangeFrom, $this->rangeTo, $this->servicePerPage,
            $this->serviceSortBy, $this->serviceSortDir, $this->getPage('servicesPage')];
    }

    protected function selectableServiceRowIds(array $candidateIds): array
    {
        [$from, $to] = $this->resolvedRange();

        return $this->filteredServiceShifts($from, $to)->whereIn('order_id', $candidateIds)
            ->distinct()->pluck('order_id')->all();
    }

    public function updatedServicePerPage(): void
    {
        $this->ensureAdmin();
        $this->validateOnly('servicePerPage', ['servicePerPage' => ['integer', Rule::in([25, 50, 100])]]);
        $this->resetPage('servicesPage');
    }

    protected function pageResetProperties(): array
    {
        return ['search', 'statusFilter', 'attentionFilter'];
    }

    protected function filterPageName(): string
    {
        return 'servicesPage';
    }

    public function updatedSearch(): void
    {
        $this->mapLocationKey = null;
    }

    public function sortServices(string $key, ?string $dir = null): void
    {
        $this->ensureAdmin();
        abort_unless(in_array($key, ['service', 'customer', 'period', 'status'], true), 422);
        abort_unless($dir === null || in_array($dir, ['asc', 'desc'], true), 422);
        $this->serviceSortDir = $dir ?? ($this->serviceSortBy === $key && $this->serviceSortDir === 'asc' ? 'desc' : 'asc');
        $this->serviceSortBy = $key;
        $this->resetPage('servicesPage');
    }

    public function openServiceDetails(int $id): void
    {
        $this->ensureAdmin();
        abort_unless($this->viewMode === 'orders', 422);
        $this->customerShifts()->where('order_id', $id)
            ->when($this->orderFilter !== 'all', fn (Builder $query) => $query->where('order_id', (int) $this->orderFilter))
            ->firstOrFail();
        $this->selectedServiceId = $id;
        $this->detailOpen = false;
        $this->formOpen = false;
        $this->serviceDetailVersion++;
    }

    public string $candidateSearch = '';

    public function updatedCandidateSearch(): void
    {
        $this->resetCandidateWindow();
    }

    public function chooseCandidate(int $id): void
    {
        $this->ensureAdmin();
        $shift = Shift::findOrFail($this->selectedShiftId);
        $user = User::dutyStaff()->findOrFail($id);
        $this->cancelCandidateSelection();
        try {
            app(StaffRegionalPreferenceService::class)->assertAllowed($shift, $user);
            $review = app(ShiftAssignmentExceptionService::class)->review($shift, $user, auth()->user());
            if (isset($review['travel_assessment'])) {
                $this->planningTravel[$shift->id][$user->id] = app(PlanningTravelDisplay::class)->stamp([$user->id => $review['travel_assessment']])[$user->id];
                unset($review['travel_assessment']);
            }
            if (! empty($review['blocking_issues']) || (! empty($review['issues']) && ! $review['can_override'])) {
                $this->addError('assignment', collect($review['blocking_issues'] ?: $review['issues'])->pluck('message')->implode(' '));
                $this->addError('workflow', collect($review['blocking_issues'] ?: $review['issues'])->pluck('message')->implode(' '));

                return;
            }
            $this->assignmentReview = $review;
            $this->employeeId = $id;
        } catch (ValidationException $exception) {
            $this->addError('assignment', collect($exception->errors())->flatten()->first());
            $this->addError('workflow', collect($exception->errors())->flatten()->first());
        }
    }

    /** „Noch zu verteilen“ als Seitenpanel; offen zeigt die Zeitleiste automatisch Besetzungsvorschläge. */
    #[Locked]
    #[Url(as: 'distribution', except: false)]
    public bool $distributionOpen = false;

    #[Locked]
    public ?int $distributionShiftId = null;

    public string $distributionStatus = 'requested';

    public string $rangeFrom = '';

    public string $rangeTo = '';

    #[Locked]
    public string $customerFilter = 'all';

    #[Locked]
    public ?string $mapLocationKey = null;

    public string $statusFilter = 'all';

    #[Locked]
    public string $sortBy = 'schedule';

    #[Locked]
    public string $sortDir = 'asc';

    private const SORTABLE_COLUMNS = ['shift', 'customer', 'schedule', 'staffing', 'status'];

    protected function sortableColumns(): array
    {
        return self::SORTABLE_COLUMNS;
    }

    protected function authorizeTableSort(): void
    {
        $this->ensureAdmin();
    }

    /** Der Schichtplan ist nicht paginiert; Sortieren lässt die Leistungsseite unberührt. */
    protected function sortPageName(): ?string
    {
        return null;
    }

    #[Locked]
    public string $viewMode = 'timeline';

    public function setView(string $view): void
    {
        $this->ensureAdmin();
        abort_unless(in_array($view, ['table', 'day', 'staffing', 'orders', 'timeline', 'map'], true), 422);
        if ($this->mapLocationKey !== null) {
            $this->search = '';
            $this->mapLocationKey = null;
        }
        if ($view === 'timeline') {
            $this->reset(['search', 'statusFilter', 'orderFilter', 'customerFilter', 'attentionFilter']);
        }
        $this->viewMode = $view;
        $this->selectedServiceId = null;
        $this->resetPage('servicesPage');
        $this->dispatch('shift-plan-view-changed', view: $view);
    }

    /** Aus der Kartenansicht: Schichten eines Ortes als Tabelle zeigen. */
    public function showLocation(string $place, ?string $pointKey = null): void
    {
        $this->ensureAdmin();
        abort_unless($pointKey === null || preg_match('/^\d{1,3}(?:\.\d)?\|\d{1,3}(?:\.\d)?$/D', $pointKey), 422);
        $this->mapLocationKey = $pointKey;
        $this->search = mb_substr(trim($place), 0, 120);
        $this->viewMode = 'table';
        $this->resetPage('servicesPage');
        $this->dispatch('shift-plan-view-changed', view: 'table');
    }

    #[On('set-shift-plan-view')]
    public function selectServicesView(string $view): void
    {
        $this->ensureAdmin();
        abort_unless($view === 'orders', 422);
        if ($this->mapLocationKey !== null) {
            $this->search = '';
            $this->mapLocationKey = null;
        }
        $this->viewMode = $view;
        $this->resetPage('servicesPage');
    }

    public function movePeriod(int $direction): void
    {
        $this->ensureAdmin();
        abort_unless(in_array($direction, [-1, 1], true), 422);
        [$from, $to] = $this->resolvedRange();
        $days = (int) $from->diffInDays($to->copy()->startOfDay()) + 1;
        $this->rangeFrom = $from->addDays($days * $direction)->toDateString();
        $this->rangeTo = $to->addDays($days * $direction)->toDateString();
        $this->resetDistributionPages();
        $this->notifyPlanningPeriod();
    }

    public function currentWeek(): void
    {
        $this->ensureAdmin();
        $today = now($this->displayTimezone());
        $this->rangeFrom = $today->copy()->startOfWeek()->toDateString();
        $this->rangeTo = $today->copy()->endOfWeek()->toDateString();
        $this->resetDistributionPages();
        $this->notifyPlanningPeriod();
    }

    public function applyPeriod(string $from, string $until): void
    {
        $this->ensureAdmin();
        $validated = validator(['rangeFrom' => $from, 'rangeTo' => $until], [
            'rangeFrom' => ['required', 'date_format:Y-m-d'],
            'rangeTo' => ['required', 'date_format:Y-m-d', 'after_or_equal:rangeFrom'],
        ])->validate();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $validated['rangeFrom']);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $validated['rangeTo']);
        if ($start->diffInDays($end) > 93) {
            throw ValidationException::withMessages(['rangeTo' => 'Bitte höchstens 94 Tage auswählen.']);
        }
        $this->rangeFrom = $validated['rangeFrom'];
        $this->rangeTo = $validated['rangeTo'];
        $this->distributionShiftId = null;
        $this->resetDistributionPages();
        $this->resetValidation(['rangeFrom', 'rangeTo']);
        // AI-Assist rechnet Vorschläge für denselben Zeitraum.
        $this->notifyPlanningPeriod();
    }

    public function updatedRangeFrom(): void
    {
        $this->ensureAdmin();
        $this->resetDistributionPages();
        $this->notifyPlanningPeriod();
    }

    public function updatedRangeTo(): void
    {
        $this->ensureAdmin();
        $this->resetDistributionPages();
        $this->notifyPlanningPeriod();
    }

    private function notifyPlanningPeriod(): void
    {
        [$from, $until] = $this->resolvedRange();
        $this->dispatchPlanningPeriod($from->toDateString(), $until->toDateString());
    }

    public function updatedOrderFilter(): void
    {
        $this->ensureAdmin();
        $order = $this->planningFilterId($this->orderFilter);
        abort_if($order === false, 422);
        $customer = $this->customerFilter === 'all' ? null : (int) $this->customerFilter;
        $this->dispatchPlanningFilters($customer, $order);
        $this->resetPage('servicesPage');
    }

    private function resetDistributionPages(): void
    {
        $this->resetPage('distributionShiftsPage');
        $this->resetPage('distributionOrdersPage');
        $this->resetPage('servicesPage');
    }

    #[On('operations-plan-changed')]
    public function refreshPlan(): void
    {
        $this->ensureAdmin();
    }

    public ?int $selectedShiftId = null;

    #[Locked]
    public ?int $selectedPlanRevision = null;

    public bool $formOpen = false;

    public bool $detailOpen = false;

    public function openDetails(int $id): void
    {
        $this->selectShift($id);
        // Ein clientseitig geschlossenes Formular kann Prüffehler hinterlassen haben;
        // sie gehören nicht in die Meldungen der frisch geöffneten Schicht.
        $this->resetValidation();
        $this->formOpen = false;
        $this->detailOpen = true;
    }

    public ?int $editingShiftId = null;

    public ?int $orderId = null;

    public string $title = '';

    public string $roleName = '';

    public string $startsAt = '';

    public string $endsAt = '';

    public string $timezone = 'Europe/Berlin';

    public string $locationName = '';

    public int $requiredStaff = 1;

    public string $status = '';

    public string $notes = '';

    public ?int $employeeId = null;

    public string $assignmentStatus = '';

    public string $assignmentNote = '';

    #[Locked]
    public ?int $editingRevision = null;

    public int $plannedBreakMinutes = 0;

    public array $qualificationIds = [];

    public function mount(): void
    {
        $this->ensureAdmin();
        $today = now($this->displayTimezone());
        $this->rangeFrom = $today->copy()->startOfWeek()->format('Y-m-d');
        $this->rangeTo = $today->copy()->endOfWeek()->format('Y-m-d');
        $this->status = $this->enumDefault(ShiftStatus::class, 'draft');
        $this->assignmentStatus = $this->enumDefault(ShiftAssignmentStatus::class, 'confirmed');
        if ($this->applyPlanningCustomerQuery()) {
            $this->viewMode = 'orders';
        }
        if ($order = $this->applyPlanningOrderQuery()) {
            $this->rangeFrom = $order->starts_at->setTimezone($today->timezone)->toDateString();
            $this->rangeTo = $order->ends_at->setTimezone($today->timezone)->toDateString();
            $this->viewMode = 'orders';
        }
        if ($range = $this->planningRangeFromQuery()) {
            [$from, $until] = $range;
            $this->rangeFrom = $from->toDateString();
            $this->rangeTo = $until->subDay()->toDateString();
        }
        if (request()->query('services') === '1') {
            $this->viewMode = 'orders';
        }
        $selection = $this->customerShifts()->when($this->orderFilter !== 'all', fn (Builder $query) => $query->where('order_id', (int) $this->orderFilter));
        $this->selectedShiftId = (clone $selection)->orderBy('starts_at')->value('id');
        if (request()->integer('shift')) {
            $selected = (clone $selection)->find(request()->integer('shift'));
            abort_unless($selected, 404);
            $this->selectedShiftId = $selected->id;
            $this->detailOpen = true;
        }
        $this->selectedPlanRevision = $this->selectedShiftId ? Shift::findOrFail($this->selectedShiftId)->revision : null;
        $this->notifyPlanningPeriod();
    }

    private function customerShifts(): Builder
    {
        return Shift::query()->when($this->customerFilter !== 'all', fn (Builder $query) => $query
            ->whereHas('order', fn (Builder $order) => $order->where('customer_id', (int) $this->customerFilter)));
    }

    #[On('operations-create')]
    public function createShift(): void
    {
        $this->ensureAdmin();
        $this->detailOpen = false;
        $this->resetShiftForm();
        $this->orderId = $this->orderFilter !== 'all' ? (int) $this->orderFilter : null;
        $this->startsAt = now($this->timezone)->addDay()->setTime(8, 0)->format('Y-m-d\TH:i');
        $this->endsAt = now($this->timezone)->addDay()->setTime(16, 0)->format('Y-m-d\TH:i');
        $this->formOpen = true;
    }

    public function editShift(int $shiftId): void
    {
        $this->ensureAdmin();
        // Das Formular ist der zweite Zustand des Schicht-Panels: Eine geöffnete
        // Schicht bleibt offen, damit "Abbrechen" und "Speichern" dorthin zurückführen.
        $shift = $this->customerShifts()->findOrFail($shiftId);

        $this->editingShiftId = $shift->id;
        $this->editingRevision = $shift->revision;
        $this->plannedBreakMinutes = $shift->planned_break_minutes ?? 0;
        $this->qualificationIds = OperationsAccess::ready() ? $shift->qualifications()->pluck('qualification_types.id')->all() : [];
        $this->orderId = $shift->order_id;
        $this->title = (string) $shift->title;
        $this->roleName = (string) $shift->role_name;
        $this->timezone = (string) ($shift->timezone ?: 'Europe/Berlin');
        $this->startsAt = $shift->starts_at?->setTimezone($this->timezone)->format('Y-m-d\TH:i') ?? '';
        $this->endsAt = $shift->ends_at?->setTimezone($this->timezone)->format('Y-m-d\TH:i') ?? '';
        $this->locationName = (string) $shift->location_name;
        $this->requiredStaff = (int) $shift->required_staff;
        $this->status = (string) ($shift->status instanceof \BackedEnum ? $shift->status->value : $shift->status);
        $this->notes = (string) $shift->notes;
        $this->resetValidation();
        $this->formOpen = true;
    }

    public function closeShiftForm(): void
    {
        // Schließt nur das Formular. War eine Schicht geöffnet, zeigt das Panel sie
        // wieder; sonst schließt rtShiftDetailDrawer das Panel.
        $this->formOpen = false;
        $this->resetShiftForm();
    }

    public function toggleDistribution(): void
    {
        $this->ensureAdmin();
        $this->distributionOpen = ! $this->distributionOpen;
        if (! $this->distributionOpen) {
            $this->distributionShiftId = null;
        }
        $this->resetValidation('distribution');
        $this->syncTimelineDistribution();
    }

    public function selectDistributionShift(int $shiftId): void
    {
        $this->ensureAdmin();
        abort_unless($this->distributionOpen, 422);
        $this->distributionShiftId = $this->distributionShiftId === $shiftId ? null : Shift::query()->findOrFail($shiftId)->id;
        $this->resetValidation('distribution');
        $this->syncTimelineDistribution();
    }

    /** Einteilen direkt aus dem Seitenpanel; dieselben Sperren und Prüfungen wie in der Zeitleiste. */
    public function assignFromDistribution(int $shiftId, int $userId, int $revision): void
    {
        $this->ensureAdmin();
        abort_unless($this->distributionOpen && OperationsAccess::ready(), 422);
        $this->validate(['distributionStatus' => ['required', Rule::in(ShiftAssignmentStatus::blockingValues())]]);
        try {
            $initialShift = Shift::findOrFail($shiftId);
            $initialUser = User::dutyStaff()->findOrFail($userId);
            $travel = app(TravelAssessmentService::class)->preflight($initialShift, collect([$initialUser]));
            OperationsTransaction::run(function () use ($shiftId, $userId, $revision, $travel) {
                PlanningLocks::acquire([$shiftId], [$userId]);
                $shift = app(TimelinePlanningSuggestionService::class)->openShifts($this->rangeFrom, $this->rangeTo, auth()->user())->whereKey($shiftId)->first();
                if (! $shift) {
                    throw ValidationException::withMessages(['distribution' => 'Für diese Schicht ist kein offener Einsatzplatz mehr verfügbar.']);
                }
                $user = User::dutyStaff()->findOrFail($userId);
                app(ShiftAssignmentService::class)->assign($shift, $user, auth()->user(), $this->distributionStatus, null, $revision, null, $travel);
            });
        } catch (ValidationException $exception) {
            $this->addError('distribution', collect($exception->errors())->flatten()->first() ?: $exception->getMessage());

            return;
        } catch (\DomainException $exception) {
            $this->addError('distribution', $exception->getMessage());

            return;
        }
        $this->resetValidation('distribution');
        $shift = Shift::query()->withCount(['assignments as reserved_count' => fn (Builder $query) => $query->whereIn('status', ShiftAssignmentStatus::blockingValues())])->find($shiftId);
        if (! $shift || $shift->reserved_count >= $shift->required_staff) {
            // Weiter zur nächsten offenen Schicht, damit sich die Woche am Stück abarbeiten lässt.
            [$from, $to] = $this->distributionRange();
            $this->distributionShiftId = $this->pendingShiftQuery($from, $to)->whereKeyNot($shiftId)->value('id');
        }
        $this->dispatch('operations-plan-changed');
        $this->dispatch('swal:toast', type: 'success', text: 'Mitarbeiter eingeteilt.');
        $this->syncTimelineDistribution();
    }

    private function syncTimelineDistribution(): void
    {
        $this->dispatch('operations-timeline-distribution', open: $this->distributionOpen, shiftId: $this->distributionShiftId)->to(StaffTimeline::class);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function distributionRange(): array
    {
        $zone = $this->displayTimezone();

        return [Carbon::parse($this->rangeFrom, $zone)->startOfDay(), Carbon::parse($this->rangeTo, $zone)->endOfDay()];
    }

    public function prepareOrderShift(int $orderId): void
    {
        $this->ensureAdmin();
        $order = Order::query()->findOrFail($orderId);
        abort_if(in_array($order->status, [OrderStatus::Completed, OrderStatus::Invoiced, OrderStatus::Cancelled], true), 422);

        $this->createShift();
        $this->orderId = $order->id;
        $this->title = (string) $order->title;
        $this->roleName = (string) $order->service_type;
        $this->locationName = (string) $order->location_name;
        $this->requiredStaff = max(1, (int) $order->required_staff);
        $this->timezone = (string) ($order->timezone ?: 'Europe/Berlin');
        // A service can span weeks. The dispatcher chooses the actual shift window.
        $this->startsAt = '';
        $this->endsAt = '';
    }

    public function selectShift(int $shiftId): void
    {
        $this->ensureAdmin();
        $selected = $this->customerShifts()->findOrFail($shiftId);
        $this->selectedShiftId = $shiftId;
        $this->selectedPlanRevision = $selected->revision;
        $this->reset(['candidateSearch', 'employeeId']);
        $this->cancelCandidateSelection();
        $this->closeRegionalPreference();
        $this->reset(['candidatesReady', 'candidateLimit', 'candidateQualification', 'candidatePool', 'candidateSuitability', 'candidateRegion']);
        $this->resetPage('candidatesPage');
        $this->resetValidation('assignment');
    }

    public function saveShift(ShiftSchedulingService $schedulingService): void
    {
        $this->ensureAdmin();
        $currentOrderId = $this->editingShiftId
            ? Shift::query()->whereKey($this->editingShiftId)->value('order_id')
            : null;

        $validated = $this->validate([
            'orderId' => [
                'required',
                'integer',
                Rule::exists('orders', 'id')->where(function ($query) use ($currentOrderId): void {
                    $query->whereNull('deleted_at')
                        ->where(function ($query) use ($currentOrderId): void {
                            $query->where('status', '!=', 'cancelled');

                            if ($currentOrderId !== null) {
                                $query->orWhere('id', $currentOrderId);
                            }
                        });
                }),
            ],
            'title' => ['required', 'string', 'max:180'],
            'roleName' => ['required', 'string', 'max:160'],
            'startsAt' => ['required', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d H:i,Y-m-d H:i:s'],
            'endsAt' => ['required', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d H:i,Y-m-d H:i:s', 'after:startsAt'],
            'timezone' => ['required', 'timezone'],
            'locationName' => ['nullable', 'string', 'max:180'],
            'requiredStaff' => ['required', 'integer', 'min:1', 'max:999'],
            'status' => ['required', Rule::enum(ShiftStatus::class)],
            'notes' => ['nullable', 'string', 'max:10000'],
            'plannedBreakMinutes' => ['required', 'integer', 'min:0', 'max:1439'],
            'qualificationIds' => ['array', 'max:50'],
            'qualificationIds.*' => ['integer', 'distinct', 'exists:qualification_types,id'],
        ]);

        $shift = $this->editingShiftId
            ? Shift::query()->findOrFail($this->editingShiftId)
            : new Shift(['created_by' => auth()->id()]);

        $attributes = [
            'order_id' => $validated['orderId'],
            'title' => trim($validated['title']),
            'role_name' => trim($validated['roleName']) ?: null,
            'starts_at' => OperationsDateTime::local($validated['startsAt'], $validated['timezone']),
            'ends_at' => OperationsDateTime::local($validated['endsAt'], $validated['timezone'], 'endsAt'),
            'timezone' => $validated['timezone'],
            'location_name' => trim($validated['locationName']) ?: null,
            'required_staff' => $validated['requiredStaff'],
            'status' => $validated['status'],
            'notes' => trim($validated['notes']) ?: null,
        ];
        if (OperationsAccess::ready()) {
            $attributes['planned_break_minutes'] = $this->plannedBreakMinutes;
            $attributes['expected_revision'] = $this->editingRevision;
        }

        try {
            $shift = OperationsTransaction::run(function () use ($schedulingService, $shift, $attributes) {
                $saved = $schedulingService->save($shift, $attributes, auth()->user());
                if (OperationsAccess::ready()) {
                    $ids = array_map('intval', $this->qualificationIds);
                    $currentIds = $saved->qualifications()->pluck('qualification_types.id')->all();
                    sort($ids);
                    sort($currentIds);
                    if ($ids !== $currentIds) {
                        app(PlanPublicationService::class)->requirements($saved, $saved->revision, $ids, auth()->user());
                    }
                }

                return $saved->fresh();
            });
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return;
        }

        $this->selectedShiftId = $shift->id;
        $this->selectedPlanRevision = $shift->revision;
        $this->formOpen = false;
        $this->resetShiftForm();
        $this->dispatch('swal:toast', type: 'success', text: 'Schicht gespeichert.');
    }

    public function assignEmployee(ShiftAssignmentService $assignmentService): void
    {
        $this->ensureAdmin();
        abort_unless($this->selectedShiftId, 404);

        $validated = $this->validate([
            'employeeId' => ['required', 'integer', 'exists:users,id'],
            'assignmentStatus' => ['required', Rule::in(ShiftAssignmentStatus::blockingValues())],
            'assignmentNote' => ['nullable', 'string', 'max:2000'],
        ]);

        $shift = Shift::query()->findOrFail($this->selectedShiftId);
        $employee = User::dutyStaff()->findOrFail($validated['employeeId']);

        try {
            $assignmentService->assign(
                $shift,
                $employee,
                auth()->user(),
                $validated['assignmentStatus'],
                trim($validated['assignmentNote']) ?: null,
                $this->selectedPlanRevision,
            );
            $this->reset(['employeeId', 'assignmentNote']);
            $this->cancelCandidateSelection();
            $this->resetValidation('assignment');
            $this->dispatch('operations-plan-changed');
            $this->dispatch('swal:toast', type: 'success', text: 'Mitarbeiter zugewiesen.');
        } catch (ValidationException $exception) {
            $this->addError('assignment', collect($exception->errors())->flatten()->first() ?: $exception->getMessage());
        } catch (\DomainException $exception) {
            $this->addError('assignment', $exception->getMessage());
        }
    }

    public function removeAssignment(int $assignmentId, ShiftAssignmentService $assignmentService): void
    {
        $this->ensureAdmin();
        abort_unless($this->selectedShiftId, 404);

        $assignment = ShiftAssignment::query()
            ->where('shift_id', $this->selectedShiftId)
            ->findOrFail($assignmentId);

        try {
            $assignmentService->cancel($assignment, auth()->user(), 'Aus der Einsatzplanung entfernt.', fromActiveRoster: true);
            $this->resetValidation('assignment');
            $this->dispatch('swal:toast', type: 'success', text: 'Zuweisung entfernt.');
        } catch (ValidationException $exception) {
            $this->addError('assignment', collect($exception->errors())->flatten()->first() ?: $exception->getMessage());
        } catch (\DomainException $exception) {
            $this->addError('assignment', $exception->getMessage());
        }
    }

    private function filteredServiceShifts(Carbon $from, Carbon $to): Builder
    {
        return $this->customerShifts()
            ->where('ends_at', '>', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc())
            ->when($this->orderFilter !== 'all', fn (Builder $query) => $query->where('order_id', (int) $this->orderFilter))
            ->when($this->statusFilter !== 'all', fn (Builder $query) => $query->where('status', $this->statusFilter))
            ->when($this->mapLocationKey === null && trim($this->search) !== '', function (Builder $query): void {
                $term = '%'.mb_substr(trim($this->search), 0, 180).'%';
                $query->where(fn (Builder $search) => $search
                    ->where('title', 'like', $term)
                    ->orWhere('role_name', 'like', $term)
                    ->orWhere('location_name', 'like', $term)
                    ->orWhereHas('order', fn (Builder $order) => $order
                        ->where('title', 'like', $term)
                        ->orWhere('order_number', 'like', $term)
                        ->orWhereHas('customer', fn (Builder $customer) => $customer->where('company_name', 'like', $term))));
            });
    }

    private function serviceOverviewIndex(Builder $shifts): Collection
    {
        $staffing = (clone $shifts)
            ->select(['shifts.order_id', 'shifts.starts_at', 'shifts.required_staff'])
            ->selectRaw('CASE WHEN shifts.status IN (?, ?) THEN 0 ELSE 1 END AS active_shift', [ShiftStatus::Completed->value, ShiftStatus::Cancelled->value])
            ->withCount([
                'assignments as reserved_count' => fn (Builder $query) => $query->blocking(),
                'assignments as confirmed_count' => fn (Builder $query) => $query->where('status', ShiftAssignmentStatus::Confirmed->value),
            ])->toBase();

        return $staffing->getConnection()->query()->fromSub($staffing, 'overview_shifts')->groupBy('order_id')
            ->selectRaw(<<<'SQL'
                order_id, MIN(starts_at) AS period_start, COUNT(*) AS matching_count,
                SUM(active_shift) AS active_count,
                SUM(active_shift * required_staff) AS required_total,
                SUM(active_shift * reserved_count) AS reserved_total,
                SUM(active_shift * confirmed_count) AS confirmed_total,
                SUM(active_shift * CASE WHEN required_staff > reserved_count THEN required_staff - reserved_count ELSE 0 END) AS open_total
                SQL)
            ->get()->keyBy('order_id');
    }

    private function serviceSortValue(?Order $order, int $startsAt): int|string
    {
        return match ($this->serviceSortBy) {
            'service' => $order?->title ?? '',
            'customer' => $order?->customer?->company_name ?? '',
            'status' => $order?->status?->label() ?? '',
            default => $startsAt,
        };
    }

    private function paginateServiceOverview(Collection $sortValues): LengthAwarePaginator
    {
        $sorted = $sortValues->sortKeysUsing(function ($left, $right) use ($sortValues): int {
            $comparison = $this->serviceSortBy === 'period'
                ? $sortValues[$left] <=> $sortValues[$right]
                : strnatcasecmp($sortValues[$left], $sortValues[$right]);

            return ($this->serviceSortDir === 'desc' ? -$comparison : $comparison) ?: ($left <=> $right);
        });
        $perPage = in_array($this->servicePerPage, [25, 50, 100], true) ? $this->servicePerPage : 50;
        $currentPage = (int) $this->getPage('servicesPage');
        $page = min(max(1, $currentPage), max(1, (int) ceil($sorted->count() / $perPage)));
        if ($currentPage !== $page) {
            $this->setPage($page, 'servicesPage');
        }

        return new LengthAwarePaginator(
            $sorted->forPage($page, $perPage), $sorted->count(), $perPage, $page,
            ['pageName' => 'servicesPage', 'path' => request()->url()],
        );
    }

    private function serviceOverviewGroup(Collection $items): array
    {
        $order = $items->first()->order;
        $staffingSeats = $items
            ->reject(fn (Shift $shift) => in_array($shift->status, [ShiftStatus::Completed, ShiftStatus::Cancelled], true))
            ->flatMap(fn (Shift $shift) => $shift->assignments
                ->filter(fn (ShiftAssignment $assignment) => $assignment->status->blocksAvailability())
                ->map(fn (ShiftAssignment $assignment) => [
                    'id' => $assignment->id, 'user' => $assignment->user, 'shift' => $shift->title,
                    'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at,
                ]))->values();

        return [
            'label' => $order ? $order->order_number.' · '.$order->title : 'Leistung nicht verfügbar',
            'customer' => $order?->customer?->company_name,
            'items' => $items,
            'summary' => $this->staffingSummary($items),
            'staffingSeats' => $staffingSeats,
            'staffingUsers' => $staffingSeats->pluck('user')->filter()->unique('id')->values(),
        ];
    }

    public function render()
    {
        $this->ensureAdmin();

        [$from, $to] = $this->resolvedRange();
        $serviceOverview = $this->viewMode === 'orders';
        $shiftQuery = $this->filteredServiceShifts($from, $to);
        $serviceIndex = null;
        $serviceGroups = null;
        // Filters evaluated on individual shifts still run before grouping. In the
        // regular overview, page the matching orders before loading any staffing details.
        if ($serviceOverview && $this->attentionFilter === 'all' && $this->mapLocationKey === null) {
            $serviceIndex = $this->serviceOverviewIndex($shiftQuery);
            $ordersForSort = $this->serviceSortBy === 'period' || $serviceIndex->isEmpty()
                ? collect()
                : Order::query()->with('customer:id,company_name')->whereKey($serviceIndex->keys()->all())
                    ->get(['id', 'customer_id', 'title', 'status'])->keyBy('id');
            $serviceGroups = $this->paginateServiceOverview($serviceIndex->map(fn ($row) => $this->serviceSortValue(
                $ordersForSort->get($row->order_id),
                $this->serviceSortBy === 'period' && $row->period_start ? CarbonImmutable::parse($row->period_start, 'UTC')->getTimestamp() : 0,
            )));
            $shiftQuery->whereIn('order_id', $serviceGroups->getCollection()->keys()->all());
        }
        $shiftQuery->with(['order.customer', 'assignments.user.profile', 'assignments.user.currentTeam']);

        if (in_array($this->viewMode, ['table', 'orders'], true) && $this->sortBy !== 'staffing') {
            $sortColumn = match ($this->sortBy) {
                'shift' => 'title',
                'customer' => Customer::query()->select('company_name')
                    ->where('id', Order::query()->select('customer_id')->whereColumn('orders.id', 'shifts.order_id')->limit(1))->limit(1),
                'status' => 'status',
                default => 'starts_at',
            };
            $shiftQuery->orderBy($sortColumn, $this->sortDir === 'desc' ? 'desc' : 'asc');
        } else {
            // Day, board and timeline views always retain chronological ordering.
            $shiftQuery->orderBy('starts_at');
        }
        $shifts = $this->viewMode === 'timeline' && $this->attentionFilter === 'all'
            && $this->orderFilter === 'all' && $this->customerFilter === 'all' && $this->statusFilter === 'all' && trim($this->search) === ''
            ? collect() : $shiftQuery->orderBy('id')->get();

        if ($this->mapLocationKey !== null) {
            // Re-evaluate the current scoped records, including names inferred
            // from public service text; never trust stale client-provided IDs.
            $shifts = $shifts->filter(fn (Shift $shift): bool => collect(GermanyMap::locateAll($shift))
                ->contains(fn (array $point): bool => $this->mapLocationKey === $point['left'].'|'.$point['top']))->values();
        }

        if (in_array($this->viewMode, ['table', 'orders'], true) && $this->sortBy === 'staffing') {
            // Compare the actual reserved/required coverage, not confirmed replies.
            // Cross-products avoid rounding and remain portable across SQL engines.
            $direction = $this->sortDir === 'desc' ? -1 : 1;
            $reserved = $shifts->mapWithKeys(fn (Shift $shift): array => [
                $shift->id => $shift->assignments->filter(fn (ShiftAssignment $assignment): bool => $assignment->status->blocksAvailability())->count(),
            ]);
            $shifts = $shifts->sort(function (Shift $left, Shift $right) use ($direction, $reserved): int {
                $coverage = ($reserved[$left->id] * max(1, $right->required_staff)) <=> ($reserved[$right->id] * max(1, $left->required_staff));

                return $coverage === 0 ? $left->id <=> $right->id : $coverage * $direction;
            })->values();
        }

        $native = OperationsAccess::ready();
        $showShiftChecks = ! $serviceOverview || $this->attentionFilter === 'conflicts';
        foreach ($shifts as $shift) {
            if ($showShiftChecks) {
                $assignedUsers = $shift->assignments->filter(fn ($assignment) => $assignment->status->blocksAvailability())->pluck('user')->filter();
                $details = $native && $assignedUsers->isNotEmpty() && ! in_array($shift->status, [ShiftStatus::Cancelled, ShiftStatus::Completed], true)
                    ? app(PlanningTravelDisplay::class)->current($shift, $assignedUsers, $this->planningTravel[$shift->id] ?? []) : [];
                $shift->setAttribute('planning_conflict_count', collect($details)->filter(fn ($detail) => $detail['issues'] !== [])->count());
                $shift->setAttribute('planning_route_unchecked_count', collect($details)->filter(fn ($detail) => in_array($detail['route_state'], ['pending', 'unknown'], true))->count());
            }
            $shift->setAttribute('feedback_pending', $shift->assignments->filter(fn ($a) => $a->status === ShiftAssignmentStatus::Requested && $a->plan_revision > 0 && $a->plan_revision === $shift->published_revision)->count());
            $shift->setAttribute('feedback_declined', $shift->assignments->filter(fn ($a) => $a->status === ShiftAssignmentStatus::Declined && $a->plan_revision > 0 && $a->plan_revision === $shift->published_revision)->count());
        }
        $shifts = $shifts->filter(fn (Shift $shift) => match ($this->attentionFilter) {
            'conflicts' => $shift->planning_conflict_count > 0,
            'unpublished' => $shift->revision !== $shift->published_revision && ! in_array($shift->status, [ShiftStatus::Cancelled, ShiftStatus::Completed], true),
            'awaiting' => $shift->feedback_pending > 0 && ! in_array($shift->status, [ShiftStatus::Cancelled, ShiftStatus::Completed], true),
            'declined' => $shift->feedback_declined > 0 && ! in_array($shift->status, [ShiftStatus::Cancelled, ShiftStatus::Completed], true),
            default => true,
        })->values();

        $dailyGroups = collect();
        if ($this->viewMode === 'day') {
            for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
                $dayEnd = $day->copy()->addDay();
                $items = $shifts->filter(fn (Shift $shift): bool => $shift->starts_at->lt($dayEnd) && $shift->ends_at->gt($day))->values();
                if ($items->isNotEmpty()) {
                    $dailyGroups->put($day->toDateString(), [
                        'label' => $day->copy()->locale('de')->translatedFormat('l, d. F Y'),
                        'items' => $items,
                    ]);
                }
            }
        }

        $staffingGroups = $shifts->groupBy(function (Shift $shift): string {
            if (in_array($shift->status, [ShiftStatus::Cancelled, ShiftStatus::Completed], true)) {
                return 'closed';
            }

            $reserved = $shift->assignments->filter(fn (ShiftAssignment $assignment): bool => $assignment->status->blocksAvailability())->count();
            $confirmed = $shift->assignments->where('status', ShiftAssignmentStatus::Confirmed)->count();

            return $reserved < $shift->required_staff ? 'open' : ($confirmed < $shift->required_staff ? 'awaiting' : 'staffed');
        });

        $selectedShift = $this->selectedShiftId
            ? $this->customerShifts()->with([
                'order' => fn ($query) => $query->with('customer')->when($this->detailOpen, fn ($order) => $order->withCount('shifts')),
                'assignments.user.profile',
                'assignments.user.currentTeam',
            ])->find($this->selectedShiftId)
            : null;

        $matchingShiftCount = $serviceIndex === null ? $shifts->count() : (int) $serviceIndex->sum('matching_count');
        $summary = $serviceIndex === null ? $this->staffingSummary($shifts) : [
            'shifts' => (int) $serviceIndex->sum('active_count'),
            'required' => (int) $serviceIndex->sum('required_total'),
            'reserved' => (int) $serviceIndex->sum('reserved_total'),
            'confirmed' => (int) $serviceIndex->sum('confirmed_total'),
            'open' => (int) $serviceIndex->sum('open_total'),
        ];
        $selectedStaffing = $selectedShift ? ShiftCardData::from($selectedShift, $this->displayTimezone()) : null;
        $loadCandidates = $native && $this->detailOpen && $this->candidatesReady && $selectedStaffing?->open > 0;
        $rankedCandidates = $loadCandidates
            ? app(ShiftStaffingCandidates::class)->ranked($selectedShift, $this->staffingFilters(), $this->planningTravel[$selectedShift->id] ?? []) : collect();
        $candidates = $rankedCandidates->take($this->candidateLimit)->values();
        if ($candidates->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($candidates->all()))->load(['profile', 'currentTeam']);
        }
        $assignmentTravel = $native && $this->detailOpen && $selectedShift && ! $selectedStaffing->closed
            ? app(PlanningTravelDisplay::class)->current($selectedShift, $selectedShift->assignments->filter(fn ($a) => $a->status->blocksAvailability())->pluck('user')->filter(), $this->planningTravel[$selectedShift->id] ?? []) : [];
        $assignmentIssues = collect($assignmentTravel)->map(fn ($detail) => $detail['issues'])->all();
        $openings = $native && $this->detailOpen && $selectedShift ? app(PlanChangeService::class)->openings($selectedShift->assignments, (int) $selectedShift->published_revision) : collect();
        $exceptionAudits = $native && $this->detailOpen && $selectedShift ? OperationAudit::with('actor')
            ->where('subject_type', 'ShiftAssignment')->whereIn('subject_id', $selectedShift->assignments->pluck('id'))
            ->where('action', 'assignment.temporal_exception')->orderByDesc('id')->get()->groupBy('subject_id')->map->first() : collect();
        $feedbackStatuses = $selectedStaffing?->closed ? ShiftAssignmentStatus::cases()
            : [ShiftAssignmentStatus::Requested, ShiftAssignmentStatus::Confirmed, ShiftAssignmentStatus::Declined];
        $feedback = $native && $this->detailOpen && $selectedShift ? $selectedShift->assignments->whereIn('status', $feedbackStatuses)->map(function ($assignment) use ($selectedShift, $assignmentIssues, $assignmentTravel, $openings, $exceptionAudits) {
            $assignment->setAttribute('planning_issues', $assignmentIssues[$assignment->user_id] ?? []);
            $assignment->setAttribute('planning_travel', $assignmentTravel[$assignment->user_id] ?? []);
            $assignment->setAttribute('exception_review', $exceptionAudits->get($assignment->id));
            $opened = $assignment->plan_revision > 0 && $assignment->plan_revision === $selectedShift->published_revision ? $openings->get($assignment->id) : null;
            $assignment->setAttribute('plan_opened_at', $opened ? CarbonImmutable::parse($opened->getRawOriginal('created_at'), 'UTC') : null);

            return $assignment;
        }) : collect();
        $orderGroups = collect();
        $selectedServiceMatchesFilters = false;
        if ($serviceOverview) {
            $shiftsByOrder = $shifts->groupBy('order_id');
            $serviceGroups ??= $this->paginateServiceOverview($shiftsByOrder->map(fn (Collection $items) => $this->serviceSortValue(
                $items->first()->order, $items->min('starts_at')?->getTimestamp() ?? 0,
            )));
            $selectedServiceMatchesFilters = $this->selectedServiceId !== null
                && ($serviceIndex ?? $shiftsByOrder)->has($this->selectedServiceId);
            $orderGroups = $serviceGroups->getCollection()->keys()
                ->filter(fn ($orderId) => $shiftsByOrder->has($orderId))
                ->mapWithKeys(fn ($orderId) => [$orderId => $this->serviceOverviewGroup($shiftsByOrder->get($orderId))]);
            $serviceGroups->setCollection($orderGroups);
        }
        $this->syncServiceTableSelection($orderGroups->keys()->all());

        $distributionShift = $this->distributionOpen && $this->distributionShiftId
            ? Shift::query()->with('order.customer')->withCount(['assignments as reserved_count' => fn (Builder $query) => $query->whereIn('status', ShiftAssignmentStatus::blockingValues())])->find($this->distributionShiftId)
            : null;
        $distributionCandidates = $distributionShift && $native
            ? app(TimelinePlanningSuggestionService::class)->rankedCandidatesForDisplay($distributionShift, auth()->user(), $this->planningTravel[$distributionShift->id] ?? [])->take(6)->values()
            : collect();

        $planChanges = [];
        if ($native && $this->detailOpen && $selectedShift) {
            $changes = app(PlanChangeService::class);
            if (! $selectedStaffing->closed && $selectedShift->revision !== $selectedShift->published_revision) {
                $planChanges = $changes->changes($selectedShift);
            } elseif ($selectedShift->published_revision) {
                $planChanges = $changes->publishedChanges($selectedShift->id, $selectedShift->published_revision);
            }
        }

        return view('livewire.operations.shift-management', [
            ...$this->pendingDistribution($from, $to),
            'distributionShift' => $distributionShift,
            'distributionCandidates' => $distributionCandidates,
            'distributionTravelAutoKey' => $distributionShift ? $this->travelContextKey($distributionShift->id, (int) $distributionShift->revision) : '',
            'nativeOperations' => $native,
            'qualificationTypes' => $native ? QualificationType::where('is_active', true)->orderBy('name')->get() : collect(),
            'shifts' => $shifts,
            'matchingShiftCount' => $matchingShiftCount,
            'planMap' => $this->viewMode === 'map' ? GermanyMap::planning($shifts, true) : null,
            'dailyGroups' => $dailyGroups,
            'orderGroups' => $orderGroups,
            'serviceGroups' => $serviceGroups,
            'selectedServiceMatchesFilters' => $selectedServiceMatchesFilters,
            'staffingGroups' => collect([
                'open' => 'Besetzung offen',
                'awaiting' => 'Bestätigung ausstehend',
                'staffed' => 'Besetzt',
                'closed' => 'Abgeschlossen / storniert',
            ])->map(fn (string $label, string $key): array => ['label' => $label, 'items' => $staffingGroups->get($key, collect())]),
            'displayTimezone' => $this->displayTimezone(),
            'selectedShift' => $selectedShift,
            'selectedStaffing' => $selectedStaffing,
            'candidates' => $candidates,
            'staffingTravelAutoKey' => $selectedShift ? $this->travelContextKey($selectedShift->id, (int) $selectedShift->revision) : '',
            'candidateTotal' => $rankedCandidates->count(),
            'candidateFilterOptions' => $loadCandidates ? app(ShiftStaffingCandidates::class)->filterOptions($selectedShift) : ['qualifications' => [], 'pools' => []],
            'selectedCandidate' => $this->employeeId ? User::with(['profile', 'currentTeam'])->find($this->employeeId) : null,
            'regionalEmployee' => $this->regionalEmployeeId ? User::with(['profile', 'currentTeam'])->find($this->regionalEmployeeId) : null,
            'feedback' => $feedback,
            'planChanges' => $planChanges,
            'orders' => $this->formOpen || $this->viewMode !== 'timeline'
                ? OrderSelection::options($this->orderSearch, [$this->orderId, $this->orderFilter], $this->customerFilter !== 'all' ? (int) $this->customerFilter : null) : collect(),
            'contextCustomer' => $this->customerFilter !== 'all' ? Customer::find((int) $this->customerFilter) : null,
            'employees' => $native ? collect() : User::dutyStaff()->with(['profile', 'currentTeam'])->orderBy('name')->get(),
            'statusOptions' => $this->enumOptions(ShiftStatus::class),
            'assignmentStatusOptions' => collect($this->enumOptions(ShiftAssignmentStatus::class))
                ->whereIn('value', ShiftAssignmentStatus::blockingValues())
                ->values()
                ->all(),
            'shiftCount' => $summary['shifts'],
            'requiredCount' => $summary['required'],
            'reservedCount' => $summary['reserved'],
            'confirmedCount' => $summary['confirmed'],
            'openCount' => $summary['open'],
        ]);
    }

    /** Independent of list filters: the header always represents the selected planning period. */
    private function pendingDistribution(Carbon $from, Carbon $to): array
    {
        $closedOrders = [OrderStatus::Completed->value, OrderStatus::Invoiced->value, OrderStatus::Cancelled->value];
        $pendingShifts = $this->pendingShiftQuery($from, $to)->paginate(25, ['*'], 'distributionShiftsPage');

        $unplannedOrders = Order::query()->with('customer')
            ->when($this->customerFilter !== 'all', fn (Builder $query) => $query->where('customer_id', (int) $this->customerFilter))
            ->whereNotIn('status', $closedOrders)
            ->where('ends_at', '>', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc())
            ->whereDoesntHave('shifts', fn (Builder $query) => $query->where('status', '!=', ShiftStatus::Cancelled->value))
            ->orderBy('starts_at')->orderBy('id')
            ->paginate(25, ['*'], 'distributionOrdersPage');

        // Assignments or deletions may empty the last page while this view stays open.
        if ($pendingShifts->currentPage() > $pendingShifts->lastPage() || $unplannedOrders->currentPage() > $unplannedOrders->lastPage()) {
            $this->setPage(min($pendingShifts->currentPage(), $pendingShifts->lastPage()), 'distributionShiftsPage');
            $this->setPage(min($unplannedOrders->currentPage(), $unplannedOrders->lastPage()), 'distributionOrdersPage');

            return $this->pendingDistribution($from, $to);
        }

        // These day indicators describe only the displayed 25-row page, not
        // unseen shifts on the same date or the full-period progress above.
        $timezone = config('operations.display_timezone', 'Europe/Berlin');
        $pendingShiftDayCounts = $pendingShifts->getCollection()
            ->groupBy(fn (Shift $shift) => $shift->starts_at->setTimezone($timezone)->toDateString())
            ->map(fn (Collection $items): array => [
                'shifts' => $items->count(),
                'open_places' => (int) $items->sum(fn (Shift $shift) => max(0, (int) $shift->required_staff - (int) $shift->reserved_count)),
                'requested_places' => (int) $items->sum('requested_count'),
            ])->all();

        // Fortschritt für den Zeitraum, ebenfalls unabhängig von Listenfiltern.
        $periodShifts = Shift::query()
            ->withCount(['assignments as reserved_count' => fn (Builder $query) => $query->whereIn('status', ShiftAssignmentStatus::blockingValues())])
            ->where('status', '!=', ShiftStatus::Cancelled->value)
            ->whereHas('order', fn (Builder $query) => $query->whereNotIn('status', $closedOrders))
            ->where('ends_at', '>', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc())
            ->get(['id', 'required_staff']);
        $distributionProgress = [
            'required' => (int) $periodShifts->sum('required_staff'),
            'reserved' => (int) $periodShifts->sum(fn (Shift $shift) => min((int) $shift->required_staff, (int) $shift->reserved_count)),
        ];

        return compact('pendingShifts', 'pendingShiftDayCounts', 'unplannedOrders', 'distributionProgress');
    }

    private function pendingShiftQuery(Carbon $from, Carbon $to): Builder
    {
        $closedOrders = [OrderStatus::Completed->value, OrderStatus::Invoiced->value, OrderStatus::Cancelled->value];
        $reserved = ShiftAssignment::query()->selectRaw('count(*)')
            ->whereColumn('shift_assignments.shift_id', 'shifts.id')
            ->whereIn('status', ShiftAssignmentStatus::blockingValues());

        return $this->customerShifts()
            ->with(['order.customer'])
            ->withCount([
                'assignments as reserved_count' => fn (Builder $query) => $query->whereIn('status', ShiftAssignmentStatus::blockingValues()),
                'assignments as requested_count' => fn (Builder $query) => $query->where('status', ShiftAssignmentStatus::Requested->value),
            ])
            ->whereNotIn('status', [ShiftStatus::Completed->value, ShiftStatus::Cancelled->value])
            ->whereHas('order', fn (Builder $query) => $query->whereNotIn('status', $closedOrders))
            ->where('ends_at', '>', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc())
            ->where('required_staff', '>', $reserved)
            ->orderBy('starts_at')->orderBy('id');
    }

    /** @return array{shifts: int, required: int, reserved: int, confirmed: int, open: int} */
    private function staffingSummary(Collection $shifts): array
    {
        $summary = ['shifts' => 0, 'required' => 0, 'reserved' => 0, 'confirmed' => 0, 'open' => 0];
        foreach ($shifts as $shift) {
            if (in_array($shift->status, [ShiftStatus::Completed, ShiftStatus::Cancelled], true)) {
                continue;
            }
            $reserved = $shift->assignments->filter(fn (ShiftAssignment $assignment): bool => $assignment->status->blocksAvailability())->count();
            $summary['shifts']++;
            $summary['required'] += $shift->required_staff;
            $summary['reserved'] += $reserved;
            $summary['confirmed'] += $shift->assignments->where('status', ShiftAssignmentStatus::Confirmed)->count();
            $summary['open'] += max(0, $shift->required_staff - $reserved);
        }

        return $summary;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function resolvedRange(): array
    {
        $timezone = $this->displayTimezone();
        try {
            $from = Carbon::createFromFormat('!Y-m-d', $this->rangeFrom, $timezone)->startOfDay();
        } catch (\Throwable) {
            $from = now($timezone)->startOfWeek()->startOfDay();
            $this->rangeFrom = $from->toDateString();
        }

        try {
            $to = Carbon::createFromFormat('!Y-m-d', $this->rangeTo, $timezone)->endOfDay();
        } catch (\Throwable) {
            $to = $from->copy()->addWeeks(2)->endOfDay();
            $this->rangeTo = $to->toDateString();
        }

        if ($to->lessThan($from)) {
            $to = $from->copy()->endOfDay();
            $this->rangeTo = $to->toDateString();
        }

        if ($from->diffInDays($to) > 93) {
            $to = $from->copy()->addDays(93)->endOfDay();
            $this->rangeTo = $to->toDateString();
        }

        return [$from, $to];
    }

    private function resetShiftForm(): void
    {
        $this->reset([
            'editingShiftId', 'orderId', 'orderSearch', 'title', 'roleName', 'startsAt', 'endsAt', 'locationName', 'notes',
        ]);
        $this->timezone = 'Europe/Berlin';
        $this->editingRevision = null;
        $this->plannedBreakMinutes = 0;
        $this->qualificationIds = [];
        $this->requiredStaff = 1;
        $this->status = $this->enumDefault(ShiftStatus::class, 'draft');
        $this->resetValidation();
    }

    public function publish(int $id, int $revision, PlanPublicationService $service): void
    {
        $this->ensureAdmin();
        OperationsAccess::requireReady();
        $service->publish(Shift::findOrFail($id), $revision, auth()->user());
        $this->dispatch('swal:toast', type: 'success', text: 'Dienst veröffentlicht.');
    }
}
