<?php

namespace App\Livewire\Operations;

use App\Livewire\Concerns\ResetsPageOnFilterChange;
use App\Livewire\Concerns\SortsTable;
use App\Livewire\Concerns\SyncsWorkspaceUrl;
use App\Models\AiIntakeProposal;
use App\Models\Customer;
use App\Models\CustomerPortalSubmissionItem;
use App\Models\OperationAudit;
use App\Models\OperationInquiry;
use App\Services\Operations\CommercialOfferService;
use App\Services\Operations\CustomerWorkflowService;
use App\Services\Operations\InquiryWorkflowService;
use App\Support\Operations\AiIntakeSchema;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsPages;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class InquiryInbox extends Component
{
    use ResetsPageOnFilterChange, SortsTable, SyncsWorkspaceUrl, WithPagination;

    public string $search = '';

    public string $filter = 'active';

    public string $statusFilter = 'all';

    #[Locked]
    public string $sortBy = 'updated_at';

    #[Locked]
    public string $sortDir = 'desc';

    private const SORTABLE_COLUMNS = ['title', 'customer', 'schedule', 'status', 'updated_at'];

    #[Locked]
    public ?int $selectedId = null;

    #[Locked]
    public ?int $revision = null;

    public bool $editing = false;

    public bool $detailOpen = false;

    public array $form = [];

    public string $amount = '';

    public string $terms = '';

    public string $acceptance = '';

    public bool $authorized = false;

    public string $duplicateId = '';

    #[Locked]
    public ?int $customerFilterId = null;

    #[Locked]
    public bool $consolidated = false;

    #[Locked]
    public bool $profileEmbedded = false;

    #[Locked]
    public string $detailSection = 'overview';

    private bool $mounting = false;

    public static function listState(array $query): array
    {
        $state = [];
        foreach (['search' => '', 'status' => 'all', 'filter' => 'active', 'detail' => 'overview'] as $name => $default) {
            $value = array_key_exists($name, $query) ? $query[$name] : $default;
            abort_unless(is_string($value) && mb_strlen($value) <= 100, 422);
            $state[$name] = $value;
        }
        abort_unless(in_array($state['status'], ['all', 'new', 'accepted'], true), 422);
        abort_unless(in_array($state['filter'], ['active', 'all', 'email', 'phone', 'portal', 'manual'], true), 422);
        abort_unless(in_array($state['detail'], ['overview', 'history'], true), 422);

        return $state;
    }

    #[Locked]
    public bool $modalOnly = false;

    public function mount(?int $initialInquiryId = null, ?int $customerId = null, bool $consolidated = false, bool $profileEmbedded = false, bool $modalOnly = false): void
    {
        $this->access();
        $this->mounting = true;
        abort_if($profileEmbedded && (! $consolidated || $customerId === null), 404);
        $this->profileEmbedded = $profileEmbedded;
        $this->modalOnly = $modalOnly;
        $this->consolidated = $consolidated;
        if ($consolidated && ! $profileEmbedded) {
            $state = self::listState(request()->query());
            $this->search = $state['search'];
            $this->statusFilter = $state['status'];
            $this->filter = $state['filter'];
            $this->detailSection = $state['detail'];
        }
        $this->customerFilterId = $customerId;
        if ($customerId !== null) {
            abort_unless($customerId > 0, 404);
            Customer::findOrFail($customerId);
        }
        if ($initialInquiryId !== null) {
            $this->select($initialInquiryId);
        } elseif ($modalOnly) {
            $this->create();
        }
        $this->mounting = false;
    }

    private function scopedQuery()
    {
        return OperationInquiry::query()->when($this->customerFilterId, fn ($query) => $query->where('customer_id', $this->customerFilterId));
    }

    private function portalSubmission(OperationInquiry $record): ?int
    {
        return Schema::hasTable('customer_portal_submission_items') ? CustomerPortalSubmissionItem::where('inquiry_id', $record->id)->value('submission_id') : null;
    }

    public function setDetailSection(string $section): void
    {
        $this->access();
        abort_unless(in_array($section, ['overview', 'history'], true), 422);
        if ($this->selectedId) {
            $this->scopedQuery()->findOrFail($this->selectedId);
        }
        $this->detailSection = $section;
        $this->syncUrl();
    }

    private function access(): void
    {
        OperationsAccess::authorize(auth()->user(), 'operations.inquiries.manage');
        OperationsAccess::requireReady();
    }

    public function activeFilterCount(): int
    {
        return (int) (trim($this->search) !== '')
            + (int) ($this->filter !== 'active')
            + (int) ($this->statusFilter !== 'all');
    }

    public function resetFilters(): void
    {
        $this->access();
        $this->search = '';
        $this->filter = 'active';
        $this->statusFilter = 'all';
        $this->resetPage();
        $this->syncUrl();
    }

    protected function pageResetProperties(): array
    {
        return ['search', 'filter', 'statusFilter'];
    }

    protected function afterFilterReset(string $property): void
    {
        $this->syncUrl();
    }

    public function updatedDetailOpen(bool $open): void
    {
        if ($this->consolidated && ! $open) {
            $this->close();
        }
    }

    protected function sortableColumns(): array
    {
        return self::SORTABLE_COLUMNS;
    }

    protected function authorizeTableSort(): void
    {
        $this->access();
    }

    public function close(): void
    {
        $this->access();
        $this->selectedId = null;
        $this->revision = null;
        $this->editing = false;
        $this->detailOpen = false;
        $this->detailSection = 'overview';
        $this->syncUrl();
    }

    #[On('operations-create')]
    public function create(): void
    {
        $this->access();
        $this->reset(['selectedId', 'revision', 'amount', 'terms', 'acceptance', 'authorized', 'duplicateId']);
        $this->form = ['channel' => 'manual', 'source_reference' => '', 'title' => '', 'original' => '', 'customer_id' => $this->customerFilterId ?? '', 'contact_name' => '', 'contact_email' => '', 'contact_phone' => '', 'starts_at' => '', 'ends_at' => '', 'timezone' => 'Europe/Berlin', 'location_name' => '', 'role_name' => '', 'required_staff' => 1];
        $this->editing = true;
        $this->detailOpen = true;
        $this->resetValidation();
        $this->syncUrl();
    }

    public function select(int $id): void
    {
        $this->access();
        $record = $this->scopedQuery()->findOrFail($id);
        // Ohne URL-Zustand (nicht konsolidiert) beginnt ein anderer Vorgang wieder im Reiter „Übersicht“.
        if (! $this->consolidated && $this->selectedId !== $id) {
            $this->detailSection = 'overview';
        }
        $this->selectedId = $id;
        $this->detailOpen = true;
        $this->revision = $record->revision;
        $this->editing = false;
        $this->form = $record->only(['channel', 'source_reference', 'title', 'original', 'customer_id', 'contact_name', 'contact_email', 'contact_phone', 'timezone', 'location_name', 'role_name', 'required_staff']);
        $this->form['starts_at'] = $record->starts_at?->format('Y-m-d\TH:i') ?? '';
        $this->form['ends_at'] = $record->ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->amount = isset($record->offer['amount_cents']) ? number_format($record->offer['amount_cents'] / 100, 2, '.', '') : '';
        $this->terms = $record->offer['terms'] ?? '';
        $this->reset(['acceptance', 'authorized', 'duplicateId']);
        $this->resetValidation();
        $this->syncUrl();
    }

    private function syncUrl(): void
    {
        if (! $this->consolidated || $this->profileEmbedded || $this->mounting) {
            return;
        }
        $this->access();
        $state = self::listState(['search' => $this->search, 'status' => $this->statusFilter, 'filter' => $this->filter, 'detail' => $this->detailSection]);
        $selectedId = $this->detailOpen ? $this->selectedId : null;
        if ($selectedId) {
            $this->scopedQuery()->findOrFail($selectedId);
        }
        $this->dispatchWorkspaceUrl('cases', [
            'view' => 'inbox', 'section' => 'overview', 'customer' => $this->customerFilterId,
            'search' => $state['search'], 'status' => $state['status'] === 'all' ? null : $state['status'],
            'filter' => $state['filter'] === 'active' ? null : $state['filter'],
            'inquiry' => $selectedId, 'detail' => $selectedId && $state['detail'] !== 'overview' ? $state['detail'] : null,
        ]);
    }

    public function save(InquiryWorkflowService $service): void
    {
        $this->access();
        $current = $this->selectedId ? $this->scopedQuery()->findOrFail($this->selectedId) : null;
        abort_if($current && $this->portalSubmission($current), 409, 'Portalvorgang über den Portaleingang bearbeiten.');
        abort_if($this->customerFilterId && (int) ($this->form['customer_id'] ?? 0) !== $this->customerFilterId, 422);
        $record = $service->save($current, $this->form, auth()->user(), $this->revision);
        $this->select($record->id);
    }

    public function transition(string $action, InquiryWorkflowService $service): void
    {
        $this->access();
        abort_unless($this->selectedId, 404);
        $current = $this->scopedQuery()->findOrFail($this->selectedId);
        abort_if($this->portalSubmission($current), 409, 'Portalentscheidung über den Portaleingang bearbeiten.');
        $record = $service->transition($current, $this->revision, $action, ['amount' => $this->amount, 'terms' => $this->terms, 'note' => $this->acceptance, 'authorized' => $this->authorized, 'original_id' => $this->duplicateId], auth()->user());
        if ($action === 'convert' && $record->order_id && auth()->user()->can('operations.manage') && AiIntakeSchema::ready()) {
            $manualProposal = AiIntakeProposal::where('inquiry_id', $record->id)->where('status', '!=', 'stale')->latest('id')->get()
                ->first(fn ($proposal) => ($proposal->payload['review_confirmation']['planning_mode'] ?? null) === 'manual');
            if ($manualProposal) {
                $this->redirect(OperationsPages::intakeFormUrl($manualProposal->intake_id), navigate: true);

                return;
            }
        }
        if ($this->consolidated && $action === 'convert' && $record->order_id && auth()->user()->can('operations.manage')) {
            $this->redirectRoute('operations.page', ['page' => 'cases', 'view' => 'orders', 'order' => $record->order_id, 'inquiry' => $record->id], navigate: true);

            return;
        }
        $this->select($record->id);
    }

    public function saveAndTakeDirectOrder(InquiryWorkflowService $service): void
    {
        $this->access();
        OperationsAccess::authorize(auth()->user(), 'operations.manage');
        $this->save($service);
        $this->takeDirectOrder($service);
    }

    public function takeDirectOrder(InquiryWorkflowService $service): void
    {
        $this->access();
        abort_unless($this->selectedId, 404);
        $current = $this->scopedQuery()->findOrFail($this->selectedId);
        abort_if($this->portalSubmission($current), 409, 'Portalentscheidung über den Portaleingang bearbeiten.');
        $record = $service->takeDirectOrder($current, $this->revision, auth()->user());
        $sourceId = AiIntakeSchema::ready() ? AiIntakeProposal::where('inquiry_id', $record->id)->where('status', '!=', 'stale')->latest('id')->value('intake_id') : null;
        $this->redirect($sourceId ? OperationsPages::intakeFormUrl($sourceId) : OperationsPages::url('cases', ['view' => 'orders', 'order' => $record->order_id, 'inquiry' => $record->id]), navigate: true);
    }

    public function openAssist(): void
    {
        $this->access();
        abort_if($this->editing, 409, 'Die offenen Angaben zuerst speichern.');
        $record = $this->scopedQuery()->findOrFail($this->selectedId);
        abort_unless($record->revision === $this->revision, 409, 'Die Anfrage wurde inzwischen geändert. Bitte den aktuellen Stand laden.');
        abort_if($this->portalSubmission($record), 409, 'Portalvorgang über den Portaleingang bearbeiten.');
        $this->detailOpen = false;
        $this->dispatch('open-inquiry-assist', inquiryId: $record->id, revision: $record->revision, customerId: $record->customer_id);
    }

    #[On('commercial-offer-updated')]
    public function refreshOffer(?int $inquiryId = null): void
    {
        $this->access();
        if ($inquiryId && $inquiryId === $this->selectedId) {
            $this->select($inquiryId);
        }
    }

    public function render()
    {
        $this->access();
        if ($this->consolidated) {
            self::listState(['search' => $this->search, 'status' => $this->statusFilter, 'filter' => $this->filter, 'detail' => $this->detailSection]);
        }
        $active = $this->scopedQuery()->whereNull('order_id')->whereNull('duplicate_of_id')->where('status', '!=', 'rejected');
        $statusCounts = (clone $active)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $query = $this->scopedQuery()->with('customer')->when($this->filter === 'active', fn ($q) => $q->whereNull('order_id')->whereNull('duplicate_of_id')->where('status', '!=', 'rejected'))
            ->when($this->filter !== 'active' && $this->filter !== 'all', fn ($q) => $q->where('channel', $this->filter))
            ->when(in_array($this->statusFilter, ['new', 'accepted'], true), fn ($q) => $q->where('status', $this->statusFilter))
            ->when(filled($this->search), fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', '%'.mb_substr($this->search, 0, 100).'%')->orWhereHas('customer', fn ($q) => $q->where('company_name', 'like', '%'.mb_substr($this->search, 0, 100).'%'))));

        $sortColumn = match ($this->sortBy) {
            'customer' => Customer::query()->select('company_name')->whereColumn('customers.id', 'operation_inquiries.customer_id')->limit(1),
            'schedule' => 'starts_at',
            'title', 'status' => $this->sortBy,
            default => 'updated_at',
        };
        $query->orderBy($sortColumn, $this->sortDir === 'asc' ? 'asc' : 'desc')->orderBy('id');

        $selected = $this->selectedId ? $this->scopedQuery()->with(['customer', 'order', 'duplicateOf'])->findOrFail($this->selectedId) : null;

        return view('livewire.operations.inquiry-inbox', [
            'summary' => [
                'active' => (int) $statusCounts->sum(),
                'new' => (int) $statusCounts->get('new', 0),
                'accepted' => (int) $statusCounts->get('accepted', 0),
                'offered' => (int) $statusCounts->get('offered', 0),
            ],
            'nextInquiries' => (clone $active)->with('customer:id,company_name')->whereIn('status', ['new', 'verified', 'offered', 'accepted'])
                ->orderByRaw("CASE WHEN status = 'accepted' THEN 0 ELSE 1 END")
                ->orderByRaw('CASE WHEN starts_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('starts_at')->oldest('updated_at')->orderBy('id')->limit(3)->get(),
            'inquiries' => $query->paginate(15),
            'selected' => $selected,
            'aiIntakeId' => $selected && AiIntakeSchema::ready() ? AiIntakeProposal::where('inquiry_id', $selected->id)->where('status', '!=', 'stale')->latest('id')->value('intake_id') : null,
            'portalSubmissionId' => $selected ? $this->portalSubmission($selected) : null,
            'customers' => Customer::where('is_active', true)->when($this->profileEmbedded, fn ($query) => $query->whereKey($this->customerFilterId))->orderBy('company_name')->get(['id', 'company_name']),
            'history' => $this->selectedId ? OperationAudit::where('subject_type', 'OperationInquiry')->where('subject_id', $this->selectedId)->with(['actor.profile', 'actor.currentTeam'])->latest('id')->limit(30)->get() : collect(),
            'customerWorkflowReady' => CustomerWorkflowService::ready(),
            'commercialReady' => CommercialOfferService::ready(),
            'activityCatalog' => ($this->editing || $selected) ? \App\Models\DutyActivity::catalogByCode() : collect(),
            'directOrder' => $selected && OperationAudit::where('subject_type', 'OperationInquiry')->where('subject_id', $selected->id)->where('action', 'inquiry.direct_order')->exists(),
        ]);
    }
}
