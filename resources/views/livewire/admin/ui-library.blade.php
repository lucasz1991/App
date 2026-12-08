{{--
    Admin Dev Tools → UI Bibliothek.
    Inventar: App\Support\Ui\ComponentLibrary (liest resources/views, rendert nichts).
    Live-Beispiele: handverlesene, zustandslose Bausteine mit erfundenen Beispieldaten.
--}}
<x-ui.page
    title="UI Bibliothek"
    eyebrow="Admin Dev Tools"
    :description="$totals['components'].' Blade-Bausteine in '.$totals['groups'].' Gruppen – mit Eigenschaften, Verwendung und Live-Beispielen.'"
    :auto-intro="false"
    :welcome-intro="false"
>
    <div
        class="rt-uilib"
        data-ui-library
        x-data="{
            tab: 'bausteine',
            q: '',
            group: 'alle',
            unusedOnly: false,
            copied: null,
            visible: 0,
            matches(tag, group, uses) {
                const q = this.q.trim().toLowerCase();
                return (this.group === 'alle' || this.group === group)
                    && (! this.unusedOnly || uses === 0)
                    && (q === '' || tag.includes(q));
            },
            count() {
                this.visible = [...this.$root.querySelectorAll('[data-ui-library-item]')].filter((item) => this.matches(item.dataset.tag, item.dataset.group, Number(item.dataset.uses))).length;
            },
            copy(tag) {
                navigator.clipboard?.writeText('<' + tag + ' />');
                this.copied = tag;
                setTimeout(() => { if (this.copied === tag) this.copied = null; }, 1500);
            },
        }"
        x-init="count(); $watch('q', () => count()); $watch('group', () => count()); $watch('unusedOnly', () => count())"
    >
        <div class="rt-uilib__stats">
            <x-ui.dashboard.stat variant="row" label="Bausteine" :value="$totals['components']" tone="neutral"><i class="far fa-cubes"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Gruppen" :value="$totals['groups']" tone="neutral"><i class="far fa-folder"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Verwendungen" :value="number_format($totals['uses'], 0, ',', '.')" tone="success"><i class="far fa-code"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Ohne Verwendung" :value="$totals['unused']" tone="warning"><i class="far fa-unlink"></i></x-ui.dashboard.stat>
        </div>

        <div class="rt-uilib__tabs" role="tablist" aria-label="Ansicht der UI Bibliothek">
            <button type="button" class="rt-uilib__tab" role="tab" id="rt-uilib-tab-bausteine" aria-controls="rt-uilib-panel-bausteine" :aria-selected="tab === 'bausteine' ? 'true' : 'false'" x-on:click="tab = 'bausteine'">Alle Bausteine</button>
            <button type="button" class="rt-uilib__tab" role="tab" id="rt-uilib-tab-beispiele" aria-controls="rt-uilib-panel-beispiele" :aria-selected="tab === 'beispiele' ? 'true' : 'false'" x-on:click="tab = 'beispiele'">Live-Beispiele</button>
        </div>

        {{-- Inventar --}}
        <section class="rt-uilib__panel" id="rt-uilib-panel-bausteine" role="tabpanel" aria-labelledby="rt-uilib-tab-bausteine" x-show="tab === 'bausteine'">
            <div class="rt-uilib__filters">
                <x-ui.forms.input type="search" autocomplete="off" aria-label="Baustein suchen" placeholder="Baustein suchen, z. B. button oder tables.cell" x-model="q" data-ui-library-search />
                <button type="button" class="rt-uilib__chip" :aria-pressed="unusedOnly ? 'true' : 'false'" x-on:click="unusedOnly = ! unusedOnly">Nur ohne Verwendung</button>
            </div>
            <div class="rt-uilib__filters" role="group" aria-label="Nach Gruppe filtern">
                <button type="button" class="rt-uilib__chip" :aria-pressed="group === 'alle' ? 'true' : 'false'" x-on:click="group = 'alle'">Alle <small>{{ $totals['components'] }}</small></button>
                @foreach($groups as $entry)
                    <button type="button" class="rt-uilib__chip" :aria-pressed="group === @js($entry['key']) ? 'true' : 'false'" x-on:click="group = @js($entry['key'])">{{ $entry['label'] }} <small>{{ $entry['count'] }}</small></button>
                @endforeach
            </div>
            <p class="rt-uilib__note" role="status" aria-live="polite"><span x-text="visible">{{ $totals['components'] }}</span> von {{ $totals['components'] }} Bausteinen angezeigt. Gezählt werden Aufrufe als Tag und über den Ansichtsnamen; frei zusammengesetzte Namen sind nicht erfassbar.</p>

            <div class="rt-uilib__list">
                @foreach($components as $baustein)
                    <article
                        class="rt-uilib__item"
                        data-ui-library-item
                        data-tag="{{ $baustein['tag'] }}"
                        data-group="{{ $baustein['group'] }}"
                        data-uses="{{ $baustein['uses'] }}"
                        wire:key="uilib-{{ $baustein['tag'] }}"
                        x-show="matches(@js($baustein['tag']), @js($baustein['group']), {{ $baustein['uses'] }})"
                    >
                        <div class="rt-uilib__item-head">
                            <span class="rt-uilib__tag">&lt;{{ $baustein['tag'] }}&gt;</span>
                            <button type="button" class="rt-uilib__copy" x-on:click="copy(@js($baustein['tag']))" aria-label="Tag {{ $baustein['tag'] }} kopieren" title="Tag kopieren">
                                <i class="far" :class="copied === @js($baustein['tag']) ? 'fa-check' : 'fa-copy'" aria-hidden="true"></i>
                            </button>
                            <x-ui.badge size="sm">{{ collect($groups)->firstWhere('key', $baustein['group'])['label'] ?? $baustein['group'] }}</x-ui.badge>
                            <span class="rt-uilib__uses" data-unused="{{ $baustein['uses'] === 0 ? 'true' : 'false' }}">
                                @if($baustein['uses'] === 0)
                                    keine Verwendung gefunden
                                @else
                                    {{ $baustein['uses'] }}× in {{ $baustein['fileCount'] }} {{ $baustein['fileCount'] === 1 ? 'Datei' : 'Dateien' }}
                                @endif
                            </span>
                        </div>
                        <dl class="rt-uilib__meta">
                            <dt>Eigenschaften:</dt>
                            <dd>
                                @forelse($baustein['props'] as $prop)
                                    <code>{{ $prop }}</code>
                                @empty
                                    keine
                                @endforelse
                            </dd>
                        </dl>
                        @if($baustein['slots'])
                            <dl class="rt-uilib__meta">
                                <dt>Slots:</dt>
                                <dd>@foreach($baustein['slots'] as $slotName)<code>{{ $slotName }}</code> @endforeach</dd>
                            </dl>
                        @endif
                        <dl class="rt-uilib__meta">
                            <dt>Datei:</dt>
                            <dd>{{ $baustein['path'] }} · {{ $baustein['lines'] }} Zeilen</dd>
                        </dl>
                        @if($baustein['files'])
                            <details>
                                <summary class="rt-uilib__note" style="cursor:pointer">Häufigste Fundstellen</summary>
                                <ul class="rt-uilib__files">
                                    @foreach($baustein['files'] as $file)
                                        <li>{{ $file }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </article>
                @endforeach
            </div>
            <div x-show="visible === 0" x-cloak>
                <x-ui.empty-state variant="inline" icon="far fa-search" title="Keine Bausteine gefunden" description="Suchbegriff oder Filter anpassen." />
            </div>
        </section>

        {{-- Live-Beispiele --}}
        <section class="rt-uilib__panel" id="rt-uilib-panel-beispiele" role="tabpanel" aria-labelledby="rt-uilib-tab-beispiele" x-show="tab === 'beispiele'" x-cloak>
            <p class="rt-uilib__note">Die Beispiele sind die echten Bausteine der App mit erfundenen Beispieldaten. Nichts wird gespeichert.</p>

            <x-ui.section-header variant="minimal" title="Aktionen" description="Ein Knopf-Baustein für alles." />
            <div class="rt-uilib__grid">
                <x-ui.surface.card title="x-ui.buttons.button-basic" description="mode: primary, secondary, danger, link · size: sm, md, lg">
                    <div class="rt-uilib__demo">
                        <div class="rt-uilib__row">
                            <x-ui.buttons.button-basic mode="primary"><i class="far fa-check" aria-hidden="true"></i> Speichern</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="secondary">Abbrechen</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="danger"><i class="far fa-trash" aria-hidden="true"></i> Löschen</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="link" href="#">Alle Leistungen</x-ui.buttons.button-basic>
                        </div>
                        <div class="rt-uilib__row">
                            <x-ui.buttons.button-basic mode="primary" size="sm">Klein (sm)</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="primary" size="md">Standard (md)</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="primary" size="lg">Groß (lg)</x-ui.buttons.button-basic>
                        </div>
                        <div class="rt-uilib__row">
                            <x-ui.buttons.button-basic mode="primary" disabled>Gesperrt</x-ui.buttons.button-basic>
                            <x-ui.buttons.button-basic mode="secondary" disabled><x-ui.loading.spinner /> Wird gespeichert …</x-ui.buttons.button-basic>
                        </div>
                    </div>
                </x-ui.surface.card>
            </div>

            <x-ui.section-header variant="minimal" title="Text & Status" description="Kennzeichnungen und fachliche Zustände." />
            <div class="rt-uilib__grid">
                <x-ui.surface.card title="x-ui.badge" description="Neutrale Kennzeichnung · color, size, icon">
                    <div class="rt-uilib__demo">
                        <div class="rt-uilib__row">
                            <x-ui.badge>Entwurf</x-ui.badge>
                            <x-ui.badge color="amber">Offen</x-ui.badge>
                            <x-ui.badge color="sky">Geplant</x-ui.badge>
                            <x-ui.badge color="cyan">Rangierdienst</x-ui.badge>
                            <x-ui.badge color="purple">Wagenmeister</x-ui.badge>
                            <x-ui.badge color="emerald">Besetzt</x-ui.badge>
                            <x-ui.badge color="red">Dringend</x-ui.badge>
                        </div>
                        <div class="rt-uilib__row">
                            <x-ui.badge size="sm">Entwurf</x-ui.badge>
                            <x-ui.badge size="sm" color="emerald" icon="fa-check">Besetzt</x-ui.badge>
                            <x-ui.badge size="sm" color="red" icon="fa-exclamation-triangle">Dringend</x-ui.badge>
                        </div>
                    </div>
                </x-ui.surface.card>

                <x-ui.surface.card title="x-operations.status" description="Fachlicher Zustand · value, label, tone, icon, size">
                    <div class="rt-uilib__demo">
                        <div class="rt-uilib__row">
                            <x-operations.status value="draft" />
                            <x-operations.status value="open" />
                            <x-operations.status value="pending" />
                            <x-operations.status value="confirmed" />
                            <x-operations.status value="approved" />
                            <x-operations.status value="cancelled" />
                        </div>
                        <div class="rt-uilib__row">
                            <x-operations.status value="confirmed" label="Schicht bestätigt" tone="green" icon="fa-check" />
                            <x-operations.status value="overdue" tone="red" icon="fa-clock" />
                        </div>
                    </div>
                </x-ui.surface.card>
            </div>

            <x-ui.section-header variant="minimal" title="Rückmeldungen" description="Hinweise, leere Zustände und Ladeanzeigen." />
            <div class="rt-uilib__grid">
                <x-ui.surface.card title="x-ui.feedback.alert" description="type: info, success, warning, danger · inline · dismissible">
                    <div class="rt-uilib__demo">
                        <x-ui.feedback.alert type="info" title="Neue Schichtvorlage" :dismissible="false">Ab KW 50 gilt die Vorlage „Nordhafen Winter“.</x-ui.feedback.alert>
                        <x-ui.feedback.alert type="success" title="Leistung beauftragt" :dismissible="false">Das Angebot wurde angenommen.</x-ui.feedback.alert>
                        <x-ui.feedback.alert type="warning" title="Schicht nicht besetzt" :dismissible="false">Für Mittwoch fehlt ein Triebfahrzeugführer.</x-ui.feedback.alert>
                        <x-ui.feedback.alert type="danger" title="Tauglichkeit abgelaufen" :dismissible="false">Die Untersuchung ist seit dem 30.11. abgelaufen.</x-ui.feedback.alert>
                        <x-ui.feedback.alert type="success" inline :dismissible="false">Inline: Änderungen gespeichert.</x-ui.feedback.alert>
                    </div>
                </x-ui.surface.card>

                <x-ui.surface.card title="x-ui.empty-state" description="variant: default, inline · Slot action">
                    <div class="rt-uilib__demo">
                        <x-ui.empty-state icon="far fa-inbox" title="Noch keine Leistungen" description="Lege die erste Leistung an, um Schichten planen zu können.">
                            <x-slot:action>
                                <x-ui.buttons.button-basic mode="primary"><i class="far fa-plus" aria-hidden="true"></i> Leistung anlegen</x-ui.buttons.button-basic>
                            </x-slot:action>
                        </x-ui.empty-state>
                        <x-ui.empty-state variant="inline" icon="far fa-search" title="Keine Treffer" description="Für „Wagenmeister“ in KW 50 gibt es keine Schichten." />
                    </div>
                </x-ui.surface.card>

                <x-ui.surface.card title="x-ui.loading.skeleton" description="variant: list, table, card · rows">
                    <div class="rt-uilib__demo">
                        <x-ui.loading.skeleton variant="list" :rows="3" />
                        <x-ui.loading.skeleton variant="table" :rows="2" />
                    </div>
                </x-ui.surface.card>
            </div>

            <x-ui.section-header variant="minimal" title="Formular" description="Eingaben aus x-ui.forms.*" />
            <div class="rt-uilib__grid">
                <x-ui.surface.card title="x-ui.forms.input · select · number-input · textarea" description="Textfelder und Auswahl.">
                    <div class="rt-uilib__fields">
                        <label class="rt-uilib__field" for="rt-uilib-name">input
                            <x-ui.forms.input id="rt-uilib-name" value="Rangierdienst Nordhafen" />
                        </label>
                        <label class="rt-uilib__field" for="rt-uilib-taetigkeit">select
                            <x-ui.forms.select id="rt-uilib-taetigkeit" placeholder="Bitte wählen">
                                <option value="tf" selected>Triebfahrzeugführer</option>
                                <option value="lrf">Lokrangierführer</option>
                                <option value="wm">Wagenmeister</option>
                            </x-ui.forms.select>
                        </label>
                        <label class="rt-uilib__field" for="rt-uilib-laenge">number-input
                            <x-ui.forms.number-input id="rt-uilib-laenge" value="540" unit="m" min="0" max="740" step="10" />
                        </label>
                        <label class="rt-uilib__field" for="rt-uilib-hinweis">textarea
                            <x-ui.forms.textarea id="rt-uilib-hinweis" rows="2">Zugang über Tor 3, Warnweste ist Pflicht.</x-ui.forms.textarea>
                        </label>
                    </div>
                </x-ui.surface.card>

                <x-ui.surface.card title="x-ui.forms.checkbox · toggle-button · search" description="Schalter und Suche.">
                    <div class="rt-uilib__demo">
                        <x-ui.forms.checkbox id="rt-uilib-bremsprobe" label="Bremsprobe durchführen" checked />
                        <x-ui.forms.checkbox id="rt-uilib-wagenpruefung" label="Wagentechnische Untersuchung" />
                        <x-ui.forms.toggle-button id="rt-uilib-benachrichtigen" label="Kunden bei Änderung informieren" :checked="true" />
                        <x-ui.forms.toggle-button id="rt-uilib-nacht" label="Nachtzuschlag berechnen" size="sm" />
                        <x-ui.forms.search context="native" id="rt-uilib-suche" class="rt-ui-control" placeholder="Name oder Kundennummer" />
                    </div>
                </x-ui.surface.card>
            </div>

            <x-ui.section-header variant="minimal" title="Flächen & Kennzahlen" description="Karten und Kacheln." />
            <div class="rt-uilib__grid">
                <x-ui.surface.card title="x-ui.surface.card" description="variant: default, muted, flush, ops · Slots header, actions">
                    <div class="rt-uilib__demo">
                        <x-ui.surface.card variant="muted" title='variant="muted"' description="Zurückgenommene Fläche für Nebeninhalte.">
                            <p class="rt-uilib__note">Inhalt der Karte.</p>
                        </x-ui.surface.card>
                    </div>
                </x-ui.surface.card>

                <x-ui.surface.card title="x-ui.dashboard.stat" description="variant: card, row, minimal · tone: neutral, brand, success, warning, danger">
                    <div class="rt-uilib__demo">
                        <x-ui.dashboard.stat label="Offene Anfragen" value="12" icon="inbox" tone="brand" />
                        <x-ui.dashboard.stat variant="row" label="Personal im Dienst" value="27" tone="neutral"><i class="far fa-user-hard-hat"></i></x-ui.dashboard.stat>
                        <x-ui.dashboard.stat variant="minimal" label="Bestätigt" value="31" tone="success" />
                        <x-ui.dashboard.stat variant="minimal" label="Antwort offen" value="7" tone="warning" />
                    </div>
                </x-ui.surface.card>
            </div>
        </section>
    </div>
</x-ui.page>
