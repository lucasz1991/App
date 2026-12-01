<?php

namespace App\Services\DeviceManagement\Desktop;

/** Tauri's minisign format with a BLAKE2b-512 prehash and a signed installer filename. */
final class DeviceClientUpdateSignature
{
    public function valid(string $path, string $version, string $signature): bool
    {
        if (! extension_loaded('sodium') || strlen($signature) > 4096) {
            return false;
        }

        $public = base64_decode((string) config('device_client_releases.public_key'), true);
        $signed = base64_decode($signature, true);
        $keyLines = $public === false ? [] : preg_split('/\r?\n/', trim($public));
        $lines = $signed === false ? [] : preg_split('/\r?\n/', trim($signed));
        if (count($keyLines) !== 2 || count($lines) !== 4
            || ! str_starts_with($lines[2], 'trusted comment: ')) {
            return false;
        }

        $key = base64_decode($keyLines[1], true);
        $proof = base64_decode($lines[1], true);
        $commentProof = base64_decode($lines[3], true);
        $comment = substr($lines[2], strlen('trusted comment: '));
        if ($key === false || strlen($key) !== 42 || ! str_starts_with($key, 'Ed')
            || $proof === false || strlen($proof) !== 74 || ! str_starts_with($proof, 'ED')
            || $commentProof === false || strlen($commentProof) !== 64
            || ! hash_equals(substr($key, 2, 8), substr($proof, 2, 8))
            || ! in_array("file:RailTime_{$version}_x64-setup.exe", explode("\t", $comment), true)) {
            return false;
        }

        $signatureBytes = substr($proof, 10);
        $publicKey = substr($key, 10);
        if (! sodium_crypto_sign_verify_detached($commentProof, $signatureBytes.$comment, $publicKey)) {
            return false;
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            return false;
        }
        try {
            $digest = sodium_crypto_generichash_init('', 64);
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    return false;
                }
                sodium_crypto_generichash_update($digest, $chunk);
            }

            return sodium_crypto_sign_verify_detached($signatureBytes, sodium_crypto_generichash_final($digest, 64), $publicKey);
        } finally {
            fclose($stream);
        }
    }
}
