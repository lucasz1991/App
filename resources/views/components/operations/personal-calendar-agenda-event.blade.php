@props(['segment', 'day', 'idPrefix' => 'personal-agenda', 'showDate' => false])
@php
    $event = $segment['event'];
    $dayTitleId = $idPrefix.'-'.$day['date']->toDateString().'-title-'.$event->id;
@endphp
<li data-viewport-item data-event-tone="{{ $segment['tone'] }}" wire:key="{{ $idPrefix }}-{{ $day['date']->toDateString() }}-{{ $event->id }}">
    @if($showDate)
        <section aria-labelledby="{{ $dayTitleId }}">
            <h3 class="rt-pcal-agenda-date" id="{{ $dayTitleId }}">{{ $day['date']->locale('de')->isoFormat('dd., D. MMMM') }}</h3>
    @endif
    <button type="button" class="rt-pcal-agenda-event" wire:click="openCalendarEvent('{{ $event->id }}')" data-personal-event="{{ $event->id }}" aria-label="{{ $segment['accessible_label'] }} · Details öffnen"
        x-bind:data-selected="(calendarHover || calendarFocus || calendarSelection) === @js($event->id) ? '' : null"
        x-on:pointerenter="calendarHover = @js($event->id)" x-on:pointerleave="calendarHover = null"
        x-on:focus="calendarFocus = @js($event->id)" x-on:blur="calendarFocus = null" x-on:click="calendarSelection = @js($event->id)">
        <span class="rt-pcal-agenda-time">
            @if($segment['all_day'])
                Ganztägig
            @else
                <span>{{ $segment['visible_start']->format('H:i') }}</span>
                <span>{{ $segment['visible_end']->eq($day['date']->addDay()) ? '24:00' : $segment['visible_end']->format('H:i') }}</span>
            @endif
        </span>
        <span class="rt-pcal-agenda-node" aria-hidden="true"></span>
        <span class="rt-pcal-agenda-copy">
            <strong>{{ $event->title }}</strong>
            <span>@if($segment['place']){{ $segment['place'] }}@else{{ $event->kind === 'absence' ? 'Abwesenheit' : ($event->kind === 'training' ? 'Schulung' : 'Dienst') }}@endif</span>
            @if($segment['continues_before'] || $segment['continues_after'])<small>{{ $event->starts->format('d.m. H:i') }} – {{ $event->ends->format('d.m. H:i') }}</small>@endif
            @if($segment['dst_changed'])<small>Zeitumstellung · {{ $event->starts->format('H:i P') }} – {{ $event->ends->format('H:i P') }}</small>@endif
            @if($event->kind === 'shift' && $event->record->plan_is_stale)<small>Planänderung in Prüfung</small>@endif
        </span>
        <span class="rt-pcal-agenda-status">{{ \App\Support\Operations\OperationsNavigation::status($event->status) }}</span>
        <i class="far fa-chevron-right rt-pcal-agenda-chevron" aria-hidden="true"></i>
    </button>
    @if($showDate)</section>@endif
</li>
