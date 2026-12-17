{{--
    Seitenpanels der Leitstelle. Beide folgen dem Panel-Rahmen der Disposition
    (Kopf → Inhalt → Fuß, Hauptaktion rechts):
      · „Toleranzen“ – Einstellungen der Überwachung, mit den Zuständen Liste und Bearbeiten
      · „Details“    – ein Dienst mit Plan, Meldungen und den nächsten Schritten
--}}
@php
    $profileFormId = 'duty-profile-form-'.$this->getId();
@endphp
<x-operations.panel :id="'duty-profiles-panel-'.$this->getId()" wire:model="profilesOpen" label="Toleranzen der Leitstelle" data-duty-profiles-panel>
    @if($showProfiles && ! $formOpen)
        <div class="rt-ops-panel__mode" data-panel-mode="list" wire:key="duty-profiles-list">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header eyebrow="Leitstelle" title="Toleranzen" icon="fa-sliders-h"
                subtitle="Ab wann eine fehlende Start- oder Endmeldung als überfällig gilt. Es ist immer genau ein Profil aktiv." />
            <div class="rt-ops-panel__body">
                <x-operations.feedback :show-offline="false" />
                <x-operations.panel.group title="Profile" :meta="$profiles->count().' '.($profiles->count() === 1 ? 'Profil' : 'Profile')">
                    <div class="rt-ops-panel__list">
                        @forelse($profiles as $profile)
                            <div class="rt-ops-profile" wire:key="duty-profile-{{ $profile->id }}" @if($profile->is_active) data-active @endif>
                                <div class="rt-ops-profile__text">
                                    <strong>{{ $profile->name }}</strong>
                                    <span class="tabular-nums">Start {{ $profile->start_grace_minutes }} Min · Ende {{ $profile->end_grace_minutes }} Min{{ $profile->auto_cases ? ' · Prüffälle automatisch' : '' }}</span>
                                </div>
                                <x-operations.status :value="$profile->is_active ? 'active' : 'inactive'" :label="$profile->is_active ? 'Aktiv' : 'Inaktiv'" :tone="$profile->is_active ? 'green' : 'slate'" />
                                <x-ui.buttons.button-basic type="button" size="sm" wire:click="edit({{ $profile->id }})" wire:loading.attr="disabled" wire:target="edit({{ $profile->id }})"><i class="far fa-pen" aria-hidden="true"></i>Bearbeiten</x-ui.buttons.button-basic>
                            </div>
                        @empty
                            <p class="rt-ops-panel__text">Noch kein Profil angelegt. Ohne aktives Profil nimmt die Leitstelle keine Toleranzen an und meldet nichts als überfällig.</p>
                        @endforelse
                    </div>
                </x-operations.panel.group>
            </div>
            <x-operations.panel.footer>
                <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic type="button" mode="primary" wire:click="edit" wire:loading.attr="disabled" wire:target="edit"><i class="far fa-plus" aria-hidden="true"></i>Profil anlegen</x-ui.buttons.button-basic>
            </x-operations.panel.footer>
        </div>
    @elseif($showProfiles)
        <div class="rt-ops-panel__mode" data-panel-mode="form" wire:key="duty-profiles-form-{{ $recordId ?? 'new' }}">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header :eyebrow="$recordId ? 'Profil bearbeiten' : 'Neues Profil'" :title="$recordId ? (filled($form['name'] ?? '') ? $form['name'] : 'Profil') : 'Profil anlegen'"
                :icon="$recordId ? 'fa-pen' : 'fa-plus'" close-action="cancelForm" close-label="Zurück zur Liste" />
            <div class="rt-ops-panel__body">
                <x-operations.feedback :show-offline="false" />
                <form id="{{ $profileFormId }}" wire:submit="save" class="ops-form rt-personal-form rt-employee-form" data-employee-form>
                    <fieldset class="ops-full rt-employee-form__section"><legend>Profil</legend>
                        <div class="rt-employee-form__grid">
                            <x-operations.field label="Name" model="form.name" required />
                            <x-operations.field label="Zuständig" model="form.responsible_user_id" type="select"><option value="">Auswählen</option>@foreach($managers as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-operations.field>
                        </div>
                    </fieldset>
                    <fieldset class="ops-full rt-employee-form__section"><legend>Toleranzen</legend>
                        <div class="rt-employee-form__grid">
                            <x-operations.field label="Starttoleranz · Minuten" model="form.start_grace_minutes" type="number" min="0" max="1440" required />
                            <x-operations.field label="Endtoleranz · Minuten" model="form.end_grace_minutes" type="number" min="0" max="1440" required />
                        </div>
                    </fieldset>
                    <fieldset class="ops-full rt-employee-form__section"><legend>Verhalten</legend>
                        <x-ui.forms.checkbox wire:model="form.auto_cases" label="Überfällige Meldungen als Prüffall anlegen" />
                        <x-ui.forms.checkbox wire:model="form.is_active" label="Aktiv" />
                    </fieldset>
                </form>
            </div>
            <x-operations.panel.footer>
                <x-slot:note><i class="far fa-info-circle" aria-hidden="true"></i>Ein aktives Profil löst das bisher aktive ab.</x-slot:note>
                <x-ui.buttons.button-basic type="button" wire:click="cancelForm" wire:loading.attr="disabled" wire:target="cancelForm,save">Abbrechen</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic type="submit" form="{{ $profileFormId }}" mode="primary" wire:loading.attr="disabled" wire:target="save">Speichern</x-ui.buttons.button-basic>
            </x-operations.panel.footer>
        </div>
    @endif
</x-operations.panel>

<x-operations.panel :id="'duty-detail-panel-'.$this->getId()" wire:model="dutyOpen" label="Dienstdetails" data-duty-detail-panel>
    @if($dutyOpen && $duty)
        @php
            $dutyStart = $duty->starts_at?->setTimezone($zone);
            $dutyEnd = $duty->ends_at?->setTimezone($zone);
            $dutyTone = match($duty->state) { 'start_missing','end_overdue' => 'red', 'needs_review','start_due' => 'amber', 'running' => 'blue', 'ended' => 'green', default => 'slate' };
        @endphp
        <div class="rt-ops-panel__mode" data-panel-mode="detail" wire:key="duty-detail-{{ $duty->assignment_id }}">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header eyebrow="Dienststand" :title="$duty->user_name ?: 'Dienst'" :subtitle="$duty->title" icon="fa-user-clock">
                <x-slot:meta>
                    <x-operations.status :value="$duty->state" :label="$duty->status" :tone="$dutyTone" />
                    @if(filled($duty->remaining))<span class="rt-ops-cell__remaining tabular-nums" data-tone="{{ $duty->remaining_tone }}">{{ $duty->remaining }}</span>@endif
                </x-slot:meta>
            </x-operations.panel.header>
            <div class="rt-ops-panel__body">
                <x-operations.feedback :show-offline="false" />
                <x-operations.panel.group title="Plan und Meldung">
                    <dl class="rt-ops-panel__rows">
                        <x-operations.panel.row label="Mitarbeiter">{{ $duty->user_name ?: '—' }}</x-operations.panel.row>
                        <x-operations.panel.row label="Dienst">{{ $duty->title }}</x-operations.panel.row>
                        <x-operations.panel.row label="Plan"><span class="rt-ops-panel__num">{{ $dutyStart ? $dutyStart->format('d.m.Y H:i').' – '.$dutyEnd->format($dutyEnd->isSameDay($dutyStart) ? 'H:i' : 'd.m.Y H:i') : 'Planstand prüfen' }}</span></x-operations.panel.row>
                        <x-operations.panel.row label="Startmeldung"><span class="rt-ops-panel__num">{{ $duty->actual_start ? $duty->actual_start->setTimezone($zone)->format('d.m.Y H:i') : 'nicht gemeldet' }}</span></x-operations.panel.row>
                        <x-operations.panel.row label="Endmeldung"><span class="rt-ops-panel__num">{{ $duty->actual_end ? $duty->actual_end->setTimezone($zone)->format('d.m.Y H:i') : 'nicht gemeldet' }}</span></x-operations.panel.row>
                    </dl>
                </x-operations.panel.group>
                <x-operations.panel.group title="Nächste Schritte">
                    <div class="rt-ops-panel__steps">
                        @include('livewire.operations.partials.duty-actions', ['row' => $duty, 'details' => false])
                        @if($duty->shift_id)
                            <x-ui.buttons.button-basic size="sm" :href="\App\Support\Operations\OperationsPages::url('cases', ['view' => 'shifts', 'shift' => $duty->shift_id])" wire:navigate><i class="far fa-calendar-alt" aria-hidden="true"></i>Schicht im Plan öffnen</x-ui.buttons.button-basic>
                        @endif
                    </div>
                </x-operations.panel.group>
            </div>
            <x-operations.panel.footer>
                <x-slot:note><i class="far fa-sync-alt" aria-hidden="true"></i>Stand {{ now()->setTimezone($zone)->format('H:i') }} Uhr</x-slot:note>
                <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic>
            </x-operations.panel.footer>
        </div>
    @elseif($dutyOpen)
        <div class="rt-ops-panel__mode" data-panel-mode="gone" wire:key="duty-detail-gone">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header eyebrow="Dienststand" title="Dienst nicht mehr im Zeitraum" icon="fa-user-clock" />
            <div class="rt-ops-panel__body"><p class="rt-ops-panel__text">Der Dienst liegt nicht mehr im gewählten Zeitraum oder wurde zurückgezogen.</p></div>
            <x-operations.panel.footer><x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic></x-operations.panel.footer>
        </div>
    @endif
</x-operations.panel>
