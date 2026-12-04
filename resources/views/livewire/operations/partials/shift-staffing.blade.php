<div class="rt-staffing" data-shift-staffing x-data>
    <section class="rt-staffing-section" aria-label="{{ $shiftClosed ? 'Historische Besetzung' : 'Aktuelle Besetzung' }}">
        <div class="rt-staffing-heading">
            <div>
                <h3>{{ $shiftClosed ? 'Historische Besetzung' : 'Besetzung & Rückmeldungen' }}</h3>
                <p>
                    @if($shiftClosed)
                        {{ $selectedStaffing->plannedPlacesLabel() }}
                    @elseif($selectedReservedCount)
                        {{ $selectedStaffing->required === 1 && $selectedReservedCount === 1 ? '1 Platz reserviert' : $selectedReservedCount.' von '.$selectedStaffing->required.' Plätzen reserviert' }}
                    @endif
                    @if($selectedStaffing->open)
                        @if($selectedReservedCount) · @endif
                        {{ $selectedStaffing->open }} {{ $selectedStaffing->open === 1 ? 'Platz' : 'Plätze' }} zu besetzen
                    @endif
                </p>
            </div>
            @if($feedback->isNotEmpty())<span class="rt-staffing-count" title="Dokumentierte Einträge">{{ $feedback->count() }}</span>@endif
        </div>
        @if($feedback->isNotEmpty())
            <x-tables.table :columns="[['label'=>'Mitarbeiter','key'=>'name','width'=>'minmax(0,1.2fr)'],['label'=>'Rückmeldung & Zustellung','key'=>'response','width'=>'minmax(0,1.3fr)'],['label'=>'','key'=>'action','width'=>'44px']]" :items="$feedback" row-view="components.tables.rows.planning.staffing-feedback-row" :row-context="['shiftClosed' => $shiftClosed]" :label="$shiftClosed ? 'Historische Besetzung und Rückmeldungen' : 'Aktuelle Besetzung und Rückmeldungen'" class="rt-staffing-table" />
        @elseif($shiftClosed)
            <p class="rt-staffing-note">Keine Zuweisung dokumentiert.</p>
        @endif
        @if($detailOpen && ! $shiftClosed)
            @if(\App\Support\Routing\TomTomSettings::all()['enabled'] && $feedback->filter(fn($entry) => $entry->status->blocksAvailability())->isNotEmpty())
                @php
                    $allAssignedRouteIds = $feedback->filter(fn($entry) => $entry->status->blocksAvailability())->pluck('user_id')->unique();
                    $assignedRouteIds = $assignedRouteUserId && $allAssignedRouteIds->contains($assignedRouteUserId) ? [$assignedRouteUserId] : $allAssignedRouteIds->take(24)->all();
                    $assignedRouteInitial = array_intersect_key($planningTravel[$selectedShift->id] ?? [], array_flip($assignedRouteIds));
                @endphp
                @if($allAssignedRouteIds->count() > count($assignedRouteIds))<p class="rt-staffing-note">{{ count($assignedRouteIds) }} von {{ $allAssignedRouteIds->count() }} zugeteilten Personen in der Fahrtansicht. Über „Fahrten prüfen“ an einer Person gezielt wechseln.</p>@endif
                <div x-data x-intersect.once="$wire.loadShiftTravel({{ $selectedShift->id }})" wire:key="assigned-travel-start-{{ $selectedShift->id }}-{{ $selectedShift->revision }}">
                    <livewire:operations.shift-travel-panel :shift-id="$selectedShift->id" :employee-ids="$assignedRouteIds" :initial-assessments="$assignedRouteInitial ?: null" :parent-managed="true" :key="'assigned-travel-'.$selectedShift->id.'-'.$selectedShift->revision.'-'.md5(json_encode([$assignedRouteIds, $assignedRouteInitial]))" />
                </div>
            @endif
            @if(\App\Support\Operations\WorkforcePlanningSchema::ready())<details class="rt-staffing-more"><summary>Planungsvarianten</summary><livewire:operations.plan-variants :shift-ids="[$selectedShift->id]" :key="'variants-'.$selectedShift->id" /></details>@endif
        @endif
    </section>

    @if($regionalEmployee && $selectedStaffing->open)
        @include('livewire.operations.partials.staffing-regions')
    @endif

    @if($selectedCandidate && $selectedStaffing->open)
        @include('livewire.operations.partials.staffing-assignment-review')
    @endif
    @error('assignment')<p class="rt-staffing-alert" role="alert">{{ $message }}</p>@enderror

    @if($selectedStaffing->open)
        <livewire:operations.ai-planning-helper :shift-id="$selectedShift->id" :key="'ai-planning-shift-'.$selectedShift->id.'-'.$selectedShift->revision" />
        <section class="rt-staffing-section" aria-label="Mitarbeitende finden" data-staffing-candidates>
            <div class="rt-staffing-heading">
                <h3>Mitarbeitende finden</h3>
                @if($candidatesReady)<span class="rt-staffing-count">{{ $candidateTotal }}</span>@endif
            </div>
            @if(!$candidatesReady)
                <div x-data x-intersect.once="$wire.loadStaffingCandidates()" class="rt-staffing-loading" role="status">
                    <x-ui.loading.spinner /><span>Eignung wird geprüft …</span>
                    <button type="button" wire:click="loadStaffingCandidates" wire:loading.attr="disabled">Liste laden</button>
                </div>
            @else
                @php
                    $unconfirmedActivities = $selectedShift->planningActivityRules()->filter(fn ($rule) => empty($rule['confirmed']));
                    $unconfirmedTitles = $unconfirmedActivities->map(fn ($rule) => $rule['title'] ?? $rule['code'] ?? null)->filter()->unique()->join(', ');
                @endphp
                @if($unconfirmedActivities->isNotEmpty())
                    <div class="rt-staffing-warning" data-staffing-catalog-block>
                        <strong><i class="far fa-exclamation-triangle" aria-hidden="true"></i> Katalogfreigabe fehlt</strong>
                        <p>Für {{ $unconfirmedTitles ?: 'diese Schicht' }} fehlt die Freigabe der Tätigkeitsanforderungen.</p>
                        @if(auth()->user()?->isAdmin() && auth()->user()->can('settings.manage'))
                            <a class="rt-staffing-text-button" href="{{ route('admin.settings', ['tab' => 'activities']) }}">Katalog öffnen</a>
                        @endif
                    </div>
                @endif
                @php($pendingTravelIds = $candidates->filter(fn($person) => $person->staffing_state !== 'blocked' && (($person->planning_travel['route_state'] ?? '') === 'pending' || !isset($planningTravel[$selectedShift->id][$person->id])))->pluck('id')->all())
                @if(\App\Support\Routing\TomTomSettings::all()['enabled'] && $pendingTravelIds && empty($planningTravelAutoLoaded[$staffingTravelAutoKey]))
                    <div x-data x-intersect.once="$wire.loadShiftTravel({{ $selectedShift->id }})" wire:key="candidate-travel-load-{{ $staffingTravelAutoKey }}" role="status" class="rt-staffing-note">Fahrzeiten werden nachgeladen …</div>
                @endif
                @php($staffingFilterCount = (int) (trim($candidateSearch) !== '') + (int) filled($candidateQualification) + (int) filled($candidatePool) + (int) ($candidateSuitability !== 'all') + (int) ($candidateRegion !== 'all'))
                <x-tables.toolbar title="Mitarbeitende filtern" id="staffing-filters-{{ $selectedShift->id }}" :filter-count="$staffingFilterCount" reset-action="resetCandidateFilters" class="rt-staffing-toolbar">
                    <x-slot:search><x-ui.forms.search wire:model.live.debounce.350ms="candidateSearch" placeholder="Name suchen" aria-label="Mitarbeitende nach Namen suchen" /></x-slot:search>
                    <x-tables.filter-field label="Eignung" for="staffing-suitability"><x-ui.forms.select id="staffing-suitability" wire:model.live="candidateSuitability"><option value="all">Alle Eignungen</option><option value="eligible">Geeignet</option><option value="review">Zeitkonflikt prüfen</option><option value="blocked">Nicht zuweisbar</option></x-ui.forms.select></x-tables.filter-field>
                    <x-tables.filter-field label="Qualifikation" for="staffing-qualification"><x-ui.forms.select id="staffing-qualification" wire:model.live="candidateQualification"><option value="">Alle Qualifikationen</option>@foreach($candidateFilterOptions['qualifications'] as $qualification)<option value="{{ $qualification['id'] }}">{{ $qualification['name'] }}</option>@endforeach</x-ui.forms.select></x-tables.filter-field>
                    <x-tables.filter-field label="Personalpool" for="staffing-pool"><x-ui.forms.select id="staffing-pool" wire:model.live="candidatePool"><option value="">Alle Personalpools</option>@foreach($candidateFilterOptions['pools'] as $pool)<option value="{{ $pool['id'] }}">{{ $pool['name'] }}</option>@endforeach</x-ui.forms.select></x-tables.filter-field>
                    <x-tables.filter-field label="Einsatzgebiet" for="staffing-region"><x-ui.forms.select id="staffing-region" wire:model.live="candidateRegion"><option value="all">Alle Gebiete</option><option value="preferred">Wunschgebiet</option><option value="border">Mögliches Gebiet</option><option value="emergency">Notfallgebiet</option><option value="outside">Außerhalb Wunschgebiet</option><option value="no_go">No-Go-Gebiet</option><option value="unknown">Ort nicht prüfbar</option><option value="neutral">Ohne Regionalwunsch</option></x-ui.forms.select></x-tables.filter-field>
                </x-tables.toolbar>
                <details class="rt-staffing-more"><summary>Wie wird die Eignung ermittelt?</summary><p>Der Wert ist eine Planungshilfe, keine Wahrscheinlichkeit oder Rechtsfreigabe: 85 Basispunkte, bevorzugt +15, möglich +5, Notfallgebiet −10, außerhalb der neuen Zonen −20. Bestehende Radiusprofile behalten außerhalb −10 bis zur Umstellung. Fehlende Regionalwünsche bleiben neutral. Zeitkonflikte senken den Wert und erfordern eine gesonderte Prüfung; feste Ausschlussgründe stehen immer zuletzt. Pflichtqualifikationen müssen während der gesamten Schicht gültig sein.</p></details>
                <div wire:loading.flex wire:target="candidateSearch,candidateQualification,candidatePool,candidateSuitability,candidateRegion,resetCandidateFilters" class="rt-staffing-loading" role="status"><x-ui.loading.spinner /> Treffer werden neu geprüft …</div>
                <div wire:loading.class="opacity-50 pointer-events-none" wire:target="candidateSearch,candidateQualification,candidatePool,candidateSuitability,candidateRegion,resetCandidateFilters">
                    <x-tables.table :columns="[['label'=>'Mitarbeiter','key'=>'name','width'=>'minmax(0,1.25fr)'],['label'=>'Eignung ↓','key'=>'eligibility','width'=>'minmax(0,1.2fr)'],['label'=>'','key'=>'action','width'=>'110px']]" :items="$candidates" row-view="components.tables.rows.planning.staffing-candidate-row" empty="Keine Treffer. Suche oder Filter anpassen." label="Mitarbeitende nach Planungseignung absteigend" class="rt-staffing-table" />
                </div>
                @if($candidates->count() < $candidateTotal)
                    <div class="rt-staffing-loading" wire:key="staffing-more-{{ $selectedShift->id }}-{{ $candidateLimit }}-{{ md5($candidateSearch.$candidateQualification.$candidatePool.$candidateSuitability.$candidateRegion) }}" x-data x-intersect.once="$wire.loadMoreCandidates()">
                        <button type="button" wire:click="loadMoreCandidates" wire:loading.attr="disabled" wire:target="loadMoreCandidates"><span wire:loading.remove wire:target="loadMoreCandidates">Weitere Mitarbeitende laden</span><span wire:loading wire:target="loadMoreCandidates" role="status"><x-ui.loading.spinner /> Wird geladen …</span></button>
                    </div>
                @endif
                <p class="rt-staffing-note" aria-live="polite">{{ $candidates->count() }} von {{ $candidateTotal }} Mitarbeitenden · Bereits reservierte Personen stehen oben.</p>
                @if(\App\Support\Routing\TomTomSettings::all()['enabled'] && $candidates->isNotEmpty())
                    @if($pendingTravelIds)
                        @if(!empty($planningTravelAutoLoaded[$staffingTravelAutoKey]))<button type="button" class="rt-staffing-text-button min-h-11" wire:click="loadShiftTravel({{ $selectedShift->id }})" wire:loading.attr="disabled">Weitere angezeigte Fahrten prüfen (bis 24 Personen)</button>@endif
                    @endif
                    <p class="rt-staffing-note">Bekannte Fahrzeitkonflikte fließen in Eignung und Filter ein. Bei gleicher Bewertung zählen kürzere geplante Fahrten nur in vollständig geprüften Vergleichsgruppen. Jede verbindliche Zuteilung prüft die Übergänge erneut.</p>
                    @foreach($candidates->where('staffing_state', '!=', 'blocked')->chunk(24) as $travelCandidates)
                        @php($candidateRouteInitial = array_intersect_key($planningTravel[$selectedShift->id] ?? [], array_flip($travelCandidates->pluck('id')->all())))
                        <livewire:operations.shift-travel-panel :shift-id="$selectedShift->id" :employee-ids="$travelCandidates->pluck('id')->all()" :initial-assessments="$candidateRouteInitial ?: null" :parent-managed="true" :key="'shift-travel-'.$selectedShift->id.'-'.$selectedShift->revision.'-'.md5($travelCandidates->pluck('id')->join(',').json_encode($candidateRouteInitial))" />
                    @endforeach
                @endif
            @endif
        </section>
    @endif
</div>
