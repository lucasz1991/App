<div @class(['rt-disposition rt-disposition--orders', 'space-y-6' => ! $embeddedDetail]) data-operations-orders
    @unless($embeddedDetail) data-service-detail-controller data-service-detail-panel-owner="{{ $this->getId() }}" x-data="rtServiceDetailPanel({ mode: 'orders' })" @endunless>
    @php
        $statusFilterIcons = [
            'all' => 'far fa-list text-rt-muted dark:text-rt-dark-muted',
            'requested' => 'far fa-inbox text-amber-600 dark:text-amber-400',
            'confirmed' => 'far fa-check-circle text-emerald-600 dark:text-emerald-400',
            'planned' => 'far fa-calendar-check text-amber-600 dark:text-amber-400',
            'in_progress' => 'far fa-spinner text-sky-600 dark:text-sky-400',
            'completed' => 'far fa-check-double text-emerald-600 dark:text-emerald-400',
            'invoiced' => 'far fa-file-invoice text-emerald-600 dark:text-emerald-400',
            'cancelled' => 'far fa-ban text-slate-500 dark:text-slate-400',
        ];
        $boundedOrdersList = $consolidated && ! $profileEmbedded && ! $detailOnly;
    @endphp
    @unless($detailOnly)
    @if($boundedOrdersList)
        <template x-teleport="[data-topbar-page-search]">
            <x-ui.forms.search context="page-topbar" wire:model.live.debounce.300ms="search" :results-count="$orders->count()" placeholder="Leistungen suchen" aria-label="Leistungen suchen" />
        </template>
        <x-ui.page-header-actions target="actions">
            <div class="rt-orders-table-filters" data-orders-table-filters>
                @include('livewire.operations.partials.orders-period-trigger')
                @include('livewire.operations.partials.orders-filter-trigger')
            </div>
        </x-ui.page-header-actions>
    @else
        <div class="rt-orders-list-controls" data-orders-list-controls>
            @include('livewire.operations.partials.orders-filter-trigger')
        </div>
    @endif
    <section class="rt-orders-list" aria-label="{{ __('pagination.orders_list') }}" @if($boundedOrdersList) data-orders-list-scroll @endif>
        <x-operations.service-table-selection :count="count($selectedServiceRows)" :page-selected="$visibleServiceRows !== [] && count($selectedServiceRows) === count($visibleServiceRows)" order-bar />
        <x-operations.service-table :items="$orderTableItems" sort-action="tableSort" :sort-by="$sortBy" :sort-dir="$sortDir" table-key="orders" data-table-pagination-key="orders" :scroll-body="$boundedOrdersList" :selected-items="[$selectedOrderId]" :bulk-selected-items="$selectedServiceRows" bulk-selection-action="toggleServiceSelection" selection-action="selectOrder" detail-action="openDetails" label="Aufträge und Leistungen">
            @if($boundedOrdersList && $orderTableItems->isEmpty())
                <x-slot:empty>
                    <x-ui.empty-state variant="inline" :title="'Keine Leistungen vom '.\Carbon\CarbonImmutable::parse($rangeFrom)->format('d.m.Y').' bis '.\Carbon\CarbonImmutable::parse($rangeTo)->format('d.m.Y').' für diese Auswahl.'">
                        <x-slot:action>
                            <x-ui.buttons.button-basic type="button" mode="link" size="sm" aria-haspopup="dialog"
                                aria-controls="rt-dropdown-orders-period-{{ $this->getId() }}-content"
                                x-on:click.stop="$dispatch('orders-period-request', { id: $el.getAttribute('aria-controls') })">
                                Zeitraum ändern
                            </x-ui.buttons.button-basic>
                        </x-slot:action>
                    </x-ui.empty-state>
                </x-slot:empty>
            @endif
        </x-operations.service-table>
        <div class="rt-service-pagination" data-orders-pagination>
            <x-tables.pagination :paginator="$orders" table-key="orders" label="Auftragsseiten" />
        </div>
    </section>
    @endunless

    @if($embeddedDetail)
        <div class="rt-service-detail-content" data-service-detail-loaded="{{ $selectedOrder?->id }}">
            @include('livewire.operations.partials.service-details')
        </div>
    @else
        <x-operations.panel :id="'order-detail-panel-'.$this->getId()" label="Leistungsdetails" show-expression="panelVisible">
            <x-operations.service-detail-shell :owner-id="$this->getId()">
                @if($selectedOrder)
                    <div class="rt-service-detail-content" data-service-detail-loaded="{{ $selectedOrder->id }}">
                        @include('livewire.operations.partials.service-details')
                    </div>
                @endif
            </x-operations.service-detail-shell>
        </x-operations.panel>
    @endif
    {{-- Ein Formularaufbau für die Disposition (Phase 6): Abschnitte mit Überschrift, die Feldreihenfolge
         bleibt; Fuß überall gleich – „Abbrechen“ und „Speichern“ rechts, der Hauptknopf ganz rechts. --}}
    <x-operations.modal wire:model="formOpen" :title="$editingOrderId ? 'Auftrag bearbeiten' : 'Neuen Auftrag anlegen'" max-width="4xl">
        <div class="rt-fenster-form" data-order-form-sections>
            <fieldset class="rt-fenster-form__section">
                <legend class="rt-fenster-form__legend">Auftrag</legend>
                <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-ui.forms.label for="order-customer" value="Kunde" required />
                    <x-ui.forms.select id="order-customer" wire:model="customerId" class="mt-1" placeholder="Kunde auswählen">
                        @foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->customer_number }} · {{ $customer->company_name }}</option>@endforeach
                    </x-ui.forms.select>
                    @error('customerId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-service-type" value="Leistungsart" />
                    <x-ui.forms.input id="order-service-type" wire:model="serviceType" class="mt-1" placeholder="z. B. Zugbegleitung" />
                    @error('serviceType') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="sm:col-span-2">
                    <x-ui.forms.label for="order-title" value="Auftragstitel" required />
                    <x-ui.forms.input id="order-title" wire:model="title" class="mt-1" />
                    @error('title') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                </div>
            </fieldset>
            <fieldset class="rt-fenster-form__section">
                <legend class="rt-fenster-form__legend">Zeitraum &amp; Umfang<span class="rt-fenster-form__meta">Zeiten in {{ $timezone }}</span></legend>
                <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-ui.forms.label for="order-start" value="Beginn" required />
                    <x-ui.forms.date-time-field id="order-start" wire:model="startsAt" :aria-label="'Beginn ('.$timezone.')'" class="mt-1" required />
                    @error('startsAt') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-end" value="Ende" required />
                    <x-ui.forms.date-time-field id="order-end" wire:model="endsAt" :aria-label="'Ende ('.$timezone.')'" class="mt-1" required />
                    @error('endsAt') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-priority" value="Priorität" required />
                    <x-ui.forms.select id="order-priority" wire:model="priority" class="mt-1">
                        @foreach($priorityOptions as $option)<option value="{{ $option['value'] }}">{{ $option['label'] }}</option>@endforeach
                    </x-ui.forms.select>
                    @error('priority') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-required-staff" value="Benötigte Mitarbeitende" required />
                    <x-ui.forms.number-input id="order-required-staff" min="1" max="999" :nullable="false" wire:model="requiredStaff" />
                    @error('requiredStaff') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                @error('timezone') <p class="text-sm text-red-600 sm:col-span-2">{{ $message }}</p> @enderror
                </div>
            </fieldset>
            <fieldset class="rt-fenster-form__section">
                <legend class="rt-fenster-form__legend">Einsatzort</legend>
                <div class="grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-ui.forms.label for="order-location-name" value="Einsatzort / Treffpunkt" />
                    <x-ui.forms.input id="order-location-name" wire:model="locationName" class="mt-1" />
                    @error('locationName') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="sm:col-span-2">
                    <x-ui.forms.label for="order-address" value="Straße und Hausnummer" />
                    <x-ui.forms.input id="order-address" wire:model="address" class="mt-1" autocomplete="street-address" />
                    @error('address') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-postal-code" value="Postleitzahl" />
                    <x-ui.forms.input id="order-postal-code" wire:model="postalCode" class="mt-1" autocomplete="postal-code" />
                    @error('postalCode') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-city" value="Ort" />
                    <x-ui.forms.input id="order-city" wire:model="city" class="mt-1" autocomplete="address-level2" />
                    @error('city') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="sm:col-span-2">
                    <x-ui.forms.label for="order-country" value="Land" />
                    <x-ui.forms.select id="order-country" wire:model="country" class="mt-1">
                        <option value="DE">Deutschland</option>
                        <option value="AT">Österreich</option>
                        <option value="CH">Schweiz</option>
                        <option value="NL">Niederlande</option>
                        <option value="PL">Polen</option>
                        <option value="CZ">Tschechien</option>
                    </x-ui.forms.select>
                    @error('country') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                </div>
            </fieldset>
            <fieldset class="rt-fenster-form__section">
                <legend class="rt-fenster-form__legend">Beschreibung &amp; Hinweise</legend>
                <div class="grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-ui.forms.label for="order-description" value="Beschreibung" />
                    <x-ui.forms.textarea id="order-description" wire:model="description" rows="3" class="mt-1" />
                    @error('description') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-requirements" value="Anforderungen (eine pro Zeile)" />
                    <x-ui.forms.textarea id="order-requirements" wire:model="requirementsText" rows="4" class="mt-1" />
                    @error('requirementsText') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.forms.label for="order-notes" value="Interne Notizen" />
                    <x-ui.forms.textarea id="order-notes" wire:model="notes" rows="4" class="mt-1" />
                    @error('notes') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                </div>
            </fieldset>
        </div>
        <x-slot:footer>
            <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Abbrechen</x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic mode="primary" type="button" wire:click="saveOrder" wire:loading.attr="disabled">
                <i wire:loading.remove wire:target="saveOrder" class="far fa-check" aria-hidden="true"></i>
                <x-ui.loading.spinner wire:loading wire:target="saveOrder" />
                Speichern
            </x-ui.buttons.button-basic>
        </x-slot:footer>
    </x-operations.modal>
</div>
