<div @class(['rt-comm-meetings flex h-full min-h-0 flex-col overflow-hidden text-rt-text dark:text-rt-dark-text', 'rt-comm-meetings--editing' => $pane === 'form']) wire:poll.visible.10s
     x-on:meeting-form-closed="$nextTick(() => document.getElementById('meeting-open-' + $event.detail.mode)?.focus())">
    @if ($pane === 'list' || $pane === 'form')
        <x-ui.floating.toolbar label="Meetings suchen und filtern" search>
            <x-ui.forms.search context="floating" id="communication-meeting-search" wire:model.live.debounce.300ms="search" placeholder="Meetings suchen …" aria-label="Meetings suchen" autocomplete="off" />
            <x-slot:actions>
                <x-ui.dropdown.anchor-dropdown align="right" width="48" :offset="6" dropdown-id="communication-meeting-filter" layer-group="communication-controls" content-label="Meetings filtern">
                    <x-slot:trigger>
                        <button type="button" class="rt-floating-toolbar__button" aria-label="Meetings filtern" title="Meetings filtern" aria-haspopup="menu"><i class="far fa-sliders-h" aria-hidden="true"></i></button>
                    </x-slot:trigger>
                    <x-slot:content>
                        @foreach (['upcoming' => 'Anstehend', 'past' => 'Vergangen', 'all' => 'Alle'] as $key => $label)
                            <x-ui.dropdown.dropdown-link role="menuitemradio" aria-checked="{{ $filter === $key ? 'true' : 'false' }}" wire:click="$set('filter', '{{ $key }}')" x-on:click="close()">
                                <i class="far fa-check" style="visibility: {{ $filter === $key ? 'visible' : 'hidden' }}" aria-hidden="true"></i>
                                {{ $label }}
                            </x-ui.dropdown.dropdown-link>
                        @endforeach
                    </x-slot:content>
                </x-ui.dropdown.anchor-dropdown>
                @if ($canStart)
                    <button id="meeting-open-instant" type="button" wire:click="showCreate('instant')" @disabled($pane === 'form' && $formMode === 'instant') class="rt-floating-toolbar__button rt-comm-meeting-start" aria-label="Meeting jetzt starten" title="Jetzt starten"><i class="far fa-video" aria-hidden="true"></i></button>
                    <button id="meeting-open-plan" type="button" wire:click="showCreate('plan')" @disabled(! $planningReady || ($pane === 'form' && $formMode === 'plan')) class="rt-floating-toolbar__button rt-comm-meeting-plan" aria-label="Meeting planen" title="Termin planen"><i class="far fa-plus" aria-hidden="true"></i></button>
                @endif
            </x-slot:actions>
        </x-ui.floating.toolbar>
        <div class="rt-comm-meeting-list scroll-container min-h-0 flex-1 overflow-y-auto">
            @unless ($planningReady)<p role="status" class="rounded-2xl p-4 text-sm">Die Terminplanung ist noch nicht verfügbar. Sofortmeetings bleiben verfügbar.</p>@endunless
            @foreach ($live as $room)
                <article class="rt-comm-meeting-card rt-comm-meeting-card--live flex items-center" wire:key="meeting-live-{{ $room->id }}">
                    <i class="far fa-signal-stream" aria-hidden="true"></i>
                    <div class="min-w-0 flex-1">
                        @if ($room->communicationMeetingId())
                            <button type="button" class="block max-w-full truncate text-left text-sm font-bold" wire:click="openMeeting({{ $room->communicationMeetingId() }})">{{ $room->name }}</button>
                        @else
                            <p class="truncate text-sm font-bold">{{ $room->name }}</p>
                        @endif
                        <p class="text-xs">{{ data_get($room->settings, 'provisioning') ? 'Wird vorbereitet' : 'Läuft jetzt' }} · {{ $room->owner?->name }}</p>
                    </div>
                    @unless (data_get($room->settings, 'provisioning') || $room->participantFor(auth()->id())?->isRemoved())
                        <button type="button" wire:click="join({{ $room->id }})" wire:loading.attr="disabled" class="rt-comm-meeting-join min-h-11 shrink-0 rounded-lg px-3 text-sm font-semibold">Beitreten</button>
                    @endunless
                </article>
            @endforeach
            @forelse ($plans ?? [] as $meeting)
                @php
                    $session = $meeting->sessions->first(fn ($room) => $room->isActive());
                    $owner = (int) $meeting->owner_id === (int) auth()->id();
                    $response = $meeting->participants->firstWhere('user_id', auth()->id())?->response;
                    $upcoming = $meeting->status === 'scheduled' && $meeting->ends_at->isFuture();
                    $begin = $meeting->starts_at->setTimezone($meeting->timezone);
                    $end = $meeting->ends_at->setTimezone($meeting->timezone);
                @endphp
                <article class="rt-comm-meeting-card flex w-full items-center" wire:key="meeting-plan-{{ $meeting->id }}">
                    <button type="button" wire:click="openMeeting({{ $meeting->id }})" class="rt-comm-meeting-summary flex min-w-0 flex-1 items-center text-left">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-rt-surface-muted text-rt-red dark:bg-rt-dark-surface-muted"><i class="far fa-calendar" aria-hidden="true"></i></span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-bold">{{ $meeting->title }}</span>
                            <span class="block text-xs text-rt-muted dark:text-rt-dark-muted">{{ $begin->format('d.m.Y H:i') }} – {{ $end->format($begin->isSameDay($end) ? 'H:i' : 'd.m.Y H:i') }} · {{ $meeting->timezone }}</span>
                            <span class="block text-xs text-rt-muted dark:text-rt-dark-muted">{{ $meeting->status === 'cancelled' ? 'Abgesagt' : $meeting->owner?->name }} · {{ $meeting->participants->where('response', 'accepted')->count() }}/{{ $meeting->participants->count() }} zugesagt</span>
                        </span>
                    </button>
                    @if ($session && $meeting->status === 'scheduled')
                        @unless (data_get($session->settings, 'provisioning') || $session->participantFor(auth()->id())?->isRemoved())
                            <x-ui.buttons.button-basic mode="primary" wire:click="joinMeeting({{ $meeting->id }})" wire:loading.attr="disabled">Beitreten</x-ui.buttons.button-basic>
                        @endunless
                    @elseif ($upcoming && $owner && $canStart)
                        <x-ui.buttons.button-basic mode="primary" wire:click="startMeeting({{ $meeting->id }})" wire:loading.attr="disabled">Meeting starten</x-ui.buttons.button-basic>
                    @elseif ($upcoming && ! $owner && $response === 'pending')
                        <x-ui.buttons.button-basic mode="primary" wire:click="respond({{ $meeting->id }}, 'accepted')" wire:loading.attr="disabled">Zusagen</x-ui.buttons.button-basic>
                    @elseif ($upcoming && ! $owner)
                        <span class="shrink-0 text-xs font-semibold">{{ $response === 'accepted' ? 'Zugesagt' : 'Abgelehnt' }}</span>
                    @endif
                </article>
            @empty
                @if ($planningReady && $live->isEmpty())<p class="rt-comm-meeting-empty text-center text-sm">Keine passenden Termine.</p>@endif
            @endforelse
            @if ($plans?->hasPages())<x-tables.pagination :paginator="$plans" :compact="true" label="Terminseiten" />@endif
        </div>
    @endif
    @if ($pane === 'form')
        @php
            $instant = $formMode === 'instant';
            $submit = $instant ? 'createMeeting' : 'savePlan';
            $titleField = $instant ? 'name' : 'title';
            $startError = $errors->first('starts_at') ?: ($timeErrors['starts_at'][0] ?? null);
            $endError = $errors->first('ends_at') ?: ($timeErrors['ends_at'][0] ?? null);
        @endphp
        <form wire:key="meeting-editor-{{ $formMode }}-{{ $selectedMeetingId ?? 'new' }}"
              wire:submit="{{ $submit }}" class="rt-comm-meeting-form" aria-labelledby="meeting-form-heading">
            <header class="rt-meeting-form-head">
                <h2 id="meeting-form-heading" tabindex="-1" x-init="$nextTick(() => $el.focus({ preventScroll: true }))">
                    {{ match ($formMode) { 'instant' => 'Sofortmeeting starten', 'edit' => 'Termin ändern', default => 'Meeting planen' } }}
                </h2>
                <x-ui.buttons.button-basic mode="icon" tone="quiet" icon="far fa-times" label="Formular schließen" wire:click="cancelForm" />
            </header>
            <div class="rt-meeting-form-body scroll-container">
                <div class="rt-meeting-field">
                    <label for="meeting-title">Titel</label>
                    <x-ui.forms.input id="meeting-title" wire:model="name" minlength="3" :maxlength="$instant ? 80 : 120"
                        placeholder="z. B. Schichtübergabe" required
                        :aria-invalid="$errors->has($titleField) ? 'true' : null"
                        :aria-describedby="$errors->has($titleField) ? $titleField.'-error' : null" />
                    <x-ui.forms.input-error :for="$titleField" />
                </div>

                @unless ($instant)
                    <div class="rt-meeting-schedule" x-data="meetingSchedule($wire.entangle('startsAt').live, $wire.entangle('endsAt').live)">
                        <div class="rt-meeting-field">
                            <label for="meeting-date">Datum</label>
                            <x-ui.forms.date-field id="meeting-date" x-model="meetingDay" aria-label="Datum" required
                                :aria-invalid="$startError ? 'true' : null" :aria-describedby="$startError ? 'meeting-start-error' : null" />
                        </div>
                        <div class="rt-comm-meeting-times">
                            <div class="rt-meeting-field">
                                <label for="meeting-start-time">Beginn</label>
                                <x-ui.forms.input type="time" id="meeting-start-time" x-model.lazy="startTime" required
                                    :aria-invalid="$startError ? 'true' : null" :aria-describedby="$startError ? 'meeting-start-error' : null" />
                                @if ($startError)<p id="meeting-start-error" class="rt-meeting-error" role="alert">{{ $startError }}</p>@endif
                            </div>
                            <div class="rt-meeting-field">
                                <label for="meeting-end-time">Ende</label>
                                <x-ui.forms.input type="time" id="meeting-end-time" x-model.lazy="finishTime" required
                                    :aria-invalid="$endError ? 'true' : null" :aria-describedby="$endError ? 'meeting-end-error' : null" />
                                @if ($endError)<p id="meeting-end-error" class="rt-meeting-error" role="alert">{{ $endError }}</p>@endif
                            </div>
                        </div>
                        <div class="rt-meeting-schedule-meta">
                            <span role="status">@if ($duration !== null){{ $duration }} {{ $duration === 1 ? 'Minute' : 'Minuten' }}@endif</span>
                            <label class="rt-meeting-zone">
                                <i class="far fa-globe" aria-hidden="true"></i><span class="sr-only">Zeitzone</span>
                                <select wire:model.change="timezone" required
                                    @if ($errors->has('timezone')) aria-invalid="true" aria-describedby="timezone-error" @endif>
                                    @foreach (timezone_identifiers_list() as $zone)
                                        <option value="{{ $zone }}" @selected($timezone === $zone)>{{ $zone }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <x-ui.forms.input-error for="timezone" />
                        <label class="rt-meeting-end-day">
                            <input type="checkbox" class="rt-ui-checkbox" :checked="differentEndDay" @change="changeEndDay($el.checked)">
                            Anderes Enddatum
                        </label>
                        <template x-if="differentEndDay">
                            <div class="rt-meeting-field">
                                <label for="meeting-end-date">Enddatum</label>
                                <x-ui.forms.date-field id="meeting-end-date" x-model="finishDay" aria-label="Enddatum" required
                                    :aria-invalid="$endError ? 'true' : null" :aria-describedby="$endError ? 'meeting-end-error' : null" />
                            </div>
                        </template>
                    </div>

                    @if ($formMode === 'plan')
                        <fieldset class="rt-meeting-participants" x-data>
                            <legend>Teilnehmer @if ($selectionIds)<span aria-live="polite">· {{ count($selectionIds) }} ausgewählt</span>@endif</legend>
                            <label class="rt-meeting-search">
                                <i class="far fa-search" aria-hidden="true"></i><span class="sr-only">Teilnehmer suchen</span>
                                <x-ui.forms.search context="native" x-ref="peopleSearch" wire:model.live.debounce.250ms="participantSearch"
                                    placeholder="Teilnehmer suchen und hinzufügen" aria-label="Teilnehmer suchen"
                                    :aria-invalid="$errors->has('participant_ids') ? 'true' : null"
                                    :aria-describedby="$errors->has('participant_ids') ? 'participant-ids-error' : (empty($selectionIds) ? 'meeting-participant-hint' : null)" />
                            </label>
                            <x-ui.forms.input-error for="participant_ids" />
                            @if (empty($selectionIds) && ! $errors->has('participant_ids'))
                                <p id="meeting-participant-hint" class="rt-meeting-hint">Mindestens eine Person auswählen.</p>
                            @endif
                            @if (trim($participantSearch) !== '')
                                <ul class="rt-meeting-results" aria-label="Suchergebnisse">
                                    @forelse ($candidates as $person)
                                        <li wire:key="meeting-result-{{ $person->id }}">
                                            <label class="rt-meeting-person">
                                                <input type="checkbox" class="sr-only" wire:model.live="participantIds" value="{{ $person->id }}"
                                                    aria-label="{{ $person->name }} hinzufügen" @change="$refs.peopleSearch.focus()">
                                                <x-chat.avatar :name="$person->name" size="xs" :decorative="true" />
                                                <span class="rt-meeting-person-name">{{ $person->name }}</span>
                                                <i class="far fa-plus" aria-hidden="true"></i>
                                            </label>
                                        </li>
                                    @empty
                                        <li class="rt-meeting-no-results" role="status">Keine weiteren passenden Personen gefunden.</li>
                                    @endforelse
                                </ul>
                            @endif
                            @if ($selectionIds)
                                <ul class="rt-meeting-selection" aria-label="Ausgewählte Teilnehmer">
                                    @foreach ($selectionIds as $id)
                                        @php $person = $selectedPeople->get($id); @endphp
                                        <li wire:key="meeting-selected-{{ $id }}">
                                            <label class="rt-meeting-person">
                                                <input type="checkbox" class="sr-only" wire:model.live="participantIds" value="{{ $id }}" checked
                                                    aria-label="{{ $person?->name ?? 'Nicht verfügbaren Teilnehmer' }} entfernen" @change="$refs.peopleSearch.focus()">
                                                <x-chat.avatar :name="$person?->name ?? '?'" size="xs" :decorative="true" />
                                                <span class="rt-meeting-person-name">{{ $person?->name ?? 'Nicht mehr verfügbar' }}</span>
                                                <i class="far fa-times" aria-hidden="true"></i>
                                            </label>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </fieldset>
                    @endif
                @endunless

                <x-ui.forms.toggle-button id="meeting-video" label="Mit Video starten" wire:model="video" :checked="$video" class="rt-meeting-video" />
            </div>
            <footer class="rt-meeting-form-actions">
                <x-ui.buttons.button-basic type="button" wire:click="cancelForm">Abbrechen</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic mode="primary" type="submit" wire:loading.attr="disabled" wire:target="{{ $submit }}">
                    <span wire:loading.remove wire:target="{{ $submit }}">{{ $instant ? 'Meeting starten' : 'Termin speichern' }}</span>
                    <span wire:loading wire:target="{{ $submit }}">{{ $instant ? 'Startet …' : 'Speichert …' }}</span>
                </x-ui.buttons.button-basic>
            </footer>
        </form>
    @elseif ($selectedMeeting)
        @php
            $myResponse = $selectedMeeting->participants->firstWhere('user_id', auth()->id())?->response;
            $activeSession = $selectedMeeting->sessions->first(fn ($room) => $room->isActive())
                ?? $live->first(fn ($room) => $room->communicationMeetingId() === (int) $selectedMeeting->id);
            $isOwner = (int) $selectedMeeting->owner_id === (int) auth()->id();
        @endphp
        <div class="rt-comm-meeting-heading flex shrink-0 items-center gap-2 border-b border-rt-border/60 p-2 dark:border-rt-dark-border/60"><button type="button" wire:click="showList" class="h-11 w-11 rounded-xl" aria-label="Zurück zur Meetingliste"><i class="far fa-arrow-left" aria-hidden="true"></i></button><p class="min-w-0 truncate font-bold">{{ $selectedMeeting->title }}</p></div>
        <div class="rt-comm-meeting-details scroll-container min-h-0 flex-1 space-y-4 overflow-y-auto">
            <section class="space-y-3 p-4"><p class="text-sm font-semibold">{{ $selectedMeeting->starts_at->setTimezone($selectedMeeting->timezone)->format('d.m.Y H:i') }} – {{ $selectedMeeting->ends_at->setTimezone($selectedMeeting->timezone)->format('d.m.Y H:i') }}</p><p class="text-xs text-rt-muted dark:text-rt-dark-muted">{{ $selectedMeeting->timezone }} · {{ $selectedMeeting->owner?->name }}</p>
                @if ($selectedMeeting->status === 'cancelled')<p role="status" class="text-sm font-bold text-rt-red">Meeting abgesagt</p>
                @else
                    @if ($activeSession)
                        @unless (data_get($activeSession->settings, 'provisioning') || $activeSession->participantFor(auth()->id())?->isRemoved())
                            <x-ui.buttons.button-basic mode="primary" wire:click="join({{ $activeSession->id }})" wire:loading.attr="disabled">Beitreten</x-ui.buttons.button-basic>
                        @endunless
                    @elseif ($selectedMeeting->ends_at->isFuture())
                        @if ($isOwner && $canStart)
                            <x-ui.buttons.button-basic mode="primary" wire:click="startMeeting({{ $selectedMeeting->id }})" wire:loading.attr="disabled">Meeting starten</x-ui.buttons.button-basic>
                            <div class="flex flex-wrap gap-2"><button id="meeting-open-edit" type="button" wire:click="editMeeting({{ $selectedMeeting->id }})" class="min-h-11 rounded-xl px-3 text-xs font-semibold">Termin ändern</button><button type="button" wire:click="cancelMeeting({{ $selectedMeeting->id }})" wire:confirm="Meeting wirklich absagen?" wire:loading.attr="disabled" class="min-h-11 rounded-xl px-3 text-xs font-semibold text-rt-red">Termin absagen</button></div>
                        @elseif (! $isOwner)
                            <div class="flex flex-wrap gap-2" aria-label="Termin-Zusage">
                                <button type="button" wire:click="respond({{ $selectedMeeting->id }}, 'accepted')" aria-pressed="{{ $myResponse === 'accepted' ? 'true' : 'false' }}" class="min-h-11 rounded-xl border border-rt-border px-3 text-xs font-semibold">Zusagen</button>
                                <button type="button" wire:click="respond({{ $selectedMeeting->id }}, 'declined')" aria-pressed="{{ $myResponse === 'declined' ? 'true' : 'false' }}" class="min-h-11 rounded-xl border border-rt-border px-3 text-xs font-semibold">Ablehnen</button>
                            </div>
                        @endif
                    @else
                        <p class="text-sm text-rt-muted dark:text-rt-dark-muted">Termin vergangen</p>
                    @endif
                @endif
            </section>
            <section class="p-4"><h3 class="mb-2 text-sm font-bold">Teilnehmer</h3>@foreach ($selectedMeeting->participants as $participant)<p class="flex min-h-11 items-center justify-between gap-3 text-sm"><span class="min-w-0 truncate">{{ $participant->user?->name }}</span><span class="text-xs text-rt-muted dark:text-rt-dark-muted">{{ match ($participant->response) { 'accepted' => 'Zugesagt', 'declined' => 'Abgelehnt', default => 'Offen' } }}</span></p>@endforeach</section>
        </div>
    @endif
</div>
