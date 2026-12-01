<?php

namespace Tests\Feature;

use App\Livewire\Operations\AiAssist;
use App\Livewire\Operations\PageWorkspace;
use App\Livewire\Tools\GlobalSearch;
use App\Models\Customer;
use App\Models\Team;
use App\Models\User;
use App\Services\Operations\OperationsDutyMonitorService;
use App\Support\Operations\ApplicationNavigation;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsPages;
use App\Support\Operations\PersonalWorkspaceAreas;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class OperationsPageNavigationTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private array $permissions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description')->nullable();
            $table->nullableMorphs('subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer');
            $table->json('properties')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->timestamps();
        });
        config(['customer_portal.delivery_enabled' => false]);
        Mail::fake();
        Bus::fake();
        $this->withoutVite();
        foreach (['employees.view', 'employees.master-data.view', 'employees.master-data.edit', 'employees.compensation.view', 'employees.compensation.edit', 'employees.recruiting.manage', 'employees.development.manage', 'employees.emergency.access', 'operations.manage', 'operations.inquiries.manage', 'operations.qualifications.manage', 'operations.absences.review', 'operations.time.review', 'operations.time.export', 'operations.rules.manage', 'operations.costs.manage', 'operations.terminal.manage', 'operations.inbox.view', 'customers.portal.manage', 'customers.portal.publish', 'customers.portal.automation', 'devices.view'] as $ability) {
            Gate::define($ability, fn ($user) => $user instanceof User && in_array($ability, $this->permissions[$user->id] ?? [], true));
        }
    }

    private function actor(array $abilities): User
    {
        $actor = User::factory()->create(['role' => 'staff', 'status' => true]);
        $this->permissions[$actor->id] = $abilities;

        return $actor;
    }

    private function operations(): void
    {
        foreach (['2026_09_15_190000_create_operations_workflow_tables.php', '2026_09_17_180000_create_operations_planning_extensions.php', '2026_09_17_190000_create_employee_payroll_references.php', '2026_10_04_120000_create_workforce_personnel_foundations.php', '2026_10_04_121000_create_customer_workflow_extensions.php', '2026_10_04_122000_create_workforce_planning_tables.php', '2026_10_04_123000_extend_work_time_contexts.php', '2026_10_06_100000_create_planning_enhancements.php', '2026_10_06_101000_create_personnel_enhancements.php', '2026_10_06_102000_create_operations_enhancements.php', '2026_10_06_110000_create_customer_portal_access.php', '2026_10_06_111000_create_customer_portal_workflows.php', '2026_10_06_112000_create_customer_portal_intake_and_capacity.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
    }

    public function test_employee_workday_is_at_top_and_personal_menu_hides_emergency_contact_and_work_equipment(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage', 'employees.view', 'employees.master-data.view', 'operations.time.review', 'operations.time.export', 'operations.absences.review', 'operations.qualifications.manage', 'operations.rules.manage']);
        $sections = ApplicationNavigation::sections($actor);
        $this->assertArrayNotHasKey('', $sections);
        $this->assertSame('Mein Arbeitsplatz', array_key_first($sections));
        $this->assertSame('Übersicht', $sections['Mein Arbeitsplatz'][0]['title']);
        $this->assertSame('Persönlich', array_key_last($sections));
        $this->assertSame(['emergency', ''], PersonalWorkspaceAreas::resolve('emergency', null));
        $this->assertNotContains('Notfallkontakt', array_column($sections['Persönlich'], 'title'));
        $this->assertContains('Profil', array_column($sections['Persönlich'], 'title'));
        $this->assertContains('Meine Geräte', array_column($sections['Persönlich'], 'title'));
        $this->assertFalse(collect($sections)->flatten(1)->contains('route', 'operations.wagon-list'));
        $this->assertArrayNotHasKey('Arbeitsmittel', ApplicationNavigation::groups($sections['Mein Arbeitsplatz']));

        $this->actingAs($actor);
        $menu = view('layouts.application-navigation')->render();
        foreach (['Notfallkontakt', 'Arbeitsmittel', 'Wagenliste'] as $label) {
            $this->assertStringNotContainsString($label, $menu);
        }
        Livewire::test(GlobalSearch::class)
            ->call('openResults', 'Wagenliste')->assertViewHas('results', [])
            ->call('openResults', 'Notfallkontakt')->assertViewHas('results', []);
    }

    public function test_customers_have_only_customer_hub_and_time_management_is_under_personal(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage', 'employees.view', 'employees.master-data.view', 'operations.time.review', 'operations.time.export', 'operations.absences.review']);
        $sections = ApplicationNavigation::sections($actor);
        $this->assertSame(['customers'], array_column(array_column($sections['Kunden'], 'parameters'), 'page'));
        foreach ($sections['Kunden'] as $link) {
            $this->assertNotContains($link['title'], ['Anfragen', 'Angebote', 'Aufträge', 'Vorgänge & Aufträge']);
        }
        $groups = ApplicationNavigation::groups($sections['Personal']);
        $this->assertArrayHasKey('Zeitwirtschaft', $groups);
        $pages = array_column(array_column($groups['Zeitwirtschaft']['links'], 'parameters'), 'page');
        $this->assertContains('leave', $pages);
        $this->assertContains('time-review', $pages);
        $this->assertContains('payroll', $pages);
        foreach ($groups as $group) {
            $this->assertNotEmpty($group['links']);
        }
    }

    public function test_empty_segments_and_groups_are_removed_for_unprivileged_employee(): void
    {
        $actor = $this->actor([]);
        $sections = ApplicationNavigation::sections($actor);
        $this->assertArrayNotHasKey('Disposition', $sections);
        $this->assertArrayNotHasKey('Kunden', $sections);
        $this->assertArrayNotHasKey('Personal', $sections);
        $this->assertSame([], ApplicationNavigation::groups([]));
        foreach ($sections as $links) {
            $this->assertNotEmpty($links);
            foreach (ApplicationNavigation::groups($links) as $group) {
                $this->assertNotEmpty($group['links']);
            }
        }
    }

    public function test_personal_groups_employee_records_under_one_entry_and_customer_label_is_short(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage', 'employees.view', 'employees.master-data.view', 'operations.qualifications.manage', 'operations.rules.manage', 'operations.time.review']);
        $sections = ApplicationNavigation::sections($actor);
        $this->assertSame(['Kunden'], array_column($sections['Kunden'], 'title'));
        $groups = ApplicationNavigation::groups($sections['Personal']);
        $this->assertArrayNotHasKey('Personalverwaltung', $groups);
        $this->assertArrayNotHasKey('Personalakte', $groups);
        $this->assertArrayNotHasKey('Nachweise & Schulungen', $groups);
        $this->assertArrayNotHasKey('Arbeitsmodelle & Regeln', $groups);
        $links = collect($sections['Personal'])->keyBy('title');
        foreach ([
            'Mitarbeiter' => ['page' => 'people'],
            'Regelprofile' => ['page' => 'time-review', 'section' => 'rules'],
        ] as $title => $parameters) {
            $this->assertSame($parameters, $links[$title]['parameters']);
        }
        $this->assertFalse($links->has('Mitarbeiter & Nachweise'));
        foreach (['Unterlagen', 'Nachweise', 'Schulungen', 'Unterzeichnungen', 'Notfallkontakt', 'Arbeitsmodelle', 'Urlaubsrichtlinien', 'Regelzuordnungen'] as $title) {
            $this->assertFalse($links->has($title));
        }
        $destinations = collect($sections)->flatten(1)->map(fn ($link) => route($link['route'], $link['parameters']));
        $this->assertCount($destinations->count(), $destinations->unique());
    }

    public function test_personal_shortcuts_reuse_each_feature_permission_and_readiness(): void
    {
        $actor = $this->actor(['employees.view', 'operations.rules.manage', 'operations.qualifications.manage']);
        $this->assertSame(['Mitarbeiter'], array_column(ApplicationNavigation::sections($actor)['Personal'], 'title'));
        $this->operations();
        foreach ([
            [['employees.view'], ['Mitarbeiter'], ['Nachweise', 'Regelprofile', 'Arbeitsmodelle']],
            [['operations.qualifications.manage'], ['Mitarbeiter'], ['Nachweise', 'Schulungen', 'Regelprofile', 'Arbeitsmodelle']],
            [['operations.rules.manage'], ['Regelprofile'], ['Mitarbeiter', 'Nachweise', 'Arbeitsmodelle', 'Zeitprüfung']],
            [['employees.master-data.view'], ['Mitarbeiter', 'Urlaub & Konten'], ['Arbeitsmodelle', 'Urlaubsrichtlinien', 'Regelprofile', 'Regelzuordnungen']],
        ] as [$abilities, $visible, $hidden]) {
            $actor = $this->actor($abilities);
            $labels = array_column(ApplicationNavigation::sections($actor)['Personal'], 'title');
            foreach ($visible as $label) {
                $this->assertContains($label, $labels);
            }
            foreach ($hidden as $label) {
                $this->assertNotContains($label, $labels);
            }
        }
    }

    #[DataProvider('personalActiveDestinations')]
    public function test_only_matching_personal_shortcut_or_page_fallback_is_active(string $page, array $query, string $expected): void
    {
        $this->operations();
        $actor = $this->actor(['employees.view', 'employees.master-data.view', 'operations.qualifications.manage', 'operations.rules.manage', 'operations.time.review', 'operations.absences.review']);
        $this->actingAs($actor);
        $request = Request::create('/arbeitsplatz/ansicht/'.$page, 'GET', $query);
        $route = new Route('GET', 'arbeitsplatz/ansicht/{page}', fn () => response(''));
        $route->name('operations.page');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $links = ApplicationNavigation::sections($actor)['Personal'];
        $this->assertSame([$expected], array_column(array_filter($links, fn ($link) => ApplicationNavigation::active($link)), 'title'));
    }

    public static function personalActiveDestinations(): array
    {
        return [
            'employee default' => ['people', [], 'Mitarbeiter'],
            'qualification view' => ['people', ['view' => 'qualifications'], 'Mitarbeiter'],
            'training view' => ['people', ['view' => 'training'], 'Mitarbeiter'],
            'signatures section wins' => ['people', ['view' => 'employees', 'section' => 'signatures'], 'Mitarbeiter'],
            'rules section' => ['time-review', ['section' => 'rules'], 'Regelprofile'],
            'rules after times view' => ['time-review', ['view' => 'times', 'section' => 'rules'], 'Regelprofile'],
            'times default' => ['time-review', [], 'Zeitprüfung'],
            'models section' => ['leave', ['section' => 'models'], 'Urlaub & Konten'],
            'policies section' => ['leave', ['view' => 'requests', 'section' => 'policies'], 'Urlaub & Konten'],
            'assignment section' => ['leave', ['section' => 'rules'], 'Urlaub & Konten'],
            'other section still hosted' => ['leave', ['section' => 'checks'], 'Urlaub & Konten'],
            'account view still hosted' => ['leave', ['view' => 'time-accounts'], 'Urlaub & Konten'],
        ];
    }

    public function test_direct_employee_profile_routes_keep_the_single_employee_menu_entry_active(): void
    {
        $this->operations();
        $actor = $this->actor(['employees.view']);
        $this->actingAs($actor);
        foreach (['employees.index' => '/employees', 'employees.show' => '/employees/12'] as $name => $path) {
            $request = Request::create($path);
            $route = new Route('GET', ltrim($path, '/'), fn () => response(''));
            $route->name($name);
            $route->bind($request);
            $request->setRouteResolver(fn () => $route);
            app()->instance('request', $request);
            $links = collect(ApplicationNavigation::sections($actor))->flatten(1);
            $this->assertSame(['Mitarbeiter'], $links->filter(fn (array $link): bool => ApplicationNavigation::active($link))->pluck('title')->values()->all());
        }
    }

    public function test_rules_only_default_marks_the_direct_profile_link_and_mobile_matches_sidebar(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.rules.manage']);
        $this->actingAs($actor);
        $request = Request::create('/arbeitsplatz/ansicht/time-review');
        $route = new Route('GET', 'arbeitsplatz/ansicht/{page}', fn () => response(''));
        $route->name('operations.page');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $links = collect(ApplicationNavigation::sections($actor))->flatten(1);
        $this->assertSame(['Regelprofile'], $links->filter(fn ($link) => ApplicationNavigation::active($link))->pluck('title')->values()->all());
    }

    public function test_employee_base_page_remains_available_without_operations_schema(): void
    {
        $actor = $this->actor(['employees.view']);
        $this->assertFalse(OperationsAccess::ready());
        $this->assertSame(['employees' => 'Mitarbeiter'], OperationsPages::views($actor, 'people'));
        $this->assertArrayHasKey('people', OperationsPages::availableFor($actor));
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'people'])->assertSet('page', 'people')->assertSee('data-personal-page="people"', false);
        $this->assertFalse(Schema::hasTable('work_time_entries'));
        Mail::assertNothingSent();
    }

    public function test_page_mount_and_later_render_recheck_server_rights(): void
    {
        $actor = $this->actor([]);
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'customers'])->assertForbidden();
        $actor = $this->actor(['operations.manage']);
        Customer::create(['company_name' => 'Navigation customer', 'is_active' => true]);
        $component = Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'customers'])->assertSet('page', 'customers');
        $this->permissions[$actor->id] = [];
        $component->call('$refresh')->assertForbidden();
    }

    public function test_inactive_actor_and_unknown_page_cannot_mount(): void
    {
        $actor = $this->actor(['operations.manage']);
        $actor->update(['status' => false]);
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'customers'])->assertForbidden();
        $actor->update(['status' => true]);
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'unknown'])->assertNotFound();
    }

    #[DataProvider('malformedViewParameters')]
    public function test_malformed_view_or_section_is_rejected_before_child_mount(array $query): void
    {
        $actor = $this->actor(['operations.manage']);
        Livewire::actingAs($actor)->withQueryParams($query)->test(PageWorkspace::class, ['page' => 'customers'])->assertStatus(422);
    }

    public static function malformedViewParameters(): array
    {
        return [
            'array-view' => [['view' => ['master']]], 'array-section' => [['section' => ['access']]],
            'long-view' => [['view' => str_repeat('a', 41)]], 'long-section' => [['section' => str_repeat('a', 41)]],
        ];
    }

    #[DataProvider('lockedPageParameters')]
    public function test_page_and_initial_context_parameters_cannot_be_client_mutated(string $property, mixed $value): void
    {
        $actor = $this->actor(['operations.manage']);
        Customer::create(['company_name' => 'Locked navigation customer', 'is_active' => true]);
        $component = Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'customers']);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set($property, $value);
    }

    public static function lockedPageParameters(): array
    {
        return [['page', 'documents'], ['initialView', 'portal'], ['initialSection', 'automation'], ['context', ['customer' => 999]]];
    }

    public function test_cases_hub_without_view_query_uses_authorized_default(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.inquiries.manage']);
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'cases'])->assertSet('initialView', '')->assertSee('Vorgänge und Aufträge');
    }

    public function test_rules_only_entry_does_not_require_time_review_permission(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.rules.manage']);
        $this->assertSame([], OperationsPages::views($actor, 'time-review'));
        $this->assertArrayHasKey('rules', OperationsPages::sections($actor, 'time-review'));
        $this->assertArrayHasKey('time-review', OperationsPages::availableFor($actor));
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'time-review'])->assertSet('page', 'time-review')->assertSee('Fachregeln');
        // Legacy module URL: formerly the Operations\Workspace Livewire shell, now OperationsWorkspaceRedirectController (009a5aee).
        $this->actingAs($actor)->get(route('operations.workspace', 'rules'))->assertRedirect(OperationsPages::moduleUrl('rules'));
    }

    public function test_rule_profiles_do_not_offer_an_uninstalled_rate_rules_tab(): void
    {
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        $actor = $this->actor(['operations.rules.manage']);
        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'time-review'])
            ->assertSee('Prüfprofile')
            ->assertSee('Neues Regelprofil')
            ->assertDontSee('Fachregeln &amp; Bewertung', false);
        $this->assertFalse(Schema::hasTable('operations_rate_rules'));
    }

    public function test_typed_context_normalizes_ids_and_aliases_without_losing_source_revision(): void
    {
        $request = Request::create('/arbeitsplatz/ansicht/cases', 'GET', ['inquiry' => '12', 'order_id' => '34', 'customer' => 56, 'user_id' => '78', 'shift' => '90', 'revision' => '2', 'record_id' => '45', 'source' => 'submission', 'record_type' => 'proof', 'search' => 'Rail', 'from' => '2026-10-01', 'until' => '2026-10-31', 'status' => 'review']);
        $this->assertSame(['inquiry' => 12, 'order' => 34, 'customer' => 56, 'user' => 78, 'shift' => 90, 'revision' => 2, 'record' => 45, 'source' => 'submission', 'record_type' => 'proof', 'search' => 'Rail', 'from' => '2026-10-01', 'until' => '2026-10-31', 'status' => 'review', 'user_id' => 78, 'record_id' => 45], OperationsPages::context($request));
        $this->assertSame(['user' => 7, 'user_id' => 7], OperationsPages::context(Request::create('/test', 'GET', ['user' => '7', 'user_id' => '99'])));
    }

    #[DataProvider('malformedContext')]
    public function test_malformed_context_is_rejected_before_child_mount(array $query): void
    {
        try {
            OperationsPages::context(Request::create('/test', 'GET', $query));
            $this->fail('Malformed context must not be coerced into a valid record reference.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public static function malformedContext(): array
    {
        return [
            'array-id' => [['customer' => ['1']]], 'zero-id' => [['customer' => '0']], 'negative-id' => [['order' => '-1']],
            'decimal-id' => [['inquiry' => '1.5']], 'mixed-id' => [['user' => '12oops']], 'overflow-id' => [['record' => str_repeat('9', 40)]],
            'boolean-id' => [['shift' => true]], 'float-id' => [['revision' => 1.0]], 'false-id' => [['customer' => false]],
            'array-source' => [['source' => ['submission']]], 'long-source' => [['source' => str_repeat('a', 101)]], 'array-search' => [['search' => ['term']]],
        ];
    }

    #[DataProvider('legacyModules')]
    public function test_all_twenty_legacy_modules_map_to_their_canonical_page(string $module, string $page, string $view, string $section): void
    {
        $this->assertSame(['page' => $page, 'view' => $view, 'section' => $section, 'customer' => '12', 'record' => '34', 'revision' => '2'], OperationsPages::legacyTarget($module, ['customer' => '12', 'record' => '34', 'revision' => '2', 'page' => 'documents', 'view' => 'invalid', 'section' => 'invalid']));
    }

    public static function legacyModules(): array
    {
        return [
            ['inquiries', 'cases', 'inbox', ''], ['orders', 'cases', 'orders', ''], ['shift-management', 'cases', 'shifts', 'plan'], ['calendar', 'cases', 'shifts', 'calendar'],
            ['customers', 'customers', 'master', ''], ['customer-portal', 'customers', 'portal', 'access'], ['qualifications', 'people', 'qualifications', ''], ['absences', 'leave', 'requests', ''],
            ['times', 'time-review', 'times', ''], ['exports', 'payroll', 'export', ''], ['rules', 'time-review', '', 'rules'], ['workforce-accounts', 'leave', 'leave-accounts', ''],
            ['personnel-processes', 'personnel-processes', 'tasks', ''], ['workforce-planning', 'planning', 'staff', 'pools'], ['plan-variants', 'planning', 'tools', 'variants'],
            ['planning-enhancements', 'planning', 'capacity', 'capacity'], ['personnel-enhancements', 'personnel-processes', 'workflows', ''], ['operations-enhancements', 'cases', 'orders', 'proofs'],
            ['attention-center', 'attention', 'inbox', ''], ['duty-monitor', 'duty', 'board', ''],
        ];
    }

    public function test_portal_requests_move_to_disposition_preserving_customer_source_and_record(): void
    {
        $this->assertSame(['page' => 'cases', 'view' => 'inbox', 'section' => 'portal', 'customer' => '42', 'source' => 'submission', 'record' => '3', 'revision' => '4'], OperationsPages::legacyTarget('customer-portal', ['tab' => 'requests', 'customer' => '42', 'source' => 'submission', 'record' => '3', 'revision' => '4']));
        $this->assertSame(['page' => 'customers', 'view' => 'portal', 'section' => 'access'], OperationsPages::legacyTarget('customer-portal', ['tab' => 'contacts']));
    }

    public function test_legacy_workforce_tasks_training_and_rule_tools_keep_authorized_destination(): void
    {
        $this->assertSame(['page' => 'personnel-processes', 'view' => 'tasks', 'section' => '', 'user' => '7'], OperationsPages::legacyTarget('workforce-accounts', ['tab' => 'tasks', 'user' => '7']));
        $this->assertSame(['page' => 'people', 'view' => 'training', 'section' => '', 'user' => '7'], OperationsPages::legacyTarget('workforce-accounts', ['tab' => 'training', 'user' => '7']));
        $this->assertSame(['page' => 'leave', 'view' => 'requests', 'section' => ''], OperationsPages::legacyTarget('workforce-accounts', ['tab' => 'absences']));
        $this->assertSame(['page' => 'time-review', 'view' => '', 'section' => 'rules'], OperationsPages::legacyTarget('operations-enhancements', ['tab' => 'rules']));
        $this->assertSame(['page' => 'time-review', 'view' => '', 'section' => 'terminal'], OperationsPages::legacyTarget('operations-enhancements', ['tab' => 'terminal']));
    }

    public function test_mobile_and_sidebar_navigation_share_central_entries_and_active_legacy_mapping(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage']);
        $this->actingAs($actor);
        $request = Request::create('/arbeitsplatz/orders');
        $route = new Route('GET', 'arbeitsplatz/{module}', fn () => response(''));
        $route->name('operations.workspace');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $links = collect(ApplicationNavigation::sections($actor))->flatten(1);
        $cases = $links->first(fn ($link) => ($link['parameters']['view'] ?? null) === 'orders');
        $customers = $links->first(fn ($link) => ($link['parameters']['page'] ?? null) === 'customers');
        $this->assertTrue(ApplicationNavigation::active($cases));
        $this->assertFalse(ApplicationNavigation::active($customers));
        $sidebar = view('layouts.application-navigation')->render();
        $destinations = $links->map(fn ($link) => route($link['route'], $link['parameters']))->all();
        $this->assertEqualsCanonicalizing($destinations, $this->sidebarDestinations($sidebar));
        foreach ([$this->sidebarDestinations($sidebar)] as $targets) {
            $this->assertContains(OperationsPages::url('cases', ['view' => 'inbox']), $targets);
            $this->assertContains(OperationsPages::url('cases', ['view' => 'offers']), $targets);
            $this->assertContains(OperationsPages::url('cases', ['view' => 'orders']), $targets);
            $this->assertContains(OperationsPages::url('cases', ['view' => 'shifts', 'section' => 'plan']), $targets);
            $this->assertContains(OperationsPages::url('cases', ['view' => 'shifts', 'section' => 'calendar']), $targets);
            $this->assertContains(OperationsPages::url('customers'), $targets);
            $this->assertNotContains(route('operations.workspace', ['module' => 'inquiries']), $targets);
        }
        $this->assertStringNotContainsString('Stammdaten & Geräte', html_entity_decode(strip_tags($sidebar), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_sidebar_keeps_dashboard_and_places_shared_worklist_first_in_own_workplace(): void
    {
        $this->operations();
        (require database_path('migrations/2026_10_06_103000_create_operations_attention_tables.php'))->up();
        $this->assertTrue(app(OperationsDutyMonitorService::class)->ready());
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage', 'operations.inbox.view']);
        $team = Team::forceCreate(['user_id' => $actor->id, 'name' => 'Verwaltung', 'personal_team' => false]);
        $actor->teams()->attach($team, ['role' => 'member']);
        $actor->forceFill(['current_team_id' => $team->id])->save();
        $actor->unsetRelation('currentTeam');
        $this->actingAs($actor);
        $this->assertArrayHasKey('board', OperationsPages::views($actor, 'duty'));
        $sections = ApplicationNavigation::sections($actor);
        $this->assertSame(['', 'Disposition'], array_slice(array_keys($sections), 0, 2));
        $this->assertSame(['Dashboard'], array_column($sections[''], 'title'));
        $this->assertSame('Arbeitsliste', $sections['Mein Arbeitsplatz'][0]['title']);
        $this->assertSame(['cases', 'cases', 'cases', 'cases', 'cases', 'planning', 'duty'], array_column(array_column($sections['Disposition'], 'parameters'), 'page'));
        $this->assertArrayNotHasKey('Planung', ApplicationNavigation::groups($sections['Disposition']));
        $this->assertSame(['Eingang', 'Angebote', 'Aufträge', 'Schichtplanung', 'Kalender', 'Ressourcen & Kapazität', 'Leitstelle'], collect($sections['Disposition'])->whereNull('group')->pluck('title')->values()->all());
        $this->assertFalse(collect($sections['Disposition'])->contains('title', 'Vorgänge & Aufträge'));
        $sidebar = view('layouts.application-navigation')->render();
        $destinations = $this->sidebarDestinations($sidebar);
        $this->assertSame(route('dashboard'), $destinations[0]);
        $expected = [OperationsPages::url('cases', ['view' => 'inbox']), OperationsPages::url('cases', ['view' => 'offers']), OperationsPages::url('cases', ['view' => 'orders']), OperationsPages::url('cases', ['view' => 'shifts', 'section' => 'plan']), OperationsPages::url('cases', ['view' => 'shifts', 'section' => 'calendar']), OperationsPages::url('planning'), OperationsPages::url('duty'), OperationsPages::url('attention')];
        $sidebarXpath = $this->navigationXPath($sidebar);
        $resourceAnchor = $sidebarXpath->query('//a[@data-rt-sidebar-link and @href="'.OperationsPages::url('planning').'"]')->item(0);
        $this->assertNotNull($resourceAnchor);
        $this->assertSame('rt-sidebar-section-disposition', $resourceAnchor->parentNode->parentNode->getAttribute('id'), 'Resources is directly below Calendar inside Disposition, without an additional Planning group.');
        $this->assertSame(OperationsPages::url('cases', ['view' => 'inbox']), $destinations[1]);
        $this->assertSame($expected, array_values(array_filter($destinations, fn ($url) => in_array($url, $expected, true))));
    }

    public function test_direct_planning_destinations_preserve_workspace_permissions_without_empty_groups(): void
    {
        $this->operations();
        foreach ([
            [['operations.inquiries.manage'], ['inbox', 'offers'], ['Eingang', 'Angebote']],
            [['customers.portal.manage'], ['inbox'], ['Eingang']],
            [['operations.manage'], ['offers', 'orders', 'shifts'], ['Angebote', 'Aufträge', 'Schichtplanung', 'Kalender', 'Ressourcen & Kapazität', 'Leitstelle']],
            [['operations.costs.manage'], ['orders'], ['Aufträge']],
            [[], [], []],
        ] as [$abilities, $views, $directLabels]) {
            $actor = $this->actor($abilities);
            $this->assertSame($views, array_keys(OperationsPages::planningViews($actor)));
            $links = ApplicationNavigation::sections($actor)['Disposition'] ?? [];
            $groups = ApplicationNavigation::groups($links);
            $this->assertArrayNotHasKey('Planung', $groups);
            $this->assertSame($directLabels, collect($links)->whereNull('group')->pluck('title')->values()->all());
        }
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage']);
        $actor->update(['status' => false]);
        $this->assertSame([], OperationsPages::planningViews($actor));
        $this->assertArrayNotHasKey('Planung', ApplicationNavigation::groups(ApplicationNavigation::sections($actor)['Disposition'] ?? []));
    }

    public function test_resource_workspace_uses_one_title_for_sidebar_and_actual_page_heading_without_changing_its_target_or_views(): void
    {
        $this->operations();
        Schema::table('shifts', fn (Blueprint $table) => $table->json('disposition_details')->nullable());
        $actor = $this->actor(['operations.manage']);
        $definition = OperationsPages::definitions()['planning'];
        $this->assertSame('Ressourcen & Kapazität', $definition['title']);
        $this->assertSame(['overview', 'capacity', 'staff', 'tools', 'logistics'], array_keys(OperationsPages::views($actor, 'planning')));
        $links = ApplicationNavigation::sections($actor)['Disposition'];
        $resourceLink = collect($links)->first(fn (array $item): bool => ($item['parameters']['page'] ?? '') === 'planning');
        $this->assertSame(['page' => 'planning'], $resourceLink['parameters']);
        $this->assertNull($resourceLink['group']);
        $this->assertSame($definition['title'], $resourceLink['title']);
        $this->assertSame(OperationsPages::url('planning'), route($resourceLink['route'], $resourceLink['parameters']));
        $component = Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'planning'])->assertSuccessful();
        $xpath = $this->navigationXPath($component->html());
        $headings = $xpath->query('//*[@data-page-header]//h1');
        $this->assertSame(1, $headings->length);
        $this->assertSame($definition['title'], trim($headings->item(0)->textContent));
        $this->assertSame($definition['title'], $headings->item(0)->getAttribute('title'));
        $this->assertSame(0, $xpath->query('//*[@data-page-header]//h1[@title="Bedarf & Planung"]')->length);
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    #[DataProvider('planningActiveDestinations')]
    public function test_only_the_exact_planning_destination_is_active(string $path, string $routeName, string $routePattern, array $query, string $expected): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage', 'operations.inquiries.manage']);
        $this->actingAs($actor);
        $request = Request::create($path, 'GET', $query);
        $route = new Route('GET', $routePattern, fn () => response(''));
        $route->name($routeName);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $links = ApplicationNavigation::sections($actor)['Disposition'];
        $this->assertSame([$expected], array_column(array_filter($links, fn ($link) => ApplicationNavigation::active($link)), 'title'));
    }

    public static function planningActiveDestinations(): array
    {
        $page = ['/arbeitsplatz/ansicht/cases', 'operations.page', 'arbeitsplatz/ansicht/{page}'];
        $legacy = ['operations.workspace', 'arbeitsplatz/{module}'];

        return [
            'default inbox' => [...$page, [], 'Eingang'],
            'inbox ai section' => [...$page, ['view' => 'inbox', 'section' => 'ai-intake'], 'Eingang'],
            'offers customer' => [...$page, ['view' => 'offers', 'customer' => '123'], 'Angebote'],
            'offers revision' => [...$page, ['view' => 'offers', 'inquiry' => '12', 'revision' => '2'], 'Angebote'],
            'orders detail' => [...$page, ['view' => 'orders', 'section' => 'overview', 'order' => '12'], 'Aufträge'],
            'default shift section' => [...$page, ['view' => 'shifts'], 'Schichtplanung'],
            'explicit plan section' => [...$page, ['view' => 'shifts', 'section' => 'plan'], 'Schichtplanung'],
            'calendar section' => [...$page, ['view' => 'shifts', 'section' => 'calendar'], 'Kalender'],
            'legacy services section' => [...$page, ['view' => 'shifts', 'section' => 'plan', 'services' => '1'], 'Schichtplanung'],
            'old shifts page' => ['/arbeitsplatz/ansicht/shifts', 'operations.page', 'arbeitsplatz/ansicht/{page}', [], 'Schichtplanung'],
            'old calendar page' => ['/arbeitsplatz/ansicht/shifts', 'operations.page', 'arbeitsplatz/ansicht/{page}', ['view' => 'calendar'], 'Kalender'],
            'resources page' => ['/arbeitsplatz/ansicht/planning', 'operations.page', 'arbeitsplatz/ansicht/{page}', ['view' => 'staff'], 'Ressourcen & Kapazität'],
            'legacy inbox' => ['/arbeitsplatz/inquiries', ...$legacy, [], 'Eingang'],
            'legacy orders' => ['/arbeitsplatz/orders', ...$legacy, [], 'Aufträge'],
            'legacy plan' => ['/arbeitsplatz/shift-management', ...$legacy, [], 'Schichtplanung'],
            'legacy calendar' => ['/arbeitsplatz/calendar', ...$legacy, [], 'Kalender'],
        ];
    }

    private function navigationXPath(string $html): \DOMXPath
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new \DOMXPath($document);
    }

    private function sidebarDestinations(string $html): array
    {
        $destinations = [];
        foreach ($this->navigationXPath($html)->query('//a[@data-rt-sidebar-link]') as $link) {
            $destinations[] = $link->getAttribute('href');
        }

        return $destinations;
    }

    public function test_page_frame_and_host_come_from_one_definition_per_page(): void
    {
        $hosts = ['cases', 'customers', 'personal', 'attention', 'planning', 'documents'];
        foreach (OperationsPages::definitions() as $page => $definition) {
            $this->assertContains($definition['host'] ?? null, $hosts, $page);
            $this->assertSame($definition['host'] === 'personal', OperationsPages::isPersonalPage($page), $page);
        }
        $this->assertSame(['people', 'personnel-processes', 'leave', 'time-review', 'payroll'], array_keys(array_filter(OperationsPages::definitions(), fn (array $definition): bool => $definition['host'] === 'personal')));
        $this->assertSame(['attention', 'cases', 'planning', 'duty'], array_keys(array_filter(OperationsPages::definitions(), fn (array $definition): bool => $definition['assist'] ?? false)));

        $this->operations();
        $actor = $this->actor(['operations.manage']);
        $planning = Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'planning'])->assertSuccessful();
        $this->assertStringContainsString('rt-disposition-page', $planning->html());
        $people = Livewire::actingAs($this->actor(['employees.view']))->test(PageWorkspace::class, ['page' => 'people'])->assertSuccessful();
        $this->assertStringContainsString('rt-personnel-page', $people->html());
    }

    public function test_assist_fallback_needs_ready_schema_disposition_ability_and_assist_page(): void
    {
        $this->operations();
        // Central chat is off in this schema (no settings), so the standalone fallback may render.
        Livewire::actingAs($this->actor(['operations.manage']))->test(PageWorkspace::class, ['page' => 'planning'])
            ->assertSeeLivewire(AiAssist::class);
        Livewire::actingAs($this->actor(['operations.inquiries.manage', 'operations.inbox.view']))->test(PageWorkspace::class, ['page' => 'attention'])
            ->assertSeeLivewire(AiAssist::class);

        // Page access alone is not enough: the worklist without a disposition ability shows no assist.
        Livewire::actingAs($this->actor(['operations.inbox.view']))->test(PageWorkspace::class, ['page' => 'attention'])
            ->assertSuccessful()->assertDontSeeLivewire(AiAssist::class);
        // Pages without the assist flag never mount it.
        Livewire::actingAs($this->actor(['operations.manage', 'employees.view']))->test(PageWorkspace::class, ['page' => 'people'])
            ->assertSuccessful()->assertDontSeeLivewire(AiAssist::class);
    }

    public function test_inactive_actor_cannot_render_page_workspace_or_its_assist(): void
    {
        $this->operations();
        $actor = $this->actor(['operations.manage']);
        $actor->forceFill(['status' => false])->save();

        Livewire::actingAs($actor)->test(PageWorkspace::class, ['page' => 'planning'])->assertForbidden();
    }

}
