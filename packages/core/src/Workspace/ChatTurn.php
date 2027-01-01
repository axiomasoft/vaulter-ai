<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use Closure;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Context;
use RuntimeException;
use Throwable;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\ProviderSecretStore;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Persistence\ToolCallLedger;

/** @phpstan-import-type LlmEvent from LlmPort */
final readonly class ChatTurn
{
    private const int MAX_TOOL_CALLS = 32;

    private const array WAITING_TOOL_STATES = ['awaiting_approval', 'dispatched'];

    private const int MAX_OUTPUT_BYTES = 65536;

    private const int DEFAULT_DELTA_BATCH_BYTES = 512;

    private const int DEFAULT_DELTA_BATCH_MS = 100;

    private const int SQLITE_CANCEL_POLL_NS = 100_000_000;

    private const int TRANSACTIONAL_CANCEL_POLL_NS = 1_000_000_000;

    public function __construct(
        private OfficeDatabase $db,
        private Runs $runs,
        private ChatWorkspace $chat,
        private ChatTools $tools,
        private ToolCallLedger $ledger,
        private HostPolicy $policy,
        private ?ConfigRepository $config = null,
        private ?ProviderSecretStore $secretStore = null,
        private ?RunAuthority $authority = null,
    ) {}

    /** Returns the next delivery delay for a live or recoverable run. */
    public function execute(CallContext $context, string $runId, LlmPort $llm): ?int
    {
        $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
        $session = $run->input['session_id'] ?? null;
        if ($run->channel !== 'chat' || ! is_string($session) || ($run->input['profile'] ?? null) !== $context->profile
            || in_array($run->state, ['completed', 'rejected', 'cancelled'], true)) {
            return null;
        }
        $lease = $this->runs->claimLease($context, $runId, ToolCallLedger::LEASE_SECONDS, pollTool: $run->state === 'reconcile');
        if ($lease === null) {
            return null;
        }

        Context::add([
            'vaulter.ai.tenant_id' => $context->tenantId,
            'vaulter.ai.project_scope' => $context->projectScope,
            'vaulter.ai.run_id' => $runId,
        ]);

        $attempts = 0;
        $maximum = $this->limitInt('vaulter-ai.chat.max_generation_attempts', 5, 1, 2147483647);
        $scope = [];
        try {
            $input = $this->chat->turnInput($context, $session, $run);
            $scope = $input['resource_ids'];
            $mandate = $this->authority?->current($context, $runId);
            if ($mandate !== null) {
                if (array_diff($scope, $mandate->resources()) !== []) {
                    throw OfficeException::resourceUnavailable();
                }
                $this->authority->checkSources($context, $mandate);
            }
            $userMessage = ['role' => 'user', 'content' => $input['content']];
            if ($input['selection'] !== null) {
                $userMessage['selection'] = $input['selection'];
            }
            $messages = [...$this->chat->history($context, $session, $runId, $scope), $userMessage];
            if ($this->chat->cancellationRequested($context, $runId)) {
                $this->finish($context, $session, $runId, $lease, '', $scope);

                return null;
            }
            $calls = $this->ledger->calls($context, $runId, $lease);
            foreach ($calls as $call) {
                if ($this->chat->cancellationRequested($context, $runId)) {
                    $this->finish($context, $session, $runId, $lease, '', $scope);

                    return null;
                }
                $tool = $this->tools->deliver($context, $session, $runId, $lease, $call, $scope);
                if (in_array($tool['state'], self::WAITING_TOOL_STATES, true)) {
                    return $this->waitForTool($context, $session, $runId, $lease, $tool['state'], $scope);
                }
                $messages[] = $tool['message'];
            }
            if (! in_array($run->state, ['queued', 'awaiting_approval'], true)) {
                $this->delta($context, $session, $runId, $lease, 'assistant.interrupted', [], $scope);
            }

            return $this->generate($llm, $context, $session, $runId, $lease, $messages, $scope, $calls, $maximum, $attempts, $input['provider_connection']);
        } catch (OfficeException $exception) {
            if (in_array($exception->errorCode, [ErrorCode::CursorExpired, ErrorCode::ResourceUnavailable], true)) {
                $this->db->transaction(function () use ($context, $session, $runId, $lease, $exception): void {
                    $this->ledger->lockRun($context, $runId, $lease);
                    if ($this->db->query('ai_chat_sessions')->where('session_id', $session)->exists()) {
                        $this->chat->appendOnceForRun($context, $session, $runId, 'run.finished', [
                            'state' => 'rejected',
                            'error' => $exception->errorCode->value,
                        ], []);
                    }
                    $this->runs->finishRun($context, $runId, $lease, 'rejected');
                }, $context->tenantId);

                return null;
            }
            if ($this->chat->cancellationRequested($context, $runId)) {
                $this->finish($context, $session, $runId, $lease, '', $scope);

                return null;
            }
            if ($exception->errorCode === ErrorCode::TemporarilyUnavailable) {
                if ($attempts >= $maximum) {
                    $this->finish($context, $session, $runId, $lease, '', $scope, 'provider_unavailable');

                    return null;
                }
                $delay = $attempts >= 5 ? 60 : 5 * (2 ** max(0, $attempts - 1));
                $this->runs->releaseLease($context, $runId, $lease, delay: $delay);

                return $delay;
            }
            $this->finish($context, $session, $runId, $lease, '', $scope, $exception->errorCode, $exception->getMessage());

            return null;
        } catch (Throwable $exception) {
            if ($this->chat->cancellationRequested($context, $runId)) {
                $this->finish($context, $session, $runId, $lease, '', $scope);

                return null;
            }
            $this->runs->releaseLease($context, $runId, $lease);
            if ($this->secretStore !== null) {
                $masked = $this->secretStore->maskText($exception->getMessage());
                if ($masked !== $exception->getMessage()) {
                    throw new RuntimeException($masked, (int) $exception->getCode());
                }
            }

            throw $exception;
        } finally {
            Context::forget(['vaulter.ai.tenant_id', 'vaulter.ai.project_scope', 'vaulter.ai.run_id']);
        }
    }

    /**
     * @param  list<array<string,mixed>>  $messages
     * @param  list<string>  $scope
     * @param  list<array{id:string, step_id:int, state:string}>  $calls
     */
    private function generate(
        LlmPort $llm, CallContext $context, string $session, string $runId, string $lease,
        array $messages, array $scope, array $calls, int $maximum, int &$attempts, string $connection,
    ): ?int {
        $text = '';
        $outputBytes = 0;
        $profile = $this->policy->profile($context)->withProviderConnection($connection);
        $budgeted = $profile->maxTokens !== null || $profile->maxCostMicros !== null;
        $inputTokens = 0;
        $outputTokens = 0;
        if ($budgeted) {
            foreach ($this->runs->listSteps($context, $runId) as $step) {
                $inputTokens += min(PHP_INT_MAX - $inputTokens, $step->inputTokens ?? 0);
                $outputTokens += min(PHP_INT_MAX - $outputTokens, $step->outputTokens ?? 0);
            }
            if ($profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                $this->finish($context, $session, $runId, $lease, '', $scope, 'budget_exceeded');

                return null;
            }
        }
        $key = $this->secretStore?->status($connection)['configured'] === true
            ? $this->secretStore->resolve($connection)->apiKey()
            : '';
        $redactor = new AssistantTextRedactor($key);
        $deliveries = 0;
        $maxToolCalls = $this->limitInt('vaulter-ai.chat.max_tool_calls', self::MAX_TOOL_CALLS, 1, self::MAX_TOOL_CALLS);
        $maxOutputBytes = $this->limitInt('vaulter-ai.chat.max_output_bytes', self::MAX_OUTPUT_BYTES, 1024, self::MAX_OUTPUT_BYTES);
        $deltaBatchBytes = $this->limitInt('vaulter-ai.chat.delta_batch_bytes', self::DEFAULT_DELTA_BATCH_BYTES, 1, self::MAX_OUTPUT_BYTES);
        $deltaBatchNs = $this->limitInt('vaulter-ai.chat.delta_batch_ms', self::DEFAULT_DELTA_BATCH_MS, 1, 10_000) * 1_000_000;
        $deltaBuffer = '';
        $deltaBufferStartedNs = null;
        $progress = new ToolProgress;
        $progress->rebuildFromMessages($messages);

        $remaining = $this->runs->remainingSeconds($context, $runId);
        $deadline = hrtime(true) + min(70, $remaining ?? 70) * 1_000_000_000;
        $nextCancelCheck = 0;
        $cancelPollNs = $this->db->driver() === 'sqlite' ? self::SQLITE_CANCEL_POLL_NS : self::TRANSACTIONAL_CANCEL_POLL_NS;
        $requested = false;
        $cancelled = function () use ($deadline, $context, $runId, $cancelPollNs, &$nextCancelCheck, &$requested): bool {
            $now = hrtime(true);
            if ($now >= $deadline) {
                return true;
            }
            if (! $requested && $now >= $nextCancelCheck) {
                $requested = $this->chat->cancellationRequested($context, $runId);
                $nextCancelCheck = $now + $cancelPollNs;
            }

            return $requested;
        };
        while (! $cancelled()) {
            $mandate = $this->authority?->current($context, $runId);
            if ($mandate !== null) {
                $this->authority->checkSources($context, $mandate);
            }
            $hasUsage = false;
            $unavailable = function () use ($context, $session, $runId, $lease, $scope, $messages): void {
                // A failed follow-up answer says nothing about an earlier write.
                if (array_intersect(['office_prepare', 'office_commit'], array_filter(array_column($messages, 'name'), is_string(...))) !== []) {
                    return;
                }
                $this->db->transaction(function () use ($context, $session, $runId, $lease, $scope): void {
                    $this->ledger->lockRun($context, $runId, $lease);
                    if (! $this->chat->cancellationRequested($context, $runId)) {
                        $this->chat->appendOnceForRun($context, $session, $runId, 'assistant.interrupted', [
                            'reason' => 'provider_unavailable',
                        ], $scope);
                    }
                }, $context->tenantId);
            };
            $messages = ToolProgress::pruneSnapshots($messages);
            $catalog = $this->tools->catalog($context, $scope);
            $attempt = $this->db->transaction(function () use ($context, $runId, $lease, $maximum): ?int {
                $this->ledger->lockRun($context, $runId, $lease);

                return $this->runs->incrementGenerationAttempts($context, $runId, $maximum);
            }, $context->tenantId);
            if ($attempt === null) {
                $this->finish($context, $session, $runId, $lease, '', $scope, 'provider_unavailable');

                return null;
            }
            $attempts = $attempt;
            $this->chat->verifyTurnConsent($context, $session, $connection);
            $expired = static fn (): bool => hrtime(true) >= $deadline;
            $stream = $this->providerEvents($llm, $messages, $catalog, $profile, $cancelled, $unavailable, $expired);
            foreach ($stream as $event) {
                if ($event['type'] === 'toolInputStart' || $event['type'] === 'toolInputDelta') {
                    continue;
                }
                if ($event['type'] === 'usage') {
                    if ($hasUsage || $event['inputTokens'] < 0 || $event['outputTokens'] < 0) {
                        throw OfficeException::invalidInput();
                    }
                    $hasUsage = true;
                    $this->db->transaction(function () use ($context, $runId, $lease, $event): void {
                        $this->ledger->lockRun($context, $runId, $lease);
                        $this->runs->recordStep($context, $runId, OfficeOperation::Status, 'finished',
                            inputTokens: $event['inputTokens'], outputTokens: $event['outputTokens']);
                    }, $context->tenantId);
                    $inputTokens += min(PHP_INT_MAX - $inputTokens, $event['inputTokens']);
                    $outputTokens += min(PHP_INT_MAX - $outputTokens, $event['outputTokens']);
                    if ($profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                        if ($expired()) {
                            throw OfficeException::limitExceeded('budget_exceeded');
                        }
                        $this->finish($context, $session, $runId, $lease, '', $scope, 'budget_exceeded');

                        return null;
                    }

                    continue;
                }
                if ($event['type'] === 'error') {
                    throw new OfficeException($event['code']);
                }
                if ($event['type'] === 'finish' || $event['type'] === 'toolInputComplete') {
                    if ($budgeted && ! $hasUsage) {
                        $this->finish($context, $session, $runId, $lease, '', $scope, 'usage_unavailable');

                        return null;
                    }
                }
                if ($event['type'] === 'finish') {
                    $tail = $redactor->finish();
                    if ($tail !== '') {
                        if (strlen($text) + strlen($tail) > $maxOutputBytes) {
                            throw new OfficeException(ErrorCode::LimitExceeded);
                        }
                        $text .= $tail;
                        $deltaBuffer .= $tail;
                    }
                    $this->flushDeltaBuffer($context, $session, $runId, $lease, $scope, $deltaBuffer, $deltaBufferStartedNs);
                    $this->finish($context, $session, $runId, $lease, $text, $scope);

                    return null;
                }
                if ($event['type'] === 'textDelta') {
                    $outputBytes += strlen($event['text']);
                    if ($outputBytes > $maxOutputBytes || ! mb_check_encoding($event['text'], 'UTF-8')) {
                        throw new OfficeException(ErrorCode::LimitExceeded);
                    }
                    $safe = $redactor->push($event['text']);
                    if ($safe !== '') {
                        if (strlen($text) + strlen($safe) > $maxOutputBytes) {
                            throw new OfficeException(ErrorCode::LimitExceeded);
                        }
                        $text .= $safe;
                        $deltaBuffer .= $safe;
                        $deltaBufferStartedNs ??= hrtime(true);
                        if (strlen($deltaBuffer) >= $deltaBatchBytes || (hrtime(true) - $deltaBufferStartedNs) >= $deltaBatchNs) {
                            $this->flushDeltaBuffer($context, $session, $runId, $lease, $scope, $deltaBuffer, $deltaBufferStartedNs);
                        }
                    }

                    continue;
                }
                if ($this->chat->cancellationRequested($context, $runId)) {
                    $this->finish($context, $session, $runId, $lease, '', $scope);

                    return null;
                }
                $attempts = 0;
                $replay = $event['replayCallId'] ?? null;
                if (++$deliveries > $maxToolCalls || ($replay === null && count($calls) >= $maxToolCalls)) {
                    throw new OfficeException(ErrorCode::LimitExceeded);
                }
                $index = $replay === null ? count($calls) : array_search($replay, array_column($calls, 'id'), true);
                if ($index === false) {
                    throw OfficeException::invalidInput();
                }
                $this->flushDeltaBuffer($context, $session, $runId, $lease, $scope, $deltaBuffer, $deltaBufferStartedNs);
                try {
                    $this->tools->request($context, $session, $runId, $lease, $index + 1, $event['tool'], $event['input'], $scope);
                } catch (OfficeException $exception) {
                    if (! json_validate($event['input']) || ! in_array($exception->errorCode, [ErrorCode::ResourceUnavailable, ErrorCode::InvalidInput], true)) {
                        throw $exception;
                    }
                    $messages[] = [
                        'role' => 'tool',
                        'name' => $event['tool'],
                        'call_id' => 'rejected-'.$deliveries,
                        'arguments' => (object) [],
                        'response' => [
                            'ok' => false,
                            'error' => ['code' => $exception->errorCode->value],
                        ],
                    ];
                    unset($stream);

                    continue 2;
                }
                $calls = $this->ledger->calls($context, $runId, $lease);
                $call = $calls[$index];
                if ($this->chat->cancellationRequested($context, $runId)) {
                    $this->finish($context, $session, $runId, $lease, '', $scope);

                    return null;
                }
                $tool = $this->tools->deliver($context, $session, $runId, $lease, $call, $scope);
                if (in_array($tool['state'], self::WAITING_TOOL_STATES, true)) {
                    return $this->waitForTool($context, $session, $runId, $lease, $tool['state'], $scope);
                }
                $messages[] = $tool['message'];
                $verdict = $progress->recordMessage($tool['message']);
                if ($verdict['status'] === 'stop') {
                    throw OfficeException::limitExceeded($verdict['diagnostic'] ?? ToolProgress::DIAGNOSTIC_REPEATED_READ);
                }
                if ($verdict['status'] === 'hint') {
                    $messages[] = [
                        'role' => 'user',
                        'content' => 'System hint: identical read already returned the same result; reuse the previous tool result instead of reading again.',
                    ];
                }
                unset($stream);

                continue 2;
            }

            if ($requested || $this->chat->cancellationRequested($context, $runId)) {
                $this->finish($context, $session, $runId, $lease, '', $scope);

                return null;
            }

            // A provider disconnect must leave the turn resumable.
            $this->flushDeltaBuffer($context, $session, $runId, $lease, $scope, $deltaBuffer, $deltaBufferStartedNs);
            $unavailable();
            break;
        }

        if ($remaining !== null && $this->runs->remainingSeconds($context, $runId) === 0) {
            throw OfficeException::limitExceeded('max_run_seconds');
        }
        throw OfficeException::temporarilyUnavailable();
    }

    /**
     * Report failures from the provider only. Tool and storage failures have separate recovery paths.
     *
     * @param  list<array<string,mixed>>  $messages
     * @param  array<string,array<string,mixed>>  $tools
     * @param  Closure():bool  $cancelled
     * @param  Closure():void  $unavailable
     * @param  Closure():bool  $expired
     * @return iterable<LlmEvent>
     */
    private function providerEvents(
        LlmPort $llm, array $messages, array $tools, HostProfile $profile, Closure $cancelled, Closure $unavailable, Closure $expired,
    ): iterable {
        $bytes = 0;
        $reported = false;
        try {
            foreach ($llm->stream($messages, $tools, $profile, $cancelled) as $event) {
                $bytes += strlen($event['text'] ?? $event['delta'] ?? '');
                if ($event['type'] === 'usage') {
                    $reported = true;
                    yield $event;

                    continue;
                }
                if ($cancelled()) {
                    break;
                }
                if ($event['type'] === 'error' && $event['code'] === ErrorCode::TemporarilyUnavailable) {
                    throw OfficeException::temporarilyUnavailable();
                }
                yield $event;
            }
        } catch (Throwable $failure) {
            if ($expired()) {
                $timeout = match (true) {
                    $failure instanceof OfficeException => $failure->errorCode === ErrorCode::TemporarilyUnavailable,
                    $failure instanceof TimeoutException => true,
                    $failure instanceof RequestException => in_array($failure->response->status(), [408, 504], true),
                    $failure instanceof ConnectionException => preg_match('/timed out|timeout|curl error 28:/i', $failure->getMessage()) === 1,
                    default => false,
                };
                if (! $timeout) {
                    throw $failure;
                }
            } else {
                if (! $failure instanceof OfficeException || $failure->errorCode === ErrorCode::TemporarilyUnavailable) {
                    $unavailable();
                }

                throw $failure;
            }
        }

        // Adapters may stop silently or throw when the deadline callback fires.
        if ($expired() && ! $reported) {
            yield [
                'type' => 'usage',
                'inputTokens' => ContextAssembler::estimateTokens(json_encode([$messages, $tools], JSON_THROW_ON_ERROR)),
                'outputTokens' => (int) ceil($bytes / 4),
            ];
        }
    }

    /** @param list<string> $scope */
    private function flushDeltaBuffer(
        CallContext $context,
        string $session,
        string $runId,
        string $lease,
        array $scope,
        string &$deltaBuffer,
        int|float|null &$startedNs,
    ): void {
        if ($deltaBuffer === '') {
            return;
        }
        $this->delta($context, $session, $runId, $lease, 'assistant.delta', ['text' => $deltaBuffer], $scope);
        $deltaBuffer = '';
        $startedNs = null;
    }

    /** @param list<string> $scope */
    private function waitForTool(CallContext $context, string $session, string $runId, string $lease, string $state, array $scope): ?int
    {
        return $this->db->transaction(function () use ($context, $session, $runId, $lease, $state, $scope): ?int {
            $this->ledger->lockRun($context, $runId, $lease);
            if ($this->chat->cancellationRequested($context, $runId)) {
                $this->finish($context, $session, $runId, $lease, '', $scope);

                return null;
            }
            $waiting = $state === 'awaiting_approval';
            $this->runs->finishRun($context, $runId, $lease, $waiting ? 'awaiting_approval' : 'reconcile', recoveryDelay: $waiting ? 0 : 60);

            // Approval decisions wake the run. Only in-flight tools need another poll.
            return $waiting ? null : 5;
        }, $context->tenantId);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  list<string>  $scope
     */
    private function delta(CallContext $context, string $session, string $runId, string $lease, string $type, array $payload, array $scope): void
    {
        $this->db->transaction(function () use ($context, $session, $runId, $lease, $type, $payload, $scope): void {
            $this->ledger->lockRun($context, $runId, $lease);
            if ($type === 'assistant.delta' && $this->chat->cancellationRequested($context, $runId)) {
                throw OfficeException::temporarilyUnavailable();
            }
            $this->chat->append($context, $session, $runId, $type, $payload, $scope);
        }, $context->tenantId);
    }

    /** @param list<string> $scope */
    private function finish(
        CallContext $context, string $session, string $runId, string $lease, string $text, array $scope, ErrorCode|string|null $error = null,
        string $reason = 'budget_exceeded',
    ): void {
        $this->db->transaction(function () use ($context, $session, $runId, $lease, $text, $scope, $error, $reason): void {
            $this->ledger->lockRun($context, $runId, $lease);
            $cancelled = $this->chat->cancellationRequested($context, $runId);
            $state = $cancelled ? 'cancelled' : ($error === null ? 'completed' : 'rejected');
            if ($state === 'completed' && $text !== '') {
                $this->chat->finishAssistantMessage($context, $session, $runId, $text, $scope);
            }
            if (! $cancelled && ($error === ErrorCode::LimitExceeded || $error === 'budget_exceeded')) {
                $this->runs->stopBudgetInTransaction($context, $runId, $reason);
            }
            $errorCode = $error instanceof ErrorCode ? $error->value : $error;
            $this->chat->append($context, $session, $runId, 'run.finished', ['state' => $state, 'error' => $cancelled ? null : $errorCode], $scope);
            if (! $this->runs->finishRun($context, $runId, $lease, $state === 'cancelled' ? 'rejected' : $state)) {
                throw OfficeException::temporarilyUnavailable();
            }
        }, $context->tenantId);
    }

    private function limitInt(string $key, int $default, int $min, int $max): int
    {
        $configured = $this->config?->get($key, $default);
        if (! is_int($configured)) {
            return $default;
        }

        return max($min, min($max, $configured));
    }
}
