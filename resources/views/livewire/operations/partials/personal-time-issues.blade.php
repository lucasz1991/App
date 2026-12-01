@if($timeCompleteness && !$timeCompleteness['complete'])
            <section class="rt-time-review__missing" aria-label="Offene Zeitmeldungen">
                <header><h3>Offene Zeitmeldungen</h3><x-ui.badge size="sm">{{ count($timeCompleteness['missing_shift_times']) + count($timeCompleteness['missing_training_times'] ?? []) + count($timeCompleteness['unfinished_times']) }}</x-ui.badge></header>
                @foreach($timeCompleteness['missing_shift_times'] as $missing)
                    @php($manualDuty = $manualAssignments->firstWhere('id', $missing['assignment_id']))
                    <div class="rt-time-review__missing-row" wire:key="missing-shift-{{ $missing['assignment_id'] }}">
                        <div><strong>{{ $missing['title'] }}</strong><p>{{ \Carbon\CarbonImmutable::parse($missing['starts_at'])->setTimezone($displayTimezone)->format('d.m.Y · H:i') }} · Dienst ohne Zeitmeldung</p>
                            @unless($manualDuty)<p>Bitte den veröffentlichten Dienststand mit der Disposition prüfen.</p>@endunless
                        </div>
                        @if($manualDuty)
                            <x-ui.buttons.button-basic wire:click="openManualAssignment({{ $manualDuty->id }}, {{ $manualDuty->plan_revision }})" wire:loading.attr="disabled">Zeit nachtragen</x-ui.buttons.button-basic>
                        @endif
                    </div>
                @endforeach
                @foreach($timeCompleteness['missing_training_times'] ?? [] as $missing)
                    <div class="rt-time-review__missing-row" wire:key="missing-training-{{ $missing['training_session_id'] }}">
                        <div><strong>{{ $missing['title'] }}</strong><p>{{ \Carbon\CarbonImmutable::parse($missing['starts_at'])->setTimezone($displayTimezone)->format('d.m.Y') }} · Schulung ohne Zeitmeldung</p></div>
                        <x-ui.buttons.button-basic wire:click="openTrainingManual({{ $missing['training_session_id'] }})" wire:loading.attr="disabled">Zeit nachtragen</x-ui.buttons.button-basic>
                    </div>
                @endforeach
                @foreach($timeCompleteness['unfinished_times'] as $unfinished)
                    <div class="rt-time-review__missing-row" wire:key="unfinished-time-{{ $unfinished['id'] }}">
                        <div><strong>{{ $unfinished['title'] }}</strong>
                            <p>{{ \Carbon\CarbonImmutable::parse($unfinished['starts_at'])->setTimezone($displayTimezone)->format('d.m.Y · H:i') }} · {{ $timeFilterOptions[$unfinished['status']] }}</p>
                            @if(filled($unfinished['review_note']))<p>{{ $unfinished['review_note'] }}</p>@endif
                        </div>
                        @if(($unfinished['day_clock'] ?? false) && in_array($unfinished['status'], ['completed', 'returned'], true))
                            <x-ui.buttons.button-basic wire:click="openDayReview({{ $unfinished['id'] }})">Tagesbeleg prüfen</x-ui.buttons.button-basic>
                        @elseif($unfinished['status'] === 'returned')
                            <x-ui.buttons.button-basic wire:click="editTime({{ $unfinished['id'] }}, {{ $unfinished['revision'] }})">Korrigieren</x-ui.buttons.button-basic>
                        @elseif($unfinished['status'] === 'completed')
                            @if($unfinished['capture_id'])
                                @php($submitAction = 'capture('.\Illuminate\Support\Js::from(['action' => 'submit', 'entry_capture_id' => $unfinished['capture_id'], 'revision' => $unfinished['revision'], 'timezone' => $unfinished['timezone']]).')')
                                <x-ui.buttons.button-basic :x-on:click="$submitAction" x-bind:disabled="busy || !ready || conflicts > 0">Zur Prüfung einreichen</x-ui.buttons.button-basic>
                            @else
                                <x-ui.buttons.button-basic wire:click="clock({{ $unfinished['id'] }}, {{ $unfinished['revision'] }}, 'submit')" wire:loading.attr="disabled">Zur Prüfung einreichen</x-ui.buttons.button-basic>
                            @endif
                        @else
                            <a href="#personal-time-clock" class="rt-time-review__clock-link">Zur Arbeitsuhr</a>
                        @endif
                    </div>
                @endforeach
            </section>
        @else
            <div class="rt-time-review__empty"><i class="far fa-check" aria-hidden="true"></i><h3>Keine offenen Zeitmeldungen</h3><p>Für diesen Zeitraum ist alles erledigt.</p></div>
        @endif
