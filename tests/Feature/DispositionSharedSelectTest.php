<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class DispositionSharedSelectTest extends TestCase
{
    public function test_select_variants_preserve_counts_selection_and_safe_action_binding(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.forms.select id="compact-status" variant="compact" value="review" action="setStatus" :counts="['review' => 2]" icon="far fa-filter" aria-label="Status">
                <option value="all">Alle</option><option value="review">Zu prüfen</option>
            </x-ui.forms.select>
            <x-ui.forms.select id="icon-status" variant="icon" value="all" icon="far fa-sliders-h" aria-label="Status filtern"><option value="all">Alle</option></x-ui.forms.select>
        BLADE);
        $this->assertSame(2, substr_count($html, 'data-rt-select-trigger'));
        $this->assertSame(2, substr_count($html, 'role="combobox"'));
        $this->assertSame(2, substr_count($html, 'data-select-open="false"'));
        $this->assertStringContainsString('data-rt-select-value="review"', $html);
        $this->assertStringContainsString('data-rt-select-counts="{&quot;review&quot;:2}"', $html);
        $this->assertStringContainsString('wire:target="setStatus"', $html);
        $this->assertStringContainsString('this.$wire.call(', $html);
        $invalid = Blade::render('<x-ui.forms.select id="unsafe-action" action="setStatus(1)"><option value="all">Alle</option></x-ui.forms.select>');
        $this->assertStringNotContainsString('this.$wire.call(', $invalid);
        $document = new \DOMDocument;
        @$document->loadHTML($invalid);
        $trigger = (new \DOMXPath($document))->query('//button[@id="unsafe-action"]')->item(0);
        $this->assertNotNull($trigger);
        $this->assertTrue($trigger->hasAttribute('disabled'));
    }

    public function test_required_fields_carry_a_star_and_forms_explain_it_once(): void
    {
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        $html = Blade::render(<<<'BLADE'
            <x-ui.forms.label for="a" value="Kunde" required />
            <x-ui.forms.label for="b" value="Leistungsart" />
            <x-operations.field label="Titel" model="form.title" required />
            <x-operations.field label="Notiz" model="form.note" />
            <x-operations.field label="Ort" model="form.place" :required="false" />
        BLADE);

        $this->assertSame(2, substr_count($html, '<span class="rt-ui-field-required" aria-hidden="true">*</span><span class="sr-only"> (Pflichtfeld)</span>'));
        $this->assertMatchesRegularExpression('/Kunde<span class="rt-ui-field-required"/', $html);
        $this->assertMatchesRegularExpression('/Titel<span class="rt-ui-field-required"/', $html);
        foreach (['Leistungsart', 'Notiz', 'Ort'] as $optional) {
            $this->assertDoesNotMatchRegularExpression('/'.$optional.'<span class="rt-ui-field-required"/', $html);
        }

        // Die Erklärung steht in Modal und Seitenpanel und erscheint nur bei vorhandenem Stern.
        $hint = '<p class="rt-ui-required-hint" data-required-hint><span aria-hidden="true">*</span> Pflichtfeld</p>';
        $this->assertStringContainsString($hint, file_get_contents(resource_path('views/components/operations/modal.blade.php')));
        $shift = file_get_contents(resource_path('views/livewire/operations/shift-management.blade.php'));
        $this->assertStringContainsString($hint, $shift);
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertMatchesRegularExpression('/\.rt-ui-required-hint \{\s*display: none;/', $css);
        $this->assertMatchesRegularExpression('/:is\(\.rt-ops, \.rt-ops-panel__body\):has\(\.rt-ui-field-required\) > \.rt-ui-required-hint \{\s*display: block;/', $css);

        // Was die Prüfung beim Speichern verlangt, ist im Formular gekennzeichnet.
        $orders = file_get_contents(resource_path('views/livewire/operations/orders.blade.php'));
        foreach (['order-customer' => 'Kunde', 'order-title' => 'Auftragstitel', 'order-start' => 'Beginn', 'order-end' => 'Ende', 'order-priority' => 'Priorität', 'order-required-staff' => 'Benötigte Mitarbeitende'] as $id => $label) {
            $this->assertStringContainsString('<x-ui.forms.label for="'.$id.'" value="'.$label.'" required />', $orders);
        }
        foreach (['order-service-type', 'order-location-name', 'order-description', 'order-notes'] as $id) {
            $this->assertDoesNotMatchRegularExpression('/<x-ui\.forms\.label for="'.$id.'"[^>]* required \/>/', $orders);
        }
        foreach (['shift-order' => 'Auftrag', 'shift-title' => 'Schichttitel', 'shift-role' => 'Rolle / Funktion', 'shift-required-staff' => 'Benötigte Mitarbeitende', 'shift-status' => 'Schichtstatus', 'shift-start' => 'Beginn', 'shift-end' => 'Ende'] as $id => $label) {
            $this->assertStringContainsString('<x-ui.forms.label for="'.$id.'" value="'.$label.'" required />', $shift);
        }
    }

    public function test_order_form_save_button_is_a_readable_primary_button(): void
    {
        $orders = file_get_contents(resource_path('views/livewire/operations/orders.blade.php'));
        $this->assertStringContainsString('<x-ui.buttons.button-basic mode="primary" type="button" wire:click="saveOrder"', $orders);

        $html = Blade::render('<x-ui.buttons.button-basic mode="primary" type="button" class="min-h-11 rounded-xl disabled:opacity-60">Speichern</x-ui.buttons.button-basic>');
        $this->assertStringContainsString('rt-ui-button-primary', $html);
        $this->assertStringContainsString('bg-rt-red', $html);
        $this->assertStringContainsString('text-white', $html);
        $this->assertStringNotContainsString('rt-ui-button-secondary', $html);
    }

    public function test_offer_quantities_drop_trailing_zeros(): void
    {
        $view = file_get_contents(resource_path('views/livewire/operations/commercial-offers.blade.php'));
        $this->assertStringContainsString("rtrim(rtrim(number_format(\$row['quantity_milli'] / 1000, 3, ',', '.'), '0'), ',')", $view);

        $format = fn (int $milli): string => Blade::render("{{ rtrim(rtrim(number_format(\$milli / 1000, 3, ',', '.'), '0'), ',') }}", ['milli' => $milli]);
        $this->assertSame('8', $format(8000));
        $this->assertSame('2,5', $format(2500));
        $this->assertSame('0,125', $format(125));
        $this->assertSame('10', $format(10000));
        $this->assertSame('1.200', $format(1200000));
        $this->assertSame('0', $format(0));
    }

    public function test_today_tile_in_the_calendar_day_list_is_not_filled(): void
    {
        $css = file_get_contents(resource_path('css/operations-calendar.css'));
        $this->assertStringContainsString('.rt-disposition--calendar .rt-calendar-agenda-day.is-today .rt-calendar-agenda-date { background: transparent; color: var(--calendar-accent); }', $css);
    }

    public function test_travel_and_partner_lists_explain_how_entries_arise(): void
    {
        $view = file_get_contents(resource_path('views/livewire/operations/service-fulfilment.blade.php'));
        $this->assertStringContainsString(':empty="$emptyText"', $view);
        $this->assertStringContainsString('Noch keine Reisen. Mitarbeitende beantragen Reisen in ihrem persönlichen Bereich unter „Reisen“', $view);
        $this->assertStringContainsString('Noch keine Reisen. Über „Neu“ beantragen Sie eine Reise', $view);
        $this->assertStringContainsString('Noch keine Partneranfragen. Über „Neu“ fragen Sie für eine Schicht einen Partner an', $view);
        $this->assertStringContainsString("\$search !== '' => 'Keine Treffer für diese Suche.'", $view);
    }


    public function test_disposition_forms_share_sections_the_footer_and_the_collapsed_timezone(): void
    {
        // Phase 6: ein Formularaufbau – Abschnitte mit Überschrift, Fuß mit „Abbrechen“ und „Speichern“ (Hauptknopf zuletzt).
        $orders = file_get_contents(resource_path('views/livewire/operations/orders.blade.php'));
        $this->assertSame(4, substr_count($orders, '<fieldset class="rt-fenster-form__section">'));
        foreach (['Auftrag', 'Zeitraum &amp; Umfang', 'Einsatzort', 'Beschreibung &amp; Hinweise'] as $legend) {
            $this->assertStringContainsString('<legend class="rt-fenster-form__legend">'.$legend, $orders);
        }
        // Die Reihenfolge der Felder bleibt: Kunde vor Beginn vor Einsatzort vor Beschreibung.
        $positions = array_map(fn (string $id): int => (int) strpos($orders, 'id="'.$id.'"'), ['order-customer', 'order-title', 'order-start', 'order-priority', 'order-location-name', 'order-country', 'order-description', 'order-notes']);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        $this->assertNotContains(0, $positions);

        $demands = file_get_contents(resource_path('views/livewire/operations/order-demands.blade.php'));
        $communications = file_get_contents(resource_path('views/livewire/operations/customer-communications.blade.php'));
        foreach (['orders' => $orders, 'demands' => $demands, 'communications' => $communications] as $name => $view) {
            $footer = substr($view, (int) strpos($view, 'footer'));
            $this->assertMatchesRegularExpression('/>Abbrechen<\/x-ui\.buttons\.button-basic>\s*<x-ui\.buttons\.button-basic[^>]*mode="primary"[^>]*>(?:(?!<\/x-ui\.buttons\.button-basic>).)*Speichern\s*<\/x-ui\.buttons\.button-basic>/s', $footer, $name);
        }
        $this->assertStringNotContainsString('Bedarf speichern', $demands);
        $this->assertStringNotContainsString('>Protokollieren<', $communications);

        // „Zeitzone“ steht eingeklappt unter „Weitere Angaben“ und klappt bei einem Fehler auf.
        foreach ([$demands, $communications] as $view) {
            $this->assertMatchesRegularExpression('/<details class="rt-fenster-more ops-full" @if\(\$errors->has\(\'form\.timezone\'\)[^\n]*\) open @endif>\s*<summary>Weitere Angaben <span>· \{\{ \$form\[\'timezone\'\] \?\? \'\' \}\}<\/span><\/summary>\s*<div class="rt-fenster-more__grid">\s*<x-operations\.field label="Zeitzone" model="form\.timezone" required/', $view);
            $this->assertSame(1, substr_count($view, 'label="Zeitzone"'));
        }
    }
}
