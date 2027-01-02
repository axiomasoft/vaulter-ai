#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Support\PilotReviewRelease;

/**
 * Local artifact builder for the tests/consumers/office stand.
 * Packs first-party and SDK dist ZIPs + copies local third-party vendor mirror without symlinks,
 * emitting an artifacts.json v1 manifest ready for `./stack.sh prepare <profile> <artifacts.json>`.
 * The live profile also takes --editor-dir=<built Collaboration e2e editor> and
 * --hub-image=<published Hub repository@sha256:digest>.
 * The Review pilot takes --review-dir=<Editor Pro pilot build>, --hub-image and
 * optionally --legacy-bundle=<5c0ba4b tgz>. Set OFFICE_REVIEW_MANIFEST_SIGNING_KEY
 * to the hex Ed25519 secret key and distribute the public key separately.
 */
$standDir = dirname(__DIR__);
$repoRoot = dirname($standDir, 3);
$parentRoot = dirname($repoRoot);

$out = null;
$hubImage = null;
$editorDir = null;
$reviewDir = null;
$legacyBundle = null;
$vaulterRoot = $parentRoot.'/vaulter';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--hub-image=')) {
        $hubImage = substr($arg, strlen('--hub-image='));
    } elseif (str_starts_with($arg, '--editor-dir=')) {
        $editorDir = rtrim(substr($arg, strlen('--editor-dir=')), '/');
    } elseif (str_starts_with($arg, '--review-dir=')) {
        $reviewDir = substr($arg, strlen('--review-dir='));
    } elseif (str_starts_with($arg, '--legacy-bundle=')) {
        $legacyBundle = substr($arg, strlen('--legacy-bundle='));
    } elseif (str_starts_with($arg, '--vaulter-root=')) {
        $vaulterRoot = rtrim(substr($arg, strlen('--vaulter-root=')), '/');
    }
}
if ($out === null || $out === '') {
    $out = sys_get_temp_dir().'/vaulter-ai-office-artifacts-'.bin2hex(random_bytes(4));
}

if (! is_dir($out) && ! mkdir($out, 0775, true)) {
    fwrite(STDERR, "Failed to create output directory {$out}\n");
    exit(1);
}
$out = realpath($out) ?: $out;

function packArtifactZip(string $sourceDir, string $zipPath, string $version, array $rewrites = []): void
{
    if (! is_dir($sourceDir)) {
        throw new RuntimeException("Missing package directory: {$sourceDir}");
    }

    $zip = new ZipArchive;
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Cannot create ZIP archive: {$zipPath}");
    }

    $excluded = ['vendor', 'node_modules', 'tests', 'reference', 'testkit', 'conformance', 'tmp', '.phpunit.cache', 'build', '.git'];
    $dirIter = new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS);
    $filtered = new RecursiveCallbackFilterIterator(
        $dirIter,
        static fn (SplFileInfo $item): bool => ! str_starts_with($item->getFilename(), '.') && ! in_array($item->getFilename(), $excluded, true),
    );
    $iter = new RecursiveIteratorIterator($filtered, RecursiveIteratorIterator::SELF_FIRST);
    $prefixLen = strlen(rtrim($sourceDir, '/')) + 1;

    foreach ($iter as $entry) {
        /** @var SplFileInfo $entry */
        if ($entry->isLink()) {
            $zip->close();
            throw new RuntimeException("Symlink forbidden in artifact: {$entry->getPathname()}");
        }
        if ($entry->isDir()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($entry->getPathname(), $prefixLen));
        if ($rel === 'composer.json') {
            $manifest = json_decode((string) file_get_contents($entry->getPathname()), true, 512, JSON_THROW_ON_ERROR);
            $manifest['version'] = $version;
            unset($manifest['repositories']);
            foreach ($rewrites as $dep => $constraint) {
                if (isset($manifest['require'][$dep])) {
                    $manifest['require'][$dep] = $constraint;
                }
            }
            $zip->addFromString('composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        } else {
            $zip->addFromString($rel, (string) file_get_contents($entry->getPathname()));
        }
    }

    $zip->close();
}

function copyTreeWithoutSymlinks(string $src, string $dst): void
{
    if (! is_dir($dst)) {
        mkdir($dst, 0775, true);
    }
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    $prefixLen = strlen(rtrim($src, '/')) + 1;
    foreach ($iter as $entry) {
        /** @var SplFileInfo $entry */
        if ($entry->isLink()) {
            continue;
        }
        $rel = substr($entry->getPathname(), $prefixLen);
        $target = $dst.'/'.$rel;
        if ($entry->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            copy($entry->getPathname(), $target);
        }
    }
}

$packages = [
    ['axiomasoft/vaulter-ai-core', '1.0.0', $repoRoot.'/packages/core', []],
    ['axiomasoft/vaulter-ai-drive', '1.0.0', $repoRoot.'/packages/drive', []],
    ['axiomasoft/vaulter-ai-documents', '1.0.0', $repoRoot.'/packages/documents', [
        'axiomasoft/vaulter-ai-core' => '^1.0',
        'axiomasoft/vaulter-core' => '^1.0',
        'axiomasoft/vaulter-documents' => '^1.0',
        'axiomasoft/vaulter-drive' => '^1.0',
    ]],
    ['axiomasoft/vaulter-ai-sheets', '1.0.0', $repoRoot.'/packages/sheets', [
        'axiomasoft/vaulter-ai-core' => '^1.0',
        'axiomasoft/vaulter-sheets' => '^1.0',
        'axiomasoft/vaulter-core' => '^1.0',
        'axiomasoft/vaulter-documents' => '^1.0',
        'axiomasoft/vaulter-drive' => '^1.0',
        'axiomasoft/packman-plugins' => '0.1.1',
    ]],
    // Sheets ships independently. Preserve its base package ranges in the archive.
    ['axiomasoft/vaulter-sheets', '1.0.0', $parentRoot.'/vaulter-sheets/packages/sheets', [
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
    ]],
    ['axiomasoft/vaulter-editor-pro-contracts', '1.0.0', $parentRoot.'/vaulter-editor-pro/packages/contracts', []],
    ['axiomasoft/vaulter-editor-pro-review', '1.0.0', $parentRoot.'/vaulter-editor-pro/packages/review', []],
    ['axiomasoft/vaulter-ai-collaboration', '1.0.0', $repoRoot.'/packages/collaboration', [
        'axiomasoft/vaulter-ai-core' => '^1.0',
        'axiomasoft/vaulter-ai-documents' => '^1.0',
        'axiomasoft/vaulter-collaboration' => '^1.0',
        'axiomasoft/vaulter-core' => '^1.0',
    ]],
    ['axiomasoft/vaulter-collaboration', '1.0.0', $parentRoot.'/vaulter-collaboration/packages/collaboration', []],
    ['axiomasoft/vaulter-ai-laravel-ai', '1.0.0', $repoRoot.'/packages/laravel-ai', ['axiomasoft/vaulter-ai-core' => '^1.0']],
    ['axiomasoft/vaulter-ai-agentools', '1.0.0', $repoRoot.'/packages/agentools', ['axiomasoft/vaulter-ai-core' => '^1.0', 'agentools/sdk' => '^1.0']],
    ['agentools/sdk', '1.0.0', $parentRoot.'/agentools/php', []],
    ['axiomasoft/vaulter', '1.0.0', $vaulterRoot.'/packages/vaulter', [
        'axiomasoft/vaulter-core' => '1.0.0',
        'axiomasoft/vaulter-media' => '1.0.0',
        'axiomasoft/vaulter-drive' => '1.0.0',
        'axiomasoft/vaulter-documents' => '1.0.0',
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
        'axiomasoft/packman-schema' => '0.1.1',
    ]],
    ['axiomasoft/vaulter-core', '1.0.0', $vaulterRoot.'/packages/core', [
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
        'axiomasoft/packman-schema' => '0.1.1',
    ]],
    ['axiomasoft/vaulter-media', '1.0.0', $vaulterRoot.'/packages/media', [
        'axiomasoft/vaulter-core' => '1.0.0',
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
        'axiomasoft/packman-schema' => '0.1.1',
    ]],
    ['axiomasoft/vaulter-drive', '1.0.0', $vaulterRoot.'/packages/drive', [
        'axiomasoft/vaulter-core' => '1.0.0',
        'axiomasoft/vaulter-media' => '1.0.0',
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
        'axiomasoft/packman-schema' => '0.1.1',
    ]],
    ['axiomasoft/vaulter-documents', '1.0.0', $vaulterRoot.'/packages/documents', [
        'axiomasoft/vaulter-core' => '1.0.0',
        'axiomasoft/vaulter-drive' => '1.0.0',
        'axiomasoft/packman' => '0.1.1',
        'axiomasoft/packman-plugins' => '0.1.1',
        'axiomasoft/packman-schema' => '0.1.1',
    ]],
    ['axiomasoft/packman', '0.1.1', $parentRoot.'/packman/packages/core', []],
    ['axiomasoft/packman-plugins', '0.1.1', $parentRoot.'/packman/packages/plugins', ['axiomasoft/packman' => '0.1.1']],
    ['axiomasoft/packman-schema', '0.1.1', $parentRoot.'/packman/packages/schema', ['axiomasoft/packman' => '0.1.1']],
];

$composerEntries = [];
foreach ($packages as [$name, $version, $srcDir, $rewrites]) {
    $zipName = str_replace('/', '-', $name).'-'.$version.'.zip';
    $zipPath = $out.'/'.$zipName;
    packArtifactZip($srcDir, $zipPath, $version, $rewrites);
    $composerEntries[] = [
        'name' => $name,
        'version' => $version,
        'path' => $zipName,
        'sha256' => hash_file('sha256', $zipPath),
    ];
}

// Mirror installed third-party dependencies for offline consumer Composer builds.
$installed = json_decode((string) file_get_contents($repoRoot.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
$vendorVersions = [];
foreach ($installed['packages'] ?? [] as $pkg) {
    $name = $pkg['name'] ?? '';
    $version = $pkg['version'] ?? '';
    if (! is_string($name) || ! is_string($version) || $name === '' || $version === '') {
        continue;
    }
    if (str_starts_with($name, 'axiomasoft/') || $name === 'agentools/sdk') {
        continue;
    }
    $srcPkg = $repoRoot.'/vendor/'.$name;
    if (! is_file($srcPkg.'/composer.json')) {
        continue;
    }
    copyTreeWithoutSymlinks($srcPkg, $out.'/vendor-mirror/'.$name);
    $vendorVersions[$name] = $version;
}

$manifest = [
    'schema_version' => 1,
    'composer' => $composerEntries,
    'npm' => [],
    'images' => [
        ['service' => 'postgres', 'reference' => 'postgres:18.7'],
    ],
    'vendor_mirror' => 'vendor-mirror',
    'vendor_versions' => $vendorVersions,
];

if ($editorDir !== null || $reviewDir !== null || $hubImage !== null) {
    $isPinnedDigest = $hubImage !== null && preg_match('/\A[a-zA-Z0-9.\/:_-]+@sha256:[a-f0-9]{64}\z/', $hubImage) === 1;
    $isLocalTag = $hubImage !== null && preg_match('/\A[a-zA-Z0-9.\/_-]+:[a-zA-Z0-9._-]+\z/', $hubImage) === 1;
    if ((! $isPinnedDigest && ! $isLocalTag) || ($editorDir === null && $reviewDir === null)) {
        throw new RuntimeException('Live artifacts require an editor build and --hub-image=<repository@sha256:digest|repository:tag>.');
    }
    $manifest['images'][] = ['service' => 'hub', 'reference' => $hubImage];
}

if ($editorDir !== null) {
    if (! is_file($editorDir.'/index.html') || glob($editorDir.'/assets/*.js') === []) {
        throw new RuntimeException('--editor-dir must contain the Collaboration E2E Vite build.');
    }
    $path = 'document-live-editor.zip';
    packArtifactZip($editorDir, $out.'/'.$path, '1.0.0');
    $manifest['document_live_editor'] = ['path' => $path, 'sha256' => hash_file('sha256', $out.'/'.$path)];
}

$signingKey = null;
if ($reviewDir !== null) {
    require_once $standDir.'/host/app/Support/PilotReviewRelease.php';
    $signingKey = getenv('OFFICE_REVIEW_MANIFEST_SIGNING_KEY');
    if (! is_string($signingKey) || preg_match('/\A[a-fA-F0-9]{128}\z/', $signingKey) !== 1) {
        throw new RuntimeException('Pilot Review requires OFFICE_REVIEW_MANIFEST_SIGNING_KEY (a hex Ed25519 secret key).');
    }

    $build = json_decode((string) file_get_contents($reviewDir.'/pilot-review-build.json'), true, flags: JSON_THROW_ON_ERROR);
    $module = is_file($reviewDir.'/pilot-review.js') ? file_get_contents($reviewDir.'/pilot-review.js') : false;
    if (preg_match(PilotReviewRelease::BUILD_PATTERN, (string) ($build['build_id'] ?? '')) !== 1
        || ! is_string($module) || ! str_contains($module, $build['build_id'])
        || file_put_contents($out.'/pilot-review.js', $module) !== strlen($module)) {
        throw new RuntimeException('Expected a compatible Editor Pro pilot build from --review-dir.');
    }
    $digest = hash('sha256', $module);
    $manifest['pilot_review_bundle'] = [
        'build_id' => $build['build_id'],
        'bundle_sha256' => $digest,
        'immutable_url' => PilotReviewRelease::bundleUrl($digest),
        'tiptap_version' => $build['tiptap_version'],
        'review_version' => $build['review_version'],
    ];
    if ($legacyBundle !== null) {
        if (! is_file($legacyBundle)) {
            throw new RuntimeException('--legacy-bundle must point to the 5c0ba4b tgz.');
        }
        $manifest['legacy_review_bundle'] = ['source' => '5c0ba4b', 'sha256' => hash_file('sha256', $legacyBundle)];
    }
}

$manifestPath = $out.'/artifacts.json';
$manifestBytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
file_put_contents($manifestPath, $manifestBytes);
if ($signingKey !== null) {
    file_put_contents($manifestPath.'.sig', bin2hex(sodium_crypto_sign_detached($manifestBytes, hex2bin($signingKey)))."\n");
}
echo $manifestPath.PHP_EOL;
