<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\PilotReviewRelease;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;
use Vaulter\Documents\Http\Controllers\Documents\CreateCollaborationSessionController;

final readonly class RequirePilotReviewBuild
{
    public function __construct(private PilotReviewRelease $release) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('stand.pilot-review')) {
            if ($request->query->has('build_id') && $request->query('build_id') !== $this->release->buildId) {
                return response(
                    '<!doctype html><html lang="en"><title>Review update required</title>'
                    .'<p>This Review build has expired.</p><a href="'.PilotReviewRelease::SHELL.'">Open current Review</a></html>',
                    409,
                    ['Cache-Control' => 'no-store', 'Content-Type' => 'text/html; charset=UTF-8'],
                );
            }

            return $next($request);
        }

        if ($request->routeIs('vaulter.v1.collaboration.hub.*')) {
            // The token and the exact Hub request body were verified by ResolveCollaborationCall.
            $call = ResolveCollaborationCall::call($request);
            if ($call->clientBuild !== $this->release->buildId || $call->sessionId === null
                || ($request->routeIs('vaulter.v1.collaboration.hub.renew') && $request->input('session_id') !== $call->sessionId)) {
                return $this->updateRequired();
            }

            return $next($request);
        }

        if ($request->headers->all('X-Vaulter-Review-Build') !== [$this->release->buildId]) {
            return $this->updateRequired();
        }
        if ($request->routeIs('vaulter.v1.documents.collaboration.session')) {
            $request->attributes->set(CreateCollaborationSessionController::VERIFIED_CLIENT_BUILD, $this->release->buildId);
        }

        return $next($request);
    }

    private function updateRequired(): Response
    {
        return response()->json([
            'code' => 'review_client_update_required',
            'reload_url' => PilotReviewRelease::SHELL,
        ], 409, ['Cache-Control' => 'no-store']);
    }
}
