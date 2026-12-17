{{-- Fall bearbeiten: oben steht, worum es geht – Dienst, betroffene Person, Meldung und bisherige Kontakte. --}}
@if($caseContext)
    <section class="rt-wfp-context ops-full" aria-label="Fall" data-wfp-context="case">
        <div class="rt-wfp-context__duty">
            <div class="rt-wfp-context__head">
                <i class="far fa-user-clock" aria-hidden="true"></i>
                <strong>{{ $caseContext['title'] }}</strong>
                <span>{{ $caseContext['when'] }}@if($caseContext['meta'] !== '') · {{ $caseContext['meta'] }}@endif</span>
            </div>
            <dl class="rt-wfp-facts">
                <div><dt>Fall</dt><dd>{{ $caseContext['kind'] }} <x-operations.status :value="$caseContext['status']" :label="$caseContext['statusLabel']" :tone="match($caseContext['status']) { 'escalated' => 'red', 'resolved' => 'green', default => 'blue' }" /></dd></div>
                <div><dt>Betroffen</dt><dd>{{ $caseContext['affected']?->name ?? 'Dienst als Ganzes' }}</dd></div>
                <div><dt>Frist</dt><dd>{{ $caseContext['due'] }}@if($caseContext['overdue']) <x-operations.status value="overdue" tone="red" />@endif</dd></div>
                <div><dt>Verantwortlich</dt><dd>{{ $caseContext['responsible'] ?? 'Nicht zugeordnet' }}</dd></div>
            </dl>
        </div>
        @if($caseContext['note'] !== '')<p class="rt-wfp-context__note"><span>Meldung:</span> „{{ $caseContext['note'] }}“</p>@endif
        @if($caseContext['contacts'] !== [])
            <div class="rt-wfp-context__log">
                <p>Letzte Kontaktversuche</p>
                <ul>
                    @foreach($caseContext['contacts'] as $contact)
                        <li><span>{{ collect([$contact['at'], $contact['channel'], $contact['who']])->filter()->implode(' · ') }}</span> {{ $contact['note'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
@endif
<fieldset class="rt-employee-form__section ops-full">
    <legend>Nächster Schritt</legend>
    <div class="rt-employee-form__grid">
        <x-operations.field label="Aktion" model="form.action" type="select" required><option value="contact">Kontaktversuch</option><option value="escalate">Eskalieren</option><option value="handover">Ablösung dokumentieren</option><option value="resolve">Mit bestätigtem Ersatz lösen</option></x-operations.field>
        <x-operations.field label="Mitarbeiter / Ersatz" model="form.user_id" type="select"><option value="">Auswählen</option>@foreach($people as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</x-operations.field>
        <x-operations.field label="Kontaktweg" model="form.channel" type="select"><option value="phone">Telefon</option><option value="email">E-Mail</option><option value="portal">Portal</option><option value="chat">Chat</option></x-operations.field>
        <x-operations.field label="Tatsächliche Ablösung" model="form.handed_over_at" type="datetime-local" />
    </div>
</fieldset>
<x-operations.field label="Ergebnis / Begründung" model="form.note" type="textarea" required minlength="5" maxlength="1000" :wide="true" />
@include('livewire.operations.partials.workforce-planning.more', ['timezoneRequired' => false])
