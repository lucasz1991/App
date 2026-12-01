@php
    $periodCaption = \Carbon\CarbonImmutable::parse($timeFrom)->format('d.m.Y').' – '.\Carbon\CarbonImmutable::parse($timeUntil)->format('d.m.Y');
@endphp
@php($openTimeCount = $timeCompleteness ? count($timeCompleteness['missing_shift_times']) + count($timeCompleteness['missing_training_times'] ?? []) + count($timeCompleteness['unfinished_times']) : 0)
<div class="rt-time-review" x-data data-personal-time-review
    x-on:personal-time-issues-opened.window="$wire.set('timeIssuesOpen', true)"
    x-on:personal-time-period-applied.window="$wire.set('timePeriodOpen', false)">
    <header class="rt-time-review__heading">
        <h2>Meine Zeiten</h2>
        <details class="rt-time-review__export"
            x-on:click.outside="$el.open = false"
            x-on:keydown.escape="if ($el.open) { $event.stopPropagation(); $el.open = false; $el.querySelector('summary').focus() }">
            <summary><i class="far fa-download" aria-hidden="true"></i> Export</summary>
            <div>
                <p class="rt-time-entry__meta">{{ $periodCaption }} · alle Status</p>
                <x-ui.buttons.button-basic wire:click="exportOwnTimes" wire:loading.attr="disabled" aria-label="Dienstzeiten CSV herunterladen">Eigene Dienstzeiten (CSV v1)</x-ui.buttons.button-basic>
                @if($workTimeReady)
                    <x-ui.buttons.button-basic wire:click="exportOwnWorkTimes" wire:loading.attr="disabled" aria-label="Arbeitszeiten CSV herunterladen">Alle eigenen Arbeitszeiten (CSV v2)</x-ui.buttons.button-basic>
                @endif
            </div>
        </details>
    </header>
    <div id="personal-time-clock" tabindex="-1">
        @if($workTimeReady)
            @include('livewire.operations.partials.personal-clock-access')
        @else
            @include('livewire.operations.partials.personal-clock', ['compactActionClock' => true])
        @endif
    </div>
    <section class="rt-time-review__records" id="personal-time-issues" tabindex="-1">
        <div class="rt-time-review__filters"
            x-on:personal-time-status-applied.window="$nextTick(() => { if (document.activeElement === document.body) $el.querySelector('#personal-time-status')?.focus({preventScroll:true}) })">
            <h3>Zeitmeldungen</h3>
            <div class="rt-time-review__status" wire:key="time-status-{{ $timeFilter }}">
                <x-ui.forms.label for="personal-time-status" value="Status" class="sr-only"/>
                <x-ui.forms.select id="personal-time-status" :value="$timeFilter" action="showTimeFilter" aria-label="Zeitstatus">
                    @foreach($timeFilterOptions as $status => $label)<option value="{{ $status }}">{{ $label }}</option>@endforeach
                </x-ui.forms.select>
            </div>
            <x-ui.buttons.button-basic mode="link" class="rt-time-review__period-trigger" wire:click="openTimePeriod" wire:loading.attr="disabled"><i class="far fa-calendar" aria-hidden="true"></i>{{ $periodCaption }}</x-ui.buttons.button-basic>
            @if($openTimeCount > 0)<x-ui.buttons.button-basic class="rt-time-review__issues-trigger" wire:click="$set('timeIssuesOpen',true)">{{ $openTimeCount }} offen <i class="far fa-arrow-right" aria-hidden="true"></i></x-ui.buttons.button-basic>@endif
        </div>
        <x-operations.viewport-pager :id="'employee-times-'.$timeFilter.'-'.$timeFrom.'-'.$timeUntil" label="Zeitmeldungen" :paginator="$times" page-size="3" desktop-size="6" min-item-height="108">
        <div class="rt-time-review__list" aria-label="Meine Zeitmeldungen" data-viewport-items>
            @forelse($times as $item)
                <article wire:key="personal-time-{{ $item->id }}" class="rt-time-review__item" data-viewport-item>@include('components.tables.rows.personal.time-row')</article>
            @empty
                <div class="rt-time-review__empty"><i class="far fa-clock" aria-hidden="true"></i><h3>{{ $timeFilter === 'all' ? 'Noch keine Zeiten in diesem Zeitraum' : 'Keine passenden Zeitmeldungen' }}</h3><p>Wähle einen anderen Zeitraum oder Status.</p>
                    @if($workTimeReady)<x-ui.buttons.button-basic wire:click="openGeneralManual">Zeit nachtragen</x-ui.buttons.button-basic>@endif
                </div>
            @endforelse
        </div>
        </x-operations.viewport-pager>
    </section>
    @if($workTimeReady)<livewire:operations.work-time-capture-review :personal="true" />@endif
    @if($manualAssignments->isNotEmpty())<x-ui.buttons.button-basic class="rt-time-review__legacy" wire:click="openForm('manual')">Andere Dienstzeit nachtragen</x-ui.buttons.button-basic>@endif
    <x-operations.modal wire:model.live="timeIssuesOpen" title="Offene Zeitmeldungen" :id="'employee-time-issues-'.$this->getId()">
        <div x-on:click.capture="if ($event.target.closest('button,a')) $wire.timeIssuesOpen = false">@include('livewire.operations.partials.personal-time-issues')</div>
        <x-slot:footer><x-ui.buttons.button-basic wire:click="$set('timeIssuesOpen',false)">Schließen</x-ui.buttons.button-basic></x-slot:footer>
    </x-operations.modal>
    <x-operations.modal wire:model.live="timePeriodOpen" title="Zeitraum auswählen" :id="'employee-time-period-'.$this->getId()">
                <form id="employee-time-period-form-{{ $this->getId() }}" wire:submit="applyTimePeriod" class="rt-time-review__period-fields rt-personal-form">
                    @foreach(['from' => 'Von', 'until' => 'Bis'] as $key => $label)
                        <div>
                            <x-ui.forms.label :for="'employee-time-'.$key" :value="$label"/>
                            <x-ui.forms.date-field :id="'employee-time-'.$key" :aria-label="'Meine Zeiten '.$label" wire:model="timePeriod.{{ $key }}"
                                :aria-invalid="$errors->has('timePeriod.'.$key) ? 'true' : 'false'" :aria-describedby="$errors->has('timePeriod.'.$key) ? \Illuminate\Support\Str::slug('timePeriod.'.$key).'-error' : null"/>
                            <x-ui.forms.input-error :for="'timePeriod.'.$key"/>
                        </div>
                    @endforeach

                </form>
        <x-slot:footer><div class="rt-employee-form__actions">
            <x-ui.buttons.button-basic type="button" wire:click="cancelTimePeriod">Abbrechen</x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic type="submit" form="employee-time-period-form-{{ $this->getId() }}" mode="primary" wire:loading.attr="disabled">Anwenden</x-ui.buttons.button-basic>
        </div></x-slot:footer>
    </x-operations.modal>
    @include('livewire.operations.partials.personal-time-forms')
    <x-operations.modal wire:model="sectionsOpen" title="Tatsächliche Arbeitsabschnitte">@if($sectionsOpen && $sectionsId)<livewire:operations.work-time-sections :entry-id="$sectionsId" :key="'time-sections-'.$sectionsId" />@endif</x-operations.modal>
</div>
