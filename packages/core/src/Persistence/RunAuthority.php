<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\CurrentResourceMarker;
use Vaulter\Ai\Core\Contracts\EstimateSource;
use Vaulter\Ai\Core\Contracts\MeteredRunDelegationStore;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\RunDelegationStoreInterface;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\RunMandate;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/** Host-issued, run-bound limits apply in addition to current ACL and command checks. */
final readonly class RunAuthority
{
    public const string BINDING = 'office_run_authority_v1';

    public function __construct(
        private Container $app,
        private Repository $config,
        private Clock $clock,
        private OfficeDatabase $db,
        private ?Runs $runs = null,
    ) {}

    private function store(): MeteredRunDelegationStore
    {
        $store = $this->app->bound(RunDelegationStoreInterface::class)
            ? $this->app->make(RunDelegationStoreInterface::class)
            : null;

        return $store instanceof MeteredRunDelegationStore ? $store : throw OfficeException::resourceUnavailable();
    }

    public function current(CallContext $context, ?string $expectedRun = null): ?RunMandate
    {
        $run = $context->attributes['office_run_id'] ?? null;
        if ($run === null && ! array_key_exists('office_run_id', $context->attributes)
            && ! array_key_exists('office_delegation_id', $context->attributes)
            && ($context->attributes['office_subagent'] ?? false) !== true
            && $this->config->get("vaulter-ai.profiles.{$context->profile}.require_run_delegation", false) === false) {
            return null;
        }
        if (! is_string($run) || $run === '' || ($expectedRun !== null && $run !== $expectedRun)) {
            throw OfficeException::resourceUnavailable();
        }
        $grant = $this->store()->resolve($context->tenantId, $run);
        if ($grant === null || $grant->tenantId !== $context->tenantId || $grant->runId !== $run
            || $grant->subject !== $context->effectiveSubject || $grant->delegationId === ''
            || $grant->delegationId !== ($context->attributes['office_delegation_id'] ?? null)
            || $grant->activeRoleId !== ($context->attributes['active_role_id'] ?? null)) {
            throw OfficeException::resourceUnavailable();
        }

        $claims = $grant->claims;
        $now = $this->clock->now();
        $issued = DateTimeImmutable::createFromFormat(DATE_ATOM, $grant->issuedAt);
        $expires = DateTimeImmutable::createFromFormat(DATE_ATOM, $grant->expiresAt);
        if ($issued === false || $expires === false || $issued > $now || $expires <= $now
            || $expires->getTimestamp() - $issued->getTimestamp() > 900
            || ($claims['project_scope'] ?? null) !== $context->projectScope
            || ($claims['profile'] ?? null) !== $context->profile
            || ($claims['policy_revision'] ?? null) !== $context->policyRevision
            || ($claims['drive_id'] ?? null) !== $context->driveId
            || ! is_int($claims['max_calls'] ?? null) || $claims['max_calls'] < 1
            || ! is_array($claims['sources'] ?? null) || ! is_array($claims['targets'] ?? null)) {
            throw OfficeException::scopeChanged();
        }

        $sources = [];
        foreach ($claims['sources'] as $id => $marker) {
            $generation = is_array($marker) ? ($marker['generation'] ?? null) : null;
            $position = is_array($marker) ? ($marker['position'] ?? null) : null;
            if ((string) $id === '' || ! is_int($generation) || ! is_int($position)
                || $generation < 0 || $position < 0 || max($generation, $position) > Marker::MAX_SAFE_INTEGER) {
                throw OfficeException::scopeChanged();
            }
            $sources[(string) $id] = new Marker($generation, $position);
        }
        $targets = [];
        foreach ($claims['targets'] as $id => $commands) {
            if ((string) $id === '' || ! is_array($commands) || ! array_is_list($commands) || $commands === []) {
                throw OfficeException::scopeChanged();
            }
            foreach ($commands as $name) {
                if (! is_string($name) || $name === '') {
                    throw OfficeException::scopeChanged();
                }
                $targets[(string) $id][] = $name;
            }
        }

        $active = $this->db->transaction(fn (): bool => $this->db->query('ai_runs')
            ->where('tenant_id', $context->tenantId)->where('project_scope', $context->projectScope)
            ->where('effective_subject', $context->effectiveSubject)->where('run_id', $run)
            ->where('cancel_requested', false)->whereIn('state', Runs::ACTIVE_STATES)->exists(), $context->tenantId);
        if (! $active || ($sources === [] && $targets === [])) {
            throw OfficeException::resourceUnavailable();
        }

        return new RunMandate($grant, $sources, $targets);
    }

    public function authorize(CallContext $context, OfficeRequest $request, ?string $expectedRun = null): ?RunMandate
    {
        $mandate = $this->current($context, $expectedRun);
        if ($mandate !== null) {
            $mandate->check($request);
            if ($expectedRun === null) {
                $this->runs?->admitTool($context, $mandate->grant->runId, $request->operation, delegated: true);
            }
            if (! $this->store()->consume($mandate->grant)) {
                throw OfficeException::limitExceeded('Office tool budget exhausted.');
            }
            $this->checkSources($context, $mandate);
        }

        return $mandate;
    }

    public function checkSources(CallContext $context, RunMandate $mandate): void
    {
        foreach ($mandate->sources as $id => $marker) {
            $this->assertMarker($context, strval($id), $marker);
        }
    }

    /** @return array<string,mixed> */
    public function binding(CallContext $context, RunMandate $mandate, PreparedPlan $plan): array
    {
        if ($plan->approval !== ApprovalMode::Human || ! in_array($plan->command, $mandate->commands($plan->resourceId), true)) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertMarker($context, $plan->resourceId, $plan->base);
        $citation = $plan->preconditions['citation'] ?? null;
        if (is_array($citation)) {
            $id = $citation['resource_id'] ?? null;
            $source = is_string($id) ? ($mandate->sources[$id] ?? null) : null;
            $cited = $citation['revision_marker'] ?? null;
            if ($source === null || ($cited !== null && (! is_array($cited)
                || ($cited['generation'] ?? null) !== $source->generation || ($cited['position'] ?? null) !== $source->position))) {
                throw OfficeException::scopeChanged();
            }
        }

        return [
            'run_id' => $mandate->grant->runId,
            'fingerprint' => $mandate->fingerprint(),
            'delegation_hash' => hash('sha256', $mandate->grant->delegationId),
            'sources' => array_map(static fn (Marker $marker): array => $marker->toArray(), $mandate->sources),
        ];
    }

    /**
     * Only the host can reconcile a recorded command. A receipt can outlive
     * the grant, while Commit rechecks the full mandate before any new effect.
     */
    public function assertRecovery(CallContext $context, OfficeRunStep $step, OfficeRequest $request): void
    {
        $delegation = $context->attributes['office_delegation_id'] ?? null;
        if (($context->attributes['office_run_id'] ?? null) !== $step->runId || ! is_string($delegation) || $delegation === '') {
            throw OfficeException::resourceUnavailable();
        }
        $saved = $this->app->make(Runs::class)->findStep($context, $step->runId, $step->stepId);
        $input = $request->input;
        if ($saved === null || $saved->operation !== OfficeOperation::Commit || $saved->resourceId === null
            || $saved->resourceId !== ($input->resource_id ?? null) || $saved->proposalId === null || $saved->commandId === null) {
            throw OfficeException::resourceUnavailable();
        }
        $proposal = $this->app->make(Proposals::class)->find($context, $saved->resourceId, $saved->proposalId);
        $binding = $proposal?->plan->preconditions[self::BINDING] ?? null;
        if ($proposal === null || ! is_array($binding) || ($binding['run_id'] ?? null) !== $step->runId
            || ($binding['delegation_hash'] ?? null) !== hash('sha256', $delegation)
            || $proposal->plan->approval !== ApprovalMode::Human
            || ($saved->resumeInput['digest'] ?? null) !== $proposal->plan->digest) {
            throw OfficeException::resourceUnavailable();
        }

        $sameIntent = match ($request->operation) {
            OfficeOperation::Commit => $saved->commandId === ($input->command_id ?? null)
                && $saved->proposalId === ($input->proposal_id ?? null) && $proposal->plan->digest === ($input->digest ?? null),
            OfficeOperation::Status => $saved->commandId === ($input->command_id ?? null),
            OfficeOperation::Verify => $saved->receiptId !== null && $saved->receiptId === ($input->receipt_id ?? null)
                && ($input->mode ?? null) === 'at_commit',
            default => false,
        };
        if (! $sameIntent || ($proposal->decision === 'approved' && $proposal->decisionCommandId !== $saved->commandId)) {
            throw OfficeException::resourceUnavailable();
        }
    }

    public function assertPlan(CallContext $context, PreparedPlan $plan): void
    {
        $mandate = $this->boundMandate($context, $plan);
        if ($mandate !== null) {
            $this->checkSources($context, $mandate);
            $this->binding($context, $mandate, $plan);
        }
    }

    /** A rejection can close an obsolete plan, but cannot outlive or expand the grant. */
    public function assertRejection(CallContext $context, PreparedPlan $plan): void
    {
        $mandate = $this->boundMandate($context, $plan);
        if ($mandate === null) {
            return;
        }
        if ($plan->approval !== ApprovalMode::Human || ! in_array($plan->command, $mandate->commands($plan->resourceId), true)) {
            throw OfficeException::resourceUnavailable();
        }
        $directory = $this->app->make(ResourceDirectory::class);
        foreach (array_keys($mandate->sources) as $id) {
            if ($directory->findAccessible($context, strval($id), 'view') === null) {
                throw OfficeException::resourceUnavailable();
            }
        }
    }

    private function boundMandate(CallContext $context, PreparedPlan $plan): ?RunMandate
    {
        $saved = $plan->preconditions[self::BINDING] ?? null;
        $mandate = $this->current($context);
        if ($saved === null && $mandate === null) {
            return null;
        }
        if (! is_array($saved) || $mandate === null || ($saved['fingerprint'] ?? null) !== $mandate->fingerprint()
            || ($saved['run_id'] ?? null) !== $mandate->grant->runId) {
            throw OfficeException::scopeChanged();
        }

        return $mandate;
    }

    /**
     * @param  array<array-key,mixed>  $citation
     */
    public function citationCurrent(CallContext $context, array $citation, bool $compareRevisions = true): bool
    {
        $id = $citation['resource_id'] ?? null;
        $expected = $citation['revision_marker'] ?? null;
        if (! is_string($id) || $id === '') {
            return false;
        }
        if ($expected === null) {
            return $this->app->make(ResourceDirectory::class)->findAccessible($context, $id) !== null;
        }
        if (! is_array($expected) || ! is_int($expected['generation'] ?? null) || ! is_int($expected['position'] ?? null)) {
            return false;
        }
        $entry = $this->app->make(ResourceDirectory::class)->findAccessible($context, $id) ?? throw OfficeException::resourceUnavailable();
        $reader = $this->app->make(OfficeRegistry::class)->reader($entry->resourceType);
        if (! $reader instanceof CurrentResourceMarker) {
            return false;
        }
        $actual = $reader->currentMarker($context, $entry);

        if ($actual->generation !== $expected['generation'] || $actual->position !== $expected['position']) {
            return false;
        }
        if (! $compareRevisions || ! isset($citation['comparison'])) {
            return true;
        }
        $comparison = $citation['comparison'];
        if (! is_array($comparison) || ! $this->app->bound(EstimateSource::class)) {
            return false;
        }
        $selector = [];
        foreach ($citation as $key => $value) {
            if (! is_string($key)) {
                return false;
            }
            $selector[$key] = $value;
        }
        foreach ($comparison as $key => $value) {
            if (! is_string($key)) {
                return false;
            }
            if (! array_key_exists($key, $selector)) {
                $selector[$key] = $value;
            }
        }
        $resolved = $this->app->make(EstimateSource::class)->compare($context, $selector);

        return $resolved->citation === $citation;
    }

    private function assertMarker(CallContext $context, string $resourceId, Marker $expected): void
    {
        $entry = $this->app->make(ResourceDirectory::class)->findAccessible($context, $resourceId)
            ?? throw OfficeException::resourceUnavailable();
        $reader = $this->app->make(OfficeRegistry::class)->reader($entry->resourceType);
        if (! $reader instanceof CurrentResourceMarker || ! $reader->currentMarker($context, $entry)->equals($expected)) {
            throw OfficeException::scopeChanged();
        }
    }
}
