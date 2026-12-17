{{--
    Seitenpanel „Entscheiden“ der Arbeitsliste (Panel-Rahmen der Disposition: Kopf → Inhalt → Fuß,
    Hauptaktion rechts). Freigaben, die nur Ja oder Nein brauchen, fallen hier – die Liste bleibt stehen,
    Filter und Position bleiben erhalten, der nächste Eintrag rückt nach.
--}}
<x-operations.panel :id="'attention-decision-panel-'.$this->getId()" wire:model="decisionOpen" label="Eintrag der Arbeitsliste entscheiden" data-attention-decision-panel>
    @if($decisionOpen && $decision)
        <div class="rt-ops-panel__mode" data-panel-mode="decision" wire:key="attention-decision-{{ $decision['id'] }}">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header :eyebrow="$decision['eyebrow']" :title="$decision['title']" :subtitle="$decision['person']" :icon="$decision['kind'] === 'time' ? 'fa-clock' : 'fa-umbrella-beach'">
                @if($decision['position'])
                    <x-slot:meta><span class="rt-ops-decision__position tabular-nums">{{ $decision['position'] }} von {{ $decision['total'] }}</span></x-slot:meta>
                @endif
            </x-operations.panel.header>
            <div class="rt-ops-panel__body">
                <x-operations.panel.group title="Worum es geht" data-decision-context>
                    <dl class="rt-ops-panel__rows">
                        @foreach($decision['rows'] as $label => $value)
                            <x-operations.panel.row :label="$label"><span @class(['rt-ops-panel__num' => in_array($label, ['Zeitraum', 'Zeit', 'Pause', 'Arbeitszeit', 'Urlaubskonto'], true)])>{{ $value }}</span></x-operations.panel.row>
                        @endforeach
                    </dl>
                </x-operations.panel.group>
                @if($decision['hints'] || $decision['duties'])
                    <x-operations.panel.group title="Vor der Freigabe prüfen" tone="warning" data-decision-hints>
                        @foreach($decision['hints'] as $hint)
                            <p class="rt-ops-panel__text">{{ $hint }}</p>
                        @endforeach
                        @if($decision['duties'])
                            <ul class="rt-ops-decision__duties">
                                @foreach($decision['duties'] as $dutyLine)
                                    <li class="tabular-nums">{{ $dutyLine }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </x-operations.panel.group>
                @endif
                <x-operations.panel.group title="Entscheidung">
                    <div class="ops-form rt-ops-decision__form">
                        <x-operations.field :label="$decision['note_label']" model="decisionNote" type="textarea" maxlength="1000" rows="3" :wide="true" data-decision-note />
                        <p class="rt-employee-form__hint ops-full">{{ $decision['note_hint'] }}</p>
                        @error('decision')
                            <p class="rt-ops-decision__error ops-full" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </x-operations.panel.group>
            </div>
            <x-operations.panel.footer>
                <x-slot:note>
                    <x-ui.buttons.button-basic type="button" size="sm" wire:click="openItemPage('{{ $decision['id'] }}')" wire:loading.attr="disabled" wire:target="openItemPage"><i class="far fa-external-link" aria-hidden="true"></i>Im Modul öffnen</x-ui.buttons.button-basic>
                </x-slot:note>
                <x-ui.buttons.button-basic type="button" wire:click="decide(false)" wire:loading.attr="disabled" wire:target="decide" data-decision-reject>{{ $decision['reject'] }}</x-ui.buttons.button-basic>
                <x-ui.buttons.button-basic type="button" mode="primary" wire:click="decide(true)" wire:loading.attr="disabled" wire:target="decide" data-decision-approve><i class="far fa-check" aria-hidden="true"></i>{{ $decision['approve'] }}</x-ui.buttons.button-basic>
            </x-operations.panel.footer>
        </div>
    @elseif($decisionOpen)
        <div class="rt-ops-panel__mode" data-panel-mode="gone" wire:key="attention-decision-gone">
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            <x-operations.panel.header eyebrow="Arbeitsliste" title="Eintrag bereits bearbeitet" icon="fa-check-circle" />
            <div class="rt-ops-panel__body"><p class="rt-ops-panel__text">Dieser Eintrag ist nicht mehr offen. Die Arbeitsliste zeigt den aktuellen Stand.</p></div>
            <x-operations.panel.footer><x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic></x-operations.panel.footer>
        </div>
    @endif
</x-operations.panel>
