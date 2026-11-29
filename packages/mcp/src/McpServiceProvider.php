<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Mcp\Auth\IntrospectOfficeToken;

/**
 * Service provider for axiomasoft/vaulter-ai-mcp (P5.1).
 */
final class McpServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai-mcp.php', 'vaulter-ai-mcp');

        $this->app->scoped(IntrospectOfficeToken::class);
        $this->app->scoped(ToolCatalog::class);
        $this->app->scoped(CallTool::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/vaulter-ai-mcp.php' => $this->app->configPath('vaulter-ai-mcp.php'),
        ], 'vaulter-ai-mcp-config');

        /** @var ConfigRepository $config */
        $config = $this->app->make(ConfigRepository::class);
        if ($config->get('vaulter-ai-mcp.enabled') === true) {
            $this->loadRoutesFrom(__DIR__.'/../routes/mcp.php');
        }
    }
}
