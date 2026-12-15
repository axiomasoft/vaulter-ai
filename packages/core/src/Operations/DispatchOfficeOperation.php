<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Operations;

use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;

/**
 * Single authoritative dispatcher shared identically by PHP callers, queue jobs, and HTTP controller.
 */
final readonly class DispatchOfficeOperation implements Office
{
    public function __construct(
        private WireValidator $validator,
        private Search $search,
        private Read $read,
        private Describe $describe,
        private Prepare $prepare,
        private Commit $commit,
        private Status $status,
        private Verify $verify,
        private WireErrorMapper $errorMapper,
        private ?PublicationProfiles $publications = null,
        private ?ResourceDirectory $directory = null,
        private ?RunAuthority $authority = null,
    ) {}

    public function handle(CallContext $context, OfficeRequest $request): OfficeResponse
    {
        return $this->dispatch($context, $request, null);
    }

    /** @internal Host reconciliation only. Neither HTTP nor model requests can supply a step. */
    public static function forStep(Office $office, CallContext $context, ?OfficeRunStep $step, OfficeRequest $request): OfficeResponse
    {
        if ($office instanceof self && $step !== null && isset($context->attributes['office_run_id'])) {
            return $office->dispatch($context, $request, $step);
        }

        return $office->handle($context, $request);
    }

    private function dispatch(CallContext $context, OfficeRequest $request, ?OfficeRunStep $step): OfficeResponse
    {
        if ($request->version !== 1) {
            return $this->errorMapper->toResponse($request->operation, ErrorCode::UnsupportedVersion, 1);
        }

        $envelope = (object) [
            'version' => $request->version,
            'operation' => $request->operation->value,
            'input' => $request->input,
        ];
        if (! $this->validator->isValidDispatchRequest($envelope)) {
            return $this->errorMapper->toResponse($request->operation, ErrorCode::InvalidInput, 1);
        }

        try {
            if ($this->publications?->requiresPublishedCopy($context->profile, $this->directory) === true
                && ! in_array($request->operation, [OfficeOperation::Search, OfficeOperation::Read], true)) {
                throw OfficeException::resourceUnavailable();
            }

            if ($step !== null) {
                ($this->authority ?? throw OfficeException::resourceUnavailable())->assertRecovery($context, $step, $request);
            } elseif ($request->operation === OfficeOperation::Commit && ($context->attributes['office_subagent'] ?? false) === true) {
                throw new OfficeException(ErrorCode::ApprovalRequired);
            } elseif ($request->operation !== OfficeOperation::Prepare) {
                // Prepare also has direct staging callers (chat and bound MCP).
                $this->authority?->authorize($context, $request);
            }

            return match ($request->operation) {
                OfficeOperation::Search => $this->search->handle($context, $request),
                OfficeOperation::Read => $this->read->handle($context, $request),
                OfficeOperation::Describe => $this->describe->handle($context, $request),
                OfficeOperation::Prepare => $this->prepare->handle($context, $request),
                OfficeOperation::Commit => $this->commit->handle($context, $request),
                OfficeOperation::Status => $this->status->handle($context, $request),
                OfficeOperation::Verify => $this->verify->handle($context, $request),
            };
        } catch (OfficeException $e) {
            return $this->errorMapper->toResponse($request->operation, $e->errorCode, 1);
        }
    }
}
