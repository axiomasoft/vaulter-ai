<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\RunContextResolver;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Workspace\ChatTurn;

final class ExecuteChatRun implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    // Cover the longest delayed retry (60s) while bounding a lost publication.
    public int $uniqueFor = 120;

    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $timeout = 75;

    public int $backoff = 30;

    public function __construct(public readonly string $tenantId, public readonly string $runId)
    {
        $this->queue = 'office-agent';
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->runId;
    }

    public function dispatchTo(Dispatcher $bus): void
    {
        // The injected bus bypasses Laravel's PendingDispatch uniqueness check.
        $lock = Container::getInstance()->make(UniqueLock::class);
        if (! $lock->acquire($this)) {
            return;
        }

        try {
            $bus->dispatch($this);
        } catch (Throwable $failure) {
            $lock->release($this);

            throw $failure;
        }
    }

    public function handle(ChatTurn $turn, ?RunContextResolver $resolver = null, ?LlmPort $llm = null): void
    {
        if ($llm === null) {
            return;
        }
        $context = $resolver?->resolve($this->tenantId, $this->runId);
        if ($context === null || $context->tenantId !== $this->tenantId) {
            throw OfficeException::resourceUnavailable();
        }
        $retry = $turn->execute($context, $this->runId, $llm);
        if ($retry !== null && $this->job !== null && ! $this->job instanceof SyncJob) {
            // A raw queue release would bypass uniqueness on the next delivery.
            new self($this->tenantId, $this->runId)
                ->onConnection($this->connection ?? $this->job->getConnectionName())->onQueue($this->queue)
                ->delay($retry)->dispatchTo(Container::getInstance()->make(Dispatcher::class));
        }
    }
}
