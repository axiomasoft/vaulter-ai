<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Operations;

use DateTimeImmutable;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\NextAction;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\ProposalDigest;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Bound transactional office.prepare for external MCP draft runs (P5.4).
 */
final readonly class BoundOfficePrepare
{
    public function __construct(
        private Prepare $prepare,
        private Runs $runs,
        private Proposals $proposals,
        private OwnerRoutes $routes,
        private ResourceDirectory $directory,
        private HostPolicy $policy,
        private OfficeRegistry $registry,
        private OfficeDatabase $db,
        private Clock $clock,
        private WireErrorMapper $errorMapper,
        private ?RunAuthority $authority = null,
    ) {}

    public function handle(CallContext $context, OfficeRequest $request, string $runId, int $stepId): OfficeResponse
    {
        try {
            $this->authority?->current($context, $runId)?->check($request);
        } catch (OfficeException $failure) {
            return $this->errorMapper->toResponse(OfficeOperation::Prepare, $failure->errorCode);
        }
        $record = json_decode(json_encode([
            'version' => $request->version,
            'operation' => $request->operation->value,
            'input' => $request->input,
        ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $requestHash = hash('sha256', "office-run-prepare.v1\0".ProposalDigest::canonicalize($record));

        $resourceId = is_string($request->input->resource_id ?? null) ? $request->input->resource_id : '';
        $command = is_string($request->input->command ?? null) ? $request->input->command : '';

        // 1. Pre-lock classification & replay check (read-only).
        $pre = $this->db->transaction(
            fn (): ?OfficeResponse => $this->checkUnderLock($context, $runId, $stepId, $resourceId, $command, $requestHash, allowPersist: false),
            $context->tenantId,
        );
        if ($pre !== null) {
            return $pre;
        }

        // 2. Stage outside the DB lock (owner verifies read token and builds plan without writing content).
        try {
            $stage = $this->prepare->stage($context, $request);
        } catch (OfficeException $e) {
            return $this->errorMapper->toResponse(OfficeOperation::Prepare, $e->errorCode);
        }

        // 3. Re-lock run -> step inside OfficeDB transaction, re-verify, and persist once.
        try {
            return $this->db->transaction(function () use ($context, $runId, $stepId, $resourceId, $command, $requestHash, $stage): OfficeResponse {
                $rechecked = $this->checkUnderLock($context, $runId, $stepId, $resourceId, $command, $requestHash, allowPersist: true);
                if ($rechecked !== null) {
                    return $rechecked;
                }

                $response = $stage();
                if (! $response->ok || ! is_object($response->result) || ($response->result->approval ?? null) !== 'human') {
                    throw new OfficeException(ErrorCode::UnsupportedContent, 'Bound MCP prepare requires human approval.');
                }

                $proposalId = is_string($response->result->proposal_id ?? null) ? $response->result->proposal_id : '';
                $digest = is_string($response->result->digest ?? null) ? $response->result->digest : '';
                $proposal = $this->proposals->find($context, $resourceId, $proposalId);
                $ownerKey = $proposal?->plan->ownerKey ?? '';

                $this->runs->finishBoundPrepareInTransaction(
                    context: $context,
                    runId: $runId,
                    stepId: $stepId,
                    resourceId: $resourceId,
                    proposalId: $proposalId,
                    digest: $digest,
                    ownerKey: $ownerKey,
                    bindingHash: $requestHash,
                    responseJson: $response->toJson(),
                    compactResult: $response->toArray(),
                );

                return $response;
            }, $context->tenantId);
        } catch (OfficeException $e) {
            if ($e->errorCode === ErrorCode::UnsupportedContent) {
                return $this->fail(ErrorCode::UnsupportedContent, NextAction::Stop);
            }

            return $this->errorMapper->toResponse(OfficeOperation::Prepare, $e->errorCode);
        }
    }

    private function checkUnderLock(
        CallContext $context,
        string $runId,
        int $stepId,
        string $resourceId,
        string $command,
        string $requestHash,
        bool $allowPersist,
    ): ?OfficeResponse {
        $locked = $this->runs->lockPrepareStepInTransaction($context, $runId, $stepId);
        if ($locked === null) {
            return $this->fail(ErrorCode::ResourceUnavailable, NextAction::Stop);
        }

        $run = $locked['run'];
        $step = $locked['step'];
        $steps = $locked['steps'];

        if ($run->channel !== 'mcp-office' || $step->operation !== OfficeOperation::Prepare) {
            return $this->fail(ErrorCode::ResourceUnavailable, NextAction::Stop);
        }
        if ($resourceId === '' || $step->resourceId !== $resourceId) {
            return $this->fail(ErrorCode::ResourceUnavailable, NextAction::Stop);
        }

        $entry = $this->directory->findAccessible($context, $resourceId, 'edit');
        $profile = $this->policy->profile($context);
        $registered = $this->registry->command($command);
        if ($entry === null || $registered === null || ! $this->policy->allowsCommand($context, $entry, $command)) {
            return $this->fail(ErrorCode::ResourceUnavailable, NextAction::Stop);
        }

        $bound = $step->proposalId !== null && $step->proposalId !== '';
        if ($bound) {
            $binding = is_array($step->compactResult['mcp_binding_v1'] ?? null)
                ? $step->compactResult['mcp_binding_v1']
                : null;
            $savedHash = is_string($binding['hash'] ?? null) ? $binding['hash'] : null;
            $responseJson = is_string($binding['response_json'] ?? null) ? $binding['response_json'] : null;
            if ($savedHash === null || $responseJson === null) {
                return $this->fail(ErrorCode::EvidenceUnavailable, NextAction::InspectHistory);
            }
            if (! hash_equals($savedHash, $requestHash)) {
                return $this->fail(ErrorCode::IdempotencyConflict, NextAction::Stop);
            }

            $proposalId = $step->proposalId;
            $proposal = $this->proposals->find($context, $resourceId, $proposalId);
            $route = $this->routes->forProposal($context, $proposalId);
            $receiptPresent = $route?->receiptId !== null;
            if ($proposal === null) {
                return $this->fail(ErrorCode::EvidenceUnavailable, NextAction::InspectHistory);
            }

            if ($proposal->decision !== 'pending' || $receiptPresent) {
                return $this->decodeSavedResponse($responseJson);
            }

            $expired = new DateTimeImmutable($proposal->plan->expiresAt) <= $this->clock->now();
            if ($expired) {
                return $this->fail(ErrorCode::ProposalExpired, NextAction::Reread);
            }

            if ($run->profileRevision !== $profile->revision) {
                return $this->fail(ErrorCode::ScopeChanged, NextAction::Reread);
            }

            return $this->decodeSavedResponse($responseJson);
        }

        // Unbound step: verify manifest target, current attempt, pending state, and policy revision.
        $targetMatches = false;
        foreach ($locked['expected_targets'] as $target) {
            if ($target['resource_id'] === $resourceId && $target['command'] === $command) {
                $targetMatches = true;
                break;
            }
        }
        if (! $targetMatches) {
            return $this->fail(ErrorCode::ResourceUnavailable, NextAction::Stop);
        }

        if (! $this->isCurrentAttempt($step, $steps) || $step->state !== 'pending') {
            return $this->fail(ErrorCode::PreconditionFailed, NextAction::Reread);
        }

        if ($run->profileRevision !== $profile->revision) {
            return $this->fail(ErrorCode::ScopeChanged, NextAction::Reread);
        }

        return $allowPersist ? null : null;
    }

    /**
     * @param  list<OfficeRunStep>  $steps
     */
    private function isCurrentAttempt(OfficeRunStep $step, array $steps): bool
    {
        $latestForResource = null;
        foreach ($steps as $candidate) {
            if ($candidate->operation === OfficeOperation::Prepare && $candidate->resourceId === $step->resourceId) {
                $latestForResource = $candidate->stepId;
            }
        }

        return $latestForResource === $step->stepId;
    }

    private function decodeSavedResponse(string $responseJson): OfficeResponse
    {
        try {
            $decoded = json_decode($responseJson, false, 512, JSON_THROW_ON_ERROR);
            if ($decoded instanceof stdClass && isset($decoded->result) && $decoded->result instanceof stdClass) {
                return OfficeResponse::success(OfficeOperation::Prepare, $decoded->result);
            }
        } catch (Throwable) {
            // Fall through to evidence_unavailable.
        }

        return $this->fail(ErrorCode::EvidenceUnavailable, NextAction::InspectHistory);
    }

    private function fail(ErrorCode $code, NextAction $nextAction): OfficeResponse
    {
        return OfficeResponse::failure(
            OfficeOperation::Prepare,
            $code,
            false,
            $nextAction,
        );
    }
}
