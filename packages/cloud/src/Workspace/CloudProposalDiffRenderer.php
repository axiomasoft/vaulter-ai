<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Workspace;

use Vaulter\Ai\Cloud\Commands\CreateCloudFolder;
use Vaulter\Ai\Cloud\Commands\RenameCloudNode;
use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;

/**
 * Reconstructs structured human-review diff payloads for Cloud commands.
 */
final readonly class CloudProposalDiffRenderer implements ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool
    {
        return in_array($proposal->plan->command, [
            CreateCloudFolder::COMMAND,
            RenameCloudNode::COMMAND,
        ], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function render(StoredProposal $proposal): array
    {
        $plan = $proposal->plan;
        $pre = $plan->preconditions;
        $previousName = is_string($pre['previous_name'] ?? null) ? $pre['previous_name'] : null;

        if ($plan->command === CreateCloudFolder::COMMAND) {
            return [
                'kind' => 'cloud_create_folder',
                'command' => $plan->command,
                'parent_id' => is_string($pre['parent_id'] ?? null) ? $pre['parent_id'] : '',
                'parent_name' => $previousName,
                'name' => is_string($pre['name'] ?? null) ? $pre['name'] : '',
                'summary' => $plan->summary,
            ];
        }

        return [
            'kind' => 'cloud_rename_node',
            'command' => $plan->command,
            'node_id' => is_string($pre['node_id'] ?? null) ? $pre['node_id'] : '',
            'node_kind' => is_string($pre['node_kind'] ?? null) ? $pre['node_kind'] : null,
            'parent_id' => is_string($pre['parent_id'] ?? null) ? $pre['parent_id'] : null,
            'parent_name' => is_string($pre['parent_name'] ?? null) ? $pre['parent_name'] : null,
            'previous_name' => $previousName,
            'new_name' => is_string($pre['new_name'] ?? null) ? $pre['new_name'] : '',
            'summary' => $plan->summary,
        ];
    }
}
