@php
    $swapPersonChosen = ($form['target_user_id'] ?? '') !== '';
@endphp
<fieldset class="rt-employee-form__section ops-full">
    <legend>Mein Dienst</legend>
    <x-operations.field id="workforce-source-assignment" label="Mein bestätigter Dienst" model="form.source_id" type="select" :live="true" required>
        <option value="">Auswählen</option>
        @foreach($ownAssignments as $assignment)
            <option value="{{ $assignment->id }}">{{ $assignment->shift->title }} · {{ \App\Support\Operations\DutyPeriodLabel::make($assignment->shift->starts_at, $assignment->shift->ends_at, $assignment->shift->timezone) }}</option>
        @endforeach
    </x-operations.field>
</fieldset>
<fieldset class="rt-employee-form__section ops-full">
    <legend>Übergabe oder Tausch</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Übergabe an" model="form.target_user_id" type="select" :live="true" required>
            <option value="">Auswählen</option>
            @foreach($people->where('id', '!=', auth()->id()) as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
        </x-operations.field>
        {{-- Der Tauschdienst wird aus den Diensten der gewählten Person gewählt; den Planstand führt der Server. --}}
        <x-operations.field label="Tauschdienst (optional)" model="form.target_id" type="select" :live="true" :disabled="$swapOptions === []">
            <option value="">Kein Tausch – nur Übergabe</option>
            @foreach($swapOptions as $option)<option value="{{ $option['id'] }}">{{ $option['label'] }}</option>@endforeach
        </x-operations.field>
    </div>
    <p class="rt-employee-form__hint">
        @if(! $swapPersonChosen)Für einen Tausch zuerst wählen, wer deinen Dienst übernimmt.
        @elseif($swapOptions === [])Diese Person hat keinen bestätigten, veröffentlichten Dienst, der sich tauschen lässt. Eine Übergabe ist trotzdem möglich.
        @else Ohne Tauschdienst wird dein Dienst nur übergeben.
        @endif
    </p>
</fieldset>
<x-operations.field label="Notiz (optional)" model="form.note" type="textarea" maxlength="1000" :wide="true" />
<p class="rt-employee-form__hint ops-full">Erst stimmt die gewählte Person zu, danach gibt die Disposition frei.</p>
