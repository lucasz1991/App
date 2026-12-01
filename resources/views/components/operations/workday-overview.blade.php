@props(['overview', 'timezone' => 'Europe/Berlin', 'sicknessUrl' => null, 'vacationUrl' => null, 'requestCount' => 0, 'preview' => false])
@php
    $selected = $overview['selected_date'];
    $duties = $overview['assignments'];
    $points = collect($overview['map']['points'])->map(fn ($point) => [...$point, 'tone' => $point['next'] ? 'open' : 'closed', 'pulse' => $point['next'], 'title' => $point['label'].($point['next'] ? ' · Nächster Dienst' : '')])->all();
@endphp
<section class="rt-workday-plan" aria-label="Dein Dienstplan" x-data="rtWorkdayOverview({ preview: @js($preview) })" data-selected-date="{{ $selected->toDateString() }}" data-no-sidebar-swipe>
    <header class="rt-workday-plan__header">
        <div class="rt-workday-plan__heading">
            <h2><i class="fal fa-calendar-alt rt-workday-plan__heading-icon" aria-hidden="true"></i><span class="rt-workday-plan__desktop-title">Dein Dienstplan</span><span class="rt-workday-plan__mobile-title" @if($preview) x-text="previewLabel || @js($selected->locale('de')->isoFormat('dd., D. MMMM'))" @endif>{{ $selected->locale('de')->isoFormat('dd., D. MMMM') }}</span></h2>
            <p>Ab {{ $selected->locale('de')->isoFormat('dd., D. MMM YYYY') }} <span aria-hidden="true">·</span> nächste 14 Tage</p>
        </div>
        <div class="rt-workday-plan__tools">
            @if($vacationUrl)
                <a class="rt-workday-plan__shortcut" href="{{ $preview ? '#' : $vacationUrl }}" title="Urlaub beantragen" @if($preview) aria-disabled="true" x-on:click.prevent @else wire:navigate @endif><i class="fal fa-suitcase" aria-hidden="true"></i>Urlaub</a>
            @endif
            <x-ui.dropdown.anchor-dropdown width="56" dropdown-id="workday-overview-tools" content-label="Weitere Arbeitsplatzbereiche" content-classes="rt-workday-plan__menu-items" :max-height="360">
                <x-slot:trigger>
                    <button type="button" class="rt-workday-plan__menu-trigger" aria-label="Weitere Bereiche öffnen" x-on:keydown.arrow-down.prevent.stop="openDropdown(true); $nextTick(() => $refs.panel.querySelector('[data-rt-dropdown-item]:not([disabled])')?.focus())"><i class="fal fa-th-large" aria-hidden="true"></i><span class="rt-workday-plan__menu-label">Weitere Bereiche</span><span class="rt-workday-plan__menu-short-label">Mehr</span><i class="fal fa-chevron-down" aria-hidden="true"></i></button>
                </x-slot:trigger>
                <x-slot:content>
                    <div x-on:keydown="if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes($event.key)) { $event.preventDefault(); const items = Array.from($el.querySelectorAll('[data-rt-dropdown-item]:not([disabled]):not([aria-disabled=true])')).filter(item => item.offsetParent !== null); const current = items.indexOf(document.activeElement); const index = $event.key === 'Home' ? 0 : $event.key === 'End' ? items.length - 1 : (current + ($event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length; items[index]?.focus(); }">
                        <button type="button" role="menuitem" data-rt-dropdown-item @if($preview) disabled @else wire:click="showTab('schedule')" @endif>Kalender öffnen</button>
                        @if($vacationUrl)<a role="menuitem" data-rt-dropdown-item href="{{ $preview ? '#' : $vacationUrl }}" @if($preview) aria-disabled="true" x-on:click.prevent @else wire:navigate @endif>Urlaub beantragen</a>@endif
                        @if($sicknessUrl)<a role="menuitem" data-rt-dropdown-item href="{{ $preview ? '#' : $sicknessUrl }}" @if($preview) aria-disabled="true" x-on:click.prevent @else wire:navigate @endif>Krankmelden</a>@endif
                        <hr>
                        <button type="button" role="menuitem" data-rt-dropdown-item @if($preview) disabled @else x-on:click="queueAlign()" wire:click="resetOverviewDay" @endif>Heute anzeigen</button>
                        <button type="button" role="menuitem" data-rt-dropdown-item class="rt-workday-plan__mobile-week" @if($preview) x-on:click="previewMove(-7)" @else wire:click="moveOverviewDays(-1)" wire:loading.attr="disabled" wire:target="moveOverviewDays" @endif>Vorherige Woche</button>
                        <button type="button" role="menuitem" data-rt-dropdown-item class="rt-workday-plan__mobile-week" @if($preview) x-on:click="previewMove(7)" @else wire:click="moveOverviewDays(1)" wire:loading.attr="disabled" wire:target="moveOverviewDays" @endif>Nächste Woche</button>
                    </div>
                </x-slot:content>
            </x-ui.dropdown.anchor-dropdown>
        </div>
    </header>
    <div class="rt-workday-plan__datebar">
        <button type="button" class="rt-workday-plan__icon rt-workday-plan__week-arrow" aria-label="Vorherige Woche" @if($preview) x-on:click="previewMove(-7)" @else wire:click="moveOverviewDays(-1)" wire:loading.attr="disabled" wire:target="moveOverviewDays" @endif><i class="fal fa-chevron-left" aria-hidden="true"></i></button>
        <div class="rt-workday-plan__days" x-ref="days" data-workday-days role="group" aria-label="Starttag des 14-Tage-Zeitraums auswählen" x-on:keydown="dayKeydown($event)">
        @foreach($overview['days'] as $day)
            <button type="button" class="rt-workday-plan__day" wire:key="overview-day-{{ $day['key'] }}" data-date="{{ $day['key'] }}" data-selected="{{ $day['is_selected'] ? 'true' : 'false' }}" @if($day['is_today']) data-today @endif aria-pressed="{{ $day['is_selected'] ? 'true' : 'false' }}" aria-label="{{ $day['date']->locale('de')->isoFormat('dddd, D. MMMM') }}{{ $day['is_today'] ? ', heute' : '' }}, {{ $day['duties'] }} {{ $day['duties'] === 1 ? 'Dienst' : 'Dienste' }}{{ $day['open'] ? ', Antwort offen' : '' }}" tabindex="{{ $day['is_selected'] ? '0' : '-1' }}" @if($preview) x-on:click="previewSelect(@js($day['key']))" @else wire:click="selectOverviewDay('{{ $day['key'] }}')" @endif>
                <span>{{ $day['date']->locale('de')->isoFormat('dd') }}</span>
                <strong>{{ $day['date']->format('j') }}</strong>
                <i aria-hidden="true" data-count="{{ $day['duties'] }}" @if($day['open']) data-open @endif></i>
            </button>
        @endforeach
        </div>
        <button type="button" class="rt-workday-plan__icon rt-workday-plan__week-arrow" aria-label="Nächste Woche" @if($preview) x-on:click="previewMove(7)" @else wire:click="moveOverviewDays(1)" wire:loading.attr="disabled" wire:target="moveOverviewDays" @endif><i class="fal fa-chevron-right" aria-hidden="true"></i></button>
        <span class="rt-workday-plan__month"><i class="fal fa-calendar-alt" aria-hidden="true"></i>{{ $selected->locale('de')->isoFormat('MMMM YYYY') }}</span>
    </div>
    <div class="rt-workday-plan__body">
        <div class="rt-workday-plan__map">
            <x-ui.germany-map :points="$points" :height="330" :highlightable="true" label="Einsatzorte deiner Dienste im ausgewählten Zeitraum" />
            @if(count($points) === 0)<p>Kein Einsatzort auf der Karte</p>@endif
        </div>
        <div class="rt-workday-plan__services">
            <div class="rt-workday-plan__list-heading"><h3>Dienste</h3><span>{{ $overview['from']->format('d.m.') }} – {{ $overview['to']->subDay()->format('d.m.') }}</span></div>
            @if($duties->isEmpty())
                <div class="rt-workday-plan__empty"><i class="fal fa-calendar-check" aria-hidden="true"></i><strong>Keine Dienste geplant</strong><p>Für diesen Zeitraum ist noch kein Dienst veröffentlicht.</p></div>
            @else
                <x-operations.viewport-pager :id="'workday-duties-'.$selected->toDateString()" label="Dienste" :count="$duties->count()" page-size="3" desktop-size="5" min-item-height="70">
                <ol class="rt-workday-plan__list" aria-label="Dienste im ausgewählten 14-Tage-Zeitraum" data-viewport-items>
                    @foreach($duties as $assignment)
                        @php
                            $shift = $assignment->shift;
                            $start = $shift->starts_at->copy()->setTimezone($timezone)->locale('de');
                            $end = $shift->ends_at->copy()->setTimezone($timezone);
                            $next = $assignment->id === $overview['next_id'];
                            $keys = $overview['point_keys'][$assignment->id] ?? [];
                            $rowKey = 'shift-'.$assignment->id;
                            $time = $start->format('H:i').' – '.$end->format($start->isSameDay($end) ? 'H:i' : 'd.m. H:i');
                            $place = $shift->location_name ?: 'Einsatzort folgt';
                        @endphp
                        <li wire:key="overview-shift-{{ $assignment->id }}" data-viewport-item>
                            <button type="button" class="rt-workday-plan__service" @if($next) data-next @endif aria-label="{{ $start->isoFormat('dddd, D. MMMM') }}, {{ $time }}, {{ $shift->title }}, {{ $place }}{{ $next ? ', nächster Dienst' : '' }}{{ $assignment->status->value === 'requested' ? ', Antwort offen' : '' }}" title="{{ $shift->title }} · {{ $place }}" @if($preview) aria-disabled="true" @else wire:click="openCalendarEvent('{{ $rowKey }}')" @endif x-on:mouseenter="mapHover(@js($rowKey), @js($keys))" x-on:mouseleave="mapUnhover(@js($rowKey))" x-on:focus="mapFocus(@js($rowKey), @js($keys))" x-on:blur="mapBlur(@js($rowKey))">
                                <span class="rt-workday-plan__service-date"><span>{{ $start->isToday() ? 'Heute' : $start->isoFormat('dd, D. MMM') }}</span><strong>{{ $time }}</strong></span>
                                <span class="rt-workday-plan__service-main"><strong>{{ $shift->title }}</strong><span>{{ $place }}</span><small>{{ $shift->role_name }}@if($shift->role_name && $shift->order?->customer?->company_name) · @endif{{ $shift->order?->customer?->company_name }}</small></span>
                                <span class="rt-workday-plan__service-state">@if($next)<em>Nächster Dienst</em>@endif @if($assignment->plan_is_stale)<small>Plan geändert</small>@elseif($assignment->status->value === 'requested')<small data-answer-open>Antwort offen</small>@endif</span>
                                <i class="fal fa-chevron-right rt-workday-plan__chevron" aria-hidden="true"></i>
                            </button>
                        </li>
                    @endforeach
                </ol>
                </x-operations.viewport-pager>
            @endif
        </div>
    </div>
    @if($requestCount > 0)
        <button type="button" class="rt-workday-plan__requests" @if($preview) disabled @else wire:click="showTab('requests')" wire:loading.attr="disabled" wire:target="showTab" @endif>
            <i class="fal fa-inbox" aria-hidden="true"></i><strong>{{ $requestCount }} {{ $requestCount === 1 ? 'offene Dienstanfrage' : 'offene Dienstanfragen' }}</strong><span>Prüfen</span><i class="fal fa-arrow-right" aria-hidden="true"></i>
        </button>
    @endif
</section>
