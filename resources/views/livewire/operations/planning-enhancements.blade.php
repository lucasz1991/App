<section class="rt-ops ops-stack min-w-0" aria-label="Planungswerkzeuge" x-data="{}">
    {{-- x-data an der Wurzel: Der Teleport der Kapazitäts-Filterzeile in den Seitenkopf braucht einen Alpine-Scope. --}}
    @php
        $tabs=['capacity'=>'Kapazität','bundles'=>'Qualifikationsbündel','fairness'=>'Verteilung','rotations'=>'Rotationen','teams'=>'Teams','chains'=>'Dienstketten','positions'=>'Stellenplanung','optimizer'=>'Planvorschlag'];
        $columns=match($tab){
            'bundles'=>[['label'=>'Bündel','key'=>'bundle'],['label'=>'Anforderungen','key'=>'requirements'],['label'=>'Status','key'=>'status'],['label'=>'Aktionen','key'=>'actions']],
            'teams'=>[['label'=>'Team','key'=>'name'],['label'=>'Mitglieder','key'=>'members'],['label'=>'Aktionen','key'=>'actions']],
            'rotations'=>[['label'=>'Rotation','key'=>'name'],['label'=>'Zyklus','key'=>'cycle'],['label'=>'Aktionen','key'=>'actions']],
            'chains'=>[['label'=>'Dienstkette','key'=>'chain'],['label'=>'Übergabe','key'=>'handover'],['label'=>'Ressourcen','key'=>'resources']],
            'fairness'=>[['label'=>'Mitarbeiter','key'=>'name'],['label'=>'Nächte','key'=>'nights'],['label'=>'Wochenenden','key'=>'weekends'],['label'=>'Gewählte Tätigkeiten','key'=>'unfavourable'],['label'=>'Planstunden','key'=>'planned_hours'],['label'=>'Wochensoll','key'=>'weekly_target']],
            'positions'=>[['label'=>'Stellenplan','key'=>'name'],['label'=>'Ziel-FTE','key'=>'target_fte'],['label'=>'Bekannte FTE','key'=>'known_fte'],['label'=>'Unbekannt','key'=>'unknown'],['label'=>'Fehlende FTE','key'=>'gap_fte'],['label'=>'Freigabe','key'=>'actions']],
            // Kapazität: „shortfall“ zeigt die Unterdeckung als Minuszahl (Zeile: enhancement-row).
            default=>[['label'=>'Dienst','key'=>'name','width'=>'minmax(0,1.5fr)'],['label'=>'Tätigkeit / Ort','key'=>'context','width'=>'minmax(0,1.6fr)'],['label'=>'Beginn','key'=>'period','width'=>'minmax(0,.8fr)'],['label'=>'Bedarf','key'=>'required','width'=>'minmax(0,.6fr)'],['label'=>'Reserviert','key'=>'reserved','width'=>'minmax(0,.7fr)'],['label'=>'Bestätigt','key'=>'confirmed','width'=>'minmax(0,.7fr)'],['label'=>'Geeignet frei','key'=>'eligible','width'=>'minmax(0,.9fr)'],['label'=>'Unterdeckung','key'=>'shortfall','width'=>'minmax(0,.9fr)'],['label'=>'Nachweisrisiko','key'=>'proof_risks','width'=>'minmax(0,.9fr)']]
        };
        $toolbarCreates=in_array($tab,['bundles','teams','rotations','chains','positions']);
    @endphp
    {{-- Eingebettet steht der Ansichtswechsel im Seitenkopf: ohne Knopf „anlegen“ bliebe hier eine leere Zeile. --}}
    @if(!$embedded || $toolbarCreates)
    <header class="ops-toolbar">@if(!$embedded)<x-ui.buttons.multi-toggle :id="'planning-enhancements-area-'.$this->getId()" label="Planungsbereiche" :show-labels="true" :value="$tab" action="setTab"
            :options="collect($tabs)->map(fn ($label, $key) => ['value' => $key, 'label' => $label, 'icon' => ['capacity' => 'fa-chart-bar', 'bundles' => 'fa-layer-group', 'fairness' => 'fa-balance-scale', 'rotations' => 'fa-sync-alt', 'teams' => 'fa-users', 'chains' => 'fa-link', 'positions' => 'fa-sitemap', 'optimizer' => 'fa-magic'][$key] ?? 'fa-circle'])->values()->all()" />@endif
        @if($toolbarCreates)<x-ui.buttons.button-basic type="button" wire:click="edit('{{ ['bundles'=>'bundle','teams'=>'team','rotations'=>'rotation','chains'=>'chain','positions'=>'position'][$tab] }}')"><i class="far fa-plus" aria-hidden="true"></i>{{ ['bundles'=>'Bündel','teams'=>'Team','rotations'=>'Rotation','chains'=>'Dienstkette','positions'=>'Stellenplan'][$tab] }} anlegen</x-ui.buttons.button-basic>@endif
    </header>
    @endif
    @if($tab==='capacity')
        {{-- Eine Filterzeile, die sofort wirkt. Eingebettet sitzt sie im kompakten Seitenkopf der Seite „Ressourcen & Kapazität“. --}}
        @if($embedded)
            <x-ui.page-header-actions target="search" wire:key="planning-capacity-filters-{{ $this->getId() }}">
                @include('livewire.operations.partials.planning-enhancements.capacity-filters')
            </x-ui.page-header-actions>
        @else
            @include('livewire.operations.partials.planning-enhancements.capacity-filters')
        @endif
    @endif
    <x-operations.feedback />
    @if(in_array($tab,['fairness','positions','optimizer']))
        <div class="ops-form"><x-operations.field label="Von" model="from" type="date" /><x-operations.field label="Bis" model="until" type="date" />
            @if(in_array($tab,['fairness','optimizer']))<x-operations.field label="Nachtfenster von" model="goals.night_start" type="time" /><x-operations.field label="Nachtfenster bis" model="goals.night_end" type="time" />@endif
            @if($tab==='fairness')<fieldset class="ops-full ops-actions"><legend class="text-sm font-semibold">Tätigkeiten vergleichen</legend>@foreach($shifts->pluck('role_name')->unique()->sort() as $role)<x-ui.forms.checkbox wire:model="unfavourableRoles" :value="$role" :label="$role" />@endforeach</fieldset>@endif
            <div class="ops-actions"><x-ui.buttons.button-basic type="button" wire:click="$refresh" wire:loading.attr="disabled">Aktualisieren</x-ui.buttons.button-basic></div>
        </div>
    @endif
    @if($tab==='optimizer')
        <div class="ops-form">@foreach(['wish_weight'=>'Wünsche','load_weight'=>'Planstunden','night_weight'=>'Nächte','weekend_weight'=>'Wochenenden'] as $key=>$label)<x-operations.field :label="'Gewicht: '.$label" :model="'goals.'.$key" type="number" min="0" max="100" />@endforeach<div class="ops-full ops-actions"><x-ui.buttons.button-basic type="button" wire:click="prepare" wire:loading.attr="disabled">Vorschlag berechnen</x-ui.buttons.button-basic>@if(isset($preview['fingerprint']))<x-ui.buttons.button-basic type="button" mode="primary" wire:click="applyPreview" wire:loading.attr="disabled">Als Planvariante speichern</x-ui.buttons.button-basic><span class="ops-muted tabular-nums">{{ $preview['open'] }} offene Plätze</span>@endif</div></div>
        @if(isset($preview['rows']))<x-tables.table :columns="[['label'=>'Dienst','key'=>'name'],['label'=>'Beginn','key'=>'period'],['label'=>'Vorher','key'=>'before'],['label'=>'Vorschlag','key'=>'after'],['label'=>'Offen','key'=>'open'],['label'=>'Begründung','key'=>'proposals']]" :items="collect($preview['rows'])->map(fn($r)=>(object)$r)" row-view="components.tables.rows.planning.enhancement-row" />@endif
        <x-tables.table :columns="[['label'=>'Variante','key'=>'name'],['label'=>'Status','key'=>'status'],['label'=>'Aktionen','key'=>'variant_actions']]" :items="$variants" row-view="components.tables.rows.planning.enhancement-row" empty="Keine Planvarianten." />
    @elseif($tab==='capacity')
        @if($capacityPeriodError)<p class="ops-errors" role="alert">{{ $capacityPeriodError }}</p>@endif
        <x-operations.kpis label="Kennzahlen für den gewählten Zeitraum">
            <x-operations.kpi :value="$capacitySummary['duties']" label="Dienste im Zeitraum" short="Dienste" icon="fa-calendar-check" tone="slate" :hint="'Nicht abgesagte Dienste, '.$capacityPeriodLabel" />
            <x-operations.kpi :value="$capacitySummary['required']" label="Bedarf" icon="fa-users" tone="slate" hint="Benötigte Plätze aller Dienste im Zeitraum" />
            <x-operations.kpi :value="$capacitySummary['confirmed']" label="Bestätigt" icon="fa-user-check" tone="green" hint="Bestätigte Einteilungen im veröffentlichten Planstand" />
            <x-operations.kpi :value="$capacitySummary['missing']" label="Unterdeckung" short="Fehlen" icon="fa-user-minus" tone="red" :alert="$capacitySummary['missing'] > 0"
                action="toggleShortOnly" :active="$shortOnly"
                :hint="$shortOnly ? 'Alle Dienste zeigen' : ($capacitySummary['missing'] > 0 ? $capacitySummary['missing'].' '.($capacitySummary['missing'] === 1 ? 'Platz' : 'Plätze').' ohne geeignetes freies Personal in '.$capacitySummary['short_duties'].' '.($capacitySummary['short_duties'] === 1 ? 'Dienst' : 'Diensten').' – nur diese zeigen' : 'Für jeden offenen Platz gibt es geeignetes freies Personal')" />
            <x-operations.kpi :value="$capacitySummary['proof_risk_duties']" label="Nachweisrisiko" short="Nachweis" icon="fa-id-card" tone="amber" :alert="$capacitySummary['proof_risk_duties'] > 0" hint="Dienste, für die mindestens einem Mitarbeiter ein Nachweis fehlt" />
        </x-operations.kpis>
        {{-- Unterdeckung steht oben; Seiten zu je 25. Blättern per Mausrad ist aus, weil unter der Liste weitere Tabellen folgen. --}}
        <x-tables.table :columns="$columns" :items="$items" table-key="planning-capacity" data-table-pagination-key="planning-capacity" class="rt-res-capacity"
            row-view="components.tables.rows.planning.enhancement-row" label="Bedarf und Kapazität je Dienst" :scroll-pagination="false"
            :empty="$capacityPeriodError ?: 'Keine Dienste im Zeitraum.'">
            @if($shortOnly && $items->isEmpty() && !$capacityPeriodError)
                <x-slot:empty>
                    <x-ui.empty-state variant="inline" title="Kein Dienst mit Unterdeckung im Zeitraum.">
                        <x-slot:action>
                            <x-ui.buttons.button-basic type="button" mode="link" size="sm" wire:click="toggleShortOnly">Alle Dienste zeigen</x-ui.buttons.button-basic>
                        </x-slot:action>
                    </x-ui.empty-state>
                </x-slot:empty>
            @endif
        </x-tables.table>
        <div class="rt-res-footer">
            <x-tables.pagination :paginator="$items" table-key="planning-capacity" label="Seiten der Dienstliste" />
            <p class="rt-res-footer__note">{{ $shortOnly ? 'Es werden nur Dienste mit Unterdeckung gezeigt.' : 'Dienste mit Unterdeckung stehen oben, danach nach Beginn.' }}@if($matrix['limited']) Erste 500 Dienste. Zeitraum oder Filter eingrenzen.@endif</p>
        </div>
    @else
        <x-tables.table :columns="$columns" :items="$items" row-view="components.tables.rows.planning.enhancement-row" empty="Keine Einträge im Zeitraum." />
    @endif
    @if($tab==='capacity')
        <x-ui.section-header title="Auftragsbedarf" size="base" /><x-tables.table :columns="[['label'=>'Auftrag / Tätigkeit','key'=>'name'],['label'=>'Bedarf','key'=>'required'],['label'=>'Geplant','key'=>'planned'],['label'=>'Reserviert','key'=>'reserved'],['label'=>'Bestätigt','key'=>'confirmed'],['label'=>'Offen','key'=>'missing']]" :items="collect($matrix['demands'])->map(fn($r)=>(object)$r)" row-view="components.tables.rows.planning.enhancement-row" empty="Keine offenen Bedarfe." />
        <x-ui.section-header title="Wochenkapazität" size="base" /><x-tables.table :columns="[['label'=>'Woche','key'=>'name'],['label'=>'Modelle','key'=>'known'],['label'=>'Unbekannt','key'=>'unknown'],['label'=>'Modellstunden','key'=>'target_hours'],['label'=>'Dienstplanung','key'=>'planned_hours'],['label'=>'Schulung','key'=>'training_hours'],['label'=>'Modellrest','key'=>'remaining_hours']]" :items="collect($matrix['weeks'])->map(fn($r)=>(object)$r)" row-view="components.tables.rows.planning.enhancement-row" />
    @endif
    <div class="hidden"><x-operations.modal wire:model="formOpen" :title="match($modal){'bundle'=>'Bündelversion','attach'=>'Anforderung zuordnen','team'=>'Team','bulk'=>'Team einteilen','rotation'=>'Rotation','rotation-preview'=>'Rotationsvorschau','chain'=>'Dienstkette','position'=>'Stellenplan',default=>'Planvariante prüfen'}" max-width="4xl">
        @if(in_array($modal,['bulk','rotation-preview','variant','bundle-coverage']))
            @include('livewire.operations.partials.planning-enhancements.preview-dialog')
        @else
            <form wire:submit="save" class="ops-form">
                @include('livewire.operations.partials.planning-enhancements.form-fields')
                <div class="ops-full ops-actions"><x-ui.buttons.button-basic type="submit" mode="primary" wire:loading.attr="disabled">{{ $modal==='bundle' && $recordId?'Neue Version erstellen':'Speichern' }}</x-ui.buttons.button-basic><x-ui.buttons.button-basic type="button" wire:click="$set('formOpen',false)">Abbrechen</x-ui.buttons.button-basic></div>
            </form>
        @endif
    </x-operations.modal></div>
</section>
