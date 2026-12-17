{{-- Formularbearbeitung eines Eingangs (Seitenfenster im gemeinsamen Gerüst): Kopf, Reiter, Reiterinhalte und Fuß.
     Ein x-data-Scope über alle Reiter; die Fußleiste liegt bewusst außerhalb von [data-intake-drawer]. --}}
@php
    $currentProposals = $selected->proposals->where('source_revision', $selected->source_revision)->where('status', '!=', 'stale');
    $customerMailSuppressed = $selected->processing_mode === 'manual' || $selected->proposals->contains(fn ($record) => ($record->payload['review_confirmation']['customer_communication'] ?? null) === 'off');
    $intakeNumber = 'AI-'.str_pad((string) $selected->id, 6, '0', STR_PAD_LEFT);
    $intakeSource = [
        'email' => ['E-Mail', 'fa-envelope'], 'manual' => ['Formular', 'fa-edit'], 'text' => ['Text', 'fa-align-left'],
        'file' => ['Datei', 'fa-file'], 'audio' => ['Sprachaufnahme', 'fa-microphone'],
    ][$selected->source_type] ?? ['Eingang', 'fa-inbox'];
    $intakeTabs = [
        'review' => ['label' => 'Bearbeiten', 'count' => $currentProposals->count() ?: null],
        'sources' => ['label' => 'Original & Anlagen', 'compactLabel' => 'Original', 'count' => ($selected->messages->count() + $selected->attachments->count()) ?: null],
        'communication' => ['label' => 'Verlauf', 'count' => ($selected->deliveries->count() + $selected->runs->count()) ?: null],
        'details' => ['label' => 'Prüfen', 'alert' => filled($selected->missing_fields) || filled($selected->error_code)],
    ];
@endphp
<div class="rt-ops-panel__mode rt-fenster-eingang" data-panel-mode="intake" data-fenster="eingang" wire:key="intake-panel-mode-{{ $selected->id }}">
    <div class="rt-ops-panel__accent" aria-hidden="true"></div>
    <x-operations.panel.header eyebrow="Eingang" :title="$selected->title ?: 'Eingang prüfen'" icon="fa-inbox" close-label="Eingang schließen">
        <x-slot:keyline>
            <span class="rt-ops-panel__fact rt-ops-panel__fact--strong rt-fenster-eingang__kennung">{{ $intakeNumber }}</span>
            <span class="rt-ops-panel__fact" data-intake-customer-assignment><i class="far fa-building" aria-hidden="true"></i><span class="sr-only">Kunde: </span>{{ $selected->customer?->company_name ?: 'Kunde noch nicht zugeordnet' }}</span>
            <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far {{ $intakeSource[1] }}" aria-hidden="true"></i>{{ $intakeSource[0] }}</span>
            @if($selected->created_at)
                <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-calendar" aria-hidden="true"></i><time datetime="{{ $selected->created_at->toIso8601String() }}">{{ $selected->created_at->timezone('Europe/Berlin')->format('d.m.Y, H:i') }}</time></span>
            @endif
        </x-slot:keyline>
        <x-slot:status><x-operations.status :value="$selected->status" :label="$labels[$selected->status] ?? 'Prüfung nötig'" /></x-slot:status>
    </x-operations.panel.header>

    <div class="rt-intake-drawer" data-intake-drawer data-active-tab="{{ $detailTab }}"
        x-data="{ editorFocusKey: null }"
        x-effect="
            const key = $wire.manualEditorOpen ? 'new-' + $wire.selectedId
                : ($wire.editingProposalId !== null ? 'position-' + $wire.editingProposalId
                : ($wire.customerEditorOpen ? 'customer-' + $wire.selectedId
                : ($wire.planningProposalId !== null ? 'planning-' + $wire.planningProposalId : null)));
            const previous = editorFocusKey;
            editorFocusKey = key;
            if (key !== previous &amp;&amp; $wire.detailTab === 'review') $nextTick(() => {
                if (!key) {
                    if (previous?.startsWith('position-')) $el.querySelector('[data-intake-edit-position]')?.focus({ preventScroll: true });
                    return;
                }
                const region = key.startsWith('customer-') ? $el.querySelector('.rt-intake-drawer__customer-form')
                    : (key.startsWith('planning-') ? $el.querySelector('[data-ai-intake-planning-editor]') : $el.querySelector('[data-intake-position-form]'));
                const target = region?.querySelector('input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled]),[role=combobox]:not([disabled]),button:not([disabled])');
                target?.focus({ preventScroll: true });
                target?.scrollIntoView({ block: 'nearest', behavior: 'auto' });
            });">
        <x-operations.panel.tabs label="Eingang bearbeiten" :id-prefix="'intake-drawer-'.$this->getId()" action="setDetailTab" model="detailTab" :active="$detailTab" :overflow-hint="true" :tabs="$intakeTabs" />

        <div class="rt-ops-panel__body rt-intake-drawer__workspace">
            <div class="rt-ops-panel__feedback"><x-operations.feedback /></div>
            {{-- Erscheint per CSS nur, wenn der Inhalt ein gekennzeichnetes Pflichtfeld enthält. --}}
            <p class="rt-ui-required-hint" data-required-hint><span aria-hidden="true">*</span> Pflichtfeld</p>
            @include('livewire.operations.partials.ai-intake-drawer-review')
            @include('livewire.operations.partials.ai-intake-drawer-details')
            @include('livewire.operations.partials.ai-intake-drawer-sources')
            @include('livewire.operations.partials.ai-intake-drawer-communication')
        </div>
    </div>

    @include('livewire.operations.partials.ai-intake-drawer-footer')
</div>
