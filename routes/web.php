<?php

require __DIR__.'/employee-location-web.php';
require __DIR__.'/app-runtime-web.php';

\Illuminate\Support\Facades\Route::get('/operations/routing/tiles/{z}/{x}/{y}', \App\Http\Controllers\RoutingTileController::class)
    ->where(['z' => '[0-9]{1,2}', 'x' => '[0-9]{1,7}', 'y' => '[0-9]{1,7}'])
    ->middleware(['auth', 'throttle:600,1'])->name('operations.routing.tile');

use App\Http\Controllers\Admin\EmployeeProvisionPasswordController;
use App\Http\Controllers\Admin\MailDocumentController;
use App\Http\Controllers\Admin\MarketingCreativeController;
use App\Http\Controllers\Admin\MarketingCreativeTransferController;
use App\Http\Controllers\Admin\MarketingFileController;
use App\Http\Controllers\Admin\MarketingRenderController;
use App\Http\Controllers\Admin\MarketingVariantController;
use App\Http\Controllers\Admin\OutlookAddinDeploymentController;
use App\Http\Controllers\DesktopAppController;
use App\Http\Controllers\Admin\OutlookUniversalDiagnosticFixtureController;
use App\Http\Controllers\Admin\OutlookUniversalDraftController;
use App\Http\Controllers\Admin\PageBuilderPreviewController;
use App\Http\Controllers\Assistant\AssistantAudioInputTranscriptionController;
use App\Http\Controllers\Assistant\AssistantAudioOutputStreamController;
use App\Http\Controllers\Assistant\AssistantPageBuilderActionClaimController;
use App\Http\Controllers\Assistant\AssistantSpeechStatusController;
use App\Http\Controllers\Auth\InvitedRegistrationController;
use App\Http\Controllers\Calls\CallRecordingAcknowledgementController;
use App\Http\Controllers\Calls\CallRecordingPlaybackController;
use App\Http\Controllers\Calls\CallRingAckController;
use App\Http\Controllers\Calls\CallTokenController;
use App\Http\Controllers\CanonicalRouteRedirectController;
use App\Http\Controllers\ChatAttachmentController;
use App\Http\Controllers\ChatExportController;
use App\Http\Controllers\ChatLiveLocationController;
use App\Http\Controllers\CustomerLogoController;
use App\Http\Controllers\CustomerPortalAuthController;
use App\Http\Controllers\CustomerPortalDocumentController;
use App\Http\Controllers\CustomerProofAttachmentController;
use App\Http\Controllers\DeviceInventoryTemplateController;
use App\Http\Controllers\ManagedDocumentDownloadController;
use App\Http\Controllers\Operations\AiIntakeSourceController;
use App\Http\Controllers\OperationsEvidenceController;
use App\Http\Controllers\OperationsTravelReceiptController;
use App\Http\Controllers\OperationsWorkspaceRedirectController;
use App\Http\Controllers\OutlookAddin\DesktopPairingPageController;
use App\Http\Controllers\OutlookAddin\DesktopOutlookSetupController;
use App\Http\Controllers\OutlookAddin\OutlookAddinController;
use App\Http\Controllers\ProfileEmailTemplateController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PwaIconController;
use App\Http\Controllers\SupportAttachmentController;
use App\Http\Controllers\WagonListExportController;
use App\Http\Controllers\WagonListMediaController;
use App\Http\Controllers\Webhooks\LiveKitWebhookController;
use App\Http\Controllers\WelcomeIntroMediaController;
use App\Http\Controllers\WorkTimeCaptureController;
use App\Http\Middleware\CheckUserStatus;
use App\Http\Middleware\EnsureAssistantAccess;
use App\Http\Middleware\EnsureCustomerPortalAccess;
use App\Http\Middleware\LogActivity;
use App\Http\Middleware\RedirectAdminWagonList;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\MailDocumentEditor;
use App\Livewire\Admin\MailManagement;
use App\Livewire\Admin\UiLibrary;
use App\Livewire\Admin\Marketing\CreativeFiles as MarketingCreativeFiles;
use App\Livewire\Admin\Marketing\CreativesIndex as MarketingCreativesIndex;
use App\Livewire\Admin\OperationalPreview;
use App\Livewire\Admin\Settings;
use App\Livewire\Devices\DeviceDesktopClients;
use App\Livewire\Devices\DeviceSoftware;
use App\Livewire\Devices\DeviceEnrollmentSetup;
use App\Livewire\Devices\DeviceManagement;
use App\Livewire\Devices\MyDevices;
use App\Livewire\Employees\Index as EmployeesIndex;
use App\Livewire\Employees\Profile as EmployeeProfile;
use App\Livewire\Files\FileManager;
use App\Livewire\Files\ManagedDocuments;
use App\Livewire\HelpCenter;
use App\Livewire\ItSupport;
use App\Livewire\MessageBox;
use App\Livewire\Operations\PageWorkspace;
use App\Livewire\Operations\PersonalWorkspace;
use App\Livewire\Operations\WagonList;
use App\Livewire\SupportCases;
use App\Livewire\UserDashboard;
use App\Livewire\UserFiles;
use App\Models\MarketingCreative;
use App\Support\CustomerPortal\CustomerPortalScope;
use App\Support\Operations\OperationsNavigation;
use App\Support\Operations\OperationsPages;
use App\Support\Pwa\PwaIcon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])->withoutMiddleware(LogActivity::class)->group(function () {
    Route::post('/orte/suche', [\App\Http\Controllers\PlaceLookupController::class, 'search'])->name('places.search');
    Route::post('/orte/adresse', [\App\Http\Controllers\PlaceLookupController::class, 'reverse'])->name('places.reverse');
    Route::post('/orte/kartenpunkt', [\App\Http\Controllers\PlaceLookupController::class, 'resolve'])->name('places.resolve');
});

Route::get('/pwa-icons/{icon}', PwaIconController::class)
    ->whereIn('icon', array_keys(PwaIcon::DIMENSIONS))
    ->withoutMiddleware(LogActivity::class)
    ->name('pwa.icon');

Route::get('/terminal', function (Request $request) {
    abort_unless(config('operations.terminal_enabled', false), 404);
    abort_if(app()->environment('production') && ! $request->isSecure(), 400, 'HTTPS erforderlich.');

    return response()->view('operations.work-time-terminal')->header('Cache-Control', 'private, no-store');
})->middleware('throttle:60,1')->name('operations.terminal');

// Customer principals never share the employee invitation or default web guard.
Route::prefix('kundenportal')->withoutMiddleware([LogActivity::class, CheckUserStatus::class])->group(function () {
    $authController = CustomerPortalAuthController::class;
    Route::get('/anmelden', [$authController, 'showLogin'])->name('customer-portal.login');
    Route::post('/anmelden', [$authController, 'login'])->middleware('throttle:5,1')->name('customer-portal.login.store');
    Route::get('/einladung/{token}', [$authController, 'invitation'])->where('token', '[a-f0-9]{64}')->middleware('throttle:12,1')->name('customer-portal.invitation');
    Route::post('/einladung/{token}', [$authController, 'accept'])->where('token', '[a-f0-9]{64}')->middleware('throttle:6,1')->name('customer-portal.invitation.accept');
    Route::get('/passwort', [$authController, 'resetRequest'])->name('customer-portal.password.request');
    Route::post('/passwort', [$authController, 'requestReset'])->middleware('throttle:6,1')->name('customer-portal.password.email');
    Route::get('/passwort/{token}', [$authController, 'resetForm'])->where('token', '[a-f0-9]{64}')->middleware('throttle:12,1')->name('customer-portal.password.reset');
    Route::post('/passwort/{token}', [$authController, 'resetPassword'])->where('token', '[a-f0-9]{64}')->middleware('throttle:6,1')->name('customer-portal.password.update');
    Route::post('/abmelden', [$authController, 'logout'])->name('customer-portal.logout');

    Route::middleware(EnsureCustomerPortalAccess::class)->group(function () use ($authController) {
        Route::post('/orte/suche', [\App\Http\Controllers\PlaceLookupController::class, 'search'])->middleware('throttle:60,1')->name('customer-portal.places.search');
        Route::get('/', function () {
            $identity = Auth::guard('customer_portal')->user();
            $membership = app(CustomerPortalScope::class)->memberships($identity)->first();
            abort_unless($membership, 403);

            return redirect()->route('customer-portal.workspace', ['customer' => $membership->customer_id, 'section' => 'overview']);
        })->name('customer-portal.home');
        Route::get('/bestaetigung', [$authController, 'mfaChallenge'])->name('customer-portal.mfa');
        Route::post('/bestaetigung', [$authController, 'verifyMfa'])->middleware('throttle:5,1')->name('customer-portal.mfa.verify');
        Route::get('/sicherheit', [$authController, 'mfaSetup'])->name('customer-portal.mfa.setup');
        Route::post('/sicherheit/einrichten', [$authController, 'beginMfa'])->middleware('throttle:5,1')->name('customer-portal.mfa.begin');
        Route::post('/sicherheit/bestaetigen', [$authController, 'confirmMfa'])->middleware('throttle:5,1')->name('customer-portal.mfa.confirm');
        Route::post('/sicherheit/wiederherstellung', [$authController, 'recoveryCodes'])->middleware('throttle:5,1')->name('customer-portal.mfa.recovery');
        Route::post('/sicherheit/deaktivieren', [$authController, 'disableMfa'])->middleware('throttle:5,1')->name('customer-portal.mfa.disable');
        Route::get('/c/{customer}/dokumente/{publication}', [CustomerPortalDocumentController::class, 'download'])->whereNumber(['customer', 'publication'])->name('customer-portal.document.download');
        Route::get('/c/{customer}/anlagen/{attachment}', [CustomerPortalDocumentController::class, 'attachment'])->whereNumber(['customer', 'attachment'])->name('customer-portal.attachment.download');
        Route::get('/c/{customer}/export', [CustomerPortalDocumentController::class, 'report'])->whereNumber('customer')->name('customer-portal.report');
        Route::get('/c/{customer}/bericht', [CustomerPortalDocumentController::class, 'printReport'])->whereNumber('customer')->name('customer-portal.report.print');
        Route::get('/c/{customer}/firmenlogo', [CustomerLogoController::class, 'portal'])->whereNumber('customer')->middleware('throttle:600,1')->name('customer-portal.logo');
        Route::get('/c/{customer}/{section?}', App\Livewire\CustomerPortal\Workspace::class)->whereNumber('customer')->where('section', 'overview|requests|orders|calendar|offers|proofs|documents|messages|reports|profile')->name('customer-portal.workspace');
    });
});

// Oeffentliche, geheimnisfreie Office-Add-in-Oberflaechen. Authentifiziert
// wird ausschliesslich der persoenliche API-Abruf per Microsoft Entra NAA.
Route::get('/outlook-addin/config.json', [OutlookAddinController::class, 'config'])
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.config');
Route::get('/outlook-addin/taskpane', [OutlookAddinController::class, 'taskpane'])
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.taskpane');
Route::get('/outlook-addin/runtime', [OutlookAddinController::class, 'runtime'])
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.runtime');
Route::get('/outlook-addin/{bundle}.js', [OutlookAddinController::class, 'bundle'])
    ->whereIn('bundle', ['runtime', 'taskpane'])
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.bundle');
Route::get('/outlook-addin/assets/icon-{size}.png', [OutlookAddinController::class, 'icon'])
    ->whereNumber('size')
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.icon');
Route::get('/.well-known/microsoft-officeaddins-allowed.json', [OutlookAddinController::class, 'allowed'])
    ->withoutMiddleware(LogActivity::class)
    ->name('outlook-addin.allowed');
// Brücke vom Add-in zur RailTime-App (railtime-client://pair). Verrät nichts und verbraucht nichts.
Route::get('/outlook-addin/geraet-koppeln/{nonce}', DesktopPairingPageController::class)
    ->where('nonce', '[A-Za-z0-9_-]{43}')
    ->withoutMiddleware(LogActivity::class)
    ->middleware('throttle:30,1')
    ->name('outlook-addin.desktop-pairing');
Route::middleware('throttle:30,1,outlook-desktop-setup-browser')->withoutMiddleware(LogActivity::class)->group(function () {
    Route::get('/railtime-app/outlook/{pairing}/setup', [DesktopOutlookSetupController::class, 'start'])
        ->whereUuid('pairing')->name('desktop-app.outlook-start');
    Route::post('/railtime-app/outlook/{pairing}/download', [DesktopOutlookSetupController::class, 'download'])
        ->whereUuid('pairing')->name('desktop-app.outlook-download');
    Route::get('/railtime-app/outlook/verbinden/{challenge}', [DesktopOutlookSetupController::class, 'resume'])
        ->where('challenge', '[a-f0-9]{64}')->name('desktop-app.outlook-resume');
});

// Legacy-Pfad fuer bereits installierte Manifeste/Service Worker. Auf Servern,
// die physische Unterordner vor Laravel abfangen, zeigt die Anwendung selbst
// ausschliesslich auf den kanonischen /pwa-icons-Pfad oben.
Route::get('/icons/{icon}', PwaIconController::class)
    ->whereIn('icon', array_keys(PwaIcon::DIMENSIONS))
    ->withoutMiddleware(LogActivity::class)
    ->name('pwa.icon.legacy');

Route::get('/', function () {
    if (auth()->check()) {
        if (auth()->user()->usesPersonalWorkspaceAsHome()) {
            return redirect()->route('operations.mine', request()->query());
        }

        return auth()->user()->usesAdminLayout()
            ? redirect()->route('admin.dashboard')
            : redirect()->route('dashboard');
    }

    return redirect()->route('login');
})->name('home');

Route::get('/locale/{locale}', function (Request $request, string $locale) {
    if (in_array($locale, config('app.supported_locales', []), true)) {
        session(['locale' => $locale]);

        if ($user = $request->user()) {
            $user->forceFill(['locale' => $locale])->save();
        }
    }

    return redirect()->back();
})->name('locale.switch');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');

    Route::get('/mitarbeiter-einladung/{token}', [\App\Http\Controllers\Auth\EmployeeAccountInvitationController::class, 'create'])
        ->middleware(['signed', 'throttle:12,1'])->name('employee-invitation.create');
    Route::post('/mitarbeiter-einladung/{token}', [\App\Http\Controllers\Auth\EmployeeAccountInvitationController::class, 'store'])
        ->middleware(['signed', 'throttle:6,1'])->name('employee-invitation.store');

    // Registrierung nur per Einladung aus dem Adminbereich
    Route::get('/einladung/{token}', [InvitedRegistrationController::class, 'create'])
        ->name('invitation.register');
    Route::post('/einladung/{token}', [InvitedRegistrationController::class, 'store'])
        ->name('invitation.register.store');

    Route::get('/administrator/login', function (Request $request) {
        $request->session()->put('url.intended', route('admin.dashboard'));

        return view('auth.admin-login');
    })->name('admin.login');

    Route::view('/administrator/forgot-password', 'auth.forgot-password')->name('password.request');

    Route::get('/administrator/reset-password/{token}', function (Request $request, string $token) {
        return view('auth.reset-password', ['request' => $request]);
    })->name('password.reset');

    // Fortify registriert bei 'views' => false keine GET-View-Routen;
    // ohne diese Route wuerde ein Login mit aktivierter 2FA in einer
    // RouteNotFoundException enden.
    Route::view('/two-factor-challenge', 'auth.two-factor-challenge')->name('two-factor.login');
});

Route::view('/user/confirm-password', 'auth.confirm-password')
    ->middleware(['auth:sanctum', config('jetstream.auth_session')])
    ->name('password.confirm');

// Die Auth-Views sind in Fortify bewusst deaktiviert. Verify- und Resend-
// Endpunkt kommen aus Fortify; die bestehende Hinweisansicht registrieren wir
// deshalb selbst und ohne `verified`, damit keine Redirect-Schleife entsteht.
Route::view('/email/verify', 'auth.verify-email')
    ->middleware(['auth:sanctum', 'auth.status', config('jetstream.auth_session')])
    ->name('verification.notice');

Route::middleware(['auth:sanctum', 'auth.status', config('jetstream.auth_session'), 'verified'])->group(function () {
    Route::get('/onboarding/media/{module}/{asset}', WelcomeIntroMediaController::class)
        ->where('module', '[a-z0-9-]+')
        ->where('asset', 'video|poster|captions-de|captions-en')
        ->withoutMiddleware(LogActivity::class)
        ->name('welcome-intro.media');
    Route::post('/assistant/audio-input/transcribe', AssistantAudioInputTranscriptionController::class)
        ->middleware(EnsureAssistantAccess::class.':assistant-stt')
        ->name('assistant.audio-input.transcribe');
    Route::post('/assistant/audio-output/stream', AssistantAudioOutputStreamController::class)
        ->middleware(EnsureAssistantAccess::class.':assistant-tts')
        ->name('assistant.audio-output.stream');
    Route::get('/assistant/speech/status', AssistantSpeechStatusController::class)
        ->name('assistant.speech.status');
    Route::post('/assistant/pagebuilder-actions/claim', AssistantPageBuilderActionClaimController::class)
        ->middleware(EnsureAssistantAccess::class.':assistant-pagebuilder-actions')
        ->name('assistant.pagebuilder-actions.claim');
    Route::get('/dashboard', UserDashboard::class)->name('dashboard');
    Route::post('/operations/timeline/read', \App\Http\Controllers\Operations\StaffTimelineReadController::class)
        ->withoutMiddleware(LogActivity::class)->name('operations.timeline.read');

    Route::get('/mein-arbeitstag', PersonalWorkspace::class)->name('operations.mine');
    Route::get('/kundenportal-pruefung/anlagen/{id}', [CustomerPortalDocumentController::class, 'managerAttachment'])->whereNumber('id')->middleware('throttle:30,1')->name('customer-portal.manager.attachment');
    Route::get('/kunden/{customer}/firmenlogo', [CustomerLogoController::class, 'internal'])->whereNumber('customer')->middleware('throttle:600,1')->name('operations.customers.logo');
    Route::get('/kundenportal-pruefung/dokumente/{id}', [CustomerPortalDocumentController::class, 'managerDocument'])->whereNumber('id')->middleware('throttle:30,1')->name('customer-portal.manager.document');
    Route::get('/dienste/{duty}/dienstnachweis', \App\Livewire\Operations\ShiftDutyProof::class)
        ->whereUuid('duty')->name('operations.duty-proof');
    Route::post('/leistungsnachweise/{proof}/wagenliste', [WagonListExportController::class, 'attach'])
        ->whereNumber('proof')->middleware('throttle:30,1')->name('operations.proofs.wagon');
    Route::get('/leistungsnachweise/{id}/anlagen/{attachment}', CustomerProofAttachmentController::class)
        ->whereNumber('id')->whereUuid('attachment')->middleware('throttle:30,1')->name('operations.proofs.attachment');
    Route::get('/ai-annahme/anlagen/{id}', [AiIntakeSourceController::class, 'attachment'])->whereNumber('id')->middleware('throttle:30,1')->name('operations.ai-intake.attachment');
    Route::get('/ai-annahme/original/{id}', [AiIntakeSourceController::class, 'original'])->whereNumber('id')->middleware('throttle:30,1')->name('operations.ai-intake.original');
    Route::get('/reisen/{id}/belege/{receipt}', OperationsTravelReceiptController::class)
        ->whereNumber('id')->whereUuid('receipt')->middleware('throttle:30,1')->name('operations.travel.receipt');
    Route::post('/mein-arbeitstag/zeiten/bootstrap', [WorkTimeCaptureController::class, 'bootstrap'])
        ->middleware('throttle:30,1')->name('operations.capture.bootstrap');
    Route::post('/mein-arbeitstag/zeiten/sync', [WorkTimeCaptureController::class, 'sync'])
        ->middleware('throttle:60,1')->name('operations.capture.sync');
    Route::get('/arbeitsplatz/ansicht/{page}', PageWorkspace::class)
        ->whereIn('page', array_keys(OperationsPages::definitions()))->name('operations.page');
    Route::get('/arbeitsplatz/{module}', OperationsWorkspaceRedirectController::class)
        ->whereIn('module', array_keys(OperationsNavigation::modules()))->name('operations.workspace');
    Route::get('/nachweise/{id}/download', OperationsEvidenceController::class)
        ->whereNumber('id')->middleware('throttle:30,1')->name('operations.evidence');
    Route::get('/employees', EmployeesIndex::class)->name('employees.index');
    Route::get('/employees/{userId}', EmployeeProfile::class)->name('employees.show');
    // Die neutrale Route bleibt fuer delegierte Verwaltungs-/Teamrechte
    // erreichbar. Jede Livewire-Aktion prueft ihr konkretes Device-Gate erneut.
    Route::get('/geraete', DeviceManagement::class)->name('devices.index');
    Route::get('/geraete/desktop-clients', DeviceDesktopClients::class)->name('devices.desktop-clients');
    Route::get('/geraete/software', DeviceSoftware::class)->name('devices.software');
    Route::get('/geraete/import-vorlage.csv', DeviceInventoryTemplateController::class)
        ->name('devices.import-template');
    Route::get('/meine-geraete', MyDevices::class)->name('devices.mine');
    Route::get('/railtime-app', [DesktopAppController::class, 'install'])->name('desktop-app.install');
    Route::get('/railtime-app/download', [DesktopAppController::class, 'download'])->middleware('throttle:10,1')->name('desktop-app.download');
    Route::get('/geraete/einrichten/{token}', DeviceEnrollmentSetup::class)
        ->where('token', '[A-Za-z0-9_-]{40,128}')
        ->middleware('throttle:10,1')
        ->name('devices.enrollment');
    Route::get('/betrieb/wagenliste', WagonList::class)
        ->middleware(RedirectAdminWagonList::class)
        ->name('operations.wagon-list');
    Route::post('/betrieb/wagenliste/export', WagonListExportController::class)
        ->name('operations.wagon-list.export');
    Route::post('/betrieb/wagenliste/medien', WagonListMediaController::class)
        ->middleware('throttle:30,1')
        ->name('operations.wagon-list.media');
    Route::get('/files', UserFiles::class)->name('files');
    Route::get('/files/verbindlich/{managedDocument}', ManagedDocumentDownloadController::class)
        ->name('managed-documents.download');
    Route::get('/messages', MessageBox::class)->name('messages');
    // Chat steht ALLEN angemeldeten Benutzern offen (Admin- wie Nutzerbereich).
    Route::get('/chat', \App\Livewire\CommunicationPage::class)->name('chat');
    Route::get('/chat/live-locations/active', [ChatLiveLocationController::class, 'active'])
        ->middleware('throttle:chat-live-location-sync')
        ->name('chat.live-locations.active');
    Route::post('/chat/{chat}/live-locations', [ChatLiveLocationController::class, 'store'])
        ->whereNumber('chat')
        ->middleware('throttle:chat-live-location-start')
        ->name('chat.live-locations.store');
    Route::patch('/chat/live-locations/{liveLocation:uuid}', [ChatLiveLocationController::class, 'update'])
        ->middleware('throttle:chat-live-location-sync')
        ->name('chat.live-locations.update');
    Route::delete('/chat/live-locations/{liveLocation:uuid}', [ChatLiveLocationController::class, 'destroy'])
        ->middleware('throttle:chat-live-location-sync')
        ->name('chat.live-locations.destroy');
    Route::delete('/chat/live-locations/{liveLocation:uuid}/profile-history', [ChatLiveLocationController::class, 'withdrawProfileHistory'])
        ->middleware('throttle:chat-live-location-sync')
        ->name('chat.live-locations.profile-history.destroy');
    // Videoanrufe: Anruf-Fenster + Token-Ausgabe (Token immer frisch per fetch,
    // nie im Livewire-Snapshot – siehe LIVEKIT_INTEGRATION_PLAN.md).
    // Uebersichten: Anrufverlauf und offene Besprechungsraeume. Muessen VOR
    // der {room:uuid}-Route stehen, damit /calls nicht als UUID gelesen wird.
    Route::get('/calls', \App\Livewire\CommunicationPage::class)->name('calls.index');
    Route::get('/meetings', \App\Livewire\CommunicationPage::class)->name('meetings');
    Route::get('/calls/{room:uuid}/history', \App\Livewire\CommunicationPage::class)->name('calls.history');
    Route::get('/calls/{room:uuid}', \App\Livewire\CommunicationPage::class)->name('calls.window');
    Route::post('/calls/{room:uuid}/token', [CallTokenController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('calls.token');
    Route::post('/calls/recording/acknowledge', CallRecordingAcknowledgementController::class)
        ->middleware('throttle:10,1')
        ->name('calls.recording.acknowledge');
    Route::get('/calls/{room:uuid}/recordings/{recording:uuid}/play', CallRecordingPlaybackController::class)
        ->middleware('throttle:30,1')
        ->name('calls.recording.play');
    Route::get('/chat/{chat}/export', ChatExportController::class)
        ->whereNumber('chat')
        ->middleware('throttle:30,1')
        ->name('chat.export');
    Route::get('/help', HelpCenter::class)->name('help');
    Route::get('/support', ItSupport::class)->name('support');
    Route::get('/support/faelle', SupportCases::class)->name('support.cases');
    Route::get('/support/anhaenge/{attachment}', SupportAttachmentController::class)->whereUuid('attachment')->name('support.attachment');
    Route::post('/geraete/mitarbeiter-bereitstellung/{provision}/startkennwort', EmployeeProvisionPasswordController::class)
        ->whereNumber('provision')->middleware(['password.confirm', 'throttle:5,1'])->name('devices.provision.password');
    Route::prefix('settings/push')
        ->name('push.')
        ->middleware('throttle:push-subscriptions')
        ->group(function (): void {
            Route::get('/status', [PushSubscriptionController::class, 'status'])->name('status');
            Route::post('/subscriptions', [PushSubscriptionController::class, 'store'])->name('subscriptions.store');
            Route::delete('/subscriptions', [PushSubscriptionController::class, 'destroy'])->name('subscriptions.destroy');
            Route::patch('/preferences', [PushSubscriptionController::class, 'updatePreferences'])->name('preferences.update');
            Route::post('/test', [PushSubscriptionController::class, 'test'])
                ->withoutMiddleware('throttle:push-subscriptions')
                ->middleware('throttle:push-test')
                ->name('test');
        });
    Route::get('/chat/files/{file}', ChatAttachmentController::class)
        ->name('chat.attachments');
    // Personalisierte E-Mail-Vorlagen/Signaturen als eigenstaendiger Bereich.
    Route::view('/email-templates', 'email-templates.index')->name('email-templates.index');
    Route::get('/email-templates/signature/copy', [ProfileEmailTemplateController::class, 'signatureCopy'])
        ->name('email-templates.signature-copy');
    Route::get('/email-templates/{template}/download', ProfileEmailTemplateController::class)
        ->name('email-templates.download');
    Route::get('/email-templates/{template}/preview', [ProfileEmailTemplateController::class, 'preview'])
        ->name('email-templates.preview');
});

Route::middleware(['auth:sanctum', 'auth.status', config('jetstream.auth_session'), 'verified', 'role:admin'])
    ->prefix('administrator')
    ->name('admin.')
    ->group(function () {
        Route::get('/', Dashboard::class)->name('dashboard');
        // Alt-Adressen: 301 auf die kanonische Route, Querystring bleibt
        // erhalten. Die alten Routennamen bleiben als Sicherheitsnetz.
        Route::get('/index', CanonicalRouteRedirectController::class)
            ->defaults('canonical', 'admin.dashboard')->name('index');
        Route::get('/betrieb/{module}', OperationalPreview::class)
            ->where('module', 'orders|shift-management|calendar|customers')
            ->name('operations.preview');
        Route::get('/betrieb/wagenliste', WagonList::class)->name('operations.wagon-list');
        Route::post('/betrieb/wagenliste/export', WagonListExportController::class)
            ->name('operations.wagon-list.export');
        Route::post('/betrieb/wagenliste/medien', WagonListMediaController::class)
            ->middleware('throttle:30,1')
            ->name('operations.wagon-list.media');
        Route::get('/settings', Settings::class)->name('settings');
        Route::get('/employees', CanonicalRouteRedirectController::class)
            ->defaults('canonical', 'employees.index')->name('employees');
        Route::get('/user/{userId}', CanonicalRouteRedirectController::class)
            ->defaults('canonical', 'employees.show')->name('user-profile');
        Route::get('/geraete', DeviceManagement::class)->name('devices');
        Route::get('/files', FileManager::class)->name('files');
        Route::get('/files/verbindlich', ManagedDocuments::class)->name('managed-documents');
        Route::get('/mails', MailManagement::class)->name('mail-management');
        // Admin Dev Tools: Ueberblick ueber die Blade-Bausteine (nur lesend).
        Route::get('/dev-tools/ui-bibliothek', UiLibrary::class)->name('dev-tools.ui-library');
        Route::get('/mail-vorlagen', MailDocumentEditor::class)->name('mail-documents.editor');
        Route::get('/mail-vorlagen/u2e-entwurf', OutlookUniversalDraftController::class)
            ->middleware('throttle:60,1')
            ->name('mail-documents.u2e-draft');
        Route::get('/mail-vorlagen/u2e-fixture/{user}/{fixture}', OutlookUniversalDiagnosticFixtureController::class)
            ->whereNumber('user')->where('fixture', '[0-9a-f]{32}')
            ->middleware('throttle:60,1')->name('mail-documents.u2e-fixture');
        Route::get('/mail-vorlagen/import', [MailDocumentController::class, 'draftImportPage'])
            ->name('mail-documents.import-page');
        Route::get('/mail-vorlagen/outlook/manifest.xml', [OutlookAddinDeploymentController::class, 'manifest'])
            ->withoutMiddleware('role:admin')
            ->name('outlook-addin.manifest');
        Route::get('/mail-vorlagen/outlook/bereitstellung.zip', [OutlookAddinDeploymentController::class, 'package'])
            ->withoutMiddleware('role:admin')
            ->name('outlook-addin.package');
        // Speichern und Veroeffentlichen antworten mit JSON. role:admin ist
        // dafuer abgeschaltet, weil RoleMiddleware bei falscher Rolle
        // weiterleitet statt 403 zu liefern — im Editor kaeme sonst eine
        // HTML-Seite als vermeintliche JSON-Antwort an. Die Pruefung steht
        // stattdessen ausdruecklich im Controller.
        Route::withoutMiddleware('role:admin')->group(function (): void {
            Route::post('/mail-vorlagen/importieren', [MailDocumentController::class, 'import'])
                ->middleware('throttle:20,1')
                ->name('mail-documents.import');
            Route::post('/mail-vorlagen/{document}/entwurf-importieren', [MailDocumentController::class, 'importDraft'])
                ->whereUuid('document')
                ->middleware('throttle:20,1')
                ->name('mail-documents.draft-import');
            Route::get('/mail-vorlagen/{document}/vorschau', [PageBuilderPreviewController::class, 'mail'])
                ->whereUuid('document')
                ->middleware('throttle:180,1')
                ->name('mail-documents.preview');
            Route::post('/mail-vorlagen/{document}/versandvorschau', [MailDocumentController::class, 'deliveryPreview'])
                ->whereUuid('document')
                ->middleware('throttle:60,1')
                ->name('mail-documents.delivery-preview');
            Route::put('/mail-vorlagen/{document}', [MailDocumentController::class, 'update'])
                ->whereUuid('document')
                ->middleware('throttle:120,1')
                ->name('mail-documents.update');
            Route::post('/mail-vorlagen/{document}/code-pruefen', [MailDocumentController::class, 'validateCode'])
                ->whereUuid('document')
                ->middleware('throttle:60,1')
                ->name('mail-documents.validate-code');
            Route::post('/mail-vorlagen/{document}/veroeffentlichen', [MailDocumentController::class, 'publish'])
                ->whereUuid('document')
                ->middleware('throttle:30,1')
                ->name('mail-documents.publish');
            Route::post('/mail-vorlagen/{document}/testmail', [MailDocumentController::class, 'testMail'])
                ->whereUuid('document')
                ->middleware('throttle:10,1')
                ->name('mail-documents.test-mail');
            Route::post('/mail-vorlagen/{document}/versionen/{version}/wiederherstellen', [MailDocumentController::class, 'restoreVersion'])
                ->whereUuid(['document', 'version'])
                ->middleware('throttle:30,1')
                ->name('mail-documents.versions.restore');
            Route::delete('/mail-vorlagen/{document}/versionen/{version}', [MailDocumentController::class, 'deleteVersion'])
                ->whereUuid(['document', 'version'])
                ->middleware('throttle:30,1')
                ->name('mail-documents.versions.destroy');
            Route::post('/mail-vorlagen/{document}/designs', [MailDocumentController::class, 'createDesignSlot'])
                ->whereUuid('document')
                ->middleware('throttle:30,1')
                ->name('mail-documents.slots.store');
            Route::patch('/mail-vorlagen/{document}/design', [MailDocumentController::class, 'renameDesignSlot'])
                ->whereUuid('document')
                ->middleware('throttle:60,1')
                ->name('mail-documents.slots.update');
            Route::delete('/mail-vorlagen/{document}/design', [MailDocumentController::class, 'deleteDesignSlot'])
                ->whereUuid('document')
                ->middleware('throttle:30,1')
                ->name('mail-documents.slots.destroy');
        });
        Route::withoutMiddleware('role:admin')->group(function (): void {
            Route::get('/marketing/motive', MarketingCreativesIndex::class)
                ->name('marketing.creatives.index');
            Route::get('/marketing/motive/{creative}/dateien', MarketingCreativeFiles::class)
                ->whereUuid('creative')
                ->name('marketing.creatives.files');
            Route::get('/marketing/motive/{creative}/bearbeiten', function (Request $request, MarketingCreative $creative) {
                abort_unless($request->user()?->isAdmin(), 403);

                return redirect()->route('admin.marketing.creatives.files', ['creative' => $creative]);
            })
                ->whereUuid('creative')
                ->name('marketing.creatives.editor');
            Route::post('/marketing/motive', [MarketingCreativeController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.store');
            Route::post('/marketing/motive/importieren', [MarketingCreativeTransferController::class, 'import'])
                ->middleware('throttle:10,1')
                ->name('marketing.creatives.import');
            Route::get('/marketing/motive/{creative}/vorschau/{format}', [PageBuilderPreviewController::class, 'marketing'])
                ->whereUuid('creative')
                ->whereIn('format', ['story', 'post', 'web'])
                ->middleware('throttle:180,1')
                ->name('marketing.creatives.preview');
            Route::patch('/marketing/motive/{creative}', [MarketingCreativeController::class, 'update'])
                ->whereUuid('creative')
                ->middleware('throttle:120,1')
                ->name('marketing.creatives.update');
            Route::post('/marketing/motive/{creative}/redesign', [MarketingCreativeController::class, 'redesign'])
                ->whereUuid('creative')
                ->middleware('throttle:20,1')
                ->name('marketing.creatives.redesign');
            Route::post('/marketing/motive/{creative}/duplizieren', [MarketingCreativeController::class, 'duplicate'])
                ->whereUuid('creative')
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.duplicate');
            Route::get('/marketing/motive/{creative}/exportieren', [MarketingCreativeTransferController::class, 'export'])
                ->whereUuid('creative')
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.export');
            Route::post('/marketing/motive/{creative}/freigeben', [MarketingCreativeController::class, 'approve'])
                ->whereUuid('creative')
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.approve');
            Route::post('/marketing/motive/{creative}/archivieren', [MarketingCreativeController::class, 'archive'])
                ->whereUuid('creative')
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.archive');
            Route::delete('/marketing/motive/{creative}', [MarketingCreativeController::class, 'destroy'])
                ->whereUuid('creative')
                ->middleware('throttle:30,1')
                ->name('marketing.creatives.destroy');
            Route::put('/marketing/motive/{creative}/varianten/{format}', [MarketingVariantController::class, 'update'])
                ->whereUuid('creative')
                ->whereIn('format', ['story', 'post', 'web'])
                ->middleware('throttle:120,1')
                ->name('marketing.variants.update');
            Route::post('/marketing/motive/{creative}/renders', [MarketingRenderController::class, 'store'])
                ->whereUuid('creative')
                ->middleware('throttle:10,1')
                ->name('marketing.renders.store');

            Route::get('/marketing/dateien/{file}', MarketingFileController::class)
                ->whereNumber('file')
                ->middleware('throttle:600,1')
                ->name('marketing.files.show');
            Route::get('/marketing/renders/{render}', [MarketingRenderController::class, 'show'])
                ->whereUuid('render')
                ->middleware('throttle:120,1')
                ->name('marketing.renders.show');
            Route::get('/marketing/renders/{render}/download', [MarketingRenderController::class, 'download'])
                ->whereUuid('render')
                ->middleware('throttle:60,1')
                ->name('marketing.renders.download');
        });
        // Admins verwenden dieselbe Nachrichtenoberfläche unter /messages;
        // das Admin-Layout wählt die Komponente nutzerbezogen.
        Route::get('/messages', CanonicalRouteRedirectController::class)
            ->defaults('canonical', 'messages')->name('messages');
    });

// Klingel-Rueckmeldung der installierten App: der Service Worker meldet, dass
// er die Anruf-Benachrichtigung tatsaechlich anzeigt. Ausserhalb der Auth-
// Gruppe, weil der Service Worker keinen verlaesslichen Sitzungskontext hat —
// autorisiert wird ueber die signierte, kurzlebige URL aus der Push-Nutzlast.
Route::post('/calls/ring/{invitation}', CallRingAckController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('invitation')
    ->name('calls.ring-ack');

// LiveKit-Webhooks: ausserhalb der Auth-Gruppe, Signaturpruefung im Controller
// (JWT im Authorization-Header, signiert mit dem LiveKit-API-Schluesselpaar).
Route::post('/webhooks/livekit', LiveKitWebhookController::class)
    ->name('webhooks.livekit');
