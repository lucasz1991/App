{{-- Positionsformular des Eingangs im gemeinsamen Formularaufbau: Abschnitte mit Überschrift,
     „Zeitzone“ unter „Weitere Angaben“ (klappt bei einem Fehler am Feld auf). Im Seitenfenster
     speichert die Fußleiste; nur die eingebettete Variante bringt eigene Knöpfe mit. --}}
<form wire:submit="{{ $manualEditorOpen ? 'saveManualPosition' : 'saveProposal' }}" class="ops-form rt-employee-form rt-eingang-form mt-3" @unless($embedded) id="intake-drawer-position-form-{{ $this->getId() }}" @endunless data-intake-position-form data-eingang-form>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Leistung</legend>
        <div class="rt-employee-form__grid">
            <x-operations.field :scope="$this->getId()" label="Bezeichnung" model="proposalForm.demand.title" />
            <x-operations.activity-field :catalog="$activityCatalog ?? collect()" :scope="$this->getId()" model="proposalForm.demand.role_name" :value="$proposalForm['demand']['role_name'] ?? ''" />
            <x-operations.field :scope="$this->getId()" label="Einsatzort" model="proposalForm.demand.location_name" />
            <x-operations.field :scope="$this->getId()" label="Personalbedarf" model="proposalForm.demand.required_staff" type="number" min="1" max="999" />
            @unless($embedded)
                <x-operations.field :scope="$this->getId()" label="Übernahme als" model="proposalForm.business_path" type="select" :wide="true">
                    <option value="inquiry">Anfrage mit Angebot / Kundenzusage</option>
                    @can('operations.manage')<option value="direct_order">Auftrag direkt annehmen</option>@endcan
                </x-operations.field>
            @endunless
        </div>
    </fieldset>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Zeitraum</legend>
        <div class="rt-employee-form__grid">
            <x-operations.field :scope="$this->getId()" label="Beginn" model="proposalForm.demand.starts_at" type="datetime-local" />
            <x-operations.field :scope="$this->getId()" label="Ende" model="proposalForm.demand.ends_at" type="datetime-local" />
        </div>
        <details class="rt-employee-form__more ops-full" @if($errors->hasAny(['proposalForm.demand.timezone', 'demand.timezone', 'timezone'])) open @endif>
            <summary>Weitere Angaben · {{ ($proposalForm['demand']['timezone'] ?? '') ?: config('operations.display_timezone') }}</summary>
            <div class="rt-employee-form__grid">
                <x-operations.field :scope="$this->getId()" label="Zeitzone" model="proposalForm.demand.timezone" />
            </div>
        </details>
    </fieldset>
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Erforderliche Qualifikationen</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            @forelse($qualifications as $qualification)
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model="proposalForm.demand.qualification_ids" value="{{ $qualification->id }}" class="mt-1 rounded border-rt-border text-rt-red focus:ring-rt-red" /><span>{{ $qualification->name }}</span></label>
            @empty<p class="ops-muted">Keine aktiven Qualifikationen hinterlegt.</p>@endforelse
        </div>
        @if($payload['raw_requirements'] ?? [])<label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model="proposalForm.requirements_reviewed" class="mt-1 rounded border-rt-border text-rt-red focus:ring-rt-red" /><span>Ich habe die erkannten Anforderungen geprüft und den passenden Qualifikationen zugeordnet.</span></label>@endif
    </fieldset>
    @foreach(($proposalForm['segments'] ?? []) as $index => $segment)
        <fieldset class="rt-employee-form__section rt-eingang-form__abschnitt ops-full" wire:key="segment-{{ $this->getId() }}-{{ $editingProposalId ?? 'new' }}-{{ $index }}">
            <legend>Schichtabschnitt {{ $index + 1 }}</legend>
            <div class="rt-employee-form__grid">
                <x-operations.field :scope="$this->getId()" label="Beginn" :model="'proposalForm.segments.'.$index.'.starts_at'" type="datetime-local" />
                <x-operations.field :scope="$this->getId()" label="Ende" :model="'proposalForm.segments.'.$index.'.ends_at'" type="datetime-local" />
                <x-operations.field :scope="$this->getId()" label="Personalbedarf" :model="'proposalForm.segments.'.$index.'.required_staff'" type="number" min="1" max="999" />
                <x-operations.field :scope="$this->getId()" label="Pause (Minuten)" :model="'proposalForm.segments.'.$index.'.planned_break_minutes'" type="number" min="0" />
            </div>
            <details class="rt-employee-form__more ops-full" @if($errors->hasAny(['proposalForm.segments.'.$index.'.timezone', 'segments.'.$index.'.timezone'])) open @endif>
                <summary>Weitere Angaben · {{ ($segment['timezone'] ?? '') ?: config('operations.display_timezone') }}</summary>
                <div class="rt-employee-form__grid">
                    <x-operations.field :scope="$this->getId()" label="Zeitzone" :model="'proposalForm.segments.'.$index.'.timezone'" />
                </div>
            </details>
            <div><x-ui.buttons.button-basic type="button" size="sm" wire:click="removeSegment({{ $index }})">Abschnitt entfernen</x-ui.buttons.button-basic></div>
        </fieldset>
    @endforeach
    <div class="ops-full"><x-ui.buttons.button-basic type="button" wire:click="addSegment"><i class="far fa-plus" aria-hidden="true"></i>Abschnitt hinzufügen</x-ui.buttons.button-basic></div>
    @if($embedded)
        {{-- Eingebettete Variante ohne Fensterfuß: gleiche Reihenfolge wie überall – Abbrechen, Speichern ganz rechts. --}}
        <div class="rt-eingang-form__fuss ops-full">
            <x-ui.buttons.button-basic type="button" wire:click="cancelPositionEdit">Abbrechen</x-ui.buttons.button-basic>
            <x-ui.buttons.button-basic type="submit" mode="primary" wire:loading.attr="disabled">Korrektur speichern</x-ui.buttons.button-basic>
        </div>
    @else
        <p class="rt-employee-form__hint ops-full">Speichern erhält den Entwurf. Beim anschließenden Bestätigen werden Anfragen übernommen oder die gewählten Direktaufträge angenommen.</p>
    @endif
</form>
