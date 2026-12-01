@php
    $manualFormId = 'employee-duty-time-'.$this->getId();
    $correctionFormId = 'employee-correction-'.$this->getId();
@endphp
@if($manualAssignments->isNotEmpty())
    <x-operations.modal wire:model="manualOpen" title="Dienstzeit nachtragen">
        <form id="{{ $manualFormId }}" wire:key="{{ $manualFormId }}" wire:submit="saveManual" class="ops-form rt-personal-form rt-employee-form rt-employee-form--steps" data-employee-form data-employee-steps
            x-data="rtEmployeeFormSteps()" x-on:employee-form-navigate.window="navigate($event)" x-on:submit.capture="submit($event)" x-on:keydown.enter.capture="implicitSubmit($event)" x-on:invalid.capture="revealInvalid($event.target)">
            <x-operations.form-steps :labels="['Dienst', 'Zeitraum', 'Prüfen']" />
            <section class="rt-employee-form__step ops-full" data-form-step="0" x-show.important="step === 0">
            <h3 data-step-heading tabindex="-1">Welchen Dienst trägst du nach?</h3>
            <div data-review-label="Dienst"><x-operations.field label="Dienst" model="manualAssignmentId" type="select" :wide="true" :live="true" required>
                <option value="">Dienst auswählen</option>
                @foreach($manualAssignments as $item)<option value="{{ $item->id }}">{{ $item->shift->starts_at->setTimezone($item->shift->timezone)->format('d.m.Y H:i') }} · {{ $item->shift->title }} · {{ $item->shift->timezone }}</option>@endforeach
            </x-operations.field></div>
            <div data-review-label="Grund des Nachtrags"><x-operations.field label="Grund des Nachtrags" model="manualTime.note" type="textarea" rows="3" required minlength="5" maxlength="1000" /><p class="rt-employee-form__hint">Mindestens 5 Zeichen.</p></div>
            </section>
            <section class="rt-employee-form__step ops-full" data-form-step="1" x-show.important="step === 1" x-cloak>
            <h3 data-step-heading tabindex="-1">Zeitraum und Pause</h3>
            <div data-review-section><x-operations.work-time-interval model="manualTime" :values="$manualTime" :timezone="$manualAssignments->firstWhere('id', $manualAssignmentId)?->shift?->timezone" /></div>
            </section>
            <x-operations.form-review />
        </form>
        <x-slot:footer><x-operations.form-step-actions :form-id="$manualFormId" cancel-action="$set('manualOpen', false)" submit-action="saveManual" submit-label="Nachtrag speichern" /></x-slot:footer>
    </x-operations.modal>
@endif
<x-operations.modal wire:model="correctionOpen" title="Zeit korrigieren">
    <form id="{{ $correctionFormId }}" wire:key="{{ $correctionFormId }}" wire:submit="correct" class="ops-form rt-personal-form rt-employee-form rt-employee-form--steps" data-employee-form data-employee-steps
        x-data="rtEmployeeFormSteps()" x-on:employee-form-navigate.window="navigate($event)" x-on:submit.capture="submit($event)" x-on:keydown.enter.capture="implicitSubmit($event)" x-on:invalid.capture="revealInvalid($event.target)">
        <x-operations.form-steps :labels="['Zeitraum', 'Grund', 'Prüfen']" />
        <section class="rt-employee-form__step ops-full" data-form-step="0" x-show.important="step === 0">
        <h3 data-step-heading tabindex="-1">Welche Zeiten sind richtig?</h3>
        @if(isset($correctingEntry) && $correctingEntry->status === 'returned' && filled($correctingEntry->review_note))
            <div class="rt-employee-form__review-note ops-full"><strong>Rückgabe aus der Zeitprüfung</strong><p>{{ $correctingEntry->review_note }}</p></div>
        @endif
        <div data-review-section><x-operations.work-time-interval model="correction" :values="$correction ?? []" :timezone="($correctingEntry ?? null)?->timezone" /></div>
        </section>
        <section class="rt-employee-form__step ops-full" data-form-step="1" x-show.important="step === 1" x-cloak>
        <h3 data-step-heading tabindex="-1">Warum korrigierst du die Zeit?</h3>
        <div data-review-label="Korrekturgrund"><x-operations.field label="Korrekturgrund" model="correction.note" type="textarea" rows="4" required minlength="5" maxlength="1000" /><p class="rt-employee-form__hint">Mindestens 5 Zeichen.</p></div>
        </section>
        <x-operations.form-review />
    </form>
    <x-slot:footer><x-operations.form-step-actions :form-id="$correctionFormId" cancel-action="cancelCorrection" submit-action="correct" submit-label="Korrektur speichern" /></x-slot:footer>
</x-operations.modal>
