{{-- Bedarfsformular einer Anfrage („Neue Anfrage“ im Dialog, „Bedarf bearbeiten“ im Seitenfenster).
     Gemeinsamer Formularaufbau: Abschnitte mit Überschrift, „Zeitzone“ unter „Weitere Angaben“
     (klappt bei einem Fehler am Feld auf). Gespeichert wird über die Fußleiste des Behälters. --}}
<form wire:submit="save" class="ops-form rt-employee-form rt-eingang-form" id="{{ $formPrefix }}-demand" data-eingang-form>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Anfrage</legend>
        <div class="rt-employee-form__grid">
            <x-operations.field label="Betreff" model="form.title" required maxlength="180" :wide="true" />
            @if(!$selectedId)
                <x-operations.field label="Eingangsweg" model="form.channel" type="select"><option value="manual">Manuell</option><option value="email">E-Mail</option><option value="phone">Telefon</option><option value="portal">Portal</option></x-operations.field>
                <x-operations.field label="Eingangsreferenz" model="form.source_reference" maxlength="190" />
                <x-operations.field label="Original / Gesprächsnotiz" model="form.original" type="textarea" required maxlength="20000" :wide="true" />
            @endif
        </div>
    </fieldset>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Kunde und Kontakt</legend>
        <div class="rt-employee-form__grid">
            <x-operations.field label="Kunde" model="form.customer_id" type="select" :wide="true"><option value="">Bitte zuordnen</option>@foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->company_name }}</option>@endforeach</x-operations.field>
            <x-operations.field label="Ansprechpartner" model="form.contact_name" maxlength="180" :wide="true" />
            <x-operations.field label="E-Mail" model="form.contact_email" type="email" />
            <x-operations.field label="Telefon" model="form.contact_phone" type="tel" />
        </div>
    </fieldset>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Einsatz</legend>
        <div class="rt-employee-form__grid">
            <x-operations.field label="Beginn" model="form.starts_at" type="datetime-local" />
            <x-operations.field label="Ende" model="form.ends_at" type="datetime-local" />
            <x-operations.field label="Einsatzort" model="form.location_name" maxlength="180" :wide="true" />
            <x-operations.activity-field :catalog="$activityCatalog" :scope="$this->getId()" model="form.role_name" :value="$form['role_name'] ?? ''" />
            <x-operations.field label="Personalbedarf" model="form.required_staff" type="number" min="1" max="999" />
        </div>
        <details class="rt-employee-form__more ops-full" @if($errors->has('form.timezone') || $errors->has('timezone')) open @endif>
            <summary>Weitere Angaben · {{ ($form['timezone'] ?? '') ?: config('operations.display_timezone') }}</summary>
            <div class="rt-employee-form__grid">
                <x-operations.field label="Zeitzone" model="form.timezone" required />
            </div>
        </details>
    </fieldset>
</form>
