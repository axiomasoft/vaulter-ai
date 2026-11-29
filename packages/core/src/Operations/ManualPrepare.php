<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Operations;

use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\NextAction;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;

/**
 * Persists an unbound manual-only prepare inside an OfficeDB transaction,
 * rolling back if the resulting plan is not human-approved.
 */
final readonly class ManualPrepare
{
    public function __construct(
        private Prepare $prepare,
        private OfficeDatabase $db,
        private HostPolicy $policy,
        private WireErrorMapper $errorMapper,
    ) {}

    public function persist(CallContext $context, OfficeRequest $request): OfficeResponse
    {
        try {
            $stage = $this->prepare->stage($context, $request);

            return $this->db->transaction(function () use ($context, $stage): OfficeResponse {
                // Re-check authoritative policy inside the transaction before persisting.
                $this->policy->profile($context);
                $response = $stage();
                if (! $response->ok || ! is_object($response->result) || ($response->result->approval ?? null) !== 'human') {
                    throw new OfficeException(ErrorCode::UnsupportedContent, 'Manual-only prepare requires human approval.');
                }

                return $response;
            }, $context->tenantId);
        } catch (OfficeException $e) {
            if ($e->errorCode === ErrorCode::UnsupportedContent) {
                return OfficeResponse::failure(
                    OfficeOperation::Prepare,
                    ErrorCode::UnsupportedContent,
                    false,
                    NextAction::Stop,
                );
            }

            return $this->errorMapper->toResponse(OfficeOperation::Prepare, $e->errorCode);
        }
    }
}
