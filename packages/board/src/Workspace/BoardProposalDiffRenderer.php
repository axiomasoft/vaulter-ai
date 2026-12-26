<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Workspace;

use Vaulter\Ai\Board\Commands\AddBoardNode;
use Vaulter\Ai\Board\Commands\ConnectBoardNodes;
use Vaulter\Ai\Board\Commands\UpdateBoardNode;
use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;

/**
 * Reconstructs structured human-review diff payloads for Board commands.
 */
final readonly class BoardProposalDiffRenderer implements ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool
    {
        return in_array($proposal->plan->command, [
            AddBoardNode::COMMAND,
            UpdateBoardNode::COMMAND,
            ConnectBoardNodes::COMMAND,
        ], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function render(StoredProposal $proposal): array
    {
        $plan = $proposal->plan;
        $pre = $plan->preconditions;

        return match ($plan->command) {
            AddBoardNode::COMMAND => [
                'kind' => 'board_add_node',
                'command' => $plan->command,
                'node_type' => is_string($pre['node_type'] ?? null) ? $pre['node_type'] : '',
                'label' => is_string($pre['label'] ?? null) ? $pre['label'] : '',
                'frame_id' => is_string($pre['frame_id'] ?? null) ? $pre['frame_id'] : null,
                'x' => is_int($pre['x'] ?? null) ? $pre['x'] : null,
                'y' => is_int($pre['y'] ?? null) ? $pre['y'] : null,
                'width' => is_int($pre['width'] ?? null) ? $pre['width'] : null,
                'height' => is_int($pre['height'] ?? null) ? $pre['height'] : null,
                'summary' => $plan->summary,
            ],
            UpdateBoardNode::COMMAND => [
                'kind' => 'board_update_node',
                'command' => $plan->command,
                'node_id' => is_string($pre['node_id'] ?? null) ? $pre['node_id'] : '',
                'label' => is_string($pre['label'] ?? null) ? $pre['label'] : null,
                'x' => is_int($pre['x'] ?? null) ? $pre['x'] : null,
                'y' => is_int($pre['y'] ?? null) ? $pre['y'] : null,
                'width' => is_int($pre['width'] ?? null) ? $pre['width'] : null,
                'height' => is_int($pre['height'] ?? null) ? $pre['height'] : null,
                'summary' => $plan->summary,
            ],
            default => [
                'kind' => 'board_connect_nodes',
                'command' => $plan->command,
                'from_node_id' => is_string($pre['from_node_id'] ?? null) ? $pre['from_node_id'] : '',
                'to_node_id' => is_string($pre['to_node_id'] ?? null) ? $pre['to_node_id'] : '',
                'label' => is_string($pre['label'] ?? null) ? $pre['label'] : null,
                'summary' => $plan->summary,
            ],
        };
    }
}
