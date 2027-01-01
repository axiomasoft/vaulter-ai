<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Mcp\Auth\IntrospectOfficeToken;
use Vaulter\Ai\Mcp\Auth\OfficeMcpPrincipalResolver;
use Vaulter\Ai\Mcp\Auth\UnconfiguredOfficeMcpPrincipalResolver;
use Vaulter\Ai\Mcp\Http\McpHeaders;

/**
 * Service provider for axiomasoft/vaulter-ai-mcp (P5.1).
 */
final class McpServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai-mcp.php', 'vaulter-ai-mcp');

        $this->app->scoped(IntrospectOfficeToken::class, fn (): IntrospectOfficeToken => new IntrospectOfficeToken(
            $this->app->make(HttpFactory::class),
            $this->app->make(ConfigRepository::class),
            $this->app->make(Clock::class),
            $this->app->make(CacheRepository::class),
        ));
        $this->app->scopedIf(OfficeMcpPrincipalResolver::class, UnconfiguredOfficeMcpPrincipalResolver::class);
        $this->app->scoped(ToolCatalog::class);
        $this->app->scoped(CallTool::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/vaulter-ai-mcp.php' => $this->app->configPath('vaulter-ai-mcp.php'),
        ], 'vaulter-ai-mcp-config');

        $config = $this->app->make(ConfigRepository::class);
        if ($config->get('vaulter-ai-mcp.enabled') === true) {
            RateLimiter::for('vaulter-ai-mcp', static function (Request $request) use ($config): array {
                $attempts = $config->get('vaulter-ai-mcp.throttle.max_attempts');
                $seconds = $config->get('vaulter-ai-mcp.throttle.decay_seconds');
                $maxAttempts = is_numeric($attempts) ? max(1, (int) $attempts) : 60;
                $decay = is_numeric($seconds) ? max(1, (int) $seconds) : 60;

                $limits = [new Limit('ip:'.$request->ip(), $maxAttempts, $decay)];
                $token = McpHeaders::extractBearerToken($request);
                if ($token !== null) {
                    $limits[] = new Limit('token:'.hash('sha256', $token), $maxAttempts, $decay);
                }

                return $limits;
            });

            $this->loadRoutesFrom(__DIR__.'/../routes/mcp.php');
        }
    }
}
