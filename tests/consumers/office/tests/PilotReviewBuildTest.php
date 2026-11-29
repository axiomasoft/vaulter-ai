<?php

declare(strict_types=1);

use App\Http\Middleware\RequirePilotReviewBuild;
use App\Support\PilotReviewRelease;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Vaulter\Documents\Http\Controllers\Documents\CreateCollaborationSessionController;

require_once dirname(__DIR__).'/host/app/Support/PilotReviewRelease.php';
require_once dirname(__DIR__).'/host/app/Http/Middleware/RequirePilotReviewBuild.php';

uses(TestCase::class);

it('checks the build on every request sharing a browser identity', function (): void {
    $build = 'review-'.str_repeat('a', 40).'-job';
    $this->app->instance(PilotReviewRelease::class, new PilotReviewRelease($build, str_repeat('b', 64), '/bundle.js'));
    Route::post('/session', static fn (Request $request) => response()->json([
        'granted_build' => $request->attributes->get(CreateCollaborationSessionController::VERIFIED_CLIENT_BUILD),
    ], 201))->name('vaulter.v1.documents.collaboration.session')->middleware(RequirePilotReviewBuild::class);
    Route::get('/office/pilot-review', static fn () => 'shell')
        ->name('stand.pilot-review')->middleware(RequirePilotReviewBuild::class);

    $identity = ['stand_token' => 'one-browser-cookie'];
    $this->call('POST', '/session', cookies: $identity, server: ['HTTP_X_VAULTER_REVIEW_BUILD' => $build])
        ->assertCreated()->assertExactJson(['granted_build' => $build]);
    foreach ([[], ['HTTP_X_VAULTER_REVIEW_BUILD' => '5c0ba4b']] as $server) {
        $this->call('POST', '/session', cookies: $identity, server: $server)
            ->assertConflict()->assertHeader('Content-Type', 'application/json')->assertExactJson([
                'code' => 'review_client_update_required',
                'reload_url' => '/office/pilot-review',
            ]);
    }
    $this->get('/office/pilot-review?build_id=5c0ba4b')
        ->assertConflict()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('href="/office/pilot-review"', escape: false);
    $this->get('/office/pilot-review')->assertOk()->assertSee('shell');
});

it('verifies the detached manifest signature and the finished bundle digest independently', function (): void {
    $directory = sys_get_temp_dir().'/office-review-release-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $bundle = 'export const release = "review-'.str_repeat('a', 40).'-job";';
    $digest = hash('sha256', $bundle);
    $build = 'review-'.str_repeat('a', 40).'-job';
    $keys = sodium_crypto_sign_keypair();
    $public = bin2hex(sodium_crypto_sign_publickey($keys));
    $manifest = json_encode(['schema_version' => 1, 'pilot_review_bundle' => [
        'build_id' => $build,
        'bundle_sha256' => $digest,
        'immutable_url' => PilotReviewRelease::bundleUrl($digest),
    ]], JSON_THROW_ON_ERROR);
    try {
        file_put_contents($directory.'/artifacts.json', $manifest);
        file_put_contents($directory.'/artifacts.json.sig', bin2hex(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($keys))));
        file_put_contents($directory.'/pilot-review.js', $bundle);
        $release = PilotReviewRelease::load($directory, $public);
        expect($release->buildId)->toBe($build)
            ->and($release->integrity())->toBe('sha256-'.base64_encode(hex2bin($digest)));

        file_put_contents($directory.'/pilot-review.js', $bundle.' ');
        expect(fn () => PilotReviewRelease::load($directory, $public))->toThrow(RuntimeException::class, 'does not match');
        file_put_contents($directory.'/artifacts.json', $manifest.' ');
        expect(fn () => PilotReviewRelease::load($directory, $public))->toThrow(RuntimeException::class, 'signature verification failed');
    } finally {
        unlink($directory.'/artifacts.json');
        unlink($directory.'/artifacts.json.sig');
        unlink($directory.'/pilot-review.js');
        rmdir($directory);
    }
});
