<?php

namespace App\Support\Ui;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Inventar der Blade-Bausteine fuer die Seite "UI Bibliothek" (Admin Dev Tools).
 * Liest nur Dateien unter resources/views; rendert und veraendert nichts.
 */
final class ComponentLibrary
{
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

        return cache()->remember('ui-library:v1:'.$count.':'.$latest, now()->addDay(), fn (): array => self::inventory());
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

        return [
            'components' => $components,
            'groups' => $groups,
            'totals' => [
                'components' => count($components),
                'groups' => count($groups),
                'uses' => array_sum(array_column($components, 'uses')),
                'unused' => count(array_filter($components, fn (array $c): bool => $c['uses'] === 0)),
            ],
        ];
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
