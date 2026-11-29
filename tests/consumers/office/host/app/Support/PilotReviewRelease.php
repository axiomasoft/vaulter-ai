<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final readonly class PilotReviewRelease
{
    public const string SHELL = '/office/pilot-review';

    public const string BUILD_PATTERN = '/\Areview-[a-f0-9]{40}-[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\z/';

    public function __construct(
        public string $buildId,
        public string $bundleSha256,
        public string $immutableUrl,
    ) {}

    /** The key is supplied by deployment independently of the signed artifacts. */
    public static function verifiedManifest(string $path, mixed $publicKey): array
    {
        $manifest = is_file($path) ? file_get_contents($path) : false;
        $signature = is_file($path.'.sig') ? trim((string) file_get_contents($path.'.sig')) : '';

        if (! is_string($manifest) || ! is_string($publicKey)
            || preg_match('/\A[a-fA-F0-9]{64}\z/', $publicKey) !== 1
            || preg_match('/\A[a-fA-F0-9]{128}\z/', $signature) !== 1
            || ! sodium_crypto_sign_verify_detached(hex2bin($signature), $manifest, hex2bin($publicKey))) {
            throw new RuntimeException('Pilot Review artifact manifest signature verification failed.');
        }

        return json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function load(string $directory, mixed $publicKey): self
    {
        $manifest = self::verifiedManifest($directory.'/artifacts.json', $publicKey);
        $entry = $manifest['pilot_review_bundle'] ?? [];
        $id = $entry['build_id'] ?? null;
        $digest = $entry['bundle_sha256'] ?? null;
        $url = $entry['immutable_url'] ?? null;
        if (($manifest['schema_version'] ?? null) !== 1 || ! is_string($id)
            || preg_match(self::BUILD_PATTERN, $id) !== 1
            || ! is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1
            || $url !== self::bundleUrl($digest)
            || ! is_file($directory.'/pilot-review.js')
            || hash_file('sha256', $directory.'/pilot-review.js') !== $digest) {
            throw new RuntimeException('Pilot Review bundle does not match the signed artifact manifest.');
        }

        return new self($id, $digest, $url);
    }

    public static function bundleUrl(string $digest): string
    {
        return self::SHELL.'/assets/'.$digest.'/pilot-review.js';
    }

    public function integrity(): string
    {
        return 'sha256-'.base64_encode(hex2bin($this->bundleSha256));
    }
}
