<section class="rt-disposition rt-unified-inbox" data-disposition-viewport="inbox" aria-label="Gemeinsamer Eingang" wire:poll.visible.15s x-data="{}">
    <x-ui.page-header-actions target="search" wire:key="unified-inbox-filters-{{ $this->getId() }}">
        <div class="ops-actions rt-unified-inbox__actions">
                <x-ui.navigation.status-menu class="rt-unified-inbox__statuses" variant="dropdown"
                    :dropdown-id="'unified-inbox-status-'.$this->getId()"
                    :options="$this::FILTERS" :value="$status" action="setStatus"
                    :counts="collect($this::FILTERS)->map(fn ($label, $key) => $key === 'all' ? $counts->sum() : ($counts[$key] ?? 0))->all()" />
                <label class="sr-only" for="unified-channel-{{ $this->getId() }}">Quelle oder Verarbeitung</label>
                <x-ui.forms.select id="unified-channel-{{ $this->getId() }}" class="rt-unified-inbox__select" wire:model.live="channel" aria-label="Quelle oder Verarbeitung">
                    <option value="all" data-icon-class="far fa-layer-group">Alle Quellen</option>
                    <option value="email" data-icon-class="far fa-envelope">E-Mail</option>
                    <option value="portal" data-icon-class="far fa-globe">Portal</option>
                    <option value="phone" data-icon-class="far fa-phone">Telefon</option>
                    <option value="manual" data-icon-class="far fa-edit">Manuell</option>
                    <option value="ai" data-icon-class="far fa-sparkles">AI-verarbeitet</option>
                    <option value="import" data-icon-class="far fa-file-import">Import</option>
                </x-ui.forms.select>
        </div>
    </x-ui.page-header-actions>
    <x-ui.page-header-actions target="action-list" wire:key="unified-inbox-actions-{{ $this->getId() }}">
        <div class="ops-actions rt-unified-inbox__actions">
                @if(isset($sections['ai-intake']) || isset($sections['imports']))
                    <details class="rt-unified-inbox__more" wire:ignore.self x-on:click="if ($event.target.closest('button')) $el.open = false" x-on:click.outside="$el.open = false" x-on:keydown.escape.stop="$el.open = false"><summary aria-label="Weitere Eingangsaktionen"><i class="far fa-ellipsis-h" aria-hidden="true"></i></summary><div>
                        @if(isset($sections['ai-intake']))<button type="button" wire:click="create('ai')">Text / Datei mit AI erfassen</button>@endif
                        @if(isset($sections['imports']))<button type="button" wire:click="create('import')">CSV / Text prüfen</button>@endif
                    </div></details>
                @endif
            @if($mailboxAvailable)<x-ui.buttons.button-basic mode="secondary" type="button" wire:click="openMailbox" wire:loading.attr="disabled" wire:target="openMailbox" aria-label="Dispositionspostfach öffnen" title="Dispositionspostfach öffnen"><i class="far fa-envelope" aria-hidden="true"></i><span>Postfach</span></x-ui.buttons.button-basic>@endif
            @if(isset($sections['overview']))<x-ui.buttons.button-basic class="rt-unified-inbox__create" mode="primary" type="button" wire:click="create" aria-label="Eingang erfassen" title="Eingang erfassen"><i class="far fa-plus" aria-hidden="true"></i></x-ui.buttons.button-basic>@endif
        </div>
    </x-ui.page-header-actions>
    <section class="rt-disposition-panel" data-disposition-list>
        <div data-disposition-list-content wire:loading.class="opacity-60" wire:target="setStatus,channel,resetFilters,gotoPage,nextPage,previousPage">
            <x-tables.table :columns="[
                ['label' => 'Vorgang / Kunde', 'key' => 'title', 'width' => 'minmax(0,2fr)'],
                ['label' => 'Quelle', 'key' => 'channel', 'width' => 'minmax(0,.8fr)'],
                ['label' => 'Bearbeitung', 'key' => 'status', 'width' => 'minmax(0,1fr)'],
                ['label' => 'Nächster Schritt', 'key' => 'next', 'width' => 'minmax(0,1.3fr)'],
            ]" :items="$rows" table-key="unified-inbox" data-table-pagination-key="unified-inbox"
                detail-action="openRow" :detail-on-click="true" row-view="components.tables.rows.inquiries.unified-inbox-row"
                :row-context="['canDecideSubmissions' => $canDecideSubmissions]"
                :flush-top="true" :scroll-body="true" label="Gemeinsamer Eingang" data-disposition-list-table
                empty="Keine Eingänge vorhanden. Neue Anfragen und offene Prüfungen erscheinen hier.">
                @if($rows->isEmpty() && ($status !== 'all' || $channel !== 'all'))
                    <x-slot:empty>
                        <x-ui.empty-state variant="inline" title="Keine Eingänge für diese Auswahl.">
                            <x-slot:action>
                                <x-ui.buttons.button-basic type="button" mode="link" size="sm" wire:click="resetFilters">Filter zurücksetzen</x-ui.buttons.button-basic>
                            </x-slot:action>
                        </x-ui.empty-state>
                    </x-slot:empty>
                @endif
            </x-tables.table>
        </div>
        <div class="rt-disposition-pagination"><x-tables.pagination :paginator="$rows" table-key="unified-inbox" label="Eingangsseiten" /></div>
    </section>
    @if($mailboxAvailable)<livewire:operations.disposition-mailbox :key="'disposition-mailbox-'.$this->getId()" />@endif
    @if($detail)
        @if($detail['kind'] === 'inquiry')
            <livewire:operations.inquiry-inbox :initial-inquiry-id="$detail['id']" :customer-id="$detail['customer']" :modal-only="true" :key="'unified-detail-'.$detailRevision" />
        @elseif($detail['kind'] === 'ai')
            <livewire:operations.ai-intake-inbox :initial-intake-id="$detail['id']" :customer-id="$detail['customer']" :modal-only="true" :key="'unified-detail-'.$detailRevision" />
        @elseif($detail['kind'] === 'import')
            <livewire:operations.service-fulfilment tab="imports" :initial-record-id="$detail['id']" :embedded="true" :modal-only="true" :key="'unified-detail-'.$detailRevision" />
        @else
            <livewire:operations.customer-portal-management tab="requests" :customer-id="$detail['customer']" :initial-record-id="$detail['id']" :initial-source="$detail['kind']" :embedded="true" :modal-only="true" :key="'unified-detail-'.$detailRevision" />
        @endif
    @endif
</section>
