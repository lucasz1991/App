<section class="ops-stack min-w-0" @if($headerInPage) data-disposition-viewport="offers" @endif aria-label="Angebote" x-data="{}">
    @if($headerInPage)
        <template x-teleport="[data-topbar-page-search]" wire:key="offers-topbar-search-{{ $this->getId() }}">
            <x-ui.forms.search context="page-topbar" wire:model.live.debounce.300ms="search" :results-count="$offers->count()" placeholder="Angebot oder Kunde suchen" aria-label="Angebote suchen" />
        </template>
        <x-ui.page-header-actions target="search" wire:key="offers-header-controls-{{ $this->getId() }}">
            <div class="rt-offers-header-controls">
                <label class="sr-only" for="case-offer-status-{{ $this->getId() }}">Angebotsstatus</label>
                <x-ui.forms.select id="case-offer-status-{{ $this->getId() }}" wire:model.live="status" aria-label="Angebotsstatus">
                    <option value="all" data-icon-class="far fa-layer-group">Alle Stände</option>
                    <option value="draft" data-icon-class="far fa-edit">Entwürfe</option>
                    <option value="offered" data-icon-class="far fa-paper-plane">Angeboten</option>
                    <option value="accepted" data-icon-class="far fa-check">Zugesagt</option>
                </x-ui.forms.select>
            </div>
        </x-ui.page-header-actions>
    @else
    <x-tables.toolbar id="commercial-offer-index" title="Angebote" :search-in-header="true" :filter-count="$this->activeFilterCount()" reset-action="resetFilters">
        <x-slot:search><x-ui.forms.search context="page" wire:model.live.debounce.300ms="search" placeholder="Angebot oder Kunde suchen" /></x-slot:search>
        <x-tables.filter-field label="Status" for="case-offer-status"><x-ui.forms.select id="case-offer-status" wire:model.live="status"><option value="all">Alle Stände</option><option value="draft">Entwürfe</option><option value="offered">Angeboten</option><option value="accepted">Zugesagt</option></x-ui.forms.select></x-tables.filter-field>
    </x-tables.toolbar>
    @endif
    <x-tables.table :columns="[['label'=>'Vorgang / Kunde','key'=>'case'],['label'=>'Angebotsstand','key'=>'revision'],['label'=>'Betrag netto','key'=>'total'],['label'=>'Status','key'=>'status']]" :items="$offers" :flush-top="$headerInPage" :scroll-body="$headerInPage" label="Angebote" data-disposition-list-table data-commercial-offer-list :row-tab-stop="false" :detail-on-click="true" detail-action="select" row-view="components.tables.rows.offers.case-offer-row" table-key="case-offers" data-table-pagination-key="case-offers" empty="Keine Angebote für diese Auswahl.">
        @if($offers->isEmpty())
            <x-slot:empty>
                <x-ui.empty-state variant="inline" :title="$this->activeFilterCount() ? 'Keine Angebote für diese Auswahl.' : 'Noch keine Angebote vorhanden.'">
                    <x-slot:action>
                        @if($this->activeFilterCount())
                            <x-ui.buttons.button-basic type="button" mode="link" size="sm" wire:click="resetFilters">Filter zurücksetzen</x-ui.buttons.button-basic>
                        @elseif($headerInPage && ! $inquiryId && ! $orderId && isset(\App\Livewire\Operations\CaseWorkspace::availableViews(auth()->user())['inbox']))
                            <x-ui.buttons.button-basic mode="link" size="sm" :href="\App\Support\Operations\OperationsPages::url('cases', ['view' => 'inbox', 'customer' => $customerId])">Zum Eingang</x-ui.buttons.button-basic>
                        @endif
                    </x-slot:action>
                </x-ui.empty-state>
            </x-slot:empty>
        @endif
    </x-tables.table>
    @if($headerInPage)<div data-disposition-list-pagination><x-tables.pagination :paginator="$offers" table-key="case-offers" label="Angebotsseiten" /></div>@else<x-tables.pagination :paginator="$offers" table-key="case-offers" label="Angebotsseiten" />@endif
    @if($selectedId)
        <livewire:operations.commercial-offers :subject-type="$selectedSubjectType" :subject-id="$selectedSubjectId" :initial-offer-id="$selectedId" :show-list="false" host="index" :key="'case-offer-detail-'.$selectedId.'-'.$detailGeneration" />
    @endif
</section>
