<section class="rt-ops ops-stack min-w-0 {{ $personal ? 'rt-personal-tasks-list' : '' }}" @if($tab === 'board') data-duty-monitor-board @endif aria-label="{{ $mode === 'monitor' ? 'Leitstelle' : ($personal ? 'Meine Aufgaben' : 'Arbeitsliste') }}">
    @if($personal)
        @include('livewire.operations.partials.personal-tasks')
    @else
    <header class="ops-toolbar">
        @if(!$embedded)
            @php
                $areaOptions = [];
                foreach ($mode === 'monitor' ? ['board' => ['Dienststand', 'fa-clipboard-check'], 'profiles' => ['Toleranzen', 'fa-sliders-h']] : ['inbox' => ['Arbeitsliste', 'fa-tasks'], 'reminders' => ['Erinnerungen', 'fa-bell']] as $key => [$label, $icon]) {
                    if (($key !== 'profiles' || ($profilesReady && auth()->user()->can('operations.rules.manage'))) && ($key !== 'reminders' || ($preferencesReady && ($personal || auth()->user()->can('employees.master-data.edit'))))) {
                        $areaOptions[] = ['value' => $key, 'label' => $label, 'icon' => $icon];
                    }
                }
            @endphp
            <x-ui.buttons.multi-toggle :id="'attention-area-'.$this->getId()" label="Arbeitsbereiche" :show-labels="true" :options="$areaOptions" :value="$tab" action="setTab" />
        @endif
        @if($tab === 'profiles' && auth()->user()->can('operations.rules.manage'))<x-ui.buttons.button-basic type="button" wire:click="edit">Profil anlegen</x-ui.buttons.button-basic>
        @elseif($tab === 'reminders')<x-ui.buttons.button-basic type="button" wire:click="edit">Erinnerung anlegen</x-ui.buttons.button-basic>@endif
    </header>
    <x-operations.feedback />
    @if($tab === 'board')
        <x-ui.navigation.status-menu label="Dienststand filtern" action="setDutyFilter"
            :options="['all' => 'Alle Dienste', 'overdue' => 'Überfällige Meldungen']" :value="$dutyFilter"
            :icons="['all' => 'fa-clipboard-list', 'overdue' => 'fa-clock']" :counts="$dutyCounts" />
        {{-- Die Tafel lädt sich selbst nach. Solange ein Formular offen ist, pausiert das, damit keine Eingabe verloren geht.
             Der Schlüssel wechselt mit dem Zustand, damit Livewire das Nachladen sicher an- und abschaltet. --}}
        <p class="ops-muted text-xs" data-duty-refresh wire:key="duty-refresh-{{ $formOpen ? 'pause' : 'live' }}" @if(!$formOpen) wire:poll.visible.30s @endif>
            <i class="far fa-sync-alt" aria-hidden="true"></i>
            Stand {{ now()->setTimezone(config('operations.display_timezone', 'Europe/Berlin'))->format('H:i') }} Uhr ·
            {{ $formOpen ? 'Aktualisierung pausiert, solange ein Formular offen ist' : 'aktualisiert sich alle 30 Sekunden' }}
        </p>
    @endif
    <x-tables.toolbar :title="$tab === 'board' ? 'Dienststand filtern' : 'Arbeitsliste durchsuchen'" :id="'attention-filters-'.$this->getId()">
        <x-slot:search><x-ui.forms.search wire:model.live.debounce.300ms="search" :placeholder="$tab === 'board' ? 'Mitarbeiter oder Dienst suchen' : 'Arbeitsliste durchsuchen'" /></x-slot:search>
        @if($tab === 'board')<x-operations.field label="Von" model="from" type="date" live /><x-operations.field label="Bis" model="until" type="date" live />@endif
    </x-tables.toolbar>
    @php
        $emptyMessage = match (true) {
            $tab === 'board' && $periodError !== null => $periodError,
            $tab === 'board' && filled($search) => 'Keine passenden Dienste für diese Suche.',
            $tab === 'board' && $dutyFilter === 'overdue' => 'Keine überfälligen Meldungen im Zeitraum.',
            $tab === 'board' => 'Keine Dienste im gewählten Zeitraum.',
            $tab === 'reminders' => 'Noch keine Erinnerungen angelegt.',
            default => 'Keine offenen Einträge.',
        };
    @endphp
    <x-tables.table :columns="match($tab) {
        'board'=>[['label'=>'Mitarbeiter / Dienst','key'=>'duty'],['label'=>'Plan / Meldung','key'=>'period'],['label'=>'Dienststand','key'=>'state'],['label'=>'Aktion','key'=>'actions']],
        'profiles'=>[['label'=>'Profil','key'=>'name'],['label'=>'Toleranzen','key'=>'tolerances'],['label'=>'Status','key'=>'active'],['label'=>'Aktion','key'=>'actions']],
        'reminders'=>[['label'=>'Erinnerung','key'=>'preference'],['label'=>'Vorlauf / Ruhefenster','key'=>'quiet'],['label'=>'Status','key'=>'active'],['label'=>'Aktion','key'=>'actions']],
        default=>[['label'=>'Vorgang','key'=>'work_item'],['label'=>'Frist / Status','key'=>'due'],['label'=>'Aktion','key'=>'actions']],
    }" :items="$items" row-view="components.tables.rows.planning.attention-record-row" :row-context="['canCreateCase' => $canCreateCase, 'pageCases' => $pageCases]" :label="$tab === 'board' ? 'Dienststand der Leitstelle' : 'Ergebnisliste'" :empty="$emptyMessage" />
    <x-tables.pagination :paginator="$items" />
    @endif
    @php($attentionFormId = 'attention-form-'.$this->getId())
    <x-operations.modal wire:model="formOpen" :title="$tab === 'profiles' ? 'Leitstellenprofil' : ($recordId ? 'Erinnerung bearbeiten' : 'Erinnerung anlegen')" max-width="3xl">
        @if($formOpen)
        <form id="{{ $attentionFormId }}" wire:submit="save" class="ops-form rt-personal-form rt-employee-form" data-employee-form>
            @if($tab === 'profiles')
                <x-operations.field label="Name" model="form.name" required />
                <x-operations.field label="Starttoleranz · Minuten" model="form.start_grace_minutes" type="number" min="0" max="1440" required />
                <x-operations.field label="Endtoleranz · Minuten" model="form.end_grace_minutes" type="number" min="0" max="1440" required />
                <x-operations.field label="Zuständig" model="form.responsible_user_id" type="select"><option value="">Auswählen</option>@foreach($managers as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-operations.field>
                <x-ui.forms.checkbox wire:model="form.auto_cases" label="Überfällige Meldungen als Prüffall anlegen" />
            @else
                @if(!$personal)<x-operations.field label="Mitarbeiter" model="form.user_id" type="select" :disabled="$subjectId !== null"><option value="">Auswählen</option>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-operations.field>@endif
                <x-operations.field label="Bereich" model="form.kind" type="select">@foreach(\App\Services\Operations\OperationsReminderService::KINDS as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</x-operations.field>
                <x-operations.field label="Vorlauf · Minuten" model="form.lead_minutes" type="number" min="0" max="86400" required />
                <fieldset class="ops-full rt-employee-form__section"><legend>Ruhefenster (optional)</legend>
                    <div class="rt-employee-form__grid">
                        <x-operations.field label="Ruhefenster von" model="form.quiet_from" type="time" />
                        <x-operations.field label="Ruhefenster bis" model="form.quiet_until" type="time" />
                    </div>
                </fieldset>
                <x-operations.field label="Zeitzone" model="form.timezone" required />
            @endif
            <x-ui.forms.checkbox wire:model="form.is_active" label="Aktiv" />
        </form>
        @endif
        <x-slot:footer>
            <div class="rt-employee-form__actions">
                <x-ui.buttons.button-basic type="button" wire:click="$set('formOpen', false)" wire:loading.attr="disabled" wire:target="save">Abbrechen</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic type="submit" form="{{ $attentionFormId }}" mode="primary" wire:loading.attr="disabled" wire:target="save">Speichern</x-ui.buttons.button-basic>
            </div>
        </x-slot:footer>
    </x-operations.modal>
</section>
