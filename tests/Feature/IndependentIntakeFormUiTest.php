<?php

namespace Tests\Feature;

use App\Livewire\Operations\AiIntakeAssistant;
use App\Livewire\Operations\AiIntakeInbox;
use App\Livewire\Operations\InquiryInbox;
use App\Models\AiIntake;
use App\Models\Customer;
use App\Models\OperationAudit;
use App\Models\OperationInquiry;
use App\Models\User;
use App\Services\Operations\InquiryWorkflowService;
use App\Support\Operations\OperationsPages;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BuildsMinimalRailTimeSchema;
use Tests\TestCase;

class IndependentIntakeFormUiTest extends TestCase
{
    use BuildsMinimalRailTimeSchema;

    private User $actor;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMinimalRailTimeSchema();
        foreach (['2026_07_18_000001_create_activity_log_table.php', '2026_09_15_190000_create_operations_workflow_tables.php', '2026_09_17_180000_create_operations_planning_extensions.php', '2026_10_04_120000_create_workforce_personnel_foundations.php', '2026_10_04_121000_create_customer_workflow_extensions.php', '2026_10_04_122000_create_workforce_planning_tables.php', '2026_10_06_100000_create_planning_enhancements.php', '2026_10_06_103000_create_operations_attention_tables.php', '2026_10_07_010000_create_ai_disposition_intake.php', '2026_10_09_090000_create_staffing_automation_runs.php', '2026_10_09_100000_add_ai_customer_communication_controls.php', '2026_10_25_110000_add_manual_processing_mode_to_ai_intakes.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => true]);
        $this->customer = Customer::create(['company_name' => 'Synthetic form customer', 'is_active' => true]);
        $this->actingAs($this->actor);
        config(['view.compiled' => sys_get_temp_dir().'/railtime-independent-form-ui-'.getmypid()]);
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
    }

    private function source(): AiIntake
    {
        return AiIntake::create(['source_type' => 'email', 'title' => 'Synthetic unanalysed source', 'customer_id' => $this->customer->id, 'status' => 'received', 'source_revision' => 1, 'revision' => 1, 'supervising_user_id' => $this->actor->id]);
    }

    private function demand(): array
    {
        return ['title' => 'Synthetic service', 'starts_at' => '2027-05-13T08:00', 'ends_at' => '2027-05-13T16:00', 'timezone' => 'Europe/Berlin', 'location_name' => 'Hamburg', 'role_name' => 'Tf', 'required_staff' => 2, 'qualification_ids' => []];
    }

    private function assertUsableButton(string $html, string $action): void
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        foreach ($document->getElementsByTagName('button') as $button) {
            if ($button->getAttribute('wire:click') === $action) {
                $this->assertFalse($button->hasAttribute('disabled'), $action.' must be usable in the rendered UI.');

                return;
            }
        }
        $this->fail('Usable '.$action.' button is missing from the rendered UI.');
    }

    public function test_opening_source_stays_read_only_and_assist_is_explicit(): void
    {
        $source = $this->source();
        $component = Livewire::test(AiIntakeInbox::class, ['initialIntakeId' => $source->id, 'modalOnly' => true])
            ->assertSee('Position per Formular erfassen')->assertSee('Mit AI-Assist öffnen')
            ->assertDontSeeLivewire(AiIntakeAssistant::class);
        $this->assertSame('assisted', $source->fresh()->processing_mode);
        $this->assertSame(1, $source->fresh()->revision);
        $this->assertUsableButton($component->html(), 'addManualPosition');
        $this->assertUsableButton($component->html(), 'openAssist');
        $component->call('openAssist')->assertDispatched('open-ai-intake-panel', intakeId: $source->id, create: false, customerId: $this->customer->id)->assertSet('detailOpen', false);
        $this->assertSame('assisted', $source->fresh()->processing_mode);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_raw_source_can_be_saved_and_confirmed_as_native_inquiry_without_ai(): void
    {
        $source = $this->source();
        $component = Livewire::test(AiIntakeInbox::class, ['initialIntakeId' => $source->id, 'modalOnly' => true])
            ->call('addManualPosition')->assertSet('manualEditorOpen', true)
            ->set('proposalForm.demand', $this->demand())->call('saveManualPosition')->assertHasNoErrors()
            ->assertSee('Synthetic service');
        $proposalId = $source->proposals()->sole()->id;
        $this->assertUsableButton($component->html(), "confirmDrawerPosition('inquiry',{$proposalId})");
        $component->call('confirmDrawerPosition', 'inquiry', $proposalId)->assertHasNoErrors();
        $source->refresh();
        $this->assertSame('manual', $source->processing_mode);
        $this->assertNull($source->processed_source_revision);
        $this->assertDatabaseCount('operation_inquiries', 1);
        $inquiry = OperationInquiry::firstOrFail();
        $this->assertSame('verified', $inquiry->status);
        $this->assertNull($inquiry->order_id);
        $component->call('confirmManual')->assertHasNoErrors();
        $this->assertDatabaseCount('operation_inquiries', 1);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_raw_source_direct_path_creates_order_without_offer_or_customer_acceptance(): void
    {
        $source = $this->source();
        $component = Livewire::test(AiIntakeInbox::class, ['initialIntakeId' => $source->id, 'modalOnly' => true])
            ->call('addManualPosition')->set('proposalForm.demand', $this->demand())
            ->set('proposalForm.business_path', 'direct_order')->call('saveManualPosition')->assertHasNoErrors()
            ->assertSee('Direktauftrag annehmen')->call('confirmDrawerPosition', 'direct_order')->assertHasNoErrors();
        $inquiry = OperationInquiry::firstOrFail();
        $this->assertSame('converted', $inquiry->status);
        $this->assertNotNull($inquiry->order_id);
        $this->assertNull($inquiry->offer);
        $component->call('confirmManual')->assertHasNoErrors();
        $this->assertDatabaseCount('orders', 1);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_unsaved_source_form_blocks_assist_switch(): void
    {
        Livewire::test(AiIntakeInbox::class, ['initialIntakeId' => $this->source()->id, 'modalOnly' => true])
            ->call('addManualPosition')->set('proposalForm.demand.title', 'Unsaved position')
            ->call('openAssist')->assertHasErrors('intake')->assertNotDispatched('open-ai-intake-panel')
            ->assertSet('proposalForm.demand.title', 'Unsaved position');
    }

    public function test_native_inquiry_remains_provider_free_and_has_direct_order_action(): void
    {
        $form = $this->demand() + ['customer_id' => $this->customer->id, 'channel' => 'manual', 'original' => 'Synthetic direct instruction'];
        Livewire::test(InquiryInbox::class, ['modalOnly' => true])->set('form', $form)
            ->call('saveAndTakeDirectOrder')->assertHasNoErrors();
        $record = OperationInquiry::firstOrFail();
        $this->assertSame('converted', $record->status);
        $this->assertNotNull($record->order_id);
        $this->assertDatabaseCount('ai_intakes', 0);
        $this->assertNull($record->offer);
        $this->assertSame(0, OperationAudit::where('subject_type', 'OperationInquiry')->where('subject_id', $record->id)->whereIn('action', ['inquiry.offer', 'inquiry.accept'])->count());
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_verified_inquiry_footer_opens_its_own_offer_form_and_retains_direct_acceptance(): void
    {
        $service = app(InquiryWorkflowService::class);
        $record = $service->save(null, $this->demand() + ['customer_id' => $this->customer->id, 'channel' => 'manual', 'original' => 'Synthetic instruction'], $this->actor);
        $service->transition($record, $record->revision, 'verify', [], $this->actor);
        $component = Livewire::test(InquiryInbox::class, ['initialInquiryId' => $record->id, 'modalOnly' => true, 'consolidated' => true]);
        foreach (['overview', 'history'] as $section) {
            if ($section === 'history') {
                $component->call('setDetailSection', 'history');
            }
            $doc = new \DOMDocument;
            @$doc->loadHTML('<?xml encoding="UTF-8">'.$component->html());
            $xpath = new \DOMXPath($doc);
            // Im Seitenfenster trägt die Fußleiste (x-operations.panel.footer) die Kennung selbst.
            $footer = $xpath->query('//footer[@data-inquiry-workflow-footer] | //footer//*[@data-inquiry-workflow-footer]')->item(0);
            $this->assertNotNull($footer);
            $offer = $xpath->query('.//button[normalize-space(.)="Angebot anlegen"]', $footer)->item(0);
            $this->assertNotNull($offer);
            $this->assertSame('create', $doc->getElementById($offer->getAttribute('form'))->getAttribute('wire:submit'));
            $this->assertStringContainsString('Direktauftrag annehmen', $footer->textContent);
        }
        $component->call('takeDirectOrder')->assertHasNoErrors();
        $this->assertDatabaseCount('orders', 1);
        $this->assertNull($record->fresh()->offer);
    }

    public function test_native_inquiry_assist_uses_saved_context_and_neutral_form_links(): void
    {
        $record = app(InquiryWorkflowService::class)->save(null, $this->demand() + ['customer_id' => $this->customer->id, 'channel' => 'manual', 'original' => 'Synthetic instruction'], $this->actor, null);
        Livewire::test(InquiryInbox::class, ['initialInquiryId' => $record->id, 'modalOnly' => true])
            ->call('openAssist')->assertDispatched('open-inquiry-assist', inquiryId: $record->id, revision: $record->revision, customerId: $this->customer->id);
        $this->assertStringNotContainsString('assistant=', OperationsPages::intakeFormUrl(42, $this->customer->id));
        $this->assertStringContainsString('assistant=intake', OperationsPages::intakePanelUrl(42, $this->customer->id));
        $this->assertDatabaseCount('ai_intakes', 0);
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($document);
    }

    public function test_new_inquiry_form_has_sections_a_collapsed_time_zone_and_save_as_the_last_action(): void
    {
        $component = Livewire::test(InquiryInbox::class, ['modalOnly' => true])->call('create')->assertSee('Neue Anfrage');
        $xpath = $this->xpath($component->html());
        // „Neue Anfrage“ bleibt ein Dialog.
        $this->assertSame(0, $xpath->query('//*[@data-ops-panel]')->length);
        $form = $xpath->query('//form[@*[name()="wire:submit"]="save"]')->item(0);
        $this->assertNotNull($form);
        $legends = array_map(fn ($legend) => trim($legend->textContent), iterator_to_array($xpath->query('./fieldset/legend', $form)));
        $this->assertSame(['Anfrage', 'Kunde und Kontakt', 'Einsatz'], $legends);
        $timezone = './/*[@*[name()="wire:model"]="form.timezone"]';
        $this->assertSame(1, $xpath->query($timezone, $form)->length);
        $more = $xpath->query('.//details[contains(@class,"rt-employee-form__more")]['.$timezone.']', $form)->item(0);
        $this->assertNotNull($more);
        $this->assertFalse($more->hasAttribute('open'));
        $this->assertSame('Weitere Angaben · Europe/Berlin', trim($xpath->evaluate('string(./summary)', $more)));
        $buttons = iterator_to_array($xpath->query('//footer//*[@data-inquiry-workflow-footer]//button'));
        $this->assertSame(['Abbrechen', 'Speichern und Auftrag direkt annehmen', 'Speichern'], array_map(fn ($button) => trim($button->textContent), $buttons));
        $save = end($buttons);
        $this->assertSame('submit', $save->getAttribute('type'));
        $this->assertSame($form->getAttribute('id'), $save->getAttribute('form'));
        $this->assertStringContainsString('rt-ui-button-primary', $save->getAttribute('class'));
        $this->assertSame(1, $xpath->query('//footer//*[@data-inquiry-workflow-footer]//*[contains(concat(" ",normalize-space(@class)," ")," rt-ui-button-primary ")]')->length);

        // Ein Fehler am Feld klappt „Weitere Angaben“ auf.
        $component->set('form', $this->demand() + ['customer_id' => $this->customer->id, 'channel' => 'manual', 'original' => 'Synthetic instruction'])
            ->set('form.timezone', 'Keine/Zeitzone')->call('save')->assertHasErrors('timezone');
        $xpath = $this->xpath($component->html());
        $this->assertTrue($xpath->query('//details[contains(@class,"rt-employee-form__more")]['.$timezone.']')->item(0)->hasAttribute('open'));
        $this->assertDatabaseCount('operation_inquiries', 0);
    }

    public function test_inquiry_detail_uses_the_shared_panel_scaffold_and_edits_in_the_same_window(): void
    {
        $record = app(InquiryWorkflowService::class)->save(null, $this->demand() + ['customer_id' => $this->customer->id, 'channel' => 'manual', 'original' => 'Synthetic instruction'], $this->actor);
        $component = Livewire::test(InquiryInbox::class, ['initialInquiryId' => $record->id, 'modalOnly' => true]);
        $xpath = $this->xpath($component->html());
        $window = $xpath->query('//*[@data-ops-panel]/*[@data-fenster="anfrage" and @data-panel-mode="detail"]')->item(0);
        $this->assertNotNull($window);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"rt-modal-header")][.//*[normalize-space(.)="Anfrage"]]')->length);
        $header = $xpath->query('./header[contains(@class,"rt-ops-panel__header--keyed")]', $window)->item(0);
        $this->assertNotNull($header);
        $this->assertSame('Anfrage', trim($xpath->evaluate('string(.//*[contains(@class,"rt-ops-panel__eyebrow")])', $header)));
        $this->assertSame('Synthetic service', trim($xpath->evaluate('string(.//h2)', $header)));
        $keyline = $xpath->evaluate('string(.//*[contains(@class,"rt-ops-panel__keyline")])', $header);
        $this->assertStringContainsString($record->number, $keyline);
        $this->assertStringContainsString($this->customer->company_name, $keyline);
        $this->assertSame(1, $xpath->query('.//*[contains(@class,"rt-ops-panel__status")]//*[@data-state="new"]', $header)->length);
        // „Bearbeiten“ ist ein beschrifteter Knopf im Kopf.
        $this->assertSame('Bearbeiten', trim($xpath->evaluate('string(.//button[@data-inquiry-edit])', $header)));
        $tabs = iterator_to_array($xpath->query('./*[@role="tablist" and contains(@class,"rt-ops-panel__tabs--panel")]/*[@role="tab"]', $window));
        $this->assertSame(['Übersicht', 'Verlauf'], array_map(fn ($tab) => trim($xpath->evaluate('string(./span[1])', $tab)), $tabs));
        $this->assertSame('true', $tabs[0]->getAttribute('aria-selected'));
        $this->assertSame('tabpanel', $xpath->query('//*[@id="'.$tabs[0]->getAttribute('aria-controls').'"]')->item(0)->getAttribute('role'));
        // Fuß: Verweise links, „Schließen“ zuerst, die Hauptaktion des Bearbeitungsstands zuletzt.
        $footer = $xpath->query('./footer[@data-inquiry-workflow-footer and contains(@class,"rt-ops-panel__footer--linked")]', $window)->item(0);
        $this->assertNotNull($footer);
        $this->assertStringContainsString('Mit AI-Assist öffnen', $xpath->evaluate('string(./nav[contains(@class,"rt-ops-panel__footer-links")])', $footer));
        $actions = iterator_to_array($xpath->query('./*[contains(@class,"rt-ops-panel__footer-actions")]/*[self::button or self::a]', $footer));
        $this->assertSame('Schließen', trim($actions[0]->textContent));
        $last = end($actions);
        $this->assertSame('Bedarf bestätigen', trim($last->textContent));
        $this->assertStringContainsString('rt-ui-button-primary', $last->getAttribute('class'));

        // „Bearbeiten“ wechselt im selben Fenster in den Formularzustand; „Abbrechen“ führt zurück.
        $component->set('editing', true);
        $xpath = $this->xpath($component->html());
        $window = $xpath->query('//*[@data-ops-panel]/*[@data-fenster="anfrage" and @data-panel-mode="form"]')->item(0);
        $this->assertNotNull($window);
        $this->assertSame(1, $xpath->query('.//form[@*[name()="wire:submit"]="save"]/fieldset/legend[normalize-space(.)="Einsatz"]', $window)->length);
        $buttons = iterator_to_array($xpath->query('./footer[@data-inquiry-workflow-footer]//button', $window));
        $this->assertSame('select('.$record->id.')', $buttons[0]->getAttribute('wire:click'));
        $this->assertSame('Speichern', trim(end($buttons)->textContent));
        $this->assertStringContainsString('rt-ui-button-primary', end($buttons)->getAttribute('class'));
        $component->call('select', $record->id)->assertSet('editing', false)->assertSet('detailOpen', true);
    }
}
