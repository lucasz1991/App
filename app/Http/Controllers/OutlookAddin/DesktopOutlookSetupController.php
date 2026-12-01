<?php

namespace App\Http\Controllers\OutlookAddin;

use App\Http\Controllers\Controller;
use App\Services\DeviceManagement\Desktop\DeviceClientReleaseService;
use App\Services\DeviceManagement\Desktop\OutlookDesktopSetupService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DesktopOutlookSetupController extends Controller
{
    public function start(string $pairing): Response
    {
        return $this->page(null, $pairing);
    }

    public function download(Request $request, string $pairing, OutlookDesktopSetupService $setup, DeviceClientReleaseService $releases): StreamedResponse
    {
        $grant = $request->input('grant') ?? '';
        abort_unless(is_string($grant) && strlen($grant) <= 43, 422);
        $sameSession = $request->session()->get(OutlookDesktopSetupService::SESSION_REQUEST) === $pairing;
        $release = $setup->downloadFor($request->user(), $pairing, $grant, $sameSession);
        $download = $releases->downloadArtifact($release, forOutlookSetup: true);
        $request->session()->put(OutlookDesktopSetupService::SESSION_REQUEST, $pairing);

        return $download;
    }

    public function resume(Request $request, string $challenge, OutlookDesktopSetupService $setup): Response
    {
        $pairing = $request->session()->get(OutlookDesktopSetupService::SESSION_REQUEST);
        if (! is_string($pairing)) {
            return $this->page(null);
        }

        try {
            $appLink = $setup->authorizeBrowser($request->user(), $pairing, $challenge);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->page(null);
        }

        return $this->page($appLink);
    }

    private function page(?string $appLink, ?string $download = null): Response
    {
        $nonce = base64_encode(random_bytes(18));

        return response()->view('outlook-addin.desktop-setup', compact('appLink', 'download', 'nonce'),
            $appLink === null && $download === null ? 410 : 200, [
                'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow',
                'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            ]);
    }
}
