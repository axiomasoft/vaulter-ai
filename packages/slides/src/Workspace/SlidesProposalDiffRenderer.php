<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Workspace;

use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Slides\Commands\AddSlide;
use Vaulter\Ai\Slides\Commands\ReplaceSlideText;
use Vaulter\Ai\Slides\Commands\UpdateSlideNotes;

/**
 * Reconstructs structured human-review diff payloads for Slides commands.
 */
final readonly class SlidesProposalDiffRenderer implements ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool
    {
        return in_array($proposal->plan->command, [
            ReplaceSlideText::COMMAND,
            UpdateSlideNotes::COMMAND,
            AddSlide::COMMAND,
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
            ReplaceSlideText::COMMAND => [
                'kind' => 'slides_replace_text',
                'command' => $plan->command,
                'slide_id' => is_string($pre['slide_id'] ?? null) ? $pre['slide_id'] : '',
                'shape_id' => is_string($pre['shape_id'] ?? null) ? $pre['shape_id'] : '',
                'expected' => is_string($pre['expected'] ?? null) ? $pre['expected'] : '',
                'replacement' => is_string($pre['replacement'] ?? null) ? $pre['replacement'] : '',
                'summary' => $plan->summary,
            ],
            UpdateSlideNotes::COMMAND => [
                'kind' => 'slides_update_notes',
                'command' => $plan->command,
                'slide_id' => is_string($pre['slide_id'] ?? null) ? $pre['slide_id'] : '',
                'previous_notes' => is_string($pre['previous_notes'] ?? null) ? $pre['previous_notes'] : null,
                'notes' => is_string($pre['notes'] ?? null) ? $pre['notes'] : '',
                'summary' => $plan->summary,
            ],
            default => [
                'kind' => 'slides_add_slide',
                'command' => $plan->command,
                'title' => is_string($pre['title'] ?? null) ? $pre['title'] : '',
                'layout' => is_string($pre['layout'] ?? null) ? $pre['layout'] : null,
                'after_slide_id' => is_string($pre['after_slide_id'] ?? null) ? $pre['after_slide_id'] : null,
                'notes' => is_string($pre['notes'] ?? null) ? $pre['notes'] : null,
                'summary' => $plan->summary,
            ],
        };
    }
}
