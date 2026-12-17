<?php

namespace App\Livewire\Operations;

use App\Livewire\Concerns\ResetsPageOnFilterChange;
use App\Livewire\Operations\Concerns\EditsRotationCycleForm;
use App\Livewire\Operations\Concerns\PreviewsPlanProposals;
use App\Models\PlanningTeam;
use App\Models\PlanVariant;
use App\Models\QualificationBundle;
use App\Models\QualificationType;
use App\Models\RotationCycle;
use App\Models\Shift;
use App\Models\ShiftDependency;
use App\Models\User;
use App\Models\WorkforcePool;
use App\Services\Operations\PlanningCapacityService;
use App\Services\Operations\PlanningEnhancementService;
use App\Services\Operations\RotationPlanningService;
use App\Support\Operations\PlanningOverview;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Planungswerkzeuge der Disposition: Kapazität, Qualifikationsbündel, Verteilung,
 * Rotationen, Teams, Dienstketten, Stellenplanung und Planvorschlag.
 *
 * Alle Reiter gehören zum Fachbereich Planung und teilen Zeitraum, Ziele und den
 * Formulardialog; deshalb bleibt es eine Komponente. In Concerns liegen:
 *   - EditsRotationCycleForm (Zyklusdienste und Ausnahmen im Rotationsformular)
 *   - PreviewsPlanProposals  (Vorschau, Übernahme als Planvariante, Variantenfreigabe)
 *
 * Der Reiter „Kapazität“ hat eine Filterzeile, die sofort wirkt, Kennzahlen für den
 * gewählten Zeitraum und eine Dienstliste in Seiten zu je 25 (Unterdeckung zuerst).
 */
class PlanningEnhancements extends Component
{
    // Ohne Seitenzahl in der Adresse: Zeitraum und Filter stehen dort auch nicht, die Zahl allein wäre beim Neuladen falsch.
    use EditsRotationCycleForm, PreviewsPlanProposals, ResetsPageOnFilterChange, WithoutUrlPagination, WithPagination;

    /** Seitenname der Dienstliste. „page“ ist auf den Dispositionsseiten bereits ein Routenparameter. */
    public const CAPACITY_PAGE = 'capacityPage';

    public const CAPACITY_PER_PAGE = 25;

    #[Locked]
    public bool $personal = false;

    #[Locked]
    public bool $embedded = false;

    #[Locked]
    public string $tab = 'capacity';

    #[Locked]
    public string $modal = '';

    #[Locked]
    public ?int $recordId = null;

    #[Locked]
    public ?int $revision = null;

    #[Locked]
    public ?int $shiftRevision = null;

    #[Locked]
    public array $preview = [];

    #[Locked]
    public array $chainRevisions = [];

    public bool $formOpen = false;

    public array $form = [];

    public string $from = '';

    public string $until = '';

    public array $filters = ['location' => '', 'role' => '', 'pool_id' => null];

    /** Kapazität: nur Dienste mit Unterdeckung zeigen. */
    #[Locked]
    public bool $shortOnly = false;

    public array $unfavourableRoles = [];

    public array $goals = ['wish_weight' => 30, 'load_weight' => 1, 'night_weight' => 10, 'weekend_weight' => 10, 'night_start' => '22:00', 'night_end' => '06:00'];

    public function mount(bool $personal = false, string $tab = 'capacity', bool $embedded = false): void
    {
        $this->personal = $personal;
        $this->embedded = $embedded;
        $this->access();
        [$this->from, $this->until] = PlanningOverview::period();
        $this->setTab($tab);
    }

    /** Zeitraum, Tätigkeit, Standort und Pool wirken sofort; die Dienstliste beginnt dann wieder auf Seite 1. */
    protected function pageResetProperties(): array
    {
        return ['filters', 'from', 'until'];
    }

    protected function filterPageName(): string
    {
        return self::CAPACITY_PAGE;
    }

    protected function beforeFilterReset(string $property): void
    {
        $this->access();
    }

    /** Übernimmt den Zeitraum aus der Filterzeile der Kapazität. */
    public function applyPeriod(string $from, string $until): void
    {
        $this->access();
        abort_unless($this->tab === 'capacity', 422);
        try {
            // Format und Höchstdauer (94 Tage) prüft der Dienst – dieselbe Grenze wie beim Laden der Liste.
            app(PlanningCapacityService::class)->range($from, $until);
        } catch (HttpException) {
            throw ValidationException::withMessages(['until' => 'Bitte höchstens 94 Tage auswählen.']);
        }
        $this->from = $from;
        $this->until = $until;
        $this->resetPage(self::CAPACITY_PAGE);
        $this->resetValidation(['from', 'until']);
    }

    /** Schalter „Nur Unterdeckung“ – auch über die Kennzahl „Unterdeckung“. */
    public function toggleShortOnly(): void
    {
        $this->access();
        abort_unless($this->tab === 'capacity', 422);
        $this->shortOnly = ! $this->shortOnly;
        $this->resetPage(self::CAPACITY_PAGE);
    }

    private function access(): void
    {
        abort_if($this->personal, 403);
        abort_unless(auth()->user(), 403);
        app(PlanningEnhancementService::class)->access(auth()->user());
    }

    public function setTab(string $tab): void
    {
        $this->access();
        abort_unless(in_array($tab, ['bundles', 'capacity', 'fairness', 'rotations', 'teams', 'chains', 'positions', 'optimizer'], true), 422);
        $this->tab = $tab;
        $this->formOpen = false;
        $this->preview = [];
        $this->modal = '';
        $this->recordId = null;
        $this->revision = null;
        $this->resetValidation();
    }

    public function edit(string $modal, ?int $id = null): void
    {
        $this->access();
        abort_unless(in_array($modal, ['bundle', 'bundle-coverage', 'attach', 'team', 'bulk', 'rotation', 'rotation-preview', 'chain', 'position'], true), 422);
        $this->modal = $modal;
        $this->recordId = $id;
        $this->revision = null;
        $this->shiftRevision = null;
        $this->preview = [];
        $this->chainRevisions = [];
        $this->resetValidation();
        $this->form = match ($modal) {
            'bundle-coverage' => ['date' => $this->from],
            'bundle' => ['name' => '', 'role_name' => '', 'qualification_ids' => [], 'development_ids' => []],'attach' => ['shift_id' => '', 'scope' => 'Dienst'],'team' => ['name' => '', 'user_ids' => [], 'is_active' => true],'bulk' => ['team_id' => $id, 'shift_ids' => []],'rotation' => ['name' => '', 'anchor' => $this->from, 'cycle_days' => 7, 'timezone' => config('operations.display_timezone', 'Europe/Berlin'), 'slots' => [['day' => 0, 'shift_id' => '', 'team_id' => null, 'offset' => 0]], 'exceptions' => []],'rotation-preview' => ['from' => $this->from, 'until' => $this->until],'chain' => ['predecessor_id' => '', 'successor_id' => '', 'transfer_minutes' => 0, 'train_code' => '', 'vehicle_code' => '', 'handover_location' => '', 'same_employee' => false],'position' => ['name' => '', 'role_name' => '', 'location_name' => '', 'from' => $this->from, 'until' => $this->until, 'target_fte' => 1, 'full_time_week_minutes' => null, 'qualification_ids' => []]
        };
        if ($id) {
            $record = match ($modal) {
                'bundle','bundle-coverage','attach' => QualificationBundle::findOrFail($id),'team','bulk' => PlanningTeam::findOrFail($id),'rotation','rotation-preview' => RotationCycle::findOrFail($id),default => abort(422)
            };
            $this->revision = $record->revision;
            if ($modal === 'bundle') {
                $this->form = ['name' => $record->name, 'role_name' => $record->role_name, 'qualification_ids' => collect($record->requirements)->where('mandatory', true)->pluck('id')->all(), 'development_ids' => collect($record->requirements)->where('mandatory', false)->pluck('id')->all()];
            }
            if ($modal === 'team') {
                $this->form = $record->only(['name', 'user_ids', 'is_active']);
            }
            if ($modal === 'rotation') {
                $this->form = $record->only(['name', 'anchor', 'cycle_days', 'timezone', 'slots', 'exceptions']);
            }
        }
        $this->formOpen = true;
    }

    public function updatedForm(mixed $value, string $key): void
    {
        $this->access();
        $this->preview = [];
        if ($this->modal === 'attach' && $key === 'shift_id') {
            $this->shiftRevision = Shift::findOrFail((int) $value)->revision;
        }
        if ($this->modal === 'chain' && in_array($key, ['predecessor_id', 'successor_id'], true)) {
            $this->chainRevisions[$key] = Shift::findOrFail((int) $value)->revision;
        }
    }

    public function save(): void
    {
        $this->access();
        $service = app(PlanningEnhancementService::class);
        $actor = auth()->user();
        match ($this->modal) {
            'bundle' => $service->createBundle($this->form, $actor, $this->recordId, $this->revision),
            'attach' => $service->attachBundle((int) $this->form['shift_id'], (int) $this->shiftRevision, (int) $this->recordId, (int) $this->revision, $this->form['scope'], $actor),
            'team' => $service->saveTeam($this->recordId, $this->revision, $this->form, $actor),
            'rotation' => app(RotationPlanningService::class)->save($this->recordId, $this->revision, $this->form, $actor),
            'chain' => $service->createDependency($this->form + ['predecessor_revision' => $this->chainRevisions['predecessor_id'] ?? 0, 'successor_revision' => $this->chainRevisions['successor_id'] ?? 0], $actor),
            'position' => $service->createPosition($this->form, $actor),default => abort(422)
        };
        $this->formOpen = false;
        $this->dispatch('operations-plan-changed');
        session()->flash('operations.saved', 'Gespeichert.');
    }

    public function approve(int $id, int $revision): void
    {
        $this->access();
        match ($this->tab) {
            'bundles' => app(PlanningEnhancementService::class)->approveBundle($id, $revision, auth()->user()),'positions' => app(PlanningEnhancementService::class)->approvePosition($id, $revision, auth()->user()),default => abort(422)
        };
        session()->flash('operations.saved', 'Freigegeben.');
    }

    public function render()
    {
        $this->access();
        $actor = auth()->user();
        $capacity = app(PlanningCapacityService::class);
        $pools = WorkforcePool::where('is_active', true)->orderBy('name')->get();
        $capacityView = $this->tab === 'capacity' ? $this->capacityView($capacity, $actor, $pools) : null;
        $matrix = $capacityView['matrix'] ?? ['duties' => [], 'demands' => [], 'weeks' => [], 'limited' => false];
        $rows = match ($this->tab) {
            'bundles' => QualificationBundle::orderBy('name')->orderByDesc('version')->limit(200)->get(),'teams' => PlanningTeam::orderBy('name')->limit(200)->get(),'rotations' => RotationCycle::orderBy('name')->limit(200)->get(),'chains' => ShiftDependency::orderByDesc('id')->limit(200)->get(),'positions' => collect($capacity->positions($this->from, $actor))->map(fn ($r) => (object) $r),'fairness' => collect($capacity->fairness($this->from, $this->until, ['night_start' => $this->goals['night_start'], 'night_end' => $this->goals['night_end'], 'unfavourable_roles' => $this->unfavourableRoles], $actor))->map(fn ($r) => (object) $r),default => $capacityView['items'] ?? collect()
        };

        return view('livewire.operations.planning-enhancements', ['items' => $rows, 'matrix' => $matrix, 'people' => User::dutyStaff()->orderBy('name')->get(), 'types' => QualificationType::where('is_active', true)->orderBy('name')->get(), 'shifts' => $this->tab === 'capacity' && ! $this->formOpen ? collect() : Shift::notCancelled()->where('starts_at', '>=', now()->utc())->orderBy('starts_at')->limit(500)->get(), 'teams' => PlanningTeam::where('is_active', true)->orderBy('name')->get(), 'pools' => $pools, 'variants' => $this->tab === 'optimizer' ? PlanVariant::whereIn('status', ['draft', 'approved'])->orderByDesc('id')->limit(100)->get() : collect(),
            'capacitySummary' => $capacityView['summary'] ?? null, 'capacityOptions' => $capacityView['options'] ?? ['roles' => [], 'locations' => []], 'capacityPeriodError' => $capacityView['periodError'] ?? null, 'capacityPeriodLabel' => $capacityView['periodLabel'] ?? '']);
    }

    /**
     * Daten des Reiters „Kapazität“: geprüfte Filter, Kennzahlen des Zeitraums und die
     * Dienstliste – Unterdeckung zuerst (größte zuerst), dann nach Beginn, 25 je Seite.
     *
     * @return array{matrix: array, items: LengthAwarePaginator, summary: array, options: array, periodError: ?string, periodLabel: string}
     */
    private function capacityView(PlanningCapacityService $capacity, User $actor, Collection $pools): array
    {
        $options = ['roles' => [], 'locations' => []];
        $periodError = null;
        $periodLabel = 'Zeitraum wählen';
        try {
            [$start, $end] = $capacity->range($this->from, $this->until);
            // $end ist der Tag nach „Bis“.
            $periodLabel = $start->format('d.m.').' – '.$end->subDay()->format('d.m.Y');
            // Auswahl aus den Diensten des Zeitraums statt Freitext.
            foreach (['roles' => 'role_name', 'locations' => 'location_name'] as $key => $column) {
                $options[$key] = Shift::notCancelled()->during($start, $end)->whereNotNull($column)->where($column, '!=', '')->distinct()->orderBy($column)->limit(200)->pluck($column)->all();
            }
        } catch (ValidationException|HttpException) {
            // „from“/„until“ sind auch per wire:model erreichbar: ungültige Werte laden keine Liste.
            $periodError = 'Der Zeitraum ist ungültig. Bitte einen Zeitraum von höchstens 94 Tagen wählen.';
        }

        // Filterwerte aus dem Browser gelten nur, wenn sie in den angebotenen Listen stehen.
        $poolId = $this->filters['pool_id'] ?? null;
        $poolId = is_scalar($poolId) && ctype_digit((string) $poolId) ? (int) $poolId : 0;
        $this->filters = [
            'location' => in_array($this->filters['location'] ?? '', $options['locations'], true) ? $this->filters['location'] : '',
            'role' => in_array($this->filters['role'] ?? '', $options['roles'], true) ? $this->filters['role'] : '',
            'pool_id' => $pools->contains('id', $poolId) ? $poolId : null,
        ];

        $matrix = $periodError === null
            ? $capacity->matrix($this->from, $this->until, array_map(fn ($value) => $value === '' ? null : $value, $this->filters), $actor)
            : ['duties' => [], 'demands' => [], 'weeks' => [], 'limited' => false];
        $duties = collect($matrix['duties'])->values();
        // Der Dienst liefert nach Beginn sortiert; „position“ hält diese Reihenfolge innerhalb gleicher Unterdeckung.
        $sorted = $duties->map(fn (array $row, int $index) => $row + ['position' => $index])
            ->sort(fn (array $a, array $b) => [$b['missing'], $a['position']] <=> [$a['missing'], $b['position']])->values();
        if ($this->shortOnly) {
            $sorted = $sorted->where('missing', '>', 0)->values();
        }

        // Die Seitenzahl kommt aus dem Browser: auf den vorhandenen Bereich begrenzen.
        $lastPage = max(1, (int) ceil($sorted->count() / self::CAPACITY_PER_PAGE));
        $requested = $this->getPage(self::CAPACITY_PAGE);
        $page = min(max(1, is_numeric($requested) ? (int) $requested : 1), $lastPage);
        if ($requested !== $page) {
            $this->setPage($page, self::CAPACITY_PAGE);
        }
        // Die Tabelle braucht eine Zahl als Zeilenschlüssel; der Dienst liefert „shift-<id>“.
        $items = new LengthAwarePaginator(
            $sorted->forPage($page, self::CAPACITY_PER_PAGE)->values()->map(fn (array $row) => (object) (['id' => (int) substr((string) $row['id'], 6)] + $row)),
            $sorted->count(), self::CAPACITY_PER_PAGE, $page, ['path' => request()->url(), 'pageName' => self::CAPACITY_PAGE],
        );

        return ['matrix' => $matrix, 'items' => $items, 'summary' => PlanningCapacityService::summarize($duties), 'options' => $options, 'periodError' => $periodError, 'periodLabel' => $periodLabel];
    }
}
