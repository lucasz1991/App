<section class="ops-stack">
    @if($createFormId && $canCreate)
        <form id="{{ $createFormId }}" wire:submit="create" hidden></form>
    @endif
    @if($showList)
    <header class="ops-toolbar"><h3 class="font-semibold">{{ $subjectType === 'Order' ? 'Angebot & Nachträge' : 'Angebotsstände' }}</h3>@if($canCreate && !$createFormId)<x-ui.buttons.button-basic type="button" wire:click="create" size="sm"><i class="far fa-plus" aria-hidden="true"></i>{{ $subjectType === 'Order' ? 'Nachtrag' : 'Angebot' }}</x-ui.buttons.button-basic>@endif</header>
    <x-tables.table :columns="[['label'=>'Stand','key'=>'revision'],['label'=>'Betrag netto','key'=>'total'],['label'=>'Status','key'=>'status']]" :items="$offers" detail-action="select" row-view="components.tables.rows.offers.commercial-offer-row" empty="Noch keine Angebotsstände." table-key="commercial-offers" />
    @endif
    @php
        $offerFormId = 'offer-form-'.$this->getId();
    @endphp
    <x-operations.modal wire:model="formOpen" :title="$subjectType === 'Order' ? 'Nachtrag anlegen' : 'Angebot anlegen'" max-width="4xl">
        <form wire:submit="save" class="ops-stack" id="{{ $offerFormId }}">
            @foreach($form['positions'] ?? [] as $index => $row)
                <x-ui.surface.card variant="ops" as="fieldset" class="ops-stack" wire:key="offer-position-{{ $index }}"><legend class="font-semibold">Position {{ $index + 1 }}</legend><div class="ops-form">
                    @if($conditions->isNotEmpty())
                        <div class="ops-full"><x-ui.forms.label value="Kundenkondition" /><x-ui.forms.select wire:model.live="form.positions.{{ $index }}.condition_id" aria-label="Kundenkondition"><option value="">Freie Position</option>@foreach($conditions as $condition)<option value="{{ $condition->id }}">{{ $condition->label }} · {{ number_format($condition->unit_price_cents / 100, 2, ',', '.') }} € / {{ $condition->unit }}</option>@endforeach</x-ui.forms.select></div>
                    @endif
                    <x-operations.field label="Leistung" :model="'form.positions.'.$index.'.title'" required :wide="true" />
                    <x-operations.field label="Menge" :model="'form.positions.'.$index.'.quantity'" type="number" min="0.001" step="0.001" required />
                    <x-operations.field label="Einheit" :model="'form.positions.'.$index.'.unit'" required />
                    <x-operations.field label="Einzelpreis netto (€)" :model="'form.positions.'.$index.'.price'" type="number" min="0" step="0.01" required />
                    <x-operations.field label="Positionsart" :model="'form.positions.'.$index.'.kind'" type="select"><option value="standard">Fest</option><option value="alternative">Alternative · ohne Summe</option><option value="eventual">Optional · ohne Summe</option><option value="eventual_included">Option beauftragt · in Summe</option></x-operations.field>
                    <x-operations.field label="Leistungsbeginn" :model="'form.positions.'.$index.'.starts_at'" type="datetime-local" />
                    <x-operations.field label="Leistungsende" :model="'form.positions.'.$index.'.ends_at'" type="datetime-local" />
                </div><div class="ops-actions"><x-ui.buttons.button-basic type="button" size="sm" wire:click="removePosition({{ $index }})">Entfernen</x-ui.buttons.button-basic></div></x-ui.surface.card>
            @endforeach
            <x-ui.forms.input-error for="positions" /><div><x-ui.buttons.button-basic type="button" wire:click="addPosition" size="sm"><i class="far fa-plus" aria-hidden="true"></i>Position hinzufügen</x-ui.buttons.button-basic></div>
            <x-ui.surface.card variant="ops" as="fieldset" class="ops-stack"><legend class="font-semibold">Konditionen</legend>
                <div class="ops-form"><x-operations.field label="Gültig bis" model="form.valid_until" type="date" /><x-operations.field label="Konditionen" model="form.terms" type="textarea" required :wide="true" />@if($subjectType === 'Order')<x-operations.field label="Zusatzumfang / Anlass" model="form.reason" type="textarea" required :wide="true" />@endif</div>
            </x-ui.surface.card>
        </form>
        {{-- Fußleiste wie in allen Formularen: Abbrechen, „Speichern“ als Hauptknopf ganz rechts. --}}
        <x-slot:footer>
            <x-ui.buttons.button-basic type="button" wire:click="$set('formOpen', false)">Abbrechen</x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic type="submit" :form="$offerFormId" mode="primary" wire:loading.attr="disabled">Entwurf speichern</x-ui.buttons.button-basic>
        </x-slot:footer>
    </x-operations.modal>
    {{-- Angebotsstand: Seitenfenster im gemeinsamen Gerüst (Kopf, Reiter, Rumpf, Fuß mit nächstem Schritt).
         closeAction in Binnenmajuskel, damit die Angabe über x-operations.panel bis zu x-modal durchgereicht wird:
         solange die Kundenzusage darüber offen ist, bleibt der Angebotsstand stehen. --}}
    <x-operations.panel :id="'offer-panel-'.$this->getId()" wire:model="detailOpen" label="Angebotsstand" closeAction="if (!$wire.acceptanceOpen) { show = false }">
        @if($selected)
            @php
                $offerKind = $selected->kind === 'amendment' ? 'Nachtrag' : 'Angebot';
                $offerPositions = $selected->snapshot['positions'] ?? [];
                $offerTabPrefix = 'offer-detail-'.$this->getId();
                $offerTabs = ['overview' => ['label' => $offerKind], 'versions' => ['label' => 'Versionen', 'count' => $offers->count()]];
            @endphp
            <div class="rt-ops-panel__mode rt-fenster-eingang" data-panel-mode="detail" data-fenster="angebot" x-data="{ tab: 'overview' }" wire:key="offer-panel-{{ $selected->id }}">
                <div class="rt-ops-panel__accent" aria-hidden="true"></div>
                <x-operations.panel.header :eyebrow="$offerKind" :title="$subject->title" icon="fa-file-invoice" close-label="Angebotsstand schließen">
                    <x-slot:keyline>
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--strong rt-fenster-eingang__kennung">Version {{ $selected->revision }}</span>
                        @if($subject->customer?->company_name)
                            <span class="rt-ops-panel__fact"><i class="far fa-building" aria-hidden="true"></i><span class="sr-only">Kunde: </span>{{ $subject->customer->company_name }}</span>
                        @endif
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--strong rt-ops-panel__fact--extra">{{ number_format($selected->total_cents / 100, 2, ',', '.') }} € netto</span>
                        @if($selected->valid_until)
                            <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-calendar" aria-hidden="true"></i>Gültig bis {{ $selected->valid_until->format('d.m.Y') }}</span>
                        @endif
                    </x-slot:keyline>
                    <x-slot:status><x-operations.status :value="$selected->status" /></x-slot:status>
                </x-operations.panel.header>
                <x-operations.panel.tabs label="Bereiche des Angebotsstands" :id-prefix="$offerTabPrefix" :overflow-hint="true" :tabs="$offerTabs" />

                <div class="rt-ops-panel__body">
                    <div class="rt-ops-panel__feedback"><x-operations.feedback /></div>
                    <x-operations.panel.tab name="overview" :id-prefix="$offerTabPrefix">
                        <x-operations.panel.group title="Betrag">
                            <dl class="rt-ops-panel__rows">
                                <x-operations.panel.row label="Betrag netto"><span class="rt-ops-panel__num">{{ number_format($selected->total_cents / 100, 2, ',', '.') }} €</span></x-operations.panel.row>
                                <x-operations.panel.row label="Gültig bis">{{ $selected->valid_until?->format('d.m.Y') ?? 'Ohne Frist' }}</x-operations.panel.row>
                                <x-operations.panel.row label="Stand">{{ $offerKind }} · Version {{ $selected->revision }}</x-operations.panel.row>
                            </dl>
                        </x-operations.panel.group>
                        <x-operations.panel.group title="Positionen" :meta="count($offerPositions) ?: null">
                            @if($offerPositions)
                            <dl class="rt-ops-panel__rows">
                                @foreach($offerPositions as $row)
                                    <x-operations.panel.row :label="$row['title']"><span class="rt-ops-panel__num">{{ rtrim(rtrim(number_format($row['quantity_milli'] / 1000, 3, ',', '.'), '0'), ',') }} {{ $row['unit'] }} × {{ number_format($row['unit_price_cents'] / 100, 2, ',', '.') }} €</span>
                                        @if(!$row['included'])<small>ohne Summe</small>@endif
                                        @if($row['starts_at'] ?? null)<small>Leistungszeitraum: {{ \Carbon\CarbonImmutable::parse($row['starts_at'])->setTimezone($row['timezone'])->format('d.m.Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($row['ends_at'])->setTimezone($row['timezone'])->format('d.m.Y H:i') }}</small>@endif
                                    </x-operations.panel.row>
                                @endforeach
                            </dl>
                            @else
                                <p class="rt-ops-panel__text">Keine Positionen hinterlegt.</p>
                            @endif
                        </x-operations.panel.group>
                        <x-operations.panel.group title="Konditionen">
                            <p class="rt-ops-panel__text whitespace-pre-line">{{ ($selected->snapshot['terms'] ?? '') ?: 'Keine Konditionen hinterlegt.' }}</p>
                            @if($selected->snapshot['reason'] ?? '')<p class="rt-ops-panel__text whitespace-pre-line">{{ $selected->snapshot['reason'] }}</p>@endif
                        </x-operations.panel.group>
                        @if($selected->acceptance_note)
                            <x-operations.panel.group title="Kundenzusage"><p class="rt-ops-panel__text whitespace-pre-line">{{ $selected->acceptance_note }}</p></x-operations.panel.group>
                        @endif
                    </x-operations.panel.tab>
                    <x-operations.panel.tab name="versions" :id-prefix="$offerTabPrefix" x-cloak>
                        <x-operations.panel.group title="Alle Stände" :meta="$offers->count()">
                            <x-tables.table :columns="[['label'=>'Stand','key'=>'revision'],['label'=>'Betrag netto','key'=>'total'],['label'=>'Status','key'=>'status']]" :items="$offers" detail-action="select" row-view="components.tables.rows.offers.commercial-offer-row" empty="Noch keine Angebotsstände." table-key="commercial-offer-versions" />
                        </x-operations.panel.group>
                    </x-operations.panel.tab>
                </div>

                <x-operations.panel.footer links-label="Verknüpfte Bereiche" data-offer-footer>
                    @if($footerLinks)
                        <x-slot:links>
                            @foreach($footerLinks as $link)
                                <x-ui.buttons.button-basic mode="link" :href="$link['href']" data-no-navigate>{{ $link['label'] }}</x-ui.buttons.button-basic>
                            @endforeach
                        </x-slot:links>
                    @endif
                    @unless(($nextStep['kind'] ?? null) === 'close')
                        <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')" data-fenster-schliessen>Schließen</x-ui.buttons.button-basic>
                    @endunless
                    {{-- Nächster Schritt: Hauptaktion ganz rechts (CommercialOffers::nextStep). --}}
                    @switch($nextStep['kind'] ?? null)
                        @case('issue')
                            <x-ui.buttons.button-basic type="button" mode="primary" wire:click="issue" wire:loading.attr="disabled" data-offer-next="issue">{{ $nextStep['label'] }}</x-ui.buttons.button-basic>
                            @break
                        @case('accept')
                            <x-ui.buttons.button-basic type="button" mode="primary" wire:click="$set('acceptanceOpen', true)" data-offer-next="accept">{{ $nextStep['label'] }}</x-ui.buttons.button-basic>
                            @break
                        @case('convert')
                            {{-- Legt den Auftrag über die vorhandene Aktion der Anfrage an; der Angebotsstand schließt, das Ergebnis zeigt die Anfrage. --}}
                            <x-ui.buttons.button-basic type="button" mode="primary" wire:click="$parent.transition('convert')" x-on:click="$dispatch('close')" wire:loading.attr="disabled" data-offer-next="convert">{{ $nextStep['label'] }}</x-ui.buttons.button-basic>
                            @break
                        @case('link')
                            <x-ui.buttons.button-basic mode="primary" :href="$nextStep['href']" data-no-navigate data-offer-next="link">{{ $nextStep['label'] }}</x-ui.buttons.button-basic>
                            @break
                        @case('close')
                            <x-ui.buttons.button-basic type="button" mode="primary" x-on:click="$dispatch('close')" data-offer-next="close">{{ $nextStep['label'] }}</x-ui.buttons.button-basic>
                            @break
                    @endswitch
                </x-operations.panel.footer>
            </div>
        @endif
    </x-operations.panel>
    <x-operations.modal wire:model="acceptanceOpen" title="Kundenzusage">
        <form wire:submit="accept" class="ops-stack" id="offer-acceptance-{{ $this->getId() }}"><x-operations.field label="Person, Zeitpunkt und Referenz" model="note" type="textarea" required /><x-ui.forms.checkbox wire:model="authorized" required label="Berechtigten Kundenkontakt bestätigt" /></form>
        <x-slot:footer>
            <x-ui.buttons.button-basic type="button" wire:click="$set('acceptanceOpen', false)">Abbrechen</x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic type="submit" :form="'offer-acceptance-'.$this->getId()" mode="primary" wire:loading.attr="disabled">Zusage speichern</x-ui.buttons.button-basic>
        </x-slot:footer>
    </x-operations.modal>
</section>
