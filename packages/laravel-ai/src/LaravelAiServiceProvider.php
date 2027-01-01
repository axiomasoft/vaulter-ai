<?php

declare(strict_types=1);

namespace Vaulter\Ai\LaravelAi;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Responses\Data\FinishReason;
use Override;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Service provider for axiomasoft/vaulter-ai-laravel-ai.
 * Registers LaravelOfficeExecutor into OfficeRegistry without adding external runtime dependencies.
 */
final class LaravelAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai-laravel-ai.php', 'vaulter-ai-laravel-ai');

        $this->app->scoped(LaravelOfficeExecutor::class);
        $this->app->scoped(LaravelAiLlmPort::class);
        $this->app->scopedIf(LlmPort::class, LaravelAiLlmPort::class);
    }

    public function boot(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $events->listen(StartingStep::class, static function (StartingStep $event): void {
            if ($event->agent instanceof OfficeAgent) {
                $event->agent->guard?->check();
            }
        });
        $events->listen(StepCompleted::class, static function (StepCompleted $event): void {
            if ($event->agent instanceof OfficeAgent && ! $event->isFinalStep
                && ($event->response->toolCalls !== [] || $event->response->finishReason === FinishReason::Continue)) {
                $event->agent->guard?->recordRound($event->response->usage);
            }
        });
        // The SDK converts exceptions inside tool handlers to model feedback.
        $events->listen(InvokingTool::class, static function (InvokingTool $event): void {
            if ($event->agent instanceof OfficeAgent) {
                $event->agent->guard?->check();
            }
        });

        $this->publishes([
            __DIR__.'/../config/vaulter-ai-laravel-ai.php' => $this->app->configPath('vaulter-ai-laravel-ai.php'),
        ], 'vaulter-ai-laravel-ai-config');

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerLazyExecutor(
                LaravelOfficeExecutor::KEY,
                static fn (): LaravelOfficeExecutor => $app->make(LaravelOfficeExecutor::class),
            );
        });
    }
}
