{{--
    Übersicht „Ressourcen & Kapazität“: Kennzahlen aus echten Daten statt einer reinen Linkliste.
    Eingebunden in planning-page-workspace (Ansicht „overview“); dort stehen $this (PlanningPageWorkspace),
    $availableViews (erlaubte Ansichten) und $context bereit.
    Zahlen: App\Support\Operations\PlanningOverview – fehlt eine Erweiterung, entfällt ihre Kennzahl.
    Optik: resources/css/disposition-ressourcen.css (.rt-res-overview, .rt-res-entry, .rt-res-links).
--}}
@php
    $overviewMetrics = \App\Support\Operations\PlanningOverview::metrics(auth()->user());
    $overviewDemandReady = \App\Support\Operations\PlanningSchema::ready();
    $overviewRows = [
        'capacity' => ['label' => 'Bedarf & Kapazität', 'text' => 'Dienste, Bedarf und Unterdeckung im Zeitraum'],
        'staff' => ['label' => 'Personalangebot', 'text' => 'Pools, Wünsche, Abgabefristen und Dienstangebote'],
        'tools' => ['label' => 'Planungswerkzeuge', 'text' => 'Qualifikationsbündel, Rotationen, Teams und Planvorschlag'],
        'logistics' => ['label' => 'Reisen & Partner', 'text' => 'Dienstreisen und Anfragen an Partner'],
    ];
@endphp
<div class="rt-res-overview ops-stack min-w-0" data-planning-overview>
    @if($overviewMetrics !== [])
        <x-operations.kpis label="Kennzahlen der nächsten vier Wochen" data-planning-overview-kpis>
            @foreach($overviewMetrics as $metric)
                {{-- Die Kachel führt in ihre Ansicht, wenn der Nutzer sie öffnen darf; sonst bleibt sie reine Anzeige. --}}
                <x-operations.kpi wire:key="planning-overview-kpi-{{ $metric['key'] }}" :value="$metric['value']" :label="$metric['label']" :icon="$metric['icon']" :tone="$metric['tone']" :alert="$metric['alert']"
                    :action="$metric['view'] && isset($availableViews[$metric['view']]) ? 'selectView(\''.$metric['view'].'\')' : null" :hint="$metric['hint']"
                    data-overview-kpi="{{ $metric['key'] }}" />
            @endforeach
        </x-operations.kpis>
    @endif

    <x-ui.surface.card variant="ops" class="rt-res-entry" aria-labelledby="planning-demand-heading">
        <div class="rt-res-entry__text">
            <p class="ops-kicker">Vom Auftrag zum Dienst</p>
            <h2 id="planning-demand-heading">Bedarf im Auftrag planen</h2>
            @if($overviewDemandReady)
                <p class="ops-muted">Auftrag auswählen und dort „Bedarf &amp; Planung“ öffnen: Personalbedarf, Tätigkeiten und Zeiträume gehören zum Auftrag.</p>
            @else
                <p class="ops-muted">Aufträge und Schichten sind erreichbar. Die Erweiterung für auftragsbezogene Bedarfe ist noch nicht eingerichtet.</p>
            @endif
        </div>
        <div class="rt-res-entry__actions ops-actions">
            <x-ui.buttons.button-basic mode="primary" :href="\App\Support\Operations\OperationsPages::url('cases', ['view' => 'orders'] + array_intersect_key($context, array_flip(['customer'])))">
                <i class="far fa-briefcase" aria-hidden="true"></i>Aufträge öffnen
            </x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic :href="\App\Support\Operations\OperationsPages::url('shifts', ['view' => 'plan'])">
                <i class="far fa-clock" aria-hidden="true"></i>Schichtplan
            </x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic :href="\App\Support\Operations\OperationsPages::url('shifts', ['view' => 'calendar'])">
                <i class="far fa-calendar-alt" aria-hidden="true"></i>Kalender
            </x-ui.buttons.button-basic>
        </div>
    </x-ui.surface.card>

    <x-ui.surface.card variant="ops" class="ops-stack" aria-labelledby="planning-extensions-heading">
        <h2 id="planning-extensions-heading">Erweiterte Planung</h2>
        <dl class="rt-res-links">
            @foreach($overviewRows as $key => $row)
                <div class="rt-res-links__row" wire:key="planning-extension-{{ $key }}">
                    <dt>
                        <span class="font-medium">{{ $row['label'] }}</span>
                        <span class="ops-muted">{{ $row['text'] }}</span>
                    </dt>
                    <dd>
                        @if(isset($availableViews[$key]))
                            <x-ui.buttons.button-basic type="button" size="sm" wire:click="selectView('{{ $key }}')" aria-label="{{ $row['label'] }} öffnen">Öffnen<i class="far fa-arrow-right" aria-hidden="true"></i></x-ui.buttons.button-basic>
                        @else
                            <span class="ops-muted">Noch nicht eingerichtet</span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </x-ui.surface.card>
</div>
