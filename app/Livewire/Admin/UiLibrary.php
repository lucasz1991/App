<?php

namespace App\Livewire\Admin;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Admin Dev Tools → UI Bibliothek: Ueberblick ueber alle Blade-Bausteine der App,
 * nach Familien gruppiert und mit Live-Vorschau. Die Seite liest nur und speichert nichts.
 *
 * Das Werkzeug besteht bewusst nur aus dieser Klasse und der Ansicht
 * resources/views/livewire/admin/ui-library.blade.php (Vorschauen und Stile stehen dort).
 * Entfernen: beide Dateien loeschen, dazu die Route in routes/web.php, den Menuepunkt in
 * App\Support\Operations\ApplicationNavigation (samt Kopie im Navigations-Test) und
 * tests/Feature/UiLibraryTest.php.
 */
class UiLibrary extends Component
{
    /** Familien, fuer die die Ansicht eine Live-Vorschau enthaelt (@case im @switch der Ansicht). */
    public const PREVIEWS = ['aktionen', 'status', 'formular', 'rueckmeldung', 'dialoge', 'menues', 'seite', 'kennzahlen', 'tabelle', 'leistungen', 'erfassung'];

    /** Nur fuer die Live-Vorschau des Umschalters (x-ui.buttons.multi-toggle); wird nicht gespeichert. */
    public string $demoView = 'liste';

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    public function setDemoView(string $view): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $this->demoView = in_array($view, ['liste', 'kalender', 'karte'], true) ? $view : 'liste';
    }

    public function render()
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        return view('livewire.admin.ui-library', self::cached());
    }

    // ---------------------------------------------------------------------------------------
    // Inventar: liest nur Dateien unter resources/views und app/; rendert und veraendert nichts.
    // ---------------------------------------------------------------------------------------

    private const GROUP_LABELS = [
        'ui' => 'Allgemeine UI',
        'tables' => 'Tabellen',
        'operations' => 'Betrieb & Disposition',
        'chat' => 'Chat',
        'dashboard' => 'Dashboard',
        'admin' => 'Administration',
        'user' => 'Benutzer',
        'menu' => 'Menü',
        'email-templates' => 'E-Mail-Vorlagen',
        'outlook' => 'Outlook',
        'form' => 'Formular (alt)',
        'customer-portal' => 'Kundenportal',
        '' => 'Ohne Ordner',
    ];

    private const SECTION_LABELS = [
        'grundlagen' => 'Grundlagen',
        'tabellen' => 'Tabellen',
        'betrieb' => 'Betrieb & Disposition',
        'bereiche' => 'Weitere Bereiche',
    ];

    /**
     * Familien zusammengehoerender Bausteine. Reihenfolge = Anzeige; je Baustein gilt der erste Treffer.
     * Muster wie Str::is ('*' als Platzhalter). Tabellenzeilen und uebrige Ordner werden unten ergaenzt.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: list<string>}>
     */
    private const FAMILIES = [
        ['aktionen', 'Knöpfe & Aktionen', 'grundlagen', 'Auslöser für Aktionen und Umschalter.', ['x-ui.buttons.*', 'x-operations.create-action']],
        ['status', 'Kennzeichnung & Status', 'grundlagen', 'Neutrale Kennzeichnungen und fachliche Zustände.', ['x-ui.badge', 'x-operations.status', 'x-operations.clock-indicator', 'x-ui.autosave-status']],
        ['formular', 'Formularfelder', 'grundlagen', 'Eingaben, Auswahl, Schalter und Fehlermeldungen.', ['x-ui.forms.*', 'x-ui.inline-edit-field', 'x-operations.field', 'x-operations.activity-field', 'x-input-error', 'x-validation-errors', 'x-form.*', 'x-form-section', 'x-action-section']],
        ['rueckmeldung', 'Rückmeldungen & Ladeanzeigen', 'grundlagen', 'Hinweise, leere Zustände und Ladeanzeigen.', ['x-ui.feedback.*', 'x-ui.empty-state', 'x-ui.loading.*', 'x-ui.lazy-placeholder', 'x-action-message', 'x-operations.feedback']],
        ['dialoge', 'Dialoge & Fenster', 'grundlagen', 'Modale Dialoge, Bestätigungen und schwebende Fenster.', ['x-modal', 'x-dialog-modal', 'x-confirms-password', 'x-ui.confirmation-dialog', 'x-ui.fullscreen-modal', 'x-ui.info-modal', 'x-operations.modal', 'x-ui.floating.*']],
        ['menues', 'Menüs & Navigation', 'grundlagen', 'Aufklappmenüs, Menüeinträge und Bereichsumschalter.', ['x-ui.dropdown.*', 'x-dropdown-link', 'x-menu.*', 'x-ui.navigation.*']],
        ['seite', 'Seitenaufbau & Flächen', 'grundlagen', 'Seitenrahmen, Köpfe, Karten und Reiter.', ['x-ui.page', 'x-ui.page-*', 'x-ui.section-header', 'x-ui.welcome-intro', 'x-ui.surface.*', 'x-ui.accordion.*', 'x-ui.display-settings', 'x-auth-brand-layout', 'x-customer-portal-auth-layout']],
        ['kennzahlen', 'Dashboard & Kennzahlen', 'grundlagen', 'Kacheln, Kennzahlen und Diagramme.', ['x-ui.dashboard.*', 'x-dashboard.*']],
        ['dateien', 'Dateien & Vorschau', 'grundlagen', 'Dateiablage und Dokumentvorschau.', ['x-ui.filepool.*', 'x-ui.preview.*']],
        ['ui-weitere', 'Weitere UI-Bausteine', 'grundlagen', 'Einzelne Bausteine ohne eigene Familie.', ['x-ui.*']],
        ['tabelle', 'Tabelle & Werkzeugleiste', 'tabellen', 'Tabellenrahmen, Zellen, Suche, Filter und Sammelaktionen.', ['x-tables.*']],
        ['panel', 'Seitenpanel & Leistungsdetails', 'betrieb', 'Detailansicht im Seitenpanel.', ['x-operations.panel', 'x-operations.panel.*', 'x-operations.service-detail-*']],
        ['leistungen', 'Leistungstabelle & Besetzung', 'betrieb', 'Leistungsliste, Vorschauen und Einsatzplätze.', ['x-operations.service-*', 'x-operations.staffing-avatar', 'x-operations.company-avatar']],
        ['kalender', 'Schichten & Kalender', 'betrieb', 'Schichtkarten, Kalender und Dienstanfragen.', ['x-operations.calendar-shift', 'x-operations.shift-card', 'x-operations.personal-calendar-*', 'x-operations.personal-request-*', 'x-operations.timeline-mini-*', 'x-operations.work-time-interval']],
        ['arbeitstag', 'Arbeitstag & Übersicht', 'betrieb', 'Tagesübersicht, Tagesnavigation und Blättern.', ['x-operations.workday-*', 'x-operations.viewport-pager', 'x-operations.activity-toolbar']],
        ['erfassung', 'Erfassung in Schritten', 'betrieb', 'Schrittformulare und Anfrage-Erfassung.', ['x-operations.form-*', 'x-operations.intake.*', 'x-operations.worksite-lookup']],
        ['assistent', 'Assistent', 'betrieb', 'Bausteine des Disposition-Assistenten.', ['x-operations.ai-activity-list', 'x-operations.assist-response-card', 'x-operations.assistant-navigation']],
        ['betrieb-weitere', 'Weitere Betriebsbausteine', 'betrieb', 'Einzelne Bausteine ohne eigene Familie.', ['x-operations.*']],
    ];

    private const ROW_LABELS = [
        'customer-portal' => 'Kundenportal', 'customers' => 'Kunden', 'devices' => 'Geräte', 'employees' => 'Mitarbeiter',
        'imports' => 'Importe', 'inquiries' => 'Anfragen', 'mails' => 'E-Mails', 'messages' => 'Nachrichten',
        'offers' => 'Angebote', 'personal' => 'Mein Personalbereich', 'personnel' => 'Personalverwaltung', 'planning' => 'Planung',
        'profile' => 'Profil', 'shared' => 'Gemeinsam', 'support' => 'Support', 'time' => 'Zeiten',
    ];

    /**
     * Inventar aus dem Zwischenspeicher. Der Schluessel haengt an Anzahl und letztem
     * Aenderungszeitpunkt der Blade-Dateien, damit Aenderungen sofort sichtbar sind.
     *
     * @return array{components: list<array<string, mixed>>, groups: list<array<string, mixed>>, totals: array<string, int>}
     */
    public static function cached(): array
    {
        $count = 0;
        $latest = 0;
        foreach (File::allFiles(resource_path('views')) as $file) {
            $count++;
            $latest = max($latest, $file->getMTime());
        }

        return cache()->remember('ui-library:v3:'.$count.':'.$latest, now()->addDay(), fn (): array => self::inventory());
    }

    /**
     * @return array{components: list<array<string, mixed>>, groups: list<array<string, mixed>>, totals: array<string, int>}
     */
    public static function inventory(): array
    {
        $viewsPath = resource_path('views');
        $componentsPath = $viewsPath.DIRECTORY_SEPARATOR.'components';
        $usage = self::usage($viewsPath);

        $components = [];
        foreach (File::allFiles($componentsPath) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $name = Str::beforeLast($relative, '.blade.php');
            $segments = explode('/', $name);
            if (count($segments) > 1 && end($segments) === 'index') {
                array_pop($segments);
            }
            $tag = 'x-'.implode('.', $segments);
            $group = count($segments) > 1 ? $segments[0] : '';
            $source = (string) file_get_contents($file->getPathname());
            $used = $usage[$tag] ?? ['count' => 0, 'files' => []];
            arsort($used['files']);

            $components[] = [
                'tag' => $tag,
                'group' => $group,
                'family' => self::family($tag, $group)['key'],
                'path' => 'resources/views/components/'.$relative,
                'props' => $props = self::props($source),
                'slots' => array_values(array_diff(self::slots($source), $props)),
                'lines' => substr_count($source, "\n") + 1,
                'uses' => $used['count'],
                'fileCount' => count($used['files']),
                'files' => array_slice(array_keys($used['files']), 0, 5),
            ];
        }

        usort($components, fn (array $a, array $b): int => [$a['group'], $a['tag']] <=> [$b['group'], $b['tag']]);

        $groups = [];
        foreach ($components as $component) {
            $key = $component['group'];
            $groups[$key] ??= ['key' => $key, 'label' => self::GROUP_LABELS[$key] ?? Str::headline($key), 'count' => 0, 'uses' => 0, 'unused' => 0];
            $groups[$key]['count']++;
            $groups[$key]['uses'] += $component['uses'];
            $groups[$key]['unused'] += $component['uses'] === 0 ? 1 : 0;
        }
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $families = [];
        foreach ($components as $component) {
            $family = self::family($component['tag'], $component['group']);
            $families[$family['key']] ??= $family + ['tags' => [], 'uses' => 0, 'unused' => 0];
            $families[$family['key']]['tags'][] = $component['tag'];
            $families[$family['key']]['uses'] += $component['uses'];
            $families[$family['key']]['unused'] += $component['uses'] === 0 ? 1 : 0;
        }
        $families = array_values($families);
        usort($families, fn (array $a, array $b): int => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);

        $sections = [];
        foreach (self::SECTION_LABELS as $key => $label) {
            $inSection = array_values(array_filter($families, fn (array $f): bool => $f['section'] === $key));
            if ($inSection !== []) {
                $sections[] = ['key' => $key, 'label' => $label, 'families' => count($inSection), 'count' => array_sum(array_map(fn (array $f): int => count($f['tags']), $inSection))];
            }
        }

        return [
            'components' => $components,
            'groups' => $groups,
            'families' => $families,
            'sections' => $sections,
            'totals' => [
                'families' => count($families),
                'components' => count($components),
                'groups' => count($groups),
                'uses' => array_sum(array_column($components, 'uses')),
                'unused' => count(array_filter($components, fn (array $c): bool => $c['uses'] === 0)),
            ],
        ];
    }

    /**
     * Familie eines Bausteins: Tabellenzeilen je Fachordner, dann die festen Muster, sonst der oberste Ordner.
     *
     * @return array{key: string, label: string, section: string, description: string, order: int}
     */
    private static function family(string $tag, string $group): array
    {
        if (preg_match('/^x-tables\.rows\.([a-z0-9-]+)\./', $tag, $match)) {
            $label = self::ROW_LABELS[$match[1]] ?? Str::headline($match[1]);

            return ['key' => 'zeilen-'.$match[1], 'label' => 'Tabellenzeilen · '.$label, 'section' => 'tabellen', 'description' => 'Zeilen-, Aktions- und Detailansichten der Tabellen im Bereich '.$label.'.', 'order' => 200];
        }
        foreach (self::FAMILIES as $index => [$key, $label, $section, $description, $patterns]) {
            if (Str::is($patterns, $tag)) {
                return ['key' => $key, 'label' => $label, 'section' => $section, 'description' => $description, 'order' => $index];
            }
        }
        $label = self::GROUP_LABELS[$group] ?? Str::headline($group);

        return ['key' => 'bereich-'.($group === '' ? 'ohne-ordner' : $group), 'label' => $label, 'section' => 'bereiche', 'description' => 'Bausteine aus dem Bereich '.$label.'.', 'order' => 300];
    }

    /**
     * Zaehlt Tag-Aufrufe (<x-...>) in allen Blade-Dateien.
     * Mitgezaehlt werden Ansichtsnamen ('components.…') in Blade und PHP; frei zusammengesetzte Namen sind nicht erfassbar.
     *
     * @return array<string, array{count: int, files: array<string, int>}>
     */
    private static function usage(string $viewsPath): array
    {
        $usage = [];
        foreach (File::allFiles($viewsPath) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $relative = 'resources/views/'.str_replace('\\', '/', $file->getRelativePathname());
            $found = [];
            if (preg_match_all('/<(x-[a-z0-9][a-z0-9._-]*)/i', $source, $matches)) {
                foreach ($matches[1] as $tag) {
                    $found[] = rtrim(strtolower($tag), '.');
                }
            }
            // Zeilen-, Aktions- und Detailansichten der Tabellen werden ueber ihren Ansichtsnamen eingebunden.
            if (preg_match_all('/[\'"]components\.([a-z0-9][a-z0-9._-]*)[\'"]/i', $source, $matches)) {
                foreach ($matches[1] as $view) {
                    $found[] = 'x-'.strtolower($view);
                }
            }
            foreach (array_count_values($found) as $tag => $count) {
                $usage[$tag]['count'] = ($usage[$tag]['count'] ?? 0) + $count;
                $usage[$tag]['files'][$relative] = $count;
            }
        }
        // Ansichtsnamen stehen auch in PHP-Klassen (Livewire, Tabellen-Definitionen).
        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (! str_contains($source, 'components.') || ! preg_match_all('/[\'"]components\.([a-z0-9][a-z0-9._-]*)[\'"]/i', $source, $matches)) {
                continue;
            }
            $relative = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            foreach (array_count_values(array_map('strtolower', $matches[1])) as $view => $count) {
                $usage['x-'.$view]['count'] = ($usage['x-'.$view]['count'] ?? 0) + $count;
                $usage['x-'.$view]['files'][$relative] = $count;
            }
        }

        return $usage;
    }

    /** @return list<string> */
    private static function props(string $source): array
    {
        $start = strpos($source, '@props(');
        if ($start === false) {
            return [];
        }
        $names = [];
        $depth = 0;
        $entry = '';
        $length = strlen($source);
        $quote = null;
        for ($i = $start + 6; $i < $length; $i++) {
            $char = $source[$i];
            if ($quote !== null) {
                $entry .= $char;
                if ($char === '\\') {
                    $entry .= $source[++$i] ?? '';
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
                $entry .= $char;

                continue;
            }
            if ($char === '(' || $char === '[') {
                $depth++;
                if ($depth <= 2) {
                    continue;
                }
            } elseif ($char === ')' || $char === ']') {
                $depth--;
                if ($depth <= 1) {
                    $names[] = $entry;
                    if ($depth === 0) {
                        break;
                    }
                    $entry = '';

                    continue;
                }
            } elseif ($char === ',' && $depth === 2) {
                $names[] = $entry;
                $entry = '';

                continue;
            }
            if ($depth >= 2) {
                $entry .= $char;
            }
        }

        $props = [];
        foreach ($names as $raw) {
            // Zeilenkommentare entfernen, dann den Schluessel (oder den alleinstehenden Namen) lesen.
            $raw = trim((string) preg_replace('~^\s*//.*$~m', '', $raw));
            if (preg_match('/^[\'"]([A-Za-z0-9_:-]+)[\'"]/', $raw, $match)) {
                $props[] = $match[1];
            }
        }

        return array_values(array_unique($props));
    }

    /** @return list<string> */
    private static function slots(string $source): array
    {
        $slots = [];
        if (preg_match('/\$slot\b/', $source)) {
            $slots[] = 'slot';
        }
        // Benannte Slots erkennt man am sichersten an isset($name) / $name ?? in Verbindung mit ->attributes oder Ausgabe;
        // hier genuegt die uebliche Schreibweise der App.
        if (preg_match_all('/\{\{\s*\$([a-z][A-Za-z0-9]*)\s*(?:\?\?[^}]*)?\}\}/', $source, $matches)) {
            foreach (array_unique($matches[1]) as $name) {
                if ($name !== 'slot' && preg_match('/isset\(\$'.$name.'\)|\$'.$name.'\s*\?\?|\$'.$name.'->(?:isNotEmpty|isEmpty|attributes)/', $source)) {
                    $slots[] = $name;
                }
            }
        }

        return array_values(array_unique($slots));
    }
}
