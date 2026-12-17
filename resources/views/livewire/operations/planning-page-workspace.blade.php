{{-- Die Zähler an den Reitern der Leitstelle laufen im selben Takt mit wie der Dienststand darunter. --}}
<section class="ops-stack min-w-0" data-planning-workspace="{{ $page }}" data-planning-view="{{ $view }}" @if(!$embedded && $page === 'duty') wire:poll.visible.30s @endif>
    @php
        $icons = ['overview'=>'fa-compass','plan'=>'fa-clock','calendar'=>'fa-calendar','capacity'=>'fa-chart-bar','staff'=>'fa-users','tools'=>'fa-layer-group','logistics'=>'fa-route','board'=>'fa-tachometer-alt','cases'=>'fa-exclamation-triangle','transfers'=>'fa-exchange-alt'];
        $availableViews = $this->views();
        $compactLabels = ['overview'=>'Übersicht', 'capacity'=>'Kapazität', 'staff'=>'Personal', 'tools'=>'Werkzeuge', 'logistics'=>'Reisen'];
        // Zähler an den Reitern der Leitstelle: offene Störungen und Übernahmen, die auf Freigabe warten.
        $viewCounts = $this->viewCounts();
        $options = collect($availableViews)->map(fn($label,$key)=>['value'=>$key,'label'=>$label,'icon'=>$icons[$key], 'compactLabel'=>$page === 'planning' ? ($compactLabels[$key] ?? null) : ($key === 'transfers' ? 'Übernahmen' : null), 'count'=>$viewCounts[$key] ?? null, 'countLabel'=>'offen'])->values()->all();
        $sections = $this->sections();
        $sectionIcons = ['pools'=>'fa-users','wishes'=>'fa-star','periods'=>'fa-calendar-alt','offers'=>'fa-hand-holding','travel'=>'fa-route','partners'=>'fa-handshake'];
        $sectionCounts = $this->sectionCounts();
    @endphp
    {{-- Ein Kopfmuster für Ressourcen und Leitstelle: beschriftete Reiter in der Kopfleiste, am Telefon als untere Navigation mit Chat. --}}
    @if(!$embedded && $page === 'planning')
        <x-ui.navigation.area-menu id="resources-workspace-view" teleport="[data-area-menu-host]" class="rt-area-menu--labelled" label="Ressourcen & Kapazität" :options="$options" :value="$view" action="selectView" />
    @elseif(!$embedded && $page === 'duty')
        <x-ui.navigation.area-menu id="duty-workspace-view" teleport="[data-area-menu-host]" class="rt-area-menu--labelled rt-area-menu--few" label="Leitstelle" :options="$options" :value="$view" action="selectView" />
    @endif
    {{-- Unterbereiche einer Ansicht (Personalangebot, Planungswerkzeuge, Reisen) stehen in der einen Werkzeugzeile des Seitenkopfs.
         Bis fünf Bereiche als beschriftete Reiter mit Anzahl, darüber als Auswahl. Die Leitstelle hat keine zweite Ebene:
         „Toleranzen“ öffnet der Dienststand über einen Knopf. --}}
    @if(!$embedded && $page === 'planning' && count($sections) > 1)
        <x-ui.page-header-actions target="search" wire:key="planning-sections-{{ $view }}">
            <div class="rt-ops-toolrow__sections" data-planning-sections>
                @if(count($sections) <= 5)
                    <x-ui.buttons.multi-toggle class="rt-ops-section-tabs" :id="'planning-sections-'.$view" label="Bereich wählen" :show-labels="true" :value="$section" action="selectSection"
                        :options="collect($sections)->map(fn ($label, $key) => ['value' => $key, 'label' => $label, 'icon' => $sectionIcons[$key] ?? 'fa-circle', 'count' => $sectionCounts[$key] ?? null, 'countLabel' => 'offen'])->values()->all()" />
                @else
                    <x-ui.forms.select aria-label="Bereich wählen" change="$wire.selectSection($event.target.value)">
                        @foreach($sections as $key=>$label)<option value="{{ $key }}" @selected($key === $section)>{{ $label }}</option>@endforeach
                    </x-ui.forms.select>
                @endif
            </div>
        </x-ui.page-header-actions>
    @endif
    @if($page === 'planning' && $view === 'overview')
        {{-- Übersicht mit Kennzahlen: zeigt, wo geplant werden muss, statt nur in die Ansichten zu verweisen. --}}
        @include('livewire.operations.partials.planning-overview')
    @elseif($page === 'shifts' && $view === 'plan')
        @if(isset($context['shift']))<div x-data x-init="$nextTick(() => $dispatch('operations-shift-detail-request', {id: @js($context['shift'])}))"></div>@endif
        <livewire:operations.shift-management :key="'hub-shifts-plan'" />
    @elseif($page === 'shifts')
        <livewire:operations.calendar :viewport="true" :key="'hub-shifts-calendar'" />
    @elseif($page === 'planning' && $view === 'staff' || $page === 'duty' && in_array($view,['cases','transfers'],true))
        <livewire:operations.workforce-planning :tab="$section" :embedded="true" :context="$context" :key="'hub-workforce-'.$section" />
    @elseif($page === 'planning' && $view === 'tools' && $section === 'variants')
        <livewire:operations.plan-variants :intro="true" :key="'hub-plan-variants'" />
    @elseif($page === 'planning' && in_array($view,['capacity','tools'],true))
        <livewire:operations.planning-enhancements :tab="$section" :embedded="true" :key="'hub-planning-'.$section" />
    @elseif($page === 'planning' && $view === 'logistics')
        <livewire:operations.service-fulfilment :tab="$section" :embedded="true" :key="'hub-logistics-'.$section" />
    @elseif($page === 'duty')
        @if(!\App\Support\Operations\OperationsNavigation::enhancementReady('duty-monitor'))
            <p class="ops-panel ops-muted" role="note">Der Dienststand zeigt veröffentlichte Schichten und tatsächliche Zeitmeldungen. Überwachungsprofile und automatische Meldungsprüfungen sind noch nicht eingerichtet; es werden keine Toleranzen angenommen.</p>
        @endif
        <livewire:operations.attention-center mode="monitor" :initial-tab="$section" :embedded="true" :context="$context" :key="'hub-monitor-'.$section" />
    @endif
</section>
