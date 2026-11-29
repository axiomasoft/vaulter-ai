<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\StandActor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Ai\Core\Contracts\CallContextResolver;

final readonly class ResolveStandDocumentActor
{
    public function __construct(private CallContextResolver $contexts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $this->contexts->resolve($request)?->actor;
        abort_unless($actor instanceof StandActor, 401);
        Auth::setUser($actor);

        return $next($request);
    }
}
