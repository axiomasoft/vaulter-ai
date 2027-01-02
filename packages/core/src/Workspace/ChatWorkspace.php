<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use RuntimeException;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ProviderSecretStore;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\OfficeRun;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\ExecuteChatRun;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\RunControls;
use Vaulter\Ai\Core\Persistence\RunRetention;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\ProposalDigest;
use WeakMap;

final readonly class ChatWorkspace
{
    public const int PAGE_SIZE = 100;

    private const int SNAPSHOT_EVENTS = 512;

    private const int HISTORY_TURNS = 12;

    private const int HISTORY_BYTES = 32768;

    private const int MAX_SELECTION_EXCERPT_BYTES = 2048;

    private const int MAX_SELECTION_ID_BYTES = 128;

    private const int MAX_SELECTION_ITEMS = 20;

    /** @var WeakMap<Connection, array<string, bool>> */
    private WeakMap $schemaChecks;

    public function __construct(
        private OfficeDatabase $db,
        private Runs $runs,
        private PayloadCipher $cipher,
        private Clock $clock,
        private ResourceDirectory $resources,
        private HostPolicy $policy,
        private Dispatcher $dispatcher,
        private ?ProviderSecretStore $secretStore = null,
        private ?ChatEventWakeup $wakeup = null,
        private ?OwnerRoutes $routes = null,
        private ?RunControls $controls = null,
    ) {
        $this->schemaChecks = new WeakMap;
    }

    /** Host entry point for opening a chat in an already authenticated workspace. */
    public function open(
        CallContext $context,
        int $retentionSeconds = 259200,
        ?string $resourceId = null,
        ?string $title = null,
        ?string $clientRequestId = null,
        ?string $provider = null,
        ?string $model = null,
        ?string $consentedRecipient = null,
    ): string {
        $retentionSeconds = $this->controls?->retention($context, $retentionSeconds) ?? $retentionSeconds;
        $profile = $this->policy->profile($context);
        $this->validatePreferences($profile, $provider, $model, $consentedRecipient);
        $revision = $profile->revision;
        if ($retentionSeconds < 1 || $revision === '' || mb_strlen($revision) > 128) {
            throw OfficeException::invalidInput();
        }
        if ($resourceId !== null && ! $this->isValidBoundedToken($resourceId, 255)) {
            throw OfficeException::invalidInput();
        }
        $cleanTitle = $title !== null ? mb_substr(trim(strip_tags($title)), 0, 160) : null;
        if ($cleanTitle === '') {
            $cleanTitle = null;
        }
        if ($clientRequestId !== null && ($clientRequestId === '' || strlen($clientRequestId) > 128)) {
            throw OfficeException::invalidInput();
        }

        return $this->db->transaction(function () use ($context, $revision, $retentionSeconds, $resourceId, $cleanTitle, $clientRequestId, $provider, $model, $consentedRecipient): string {
            $hasMemory = $this->hasMemoryColumns();
            if (! $hasMemory && ($resourceId !== null || $clientRequestId !== null)) {
                throw OfficeException::preconditionFailed();
            }
            if ($resourceId !== null && $this->resources->findAccessible($context, $resourceId)?->resourceId !== $resourceId) {
                throw OfficeException::resourceUnavailable();
            }
            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);
            $fields = [
                'tenant_id' => $context->tenantId,
                'project_scope' => $context->projectScope,
                'owner_subject' => $context->effectiveSubject,
                'profile_revision' => $revision,
                'retention_until' => $this->db->utcTimestamp($now->modify('+'.$retentionSeconds.' seconds')),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
            if ($hasMemory) {
                $fields += [
                    'resource_id' => $resourceId,
                    'title' => $cleanTitle ?? 'Новый диалог',
                    'client_request_id' => $clientRequestId,
                    'selected_provider' => $provider,
                    'selected_model' => $model,
                    'consented_recipient' => $consentedRecipient,
                    'last_activity_at' => $stamp,
                ];
            }
            $query = $this->db->query('ai_chat_sessions');
            if ($clientRequestId !== null) {
                $id = $this->db->newUuid();
                if ($query->insertOrIgnore($fields + ['session_id' => $id]) === 1) {
                    return $id;
                }
                $existing = $this->db->query('ai_chat_sessions')->where([
                    'tenant_id' => $context->tenantId,
                    'project_scope' => $context->projectScope,
                    'owner_subject' => $context->effectiveSubject,
                    'client_request_id' => $clientRequestId,
                ])->first();
                if ($existing === null || QueryRecord::raw($existing, 'resource_id') !== $resourceId
                    || QueryRecord::str($existing, 'state') === 'deleted' || $this->expired($existing)) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }

                return QueryRecord::str($existing, 'session_id');
            }
            if ($this->db->driver() === 'pgsql') {
                // The PostgreSQL processor returns the UUID generated by RETURNING.
                return (string) $query->insertGetId($fields, 'session_id');
            }

            $id = $this->db->newUuid();
            $query->insert($fields + ['session_id' => $id]);

            return $id;
        }, $context->tenantId);
    }

    /**
     * @param  list<string>  $scope
     * @param  array<string, mixed>|null  $selection
     */
    public function post(CallContext $context, string $sessionId, string $messageId, string $content, array $scope, ?array $selection = null): string
    {
        [$scope, $normalizedSelection, $digest] = $this->prepareUserMessagePayload($messageId, $content, $scope, $selection);

        return $this->db->transaction(function () use ($context, $sessionId, $messageId, $content, $scope, $normalizedSelection, $digest): string {
            $session = $this->session($context, $sessionId, lock: true);
            $resourceId = QueryRecord::nullableString($session, 'resource_id');
            if ($resourceId !== null && $scope !== [$resourceId]) {
                throw OfficeException::resourceUnavailable();
            }
            if (! $this->canRead($scope, $this->accessible($context, $scope))) {
                throw OfficeException::resourceUnavailable();
            }

            $message = $this->db->query('ai_chat_messages')->where('session_id', $sessionId)->where('message_id', $messageId)->first();
            if ($message !== null) {
                $stored = $this->db->decodeBinary(QueryRecord::raw($message, 'content_digest'));
                if (! hash_equals($stored, $digest) || QueryRecord::str($message, 'role') !== 'user') {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }
                $run = $this->runs->find($context, QueryRecord::str($message, 'run_id')) ?? throw OfficeException::resourceUnavailable();
            } else {
                $profile = $this->policy->profile($context);
                $revision = QueryRecord::str($session, 'profile_revision');
                if (QueryRecord::str($session, 'state') !== 'active' || $revision !== $profile->revision) {
                    throw OfficeException::preconditionFailed();
                }
                $connection = $this->turnConnection($profile, $session, QueryRecord::nullableString($session, 'selected_provider'));
                $now = $this->db->clockNow($this->clock);
                $until = $this->db->parseUtcTimestamp(QueryRecord::raw($session, 'retention_until'));
                $run = $this->runs->createOrFind(
                    $context,
                    'chat',
                    hash('sha256', $sessionId.':'.$messageId),
                    $revision,
                    ['session_id' => $sessionId, 'profile' => $context->profile, 'provider_connection' => $connection],
                    max(1, ($until?->getTimestamp() ?? 0) - $now->getTimestamp()),
                );
                $this->insertMessage($context, $sessionId, $messageId, $run->runId, 'user', $content, $scope, $digest, $normalizedSelection);
                $update = ['updated_at' => $this->db->utcTimestamp($now)];
                if ($this->hasMemoryColumns()) {
                    $update['last_activity_at'] = $this->db->utcTimestamp($now);
                }
                $this->sessionQuery($context, $sessionId)->update($update);
            }

            if (! RunStateReducer::terminal($run->state)) {
                $this->dispatch($context, $run->runId);
            }

            return $run->runId;
        }, $context->tenantId);
    }

    /** @return array{sessions:list<array<string,mixed>>, next_cursor:?string} */
    public function sessions(CallContext $context, ?string $cursor, ?string $resourceId = null, ?string $state = null): array
    {
        if ($cursor !== null && (! Str::isUuid($cursor) || $cursor !== strtolower($cursor))) {
            throw OfficeException::invalidInput();
        }
        if ($resourceId !== null && ! $this->isValidBoundedToken($resourceId, 255)) {
            throw OfficeException::invalidInput();
        }
        if ($state !== null && ! in_array($state, ['active', 'archived'], true)) {
            throw OfficeException::invalidInput();
        }

        return $this->db->transaction(function () use ($context, $cursor, $resourceId, $state): array {
            $hasMemory = $this->hasMemoryColumns();
            $query = $this->db->query('ai_chat_sessions')->where([
                'tenant_id' => $context->tenantId,
                'project_scope' => $context->projectScope,
                'owner_subject' => $context->effectiveSubject,
            ])->where('retention_until', '>', $this->db->utcTimestamp($this->db->clockNow($this->clock)));
            if ($hasMemory) {
                $query->where('state', '!=', 'deleted');
                if ($resourceId !== null) {
                    $query->where('resource_id', $resourceId);
                }
            }
            if ($state !== null) {
                $query->where('state', $state);
            }
            if (! $hasMemory && $resourceId !== null) {
                throw OfficeException::preconditionFailed();
            }
            if ($cursor !== null && $hasMemory) {
                $pivot = (clone $query)->where('session_id', $cursor)->first() ?? throw OfficeException::invalidInput();
                $query->whereRaw('(last_activity_at, session_id) < (?, ?)', [QueryRecord::raw($pivot, 'last_activity_at'), $cursor]);
            } elseif ($cursor !== null) {
                $query->where('session_id', '<', $cursor);
            }
            if ($hasMemory) {
                $query->orderByDesc('last_activity_at');
            }
            $sessions = [];
            $rows = $query->orderByDesc('session_id')->limit(self::PAGE_SIZE + 1)->get();
            $resourceMap = [];
            foreach ($rows as $row) {
                $rowResourceId = QueryRecord::nullableString($row, 'resource_id');
                if ($rowResourceId !== null && $rowResourceId !== '') {
                    $resourceMap[$rowResourceId] = $rowResourceId;
                }
            }
            $resources = array_values($resourceMap);
            $allowed = $this->accessible($context, $resources);
            foreach ($rows->take(self::PAGE_SIZE) as $row) {
                $bound = QueryRecord::nullableString($row, 'resource_id');
                if ($bound !== null && ! isset($allowed[$bound])) {
                    continue;
                }
                $entry = [
                    'session_id' => QueryRecord::str($row, 'session_id'),
                    'state' => QueryRecord::str($row, 'state'),
                    'last_seq' => QueryRecord::int($row, 'last_seq'),
                ];
                if ($hasMemory) {
                    $entry += [
                        'resource_id' => QueryRecord::raw($row, 'resource_id'),
                        'title' => QueryRecord::raw($row, 'title') ?? 'Новый диалог',
                        'selected_provider' => QueryRecord::raw($row, 'selected_provider'),
                        'selected_model' => QueryRecord::raw($row, 'selected_model'),
                        'consented_recipient' => QueryRecord::raw($row, 'consented_recipient'),
                        'last_activity_at' => QueryRecord::raw($row, 'last_activity_at'),
                        'updated_at' => QueryRecord::raw($row, 'updated_at'),
                    ];
                }
                $sessions[] = $entry;
            }

            $last = $rows->get(self::PAGE_SIZE - 1);

            return [
                'sessions' => $sessions,
                'next_cursor' => $rows->count() > self::PAGE_SIZE && $last !== null ? QueryRecord::str($last, 'session_id') : null,
            ];
        }, $context->tenantId);
    }

    public function archive(CallContext $context, string $sessionId): void
    {
        $this->db->transaction(function () use ($context, $sessionId): void {
            $this->session($context, $sessionId, lock: true);
            $this->sessionQuery($context, $sessionId)->update(['state' => 'archived']);
        }, $context->tenantId);
    }

    /** @return array{session_id:string, state:string} */
    public function unarchive(CallContext $context, string $sessionId): array
    {
        return $this->db->transaction(function () use ($context, $sessionId): array {
            $row = $this->session($context, $sessionId, lock: true);
            $bound = QueryRecord::nullableString($row, 'resource_id');
            if ($bound !== null && ! $this->canRead([$bound], $this->accessible($context, [$bound]))) {
                throw OfficeException::resourceUnavailable();
            }
            if (QueryRecord::str($row, 'state') === 'deleted') {
                throw OfficeException::resourceUnavailable();
            }
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $update = ['state' => 'active', 'updated_at' => $now];
            if ($this->hasMemoryColumns()) {
                $update['last_activity_at'] = $now;
            }
            $this->sessionQuery($context, $sessionId)->update($update);

            return ['session_id' => $sessionId, 'state' => 'active'];
        }, $context->tenantId);
    }

    /** @return array{session_id:string, title:string} */
    public function rename(CallContext $context, string $sessionId, string $title): array
    {
        $clean = mb_substr(trim(strip_tags($title)), 0, 160);
        if ($clean === '') {
            throw OfficeException::invalidInput();
        }

        return $this->db->transaction(function () use ($context, $sessionId, $clean): array {
            $this->session($context, $sessionId, lock: true);
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $this->sessionQuery($context, $sessionId)->update([
                'title' => $clean,
                'updated_at' => $now,
            ]);

            return ['session_id' => $sessionId, 'title' => $clean];
        }, $context->tenantId);
    }

    /**
     * Update selected provider/model; whenever the external recipient changes without matching explicit consent,
     * reset consented_recipient to null so the UI fails closed and asks for fresh confirmation.
     *
     * @return array{session_id:string, selected_provider:?string, selected_model:?string, consented_recipient:?string}
     */
    public function updatePreferences(
        CallContext $context,
        string $sessionId,
        ?string $provider,
        ?string $model,
        ?string $recipient,
        ?string $consentedRecipient,
    ): array {
        return $this->db->transaction(function () use ($context, $sessionId, $provider, $model, $recipient, $consentedRecipient): array {
            $row = $this->session($context, $sessionId, lock: true);
            if ($consentedRecipient !== null && ($recipient === '' || $recipient !== $consentedRecipient)) {
                throw OfficeException::invalidInput();
            }
            $this->validatePreferences($this->policy->profile($context), $provider ?? QueryRecord::nullableString($row, 'selected_provider'), $model, $consentedRecipient);
            $nextConsent = $consentedRecipient;
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $this->sessionQuery($context, $sessionId)->update([
                'selected_provider' => $provider ?? QueryRecord::raw($row, 'selected_provider'),
                'selected_model' => $model ?? QueryRecord::raw($row, 'selected_model'),
                'consented_recipient' => $nextConsent,
                'updated_at' => $now,
            ]);

            return [
                'session_id' => $sessionId,
                'selected_provider' => $provider ?? (is_string(QueryRecord::raw($row, 'selected_provider')) ? QueryRecord::str($row, 'selected_provider') : null),
                'selected_model' => $model ?? (is_string(QueryRecord::raw($row, 'selected_model')) ? QueryRecord::str($row, 'selected_model') : null),
                'consented_recipient' => is_string($nextConsent) ? $nextConsent : null,
            ];
        }, $context->tenantId);
    }

    /**
     * Permanently purge chat messages, rules, summaries, and events for this session while leaving document revisions untouched.
     *
     * @return array{session_id:string, state:string, provider_cleanup_state:?string}
     */
    public function deleteSession(CallContext $context, string $sessionId): array
    {
        return $this->db->transaction(function () use ($context, $sessionId): array {
            $this->session($context, $sessionId, lock: true);
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));

            if (! $this->hasMemoryColumns()) {
                throw OfficeException::preconditionFailed();
            }
            $this->eraseSessionRuns($context, $sessionId, $now);
            $this->db->query('ai_chat_messages')->where('session_id', $sessionId)->delete();
            $this->db->query('ai_chat_events')->where('session_id', $sessionId)->delete();
            if ($this->hasRulesTable()) {
                $this->db->query('ai_chat_rules')->where('session_id', $sessionId)->delete();
            }
            if ($this->hasSummariesTable()) {
                $this->db->query('ai_chat_summaries')->where('session_id', $sessionId)->delete();
            }

            $this->sessionQuery($context, $sessionId)->update([
                'state' => 'deleted',
                'title' => null,
                'consented_recipient' => null,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'session_id' => $sessionId,
                'state' => 'deleted',
                'provider_cleanup_state' => null,
            ];
        }, $context->tenantId);
    }

    private function eraseSessionRuns(CallContext $context, string $sessionId, string $now): void
    {
        // Only user messages have a unique run link. Other roles can span sessions.
        $messages = $this->db->query('ai_chat_messages')->select('run_id')->whereNotNull('run_id');
        $owned = $this->db->query('ai_runs')->where([
            'tenant_id' => $context->tenantId,
            'project_scope' => $context->projectScope,
            'effective_subject' => $context->effectiveSubject,
        ])->whereIn('run_id', (clone $messages)->where('session_id', $sessionId))
            ->whereNotIn('run_id', $messages->where('session_id', '!=', $sessionId));
        $locked = (clone $owned)->orderBy('run_id')->lockForUpdate()->pluck('run_id');
        if ($locked->isEmpty()) {
            return;
        }

        $ids = $owned->whereIn('run_id', $locked)->pluck('run_id');
        $runs = $this->db->query('ai_runs')->whereIn('run_id', $ids);
        $active = (clone $runs)->whereIn('state', Runs::ACTIVE_STATES);
        $active->update(['cancel_requested' => true, 'updated_at' => $now]);
        // Approval creates its dispatch under the proposal lock. Wait for any in-flight decision.
        $pending = $this->db->query('ai_run_steps')->whereIn('run_id', $active->select('run_id'))
            ->where('operation', OfficeOperation::Commit->value)->where('state', 'pending')->whereNull('receipt_id');
        $this->db->query('ai_proposals')->whereIn('proposal_id', (clone $pending)->select('proposal_id'))
            ->orderBy('proposal_id')->lockForUpdate()->pluck('proposal_id');
        $pending->whereNotExists($this->db->query('ai_dispatches')->select('proposal_id')
            ->whereColumn('proposal_id', $this->db->table('ai_run_steps').'.proposal_id'))
            ->update(['state' => 'failed', 'safe_error' => 'cancelled', 'updated_at' => $now,
                'key_id' => null, 'encrypted_resume_input' => null, 'encrypted_compact_result' => null]);

        $runs->update(['context_until' => $now, 'context_pruned_at' => null]);
        $this->db->query('ai_run_inputs')->whereIn('run_id', $ids)->delete();
        $settled = RunRetention::settled($this->db)->whereIn('run_id', $ids)->pluck('run_id');
        RunRetention::clearSteps($this->db->query('ai_run_steps')->whereIn('run_id', $settled));
    }

    /** @return list<array{rule_id:string, body:string, pinned:bool, updated_at:mixed}> */
    public function listRules(CallContext $context, string $sessionId): array
    {
        return $this->db->transaction(function () use ($context, $sessionId): array {
            $this->session($context, $sessionId);
            if (! $this->hasRulesTable()) {
                return [];
            }

            return $this->readRulesUnlocked($context, $sessionId);
        }, $context->tenantId);
    }

    /** @return array{rule_id:string, body:string, pinned:bool, updated_at:string} */
    public function addRule(CallContext $context, string $sessionId, string $body, bool $pinned = true): array
    {
        $clean = trim($body);
        if ($clean === '' || mb_strlen($clean) > 500) {
            throw OfficeException::invalidInput();
        }

        return $this->db->transaction(function () use ($context, $sessionId, $clean, $pinned): array {
            $this->session($context, $sessionId, lock: true);
            $ruleId = $this->db->newUuid();
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $aad = $this->aad($context, 'ai_chat_rules', $sessionId, $ruleId, 'rule', []);
            $encrypted = $this->cipher->encrypt(['body' => $clean], $aad);
            $this->db->query('ai_chat_rules')->insert([
                'rule_id' => $ruleId,
                'session_id' => $sessionId,
                'tenant_id' => $context->tenantId,
                'project_scope' => $context->projectScope,
                'owner_subject' => $context->effectiveSubject,
                'pinned' => $pinned,
                'key_id' => $encrypted['key_id'],
                'encrypted_body' => $this->db->binaryLiteral($encrypted['ciphertext']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['rule_id' => $ruleId, 'body' => $clean, 'pinned' => $pinned, 'updated_at' => $now];
        }, $context->tenantId);
    }

    /** @return array{rule_id:string, body:string, pinned:bool, updated_at:string} */
    public function updateRule(CallContext $context, string $sessionId, string $ruleId, ?string $body, ?bool $pinned): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $ruleId, $body, $pinned): array {
            $this->session($context, $sessionId, lock: true);
            $existing = $this->db->query('ai_chat_rules')
                ->where(['rule_id' => $ruleId, 'session_id' => $sessionId, 'owner_subject' => $context->effectiveSubject])
                ->first() ?? throw OfficeException::resourceUnavailable();
            $aad = $this->aad($context, 'ai_chat_rules', $sessionId, $ruleId, 'rule', []);
            $current = $this->cipher->decrypt(
                QueryRecord::str($existing, 'key_id'),
                $this->db->decodeBinary(QueryRecord::raw($existing, 'encrypted_body')),
                $aad,
            );
            $nextBody = $body !== null ? trim($body) : (is_string($current['body'] ?? null) ? $current['body'] : '');
            if ($nextBody === '' || mb_strlen($nextBody) > 500) {
                throw OfficeException::invalidInput();
            }
            $nextPinned = $pinned ?? QueryRecord::bool($existing, 'pinned');
            $encrypted = $this->cipher->encrypt(['body' => $nextBody], $aad);
            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $this->db->query('ai_chat_rules')
                ->where(['rule_id' => $ruleId, 'session_id' => $sessionId])
                ->update([
                    'pinned' => $nextPinned,
                    'key_id' => $encrypted['key_id'],
                    'encrypted_body' => $this->db->binaryLiteral($encrypted['ciphertext']),
                    'updated_at' => $now,
                ]);

            return ['rule_id' => $ruleId, 'body' => $nextBody, 'pinned' => $nextPinned, 'updated_at' => $now];
        }, $context->tenantId);
    }

    public function deleteRule(CallContext $context, string $sessionId, string $ruleId): void
    {
        $this->db->transaction(function () use ($context, $sessionId, $ruleId): void {
            $this->session($context, $sessionId, lock: true);
            $this->db->query('ai_chat_rules')
                ->where(['rule_id' => $ruleId, 'session_id' => $sessionId, 'owner_subject' => $context->effectiveSubject])
                ->delete();
        }, $context->tenantId);
    }

    /** @return array{message_id:string, applied_revision_id:string, applied_block_id:?string, applied_command_id:?string, status:string} */
    public function confirmProposal(
        CallContext $context,
        string $sessionId,
        string $messageId,
        string $appliedRevisionId,
        ?string $appliedBlockId = null,
        ?string $commandId = null,
    ): array {
        return $this->db->transaction(function () use ($context, $sessionId, $messageId, $appliedRevisionId, $appliedBlockId, $commandId): array {
            $this->session($context, $sessionId, lock: true);
            $row = $this->db->query('ai_chat_messages')
                ->where(['session_id' => $sessionId, 'message_id' => $messageId])
                ->first() ?? throw OfficeException::resourceUnavailable();
            $rawProposal = QueryRecord::raw($row, 'proposal_json');
            $proposal = is_string($rawProposal) ? json_decode($rawProposal, true) : (is_array($rawProposal) ? $rawProposal : []);
            if (QueryRecord::str($row, 'role') !== 'assistant' || ! is_array($proposal)
                || ! in_array($proposal['status'] ?? null, ['pending', 'applied'], true)) {
                throw OfficeException::preconditionFailed();
            }
            if ($appliedRevisionId === '' || $appliedRevisionId === 'pending'
                || ($proposal['status'] === 'applied' && (QueryRecord::raw($row, 'applied_revision_id') !== $appliedRevisionId
                    || QueryRecord::raw($row, 'applied_block_id') !== $appliedBlockId
                    || QueryRecord::raw($row, 'applied_command_id') !== $commandId))) {
                throw OfficeException::preconditionFailed();
            }
            $proposal['status'] = 'applied';
            $proposal['applied_revision_id'] = $appliedRevisionId;
            $proposal['applied_block_id'] = $appliedBlockId;
            $this->db->query('ai_chat_messages')
                ->where(['session_id' => $sessionId, 'message_id' => $messageId])
                ->update([
                    'proposal_json' => json_encode($proposal, JSON_THROW_ON_ERROR),
                    'applied_revision_id' => $appliedRevisionId,
                    'applied_block_id' => $appliedBlockId,
                    'applied_command_id' => $commandId,
                ]);

            return [
                'message_id' => $messageId,
                'applied_revision_id' => $appliedRevisionId,
                'applied_block_id' => $appliedBlockId,
                'applied_command_id' => $commandId,
                'status' => 'applied',
            ];
        }, $context->tenantId);
    }

    /** @return array{message_id:string, status:string} */
    public function rejectProposal(CallContext $context, string $sessionId, string $messageId): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $messageId): array {
            $this->session($context, $sessionId, lock: true);
            $row = $this->db->query('ai_chat_messages')
                ->where(['session_id' => $sessionId, 'message_id' => $messageId])
                ->first() ?? throw OfficeException::resourceUnavailable();
            $rawProposal = QueryRecord::raw($row, 'proposal_json');
            $proposal = is_string($rawProposal) ? json_decode($rawProposal, true) : (is_array($rawProposal) ? $rawProposal : []);
            if (QueryRecord::str($row, 'role') !== 'assistant' || ! is_array($proposal)
                || ! in_array($proposal['status'] ?? null, ['pending', 'rejected'], true)) {
                throw OfficeException::preconditionFailed();
            }
            $proposal['status'] = 'rejected';
            $this->db->query('ai_chat_messages')
                ->where(['session_id' => $sessionId, 'message_id' => $messageId])
                ->update(['proposal_json' => json_encode($proposal, JSON_THROW_ON_ERROR)]);

            return ['message_id' => $messageId, 'status' => 'rejected'];
        }, $context->tenantId);
    }

    public function cancel(CallContext $context, string $sessionId, string $runId): string
    {
        return $this->db->transaction(function () use ($context, $sessionId, $runId): string {
            $query = $this->ownedChatRun($context, $runId);
            if ($this->db->driver() !== 'pgsql') {
                (clone $query)->update(['cancel_requested' => $this->db->connection()->raw('cancel_requested')]);
            }
            $run = $query->lockForUpdate()->first() ?? throw OfficeException::resourceUnavailable();
            $this->session($context, $sessionId, lock: true);
            $scope = $this->storedScope($this->runMessage($sessionId, $runId) ?? throw OfficeException::resourceUnavailable());
            if (! $this->canRead($scope, $this->accessible($context, $scope))) {
                throw OfficeException::resourceUnavailable();
            }

            $state = QueryRecord::str($run, 'state');
            if (in_array($state, ['completed', 'rejected'], true)) {
                return QueryRecord::bool($run, 'cancel_requested') ? 'cancelled' : $state;
            }
            $now = $this->db->clockNow($this->clock);
            $fields = ['cancel_requested' => true, 'updated_at' => $this->db->utcTimestamp($now)];
            if ($this->db->parseUtcTimestamp(QueryRecord::raw($run, 'lease_until')) > $now) {
                $query->update($fields);

                return 'cancelling';
            }
            $query->update($fields + ['state' => 'rejected', 'lease_token' => null, 'lease_until' => null]);
            $this->append($context, $sessionId, $runId, 'run.finished', ['state' => 'cancelled', 'error' => null], $scope);

            return 'cancelled';
        }, $context->tenantId);
    }

    /** @phpstan-impure */
    public function cancellationRequested(CallContext $context, string $runId): bool
    {
        $read = fn (): bool => $this->ownedChatRun($context, $runId)->where('cancel_requested', true)->exists();

        // PostgreSQL tenant policies can depend on the transaction-local tenant setting.
        return $this->db->driver() === 'sqlite' ? $read() : $this->db->transaction($read, $context->tenantId);
    }

    public function retry(CallContext $context, string $sessionId, string $runId): string
    {
        return $this->db->transaction(function () use ($context, $sessionId, $runId): string {
            $session = $this->session($context, $sessionId, lock: true);
            $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
            if ($run->channel !== 'chat' || ($run->input['session_id'] ?? null) !== $sessionId
                || ($run->input['profile'] ?? null) !== $context->profile) {
                throw OfficeException::resourceUnavailable();
            }
            if (! in_array($run->state, ['cancelled', 'rejected'], true)) {
                throw OfficeException::preconditionFailed();
            }
            $input = $this->turnInput($context, $sessionId, $run);
            $source = $this->runMessage($sessionId, $runId) ?? throw OfficeException::resourceUnavailable();
            $now = $this->db->clockNow($this->clock);
            $until = $this->db->parseUtcTimestamp(QueryRecord::raw($session, 'retention_until'));
            $retry = $this->runs->createOrFind($context, 'chat', hash('sha256', 'retry:'.$runId),
                QueryRecord::str($session, 'profile_revision'),
                ['session_id' => $sessionId, 'profile' => $context->profile, 'retry_of' => $runId, 'provider_connection' => $input['provider_connection']],
                max(1, ($until?->getTimestamp() ?? 0) - $now->getTimestamp()));
            if ($this->runMessage($sessionId, $retry->runId) === null) {
                $this->insertMessage($context, $sessionId, $this->db->newUuid(), $retry->runId, 'user',
                    $input['content'], $input['resource_ids'], $this->db->decodeBinary(QueryRecord::raw($source, 'content_digest')), $input['selection']);
                $update = ['updated_at' => $this->db->utcTimestamp($now)];
                if ($this->hasMemoryColumns()) {
                    $update['last_activity_at'] = $this->db->utcTimestamp($now);
                }
                $this->sessionQuery($context, $sessionId)->update($update);
            }
            if (! RunStateReducer::terminal($retry->state)) {
                $this->dispatch($context, $retry->runId);
            }

            return $retry->runId;
        }, $context->tenantId);
    }

    private function ownedChatRun(CallContext $context, string $runId): Builder
    {
        if (! Str::isUuid($runId) || $runId !== strtolower($runId)) {
            throw OfficeException::resourceUnavailable();
        }

        return $this->db->query('ai_runs')->useWritePdo()->where([
            'run_id' => $runId,
            'channel' => 'chat',
            'tenant_id' => $context->tenantId,
            'project_scope' => $context->projectScope,
            'effective_subject' => $context->effectiveSubject,
        ]);
    }

    private function dispatch(CallContext $context, string $runId): void
    {
        $this->db->afterCommit(function () use ($context, $runId): void {
            new ExecuteChatRun($context->tenantId, $runId)->dispatchTo($this->dispatcher);
        });
    }

    /**
     * Bind an already created external channel run (e.g. laravel-ai / agentools) into a chat session.
     *
     * @param  list<string>  $scope
     * @param  array<string, mixed>|null  $selection
     */
    public function linkExternalRunMessage(
        CallContext $context,
        string $sessionId,
        string $messageId,
        string $runId,
        string $content,
        array $scope,
        ?array $selection = null,
    ): void {
        [$scope, $normalizedSelection, $digest] = $this->prepareUserMessagePayload($messageId, $content, $scope, $selection);

        $this->db->transaction(function () use ($context, $sessionId, $messageId, $runId, $content, $scope, $normalizedSelection, $digest): void {
            $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
            $resourceId = $run->input['resource_id'] ?? null;
            if ($run->channel === 'chat' || $run->sourceEventId !== $messageId || ! is_string($resourceId)
                || $scope !== [$resourceId] || ($run->input['chat_session_id'] ?? null) !== $sessionId) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }
            $session = $this->session($context, $sessionId, lock: true);
            if (! $this->canRead($scope, $this->accessible($context, $scope))) {
                throw OfficeException::resourceUnavailable();
            }

            $message = $this->db->query('ai_chat_messages')->where('session_id', $sessionId)->where('message_id', $messageId)->first();
            if ($message !== null) {
                $stored = $this->db->decodeBinary(QueryRecord::raw($message, 'content_digest'));
                if (! hash_equals($stored, $digest) || QueryRecord::str($message, 'role') !== 'user' || QueryRecord::str($message, 'run_id') !== $runId) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }

                return;
            }

            if (QueryRecord::str($session, 'state') !== 'active') {
                throw OfficeException::preconditionFailed();
            }
            $this->insertMessage($context, $sessionId, $messageId, $runId, 'user', $content, $scope, $digest, $normalizedSelection);
            $now = $this->db->clockNow($this->clock);
            $this->sessionQuery($context, $sessionId)->update(['updated_at' => $this->db->utcTimestamp($now)]);
        }, $context->tenantId);
    }

    /**
     * Resolve the owning chat session and resource scope for a run linked to any chat message.
     *
     * @return array{session_id:string, scope:list<string>}|null
     */
    public function sessionBindingForRun(CallContext $context, string $runId): ?array
    {
        return $this->db->transaction(function () use ($context, $runId): ?array {
            $row = $this->db->query('ai_chat_messages')
                ->where('run_id', $runId)
                ->where('role', 'user')
                ->first();
            if ($row === null) {
                return null;
            }
            $sessionId = QueryRecord::str($row, 'session_id');
            $session = $this->sessionQuery($context, $sessionId)->first();
            if ($session === null || $this->expired($session)) {
                return null;
            }

            return [
                'session_id' => $sessionId,
                'scope' => $this->storedScope($row),
            ];
        }, $context->tenantId);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $scope
     */
    public function appendOnceForRun(CallContext $context, string $sessionId, string $runId, string $type, array $payload, array $scope): ?int
    {
        $dedupeKey = hash('sha256', json_encode([
            $payload['call_id'] ?? null,
            $payload['proposal_id'] ?? null,
            $payload['state'] ?? null,
        ], JSON_THROW_ON_ERROR));

        return $this->db->transaction(function () use ($context, $sessionId, $runId, $type, $payload, $scope, $dedupeKey): ?int {
            $session = $this->session($context, $sessionId, lock: true);
            if ($this->runMessage($sessionId, $runId) === null) {
                throw OfficeException::resourceUnavailable();
            }

            $duplicate = $this->db->query('ai_chat_events')
                ->where('session_id', $sessionId)
                ->where('run_id', $runId)
                ->where('event_type', $type)
                ->where('dedupe_key', $dedupeKey)
                ->exists();
            if ($duplicate) {
                return null;
            }

            $seq = QueryRecord::int($session, 'last_seq') + 1;
            $aad = $this->aad($context, 'ai_chat_events', $sessionId, (string) $seq, $type, $scope);
            $encrypted = $this->cipher->encrypt($payload, $aad);
            $stamp = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $this->sessionQuery($context, $sessionId)->update(['last_seq' => $seq, 'updated_at' => $stamp]);
            $fields = [
                'session_id' => $sessionId,
                'seq' => $seq,
                'run_id' => $runId,
                'event_type' => $type,
                'resource_scope_json' => json_encode($scope, JSON_THROW_ON_ERROR),
                'key_id' => $encrypted['key_id'],
                'encrypted_payload' => $this->db->binaryLiteral($encrypted['ciphertext']),
                'dedupe_key' => $dedupeKey,
                'created_at' => $stamp,
            ];
            if ($this->db->driver() !== 'pgsql') {
                $fields['event_id'] = $this->db->newUuid();
            }
            $this->db->query('ai_chat_events')->insert($fields);
            $this->wakeup?->notify($sessionId);

            return $seq;
        }, $context->tenantId);
    }

    /**
     * @param  list<string>  $scope
     * @param  array<string, mixed>|null  $selection
     * @return array{0:list<string>, 1:?array<string,mixed>, 2:string}
     */
    private function prepareUserMessagePayload(string $messageId, string $content, array $scope, ?array $selection): array
    {
        if ($messageId === '' || strlen($messageId) > 255 || str_contains($messageId, "\0")
            || ! mb_check_encoding($messageId, 'UTF-8') || trim($content) === ''
            || strlen($content) > 65536 || ! mb_check_encoding($content, 'UTF-8') || count($scope) > 20) {
            throw OfficeException::invalidInput();
        }
        foreach ($scope as $id) {
            if ($id === '' || strlen($id) > 255 || str_contains($id, "\0") || ! mb_check_encoding($id, 'UTF-8')) {
                throw OfficeException::invalidInput();
            }
        }
        $scope = array_values(array_unique($scope));
        sort($scope, SORT_STRING);
        $normalizedSelection = $this->normalizeSelection($selection, $scope);
        $digestInput = ['content' => $content, 'resource_ids' => $scope];
        if ($normalizedSelection !== null) {
            $digestInput['selection'] = $normalizedSelection;
        }
        $canonicalInput = json_decode(
            json_encode($digestInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );
        $digest = hash('sha256', ProposalDigest::canonicalize($canonicalInput), true);

        return [$scope, $normalizedSelection, $digest];
    }

    /** @return array{session_id:string, state:string, profile_revision:string, last_seq:int, provider:array{configured:bool, connection:string, driver:?string, model:?string, hint:?string}, runs:list<array<string,mixed>>, tool_calls:list<array<string,mixed>>, messages:list<array<string,mixed>>, next_before:?string, live_fragments:list<array{run_id:?string, seqs:list<int>, text:string, interrupted:bool, hidden:bool, reason?:string}>} */
    public function show(CallContext $context, string $sessionId, ?string $before = null): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $before): array {
            $session = $this->session($context, $sessionId);
            $lastSeq = QueryRecord::int($session, 'last_seq');
            $messages = [];
            $runsOut = [];
            $externalRuns = [];
            $callsOut = [];
            $profile = $this->policy->profile($context);

            $query = $this->db->query('ai_chat_messages')->where('session_id', $sessionId);
            if ($before !== null) {
                if (! $this->isValidBoundedToken($before, 255)) {
                    throw OfficeException::invalidInput();
                }
                $bookmark = (clone $query)->where('message_id', $before)->first(['created_at'])
                    ?? throw new OfficeException(ErrorCode::CursorExpired);
                $created = QueryRecord::str($bookmark, 'created_at');
                $query->where(static function (Builder $older) use ($created, $before): void {
                    $older->where('created_at', '<', $created)->orWhere(static function (Builder $sameTime) use ($created, $before): void {
                        $sameTime->where('created_at', $created)->where('message_id', '<', $before);
                    });
                });
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('message_id')->limit(self::PAGE_SIZE + 1)->get();
            $hasOlder = $rows->count() > self::PAGE_SIZE;
            $rows = $rows->take(self::PAGE_SIZE);
            $oldest = $rows->last();
            $allScopeIds = $this->collectScope($rows);
            $runIds = [];
            /** @var array<string, list<string>> $runScopeByRunId */
            $runScopeByRunId = [];
            foreach ($rows as $row) {
                $rid = QueryRecord::raw($row, 'run_id');
                if (is_string($rid) && $rid !== '') {
                    $runIds[$rid] = $rid;
                    if (QueryRecord::str($row, 'role') === 'user') {
                        $runScopeByRunId[$rid] = $this->storedScope($row);
                    }
                }
            }

            $callRows = $runIds === []
                ? []
                : $this->db->query('ai_tool_calls')
                    ->whereIn('run_id', array_values($runIds))
                    ->orderBy('run_id')
                    ->orderBy('step_id')
                    ->get()
                    ->all();
            $steps = [];
            foreach ($this->runs->listStepsByRunIdsInTransaction($context, array_values($runIds)) as $rid => $runSteps) {
                foreach ($runSteps as $step) {
                    $steps[$rid.':'.$step->stepId] = $step;
                    if ($step->resourceId !== null && $step->resourceId !== '') {
                        $allScopeIds[] = $step->resourceId;
                    }
                }
            }
            $allScopeIds = array_values(array_unique($allScopeIds));
            $allowed = $this->accessible($context, $allScopeIds);

            $hasMemory = $this->hasMemoryColumns();
            $completedAssistantRuns = [];
            foreach ($rows->reverse() as $row) {
                $scope = $this->storedScope($row);
                $id = QueryRecord::str($row, 'message_id');
                $role = QueryRecord::str($row, 'role');
                if ($role === 'assistant') {
                    $completedAssistantRuns[QueryRecord::str($row, 'run_id')] = true;
                }
                $decoded = $this->canRead($scope, $allowed) ? $this->messagePayload($context, $sessionId, $row, $scope) : null;
                if ($decoded === null) {
                    $messages[] = ['message_id' => $id, 'hidden' => true];

                    continue;
                }
                $item = [
                    'message_id' => $id,
                    'role' => $role,
                    'run_id' => QueryRecord::raw($row, 'run_id'),
                    'content' => $decoded['content'],
                ];
                if ($decoded['selection'] !== null) {
                    $item['selection'] = $decoded['selection'];
                }
                if ($hasMemory) {
                    $rawProp = QueryRecord::raw($row, 'proposal_json');
                    if ($rawProp !== null) {
                        $item['proposal'] = is_string($rawProp) ? json_decode($rawProp, true) : $rawProp;
                    }
                    $rawRev = QueryRecord::raw($row, 'applied_revision_id');
                    if (is_string($rawRev) && $rawRev !== '') {
                        $item['applied_revision_id'] = $rawRev;
                    }
                    $rawBlk = QueryRecord::raw($row, 'applied_block_id');
                    if (is_string($rawBlk) && $rawBlk !== '') {
                        $item['applied_block_id'] = $rawBlk;
                    }
                    $rawUsage = QueryRecord::raw($row, 'usage_json');
                    if ($rawUsage !== null) {
                        $item['usage'] = is_string($rawUsage) ? json_decode($rawUsage, true) : $rawUsage;
                    }
                    $rawProv = QueryRecord::raw($row, 'provider');
                    if (is_string($rawProv)) {
                        $item['provider'] = $rawProv;
                    }
                    $rawModel = QueryRecord::raw($row, 'model');
                    if (is_string($rawModel)) {
                        $item['model'] = $rawModel;
                    }
                }
                $messages[] = $item;
            }

            $runsById = $this->runs->findByIdsInTransaction($context, array_values($runIds), includeInput: false);
            foreach (array_values($runIds) as $rid) {
                $run = $runsById[$rid] ?? null;
                if ($run !== null) {
                    if ($run->channel !== 'chat') {
                        $externalRuns[$rid] = $run->state;
                    }
                    $runsOut[] = [
                        'run_id' => $run->runId,
                        'state' => $run->state,
                        'channel' => $run->channel,
                        'created_at' => $run->createdAt->format('Y-m-d\TH:i:s\Z'),
                        'updated_at' => $run->updatedAt->format('Y-m-d\TH:i:s\Z'),
                    ];
                }
            }

            // A delivered owner route can precede the chat worker or its final SSE event.
            // Reconcile visible calls in a single scoped query without resuming the model.
            $unresolved = [];
            $commits = [];
            foreach ($callRows as $callRow) {
                $proposal = QueryRecord::raw($callRow, 'proposal_id');
                if (! is_string($proposal)) {
                    continue;
                }
                $operation = QueryRecord::str($callRow, 'tool_name');
                if ($operation === OfficeOperation::Commit->value) {
                    $commits[$proposal] = true;
                }
                if (QueryRecord::raw($callRow, 'receipt_id') === null
                    && in_array($operation, [OfficeOperation::Commit->value, OfficeOperation::Prepare->value], true)) {
                    $unresolved[$proposal] = $proposal;
                }
            }
            $settlements = $this->routes?->forProposalsInTransaction($context, array_values($unresolved), $context->effectiveSubject) ?? [];
            foreach ($callRows as $callRow) {
                $rid = QueryRecord::str($callRow, 'run_id');
                $cid = QueryRecord::str($callRow, 'call_id');
                $sid = QueryRecord::int($callRow, 'step_id');
                $step = $steps[$rid.':'.$sid] ?? null;
                $stepResource = $step?->resourceId;
                $requiredScope = $stepResource !== null && $stepResource !== ''
                    ? [$stepResource]
                    : ($runScopeByRunId[$rid] ?? []);
                if ($requiredScope !== [] && ! $this->canRead($requiredScope, $allowed)) {
                    $callsOut[] = [
                        'call_id' => $cid,
                        'run_id' => $rid,
                        'hidden' => true,
                    ];

                    continue;
                }
                $state = QueryRecord::str($callRow, 'state');
                if ($state === 'awaiting_approval' && isset($runsById[$rid]) && RunStateReducer::terminal($runsById[$rid]->state)) {
                    $state = 'finished';
                }
                $proposalId = QueryRecord::raw($callRow, 'proposal_id');
                $commandId = QueryRecord::raw($callRow, 'command_id');
                $receiptId = QueryRecord::raw($callRow, 'receipt_id');
                $route = is_string($proposalId) ? ($settlements[$proposalId] ?? null) : null;
                $result = $step?->compactResult['result'] ?? null;
                $matchesCall = $route !== null && match ($step?->operation) {
                    OfficeOperation::Commit => $step->proposalId === $route->proposalId,
                    OfficeOperation::Prepare => ! isset($commits[$route->proposalId]) && is_array($result)
                        && ($result['proposal_id'] ?? null) === $route->proposalId,
                    default => false,
                };
                if ($matchesCall && $route->receiptId !== null && $receiptId === null
                    && $stepResource === $route->resourceId && ($commandId === null || $commandId === $route->commandId)
                    && $this->canRead($runScopeByRunId[$rid] ?? [], $allowed)) {
                    $state = 'committed';
                    $commandId = $route->commandId;
                    $receiptId = $route->receiptId;
                }
                $verification = $step?->compactResult['verification'] ?? null;
                $verificationFailed = $step?->operation === OfficeOperation::Commit && $state === 'committed' && is_array($verification);
                $receiptVerified = is_string($receiptId) && $state === 'verified' && (
                    $step?->operation === OfficeOperation::Commit
                    || ($step?->operation === OfficeOperation::Verify && is_array($result) && ($result['outcome'] ?? null) === 'passed'
                        && ($result['mode'] ?? 'at_commit') === 'at_commit' && ($result['receipt_id'] ?? $receiptId) === $receiptId)
                );
                $callsOut[] = [
                    'call_id' => $cid,
                    'run_id' => $rid,
                    'step_id' => $sid,
                    'tool' => QueryRecord::str($callRow, 'tool_name'),
                    'tool_version' => QueryRecord::str($callRow, 'tool_version'),
                    'state' => $state,
                    'resource_id' => $stepResource,
                    'proposal_id' => $proposalId,
                    'command_id' => $commandId,
                    'receipt_id' => $receiptId,
                    'receipt_verified' => $receiptVerified,
                    'receipt_verification_failed' => $verificationFailed,
                ];
            }

            $selectedProvider = $hasMemory ? QueryRecord::nullableString($session, 'selected_provider') : null;
            $effectiveConnection = $this->sessionProviderConnection($profile, $selectedProvider);
            $provider = $effectiveConnection !== null && $this->secretStore !== null
                ? $this->withTenantSecretContext($context->tenantId, fn (): array => $this->secretStore->status($effectiveConnection))
                : [
                    'configured' => false,
                    'connection' => $selectedProvider ?? $profile->providerConnection ?? '',
                    'driver' => null,
                    'model' => null,
                    'hint' => null,
                ];

            $result = [
                'session_id' => $sessionId,
                'state' => QueryRecord::str($session, 'state'),
                'profile_revision' => QueryRecord::str($session, 'profile_revision'),
                'last_seq' => $lastSeq,
                'provider' => $provider,
                'runs' => $runsOut,
                'tool_calls' => [...$callsOut, ...$this->externalToolCalls($context, $sessionId, $lastSeq, $externalRuns, $steps, $allowed)],
                'messages' => $messages,
                'next_before' => $hasOlder && $oldest !== null ? QueryRecord::str($oldest, 'message_id') : null,
                'live_fragments' => $this->liveFragments($context, $sessionId, $lastSeq, array_values($runIds), $completedAssistantRuns, $allowed),
            ];
            if ($hasMemory) {
                $result['resource_id'] = QueryRecord::raw($session, 'resource_id');
                $result['title'] = QueryRecord::raw($session, 'title') ?? 'Новый диалог';
                $result['selected_provider'] = QueryRecord::raw($session, 'selected_provider');
                $result['selected_model'] = QueryRecord::raw($session, 'selected_model');
                $result['consented_recipient'] = QueryRecord::raw($session, 'consented_recipient');
                $result['last_activity_at'] = QueryRecord::raw($session, 'last_activity_at');
                $result['rules'] = $this->readRulesUnlocked($context, $sessionId);
                $result['summary'] = $this->readSummaryUnlocked($context, $sessionId);
            }

            return $result;
        }, $context->tenantId);
    }

    /** @return array{content:string, resource_ids:list<string>, selection:?array<string,mixed>, provider_connection:string} */
    public function turnInput(CallContext $context, string $sessionId, string|OfficeRun $runId): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $runId): array {
            $run = is_string($runId) ? $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable() : $runId;
            $connection = $run->input['provider_connection'] ?? null;
            $session = $this->session($context, $sessionId);
            $profile = $this->policy->profile($context);
            if (QueryRecord::str($session, 'state') !== 'active'
                || QueryRecord::str($session, 'profile_revision') !== $profile->revision
                || ($connection !== null && ! is_string($connection))) {
                throw OfficeException::preconditionFailed();
            }
            $row = $this->runMessage($sessionId, $run->runId) ?? throw OfficeException::resourceUnavailable();
            $scope = $this->storedScope($row);
            if (! $this->canRead($scope, $this->accessible($context, $scope))) {
                throw OfficeException::resourceUnavailable();
            }

            $payload = $this->messagePayload($context, $sessionId, $row, $scope);

            return [
                'provider_connection' => $this->turnConnection($profile, $session, $connection),
                'content' => $payload['content'],
                'resource_ids' => $scope,
                'selection' => $payload['selection'],
            ];
        }, $context->tenantId);
    }

    /** @param list<string> $scope */
    public function finishAssistantMessage(CallContext $context, string $sessionId, string $runId, string $content, array $scope): void
    {
        $this->db->transaction(function () use ($context, $sessionId, $runId, $content, $scope): void {
            $this->session($context, $sessionId, lock: true);
            if ($this->runMessage($sessionId, $runId) === null) {
                throw OfficeException::resourceUnavailable();
            }
            $this->insertMessage($context, $sessionId, $this->db->newUuid(), $runId, 'assistant', $content, $scope, hash('sha256', $content, true));
        }, $context->tenantId);
    }

    /**
     * @param  list<string>  $currentScope
     * @return list<array{role:string, content:string}>
     */
    public function history(CallContext $context, string $sessionId, string $runId, array $currentScope): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $runId, $currentScope): array {
            $this->session($context, $sessionId);
            $runs = $this->db->table('ai_runs');
            $priorRuns = $this->db->query('ai_chat_messages')->where('session_id', $sessionId)
                ->join($runs.' as history_run', 'history_run.run_id', '=', $this->db->table('ai_chat_messages').'.run_id')
                ->where('role', 'user')->where('history_run.run_id', '<', $runId)
                ->where('history_run.state', 'completed')->orderByDesc('history_run.run_id')->limit(self::HISTORY_TURNS)
                ->pluck('history_run.run_id');
            $rows = $this->db->query('ai_chat_messages')->where('session_id', $sessionId)
                ->whereIn('run_id', $priorRuns)->whereIn('role', ['user', 'assistant'])
                ->orderBy('run_id')->orderByDesc('role')->orderBy('created_at')->orderBy('message_id')->get();
            $allowed = $this->accessible($context, $currentScope);
            $turns = [];
            foreach ($rows as $row) {
                $turns[QueryRecord::str($row, 'run_id')][] = $row;
            }
            $history = [];
            $bytesLeft = self::HISTORY_BYTES;
            foreach (array_reverse($turns) as $turn) {
                $messages = [];
                $bytes = 0;
                foreach ($turn as $row) {
                    $scope = $this->storedScope($row);
                    if (array_diff($scope, $currentScope) !== [] || ! $this->canRead($scope, $allowed)) {
                        continue 2;
                    }
                    $message = $this->messagePayload($context, $sessionId, $row, $scope);
                    $messages[] = ['role' => QueryRecord::str($row, 'role'), 'content' => $message['content']];
                    $bytes += strlen($message['content']);
                }
                if ($bytes > $bytesLeft) {
                    break;
                }
                $bytesLeft -= $bytes;
                $history = [...$messages, ...$history];
            }

            $rules = array_column(array_filter($this->readRulesUnlocked($context, $sessionId),
                static fn (array $rule): bool => $rule['pinned']), 'body');
            if ($rules === []) {
                return $history;
            }
            $memory = (new ContextAssembler)->assemble([
                'pinned_rules' => $rules, 'recent_turns' => $history, 'max_bytes' => self::HISTORY_BYTES,
            ]);
            $instructions = array_map(static fn (string $body): array => ['role' => 'user', 'content' => $body], $memory['sections']['pinned_rules']);

            return [...$instructions, ...$memory['messages']];
        }, $context->tenantId);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  list<string>  $scope
     */
    public function append(CallContext $context, string $sessionId, ?string $runId, string $type, array $payload, array $scope): int
    {
        return $this->db->transaction(function () use ($context, $sessionId, $runId, $type, $payload, $scope): int {
            $session = $this->session($context, $sessionId, lock: true);
            if ($runId !== null && $this->runMessage($sessionId, $runId) === null) {
                throw OfficeException::resourceUnavailable();
            }
            $seq = QueryRecord::int($session, 'last_seq') + 1;
            $aad = $this->aad($context, 'ai_chat_events', $sessionId, (string) $seq, $type, $scope);
            $encrypted = $this->cipher->encrypt($payload, $aad);
            $stamp = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            $this->sessionQuery($context, $sessionId)->update(['last_seq' => $seq, 'updated_at' => $stamp]);
            $fields = [
                'session_id' => $sessionId,
                'seq' => $seq,
                'run_id' => $runId,
                'event_type' => $type,
                'resource_scope_json' => json_encode($scope, JSON_THROW_ON_ERROR),
                'key_id' => $encrypted['key_id'],
                'encrypted_payload' => $this->db->binaryLiteral($encrypted['ciphertext']),
                'created_at' => $stamp,
            ];
            if ($this->db->driver() !== 'pgsql') {
                $fields['event_id'] = $this->db->newUuid();
            }
            $this->db->query('ai_chat_events')->insert($fields);
            $this->wakeup?->notify($sessionId);

            return $seq;
        }, $context->tenantId);
    }

    /** @return list<array{seq:int, type:string, data:array<string,mixed>}> */
    public function events(CallContext $context, string $sessionId, int $cursor): array
    {
        return $this->db->transaction(function () use ($context, $sessionId, $cursor): array {
            $session = $this->session($context, $sessionId);
            $rows = $this->db->query('ai_chat_events')->useWritePdo()->where('session_id', $sessionId)
                ->where('seq', '>', $cursor)->orderBy('seq')->limit(self::PAGE_SIZE)->get();
            if ($cursor > QueryRecord::int($session, 'last_seq') || ($rows->isEmpty() && $cursor < QueryRecord::int($session, 'last_seq'))) {
                throw new OfficeException(ErrorCode::CursorExpired);
            }

            $allowed = $this->accessible($context, $this->collectScope($rows));
            $events = [];
            foreach ($rows as $row) {
                $seq = QueryRecord::int($row, 'seq');
                if ($seq !== ++$cursor) {
                    throw new OfficeException(ErrorCode::CursorExpired);
                }
                $scope = $this->storedScope($row);
                if (! $this->canRead($scope, $allowed)) {
                    $events[] = ['seq' => $seq, 'type' => 'hidden', 'data' => []];

                    continue;
                }
                $type = QueryRecord::str($row, 'event_type');
                $data = $this->eventPayload($context, $sessionId, $row, $seq, $type, $scope);
                $events[] = ['seq' => $seq, 'type' => $type, 'data' => ['run_id' => QueryRecord::raw($row, 'run_id')] + $data];
            }

            return $events;
        }, $context->tenantId);
    }

    /**
     * @param  list<string>  $runIds
     * @param  array<string, true>  $completedAssistantRuns
     * @param  array<string, ResourceEntry>  $allowed
     * @return list<array{run_id:?string, seqs:list<int>, text:string, interrupted:bool, hidden:bool, reason?:string}>
     */
    private function liveFragments(CallContext $context, string $sessionId, int $lastSeq, array $runIds, array $completedAssistantRuns, array $allowed): array
    {
        $rows = $this->db->query('ai_chat_events')->useWritePdo()->where('session_id', $sessionId)
            ->whereIn('run_id', $runIds)->where('seq', '<=', $lastSeq)
            ->where(static function (Builder $query) use ($completedAssistantRuns): void {
                $query->where('event_type', 'assistant.interrupted')
                    ->orWhere(static function (Builder $deltas) use ($completedAssistantRuns): void {
                        $deltas->where('event_type', 'assistant.delta')
                            ->whereNotIn('run_id', array_keys($completedAssistantRuns));
                    });
            })
            // These rows are the only copy of an in-progress answer. events() resumes
            // at seq > last_seq, so a cap here would drop the prefix on reload.
            ->orderBy('seq')->get();
        $fragments = [];
        $fragment = null;
        foreach ($rows as $row) {
            $runId = QueryRecord::str($row, 'run_id');
            $seq = QueryRecord::int($row, 'seq');
            $scope = $this->storedScope($row);
            $type = QueryRecord::str($row, 'event_type');
            $hidden = ! $this->canRead($scope, $allowed);
            $text = '';
            if (! $hidden && $type === 'assistant.delta') {
                $data = $this->eventPayload($context, $sessionId, $row, $seq, $type, $scope);
                $text = is_string($data['text'] ?? null) ? $data['text'] : '';
            }
            if ($fragment === null || $fragment['run_id'] !== $runId || $fragment['hidden'] !== $hidden
                || ($fragment['interrupted'] && $type === 'assistant.delta')) {
                if ($fragment !== null) {
                    $fragments[] = $fragment;
                }
                $fragment = ['run_id' => $runId, 'seqs' => [], 'text' => '', 'interrupted' => false, 'hidden' => $hidden];
            }
            $fragment['seqs'][] = $seq;
            $fragment['text'] .= $text;
            $fragment['interrupted'] = ! $hidden && $type === 'assistant.interrupted';
            if ($fragment['interrupted']) {
                $data = $this->eventPayload($context, $sessionId, $row, $seq, $type, $scope);
                if (($data['reason'] ?? null) === 'provider_unavailable') {
                    $fragment['reason'] = 'provider_unavailable';
                }
            }
        }
        if ($fragment !== null) {
            $fragments[] = $fragment;
        }

        return array_map(static function (array $fragment): array {
            if ($fragment['hidden']) {
                $fragment['run_id'] = null;
            }

            return $fragment;
        }, $fragments);
    }

    /**
     * @param  array<string, string>  $runStates
     * @param  array<string, OfficeRunStep>  $steps
     * @param  array<string, ResourceEntry>  $allowed
     * @return list<array<string, mixed>>
     */
    private function externalToolCalls(CallContext $context, string $sessionId, int $lastSeq, array $runStates, array $steps, array $allowed): array
    {
        if ($runStates === []) {
            return [];
        }

        $stepsByCall = [];
        foreach ($steps as $step) {
            $stepsByCall['ext-step-'.$step->runId.'-'.$step->stepId] = $step;
        }
        $rows = $this->db->query('ai_chat_events')->useWritePdo()->where('session_id', $sessionId)
            ->whereIn('run_id', array_keys($runStates))->where('seq', '<=', $lastSeq)
            ->whereIn('event_type', ['tool.requested', 'approval.required', 'tool.committed', 'tool.verified'])
            ->orderByDesc('seq')->limit(self::SNAPSHOT_EVENTS)->get()->reverse();
        $calls = [];
        $settledProposals = [];
        foreach ($rows as $row) {
            $runId = QueryRecord::str($row, 'run_id');
            $scope = $this->storedScope($row);
            if (! $this->canRead($scope, $allowed)) {
                $hiddenId = 'hidden-external-'.$runId;
                $calls[$hiddenId] = ['call_id' => $hiddenId, 'run_id' => $runId, 'hidden' => true];

                continue;
            }
            $type = QueryRecord::str($row, 'event_type');
            $data = $this->eventPayload($context, $sessionId, $row, QueryRecord::int($row, 'seq'), $type, $scope);
            $callId = $data['call_id'] ?? null;
            $step = is_string($callId) ? ($stepsByCall[$callId] ?? null) : null;
            if (! is_string($callId) || $step === null) {
                continue;
            }
            $call = $calls[$callId] ?? [
                'call_id' => $callId, 'run_id' => $runId, 'step_id' => $step->stepId,
                'tool' => $step->operation->value, 'tool_version' => '1', 'resource_id' => $step->resourceId,
                'proposal_id' => null, 'command_id' => null, 'receipt_id' => null, 'receipt_verified' => false,
            ];
            $verification = is_array($data['verification'] ?? null) ? $data['verification'] : [];
            $result = is_array($verification['result'] ?? null) ? $verification['result'] : [];
            $verified = ($verification['ok'] ?? null) === true && ($result['outcome'] ?? null) === 'passed'
                && is_string($data['receipt_id'] ?? null);
            $call['state'] = match ($type) {
                'approval.required' => 'awaiting_approval',
                'tool.committed' => 'committed',
                'tool.verified' => $verified ? 'verified' : 'committed',
                default => 'requested',
            };
            foreach (['proposal_id', 'command_id', 'receipt_id'] as $field) {
                if (is_string($data[$field] ?? null)) {
                    $call[$field] = $data[$field];
                }
            }
            $call['receipt_verified'] = $verified;
            $call['receipt_verification_failed'] = $type === 'tool.verified' && ! $verified;
            $proposalId = $call['proposal_id'] ?? null;
            if (is_string($proposalId) && is_string($call['receipt_id'] ?? null)) {
                $settledProposals[$proposalId] = true;
            }
            $calls[$callId] = $call;
        }

        foreach ($calls as &$call) {
            $proposalId = $call['proposal_id'] ?? null;
            if (($call['state'] ?? null) === 'awaiting_approval'
                && ((is_string($proposalId) && isset($settledProposals[$proposalId]))
                    || RunStateReducer::terminal($runStates[$call['run_id']] ?? ''))) {
                $call['state'] = 'finished';
            }
        }
        unset($call);

        return array_values($calls);
    }

    /** @param list<string> $scope
     * @return array<string, mixed>
     */
    private function eventPayload(CallContext $context, string $sessionId, object $row, int $seq, string $type, array $scope): array
    {
        $key = QueryRecord::raw($row, 'key_id');

        return is_string($key) ? $this->cipher->decrypt(
            $key,
            $this->db->decodeBinary(QueryRecord::raw($row, 'encrypted_payload')),
            $this->aad($context, 'ai_chat_events', $sessionId, (string) $seq, $type, $scope),
        ) : [];
    }

    public function canSubscribeToWakeups(CallContext $context, string $sessionId): bool
    {
        try {
            $this->db->transaction(fn (): object => $this->session($context, $sessionId), $context->tenantId);

            return true;
        } catch (OfficeException) {
            return false;
        }
    }

    private function session(CallContext $context, string $sessionId, bool $lock = false): object
    {
        if (! Str::isUuid($sessionId) || strtolower($sessionId) !== $sessionId) {
            throw OfficeException::resourceUnavailable();
        }
        $query = $this->sessionQuery($context, $sessionId)->useWritePdo();
        if ($lock) {
            if ($this->db->driver() === 'pgsql') {
                $query->lockForUpdate();
            } else {
                // SQLite takes its write lock before the transaction reads a snapshot.
                (clone $query)->increment('last_seq', 0);
            }
        }
        $row = $query->first() ?? throw OfficeException::resourceUnavailable();
        $bound = QueryRecord::nullableString($row, 'resource_id');
        if ($bound !== null && ! $this->canRead([$bound], $this->accessible($context, [$bound]))) {
            throw OfficeException::resourceUnavailable();
        }
        if (QueryRecord::str($row, 'state') === 'deleted') {
            throw OfficeException::resourceUnavailable();
        }
        if ($this->expired($row)) {
            throw new OfficeException(ErrorCode::CursorExpired);
        }

        return $row;
    }

    /**
     * Revalidate session state, profile revision, and recipient consent before each outbound provider call.
     */
    public function verifyTurnConsent(CallContext $context, string $sessionId, string $connection): void
    {
        $this->db->transaction(function () use ($context, $sessionId, $connection): void {
            $session = $this->session($context, $sessionId);
            $profile = $this->policy->profile($context);
            if (QueryRecord::str($session, 'state') !== 'active'
                || QueryRecord::str($session, 'profile_revision') !== $profile->revision) {
                throw OfficeException::preconditionFailed();
            }
            $this->turnConnection($profile, $session, $connection);
        }, $context->tenantId);
    }

    private function validatePreferences(HostProfile $profile, ?string $provider, ?string $model, ?string $consent): void
    {
        if (mb_strlen($provider ?? '') > 64 || mb_strlen($model ?? '') > 128 || mb_strlen($consent ?? '') > 128) {
            throw OfficeException::invalidInput();
        }
        if ($profile->consentRequired && $consent !== null) {
            $connection = $this->chatConnection($profile, $provider);
            if ($consent !== $profile->recipientForConnection($connection)) {
                throw OfficeException::invalidInput();
            }
        }
    }

    private function chatConnection(HostProfile $profile, ?string $provider): string
    {
        $default = $profile->providerConnection ?? 'office_model';
        $connection = $provider ?? $default;
        if ($connection === '' || ! in_array($connection, $profile->allowedConnections === [] ? [$default] : $profile->allowedConnections, true)) {
            throw OfficeException::invalidInput();
        }

        return $connection;
    }

    private function sessionProviderConnection(HostProfile $profile, ?string $selectedProvider): ?string
    {
        $default = $profile->providerConnection;
        if ($selectedProvider === null || $selectedProvider === '') {
            return $default;
        }
        $allowed = $profile->allowedConnections === [] ? ($default !== null ? [$default] : []) : $profile->allowedConnections;

        return in_array($selectedProvider, $allowed, true) ? $selectedProvider : null;
    }

    private function turnConnection(HostProfile $profile, object $session, ?string $provider): string
    {
        $connection = $this->chatConnection($profile, $provider);
        $expectedRecipient = $profile->recipientForConnection($connection);
        if ($profile->consentRequired && QueryRecord::nullableString($session, 'consented_recipient') !== $expectedRecipient) {
            throw new OfficeException(ErrorCode::ConsentRequired);
        }

        return $connection;
    }

    private function hasMemoryColumns(): bool
    {
        return $this->hasChatSchema('ai_chat_sessions', 'resource_id');
    }

    private function hasRulesTable(): bool
    {
        return $this->hasChatSchema('ai_chat_rules');
    }

    private function hasSummariesTable(): bool
    {
        return $this->hasChatSchema('ai_chat_summaries');
    }

    private function hasChatSchema(string $logicalTable, ?string $column = null): bool
    {
        $connection = $this->db->connection();
        $table = $this->db->table($logicalTable);
        $key = $connection->getTablePrefix().$table.'.'.$column;
        $this->schemaChecks[$connection] ??= [];

        return $this->schemaChecks[$connection][$key] ??= $column === null
            ? $connection->getSchemaBuilder()->hasTable($table)
            : $connection->getSchemaBuilder()->hasColumn($table, $column);
    }

    /** @return list<array{rule_id:string, body:string, pinned:bool, updated_at:mixed}> */
    private function readRulesUnlocked(CallContext $context, string $sessionId): array
    {
        if (! $this->hasRulesTable()) {
            return [];
        }
        $rows = $this->db->query('ai_chat_rules')
            ->where('session_id', $sessionId)
            ->orderBy('created_at')
            ->orderBy('rule_id')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $ruleId = QueryRecord::str($row, 'rule_id');
            $decoded = $this->cipher->decrypt(
                QueryRecord::str($row, 'key_id'),
                $this->db->decodeBinary(QueryRecord::raw($row, 'encrypted_body')),
                $this->aad($context, 'ai_chat_rules', $sessionId, $ruleId, 'rule', []),
            );
            $out[] = [
                'rule_id' => $ruleId,
                'body' => is_string($decoded['body'] ?? null) ? $decoded['body'] : '',
                'pinned' => QueryRecord::bool($row, 'pinned'),
                'updated_at' => QueryRecord::raw($row, 'updated_at'),
            ];
        }

        return $out;
    }

    /** @return array{summary:string, covered_message_count:int, updated_at:mixed}|null */
    private function readSummaryUnlocked(CallContext $context, string $sessionId): ?array
    {
        if (! $this->hasSummariesTable()) {
            return null;
        }
        $row = $this->db->query('ai_chat_summaries')->where('session_id', $sessionId)->first();
        if ($row === null) {
            return null;
        }
        $decoded = $this->cipher->decrypt(
            QueryRecord::str($row, 'key_id'),
            $this->db->decodeBinary(QueryRecord::raw($row, 'encrypted_summary')),
            $this->aad($context, 'ai_chat_summaries', $sessionId, $sessionId, 'summary', []),
        );

        return [
            'summary' => is_string($decoded['summary'] ?? null) ? $decoded['summary'] : '',
            'covered_message_count' => QueryRecord::int($row, 'covered_message_count'),
            'updated_at' => QueryRecord::raw($row, 'updated_at'),
        ];
    }

    private function expired(object $row): bool
    {
        $expiry = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'retention_until'));

        return $expiry === null || $expiry <= $this->db->clockNow($this->clock);
    }

    private function sessionQuery(CallContext $context, string $sessionId): Builder
    {
        return $this->db->query('ai_chat_sessions')->where([
            'session_id' => $sessionId,
            'tenant_id' => $context->tenantId,
            'project_scope' => $context->projectScope,
            'owner_subject' => $context->effectiveSubject,
        ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withTenantSecretContext(string $tenantId, callable $callback): mixed
    {
        $hadPrior = Context::has('vaulter.ai.tenant_id');
        $prior = $hadPrior ? Context::get('vaulter.ai.tenant_id') : null;
        Context::add('vaulter.ai.tenant_id', $tenantId);

        try {
            return $callback();
        } finally {
            if ($hadPrior) {
                Context::add('vaulter.ai.tenant_id', $prior);
            } else {
                Context::forget(['vaulter.ai.tenant_id']);
            }
        }
    }

    private function runMessage(string $sessionId, string $runId): ?object
    {
        return $this->db->query('ai_chat_messages')->where([
            'session_id' => $sessionId, 'run_id' => $runId, 'role' => 'user',
        ])->first();
    }

    /**
     * @param  list<string>  $scope
     * @param  array<string, mixed>|null  $selection
     */
    private function insertMessage(
        CallContext $context,
        string $sessionId,
        string $messageId,
        string $runId,
        string $role,
        string $body,
        array $scope,
        string $digest,
        ?array $selection = null,
    ): void {
        $aad = $this->aad($context, 'ai_chat_messages', $sessionId, $messageId, $role, $scope);
        $plain = ['content' => $body];
        if ($selection !== null) {
            $plain['selection'] = $selection;
        }
        $encrypted = $this->cipher->encrypt($plain, $aad);
        $this->db->query('ai_chat_messages')->insert([
            'session_id' => $sessionId,
            'message_id' => $messageId,
            'run_id' => $runId,
            'role' => $role,
            'author_subject' => $role === 'user' ? $context->effectiveSubject : null,
            'content_digest' => $this->db->binaryLiteral($digest),
            'resource_scope_json' => json_encode($scope, JSON_THROW_ON_ERROR),
            'key_id' => $encrypted['key_id'],
            'encrypted_body' => $this->db->binaryLiteral($encrypted['ciphertext']),
            'created_at' => $this->db->utcTimestamp($this->db->clockNow($this->clock)),
        ]);
    }

    /**
     * @param  list<string>  $scope
     * @return array{content:string, selection:?array<string, mixed>}
     */
    private function messagePayload(CallContext $context, string $sessionId, object $row, array $scope): array
    {
        $body = $this->cipher->decrypt(
            QueryRecord::str($row, 'key_id'),
            $this->db->decodeBinary(QueryRecord::raw($row, 'encrypted_body')),
            $this->aad($context, 'ai_chat_messages', $sessionId, QueryRecord::str($row, 'message_id'), QueryRecord::str($row, 'role'), $scope),
        );
        $content = $body['content'] ?? null;
        if (! is_string($content)) {
            throw new RuntimeException('Malformed chat message.');
        }

        $selection = null;
        if (is_array($body['selection'] ?? null)) {
            /** @var array<string, mixed> $typedSelection */
            $typedSelection = $body['selection'];
            $selection = $typedSelection;
        }

        return ['content' => $content, 'selection' => $selection];
    }

    /**
     * @param  array<string, mixed>|null  $selection
     * @param  list<string>  $scope
     * @return array<string, mixed>|null
     */
    private function normalizeSelection(?array $selection, array $scope): ?array
    {
        if ($selection === null) {
            return null;
        }

        $kind = $selection['kind'] ?? null;
        $resourceId = $selection['resource_id'] ?? null;
        if (! is_string($kind) || ! is_string($resourceId) || ! $this->isValidBoundedToken($resourceId, 255)
            || ! in_array($resourceId, $scope, true)) {
            throw OfficeException::invalidInput();
        }

        if ($kind === 'text_block') {
            $allowedKeys = ['kind', 'resource_id', 'block_id', 'excerpt', 'start_utf16', 'end_utf16'];
            if (array_diff(array_keys($selection), $allowedKeys) !== []) {
                throw OfficeException::invalidInput();
            }
            $blockId = $selection['block_id'] ?? null;
            if (! is_string($blockId) || ! $this->isValidBoundedToken($blockId, self::MAX_SELECTION_ID_BYTES)) {
                throw OfficeException::invalidInput();
            }

            $normalized = [
                'kind' => 'text_block',
                'resource_id' => $resourceId,
                'block_id' => $blockId,
            ];

            if (array_key_exists('excerpt', $selection) && $selection['excerpt'] !== null) {
                $excerpt = $selection['excerpt'];
                if (! is_string($excerpt) || strlen($excerpt) > self::MAX_SELECTION_EXCERPT_BYTES
                    || str_contains($excerpt, "\0") || ! mb_check_encoding($excerpt, 'UTF-8')) {
                    throw OfficeException::invalidInput();
                }
                $normalized['excerpt'] = $excerpt;
            }

            $start = $selection['start_utf16'] ?? null;
            $end = $selection['end_utf16'] ?? null;
            if ($start !== null || $end !== null) {
                if (! is_int($start) || ! is_int($end) || $start < 0 || $end < $start
                    || ($end - $start) > self::MAX_SELECTION_EXCERPT_BYTES) {
                    throw OfficeException::invalidInput();
                }
                $normalized['start_utf16'] = $start;
                $normalized['end_utf16'] = $end;
            }

            return $normalized;
        }

        if ($kind === 'sheet_range') {
            $allowedKeys = ['kind', 'resource_id', 'sheet_id', 'table_id', 'row_ids', 'columns'];
            if (array_diff(array_keys($selection), $allowedKeys) !== []) {
                throw OfficeException::invalidInput();
            }
            $sheetId = $selection['sheet_id'] ?? null;
            $tableId = $selection['table_id'] ?? null;
            if (! is_string($sheetId) || ! $this->isValidBoundedToken($sheetId, self::MAX_SELECTION_ID_BYTES)
                || ! is_string($tableId) || ! $this->isValidBoundedToken($tableId, self::MAX_SELECTION_ID_BYTES)) {
                throw OfficeException::invalidInput();
            }

            $normalized = [
                'kind' => 'sheet_range',
                'resource_id' => $resourceId,
                'sheet_id' => $sheetId,
                'table_id' => $tableId,
            ];

            foreach (['row_ids', 'columns'] as $listKey) {
                if (array_key_exists($listKey, $selection) && $selection[$listKey] !== null) {
                    $list = $selection[$listKey];
                    if (! is_array($list) || ! array_is_list($list) || count($list) > self::MAX_SELECTION_ITEMS) {
                        throw OfficeException::invalidInput();
                    }
                    $items = [];
                    foreach ($list as $item) {
                        if (! is_string($item) || ! $this->isValidBoundedToken($item, self::MAX_SELECTION_ID_BYTES)) {
                            throw OfficeException::invalidInput();
                        }
                        $items[] = $item;
                    }
                    $normalized[$listKey] = $items;
                }
            }

            return $normalized;
        }

        throw OfficeException::invalidInput();
    }

    private function isValidBoundedToken(string $value, int $maxBytes): bool
    {
        return $value !== '' && strlen($value) <= $maxBytes
            && ! str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8');
    }

    /** @return list<string> */
    private function storedScope(object $row): array
    {
        $scope = json_decode(QueryRecord::str($row, 'resource_scope_json'), false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($scope) || ! array_is_list($scope) || array_filter($scope, is_string(...)) !== $scope) {
            throw new RuntimeException('Malformed chat resource scope.');
        }

        return $scope;
    }

    /** @param iterable<object> $rows
     * @return list<string>
     */
    private function collectScope(iterable $rows): array
    {
        $scope = [];
        foreach ($rows as $row) {
            foreach ($this->storedScope($row) as $id) {
                $scope[$id] = $id;
            }
        }

        return array_values($scope);
    }

    /** @param list<string> $scope
     * @return array<string, ResourceEntry>
     */
    private function accessible(CallContext $context, array $scope): array
    {
        return $scope === [] ? [] : $this->resources->filterAccessible($context, $scope);
    }

    /** @param list<string> $scope
     * @param  array<string, ResourceEntry>  $allowed
     */
    private function canRead(array $scope, array $allowed): bool
    {
        return array_diff_key(array_fill_keys($scope, true), $allowed) === [];
    }

    /** @param list<string> $scope
     * @return list<string>
     */
    private function aad(CallContext $context, string $table, string $sessionId, string $id, string $type, array $scope): array
    {
        return [$table, $context->tenantId, $context->projectScope, $context->effectiveSubject, $sessionId, $id, $type, ...$scope];
    }
}
