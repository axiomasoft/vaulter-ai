<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Workspace;

use JsonException;
use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;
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
            $anchorSegments = $this->segmentsFromBlockIdentity($pre['anchor_identity'] ?? null);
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
                'marks' => $this->stringList($pre['marks'] ?? null),
                'anchor_excerpt' => $anchorExcerpt,
                'section_path' => $this->stringList($pre['section_path'] ?? null),
                'summary' => $plan->summary,
            ];
        }

        return [
            'kind' => 'text_delete',
            'command' => $plan->command,
            'block_id' => is_string($pre['block_id'] ?? null) ? $pre['block_id'] : ($plan->targets[0] ?? ''),
            'section_path' => $this->stringList($pre['section_path'] ?? null),
            'before_segments' => $this->segmentsFromBlockIdentity($pre['block_identity'] ?? null),
            'summary' => $plan->summary,
        ];
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return list<array{text: string, marks: list<array{type: string, attrs?: array<string, mixed>}>}>
     */
    private function segmentsFromBlockIdentity(mixed $identity): array
    {
        if (! is_string($identity) || $identity === '') {
            return [];
        }

        try {
            $node = json_decode($identity, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($node) || ! is_array($node['content'] ?? null)) {
            return [];
        }

        $segments = [];
        foreach ($node['content'] as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['type'] ?? null) === 'text' && is_string($child['text'] ?? null) && $child['text'] !== '') {
                $segments[] = [
                    'text' => $child['text'],
                    'marks' => $this->parseMarks($child['marks'] ?? null),
                ];
            } else {
                $segments[] = [
                    'text' => "\u{FFFC}",
                    'marks' => [],
                ];
            }
        }

        return $segments;
    }

    /**
     * @return list<array{type: string, attrs?: array<string, mixed>}>
     */
    private function parseMarks(mixed $rawMarks): array
    {
        $items = [];
        if (is_array($rawMarks)) {
            $items = $rawMarks;
        } elseif (is_string($rawMarks) && $rawMarks !== '') {
            foreach (explode("\n", $rawMarks) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $items[] = $decoded;
                    }
                } catch (JsonException) {
                    continue;
                }
            }
        }

        $marks = [];
        foreach ($items as $mark) {
            if (! is_array($mark) || ! is_string($mark['type'] ?? null) || $mark['type'] === '') {
                continue;
            }
            $entry = ['type' => $mark['type']];
            if (is_array($mark['attrs'] ?? null)) {
                $attrs = array_filter($mark['attrs'], is_string(...), ARRAY_FILTER_USE_KEY);
                if ($attrs !== []) {
                    $entry['attrs'] = $attrs;
                }
            }
            $marks[] = $entry;
        }

        return $marks;
    }
}
