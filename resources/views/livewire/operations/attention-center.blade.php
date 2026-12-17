@php
    $isBoard = $tab === 'board';
    $isInbox = $tab === 'inbox';
    $clock = now()->setTimezone($zone)->format('H:i');
    $singleDay = $isBoard && $from === $until;
    $boardToday = $singleDay && $from === $today;
    $periodLabel = '';
    if ($isBoard && ! $periodError) {
        $periodStart = \Carbon\CarbonImmutable::parse($from, $zone);
        $periodEnd = \Carbon\CarbonImmutable::parse($until, $zone);
        $periodLabel = $boardToday ? 'Heute, '.$periodStart->format('d.m.')
            : ($singleDay ? $periodStart->locale('de')->isoFormat('dd, DD.MM.') : $periodStart->format('d.m.').' – '.$periodEnd->format('d.m.'));
    } elseif ($isBoard) {
        $periodLabel = 'Zeitraum wählen';
    }
@endphp
<section class="rt-ops ops-stack min-w-0 {{ $personal ? 'rt-personal-tasks-list' : 'rt-ops-lage' }}" @if($isBoard) data-duty-monitor-board @endif
    aria-label="{{ $mode === 'monitor' ? 'Leitstelle' : ($personal ? 'Meine Aufgaben' : 'Arbeitsliste') }}" x-data>
    @if($personal)
        @include('livewire.operations.partials.personal-tasks')
    @else
    {{-- Kopf wie in allen Bereichen der Disposition: Reiter in der Kopfleiste (am Telefon untere Navigation),
         darunter genau eine Werkzeugzeile im Seitenkopf. Die Reiter der Leitstelle setzt der Seitenrahmen. --}}
    @if(!$embedded && $mode === 'inbox')
        @php
            $areaOptions = [['value' => 'inbox', 'label' => 'Arbeitsliste', 'icon' => 'fa-tasks', 'count' => $isInbox ? ($inboxCounts['all'] ?? null) : null, 'countLabel' => 'offen']];
            if ($preferencesReady && auth()->user()->can('employees.master-data.edit')) {
                $areaOptions[] = ['value' => 'reminders', 'label' => 'Erinnerungen', 'icon' => 'fa-bell'];
            }
        @endphp
        <x-ui.navigation.area-menu id="attention-workspace-view" teleport="[data-area-menu-host]" class="rt-area-menu--labelled rt-area-menu--few" label="Arbeitsliste" :options="$areaOptions" :value="$tab" action="setTab" />
    @endif
    {{-- Die Suche gehört der gemeinsamen Tabellen-Werkzeugleiste; sie setzt Suche und Filter-Marken in den Seitenkopf.
         Im Inhalt bleibt von der Leiste nichts stehen (disposition-lage.css). --}}
    <x-tables.toolbar :title="$isBoard ? 'Dienststand filtern' : 'Arbeitsliste durchsuchen'" :id="'attention-filters-'.$this->getId()" :search-in-header="true" class="rt-ops-lage__toolbar">
        <x-slot:search><div class="rt-ops-toolrow" data-ops-toolrow><div class="rt-ops-toolrow__search"><x-ui.forms.search wire:model.live.debounce.300ms="search" :placeholder="$isBoard ? 'Mitarbeiter oder Dienst suchen' : ($isInbox ? 'Arbeitsliste durchsuchen' : 'Erinnerungen durchsuchen')" /></div>
            @if($isBoard)
                <x-operations.filter-chips :options="\App\Livewire\Operations\AttentionCenter::DUTY_FILTERS" :counts="$dutyCounts" :value="$dutyFilter" action="setDutyFilter" label="Dienststand filtern" />
            @elseif($isInbox)
                <x-operations.filter-chips :options="\App\Livewire\Operations\AttentionCenter::INBOX_FILTERS" :counts="$inboxCounts" :value="$inboxFilter" action="setInboxFilter" label="Arbeitsliste filtern" />
            @endif
        </div></x-slot:search>
    </x-tables.toolbar>
    <x-ui.page-header-actions target="action-list" wire:key="attention-toolactions-{{ $this->getId() }}">
        <div class="rt-ops-toolrow__actions" data-ops-toolrow-actions>
            @if($isBoard)
                {{-- Die Tafel lädt sich selbst nach. Solange ein Formular offen ist, pausiert das, damit keine Eingabe verloren geht. --}}
                <p class="rt-ops-stand" data-duty-refresh @if($formOpen) data-paused @endif>
                    <span class="rt-ops-stand__dot" aria-hidden="true"></span>
                    <span>Stand {{ $clock }} Uhr</span>
                    <span class="rt-ops-stand__detail">· {{ $formOpen ? 'Aktualisierung pausiert, solange ein Formular offen ist' : 'aktualisiert sich alle 30 Sekunden' }}</span>
                </p>
                <x-ui.dropdown.anchor-dropdown align="right" width="auto" offset="6" :max-height="448"
                    dropdown-id="duty-period-{{ $this->getId() }}" layer-group="operations-duty"
                    content-role="dialog" content-label="Zeitraum der Leitstelle wählen" dropdown-classes="rt-shift-plan-range-dropdown"
                    content-classes="bg-rt-surface text-rt-text dark:bg-rt-dark-surface dark:text-rt-dark-text" :trap="true" data-duty-period-control>
                    <x-slot:trigger>
                        <x-ui.buttons.button-basic type="button" size="sm" class="rt-ops-toolbutton rt-ops-toolbutton--period" aria-label="Zeitraum wählen: {{ $periodLabel }}" title="Zeitraum wählen" data-duty-period-trigger>
                            <i class="far fa-calendar-alt" aria-hidden="true"></i>
                            <span class="rt-ops-toolbutton__label rt-ops-toolbutton__label--full tabular-nums">{{ $periodLabel }}</span>
                            <span class="rt-ops-toolbutton__label rt-ops-toolbutton__label--short tabular-nums" aria-hidden="true">{{ $boardToday ? 'Heute' : $periodLabel }}</span>
                            <i class="far fa-chevron-down rt-ops-toolbutton__chevron" aria-hidden="true"></i>
                        </x-ui.buttons.button-basic>
                    </x-slot:trigger>
                    <x-slot:content>
                        <x-ui.forms.date-range-picker from-model="from" until-model="until" apply-action="applyPeriod" :today="$today" :max-days="31" :reset-on-open="true"
                            x-on:date-range-applied="close(true)" x-on:date-range-cancel="close(true)" />
                    </x-slot:content>
                </x-ui.dropdown.anchor-dropdown>
                @if($canManageProfiles)
                    <x-ui.buttons.button-basic type="button" size="sm" class="rt-ops-toolbutton" wire:click="openProfiles" wire:loading.attr="disabled" wire:target="openProfiles" title="Toleranzen der Leitstelle" data-duty-profiles-trigger>
                        <i class="far fa-sliders-h" aria-hidden="true"></i><span class="rt-ops-toolbutton__label">Toleranzen</span>
                    </x-ui.buttons.button-basic>
                @endif
            @elseif($isInbox)
                <p class="rt-ops-stand" data-paused><span class="rt-ops-stand__dot" aria-hidden="true"></span><span>Stand {{ $clock }} Uhr</span></p>
            @elseif($tab === 'reminders')
                <x-ui.buttons.button-basic type="button" size="sm" mode="primary" class="rt-ops-toolbutton" wire:click="edit"><i class="far fa-plus" aria-hidden="true"></i><span class="rt-ops-toolbutton__label">Erinnerung anlegen</span></x-ui.buttons.button-basic>
            @endif
        </div>
    </x-ui.page-header-actions>
    @if($isBoard)
        {{-- Taktgeber der Tafel: unsichtbar, aber immer im Bild, damit das Nachladen beim Rollen der Liste nicht aussetzt.
             Der Schlüssel wechselt mit dem Zustand, damit Livewire das Nachladen sicher an- und abschaltet. --}}
        <span class="rt-ops-pulse" aria-hidden="true" wire:key="duty-refresh-{{ $formOpen ? 'pause' : 'live' }}" @if(!$formOpen) wire:poll.visible.30s @endif></span>
    @endif
    <x-operations.feedback />
    @php
        $emptyMessage = match (true) {
            $isBoard && $periodError !== null => $periodError,
            $isBoard && filled($search) => 'Keine passenden Dienste für diese Suche.',
            $isBoard && $dutyFilter === 'overdue' => 'Kein Handlungsbedarf im Zeitraum.',
            $isBoard && $dutyFilter !== 'all' => 'Keine Dienste mit diesem Stand im Zeitraum.',
            $isBoard => 'Keine Dienste im gewählten Zeitraum.',
            $tab === 'reminders' => 'Noch keine Erinnerungen angelegt.',
            $isInbox && (filled($search) || $inboxFilter !== 'all') => 'Keine passenden Einträge.',
            default => 'Keine offenen Einträge.',
        };
        $hasAside = $isBoard && ! $periodError && ! $shiftId;
    @endphp
    <div class="rt-ops-lage__grid" @if($hasAside) data-with-aside @endif>
        <div class="rt-ops-lage__main">
        @if($isBoard && ! $periodError)
            <x-operations.kpis label="Lage im Zeitraum" data-duty-kpis>
                <x-operations.kpi :value="$summary['start_missing']" label="Startmeldung fehlt" short="Start fehlt" icon="fa-user-clock" tone="red" :alert="$summary['start_missing'] > 0" action="setDutyFilter('start_missing')" :active="$dutyFilter === 'start_missing'" />
                <x-operations.kpi :value="$summary['end_overdue']" label="Endmeldung fehlt" short="Ende fehlt" icon="fa-hourglass-end" tone="red" :alert="$summary['end_overdue'] > 0" action="setDutyFilter('end_overdue')" :active="$dutyFilter === 'end_overdue'" />
                <x-operations.kpi :value="$summary['running']" label="Im Dienst" icon="fa-play-circle" tone="blue" action="setDutyFilter('running')" :active="$dutyFilter === 'running'" />
                <x-operations.kpi :value="$summary['planned']" :label="$boardToday ? 'Geplant heute' : 'Geplant'" short="Geplant" icon="fa-calendar-alt" tone="slate" action="setDutyFilter('planned')" :active="$dutyFilter === 'planned'" hint="Dienste, die noch beginnen" />
                <x-operations.kpi :value="$summary['ended']" label="Beendet" icon="fa-check-circle" tone="green" action="setDutyFilter('ended')" :active="$dutyFilter === 'ended'" />
                @if($summary['review'] > 0)
                    <x-operations.kpi :value="$summary['review']" label="Stand prüfen" short="Prüfen" icon="fa-question-circle" tone="amber" :alert="true" action="setDutyFilter('review')" :active="$dutyFilter === 'review'" hint="Dienste ohne freigegebenen Planstand" />
                @endif
            </x-operations.kpis>
        @endif
            @if($isBoard)
                <x-tables.table table-key="duty-board" detail-action="openDuty" :detail-on-click="true" :columns="[
                        ['label'=>'Mitarbeiter / Dienst','key'=>'duty','width'=>'minmax(0,1.5fr)'],['label'=>'Plan','key'=>'period','width'=>'minmax(0,1fr)'],
                        ['label'=>'Meldung','key'=>'report','width'=>'minmax(0,1fr)','hideOn'=>'md'],['label'=>'Dienststand','key'=>'state','width'=>'minmax(0,1.5fr)'],
                        ['label'=>'Aktion','key'=>'actions','width'=>'minmax(0,1.55fr)'],
                    ]" :items="$items" row-view="components.tables.rows.planning.attention-record-row"
                    :row-context="['canCreateCase' => $canCreateCase, 'pageCases' => $pageCases, 'callableIds' => $callableIds, 'singleDay' => $singleDay, 'boardDay' => $from]"
                    label="Dienststand der Leitstelle" :empty="$emptyMessage" :flush-top="true" class="rt-ops-lage__table" />
            @elseif($isInbox)
                <x-tables.table :columns="[
                        ['label'=>'Vorgang','key'=>'work_item','width'=>'minmax(0,2fr)'],['label'=>'Betrifft','key'=>'subject','width'=>'minmax(0,1.1fr)','hideOn'=>'md'],
                        ['label'=>'Frist','key'=>'deadline','width'=>'minmax(0,1fr)'],['label'=>'Status','key'=>'status','width'=>'minmax(0,1fr)'],
                        ['label'=>'Aktion','key'=>'actions','width'=>'minmax(0,.8fr)'],
                    ]" :items="$items" row-view="components.tables.rows.planning.attention-record-row" label="Arbeitsliste" :empty="$emptyMessage" :flush-top="true" class="rt-ops-lage__table" />
            @else
                <x-tables.table :columns="[['label'=>'Erinnerung','key'=>'preference'],['label'=>'Vorlauf / Ruhefenster','key'=>'quiet'],['label'=>'Status','key'=>'active'],['label'=>'Aktion','key'=>'actions']]"
                    :items="$items" row-view="components.tables.rows.planning.attention-record-row" label="Erinnerungen" :empty="$emptyMessage" :flush-top="true" class="rt-ops-lage__table" />
            @endif
            <x-tables.pagination :paginator="$items" :table-key="$isBoard ? 'duty-board' : null" />
            @if($items->total() > 0 && ($isBoard || $isInbox))
                <p class="rt-ops-lage__note">{{ $isBoard ? 'Handlungsbedarf steht oben · ein Klick auf die Zeile öffnet die Details' : 'Fällige Einträge stehen oben' }}</p>
            @endif
        </div>
        @if($hasAside)
            <aside class="rt-ops-act" aria-labelledby="duty-act-now-{{ $this->getId() }}" data-duty-act-now>
                <header class="rt-ops-act__head">
                    <h2 id="duty-act-now-{{ $this->getId() }}">Jetzt handeln</h2>
                    <span class="rt-ops-act__count tabular-nums" @if($actNow['total'] > 0) data-alert @endif>{{ $actNow['total'] }} offen</span>
                </header>
                @forelse($actNow['entries'] as $entry)
                    <article class="rt-ops-act__item" data-tone="{{ $entry['tone'] }}">
                        <span class="rt-ops-act__icon" aria-hidden="true"><i class="far {{ $entry['icon'] }}"></i></span>
                        <div class="rt-ops-act__text">
                            <strong>{{ $entry['title'] }}</strong>
                            <span>{{ $entry['subject'] }}</span>
                            @if(filled($entry['meta']))<small class="tabular-nums">{{ $entry['meta'] }}</small>@endif
                        </div>
                        <div class="rt-ops-act__actions">
                            @if($entry['type'] === 'duty')
                                @include('livewire.operations.partials.duty-actions', ['row' => $entry['row'], 'details' => false])
                            @else
                                <x-ui.buttons.button-basic size="sm" :href="$entry['url']" wire:navigate>{{ $entry['action'] }}</x-ui.buttons.button-basic>
                            @endif
                        </div>
                    </article>
                @empty
                    <p class="rt-ops-act__empty"><i class="far fa-check-circle" aria-hidden="true"></i>Nichts offen. Meldungen, Störungen und Übernahmen sind auf dem Stand.</p>
                @endforelse
                @if($actNow['total'] > count($actNow['entries']))
                    <p class="rt-ops-act__more">{{ $actNow['total'] - count($actNow['entries']) }} weitere über die Reiter „Störungen“ und „Übernahmen &amp; Tausch“</p>
                @endif
            </aside>
        @endif
    </div>
    @if($mode === 'monitor')
        @include('livewire.operations.partials.duty-panels')
    @endif
    @endif
    @if($mode !== 'monitor')
    @php
        $attentionFormId = 'attention-form-'.$this->getId();
    @endphp
    <x-operations.modal wire:model="formOpen" :title="$recordId ? 'Erinnerung bearbeiten' : 'Erinnerung anlegen'" max-width="3xl">
        @if($formOpen)
        <form id="{{ $attentionFormId }}" wire:submit="save" class="ops-form rt-personal-form rt-employee-form" data-employee-form>
            @if(!$personal)<x-operations.field label="Mitarbeiter" model="form.user_id" type="select" :disabled="$subjectId !== null"><option value="">Auswählen</option>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-operations.field>@endif
            <x-operations.field label="Bereich" model="form.kind" type="select">@foreach(\App\Services\Operations\OperationsReminderService::KINDS as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</x-operations.field>
            <x-operations.field label="Vorlauf · Minuten" model="form.lead_minutes" type="number" min="0" max="86400" required />
            <fieldset class="ops-full rt-employee-form__section"><legend>Ruhefenster (optional)</legend>
                <div class="rt-employee-form__grid">
                    <x-operations.field label="Ruhefenster von" model="form.quiet_from" type="time" />
                    <x-operations.field label="Ruhefenster bis" model="form.quiet_until" type="time" />
                </div>
            </fieldset>
            <x-ui.forms.checkbox wire:model="form.is_active" label="Aktiv" />
            {{-- Die Zeitzone ist vorbelegt und ändert sich fast nie: eingeklappt, bei einem Fehler am Feld offen. --}}
            <details class="rt-employee-form__more ops-full" @if($errors->has('form.timezone')) open @endif>
                <summary>Weitere Angaben · <span>{{ $form['timezone'] ?? config('operations.display_timezone', 'Europe/Berlin') }}</span></summary>
                <div class="rt-employee-form__grid"><x-operations.field label="Zeitzone" model="form.timezone" required /></div>
            </details>
        </form>
        @endif
        <x-slot:footer>
            <div class="rt-employee-form__actions">
                <x-ui.buttons.button-basic type="button" wire:click="$set('formOpen', false)" wire:loading.attr="disabled" wire:target="save">Abbrechen</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic type="submit" form="{{ $attentionFormId }}" mode="primary" wire:loading.attr="disabled" wire:target="save">Speichern</x-ui.buttons.button-basic>
            </div>
        </x-slot:footer>
    </x-operations.modal>
    @if($decidesHere)
        @include('livewire.operations.partials.attention-decision')
    @endif
    @endif
</section>
