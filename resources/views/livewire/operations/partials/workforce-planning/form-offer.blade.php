<fieldset class="rt-employee-form__section ops-full">
    <legend>Dienst und Frist</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field id="workforce-offer-shift" label="Veröffentlichter Dienst" model="form.shift_id" type="select" :live="true" required>
            <option value="">Auswählen</option>
            @foreach($shifts->filter(fn ($shift) => $shift->revision === $shift->published_revision && $shift->published_revision > 0) as $shift)
                <option value="{{ $shift->id }}">{{ $shift->title }} · {{ \App\Support\Operations\DutyPeriodLabel::make($shift->starts_at, $shift->ends_at, $shift->timezone) }}</option>
            @endforeach
        </x-operations.field>
        <x-operations.field label="Angebotsfrist" model="form.expires_at" type="datetime-local" required />
    </div>
</fieldset>
@if($planRevision)
    <fieldset class="rt-employee-form__section ops-full">
        <legend>Geeignete Mitarbeitende</legend>
        <div class="rt-wfp-candidates">
            @foreach($people as $person)
                <div wire:key="offer-person-{{ $person->id }}">
                    <x-ui.forms.checkbox wire:model="form.user_ids" :value="$person->id" :label="$person->name" :disabled="($candidateIssues[$person->id] ?? []) !== []" />
                    @if(($candidateWishes[$person->id] ?? 'unknown') !== 'unknown')<p class="ops-muted">{{ ['free_requested'=>'Freiwunsch','preferred'=>'Dienstwunsch','available'=>'Verfügbarkeit gemeldet'][$candidateWishes[$person->id]] ?? 'Planungswunsch' }}</p>@endif
                    @foreach($candidateIssues[$person->id] ?? [] as $issue)<p class="ops-muted">{{ $issue['message'] }}</p>@endforeach
                </div>
            @endforeach
        </div>
        <x-ui.forms.input-error for="form.user_ids" />
    </fieldset>
@endif
@include('livewire.operations.partials.workforce-planning.more')
