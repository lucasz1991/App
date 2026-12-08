<?php

use App\Http\Controllers\Api\DeviceArtifactDownloadController;
use App\Http\Controllers\Api\DeviceClientUpdateController;
use App\Http\Controllers\Api\DeviceDesktopClientController;
use App\Http\Controllers\Api\DeviceProviderWebhookController;
use App\Http\Controllers\Api\OperationsController;
use App\Http\Controllers\Api\OutlookAddinAccountPreferencesController;
use App\Http\Controllers\Api\OutlookAddinAccountTemplateChoicesController;
use App\Http\Controllers\Api\OutlookAddinAccountWordingController;
use App\Http\Controllers\Api\OutlookAddinBootstrapController;
use App\Http\Controllers\Api\OutlookAddinDesktopClientController;
use App\Http\Controllers\Api\OutlookAddinDiagnosticsController;
use App\Http\Controllers\Api\OutlookAddinPreferencesController;
use App\Http\Controllers\Api\WorkTimeV2Controller;
use App\Http\Controllers\WorkTimeTerminalController;
use App\Http\Middleware\OperationsApi;
use Illuminate\Support\Facades\Route;

require __DIR__.'/employee-location-api.php';

// An explicitly activated kiosk can only obtain one-action clock capabilities.
Route::prefix('v2/operations/terminal')->name('api.operations.terminal.')->middleware('throttle:30,1')->group(function () {
    Route::post('authenticate', [WorkTimeTerminalController::class, 'authenticate'])->name('authenticate');
    Route::post('capture', [WorkTimeTerminalController::class, 'capture'])->name('capture');
});

Route::prefix('v1/operations')->name('api.operations.')->middleware([OperationsApi::class, 'auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::get('me/times', [OperationsController::class, 'ownTimes']);
    Route::get('me/schedule', [OperationsController::class, 'schedule']);
    Route::get('me/absences', [OperationsController::class, 'ownAbsences']);
    Route::post('me/absences', [OperationsController::class, 'requestAbsence']);
    Route::post('me/absences/{id}/withdraw', [OperationsController::class, 'withdrawAbsence'])->whereNumber('id');
    Route::post('me/times/start', [OperationsController::class, 'start']);
    Route::post('me/times/manual', [OperationsController::class, 'manual']);
    Route::post('me/times/{id}/events', [OperationsController::class, 'clock'])->whereNumber('id');
    Route::patch('me/times/{id}', [OperationsController::class, 'correct'])->whereNumber('id');
    Route::get('times', [OperationsController::class, 'times']);
    Route::post('times/{id}/review', [OperationsController::class, 'reviewTime'])->whereNumber('id');
    Route::get('absences', [OperationsController::class, 'absences']);
    Route::get('absences.csv', [OperationsController::class, 'absenceCsv']);
    Route::post('absences/{id}/review', [OperationsController::class, 'reviewAbsence'])->whereNumber('id');
    Route::get('exports', [OperationsController::class, 'exports']);
    Route::get('exports/{publicId}/payroll.csv', [OperationsController::class, 'payrollCsv'])->whereUuid('publicId');
    Route::post('exports', [OperationsController::class, 'exportTimes']);
    Route::get('exports/{publicId}', [OperationsController::class, 'download'])->whereUuid('publicId')->name('exports.show');
});

Route::prefix('v2/operations')->name('api.operations.v2.')->middleware([OperationsApi::class, 'auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::get('me/work-times', [WorkTimeV2Controller::class, 'times']);
    Route::get('work-times', [WorkTimeV2Controller::class, 'allTimes']);
    Route::post('me/work-times/start', [WorkTimeV2Controller::class, 'start']);
    Route::post('me/work-times/manual', [WorkTimeV2Controller::class, 'manual']);
    Route::post('me/work-times/{id}/events', [WorkTimeV2Controller::class, 'clock'])->whereNumber('id');
    Route::put('me/work-times/{id}/sections', [WorkTimeV2Controller::class, 'sections'])->whereNumber('id');
    Route::get('me/accounts', [WorkTimeV2Controller::class, 'account']);
    Route::post('work-time-exports', [WorkTimeV2Controller::class, 'export']);
    Route::get('work-time-exports/{publicId}', [WorkTimeV2Controller::class, 'download'])->whereUuid('publicId')->name('exports.show');
});

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::get('/outlook-addin/bootstrap', OutlookAddinBootstrapController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.bootstrap');

Route::post('/outlook-addin/diagnostics', OutlookAddinDiagnosticsController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.diagnostics');

Route::patch('/outlook-addin/preferences', OutlookAddinPreferencesController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.preferences');

Route::match(['get', 'patch'], '/outlook-addin/account-preferences', OutlookAddinAccountPreferencesController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.account-preferences');

Route::match(['get', 'patch'], '/outlook-addin/account-wording', OutlookAddinAccountWordingController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.account-wording');

Route::match(['get', 'patch'], '/outlook-addin/account-template-choices', OutlookAddinAccountTemplateChoicesController::class)
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.account-template-choices');

// RailTime-App erkennen und diesen PC koppeln (nur eigenes Konto, keine Nachrichtendaten).
Route::get('/outlook-addin/desktop-client', [OutlookAddinDesktopClientController::class, 'show'])
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.desktop-client');
Route::post('/outlook-addin/desktop-client/pairings', [OutlookAddinDesktopClientController::class, 'start'])
    ->middleware(['throttle:outlook-addin', 'throttle:12,10'])
    ->name('api.outlook-addin.desktop-client.pairings.store');
Route::post('/outlook-addin/desktop-client/setup', [OutlookAddinDesktopClientController::class, 'startSetup'])
    ->middleware(['throttle:outlook-addin', 'throttle:12,10,outlook-desktop-setup-addin'])
    ->name('api.outlook-addin.desktop-client.setup');
Route::get('/outlook-addin/desktop-client/pairings/{pairing}', [OutlookAddinDesktopClientController::class, 'poll'])
    ->whereUuid('pairing')
    ->middleware('throttle:outlook-addin')
    ->name('api.outlook-addin.desktop-client.pairings.show');

// Connector-Rueckmeldungen sind HMAC-signiert (Zeitstempel + Rohbody),
// groessenbegrenzt und zusaetzlich durch den allgemeinen API-Limiter geschuetzt.
Route::post('/device-management/providers/{provider}/events', DeviceProviderWebhookController::class)
    ->where('provider', '[a-z0-9_-]{2,64}')
    ->middleware('throttle:device-provider-webhook')
    ->name('api.device-management.providers.events');

Route::get('/device-management/providers/{provider}/artifacts/{artifact}', DeviceArtifactDownloadController::class)
    ->where('provider', '[a-z0-9_-]{2,64}')
    ->middleware('throttle:device-provider-webhook')
    ->name('api.device-management.artifacts.show');

// Native Desktopclients besitzen eigene, widerrufbare Geraetecredentials.
// Keine Microsoft-Tokens, Connector-Geheimnisse oder Nutzerpasswoerter.
Route::prefix('device-client/v1')->name('api.device-client.')->group(function () {
    Route::post('/releases/draft', [DeviceClientUpdateController::class, 'stage'])
        ->middleware('throttle:6,1')->name('releases.draft');
    Route::get('/updates/windows/x86_64/{version}', [DeviceClientUpdateController::class, 'check'])
        ->where('version', '[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}')->middleware('throttle:device-desktop-client')->name('updates.check');
    Route::get('/updates/download/{version}/{sha256}', [DeviceClientUpdateController::class, 'download'])
        ->where(['version' => '[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}', 'sha256' => '[a-f0-9]{64}'])
        ->middleware('throttle:device-desktop-client')->name('updates.download');
    Route::get('/help', [DeviceDesktopClientController::class, 'help'])->middleware('throttle:30,1')->name('help');
    Route::get('/support', [DeviceDesktopClientController::class, 'supportList'])->middleware('throttle:device-desktop-client')->name('support.index');
    Route::post('/support', [DeviceDesktopClientController::class, 'supportCreate'])->middleware('throttle:6,1')->name('support.create');
    Route::post('/support/{supportCase}', [DeviceDesktopClientController::class, 'supportReply'])->whereUuid('supportCase')->middleware('throttle:12,1')->name('support.reply');
    Route::get('/workplace', [DeviceDesktopClientController::class, 'workplace'])->middleware('throttle:device-desktop-client')->name('workplace');
    Route::post('/withdraw', [DeviceDesktopClientController::class, 'withdraw'])->middleware('throttle:6,1')->name('withdraw');
    Route::post('/pairings/confirm', [DeviceDesktopClientController::class, 'confirmPairing'])->middleware('throttle:12,1')->name('pairings.confirm');
    Route::post('/remote-sessions/{session}', [DeviceDesktopClientController::class, 'remoteSession'])
        ->whereUuid('session')->middleware('throttle:12,1')->name('remote-sessions.answer');
    Route::get('/files/{document}/{version}', [DeviceDesktopClientController::class, 'file'])
        ->where('document', '[a-z0-9][a-z0-9-]{0,190}')->whereNumber('version')->middleware('throttle:device-desktop-client')->name('files.show');
    Route::get('/support-agent/{sha256}', [DeviceDesktopClientController::class, 'supportAgent'])
        ->where('sha256', '[a-f0-9]{64}')->middleware('throttle:device-desktop-client')->name('support-agent.show');
    Route::post('/enroll', [DeviceDesktopClientController::class, 'enroll'])
        ->middleware('throttle:6,1')->name('enroll');
    Route::post('/outlook-setup', [DeviceDesktopClientController::class, 'outlookSetup'])
        ->middleware('throttle:12,1,outlook-desktop-setup-native')->name('outlook-setup');
    Route::post('/sync', [DeviceDesktopClientController::class, 'sync'])
        ->middleware('throttle:device-desktop-client')->name('sync');
    Route::post('/jobs/{job}/result', [DeviceDesktopClientController::class, 'result'])
        ->whereUuid('job')->middleware('throttle:device-desktop-client')->name('result');
});
