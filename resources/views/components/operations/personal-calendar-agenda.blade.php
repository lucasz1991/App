@props(['days', 'idPrefix' => 'personal-agenda', 'list' => false])
<div @class(['rt-pcal-agenda', 'rt-pcal-agenda--list' => $list]) data-calendar-agenda>
    @if($list)
        @php($agendaRows = $days->flatMap(fn ($day) => collect($day['segments'])->map(fn ($segment) => ['day' => $day, 'segment' => $segment])))
        <x-operations.viewport-pager :id="$idPrefix.'-events'" label="Termine im Zeitraum" page-size="3" desktop-size="6" min-item-height="88">
            <ol class="rt-pcal-agenda-list rt-pcal-agenda-list--dated" data-viewport-items>
                @foreach($agendaRows as $row)
                    <x-operations.personal-calendar-agenda-event :segment="$row['segment']" :day="$row['day']" :id-prefix="$idPrefix" :show-date="true" />
                @endforeach
            </ol>
            @if($agendaRows->isEmpty())<p class="rt-pcal-empty"><i class="far fa-calendar" aria-hidden="true"></i><span>Keine Termine in diesem Zeitraum.</span></p>@endif
        </x-operations.viewport-pager>
    @else
    @forelse($days as $day)
        <section class="rt-pcal-agenda-day" wire:key="{{ $idPrefix }}-{{ $day['date']->toDateString() }}" aria-labelledby="{{ $idPrefix }}-{{ $day['date']->toDateString() }}-title">
            <header class="rt-pcal-agenda-heading">
                <h3 id="{{ $idPrefix }}-{{ $day['date']->toDateString() }}-title" tabindex="-1">{{ $day['date']->locale('de')->isoFormat('dd., D. MMMM') }}</h3>
                <span>{{ $day['summary'] }}</span>
            </header>
            @if(count($day['segments']))
                <x-operations.viewport-pager :id="$idPrefix.'-events-'.$day['date']->toDateString()" label="Tagestermine" page-size="3" desktop-size="6" min-item-height="60">
                <ol class="rt-pcal-agenda-list" data-viewport-items>
                    @foreach($day['segments'] as $segment)
                        <x-operations.personal-calendar-agenda-event :segment="$segment" :day="$day" :id-prefix="$idPrefix" />
                    @endforeach
                </ol>
                    <x-slot:actions>
                        <button type="button" class="rt-pcal-expand-day" aria-label="Alle Tagestermine ansehen" x-show="calendarPane !== 'agenda'" x-on:click="calendarPane = 'agenda'; $nextTick(() => $el.closest('[data-calendar-agenda]').querySelector('[data-viewport-item]:not([hidden]) [data-personal-event]')?.focus({preventScroll:true}))"><span class="rt-pcal-expand-day__full">Alle ansehen</span><span class="rt-pcal-expand-day__short">Alle</span><i class="far fa-arrow-right" aria-hidden="true"></i></button>
                    </x-slot:actions>
                </x-operations.viewport-pager>
            @else
                <p class="rt-pcal-empty"><i class="far fa-calendar" aria-hidden="true"></i><span>Keine Termine an diesem Tag.</span></p>
            @endif
        </section>
    @empty
        <p class="rt-pcal-empty"><i class="far fa-calendar" aria-hidden="true"></i><span>Keine Termine in diesem Zeitraum.</span></p>
    @endforelse
    @endif
</div>
