@php
    $caseShiftChosen = ($form['shift_id'] ?? '') !== '';
@endphp
<fieldset class="rt-employee-form__section ops-full">
    <legend>Betroffener Dienst</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Dienst" model="form.shift_id" type="select" :live="true" required>
            <option value="">Auswählen</option>
            @foreach($shifts as $shift)
                <option value="{{ $shift->id }}">{{ $shift->title }} · {{ \App\Support\Operations\DutyPeriodLabel::make($shift->starts_at, $shift->ends_at, $shift->timezone) }}</option>
            @endforeach
        </x-operations.field>
        {{-- Statt einer getippten Zuweisungsnummer: die belegten Einsatzplätze des gewählten Dienstes. --}}
        <x-operations.field label="Betroffene Zuweisung" model="form.shift_assignment_id" type="select" :disabled="$caseAssignments === []">
            <option value="">Kein bestimmter Einsatzplatz</option>
            @foreach($caseAssignments as $option)<option value="{{ $option['id'] }}">{{ $option['label'] }}</option>@endforeach
        </x-operations.field>
    </div>
    <p class="rt-employee-form__hint">
        @if(! $caseShiftChosen)Nach der Wahl des Dienstes stehen hier die eingeplanten Personen zur Auswahl.
        @elseif($caseAssignments === [])In diesem Dienst ist niemand eingeplant; der Fall betrifft dann den Dienst als Ganzes.
        @else Ohne Auswahl betrifft der Fall den Dienst als Ganzes.
        @endif
    </p>
</fieldset>
<fieldset class="rt-employee-form__section ops-full">
    <legend>Fall</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Falltyp" model="form.kind" type="select" required><option value="failure">Ausfall</option><option value="relief">Ablösung</option><option value="reserve">Bereitschaft</option><option value="callout">Abruf</option></x-operations.field>
        <x-operations.field label="Verantwortlich" model="form.responsible_id" type="select" required>@foreach($managers as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</x-operations.field>
        <x-operations.field label="Frist" model="form.due_at" type="datetime-local" required />
    </div>
</fieldset>
<x-operations.field label="Meldung" model="form.note" type="textarea" required maxlength="1000" :wide="true" />
@include('livewire.operations.partials.workforce-planning.more')
