<section class="rt-ops ops-stack min-w-0" aria-label="{{ $personal ? 'Meine Planung' : 'Dispositionsprozesse' }}">
    @php
        $tabs = $personal ? ['wishes'=>'Wünsche','offers'=>'Angebote','transfers'=>'Übergabe & Tausch'] : ['pools'=>'Pools','wishes'=>'Wünsche','periods'=>'Abgabefristen','offers'=>'Angebote','transfers'=>'Übergabe & Tausch','cases'=>'Ausfall & Ablösung'];
        $columns = match($tab) {
            'pools' => [['label'=>'Pool','key'=>'name'],['label'=>'Typ / Standort','key'=>'pool'],['label'=>'Mitarbeiter','key'=>'users_count']],
            'wishes' => [['label'=>'Mitarbeiter / Wunsch','key'=>'wish'],['label'=>'Zeitfenster','key'=>'window'],['label'=>'Aktion','key'=>'actions']],
            'periods' => [['label'=>'Abgabezeitraum','key'=>'name'],['label'=>'Zeitraum / Frist','key'=>'period']],
            'offers' => [['label'=>'Dienst','key'=>'offer'],['label'=>'Frist / Status','key'=>'offer_status'],['label'=>'Rückmeldung','key'=>'actions']],
            'transfers' => [['label'=>'Dienst / Beteiligte','key'=>'transfer'],['label'=>'Status','key'=>'transfer_status'],['label'=>'Aktion','key'=>'actions']],
            'cases' => [['label'=>'Dienst / Fall','key'=>'case'],['label'=>'Frist / Status','key'=>'case_status'],['label'=>'Aktion','key'=>'actions']],
        };
    @endphp
    <header class="ops-toolbar">
        @if(!$embedded)<x-ui.buttons.multi-toggle :id="'workforce-planning-area-'.$this->getId()" label="Planungsbereiche" :show-labels="true" :value="$tab" action="setTab"
            :options="collect($tabs)->map(fn ($label, $key) => ['value' => $key, 'label' => $label, 'icon' => ['pools' => 'fa-users', 'wishes' => 'fa-star', 'periods' => 'fa-calendar-alt', 'offers' => 'fa-hand-holding', 'transfers' => 'fa-exchange-alt', 'cases' => 'fa-user-clock'][$key] ?? 'fa-circle'])->values()->all()" />@endif
        @if($personal && $tab === 'wishes')<x-ui.buttons.button-basic type="button" wire:click="edit('wish')"><i class="far fa-plus" aria-hidden="true"></i>Wunsch einreichen</x-ui.buttons.button-basic>
        @elseif($personal && $tab === 'transfers')<x-ui.buttons.button-basic type="button" wire:click="edit('transfer')">Übergabe / Tausch anfragen</x-ui.buttons.button-basic>
        @elseif(!$personal && in_array($tab,['pools','periods','offers','cases']))<x-ui.buttons.button-basic type="button" wire:click="edit('{{ ['pools'=>'pool','periods'=>'period','offers'=>'offer','cases'=>'case'][$tab] }}')"><i class="far fa-plus" aria-hidden="true"></i>{{ ['pools'=>'Pool','periods'=>'Abgabefrist','offers'=>'Dienstangebot','cases'=>'Fall'][$tab] }} anlegen</x-ui.buttons.button-basic>@endif
    </header>
    <x-operations.feedback />
    @if($personal && $tab === 'wishes' && $periods->isNotEmpty())
        <x-tables.table :columns="[['label'=>'Abgabezeitraum','key'=>'name'],['label'=>'Frist','key'=>'due_at'],['label'=>'Abgabe','key'=>'submission_state']]" :items="$periods" row-view="components.tables.rows.planning.workforce-record-row" empty="Keine offenen Abgabefristen." />
    @endif
    <x-tables.table :columns="$columns" :items="$items" row-view="components.tables.rows.planning.workforce-record-row" empty="Keine Einträge." />
    <x-tables.pagination :paginator="$items" />

    @php
        $modalTitle = match($modal) {
            'wish' => $recordId ? 'Dienstwunsch bearbeiten' : 'Dienstwunsch einreichen',
            'pool' => 'Planungspool',
            'period' => 'Abgabefrist',
            'offer' => 'Dienstangebot',
            'transfer' => 'Übergabe / Tausch',
            'review-transfer' => 'Übergabe / Tausch prüfen',
            default => 'Ausfall / Ablösung',
        };
        $formPartial = match($modal) {
            'wish' => 'form-wish',
            'pool' => 'form-pool',
            'period' => 'form-period',
            'offer' => 'form-offer',
            'transfer' => 'form-transfer',
            'review-transfer' => 'review-transfer',
            'case' => $recordId ? 'form-case-edit' : 'form-case-new',
            default => null,
        };
        $canDecideTransfer = $modal === 'review-transfer' && $transferReview && ! $transferReview['ownRequest'];
    @endphp
    <x-operations.modal wire:model="formOpen" :title="$modalTitle" max-width="4xl">
        {{-- Eigener Schlüssel je Variante: beim Wechsel entsteht das Formular neu, Felder der vorigen Variante bleiben nicht hängen.
             Im Prüfdialog entscheiden nur die Knöpfe im Fuß; save() tut dort nichts. --}}
        <form id="workforce-planning-form-{{ $this->getId() }}" wire:key="workforce-planning-form-{{ $modal ?: 'none' }}-{{ $recordId ?? 'new' }}" wire:submit="save" class="ops-form rt-personal-form rt-employee-form rt-wfp-form" data-employee-form data-wfp-form="{{ $modal }}">
            @if($formPartial)
                @include('livewire.operations.partials.workforce-planning.'.$formPartial)
            @endif
        </form>
        {{-- Fußleiste in allen Varianten gleich: alles rechts, die Hauptaktion ganz rechts. --}}
        <x-slot:footer>
            <div @class(['rt-employee-form__actions rt-wfp-actions', 'rt-wfp-actions--decide' => $canDecideTransfer])>
                <x-ui.buttons.button-basic type="button" wire:click="$set('formOpen',false)">Abbrechen</x-ui.buttons.button-basic>
                @if($modal === 'review-transfer')
                    @if($canDecideTransfer)
                        <x-ui.buttons.button-basic type="button" wire:click="decideTransfer(false)" wire:loading.attr="disabled" wire:target="decideTransfer"><i class="far fa-times" aria-hidden="true"></i>Ablehnen</x-ui.buttons.button-basic>
                        <x-ui.buttons.button-basic mode="primary" type="button" wire:click="decideTransfer(true)" wire:loading.attr="disabled" wire:target="decideTransfer"><i class="far fa-check" aria-hidden="true"></i>Freigeben</x-ui.buttons.button-basic>
                    @endif
                @else
                    <x-ui.buttons.button-basic mode="primary" type="submit" :form="'workforce-planning-form-'.$this->getId()" wire:loading.attr="disabled" wire:target="save">{{ $modal === 'wish' ? ($recordId ? 'Änderungen speichern' : 'Wunsch einreichen') : 'Speichern' }}</x-ui.buttons.button-basic>
                @endif
            </div>
        </x-slot:footer>
    </x-operations.modal>
</section>
