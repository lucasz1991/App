<fieldset class="rt-employee-form__section ops-full">
    <legend>Abgabefrist</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Name" model="form.name" required />
        <x-operations.field label="Abgabe bis" model="form.due_at" type="datetime-local" required />
    </div>
</fieldset>
<fieldset class="rt-employee-form__section ops-full">
    <legend>Wunschzeitraum</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Von" model="form.from" type="date" required />
        <x-operations.field label="Bis" model="form.until" type="date" required />
    </div>
</fieldset>
@include('livewire.operations.partials.workforce-planning.more')
@if($submissions->isNotEmpty())
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Abgaben</legend>
        <x-tables.table :columns="[['label'=>'Mitarbeiter','key'=>'name'],['label'=>'Abgabe','key'=>'status_label']]" :items="$submissions" row-view="components.tables.rows.shared.record-row" />
    </fieldset>
@endif
