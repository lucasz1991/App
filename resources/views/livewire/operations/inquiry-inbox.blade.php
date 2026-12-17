<div class="rt-disposition rt-disposition--inquiries {{ $consolidated && !$profileEmbedded ? 'rt-inbox-compact' : '' }}">
    @unless($modalOnly)
    <section class="rt-disposition-summary" aria-label="Übersicht aller offenen Anfragen">
        @foreach([
            ['value' => $summary['active'], 'label' => 'Offene Vorgänge', 'detail' => $profileEmbedded ? 'dieses Kunden' : 'im gesamten Eingang', 'tone' => 'neutral'],
            ['value' => $summary['new'], 'label' => 'Neue Anfragen', 'detail' => 'noch nicht geprüft', 'tone' => 'info'],
            ['value' => $summary['accepted'], 'label' => 'Zusage erhalten', 'detail' => 'bereit zur Übernahme', 'tone' => 'success'],
            ['value' => $summary['offered'], 'label' => 'Angebot offen', 'detail' => 'Kundenzusage ausstehend', 'tone' => 'warning'],
        ] as $metric)
            <div class="rt-disposition-summary__item" data-tone="{{ $metric['tone'] }}">
                <span class="rt-disposition-summary__value">{{ $metric['value'] }}</span>
                <div><span class="rt-disposition-summary__label">{{ $metric['label'] }}</span>@unless($consolidated && !$profileEmbedded)<span class="rt-disposition-summary__detail">{{ $metric['detail'] }}</span>@endunless</div>
            </div>
        @endforeach
    </section>

    <x-operations.feedback />

    <div class="rt-disposition-workgrid">
        <section class="rt-disposition-panel" aria-labelledby="inquiries-list-heading">
            <div class="rt-disposition-section-heading">
                <h2 id="inquiries-list-heading">Posteingang <span class="rt-disposition-count">{{ $inquiries->total() }}</span></h2>
            </div>
            <x-tables.toolbar title="Anfragen filtern" id="inquiry-filters" :search-in-header="true" :filter-count="$this->activeFilterCount()" reset-action="resetFilters">
                @unless($consolidated && !$profileEmbedded)
                    <x-slot:search><x-ui.forms.search context="page" wire:model.live.debounce.300ms="search" placeholder="Anfrage oder Kunde suchen" /></x-slot:search>
                @endunless
                <x-slot:bulk>
                    <div class="rt-disposition-segments" role="group" aria-label="Anfragestatus" data-tables-bulk>
                        @foreach(['all' => 'Alle Status', 'new' => 'Neu', 'accepted' => 'Zugesagt'] as $status => $label)
                            <button type="button" wire:click="$set('statusFilter', '{{ $status }}')" aria-pressed="{{ $statusFilter === $status ? 'true' : 'false' }}" wire:loading.attr="disabled" wire:target="statusFilter">{{ $label }}</button>
                        @endforeach
                    </div>
                </x-slot:bulk>
                <x-tables.filter-field label="Vorgänge" for="inquiry-status-filter">
                    <x-ui.forms.select id="inquiry-status-filter" wire:model.live="filter" aria-label="Anfragen filtern">
                        <option value="active" data-icon-class="far fa-inbox">Offene Vorgänge</option>
                        <option value="all" data-icon-class="far fa-layer-group">Alle Vorgänge</option>
                        <option value="email" data-icon-class="far fa-envelope">E-Mail</option>
                        <option value="phone" data-icon-class="far fa-phone">Telefon</option>
                        <option value="portal" data-icon-class="far fa-globe">Portal</option>
                        <option value="manual" data-icon-class="far fa-edit">Manuell</option>
                    </x-ui.forms.select>
                </x-tables.filter-field>
            </x-tables.toolbar>
            <div wire:loading.class="opacity-60" wire:target="tableSort,search,filter,statusFilter,gotoPage,nextPage,previousPage">
                <x-tables.table
                    :columns="[['label'=>'Vorgang','key'=>'title','width'=>'minmax(0,1.8fr)','sortable'=>true],['label'=>'Kunde','key'=>'customer','width'=>'minmax(0,1.15fr)','sortable'=>true],['label'=>'Einsatz','key'=>'schedule','width'=>'minmax(0,1.05fr)','sortable'=>true],['label'=>'Status','key'=>'status','width'=>'minmax(0,.8fr)','sortable'=>true]]"
                    sort-action="tableSort" :sort-by="$sortBy" :sort-dir="$sortDir" table-key="inquiries"
                    :items="$inquiries"
                    detail-action="select"
                    row-view="components.tables.rows.inquiries.inquiry-row"
                    actions-view="components.tables.rows.inquiries.inquiry-actions"
                    empty="Keine Anfragen für diese Auswahl gefunden."
                    :flush-top="true"
                />
            </div>
            <div class="rt-disposition-pagination"><x-tables.pagination :paginator="$inquiries" label="Anfrageseiten" /></div>
        </section>

        <aside class="rt-disposition-workgrid__aside" aria-labelledby="inquiries-next-heading">
            <div class="rt-disposition-section-heading"><h2 id="inquiries-next-heading">Als Nächstes</h2><i class="far fa-clock" aria-hidden="true"></i></div>
            @forelse($nextInquiries as $inquiry)
                @php
                    $nextStep = match($inquiry->status) {
                        'accepted' => 'Auftrag anlegen',
                        'offered' => 'Kundenzusage dokumentieren',
                        'verified' => 'Angebot festhalten',
                        default => 'Bedarf prüfen',
                    };
                @endphp
                <button type="button" class="rt-disposition-context-item" wire:key="inquiry-next-{{ $inquiry->id }}" wire:click="select({{ $inquiry->id }})" wire:loading.attr="disabled" wire:target="select" aria-label="{{ $nextStep }}: {{ $inquiry->title }}">
                    <span class="rt-disposition-context-item__label">{{ \App\Support\Operations\OperationsNavigation::status($inquiry->status) }}</span>
                    <strong class="rt-disposition-context-item__title">{{ $nextStep }}</strong>
                    <span class="rt-disposition-context-item__meta">{{ $inquiry->title }}</span>
                    <span class="rt-disposition-context-item__meta">{{ $inquiry->customer?->company_name ?? 'Kunde noch zuordnen' }}@if($inquiry->starts_at) · {{ $inquiry->starts_at->format('d.m. H:i') }}@endif</span>
                    <span class="rt-disposition-context-item__footer"><span>{{ $inquiry->number }}</span><i class="far fa-arrow-right" aria-hidden="true"></i></span>
                </button>
            @empty
                <div class="rt-inbox-next-empty"><i class="far fa-check-circle" aria-hidden="true"></i><strong>Alles im Blick</strong><span>Keine offenen nächsten Schritte.</span></div>
            @endforelse
        </aside>
    </div>
    @endunless

@php
    $formPrefix = 'inquiry-'.$this->getId().'-'.($selected?->id ?? 'new');
    $canProcess = $selected && !$portalSubmissionId && !$selected->order_id && !$selected->duplicate_of_id && $selected->status !== 'rejected';
    $overview = $detailSection === 'overview';
    $creating = $editing && !$selectedId;
    $canManage = auth()->user()->can('operations.manage');
    $hasOperationsPage = \Illuminate\Support\Facades\Route::has('operations.page');
    $customerFileUrl = $selected?->customer_id && $canManage && $hasOperationsPage ? route('operations.page', ['page' => 'customers', 'customer' => $selected->customer_id]) : null;
    $inquiryTabs = ['overview' => ['label' => 'Übersicht'], 'history' => ['label' => 'Verlauf', 'count' => $history->count() ?: null]];
    $inquiryTabPrefix = 'inquiry-detail-'.$this->getId();
@endphp
@if($creating)
    {{-- „Neue Anfrage“ bleibt ein Dialog. Eigener Schlüssel: beim Wechsel zwischen Dialog und Seitenfenster wird neu aufgebaut. --}}
    <div hidden wire:key="inquiry-create-{{ $this->getId() }}">
        <x-operations.modal :attributes="new \Illuminate\View\ComponentAttributeBag(['wire:model'.($consolidated ? '.live' : '') => 'detailOpen'])" title="Neue Anfrage" max-width="4xl">
            @include('livewire.operations.partials.inquiry-demand-form')
            <x-slot:footer>
                {{-- Fußleiste wie in allen Formularen: Abbrechen, Nebenaktion, „Speichern“ ganz rechts. --}}
                <div class="flex w-full flex-wrap items-center justify-end gap-2" data-inquiry-workflow-footer>
                    <x-ui.buttons.button-basic type="button" wire:click="close">Abbrechen</x-ui.buttons.button-basic>
                    @can('operations.manage')
                        <x-ui.buttons.button-basic type="button" wire:click="saveAndTakeDirectOrder" wire:loading.attr="disabled">Speichern und Auftrag direkt annehmen</x-ui.buttons.button-basic>
                    @endcan
                    <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-demand'" mode="primary" wire:loading.attr="disabled">Speichern</x-ui.buttons.button-basic>
                </div>
            </x-slot:footer>
        </x-operations.modal>
    </div>
@else
    {{-- Detailfenster der Anfrage im gemeinsamen Gerüst: Kopf, Reiter, Rumpf, Fuß. Zwei Zustände: Ansehen und „Bedarf bearbeiten“. --}}
    <div hidden wire:key="inquiry-panel-{{ $this->getId() }}">
        <x-operations.panel :id="'inquiry-panel-'.$this->getId()" :attributes="new \Illuminate\View\ComponentAttributeBag(['wire:model'.($consolidated ? '.live' : '') => 'detailOpen'])" :label="$editing ? 'Bedarf bearbeiten' : 'Anfrage'">
            @if($editing && $selected)
                <div class="rt-ops-panel__mode rt-fenster-eingang" data-panel-mode="form" data-fenster="anfrage" wire:key="inquiry-panel-form-{{ $selected->id }}">
                    <div class="rt-ops-panel__accent" aria-hidden="true"></div>
                    <x-operations.panel.header eyebrow="Bedarf bearbeiten" :title="$selected->title" icon="fa-pen" close-label="Anfrage schließen">
                        <x-slot:keyline>
                            <span class="rt-ops-panel__fact rt-ops-panel__fact--strong rt-fenster-eingang__kennung">{{ $selected->number }}</span>
                            <span class="rt-ops-panel__fact">Revision {{ $selected->revision }}</span>
                        </x-slot:keyline>
                        <x-slot:status><x-operations.status :value="$selected->status" /></x-slot:status>
                    </x-operations.panel.header>
                    <div class="rt-ops-panel__body">
                        <div class="rt-ops-panel__feedback"><x-operations.feedback /></div>
                        {{-- Erscheint per CSS nur, wenn der Inhalt ein gekennzeichnetes Pflichtfeld enthält. --}}
                        <p class="rt-ui-required-hint" data-required-hint><span aria-hidden="true">*</span> Pflichtfeld</p>
                        @include('livewire.operations.partials.inquiry-demand-form')
                    </div>
                    <x-operations.panel.footer data-inquiry-workflow-footer>
                        <x-ui.buttons.button-basic type="button" wire:click="select({{ $selected->id }})" wire:loading.attr="disabled">Abbrechen</x-ui.buttons.button-basic>
                        @can('operations.manage')
                            <x-ui.buttons.button-basic type="button" wire:click="saveAndTakeDirectOrder" wire:loading.attr="disabled">Speichern und Auftrag direkt annehmen</x-ui.buttons.button-basic>
                        @endcan
                        <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-demand'" mode="primary" wire:loading.attr="disabled">Speichern</x-ui.buttons.button-basic>
                    </x-operations.panel.footer>
                </div>
            @elseif($selected)
                @php
                    $inquirySchedule = $selected->starts_at ? $selected->starts_at->format('d.m.Y H:i').($selected->ends_at ? ' – '.$selected->ends_at->format($selected->ends_at->isSameDay($selected->starts_at) ? 'H:i' : 'd.m.Y H:i') : '') : null;
                    $inquiryLinks = collect([
                        $aiIntakeId ? ['label' => $selected->order_id ? 'Weiter zur Schichtvorbereitung' : 'Zum Eingang', 'href' => \App\Support\Operations\OperationsPages::intakeFormUrl($aiIntakeId)] : null,
                        $customerFileUrl ? ['label' => 'Kundenakte öffnen', 'href' => $customerFileUrl] : null,
                    ])->filter()->values();
                    // Hauptaktion nach Bearbeitungsstand – sie steht im Fuß immer ganz rechts.
                    $offerIsPrimary = $canProcess && $commercialReady && $selected->status === 'verified';
                @endphp
                <div class="rt-ops-panel__mode rt-fenster-eingang" data-panel-mode="detail" data-fenster="anfrage" wire:key="inquiry-panel-detail-{{ $selected->id }}">
                    <div class="rt-ops-panel__accent" aria-hidden="true"></div>
                    <x-operations.panel.header eyebrow="Anfrage" :title="$selected->title" icon="fa-inbox" close-label="Anfrage schließen">
                        @if($canProcess)
                            <x-slot:actions>
                                <x-ui.buttons.button-basic type="button" wire:click="$set('editing', true)" wire:loading.attr="disabled" wire:target="editing" data-inquiry-edit>
                                    <i class="far fa-pen" aria-hidden="true"></i>Bearbeiten
                                </x-ui.buttons.button-basic>
                            </x-slot:actions>
                        @endif
                        <x-slot:keyline>
                            <span class="rt-ops-panel__fact rt-ops-panel__fact--strong rt-fenster-eingang__kennung">{{ $selected->number }}</span>
                            <span class="rt-ops-panel__fact"><i class="far fa-building" aria-hidden="true"></i><span class="sr-only">Kunde: </span>{{ $selected->customer?->company_name ?? 'Kunde noch nicht zugeordnet' }}</span>
                            @if($inquirySchedule)
                                <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-calendar" aria-hidden="true"></i>{{ $inquirySchedule }}</span>
                            @endif
                            <span class="rt-ops-panel__fact rt-ops-panel__fact--extra">Revision {{ $selected->revision }}</span>
                        </x-slot:keyline>
                        <x-slot:status><x-operations.status :value="$selected->status" /></x-slot:status>
                    </x-operations.panel.header>
                    <x-operations.panel.tabs label="Vorgangsdetails" :id-prefix="$inquiryTabPrefix" action="setDetailSection" model="detailSection" :active="$detailSection" :overflow-hint="true" :tabs="$inquiryTabs" />

                    <div class="rt-ops-panel__body">
                        <div class="rt-ops-panel__feedback"><x-operations.feedback /></div>
                        {{-- Leseansicht: kein Hinweis „Pflichtfeld“ über dem Bearbeitungsstand – er gehört zum Formular „Bearbeiten“. --}}
                        <section @class(['rt-ops-panel__section', 'hidden' => !$overview]) role="tabpanel" id="{{ $inquiryTabPrefix }}-panel-overview" aria-labelledby="{{ $inquiryTabPrefix }}-tab-overview" @if($overview) tabindex="0" @else hidden @endif>
                            @if($overview)
                                @if(!$selected->duplicate_of_id)
                                    @php
                                        $workflowSteps = $directOrder ? ['converted' => 'Direkt beauftragt'] : ['new' => 'Neu', 'verified' => 'Geprüft', 'offered' => 'Angebot', 'accepted' => 'Zugesagt', 'converted' => 'Beauftragt'];
                                        $currentStep = array_search($selected->status, array_keys($workflowSteps), true);
                                    @endphp
                                    <ol class="rt-disposition-workflow-steps" aria-label="Bearbeitungsstand">
                                        @foreach($workflowSteps as $status => $label)
                                            <li class="rt-disposition-workflow-step" data-state="{{ $selected->status === $status ? 'current' : ($currentStep !== false && $loop->index < $currentStep ? 'done' : 'upcoming') }}" @if($selected->status === $status) aria-current="step" @endif>{{ $label }}</li>
                                        @endforeach
                                    </ol>
                                @endif
                                <x-operations.panel.group title="Bedarf">
                                    <dl class="rt-ops-panel__rows">
                                        <x-operations.panel.row label="Kunde">{{ $selected->customer?->company_name ?? 'Noch nicht zugeordnet' }}</x-operations.panel.row>
                                        <x-operations.panel.row label="Kontakt">{{ $selected->contact_name ?: '—' }}</x-operations.panel.row>
                                        <x-operations.panel.row label="Beginn">{{ $selected->starts_at?->format('d.m.Y H:i') ?? '—' }}</x-operations.panel.row>
                                        <x-operations.panel.row label="Ende">{{ $selected->ends_at?->format('d.m.Y H:i') ?? '—' }}<small>{{ $selected->timezone }}</small></x-operations.panel.row>
                                        <x-operations.panel.row label="Einsatzort">{{ $selected->location_name ?: '—' }}</x-operations.panel.row>
                                        <x-operations.panel.row label="Bedarf">{{ $selected->required_staff ?? '—' }} × {{ $activityCatalog->get(mb_strtolower(preg_replace('~\s*/\s*~u', '/', trim((string) $selected->role_name))))?->displayLabel() ?? ($selected->role_name ?: '—') }}</x-operations.panel.row>
                                    </dl>
                                </x-operations.panel.group>
                                <x-operations.panel.group>
                                    <details class="rt-disposition-detail-section rt-fenster-eingang__original"><summary>Originaleingang</summary><p class="ops-muted">{{ ['email' => 'E-Mail', 'phone' => 'Telefon', 'portal' => 'Portal', 'manual' => 'Manuell'][$selected->channel] ?? $selected->channel }}@if($selected->source_reference) · {{ $selected->source_reference }}@endif</p><div class="ops-original">{{ $selected->original }}</div></details>
                                </x-operations.panel.group>
                                @if($customerWorkflowReady && !$portalSubmissionId)
                                    <livewire:operations.inquiry-process-panel :inquiry-id="$selected->id" :key="'inquiry-process-'.$selected->id" />
                                @endif
                                @if($commercialReady && !$portalSubmissionId)
                                    <livewire:operations.commercial-offers subject-type="OperationInquiry" :subject-id="$selected->id" :create-form-id="$formPrefix.'-offer'" :show-list="true" host="inquiry" :key="'inquiry-offers-'.$selected->id.'-overview'" />
                                @endif
                                @if($canProcess)
                                    @if(!$commercialReady && in_array($selected->status, ['verified','offered']))
                                        <x-operations.panel.group title="Angebot festhalten">
                                            <form wire:submit="transition('offer')" id="{{ $formPrefix }}-legacy-offer" class="ops-form"><x-operations.field label="Angebotsbetrag netto (€)" model="amount" type="number" min="0" step="0.01" required /><x-operations.field label="Leistungsumfang und Konditionen" model="terms" type="textarea" required /></form>
                                        </x-operations.panel.group>
                                    @endif
                                    @if($selected->offer && !$commercialReady)<x-ui.surface.card variant="ops" as="div"><p class="ops-kicker">Angebot · Revision {{ $selected->offer['revision'] }}</p><h2>{{ number_format($selected->offer['amount_cents']/100,2,',','.') }} € netto</h2><p>{{ $selected->offer['terms'] }}</p></x-ui.surface.card>@endif
                                    @if($selected->status === 'offered' && !$commercialReady)
                                        <x-operations.panel.group title="Kundenzusage">
                                            <form wire:submit="transition('accept')" id="{{ $formPrefix }}-accept" class="ops-stack"><x-operations.field label="Kundenzusage · Person, Zeitpunkt, Referenz" model="acceptance" type="textarea" required /><x-ui.forms.checkbox wire:model="authorized" required label="Beauftragung durch berechtigten Kundenkontakt bestätigt" /></form>
                                        </x-operations.panel.group>
                                    @endif
                                    @if(!$selected->offer)
                                        <x-operations.panel.group>
                                            <details class="rt-disposition-detail-section rt-fenster-eingang__original"><summary>Dublette zuordnen</summary><form wire:submit="transition('duplicate')" class="ops-actions"><x-operations.field label="Nummer des älteren Originals" model="duplicateId" type="number" min="1" required /><x-ui.buttons.button-basic type="submit">Verknüpfen</x-ui.buttons.button-basic></form></details>
                                        </x-operations.panel.group>
                                    @endif
                                @elseif($selected->duplicate_of_id)
                                    <x-operations.panel.group title="Dublette"><p class="rt-ops-panel__text">Original: {{ $selected->duplicateOf?->number }}</p></x-operations.panel.group>
                                @elseif($selected->order && !$canManage)
                                    <x-operations.panel.group title="Auftrag"><p class="rt-ops-panel__text">Auftrag {{ $selected->order->order_number }}</p></x-operations.panel.group>
                                @endif
                            @endif
                        </section>
                        <section @class(['rt-ops-panel__section', 'hidden' => $overview]) role="tabpanel" id="{{ $inquiryTabPrefix }}-panel-history" aria-labelledby="{{ $inquiryTabPrefix }}-tab-history" @if($overview) hidden @else tabindex="0" @endif>
                            @unless($overview)
                                <x-operations.panel.group title="Verlauf">
                                    @forelse($history as $event)<div class="ops-row" wire:key="inquiry-event-{{ $event->id }}"><span>{{ \App\Support\Operations\OperationsNavigation::auditLabel($event->action) }}</span><div class="min-w-0 space-y-1">@if($event->actor)<x-user.public-info :user="$event->actor" :size="6" :show-presence="false" />@endif<span class="ops-muted">{{ $event->created_at->setTimezone(config('operations.display_timezone'))->format('d.m. H:i') }}</span></div></div>@empty<p class="rt-ops-panel__text">Noch keine Einträge.</p>@endforelse
                                </x-operations.panel.group>
                                @if($commercialReady && !$portalSubmissionId)
                                    {{-- Ohne Liste, aber eingebunden: das versteckte Anlage-Formular gehört zum Fußknopf „Angebot anlegen“. --}}
                                    <livewire:operations.commercial-offers subject-type="OperationInquiry" :subject-id="$selected->id" :create-form-id="$formPrefix.'-offer'" :show-list="false" host="inquiry" :key="'inquiry-offers-'.$selected->id.'-history'" />
                                @endif
                            @endunless
                        </section>
                    </div>

                    <x-operations.panel.footer data-inquiry-workflow-footer links-label="Verknüpfte Bereiche">
                        @if($inquiryLinks->isNotEmpty() || !$portalSubmissionId)
                            <x-slot:links>
                                @foreach($inquiryLinks as $link)
                                    <x-ui.buttons.button-basic mode="link" :href="$link['href']" data-no-navigate>{{ $link['label'] }}</x-ui.buttons.button-basic>
                                @endforeach
                                @if(!$portalSubmissionId)<x-ui.buttons.button-basic type="button" mode="link" wire:click="openAssist" wire:loading.attr="disabled">Mit AI-Assist öffnen</x-ui.buttons.button-basic>@endif
                            </x-slot:links>
                        @endif
                        <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')" data-fenster-schliessen>Schließen</x-ui.buttons.button-basic>
                        @if($canProcess)
                            @can('operations.manage')
                                <x-ui.buttons.button-basic type="button" wire:click="takeDirectOrder" wire:loading.attr="disabled">Direktauftrag annehmen</x-ui.buttons.button-basic>
                            @endcan
                            @if($commercialReady)
                                @unless($offerIsPrimary)
                                    <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-offer'" mode="secondary" wire:loading.attr="disabled">Angebot anlegen</x-ui.buttons.button-basic>
                                @endunless
                            @elseif($overview && in_array($selected->status, ['verified', 'offered'], true))
                                <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-legacy-offer'" wire:loading.attr="disabled">Angebot festhalten</x-ui.buttons.button-basic>
                            @elseif(!$overview && in_array($selected->status, ['verified', 'offered'], true))
                                <x-ui.buttons.button-basic type="button" wire:click="setDetailSection('overview')">Zum Angebot</x-ui.buttons.button-basic>
                            @endif
                            {{-- Hauptaktion des Bearbeitungsstands: zuletzt und damit ganz rechts. --}}
                            @if($selected->status === 'new')
                                <x-ui.buttons.button-basic type="button" mode="primary" wire:click="transition('verify')" wire:loading.attr="disabled">Bedarf bestätigen</x-ui.buttons.button-basic>
                            @elseif($offerIsPrimary)
                                <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-offer'" mode="primary" wire:loading.attr="disabled">Angebot anlegen</x-ui.buttons.button-basic>
                            @elseif(!$commercialReady && $overview && $selected->status === 'offered')
                                <x-ui.buttons.button-basic type="submit" :form="$formPrefix.'-accept'" mode="primary" wire:loading.attr="disabled">Zusage dokumentieren</x-ui.buttons.button-basic>
                            @elseif($selected->status === 'accepted')
                                <x-ui.buttons.button-basic type="button" mode="primary" wire:click="transition('convert')" wire:loading.attr="disabled">Auftrag anlegen</x-ui.buttons.button-basic>
                            @endif
                        @else
                            @if($portalSubmissionId)
                                @can('customers.portal.manage')
                                    <x-ui.buttons.button-basic mode="primary" data-no-navigate :href="route('operations.page',['page'=>'cases','view'=>'inbox','section'=>'portal','customer'=>$selected->customer_id,'source'=>'submission','record'=>$portalSubmissionId])">Portalvorgang öffnen</x-ui.buttons.button-basic>
                                @endcan
                            @endif
                            @if($selected->order)
                                @can('operations.manage')
                                    <x-ui.buttons.button-basic :mode="$portalSubmissionId ? 'secondary' : 'primary'" data-no-navigate :href="$hasOperationsPage ? route('operations.page',['page'=>'cases','view'=>'orders','order'=>$selected->order_id,'inquiry'=>$selected->id]) : route('operations.workspace',['module'=>'orders','order'=>$selected->order_id])">Auftrag {{ $selected->order->order_number }} öffnen</x-ui.buttons.button-basic>
                                @endcan
                            @endif
                        @endif
                    </x-operations.panel.footer>
                </div>
            @else
                <div class="rt-ops-panel__mode rt-fenster-eingang" data-panel-mode="empty" data-fenster="anfrage" wire:key="inquiry-panel-empty">
                    <div class="rt-ops-panel__accent" aria-hidden="true"></div>
                    <x-operations.panel.header eyebrow="Anfrage" title="Keine Anfrage gewählt" icon="fa-inbox" close-label="Anfrage schließen" />
                    <div class="rt-ops-panel__body"><x-ui.empty-state icon="far fa-hand-pointer" description="Anfrage auswählen." /></div>
                </div>
            @endif
        </x-operations.panel>
    </div>
@endif
</div>
