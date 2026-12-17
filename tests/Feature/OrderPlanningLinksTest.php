<?php

namespace Tests\Feature;

use App\Livewire\Operations\Orders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Support\Operations\OperationsAccess;
use App\Support\Operations\OperationsPages;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class OrderPlanningLinksTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    protected User $admin;

    protected Order $order;

    protected Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        (require database_path('migrations/2026_07_18_000001_create_activity_log_table.php'))->up();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $customer = Customer::create(['company_name' => 'Planning Link Test', 'is_active' => true]);
        $this->order = Order::create([
            'customer_id' => $customer->id, 'title' => 'Auftragsbezogener Test',
            'service_type' => 'Tf', 'status' => 'confirmed', 'priority' => 'normal',
            'timezone' => 'Europe/Berlin', 'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(3), 'required_staff' => 1,
            'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
        $this->shift = Shift::create([
            'order_id' => $this->order->id, 'title' => 'Direkt erreichbarer Dienst',
            'role_name' => 'Tf', 'status' => 'draft', 'timezone' => 'Europe/Berlin',
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(8),
            'required_staff' => 1, 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
    }

    public function test_native_planning_links_keep_order_and_shift_context_without_mutation(): void
    {
        (require database_path('migrations/2026_09_15_190000_create_operations_workflow_tables.php'))->up();
        $this->assertTrue(OperationsAccess::ready());
        $this->assertPlanningLinks(null);
    }

    public function test_legacy_planning_links_use_existing_preview_routes(): void
    {
        $this->assertFalse(OperationsAccess::ready());
        $this->assertPlanningLinks('admin.operations.preview');
    }

    public function test_employee_without_planning_permission_cannot_open_orders(): void
    {
        $employee = User::factory()->create(['role' => 'staff', 'status' => true]);
        Livewire::actingAs($employee)->test(Orders::class)->assertForbidden();
    }

    private function assertPlanningLinks(?string $route): void
    {
        $orderBefore = $this->order->fresh()->getAttributes();
        $shiftBefore = $this->shift->fresh()->getAttributes();
        $component = Livewire::actingAs($this->admin)->test(Orders::class)
            ->call('openDetails', $this->order->id)
            ->assertSet('detailOpen', true)
            // Die Planungslinks stehen seit dem Detail-Panel (e007704a) in der Fußleiste „Verknüpfte Bereiche“;
            // seit Phase 6 ist das die Verweisleiste des gemeinsamen Panel-Fußes (links, Aktionen rechts).
            ->assertSeeHtml('class="rt-ops-panel__footer-links rt-service-detail-links" aria-label="Verknüpfte Bereiche"');

        foreach (['shift-management', 'calendar'] as $module) {
            $component->assertSeeHtml('href="'.e($this->planningUrl($route, $module, ['order' => $this->order->id])).'"');
        }
        $component->assertSeeHtml('href="'.e($this->planningUrl($route, 'shift-management', ['order' => $this->order->id, 'shift' => $this->shift->id])).'"');
        $this->assertSame($orderBefore, $this->order->fresh()->getAttributes());
        $this->assertSame($shiftBefore, $this->shift->fresh()->getAttributes());
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Shift::count());
    }

    /** Ohne Routenname (Schema bereit) zeigen die Links direkt auf die kanonische Seite. */
    private function planningUrl(?string $route, string $module, array $parameters): string
    {
        return $route === null
            ? OperationsPages::moduleUrl($module, $parameters)
            : route($route, ['module' => $module] + $parameters);
    }

    public function test_service_detail_uses_the_shared_window_scaffold_with_a_labelled_edit_action(): void
    {
        $html = Livewire::actingAs($this->admin)->test(Orders::class, [
            'initialOrderId' => $this->order->id, 'consolidated' => true, 'detailOnly' => true, 'embeddedDetail' => true,
        ])->html();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);

        // Kopf: Art als Kennwort, Titel, Kennzeile mit der Auftragsnummer, Status – als Aktion nur „Schließen“.
        $header = $xpath->query('//header[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__header--keyed ")]')->item(0);
        $this->assertNotNull($header);
        $class = fn (string $name): string => './/*[contains(concat(" ", normalize-space(@class), " "), " '.$name.' ")]';
        $this->assertSame('Leistung', trim($xpath->query($class('rt-ops-panel__eyebrow'), $header)->item(0)->textContent));
        $this->assertSame('Auftragsbezogener Test', trim($xpath->query($class('rt-ops-panel__title'), $header)->item(0)->textContent));
        $keyline = preg_replace('/\s+/', ' ', $xpath->query($class('rt-ops-panel__keyline'), $header)->item(0)->textContent);
        $this->assertStringContainsString($this->order->fresh()->order_number, $keyline);
        $this->assertStringContainsString('Planning Link Test', $keyline);
        $this->assertStringContainsString('1 Schicht', $keyline);
        $this->assertStringContainsString('Bestätigt', $xpath->query($class('rt-ops-panel__status'), $header)->item(0)->textContent);
        $this->assertSame(0, $xpath->query('.//*[@*[name()="wire:click"]]', $header)->length);
        $this->assertSame(1, $xpath->query('.//button[@data-dialog-close]', $header)->length);

        // Reiter als Linie mit Anzahl, ohne Symbole.
        $tabs = $xpath->query('//*[@role="tablist"]')->item(0);
        $this->assertNotNull($tabs);
        $this->assertSame(0, $xpath->query('.//i', $tabs)->length);
        $this->assertStringContainsString('rt-ops-panel__tabs--hint', $tabs->getAttribute('class'));

        // Fuß: Verweise links, „Schließen“ und der beschriftete Hauptknopf „Bearbeiten“ rechts.
        $footer = $xpath->query('//footer[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__footer--linked ")]')->item(0);
        $this->assertNotNull($footer);
        $links = $xpath->query('./nav[@aria-label="Verknüpfte Bereiche"]//a', $footer);
        $this->assertGreaterThanOrEqual(3, $links->length);
        $buttons = $xpath->query('./*[contains(concat(" ", normalize-space(@class), " "), " rt-ops-panel__footer-actions ")]//button', $footer);
        $edit = $buttons->item($buttons->length - 1);
        $this->assertTrue($edit->hasAttribute('data-service-detail-edit'));
        $this->assertSame('editOrder('.$this->order->id.')', $edit->getAttribute('wire:click'));
        $this->assertSame('Bearbeiten', trim($edit->textContent));
        $this->assertStringContainsString('rt-ui-button-primary', $edit->getAttribute('class'));
        $this->assertSame('Schließen', trim($buttons->item($buttons->length - 2)->textContent));
        // Eingebettet schließt der Klick die Hülle – die Hülle sitzt um den Knopf.
        $this->assertSame("\$dispatch('close')", $edit->parentNode->getAttribute('x-on:click'));

        // Leistungsart, Bedarf und Priorität standen als Fußnotiz und stehen jetzt über der Übersicht.
        $facts = $xpath->query('//*[@data-service-detail-facts]')->item(0);
        $this->assertNotNull($facts);
        $this->assertSame('Tf · Bedarf: 1 · Normal', trim($facts->textContent));
    }

    public function test_panel_building_blocks_stay_backward_compatible_without_the_new_slots(): void
    {
        // Ohne keyline/status/links rendern Kopf und Fuß wie vor Phase 6.
        $header = Blade::render('<x-operations.panel.header eyebrow="Art" title="Titel" subtitle="Unterzeile"><x-slot:meta>Eckdaten</x-slot:meta></x-operations.panel.header>');
        $this->assertStringNotContainsString('rt-ops-panel__header--keyed', $header);
        $this->assertStringNotContainsString('rt-ops-panel__keyrow', $header);
        $this->assertStringContainsString('<p class="rt-ops-panel__subtitle">Unterzeile</p>', $header);
        $this->assertStringContainsString('<div class="rt-ops-panel__meta">Eckdaten</div>', $header);

        $footer = Blade::render('<x-operations.panel.footer><x-slot:note>Hinweis</x-slot:note><b>Aktion</b></x-operations.panel.footer>');
        $this->assertStringNotContainsString('rt-ops-panel__footer--linked', $footer);
        $this->assertStringNotContainsString('rt-ops-panel__footer-actions', $footer);
        $this->assertStringContainsString('<p class="rt-ops-panel__footer-note">Hinweis</p>', $footer);

        $tabs = Blade::render('<x-operations.panel.tabs :tabs="[\'a\' => [\'label\' => \'A\']]" label="Reiter" id-prefix="t" />');
        $this->assertStringNotContainsString('rt-ops-panel__tabs--hint', $tabs);

        // Mit den neuen Slots: Kennzeile und Status im Kopf, Verweise links und Aktionen rechts im Fuß.
        $keyed = Blade::render('<x-operations.panel.header eyebrow="Art" title="Titel"><x-slot:keyline>Kennzeile</x-slot:keyline><x-slot:status>Stand</x-slot:status></x-operations.panel.header>');
        $this->assertStringContainsString('rt-ops-panel__header--keyed', $keyed);
        $this->assertStringContainsString('<div class="rt-ops-panel__keyline">Kennzeile</div>', $keyed);
        $this->assertStringContainsString('<div class="rt-ops-panel__status">Stand</div>', $keyed);

        $linked = Blade::render('<x-operations.panel.footer links-label="Verweise"><x-slot:links class="eigene-klasse"><a href="#">Ziel</a></x-slot:links><b>Aktion</b></x-operations.panel.footer>');
        $this->assertStringContainsString('<nav class="rt-ops-panel__footer-links eigene-klasse" aria-label="Verweise">', $linked);
        $this->assertStringContainsString('<div class="rt-ops-panel__footer-actions"><b>Aktion</b></div>', $linked);
        $this->assertStringNotContainsString('rt-ops-panel__footer-note', $linked);
    }
}
