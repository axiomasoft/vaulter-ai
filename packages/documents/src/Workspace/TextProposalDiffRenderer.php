<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Workspace;

use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Workspace\BlockIdentitySegments;
use Vaulter\Ai\Documents\Commands\DeleteBlock;
use Vaulter\Ai\Documents\Commands\InsertBlock;

/**
 * Reconstructs structured human-review diff payloads for document block insert/delete proposals.
 */
final readonly class TextProposalDiffRenderer implements ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool
    {
        return in_array($proposal->plan->command, [
            InsertBlock::COMMAND,
            DeleteBlock::COMMAND,
        ], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function render(StoredProposal $proposal): array
    {
        $plan = $proposal->plan;
        $pre = $plan->preconditions;

        if ($plan->command === InsertBlock::COMMAND) {
            $anchorSegments = BlockIdentitySegments::fromIdentity($pre['anchor_identity'] ?? null);
            $anchorExcerpt = $anchorSegments === []
                ? null
                : implode('', array_column($anchorSegments, 'text'));

            return [
                'kind' => 'text_insert',
                'command' => $plan->command,
                'anchor_block_id' => is_string($pre['anchor_block_id'] ?? null) ? $pre['anchor_block_id'] : ($plan->targets[0] ?? ''),
                'new_block_id' => is_string($pre['new_block_id'] ?? null) ? $pre['new_block_id'] : ($plan->targets[1] ?? null),
                'position' => is_string($pre['position'] ?? null) ? $pre['position'] : 'after',
                'block_type' => is_string($pre['block_type'] ?? null) ? $pre['block_type'] : 'paragraph',
                'level' => is_int($pre['level'] ?? null) ? $pre['level'] : null,
                'text' => is_string($pre['text'] ?? null) ? $pre['text'] : '',
                'marks' => BlockIdentitySegments::stringList($pre['marks'] ?? null),
                'anchor_excerpt' => $anchorExcerpt,
                'section_path' => BlockIdentitySegments::stringList($pre['section_path'] ?? null),
                'summary' => $plan->summary,
            ];
        }

        return [
            'kind' => 'text_delete',
            'command' => $plan->command,
            'block_id' => is_string($pre['block_id'] ?? null) ? $pre['block_id'] : ($plan->targets[0] ?? ''),
            'section_path' => BlockIdentitySegments::stringList($pre['section_path'] ?? null),
            'before_segments' => BlockIdentitySegments::fromIdentity($pre['block_identity'] ?? null),
            'summary' => $plan->summary,
        ];
    }
}
