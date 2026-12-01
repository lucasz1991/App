<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DeviceManagement\Desktop\DeviceClientReleaseService;
use App\Services\DeviceManagement\Desktop\DeviceDesktopService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DeviceClientUpdateController extends Controller
{
    private const ORIGIN = 'https://app.rail-time.de';

    public function stage(Request $request, DeviceClientReleaseService $releases): Response
    {
        $allowed = (string) config('device_client_releases.upload_token_hash');
        $token = $request->bearerToken() ?? '';
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $allowed)
            && preg_match('/\A[a-f0-9]{64}\z/', $token)
            && hash_equals($allowed, hash('sha256', $token)), 401);

        $data = $request->validate([
            'installer' => ['required', 'file', 'max:'.(int) (DeviceClientReleaseService::MAX_BYTES / 1024)],
            'version' => ['required', 'string', 'regex:'.DeviceClientReleaseService::STABLE_VERSION],
            'signature' => ['required', 'string', 'max:4096'],
            'sha256' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $draft = $releases->stageFromBuild($data['installer']->getRealPath(), $data['version'], $data['signature'], $data['sha256']);

        return response()->json(['version' => $draft['version'], 'sha256' => $draft['sha256'], 'status' => 'draft'], 200, $this->headers());
    }

    public function check(Request $request, string $version, DeviceDesktopService $clients, DeviceClientReleaseService $releases): Response
    {
        $release = $this->automaticRelease($request, $clients, $releases);
        if ($release === null || ! version_compare($release['version'], $version, '>')) {
            return response()->noContent(204, $this->headers());
        }

        return response()->json([
            'version' => $release['version'],
            'pub_date' => $release['uploaded_at'],
            'signature' => $release['signature'],
            'url' => self::ORIGIN.route('api.device-client.updates.download', [
                'version' => $release['version'], 'sha256' => $release['sha256'],
            ], absolute: false),
        ], 200, $this->headers());
    }

    public function download(Request $request, string $version, string $sha256, DeviceDesktopService $clients, DeviceClientReleaseService $releases): Response
    {
        $release = $this->automaticRelease($request, $clients, $releases);
        abort_unless($release && $release['version'] === $version && hash_equals($release['sha256'], $sha256), 404);

        return $releases->downloadArtifact($release);
    }

    private function automaticRelease(Request $request, DeviceDesktopService $clients, DeviceClientReleaseService $releases): ?array
    {
        $release = $clients->withAuthenticated($request->bearerToken() ?? '', function ($client, $device) use ($releases): ?array {
            $release = $device->ownership === 'corporate' ? $releases->current() : null;

            return $release && $release['automatic'] && $release['signature'] !== '' ? $release : null;
        });

        return $release && $releases->availableArtifact($release) ? $release : null;
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
    }
}
