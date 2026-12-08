{{--
    Admin Dev Tools → UI Bibliothek. Das ganze Werkzeug besteht aus dieser Ansicht und
    App\Livewire\Admin\UiLibrary (Inventar; liest resources/views, rendert nichts).
    Zusammengehörende Bausteine bilden eine Familie; jede Familie zeigt oben ihre Live-Vorschau
    (echte Bausteine mit erfundenen Beispieldaten, je Familie ein @case weiter unten; die Schlüssel
    stehen in UiLibrary::PREVIEWS) und darunter ihre Bausteine. Die Stile stehen am Ende dieser Datei.
--}}
@php
    $bausteineJeFamilie = collect($components)->groupBy('family');
    $familienJeBereich = collect($families)->groupBy('section');
    $mitVorschau = collect($families)->whereIn('key', \App\Livewire\Admin\UiLibrary::PREVIEWS)->count();
@endphp
<x-ui.page
    title="UI Bibliothek"
    eyebrow="Admin Dev Tools"
    :description="$totals['components'].' Blade-Bausteine in '.$totals['families'].' Familien – zusammengehörende Bausteine stehen beieinander, mit Live-Vorschau, Eigenschaften und Verwendung.'"
    :auto-intro="false"
    :welcome-intro="false"
>
    <div
        class="rt-uilib"
        data-ui-library
        x-data="{
            q: '',
            section: 'alle',
            unusedOnly: false,
            previewOnly: false,
            copied: null,
            visible: 0,
            perFamily: {},
            opened: {},
            filtering() {
                return this.q.trim() !== '' || this.unusedOnly;
            },
            matches(tag, uses) {
                const q = this.q.trim().toLowerCase();
                return (! this.unusedOnly || uses === 0) && (q === '' || tag.includes(q));
            },
            familyVisible(key, section, preview, label) {
                if (this.section !== 'alle' && this.section !== section) return false;
                if (this.previewOnly && ! preview) return false;
                return (this.perFamily[key] ?? 0) > 0;
            },
            listOpen(key) {
                return this.filtering() || this.opened[key] === true;
            },
            count() {
                const perFamily = {};
                let visible = 0;
                this.$root.querySelectorAll('[data-ui-library-item]').forEach((item) => {
                    if (! this.matches(item.dataset.tag, Number(item.dataset.uses))) return;
                    perFamily[item.dataset.family] = (perFamily[item.dataset.family] ?? 0) + 1;
                });
                this.perFamily = perFamily;
                this.$nextTick(() => {
                    this.$root.querySelectorAll('[data-ui-library-family]').forEach((family) => {
                        if (this.familyVisible(family.dataset.family, family.dataset.section, family.dataset.preview === 'true')) visible += perFamily[family.dataset.family] ?? 0;
                    });
                    this.visible = visible;
                });
            },
            copy(tag) {
                navigator.clipboard?.writeText('<' + tag + ' />');
                this.copied = tag;
                setTimeout(() => { if (this.copied === tag) this.copied = null; }, 1500);
            },
        }"
        x-init="count(); $watch('q', () => count()); $watch('section', () => count()); $watch('unusedOnly', () => count()); $watch('previewOnly', () => count())"
    >
        <div class="rt-uilib__stats">
            <x-ui.dashboard.stat variant="row" label="Bausteine" :value="$totals['components']" tone="neutral"><i class="far fa-cubes"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Familien" :value="$totals['families']" tone="neutral"><i class="far fa-layer-group"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Verwendungen" :value="number_format($totals['uses'], 0, ',', '.')" tone="success"><i class="far fa-code"></i></x-ui.dashboard.stat>
            <x-ui.dashboard.stat variant="row" label="Ohne Verwendung" :value="$totals['unused']" tone="warning"><i class="far fa-unlink"></i></x-ui.dashboard.stat>
        </div>

        <div class="rt-uilib__filters">
            <x-ui.forms.input type="search" autocomplete="off" aria-label="Baustein suchen" placeholder="Baustein suchen, z. B. button oder tables.cell" x-model="q" data-ui-library-search />
            <button type="button" class="rt-uilib__chip" :aria-pressed="previewOnly ? 'true' : 'false'" x-on:click="previewOnly = ! previewOnly">Nur mit Live-Vorschau <small>{{ $mitVorschau }}</small></button>
            <button type="button" class="rt-uilib__chip" :aria-pressed="unusedOnly ? 'true' : 'false'" x-on:click="unusedOnly = ! unusedOnly">Nur ohne Verwendung <small>{{ $totals['unused'] }}</small></button>
        </div>
        <div class="rt-uilib__filters" role="group" aria-label="Nach Bereich filtern">
            <button type="button" class="rt-uilib__chip" :aria-pressed="section === 'alle' ? 'true' : 'false'" x-on:click="section = 'alle'">Alle <small>{{ $totals['components'] }}</small></button>
            @foreach($sections as $bereich)
                <button type="button" class="rt-uilib__chip" :aria-pressed="section === @js($bereich['key']) ? 'true' : 'false'" x-on:click="section = @js($bereich['key'])">{{ $bereich['label'] }} <small>{{ $bereich['count'] }}</small></button>
            @endforeach
        </div>
        <p class="rt-uilib__note" role="status" aria-live="polite"><span x-text="visible">{{ $totals['components'] }}</span> von {{ $totals['components'] }} Bausteinen angezeigt. Die Vorschauen sind die echten Bausteine der App mit erfundenen Beispieldaten; nichts wird gespeichert. Gezählt werden Aufrufe als Tag und über den Ansichtsnamen.</p>

        @foreach($sections as $bereich)
            <section class="rt-uilib__section" x-show="section === 'alle' || section === @js($bereich['key'])" aria-labelledby="rt-uilib-bereich-{{ $bereich['key'] }}">
                <x-ui.section-header variant="minimal" :id="'rt-uilib-bereich-'.$bereich['key']" :title="$bereich['label']" :description="$bereich['families'].' '.($bereich['families'] === 1 ? 'Familie' : 'Familien').' · '.$bereich['count'].' Bausteine'" />

                @foreach($familienJeBereich[$bereich['key']] ?? [] as $familie)
                    @php
                        $hatVorschau = in_array($familie['key'], \App\Livewire\Admin\UiLibrary::PREVIEWS, true);
                        $mitglieder = $bausteineJeFamilie[$familie['key']] ?? collect();
                    @endphp
                    <article
                        class="rt-uilib__family"
                        data-ui-library-family
                        data-family="{{ $familie['key'] }}"
                        data-section="{{ $familie['section'] }}"
                        data-preview="{{ $hatVorschau ? 'true' : 'false' }}"
                        wire:key="uilib-familie-{{ $familie['key'] }}"
                        x-show="familyVisible(@js($familie['key']), @js($familie['section']), {{ $hatVorschau ? 'true' : 'false' }})"
                    >
                        <header class="rt-uilib__family-head">
                            <div>
                                <h3 class="rt-uilib__family-title">{{ $familie['label'] }}</h3>
                                <p class="rt-uilib__note">{{ $familie['description'] }}</p>
                            </div>
                            <p class="rt-uilib__family-meta">
                                <span>{{ $mitglieder->count() }} {{ $mitglieder->count() === 1 ? 'Baustein' : 'Bausteine' }}</span>
                                <span>{{ number_format($familie['uses'], 0, ',', '.') }}× verwendet</span>
                                @if($familie['unused'] > 0)<span data-unused="true">{{ $familie['unused'] }} ohne Verwendung</span>@endif
                            </p>
                        </header>

                        @if($hatVorschau)
                            <div class="rt-uilib__preview" data-ui-library-preview aria-label="Live-Vorschau {{ $familie['label'] }}">
                                <p class="rt-uilib__preview-label"><i class="far fa-eye" aria-hidden="true"></i> Live-Vorschau</p>
                            @switch($familie['key'])
                                @case('aktionen')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.buttons.button-basic</code> mode: primary, secondary, danger, link · size: sm, md, lg</p>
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
                                            <x-ui.buttons.button-basic mode="primary" disabled>Gesperrt</x-ui.buttons.button-basic>
                                            <x-ui.buttons.button-basic mode="secondary" disabled><x-ui.loading.spinner /> Wird gespeichert …</x-ui.buttons.button-basic>
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.buttons.multi-toggle</code> Umschalter mit Symbolen · show-labels · Zähler über <code>count</code></p>
                                        <div class="rt-uilib__row rt-uilib__row--scroll">
                                            <x-ui.buttons.multi-toggle
                                                label="Ansicht wählen"
                                                action="setDemoView"
                                                :value="$demoView"
                                                :show-labels="true"
                                                :options="[
                                                    ['value' => 'liste', 'label' => 'Liste', 'icon' => 'fa-list'],
                                                    ['value' => 'kalender', 'label' => 'Kalender', 'icon' => 'fa-calendar-alt', 'count' => 3, 'countLabel' => 'offen'],
                                                    ['value' => 'karte', 'label' => 'Karte', 'icon' => 'fa-map'],
                                                ]"
                                            />
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.buttons.backbutton</code> Zurück-Knopf der Seitenköpfe</p>
                                        <div class="rt-uilib__row">
                                            <x-ui.buttons.backbutton href="#" label="Zurück zur Übersicht" />
                                        </div>
                                    </div>
                                    @break
                                @case('status')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.badge</code> Neutrale Kennzeichnung · color, size, icon</p>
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
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-operations.status</code> Fachlicher Zustand · value, label, tone, icon</p>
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
                                    @break
                                @case('formular')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.forms.input</code> · <code>select</code> · <code>number-input</code> · <code>textarea</code></p>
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
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.forms.checkbox</code> · <code>toggle-button</code> · <code>search</code></p>
                                        <div class="rt-uilib__fields">
                                            <div class="rt-uilib__demo">
                                                <x-ui.forms.checkbox id="rt-uilib-bremsprobe" label="Bremsprobe durchführen" checked />
                                                <x-ui.forms.checkbox id="rt-uilib-wagenpruefung" label="Wagentechnische Untersuchung" />
                                            </div>
                                            <div class="rt-uilib__demo">
                                                <x-ui.forms.toggle-button id="rt-uilib-benachrichtigen" label="Kunden bei Änderung informieren" :checked="true" />
                                                <x-ui.forms.toggle-button id="rt-uilib-nacht" label="Nachtzuschlag berechnen" size="sm" />
                                            </div>
                                            <x-ui.forms.search context="native" id="rt-uilib-suche" class="rt-ui-control" placeholder="Name oder Kundennummer" />
                                        </div>
                                    </div>
                                    @break
                                @case('rueckmeldung')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.feedback.alert</code> type: info, success, warning, danger · inline</p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.feedback.alert type="info" title="Neue Schichtvorlage" :dismissible="false">Ab KW 50 gilt die Vorlage „Nordhafen Winter“.</x-ui.feedback.alert>
                                            <x-ui.feedback.alert type="success" title="Leistung beauftragt" :dismissible="false">Das Angebot wurde angenommen.</x-ui.feedback.alert>
                                            <x-ui.feedback.alert type="warning" title="Schicht nicht besetzt" :dismissible="false">Für Mittwoch fehlt ein Triebfahrzeugführer.</x-ui.feedback.alert>
                                            <x-ui.feedback.alert type="danger" title="Tauglichkeit abgelaufen" :dismissible="false">Die Untersuchung ist seit dem 30.11. abgelaufen.</x-ui.feedback.alert>
                                        </div>
                                        <x-ui.feedback.alert type="success" inline :dismissible="false">Inline: Änderungen gespeichert.</x-ui.feedback.alert>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.empty-state</code> variant: default, inline · Slot action</p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.empty-state icon="far fa-inbox" title="Noch keine Leistungen" description="Lege die erste Leistung an, um Schichten planen zu können.">
                                                <x-slot:action>
                                                    <x-ui.buttons.button-basic mode="primary"><i class="far fa-plus" aria-hidden="true"></i> Leistung anlegen</x-ui.buttons.button-basic>
                                                </x-slot:action>
                                            </x-ui.empty-state>
                                            <x-ui.empty-state variant="inline" icon="far fa-search" title="Keine Treffer" description="Für „Wagenmeister“ in KW 50 gibt es keine Schichten." />
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.loading.skeleton</code> variant: list, table · <code>x-ui.loading.spinner</code></p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.loading.skeleton variant="list" :rows="3" />
                                            <x-ui.loading.skeleton variant="table" :rows="2" />
                                        </div>
                                        <div class="rt-uilib__row"><x-ui.loading.spinner label="Schichtplan wird geladen …" /></div>
                                    </div>
                                    @break
                                @case('dialoge')
                                    {{-- Beide Dialoge liegen einmal im Seitenrahmen; die Knöpfe schicken nur das Ereignis. --}}
                                    <div class="rt-uilib__sample" x-data="{ answer: '' }">
                                        <p class="rt-uilib__sample-title"><code>x-ui.confirmation-dialog</code> Ereignis rt-confirm · variant: default, destructive</p>
                                        <div class="rt-uilib__row">
                                            <x-ui.buttons.button-basic mode="secondary" x-on:click="$dispatch('rt-confirm', { title: 'Schicht veröffentlichen?', message: 'Die eingeplanten Personen werden benachrichtigt.', confirmLabel: 'Veröffentlichen', action: () => { answer = 'Bestätigt (Beispiel, nichts gespeichert).' }, cancel: () => { answer = 'Abgebrochen.' } })">Bestätigung öffnen</x-ui.buttons.button-basic>
                                            <x-ui.buttons.button-basic mode="danger" x-on:click="$dispatch('rt-confirm', { title: 'Leistung löschen?', message: 'Rangierdienst Nordhafen wird entfernt.', variant: 'destructive', confirmLabel: 'Löschen', action: () => { answer = 'Löschen bestätigt (Beispiel, nichts gelöscht).' }, cancel: () => { answer = 'Abgebrochen.' } })">Löschbestätigung öffnen</x-ui.buttons.button-basic>
                                            <span class="rt-uilib__note" x-text="answer" role="status"></span>
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.info-modal</code> Ereignis rt-info:open · title, summary, points</p>
                                        <div class="rt-uilib__row">
                                            <x-ui.buttons.button-basic mode="secondary" x-on:click="$dispatch('rt-info:open', { title: 'Schichtplan', summary: 'Hier planst du Schichten je Leistung und Woche.', points: ['Offene Einsatzplätze sind gelb markiert.', 'Ein Klick auf eine Schicht öffnet das Seitenpanel.'], intro: false })"><i class="far fa-info-circle" aria-hidden="true"></i> Infofenster öffnen</x-ui.buttons.button-basic>
                                        </div>
                                    </div>
                                    @break
                                @case('menues')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.dropdown.anchor-dropdown</code> · <code>action-trigger</code> · <code>dropdown-link</code> tone: default, danger</p>
                                        <div class="rt-uilib__row">
                                            <x-ui.dropdown.anchor-dropdown align="left" width="56">
                                                <x-slot:trigger>
                                                    <x-ui.dropdown.action-trigger label="Aktionen" />
                                                </x-slot:trigger>
                                                <x-slot:content>
                                                    <x-ui.dropdown.dropdown-link><i class="far fa-eye" aria-hidden="true"></i>Details öffnen</x-ui.dropdown.dropdown-link>
                                                    <x-ui.dropdown.dropdown-link><i class="far fa-pen" aria-hidden="true"></i>Bearbeiten</x-ui.dropdown.dropdown-link>
                                                    <x-ui.dropdown.dropdown-link tone="danger"><i class="far fa-trash" aria-hidden="true"></i>Löschen</x-ui.dropdown.dropdown-link>
                                                </x-slot:content>
                                            </x-ui.dropdown.anchor-dropdown>
                                            <x-ui.dropdown.anchor-dropdown align="left" width="56">
                                                <x-slot:trigger>
                                                    <x-ui.dropdown.action-trigger orientation="vertical" aria-label="Aktionen für Rangierdienst Nordhafen" />
                                                </x-slot:trigger>
                                                <x-slot:content>
                                                    <x-ui.dropdown.dropdown-link><i class="far fa-copy" aria-hidden="true"></i>Duplizieren</x-ui.dropdown.dropdown-link>
                                                    <x-ui.dropdown.dropdown-link><i class="far fa-file-export" aria-hidden="true"></i>Exportieren</x-ui.dropdown.dropdown-link>
                                                </x-slot:content>
                                            </x-ui.dropdown.anchor-dropdown>
                                            <span class="rt-uilib__note">Die Einträge lösen hier nichts aus.</span>
                                        </div>
                                    </div>
                                    @break
                                @case('seite')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.section-header</code> variant: default, minimal (ops nur auf Betriebsseiten) · Slot actions</p>
                                        <div class="rt-uilib__demo">
                                            <x-ui.section-header variant="default" eyebrow="Disposition" title="Offene Anfragen" description="variant default, mit eyebrow" />
                                            <x-ui.section-header variant="minimal" title="Zuletzt bearbeitet" description="variant minimal, mit Slot actions">
                                                <x-slot:actions>
                                                    <x-ui.buttons.button-basic mode="secondary" size="sm">Alle ansehen</x-ui.buttons.button-basic>
                                                </x-slot:actions>
                                            </x-ui.section-header>
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.surface.card</code> variant: default, muted · Slots header, actions</p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.surface.card title="Rangierdienst Nordhafen" description="variant default">
                                                <p class="rt-uilib__note">Inhalt der Karte.</p>
                                            </x-ui.surface.card>
                                            <x-ui.surface.card variant="muted" title="Nebeninformation" description="variant muted">
                                                <p class="rt-uilib__note">Zurückgenommene Fläche.</p>
                                            </x-ui.surface.card>
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.accordion.tabs</code> · <code>x-ui.accordion.tab-panel</code> Reiter mit Inhaltsbahn</p>
                                        <x-ui.accordion.tabs
                                            :tabs="['uilib-angaben' => ['label' => 'Angaben', 'icon' => 'far fa-info-circle'], 'uilib-schichten' => ['label' => 'Schichten', 'icon' => 'far fa-calendar-alt'], 'uilib-verlauf' => ['label' => 'Verlauf', 'icon' => 'far fa-history']]"
                                            default="uilib-angaben"
                                            :persist="false"
                                            aria-label="Beispielreiter"
                                            content-class="mt-3"
                                            data-anim="none"
                                        >
                                            <x-ui.accordion.tab-panel for="uilib-angaben" :order="0" content-class=""><p class="rt-uilib__note">Inhalt „Angaben“: Kunde, Ort und Zeitraum der Leistung.</p></x-ui.accordion.tab-panel>
                                            <x-ui.accordion.tab-panel for="uilib-schichten" :order="1" content-class=""><p class="rt-uilib__note">Inhalt „Schichten“: 5 Schichten in KW 50.</p></x-ui.accordion.tab-panel>
                                            <x-ui.accordion.tab-panel for="uilib-verlauf" :order="2" content-class=""><p class="rt-uilib__note">Inhalt „Verlauf“: zuletzt geändert am 07.12.</p></x-ui.accordion.tab-panel>
                                        </x-ui.accordion.tabs>
                                    </div>
                                    @break
                                @case('kennzahlen')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.dashboard.stat</code> variant: card, row, minimal · tone: neutral, brand, success, warning, danger</p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.dashboard.stat label="Offene Anfragen" value="12" icon="inbox" tone="brand" />
                                            <x-ui.dashboard.stat variant="row" label="Personal im Dienst" value="27" tone="neutral"><i class="far fa-user-hard-hat"></i></x-ui.dashboard.stat>
                                            <x-ui.dashboard.stat variant="minimal" label="Bestätigt" value="31" tone="success" />
                                            <x-ui.dashboard.stat variant="minimal" label="Antwort offen" value="7" tone="warning" />
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-ui.dashboard.focus-card</code> · <code>x-ui.dashboard.trend-chart</code> type: line, bar</p>
                                        <div class="rt-uilib__fields">
                                            <x-ui.dashboard.focus-card title="Aufträge" description="3 Leistungen warten auf Besetzung." metric="18" metric-label="laufende Aufträge" icon="briefcase" tone="brand" badge="Heute" href="#" :navigate="false" action-label="Aufträge öffnen" />
                                            <x-ui.dashboard.trend-chart id="rt-uilib-chart-schichten" title="Schichten je Tag" description="KW 50" :labels="['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']" :values="[8, 11, 9, 14, 12, 5, 3]" type="bar" tone="brand" icon="bar-chart-2" summary="62" summary-label="Schichten" />
                                            <x-ui.dashboard.trend-chart id="rt-uilib-chart-stunden" title="Geleistete Stunden" description="Letzte 7 Tage" :labels="['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']" :values="[62, 71, 68, 90, 84, 40, 22]" type="line" tone="success" icon="trending-up" summary="437" summary-label="Stunden" />
                                        </div>
                                    </div>
                                    @break
                                @case('tabelle')
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-tables.filter-chip</code> label, value, removable</p>
                                        <div class="rt-uilib__row">
                                            <x-tables.filter-chip label="Status" value="Offen" />
                                            <x-tables.filter-chip label="Ort" value="Nordhafen" />
                                            <x-tables.filter-chip label="Nur eigene" :removable="false" />
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-tables.html-table</code> Slot head · <code>x-tables.row-actions</code> Zeilenmenü</p>
                                        <x-tables.html-table label="Beispieltabelle Leistungen">
                                            <x-slot:head>
                                                <tr><th scope="col">Leistung</th><th scope="col">Ort</th><th scope="col">Status</th><th scope="col" class="text-right">Schichten</th><th scope="col"><span class="sr-only">Aktionen</span></th></tr>
                                            </x-slot:head>
                                            @foreach([['Rangierdienst Nordhafen', 'Nordhafen', 'confirmed', 14], ['Wagenprüfung Südbahnhof', 'Südbahnhof', 'open', 6], ['Lotsendienst Werk 2', 'Werk 2', 'draft', 3]] as [$leistung, $ort, $zustand, $schichten])
                                                <tr>
                                                    <th scope="row" class="font-medium">{{ $leistung }}</th>
                                                    <td>{{ $ort }}</td>
                                                    <td><x-operations.status :value="$zustand" /></td>
                                                    <td class="text-right tabular-nums">{{ $schichten }}</td>
                                                    <td class="text-right">
                                                        <x-tables.row-actions :label="'Aktionen für '.$leistung">
                                                            <x-ui.dropdown.dropdown-link><i class="far fa-eye" aria-hidden="true"></i>Details öffnen</x-ui.dropdown.dropdown-link>
                                                            <x-ui.dropdown.dropdown-link><i class="far fa-pen" aria-hidden="true"></i>Bearbeiten</x-ui.dropdown.dropdown-link>
                                                        </x-tables.row-actions>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </x-tables.html-table>
                                        <p class="rt-uilib__note"><code>x-tables.table</code>, Werkzeugleiste, Suche und Sammelaktionen hängen an einer Livewire-Tabelle mit echten Daten und werden deshalb nicht live gezeigt.</p>
                                    </div>
                                    @break
                                @case('leistungen')
                                    @php
                                        // Erfundene Beispielpersonen und -firmen; nichts davon wird gespeichert.
                                        $beispielPersonen = collect(['Mara Lindqvist', 'Jonas Petersen', 'Selin Aksoy'])->map(fn (string $name) => new \App\Models\User(['name' => $name]));
                                        $beispielFirmen = [
                                            (object) ['company_name' => 'Hafenbahn Nord GmbH', 'company_initials' => 'HN'],
                                            (object) ['company_name' => 'Werkslogistik Süd AG', 'company_initials' => 'WS'],
                                        ];
                                    @endphp
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-operations.staffing-avatar</code> variant: person, open</p>
                                        <div class="rt-uilib__row">
                                            @foreach($beispielPersonen as $person)
                                                <x-operations.staffing-avatar :user="$person" title="{{ $person->name }}" />
                                            @endforeach
                                            <x-operations.staffing-avatar variant="open" title="Offener Einsatzplatz" />
                                        </div>
                                    </div>
                                    <div class="rt-uilib__sample">
                                        <p class="rt-uilib__sample-title"><code>x-operations.company-avatar</code> size · initials-only</p>
                                        <div class="rt-uilib__row">
                                            @foreach($beispielFirmen as $firma)
                                                <x-operations.company-avatar :customer="$firma" :initials-only="true" :size="32" />
                                                <x-operations.company-avatar :customer="$firma" :initials-only="true" :size="48" />
                                            @endforeach
                                        </div>
                                        <p class="rt-uilib__note">Leistungstabelle und Vorschauen brauchen echte Leistungen und werden deshalb nicht live gezeigt.</p>
                                    </div>
                                    @break
                                @case('erfassung')
                                    <div class="rt-uilib__sample rt-uilib__sample--formsteps" x-data="{ step: 1, clientValidation: '', select(index) { this.step = index } }">
                                        <p class="rt-uilib__sample-title"><code>x-operations.form-steps</code> labels · Schritte sind anklickbar</p>
                                        <x-operations.form-steps :labels="['Tätigkeit', 'Zeitraum', 'Prüfen']" />
                                        <div class="rt-uilib__row">
                                            <x-ui.buttons.button-basic mode="secondary" size="sm" x-on:click="step = Math.max(0, step - 1)">Zurück</x-ui.buttons.button-basic>
                                            <x-ui.buttons.button-basic mode="primary" size="sm" x-on:click="step = Math.min(2, step + 1)">Weiter</x-ui.buttons.button-basic>
                                        </div>
                                    </div>
                                    @break
                            @endswitch
                            </div>
                        @else
                            <p class="rt-uilib__preview rt-uilib__preview--none"><i class="far fa-eye-slash" aria-hidden="true"></i> Keine Live-Vorschau: Diese Bausteine brauchen echte Daten oder einen Livewire-Zusammenhang.</p>
                        @endif

                        <div class="rt-uilib__members">
                            <button type="button" class="rt-uilib__members-toggle" x-on:click="opened[@js($familie['key'])] = ! opened[@js($familie['key'])]" :aria-expanded="listOpen(@js($familie['key'])) ? 'true' : 'false'" aria-controls="rt-uilib-liste-{{ $familie['key'] }}" :disabled="filtering()">
                                <i class="far" :class="listOpen(@js($familie['key'])) ? 'fa-chevron-down' : 'fa-chevron-right'" aria-hidden="true"></i>
                                Eigenschaften, Slots und Fundstellen
                            </button>
                            <ul class="rt-uilib__tags" x-show="! listOpen(@js($familie['key']))">
                                @foreach($mitglieder as $baustein)
                                    <li data-unused="{{ $baustein['uses'] === 0 ? 'true' : 'false' }}"><code>{{ Str::after($baustein['tag'], 'x-') }}</code> <small>{{ $baustein['uses'] }}×</small></li>
                                @endforeach
                            </ul>
                            <div class="rt-uilib__list" id="rt-uilib-liste-{{ $familie['key'] }}" x-show="listOpen(@js($familie['key']))" x-cloak>
                                @foreach($mitglieder as $baustein)
                                    <div
                                        class="rt-uilib__item"
                                        data-ui-library-item
                                        data-tag="{{ $baustein['tag'] }}"
                                        data-family="{{ $baustein['family'] }}"
                                        data-uses="{{ $baustein['uses'] }}"
                                        wire:key="uilib-{{ $baustein['tag'] }}"
                                        x-show="matches(@js($baustein['tag']), {{ $baustein['uses'] }})"
                                    >
                                        <div class="rt-uilib__item-head">
                                            <span class="rt-uilib__tag">&lt;{{ $baustein['tag'] }}&gt;</span>
                                            <button type="button" class="rt-uilib__copy" x-on:click="copy(@js($baustein['tag']))" aria-label="Tag {{ $baustein['tag'] }} kopieren" title="Tag kopieren">
                                                <i class="far" :class="copied === @js($baustein['tag']) ? 'fa-check' : 'fa-copy'" aria-hidden="true"></i>
                                            </button>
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
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </article>
                @endforeach
            </section>
        @endforeach

        <div x-show="visible === 0" x-cloak>
            <x-ui.empty-state variant="inline" icon="far fa-search" title="Keine Bausteine gefunden" description="Suchbegriff oder Filter anpassen." />
        </div>

        {{-- Stile nur für diese Seite; bewusst hier statt in resources/css, damit das Werkzeug aus zwei Dateien besteht. --}}
        <style data-ui-library-style>
            .rt-uilib {
                display: grid;
                gap: 1.5rem;
                min-width: 0;
            }

            .rt-uilib__stats {
                display: grid;
                gap: 0.75rem;
                grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
            }

            .rt-uilib__tabs {
                display: inline-flex;
                gap: 0.25rem;
                padding: 0.25rem;
                border: 1px solid var(--rt-color-line);
                border-radius: 0.75rem;
                background: var(--rt-color-surface-muted);
                justify-self: start;
                max-width: 100%;
            }

            .rt-uilib__tab {
                min-height: 2.25rem;
                padding: 0 0.875rem;
                border: 0;
                border-radius: 0.5rem;
                background: transparent;
                color: var(--rt-color-muted);
                font-size: 0.8125rem;
                font-weight: 600;
                cursor: pointer;
                white-space: nowrap;
            }

            .rt-uilib__tab[aria-selected="true"] {
                background: var(--rt-color-surface);
                color: var(--rt-color-text);
                box-shadow: 0 1px 2px rgb(15 23 42 / 0.12);
            }

            .rt-uilib__tab:focus-visible,
            .rt-uilib__copy:focus-visible {
                outline: 2px solid var(--rt-color-accent);
                outline-offset: 2px;
            }

            .rt-uilib__panel {
                display: grid;
                gap: 1.5rem;
                min-width: 0;
            }

            .rt-uilib__grid {
                display: grid;
                gap: 1rem;
                grid-template-columns: repeat(auto-fit, minmax(min(100%, 26rem), 1fr));
                align-items: start;
            }

            .rt-uilib__demo {
                display: grid;
                gap: 0.75rem;
                min-width: 0;
            }

            .rt-uilib__row {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 0.5rem;
            }

            /* Breite Bausteine (Umschalter mit Beschriftung) scrollen auf dem Telefon in ihrer Zeile. */
            .rt-uilib__row--scroll {
                flex-wrap: nowrap;
                max-width: 100%;
                overflow-x: auto;
                padding-block: 0.25rem;
            }

            .rt-uilib__fields {
                display: grid;
                gap: 0.75rem;
                grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
            }

            .rt-uilib__field {
                display: grid;
                gap: 0.25rem;
                min-width: 0;
                font-size: 0.75rem;
                font-weight: 600;
                color: var(--rt-color-muted);
            }

            .rt-uilib__filters {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 0.5rem;
            }

            .rt-uilib__filters input[type="search"] {
                flex: 1 1 16rem;
                min-width: 0;
                max-width: 28rem;
            }

            .rt-uilib__chip {
                display: inline-flex;
                align-items: center;
                gap: 0.375rem;
                min-height: 2.25rem;
                padding: 0 0.75rem;
                border: 1px solid var(--rt-color-line);
                border-radius: 999px;
                background: var(--rt-color-surface);
                color: var(--rt-color-text);
                font-size: 0.75rem;
                font-weight: 600;
                cursor: pointer;
            }

            .rt-uilib__chip[aria-pressed="true"] {
                border-color: var(--rt-color-accent);
                background: var(--rt-color-accent-soft);
                color: var(--rt-color-accent);
            }

            .rt-uilib__chip small {
                font-weight: 500;
                color: var(--rt-color-muted);
            }

            .rt-uilib__list {
                display: grid;
                gap: 0.5rem;
            }

            .rt-uilib__section {
                display: grid;
                gap: 1rem;
                min-width: 0;
            }

            .rt-uilib__family {
                display: grid;
                gap: 0.875rem;
                padding: 1rem 1.125rem;
                border: 1px solid var(--rt-color-line);
                border-radius: 0.875rem;
                background: var(--rt-color-surface);
                min-width: 0;
            }

            .rt-uilib__family-head {
                display: flex;
                flex-wrap: wrap;
                align-items: flex-start;
                justify-content: space-between;
                gap: 0.5rem 1rem;
            }

            .rt-uilib__family-title {
                margin: 0;
                font-size: 1rem;
                font-weight: 650;
                color: var(--rt-color-text);
            }

            .rt-uilib__family-meta {
                display: flex;
                flex-wrap: wrap;
                gap: 0.25rem 0.75rem;
                margin: 0;
                font-size: 0.75rem;
                font-weight: 600;
                color: var(--rt-color-muted);
            }

            .rt-uilib__family-meta [data-unused="true"],
            .rt-uilib__tags [data-unused="true"] small {
                color: #b45309;
            }

            .rt-uilib__preview {
                display: grid;
                gap: 1rem;
                padding: 1rem;
                border: 1px dashed var(--rt-color-line);
                border-radius: 0.75rem;
                background: var(--rt-color-surface-muted);
                min-width: 0;
            }

            .rt-uilib__preview--none {
                margin: 0;
                display: block;
                font-size: 0.75rem;
                color: var(--rt-color-muted);
            }

            .rt-uilib__preview-label {
                margin: 0;
                font-size: 0.6875rem;
                font-weight: 700;
                letter-spacing: 0.06em;
                text-transform: uppercase;
                color: var(--rt-color-muted);
            }

            .rt-uilib__sample {
                display: grid;
                gap: 0.625rem;
                min-width: 0;
            }

            .rt-uilib__sample + .rt-uilib__sample {
                padding-top: 1rem;
                border-top: 1px solid var(--rt-color-line);
            }

            /* x-operations.form-steps bezieht seine Farben sonst aus dem Formulardialog. */
            .rt-uilib__sample--formsteps {
                --employee-form-muted: var(--rt-color-muted);
                --employee-form-line: var(--rt-color-line);
                --employee-form-accent: var(--rt-color-accent);
                --employee-form-soft: var(--rt-color-accent-soft);
            }

            .rt-uilib__sample-title {
                margin: 0;
                font-size: 0.75rem;
                color: var(--rt-color-muted);
            }

            .rt-uilib__sample-title code,
            .rt-uilib__tags code {
                font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
                font-size: 0.75rem;
                font-weight: 600;
                color: var(--rt-color-text);
            }

            .rt-uilib__members {
                display: grid;
                gap: 0.5rem;
                min-width: 0;
            }

            .rt-uilib__members-toggle {
                display: inline-flex;
                align-items: center;
                gap: 0.5rem;
                justify-self: start;
                min-height: 2rem;
                padding: 0 0.5rem;
                border: 0;
                border-radius: 0.5rem;
                background: transparent;
                color: var(--rt-color-text);
                font-size: 0.75rem;
                font-weight: 600;
                cursor: pointer;
            }

            .rt-uilib__members-toggle:hover {
                background: var(--rt-color-surface-muted);
            }

            .rt-uilib__members-toggle:focus-visible {
                outline: 2px solid var(--rt-color-accent);
                outline-offset: 2px;
            }

            .rt-uilib__tags {
                display: flex;
                flex-wrap: wrap;
                gap: 0.375rem;
                margin: 0;
                padding: 0;
                list-style: none;
            }

            .rt-uilib__tags li {
                display: inline-flex;
                align-items: baseline;
                gap: 0.375rem;
                padding: 0.1875rem 0.5rem;
                border: 1px solid var(--rt-color-line);
                border-radius: 0.5rem;
                overflow-wrap: anywhere;
            }

            .rt-uilib__tags small {
                font-size: 0.6875rem;
                color: var(--rt-color-muted);
            }

            .rt-uilib__family .rt-uilib__item {
                background: transparent;
            }

            html.dark .rt-uilib__family-meta [data-unused="true"],
            html.dark .rt-uilib__tags [data-unused="true"] small {
                color: #fbbf24;
            }

            .rt-uilib__item {
                display: grid;
                gap: 0.5rem;
                padding: 0.875rem 1rem;
                border: 1px solid var(--rt-color-line);
                border-radius: 0.75rem;
                background: var(--rt-color-surface);
                min-width: 0;
            }

            .rt-uilib__item-head {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 0.5rem 0.75rem;
            }

            .rt-uilib__tag {
                font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
                font-size: 0.875rem;
                font-weight: 600;
                color: var(--rt-color-text);
                overflow-wrap: anywhere;
            }

            .rt-uilib__copy {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 2rem;
                height: 2rem;
                border: 0;
                border-radius: 0.5rem;
                background: transparent;
                color: var(--rt-color-muted);
                cursor: pointer;
            }

            .rt-uilib__copy:hover {
                background: var(--rt-color-surface-muted);
                color: var(--rt-color-text);
            }

            .rt-uilib__uses {
                margin-inline-start: auto;
                font-size: 0.75rem;
                font-weight: 600;
                color: var(--rt-color-muted);
                white-space: nowrap;
            }

            .rt-uilib__uses[data-unused="true"] {
                color: #b45309;
            }

            .rt-uilib__meta {
                display: flex;
                flex-wrap: wrap;
                gap: 0.25rem 0.375rem;
                align-items: baseline;
                font-size: 0.75rem;
                color: var(--rt-color-muted);
            }

            .rt-uilib__meta dt {
                font-weight: 600;
                margin-inline-end: 0.125rem;
            }

            .rt-uilib__meta dd {
                margin: 0;
                overflow-wrap: anywhere;
            }

            .rt-uilib__meta code {
                padding: 0.0625rem 0.375rem;
                border-radius: 0.375rem;
                background: var(--rt-color-surface-muted);
                color: var(--rt-color-text);
                font-size: 0.6875rem;
            }

            .rt-uilib__files {
                margin: 0;
                padding: 0;
                list-style: none;
                font-size: 0.6875rem;
                color: var(--rt-color-muted);
                overflow-wrap: anywhere;
            }

            .rt-uilib__note {
                margin: 0;
                font-size: 0.75rem;
                color: var(--rt-color-muted);
            }

            html.dark .rt-uilib__uses[data-unused="true"] {
                color: #fbbf24;
            }
        </style>
    </div>
</x-ui.page>
