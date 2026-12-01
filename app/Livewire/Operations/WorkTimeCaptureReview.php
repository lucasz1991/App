<?php

namespace App\Livewire\Operations;

use App\Models\WorkTimeCaptureReceipt;
use App\Models\WorkTimeEntry;
use App\Services\Operations\OperationsAuditService;
use App\Services\Operations\PersonnelScopeService;
use App\Services\Operations\WorkTimeService;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsTransaction;
use App\Support\Operations\WorkTimeSchema;
use Illuminate\Support\Str;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\LazyCollection;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class WorkTimeCaptureReview extends Component
{
    use WithPagination;

    #[Locked]
    public bool $personal = false;

    #[Locked]
    public bool $withTimeCases = false;

    public string $cause = 'all';

    #[Locked]
    public ?int $selectedId = null;

    public bool $detailOpen = false;

    public string $note = '';

    public bool $confirmReview = false;

    public function mount(bool $personal = false, ?int $initialRecordId = null, bool $withTimeCases = false): void
    {
        $this->personal = $personal;
        $this->withTimeCases = $withTimeCases && ! $personal;
        $this->query();
        if ($initialRecordId) {
            $this->open($initialRecordId);
        }
    }

    private function query()
    {
        WorkTimeSchema::requireReady();
        if ($this->personal) {
            OperationsAccess::own(auth()->user(), auth()->id());
            $ids = [auth()->id()];
        } else {
            $ids = app(PersonnelScopeService::class)->visibleUserIds(auth()->user(), 'operations.time.review');
        }

        return WorkTimeCaptureReceipt::where('status', 'conflict')->when($ids !== null, fn ($q) => $q->whereHas('device', fn ($q) => $q->whereIn('user_id', $ids)));
    }

    public function open(int $id): void
    {
        $this->query()->findOrFail($id);
        $this->selectedId = $id;
        $this->note = '';
        $this->confirmReview = false;
        $this->resetValidation();
        $this->detailOpen = true;
    }

    public function updatedCause(): void
    {
        $this->resetPage('timeCasePage');
    }

    private function cases($conflicts): Paginator
    {
        $this->validateOnly('cause', ['cause' => 'in:all,conflict,plan,changed']);
        $rows = LazyCollection::make(function () use ($conflicts) {
            if (in_array($this->cause, ['all', 'conflict'], true)) {
                foreach ($conflicts->with('device.user:id,name')->lazyById(60) as $receipt) {
                    yield ['id' => $receipt->id, 'conflict' => true, 'name' => $receipt->device->user?->name,
                        'at' => $receipt->occurred_at->setTimezone(config('operations.display_timezone')), 'reason' => 'Erfassungskonflikt',
                        'action' => 'Gerätebuchung prüfen'];
                }
            }
            if ($this->cause === 'conflict') {
                return;
            }
            $query = app(PersonnelScopeService::class)->applyRelatedQuery(WorkTimeEntry::query(), auth()->user(), 'operations.time.review');
            $returned = fn ($q) => $q->where('action', 'returned');
            $query->where('status', 'submitted')->with('user:id,name', 'dutyStarts')->withExists(['revisions as resubmitted' => $returned]);
            if ($this->cause === 'changed') {
                $query->whereHas('revisions', $returned);
            } else {
                $query->where(function ($q) use ($returned) {
                    $q->whereNotNull('plan_snapshot->starts_at')->orWhereNotNull('plan_snapshot->day_review->duties');
                    if ($this->cause === 'all') {
                        $q->orWhereHas('revisions', $returned);
                    }
                });
            }
            $times = app(WorkTimeService::class);
            foreach ($query->lazyById(60) as $entry) {
                $plan = $times->deviatesFromPlan($entry);
                if (! $plan && ($this->cause === 'plan' || ! $entry->resubmitted)) {
                    continue;
                }
                $reasons = array_filter([$plan ? 'Planabweichung' : null, $entry->resubmitted ? 'Nach Rückgabe erneut eingereicht' : null]);
                yield ['id' => $entry->id, 'conflict' => false, 'name' => $entry->user?->name, 'at' => $entry->starts_at,
                    'reason' => implode(' · ', $reasons), 'action' => $entry->resubmitted ? 'Änderungsverlauf prüfen' : 'Plan und Ist prüfen'];
            }
        });
        $page = $this->getPage('timeCasePage');

        return new Paginator($rows->skip(($page - 1) * 15)->take(16)->values()->all(), 15, $page, ['pageName' => 'timeCasePage']);
    }

    public function openPersonalEvent(?string $eventKey): bool
    {
        abort_unless($this->personal, 403);
        if (! $eventKey || ! Str::isUuid($eventKey)) {
            return false;
        }
        $id = $this->query()->where('event_key', $eventKey)->value('id');
        if (! $id) {
            return false;
        }
        $this->open($id);

        return true;
    }

    public function prepareReview(): void
    {
        abort_if($this->personal, 403);
        $receipt = $this->query()->findOrFail($this->selectedId);
        abort_if((int) $receipt->device->user_id === auth()->id(), 403);
        $this->validate(['note' => 'required|string|min:5|max:1000']);
        $this->confirmReview = true;
    }

    public function reviewed(): void
    {
        abort_if($this->personal, 403);
        $this->validate(['note' => 'required|string|min:5|max:1000']);
        OperationsTransaction::run(function () {
            $receipt = $this->query()->lockForUpdate()->findOrFail($this->selectedId);
            $subjectId = (int) $receipt->device->user_id;
            abort_if($subjectId === auth()->id(), 403);
            app(PersonnelScopeService::class)->authorize(auth()->user(), $subjectId, 'operations.time.review');
            $receipt->update(['status' => 'reviewed', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()->utc(), 'review_note' => $this->note]);
            app(OperationsAuditService::class)->record($receipt, auth()->user(), 'time.capture_reviewed', ['note' => $this->note, 'applied' => false]);
        }, 3);
        $this->reset(['detailOpen', 'confirmReview', 'selectedId', 'note']);
        session()->flash('operations.saved', 'Prüfung dokumentiert. Keine Arbeitszeit automatisch geändert.');
    }

    public function render()
    {
        $query = $this->query();
        $selected = $this->detailOpen && $this->selectedId ? (clone $query)->with('device')->find($this->selectedId) : null;

        return view('livewire.operations.work-time-capture-review', [
            'cases' => $this->withTimeCases ? $this->cases($query) : null,
            'records' => $this->withTimeCases ? null : $query->latest('id')->paginate(10, ['*'], 'captureReviewPage'),
            'selected' => $selected, 'payload' => $selected?->payload,
        ]);
    }
}
