@php
    $calendarPanelId = 'calendar-shift-detail-'.$this->getId();
    $calendarTabsPrefix = 'calendar-shift-tabs-'.$this->getId();
    if ($selectedShift) {
        $panelStaffing = \App\Support\Operations\ShiftCardData::from($selectedShift, $displayTimezone);
        $panelAssignments = $selectedShift->assignments
            ->sortBy(fn ($assignment) => ['confirmed' => 0, 'requested' => 1, 'declined' => 2, 'cancelled' => 3][$assignment->status instanceof \BackedEnum ? $assignment->status->value : (string) $assignment->status] ?? 9)
            ->values();
        $panelReserved = $panelStaffing->reserved;
        $panelStart = $selectedShift->starts_at?->setTimezone($displayTimezone)->locale('de');
        $panelEnd = $selectedShift->ends_at?->setTimezone($displayTimezone)->locale('de');
        $panelWindow = $panelStart && $panelEnd
            ? ($panelStart->isSameDay($panelEnd)
                ? $panelStart->isoFormat('dd, DD.MM.').' · '.$panelStart->format('H:i').'–'.$panelEnd->format('H:i')
                : $panelStart->isoFormat('dd, DD.MM. HH:mm').' – '.$panelEnd->isoFormat('dd, DD.MM. HH:mm'))
            : null;
        $panelLocation = $selectedShift->location_name ?: $selectedShift->order?->location_name;
        $panelClosed = $panelStaffing->closed;
        $panelOpenSlots = $panelStaffing->open;
        // Dieselben Reiter wie im Schichtplan: Übersicht · Besetzung · Aktivität.
        $panelNative = \App\Support\Operations\OperationsAccess::ready();
        $panelActivity = $panelNative && \App\Support\Operations\PlanningSchema::ready();
        $panelTabs = [
            'overview' => ['label' => 'Übersicht'],
            'staffing' => ['label' => 'Besetzung', 'count' => $panelClosed ? null : $panelReserved.'/'.$selectedShift->required_staff],
        ];
        if ($panelActivity) {
            $panelTabs['activity'] = ['label' => 'Aktivität'];
        }
        $panelLinks = $panelNative && auth()->user()?->can('operations.manage');
        $panelPlanState = (int) $selectedShift->published_revision === 0
            ? 'Noch nicht veröffentlicht'
            : ((int) $selectedShift->published_revision !== (int) $selectedShift->revision
                ? 'Änderung unveröffentlicht · Revision '.$selectedShift->revision
                : 'Revision '.$selectedShift->revision.' · veröffentlicht');
    }
@endphp
{{-- Gleiches Seitenpanel wie im Schichtplan (Geometrie, Einfahrt, Lade-Skelett über rtShiftDetailDrawer). --}}
<x-operations.panel :id="$calendarPanelId" show-expression="detailVisible" label="Schichtdetails" data-calendar-shift-panel>
    <div class="rt-ops-panel__mode" data-panel-mode="detail" x-data="{ tab: 'overview' }" wire:key="calendar-panel-{{ $selectedShift?->id ?? 'none' }}">
        <div class="rt-ops-panel__accent" aria-hidden="true"></div>

        <header class="rt-ops-panel__header" x-show="loading || error" style="display: none" data-calendar-panel-placeholder>
            <span class="rt-ops-panel__icon" aria-hidden="true"><i class="far fa-clock"></i></span>
            <div class="rt-ops-panel__heading" aria-hidden="true">
                <span class="rt-ops-panel__eyebrow">Schicht</span>
                <span class="rt-ops-panel__skeleton rt-ops-panel__skeleton--title"></span>
                <span class="rt-ops-panel__skeleton rt-ops-panel__skeleton--line"></span>
            </div>
            <div class="rt-ops-panel__actions">
                <button type="button" class="rt-ops-panel__icon-button" x-on:click="$dispatch('close')" aria-label="Schichtdetails schließen" title="Schichtdetails schließen"><i class="far fa-times" aria-hidden="true"></i></button>
            </div>
        </header>

        @if($selectedShift)
            {{-- Gemeinsames Gerüst: Art, Titel, Kennzeile, Status; „Schließen“ oben rechts, Aktionen im Fuß. --}}
            <x-operations.panel.header x-show="!loading && !error" eyebrow="Schicht" :title="$selectedShift->title" icon="fa-clock" close-label="Schichtdetails schließen">
                <x-slot:keyline>
                    @if($panelWindow)
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--strong"><i class="far fa-calendar" aria-hidden="true"></i><time datetime="{{ $panelStart->toIso8601String() }}">{{ $panelWindow }}</time></span>
                    @endif
                    @if(filled($panelLocation))
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-map-marker-alt" aria-hidden="true"></i>{{ $panelLocation }}</span>
                    @endif
                    @if(filled($selectedShift->role_name))
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-id-badge" aria-hidden="true"></i>{{ $selectedShift->activity_requirements['title'] ?? $selectedShift->role_name }}</span>
                    @endif
                </x-slot:keyline>
                <x-slot:status>
                    <x-operations.status :value="$selectedShift->status" />
                    @unless($panelClosed)
                        <span class="rt-ops-panel__pill" data-tone="{{ $panelOpenSlots === 0 ? 'success' : 'critical' }}"><span class="rt-ops-panel__pill-short" aria-hidden="true">{{ $panelReserved }}/{{ $selectedShift->required_staff }}</span><span class="rt-ops-panel__pill-full">{{ $panelReserved }}/{{ $selectedShift->required_staff }} eingeplant</span></span>
                    @endunless
                </x-slot:status>
            </x-operations.panel.header>
            <x-operations.panel.tabs x-show="!loading && !error" :tabs="$panelTabs" label="Bereiche der Schichtdetails" :id-prefix="$calendarTabsPrefix" :overflow-hint="true" />
        @else
            <x-operations.panel.header x-show="!loading && !error" eyebrow="Schicht" title="Keine Schicht ausgewählt" icon="fa-clock" close-label="Schichtdetails schließen" />
        @endif

        <div class="rt-ops-panel__body rt-modal-content" data-calendar-panel-body>
            <div x-show="loading" x-cloak>
                <p class="mb-4 flex items-center gap-2 text-sm text-rt-muted dark:text-rt-dark-muted" role="status"><i class="far fa-spinner-third fa-spin" aria-hidden="true"></i>Schichtdetails werden geladen …</p>
                <x-ui.loading.skeleton variant="list" :rows="4" />
            </div>
            <div x-show="!loading && error" x-cloak class="space-y-4 py-6">
                <p class="text-sm text-rt-muted dark:text-rt-dark-muted" x-text="error" role="alert"></p>
                <x-ui.buttons.button-basic type="button" size="sm" x-on:click="openShiftDetail(requestedShiftId)"><i class="far fa-redo" aria-hidden="true"></i>Erneut versuchen</x-ui.buttons.button-basic>
            </div>
            <div x-show="!loading && !error" x-bind:aria-busy="loading" data-calendar-panel-content>
                @if($selectedShift)
                    <x-operations.panel.tab name="overview" :id-prefix="$calendarTabsPrefix">
                        {{-- Derselbe Aufbau wie im Schichtplan: Besetzung, Zeit & Ort als Text (Karte eingeklappt), Auftrag. --}}
                        <x-operations.shift-overview :shift="$selectedShift" :staffing="$panelStaffing" :timezone="$displayTimezone" :native="$panelNative">
                            @if($panelOpenSlots > 0)
                                <x-slot:crewActions>
                                    <x-ui.buttons.button-basic type="button" size="sm" x-on:click="tab = 'staffing'" data-calendar-panel-staffing>
                                        <i class="far fa-users" aria-hidden="true"></i>Besetzung ansehen
                                    </x-ui.buttons.button-basic>
                                </x-slot:crewActions>
                            @endif
                        </x-operations.shift-overview>
                        @include('livewire.operations.partials.duty-proof-coverage', ['shift' => $selectedShift])
                        <x-operations.panel.group title="Planstand" :meta="$panelPlanState" data-calendar-panel-plan-state>
                            <p class="rt-ops-panel__text">Geändert und veröffentlicht wird im Schichtplan.</p>
                        </x-operations.panel.group>
                    </x-operations.panel.tab>
                    <x-operations.panel.tab name="staffing" :id-prefix="$calendarTabsPrefix">
                        <x-operations.panel.group :title="$panelClosed ? 'Historische Besetzung' : 'Eingeteilte Mitarbeitende'" :meta="$panelClosed ? $panelStaffing->plannedPlacesLabel() : $panelReserved.' von '.$selectedShift->required_staff">
                            <div class="rt-ops-panel__list">
                                @forelse($panelAssignments as $assignment)
                                    @php
                                        $assignmentValue = $assignment->status instanceof \BackedEnum ? $assignment->status->value : (string) $assignment->status;
                                    @endphp
                                    <div @class(['flex min-h-16 items-center gap-3 px-3.5 py-2.5', 'opacity-60' => in_array($assignmentValue, ['declined', 'cancelled'], true)]) wire:key="calendar-assignment-{{ $assignment->id }}">
                                        <div class="min-w-0 flex-1">
                                            @if($assignment->user)<x-user.person-anchor-preview :user="$assignment->user" :show-presence="false" :show-email="false" :size="9" />@else<span class="ops-muted">Unbekannter Mitarbeiter</span>@endif
                                            <p class="mt-0.5 truncate text-xs text-rt-muted dark:text-rt-dark-muted">{{ method_exists($assignment->status, 'label') ? $assignment->status->label() : \Illuminate\Support\Str::headline($assignmentValue) }}@if($assignment->note) · {{ $assignment->note }}@endif</p>
                                        </div>
                                    </div>
                                @empty
                                    <p class="px-4 py-7 text-center text-sm text-rt-muted dark:text-rt-dark-muted">{{ $panelClosed ? 'Keine Zuweisung dokumentiert.' : 'Noch niemand eingeteilt.' }}</p>
                                @endforelse
                                @for($slot = 0; $slot < $panelOpenSlots; $slot++)
                                    <div class="flex min-h-12 items-center gap-3 px-3.5 py-2 text-sm text-rt-muted dark:text-rt-dark-muted"><span class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-dashed border-rt-line dark:border-rt-dark-line" aria-hidden="true"><i class="far fa-user-plus"></i></span>Platz offen</div>
                                @endfor
                            </div>
                        </x-operations.panel.group>
                    </x-operations.panel.tab>
                    @if($panelActivity)
                        <x-operations.panel.tab name="activity" :id-prefix="$calendarTabsPrefix">
                            <livewire:operations.duty-activity :shift-id="$selectedShift->id" :key="'calendar-duty-'.$selectedShift->id" />
                        </x-operations.panel.tab>
                    @endif
                @endif
            </div>
        </div>
        @if($selectedShift)
            {{-- Im Kalender wird nicht bearbeitet: die Hauptaktion führt in den Schichtplan (gleiche Stelle wie „Bearbeiten“). --}}
            <x-operations.panel.footer x-show="!loading && !error" links-label="Verknüpfte Bereiche der Schicht">
                <x-slot:links>
                    @if($panelLinks && $selectedShift->order)
                        <x-ui.buttons.button-basic mode="link" size="sm" :href="\App\Support\Operations\OperationsPages::url('cases', ['view' => 'orders', 'section' => 'overview', 'order' => $selectedShift->order->id])" data-calendar-panel-order-link><i class="far fa-briefcase" aria-hidden="true"></i>Auftrag öffnen</x-ui.buttons.button-basic>
                    @endif
                </x-slot:links>
                <kbd class="rt-ops-panel__kbd" title="Mit Esc schließen">Esc</kbd>
                <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic>
                @if($panelLinks)
                    <x-ui.buttons.button-basic mode="primary" :href="\App\Support\Operations\OperationsPages::url('shifts', ['view' => 'plan', 'shift' => $selectedShift->id])" data-calendar-panel-plan>
                        <i class="far fa-pen" aria-hidden="true"></i>Im Schichtplan bearbeiten
                    </x-ui.buttons.button-basic>
                @else
                    <x-ui.buttons.button-basic type="button" mode="primary" wire:click="openShift({{ $selectedShift->id }})" wire:loading.attr="disabled" wire:target="openShift" data-calendar-panel-plan>
                        <i class="far fa-pen" aria-hidden="true"></i>Im Schichtplan bearbeiten
                    </x-ui.buttons.button-basic>
                @endif
            </x-operations.panel.footer>
        @endif
    </div>
</x-operations.panel>
