{{-- The existing clock owns every booking; this bar only exposes its state and entry point. --}}
@php
    $clockSheetId = 'employee-clock-'.$this->getId();
    $closeClockSheet = "if (!document.querySelector('dialog[open]') && !Array.from(document.querySelectorAll('[data-rt-modal-shell]')).some(panel => panel.id !== ".\Illuminate\Support\Js::from($clockSheetId)." && panel.getClientRects().length && getComputedStyle(panel).visibility !== 'hidden')) employeeClockOpen = false";
@endphp
<div class="rt-clock-access" x-data="{ employeeClockOpen: false }" data-employee-clock-access
    x-bind:data-clock-state="clockState(@js($clockEndedToday ?? false))" x-bind:data-clock-cue="clockFeedback?.action"
    x-on:work-time-day-opened.window="employeeClockOpen = true"
    x-on:personal-time-conflicts-opened.window="employeeClockOpen = false">
    <span class="sr-only" role="status" x-text="employeeClockOpen ? '' : clockFeedback?.message"></span>
    <button type="button" class="rt-clock-access__summary" x-on:click="employeeClockOpen = true" aria-label="Arbeitsuhr und Dienstaktionen öffnen">
        <x-operations.clock-indicator :ended-today="$clockEndedToday ?? false" />
        <span><strong>Meine Arbeitszeit</strong>
            <span x-text="active && ['running','paused'].includes(active.status) ? elapsed() + ' h · ' + (active.status === 'paused' ? 'In Pause' : 'Läuft') : (ready ? (clockState(@js($clockEndedToday ?? false)) === 'completed' ? 'Arbeitszeit beendet' : 'Noch nicht gestartet') : 'Uhr wird geladen')"></span>
            <small role="status" aria-atomic="true" x-text="conflicts > 0 ? 'Zeitprüfung erforderlich' : (error || transferStatus())"></small>
        </span>
    </button>
    <x-ui.buttons.button-basic mode="primary" x-show.important="ready && (!active || !['running','paused'].includes(active.status)) && !conflicts && !error" x-cloak x-bind:disabled="busy || !ready || conflicts > 0" x-on:click="capture({ action: 'start_day' })"><i class="fas fa-play" aria-hidden="true"></i> Arbeitszeit starten</x-ui.buttons.button-basic>
    <x-ui.buttons.button-basic x-show.important="!ready || (active && ['running','paused'].includes(active.status)) || conflicts > 0 || error" x-cloak x-on:click="employeeClockOpen = true">Uhr öffnen <i class="far fa-arrow-right" aria-hidden="true"></i></x-ui.buttons.button-basic>
    <x-operations.modal title="Meine Arbeitszeit" :id="$clockSheetId" show-expression="employeeClockOpen" :close-action="$closeClockSheet">
        <div class="rt-personal-work ops-stack" data-employee-clock-body>
            @if(isset($upcomingClockDuty) && $upcomingClockDuty && ! $clockOffers->contains('id', $upcomingClockDuty->id))
                <div class="rt-workday-actions__duty">
                    <div class="rt-workday-actions__summary"><strong>{{ $upcomingClockDuty->shift->title }}</strong><p>{{ $upcomingClockDuty->shift->starts_at->copy()->setTimezone($displayTimezone)->format('d.m. · H:i') }}</p></div>
                    <div class="rt-workday-actions__duty-controls">
                        @if($upcomingClockDuty->status->value === 'requested' && ! $upcomingClockDuty->plan_is_stale)
                            <x-ui.buttons.button-basic wire:click="openConsentRequest('shift',{{ $upcomingClockDuty->id }},{{ $upcomingClockDuty->shift->revision }})" wire:loading.attr="disabled">Anfrage prüfen</x-ui.buttons.button-basic>
                        @else
                            @include('livewire.operations.partials.personal-shift-actions', ['assignment' => $upcomingClockDuty, 'shift' => $upcomingClockDuty->shift])
                        @endif
                    </div>
                </div>
            @endif
            @include('livewire.operations.partials.personal-clock', ['compactMobileClock' => false, 'compactActionClock' => false])
        </div>
        <x-slot:footer><x-ui.buttons.button-basic x-on:click="employeeClockOpen = false">Schließen</x-ui.buttons.button-basic></x-slot:footer>
    </x-operations.modal>
</div>
