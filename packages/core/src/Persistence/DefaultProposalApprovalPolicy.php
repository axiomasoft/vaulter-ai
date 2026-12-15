<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Default policy verifying current view permission to inspect diffs and the command's required
 * permission (defaulting to edit) or explicit approval capability to approve/reject proposals.
 */
final readonly class DefaultProposalApprovalPolicy implements ProposalApprovalPolicy
{
    public function __construct(
        private ResourceDirectory $directory,
        private ?OfficeRegistry $registry = null,
    ) {}

    public function canView(CallContext $viewer, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        if ($proposal->tenantId !== null && ! hash_equals($proposal->tenantId, $viewer->tenantId)) {
            return false;
        }
        if ($proposal->projectScope !== null && ! hash_equals($proposal->projectScope, $viewer->projectScope)) {
            return false;
        }

        return self::sourcesVisible($this->directory, $viewer, $proposal)
            && $this->directory->findAccessible($viewer, $resource->resourceId, 'view') !== null;
    }

    public static function sourcesVisible(ResourceDirectory $directory, CallContext $viewer, StoredProposal $proposal): bool
    {
        $binding = $proposal->plan->preconditions[RunAuthority::BINDING] ?? null;
        $sources = is_array($binding) && is_array($binding['sources'] ?? null) ? $binding['sources'] : [];
        $citation = $proposal->plan->preconditions['citation'] ?? null;
        if (is_array($citation) && is_string($citation['resource_id'] ?? null)) {
            $sources[$citation['resource_id']] = true;
        }
        foreach (array_keys($sources) as $id) {
            if ($directory->findAccessible($viewer, (string) $id) === null) {
                return false;
            }
        }

        return true;
    }

    public function canApprove(CallContext $approver, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        if (($approver->attributes['office_subagent'] ?? null) === true || isset($approver->attributes['office_run_id'])
            || ! $this->canView($approver, $resource, $proposal)) {
            return false;
        }

        $explicit = $approver->attributes['can_approve'] ?? null;
        if ($explicit === false) {
            return false;
        }
        if ($explicit === true) {
            return true;
        }

        $permission = $this->registry?->command($proposal->plan->command)?->descriptor()->requiredPermission ?? 'edit';
        if ($permission === '') {
            $permission = 'edit';
        }

        return $this->directory->findAccessible($approver, $resource->resourceId, $permission) !== null;
    }

    public function isApprovalStillValidForCommit(CallContext $initiator, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        return self::sourcesVisible($this->directory, $initiator, $proposal);
    }
}
