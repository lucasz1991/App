{{-- „Weitere Angaben“: Die Zeitzone ist vorbelegt und liegt eingeklappt; bei einem Fehler klappt der Abschnitt auf. --}}
<details class="rt-employee-form__more ops-full" data-wfp-more="{{ $errors->has('form.timezone') ? 'open' : 'closed' }}" @if($errors->has('form.timezone')) open @endif>
    <summary>Weitere Angaben · <span>{{ ($form['timezone'] ?? '') !== '' ? $form['timezone'] : 'Zeitzone fehlt' }}</span></summary>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Zeitzone" model="form.timezone" :required="$timezoneRequired ?? true" />
    </div>
</details>
