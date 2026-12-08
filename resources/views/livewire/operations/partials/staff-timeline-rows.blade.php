@php
    $focusStart = $focus['shift']?->starts_at->copy()->setTimezone($zone);
    $focusEnd = $focus['shift']?->ends_at->copy()->setTimezone($zone);
    // Die Zeilen werden auch einzeln nachgeladen; dann fehlt der Wert aus der Rahmenansicht.
    $timelineToday ??= now($zone)->toDateString();
@endphp
@forelse($rows as $row)
    @php
        $personCanCommunicate = $personCanUseQuickActions && $row['user']->isActive() && ! $row['user']->is($personViewer);
        $personCanCall = $personCanCommunicate && $personCanStartCall
            && ($row['user']->isAdmin() || $row['user']->hasRbacPermission('calls.join'));
    @endphp
    <div class="rt-personnel-timeline-name min-w-0" data-staff-row="{{ $row['user']->id }}" data-timeline-person-column wire:key="staff-person-{{ $row['user']->id }}" @if($focus['shift']) data-focus-fit="{{ $focus['candidates']->has($row['user']->id) ? 'eligible' : 'blocked' }}" @endif>
        <div class="rt-timeline-person-summary">
        <x-user.person-anchor-preview :defer-panel="true" :user="$row['user']"
            :profile-url="$personCanViewProfile ? route('employees.show', $row['user']->id) : null"
            :can-message="$personCanMessage && $personCanCommunicate" :can-chat="$personCanCommunicate" :can-call="$personCanCall"
            chat-action="openDirectChat" call-action="startDirectCall" :show-presence="false"
            trigger-classes="flex min-w-0 w-full">
            <x-slot:trigger>
                <button type="button" class="min-h-11 min-w-0 w-full rounded-lg text-left outline-none transition-colors hover:text-rt-red focus-visible:ring-2 focus-visible:ring-rt-red/35 dark:hover:text-rt-dark-accent" aria-label="{{ __('app.open_person_preview') }}: {{ $row['user']->name }}" title="{{ $row['user']->name }}">
                    <x-user.public-info :user="$row['user']" :size="6" :show-email="false" :show-presence="false" name-format="initial-surname" class="rt-timeline-person-identity" />
                </button>
            </x-slot:trigger>
        </x-user.person-anchor-preview>
        @if($workloads->has($row['user']->id))
            @include('livewire.operations.partials.timeline-workload', ['workload' => $workloads->get($row['user']->id), 'person' => $row['user']])
        @endif
        </div>
        @if(!$row['user']->status)<span class="ops-muted rt-timeline-person-status">Inaktiv</span>@endif
    </div>
    <div class="rt-personnel-timeline-track" data-timeline-lanes="{{ $row['lane_count'] }}" data-timeline-density="{{ $row['lane_count'] > 1 ? 'compact' : 'normal' }}" style="--timeline-lanes:{{ $row['lane_count'] }}" wire:key="staff-track-{{ $row['user']->id }}">
    @if($windowNavigation)
    <div class="rt-timeline-loaded-track">
    @endif
    @foreach($row['days'] as $cell)
        @php
            $focusEligible = $row['assignable'] && $focus['event'] && $focus['candidates']->has($row['user']->id)
                && $cell['date']->lt($focusEnd) && $cell['date']->addDay()->gt($focusStart);
        @endphp
        <div @class(['rt-personnel-timeline-day snap-start', 'rt-personnel-timeline-day--weekend' => $cell['date']->isWeekend(), 'rt-personnel-timeline-day--empty' => $cell['events']->isEmpty()]) data-timeline-date="{{ $cell['date']->toDateString() }}" @if($cell['date']->toDateString() === $timelineToday) data-today="true" @endif @if($focusEligible) data-focus-fit="eligible" @endif wire:key="staff-day-{{ $row['user']->id }}-{{ $cell['date']->toDateString() }}">
            @if($focusEligible)
                {{-- Die ganze passende Zelle ist das Ziel; die Zeitvorschau bleibt bis Hover/Fokus verborgen. --}}
                <button type="button" class="rt-timeline-cell-action rt-timeline-focus-target" x-bind:disabled="windowContentLoading"
                    data-timeline-proposal data-focus="true" data-user="{{ $row['user']->id }}" data-date="{{ $cell['date']->toDateString() }}" data-shift="{{ $focus['shift']->id }}" data-revision="{{ $focus['shift']->revision }}"
                    aria-haspopup="dialog" aria-label="{{ $row['user']->name }} für {{ $focus['shift']->title }} einteilen · {{ $focus['event']['timeline_label'] }}" title="{{ collect($focus['candidates']->get($row['user']->id)['reasons'] ?? [])->implode(' · ') }}"></button>
            @elseif($row['assignable'] && $cell['date']->gte($selectedFrom) && $cell['date']->lt($selectedUntil))
                @php
                    $cellStatusId = 'timeline-cell-status-'.$timelineId.'-'.$row['user']->id.'-'.$cell['date']->toDateString();
                @endphp
                <button type="button" class="rt-timeline-cell-action" data-user="{{ $row['user']->id }}" data-date="{{ $cell['date']->toDateString() }}" x-bind:disabled="windowContentLoading" aria-haspopup="dialog" aria-label="Offene Schicht auswählen: {{ $row['user']->name }} · {{ $cell['date']->format('d.m.Y') }}" aria-describedby="{{ $cellStatusId }}" data-timeline-cell-action>
                    <span class="rt-timeline-cell-status" aria-hidden="true"><i class="far fa-circle" data-timeline-cell-status-icon></i></span>
                    <span id="{{ $cellStatusId }}" class="sr-only" data-timeline-cell-status-text></span>
                </button>
            @endif
        </div>
    @endforeach
    <div class="rt-personnel-timeline-events">
        @foreach($row['events'] as $event)
            @php
                $state = in_array($event['shift_status'] ?? null, ['in_progress', 'completed'], true) ? $event['shift_status'] : $event['status_value'];
                $eventKey = $row['user']->id.'-'.$event['id'];
                $detailFacts = \App\Support\Operations\TimelineEventDetail::forEvent($event, $row, $zone, $absencesOnly, $state);
            @endphp
            <div class="rt-personnel-timeline-event" data-kind="{{ $event['kind'] }}" data-state="{{ $state }}" data-continues-before="{{ $event['continues_before'] ? 'true' : 'false' }}" data-continues-after="{{ $event['continues_after'] ? 'true' : 'false' }}" data-time-start="{{ $event['left_percent'] }}" data-time-width="{{ $event['width_percent'] }}" data-time-lane="{{ $event['lane'] }}" style="--event-left:{{ $event['left_percent'] }}%;--event-width:{{ $event['width_percent'] }}%;--event-lane:{{ $event['lane'] }}" wire:key="staff-event-{{ $eventKey }}">
                        <button type="button" class="rt-personnel-timeline-bar" aria-label="{{ $event['local_label'] }} · {{ $event['title'] }} · {{ $event['status'] }}" aria-expanded="false" aria-haspopup="dialog" aria-controls="rt-dropdown-timeline-event-{{ $timelineId }}-content"
                            data-timeline-detail="{{ json_encode($detailFacts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) }}"
                            x-on:click="$dispatch('rt-timeline-event-preview', { anchor: $el })" data-table-row-ignore>
                            <span class="rt-personnel-timeline-time"><span class="rt-personnel-timeline-time-text">{{ $event['timeline_label'] }}</span></span>
                            <span class="rt-personnel-timeline-duration-clip" aria-hidden="true">
                                @foreach($event['time_segments'] as $segment)
                                    <span class="rt-personnel-timeline-mark" style="left:{{ ($segment['left_percent'] - $event['left_percent']) / $event['width_percent'] * 100 }}%;width:{{ $segment['width_percent'] / $event['width_percent'] * 100 }}%" aria-hidden="true"></span>
                                @endforeach
                            </span>
                        </button>
            </div>
        @endforeach
    </div>
    @if($focus['event'] && $focus['candidates']->has($row['user']->id))
        {{-- Eine rein visuelle Vorschau über der Zeitachse, ohne zweite Klickfläche oder eigene Lane. --}}
        <div class="rt-timeline-focus" aria-hidden="true" data-time-start="{{ $focus['event']['left_percent'] }}" data-time-width="{{ $focus['event']['width_percent'] }}" wire:key="staff-focus-{{ $row['user']->id }}-{{ $focus['shift']->id }}" style="--time-label-offset:clamp(55px, {{ $focus['event']['left_percent'] + $focus['event']['width_percent'] / 2 }}%, calc(100% - 55px));--time-badge-width:max(110px, {{ $focus['event']['width_percent'] }}%)">
            <span class="rt-personnel-timeline-time rt-timeline-focus-preview">
                <span class="rt-personnel-timeline-time-text">{{ $focus['event']['timeline_label'] }}</span>
            </span>
            <span class="rt-personnel-timeline-duration-clip">
                @foreach($focus['event']['time_segments'] as $segment)
                    <span class="rt-timeline-focus-duration" style="left:{{ $segment['left_percent'] }}%;width:{{ $segment['width_percent'] }}%"></span>
                @endforeach
            </span>
        </div>
    @endif
    @if($planningEnabled && !$absencesOnly && $showSuggestions)
        <div class="rt-timeline-proposals" aria-label="Unverbindliche Besetzungsvorschläge" wire:key="staff-proposals-{{ $row['user']->id }}">
            @foreach($proposalRows->get($row['user']->id,collect()) as $proposal)
                @continue($focus['shift'] && $proposal['shift_id'] === $focus['shift']->id)
                <div class="rt-timeline-proposal-shell" style="--proposal-left:{{ $proposal['left_percent'] }}%;--proposal-center:{{ $proposal['left_percent'] + ($proposal['width_percent'] / 2) }}%;--proposal-width:{{ $proposal['width_percent'] }}%;--proposal-duration-width:calc(var(--timeline-days) * var(--timeline-day-width) * {{ $proposal['width_percent'] / 100 }})" data-fit="{{ $proposal['fit'] }}" wire:key="{{ $proposal['id'] }}">
                    <button type="button" class="rt-timeline-proposal" data-user="{{ $proposal['user_id'] }}" data-shift="{{ $proposal['shift_id'] }}" data-revision="{{ $proposal['revision'] }}" x-bind:disabled="windowContentLoading" data-fit="{{ $proposal['fit'] }}" data-urgency="{{ $proposal['urgency'] }}" aria-haspopup="dialog" aria-label="Vorschlag prüfen: {{ $row['user']->name }} · {{ $proposal['title'] }} · {{ $proposal['local_label'] }} · {{ $proposal['fit_label'] }} · {{ $proposal['urgency_label'] }}" title="{{ $proposal['fit_label'] }} · {{ $proposal['urgency_label'] }} · {{ $proposal['title'] }} · {{ implode(' · ',$proposal['reasons']) }}" data-timeline-proposal>
                        <i class="far {{ $proposal['fit'] === 'review' ? 'fa-exclamation-circle' : ($proposal['fit'] === 'preferred' ? 'fa-check-circle' : 'fa-lightbulb') }}" aria-hidden="true"></i>
                        <span>{{ $proposal['timeline_label'] }}</span>
                        @if($proposal['urgency'] !== 'normal')<i class="far fa-clock rt-timeline-proposal__urgency" aria-hidden="true"></i>@endif
                        <span class="rt-timeline-proposal-duration" aria-hidden="true"></span>
                    </button>
                    <div class="rt-timeline-proposal-ping animate-ping motion-reduce:animate-none" aria-hidden="true"></div>
                </div>
            @endforeach
        </div>
    @endif
    @if($windowNavigation)
    </div>
    @endif
    </div>
@empty<div class="rt-personnel-timeline-empty">Keine Mitarbeiter gefunden.</div>@endforelse
