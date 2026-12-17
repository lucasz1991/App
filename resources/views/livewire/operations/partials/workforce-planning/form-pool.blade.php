@php
    // Namen klein geschrieben für die Suche im Browser; die Auswahl selbst bleibt in form.user_ids.
    $pickerPeople = $people->map(fn ($person) => ['id' => (string) $person->id, 'name' => mb_strtolower($person->name)])->values()->all();
@endphp
<fieldset class="rt-employee-form__section ops-full">
    <legend>Pool</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Poolname" model="form.name" required />
        <x-operations.field label="Typ" model="form.kind" type="select" required><option value="regular">Stammpool</option><option value="springer">Springer</option><option value="reserve">Reserve</option></x-operations.field>
        <x-operations.field label="Standort" model="form.location_name" />
        <x-operations.field label="Verantwortlich" model="form.responsible_id" type="select"><option value="">Nicht zugeordnet</option>@foreach($managers as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</x-operations.field>
    </div>
    <x-ui.forms.checkbox wire:model="form.is_active" label="Aktiv" />
</fieldset>
<fieldset class="rt-employee-form__section rt-wfp-picker ops-full" data-wfp-picker
    x-data="{
        query: '',
        onlyChosen: false,
        people: @js($pickerPeople),
        chosen() { return (this.$wire.form.user_ids || []).map(String); },
        shows(person) {
            if (!person) return false;
            if (this.onlyChosen && !this.chosen().includes(person.id)) return false;
            const needle = this.query.trim().toLowerCase();
            return needle === '' || person.name.includes(needle);
        },
        get hits() { return this.people.filter(person => this.shows(person)).length; },
    }">
    <legend>Mitarbeitende</legend>
    <div class="rt-wfp-picker__bar">
        <label class="rt-wfp-picker__search">
            <i class="far fa-search" aria-hidden="true"></i>
            {{-- Enter im Suchfeld darf das Formular nicht absenden. Der leere Wert ist nötig: ohne ihn schreibt Blade den Attributnamen als Ausdruck hinein. --}}
            <x-ui.forms.search context="native" x-model="query" x-on:keydown.enter.prevent="" placeholder="Mitarbeitende suchen" aria-label="Mitarbeitende im Pool suchen" data-wfp-picker-search="" />
        </label>
        <p class="rt-wfp-picker__count" aria-live="polite"><strong x-text="chosen().length">{{ count($form['user_ids'] ?? []) }}</strong> ausgewählt</p>
        <x-ui.buttons.button-basic type="button" mode="link" size="sm" x-on:click="onlyChosen = !onlyChosen" x-bind:aria-pressed="onlyChosen.toString()"><span x-text="onlyChosen ? 'Alle zeigen' : 'Nur ausgewählte'">Nur ausgewählte</span></x-ui.buttons.button-basic>
    </div>
    <div class="rt-wfp-picker__list">
        @foreach($people as $person)
            <div class="rt-wfp-picker__item" wire:key="pool-person-{{ $person->id }}" x-show="shows(people[{{ $loop->index }}])" x-bind:data-chosen="chosen().includes('{{ $person->id }}') ? 'true' : 'false'">
                <x-ui.forms.checkbox wire:model="form.user_ids" :value="$person->id" :label="$person->name" />
            </div>
        @endforeach
        <p class="rt-wfp-picker__empty" x-show="hits === 0" x-cloak>Keine Person passt zur Suche.</p>
    </div>
    <x-ui.forms.input-error for="form.user_ids" />
</fieldset>
