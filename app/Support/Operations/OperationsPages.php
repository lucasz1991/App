<?php

namespace App\Support\Operations;

use App\Livewire\Operations\CaseWorkspace;
use App\Livewire\Operations\CustomerWorkspace;
use App\Livewire\Operations\PersonnelPageWorkspace;
use App\Livewire\Operations\ServiceFulfilment;
use App\Livewire\Operations\TimeAdministration;
use App\Models\User;
use App\Services\Operations\PersonnelProcessService;
use App\Services\Operations\WorkforceAccountService;
use Illuminate\Http\Request;

/** Navigation adapters only: each mounted feature still authorizes its own actions. */
final class OperationsPages
{
    /**
     * Single source for page metadata and the page-workspace frame.
     *
     * host: mounted Livewire host (cases, customers, personal, attention, planning, documents)
     * header/back/topbar_title/class/embedded: x-ui.page frame; assist: standalone AI assist fallback.
     */
    public static function definitions(): array
    {
        // Ein Kopfmuster fuer alle vier Bereiche der Disposition: Titel und beschriftete
        // Reiter in der Kopfleiste, darunter genau eine Werkzeugzeile (kompakter Seitenkopf).
        $disposition = ['header' => 'compact', 'back' => false, 'topbar_title' => true, 'class' => 'rt-disposition-page'];
        $personnel = ['host' => 'personal', 'class' => 'rt-personnel-page'];

        return [
            'attention' => ['title' => 'Arbeitsliste', 'icon' => 'inbox', 'segment' => 'Disposition', 'host' => 'attention', 'assist' => true] + $disposition,
            'cases' => ['title' => 'Vorgänge & Aufträge', 'icon' => 'clipboard', 'segment' => 'Disposition', 'host' => 'cases', 'assist' => true] + $disposition,
            'shifts' => ['title' => 'Schichtplanung', 'icon' => 'calendar', 'segment' => 'Disposition', 'group' => 'Planung', 'host' => 'planning'] + $disposition,
            'planning' => ['title' => 'Ressourcen & Kapazität', 'icon' => 'layers', 'segment' => 'Disposition', 'host' => 'planning', 'assist' => true] + $disposition,
            'duty' => ['title' => 'Leitstelle', 'icon' => 'activity', 'segment' => 'Disposition', 'host' => 'planning', 'assist' => true] + $disposition,
            // Customers own their compact header inside the Livewire component.
            'customers' => ['title' => 'Kunden', 'icon' => 'briefcase', 'segment' => 'Kunden', 'host' => 'customers', 'embedded' => true],
            'people' => ['title' => 'Personal', 'icon' => 'users', 'segment' => 'Personal', 'group' => 'Personal', 'back' => false, 'topbar_title' => true] + $personnel,
            'personnel-processes' => ['title' => 'Personalprozesse', 'icon' => 'check-square', 'segment' => 'Personal', 'group' => 'Personal'] + $personnel,
            'leave' => ['title' => 'Urlaub & Konten', 'icon' => 'calendar', 'segment' => 'Personal', 'group' => 'Zeitwirtschaft'] + $personnel,
            'time-review' => ['title' => 'Zeitprüfung', 'icon' => 'check-circle', 'segment' => 'Personal', 'group' => 'Zeitwirtschaft'] + $personnel,
            'payroll' => ['title' => 'Monatsabschluss & Export', 'icon' => 'download', 'segment' => 'Personal', 'group' => 'Zeitwirtschaft'] + $personnel,
            'documents' => ['title' => 'Dateien & Unterlagen', 'icon' => 'folder', 'segment' => 'Dokumente', 'host' => 'documents'],
        ];
    }

    /** Pages mounted by PersonnelPageWorkspace. */
    public static function isPersonalPage(string $page): bool
    {
        return (self::definitions()[$page]['host'] ?? null) === 'personal';
    }

    public static function views(User $actor, string $page): array
    {
        if (! $actor->status) {
            return [];
        }
        if ($page === 'cases') {
            return CaseWorkspace::availableViews($actor);
        }
        if ($page === 'customers') {
            return CustomerWorkspace::availableViews($actor);
        }
        if (self::isPersonalPage($page)) {
            return PersonnelPageWorkspace::availableViews($actor, $page);
        }
        if ($page === 'documents') {
            return $actor->isAdmin() && $actor->can('files.manage') ? ['files' => 'Dateien', 'managed' => 'Verbindliche Unterlagen'] : [];
        }
        if (! OperationsAccess::ready()) {
            return [];
        }

        return match ($page) {
            'attention' => $actor->can('operations.inbox.view') ? ['inbox' => 'Arbeitsliste'] : [],
            'shifts' => $actor->can('operations.manage') ? ['plan' => 'Schichtplan', 'calendar' => 'Kalender'] : [],
            'planning' => $actor->can('operations.manage') ? array_filter([
                'overview' => 'Übersicht',
                'capacity' => PlanningEnhancementSchema::ready() ? 'Bedarf & Kapazität' : null,
                'staff' => WorkforcePlanningSchema::ready() ? 'Personalangebot' : null,
                'tools' => WorkforcePlanningSchema::ready() || PlanningEnhancementSchema::ready() ? 'Planungswerkzeuge' : null,
                'logistics' => OperationsEnhancementsSchema::ready() ? 'Reisen & Partner' : null,
            ]) : [],
            'duty' => $actor->can('operations.manage') ? array_filter([
                'board' => 'Dienststand',
                'cases' => WorkforcePlanningSchema::ready() ? 'Störungen' : null,
                'transfers' => WorkforcePlanningSchema::ready() ? 'Übernahmen & Tausch' : null,
            ]) : [],
            default => [],
        };
    }

    public static function sections(User $actor, string $page): array
    {
        if ($page === 'cases') {
            return CaseWorkspace::availableSections($actor);
        }

        return self::isPersonalPage($page)
            ? PersonnelPageWorkspace::availableSections($actor, $page) : [];
    }

    /** Permission-filtered case workspaces shared by sidebar and topbar shortcuts. */
    public static function planningViews(User $actor): array
    {
        return array_intersect_key(self::views($actor, 'cases'), array_flip(['inbox', 'offers', 'orders', 'shifts']));
    }

    /** Main workflow destinations; service display modes stay inside shift planning. */
    public static function planningShortcuts(User $actor): array
    {
        $views = self::planningViews($actor);
        if (isset($views['shifts'])) {
            $views['calendar'] = ['value' => 'calendar', 'label' => 'Kalender', 'icon' => 'fa-calendar-alt'];
        }

        return $views;
    }

    public static function availableFor(User $actor): array
    {
        return array_filter(self::definitions(), fn ($definition, $page) => $page !== 'shifts' && (self::views($actor, $page) || self::sections($actor, $page)), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, string> */
    public static function documentScopeLinks(bool $embedded = true): array
    {
        return [
            'required' => $embedded ? self::url('documents', ['view' => 'managed']) : route('admin.managed-documents'),
            'personal' => self::url('documents', ['view' => 'personal']),
            'shared' => $embedded ? self::url('documents', ['view' => 'files']) : route('admin.files'),
        ];
    }

    public static function url(string $page, array $parameters = []): string
    {
        abort_unless(isset(self::definitions()[$page]), 404);

        if ($page === 'cases' && ($parameters['section'] ?? null) === 'ai-intake') {
            $parameters['view'] = 'inbox';
            $parameters['assistant'] = 'intake';
            if (isset($parameters['intake'])) {
                $parameters['record'] = $parameters['intake'];
            }
            if (isset($parameters['record'])) {
                $parameters['source'] = 'ai-intake';
            }
            unset($parameters['section'], $parameters['intake']);
            $parameters = ['view' => 'inbox', 'assistant' => 'intake', 'source' => $parameters['source'] ?? null,
                'record' => $parameters['record'] ?? null, 'customer' => $parameters['customer'] ?? null] + $parameters;
        }

        if ($page === 'shifts') {
            $section = $parameters['view'] ?? 'plan';
            abort_unless(in_array($section, ['plan', 'calendar'], true), 403);
            unset($parameters['view'], $parameters['section'], $parameters['page']);
            $page = 'cases';
            $parameters = ['view' => 'shifts', 'section' => $section] + $parameters;
        }

        return route('operations.page', ['page' => $page] + array_filter($parameters, fn ($value) => $value !== null && $value !== ''));
    }

    public static function intakeFormUrl(int $intakeId, ?int $customerId = null): string
    {
        abort_unless($intakeId > 0 && ($customerId === null || $customerId > 0), 422);

        return self::url('cases', ['view' => 'inbox', 'source' => 'ai-intake', 'record' => $intakeId, 'customer' => $customerId]);
    }

    public static function intakePanelUrl(?int $intakeId = null, ?int $customerId = null, bool $create = false): string
    {
        abort_unless(($intakeId === null || $intakeId > 0) && ($customerId === null || $customerId > 0)
            && ! ($intakeId !== null && $create), 422);

        return self::url('cases', ['view' => 'inbox', 'assistant' => 'intake',
            'source' => $intakeId !== null ? 'ai-intake' : null, 'record' => $intakeId,
            'customer' => $customerId, 'capture' => $create ? '1' : null]);
    }

    /** Query parsing only; each host must authorize the returned source and customer again. */
    public static function intakePanelContext(Request $request): ?array
    {
        $legacy = $request->query('section') === 'ai-intake';
        $assistant = $request->query('assistant');
        if (! $legacy && $assistant === null) {
            return null;
        }
        abort_unless($legacy && $assistant === null || $assistant === 'intake', 422);
        $context = self::context($request);
        $intakeId = $context['record'] ?? null;
        $oldIntakeId = $request->query('intake');
        if ($oldIntakeId !== null && $oldIntakeId !== '') {
            abort_unless($legacy && (is_int($oldIntakeId) || is_string($oldIntakeId) && ctype_digit($oldIntakeId))
                && filter_var($oldIntakeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 422);
            abort_if($intakeId !== null && $intakeId !== (int) $oldIntakeId, 422);
            $intakeId = (int) $oldIntakeId;
        }
        abort_unless(! isset($context['source']) || $context['source'] === 'ai-intake', 422);
        abort_unless($legacy || $intakeId === null || ($context['source'] ?? '') === 'ai-intake', 422);
        $capture = $request->query('capture', '0');
        abort_unless(in_array($capture, ['0', '1', 0, 1, false, true], true), 422);
        $create = in_array($capture, ['1', 1, true], true);
        abort_if($create && $intakeId !== null, 422);

        return ['intakeId' => $intakeId, 'customerId' => $context['customer'] ?? null, 'create' => $create];
    }

    public static function context(Request $request): array
    {
        $result = [];
        foreach (['inquiry', 'order', 'customer', 'user', 'shift', 'revision', 'record'] as $name) {
            $value = $request->query($name, $request->query($name.'_id'));
            if ($value === null || $value === '') {
                continue;
            }
            abort_unless((is_int($value) || is_string($value) && ctype_digit($value)) && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 422);
            $result[$name] = (int) $value;
        }
        foreach (['source', 'record_type', 'search', 'from', 'until', 'status', 'filter', 'detail'] as $name) {
            $value = $request->query($name);
            if ($value !== null && $value !== '') {
                abort_unless(is_string($value) && mb_strlen($value) <= 100, 422);
                $result[$name] = $value;
            }
        }
        if (isset($result['user'])) {
            $result['user_id'] = $result['user'];
        }
        if (isset($result['record'])) {
            $result['record_id'] = $result['record'];
        }

        return $result;
    }

    public static function legacyTarget(string $module, array $query = []): array
    {
        $tab = is_string($query['tab'] ?? null) ? $query['tab'] : '';
        $target = match ($module) {
            'inquiries' => ['cases', 'inbox'], 'orders' => ['cases', 'orders'],
            'shift-management' => ['cases', 'shifts', 'plan'], 'calendar' => ['cases', 'shifts', 'calendar'],
            'customers' => ['customers', 'master'],
            'customer-portal' => in_array($tab, ['requests', 'messages', 'capacity'], true) ? ['cases', 'inbox', 'portal'] : ['customers', 'portal', $tab === 'contacts' ? 'access' : ($tab ?: 'access')],
            'qualifications' => ['people', 'qualifications'], 'absences' => ['leave', 'requests'],
            'times' => ['time-review', 'times'], 'exports' => ['payroll', 'export'], 'rules' => ['time-review', '', 'rules'],
            'workforce-accounts' => match ($tab) {
                'tasks' => ['personnel-processes', 'tasks'], 'training' => ['people', 'training'],
                'absences' => ['leave', 'requests'], '', 'account', 'accounts' => ['leave', 'leave-accounts'],
                default => ['leave', 'leave-accounts', $tab],
            },
            'personnel-processes' => ['personnel-processes', 'tasks'],
            'workforce-planning' => in_array($tab, ['cases', 'transfers'], true) ? ['duty', $tab] : ['planning', 'staff', $tab ?: 'pools'],
            'plan-variants' => ['planning', 'tools', 'variants'],
            'planning-enhancements' => ['planning', $tab === '' || $tab === 'capacity' ? 'capacity' : 'tools', $tab ?: 'capacity'],
            'personnel-enhancements' => match ($tab) {
                'documents' => ['people', '', 'signatures'], 'emergency' => ['people', '', 'emergency'],
                'sickness' => ['leave', 'requests', 'sickness'],
                'approvals', 'calendars' => ['leave', '', $tab],
                'recruiting', 'development', 'workflows' => ['personnel-processes', $tab],
                '' => ['personnel-processes', 'workflows'],
                default => ['personnel-processes', 'tasks', $tab],
            },
            'operations-enhancements' => match ($tab) {
                'imports' => ['cases', 'inbox', 'imports'], 'travel', 'partners' => ['planning', 'logistics', $tab],
                'rules', 'terminal' => ['time-review', '', $tab], 'payroll' => ['payroll', 'closing'],
                default => ['cases', 'orders', $tab ?: 'proofs'],
            },
            'attention-center' => ['attention', 'inbox'], 'duty-monitor' => ['duty', 'board', $tab === 'profiles' ? 'profiles' : ''],
            default => abort(404),
        };
        unset($query['module'], $query['tab'], $query['page'], $query['view'], $query['section']);

        return ['page' => $target[0], 'view' => $target[1], 'section' => $target[2] ?? ''] + $query;
    }

    public static function moduleUrl(string $module, array $query = []): string
    {
        $target = self::legacyTarget($module, $query);
        $page = $target['page'];
        unset($target['page']);

        return self::url($page, $target);
    }

    public static function authorizeLegacy(User $actor, string $module): void
    {
        $definition = OperationsNavigation::modules()[$module] ?? null;
        abort_unless($definition, 404);
        OperationsAccess::authorize($actor, $definition['ability']);
        OperationsAccess::requireReady();
        // The existing duty board also supports the core schema without optional monitor profiles.
        abort_unless($module === 'duty-monitor' || OperationsNavigation::enhancementReady($module), 503, 'Arbeitsbereich nicht verfügbar.');
        if (in_array($module, ['workforce-planning', 'plan-variants'], true)) {
            abort_unless(WorkforcePlanningSchema::ready(), 503, 'Die Planungsmodule sind noch nicht eingerichtet.');
        }
        if ($module === 'workforce-accounts') {
            abort_unless(app(WorkforceAccountService::class)->ready(), 503, 'Die Personalkonten sind noch nicht eingerichtet.');
        }
        if ($module === 'personnel-processes') {
            abort_unless(app(PersonnelProcessService::class)->ready(), 503, 'Die Personalprozesse sind noch nicht eingerichtet.');
        }
    }

    public static function legacyUrlFor(User $actor, string $module, array $query = []): string
    {
        self::authorizeLegacy($actor, $module);
        if ($module === 'duty-monitor' && ($query['tab'] ?? '') === 'profiles') {
            abort_unless(OperationsNavigation::enhancementReady($module), 503, 'Leitstellenprofile sind noch nicht eingerichtet.');
        }
        if ($module === 'operations-enhancements' && empty($query['tab'])) {
            $query['tab'] = self::firstEnhancementTab();
        }

        return self::moduleUrl($module, $query);
    }

    /**
     * Erster Reiter des alten Moduls „operations-enhancements“, den der angemeldete Nutzer
     * öffnen darf. Die Reihenfolge ist die der früheren gemeinsamen Reiterleiste; die Reiter
     * liegen seit Phase 7 in ServiceFulfilment (Leistungen) und TimeAdministration (Zeitwirtschaft).
     */
    private static function firstEnhancementTab(): string
    {
        $allowed = (new ServiceFulfilment)->tabs() + (new TimeAdministration)->tabs();
        foreach (['proofs', 'travel', 'partners', 'imports', 'rules', 'payroll', 'costs', 'terminal'] as $tab) {
            if (isset($allowed[$tab])) {
                return $tab;
            }
        }

        return '';
    }
}
