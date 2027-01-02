<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Registry\ProposalDiffRendererRegistry;

/**
 * Reconstructs structured human-review diff payloads from immutable stored proposal preconditions.
 */
final readonly class ProposalDiffBuilder
{
    public function __construct(
        private ?ProposalDiffRendererRegistry $renderers = null,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function build(StoredProposal $proposal): ?array
    {
        if (! $proposal->hasPayload) {
            return null;
        }

        $rendered = $this->renderers?->render($proposal);
        if ($rendered !== null) {
            return $rendered;
        }

        $plan = $proposal->plan;
        $pre = $plan->preconditions;

        if ($plan->command === 'text.add_comment@1' || (isset($pre['block_id'], $pre['body']) && ! isset($pre['expected']))) {
            return $this->buildTextCommentDiff($plan->targets, $pre);
        }

        if ($plan->command === 'text.replace_exact@1' || isset($pre['block_id'], $pre['expected'], $pre['replacement'])) {
            return $this->buildTextDiff($plan->targets, $pre);
        }

        if ($plan->command === 'sheet.fill_formula@1' || isset($pre['sheet_id'], $pre['table_id'])) {
            return $this->buildSheetDiff($plan->targets, $pre, $plan->command === 'sheet.fill_formula@2' && ($pre['op'] ?? null) === 'add');
        }

        return [
            'kind' => 'command',
            'command' => $plan->command,
            'targets' => $plan->targets,
            'summary' => $plan->summary,
        ];
    }

    /**
     * @param  list<string>  $targets
     * @param  array<string, mixed>  $pre
     * @return array<string, mixed>
     */
    private function buildTextDiff(array $targets, array $pre): array
    {
        $blockId = is_string($pre['block_id'] ?? null) ? $pre['block_id'] : ($targets[0] ?? '');
        $expected = is_string($pre['expected'] ?? null) ? $pre['expected'] : '';
        $replacement = is_string($pre['replacement'] ?? null) ? $pre['replacement'] : '';
        $startUtf16 = is_int($pre['start_utf16'] ?? null) ? $pre['start_utf16'] : 0;

        $sectionPath = BlockIdentitySegments::stringList($pre['section_path'] ?? null);

        $beforeSegments = BlockIdentitySegments::fromIdentity($pre['block_identity'] ?? null);
        if ($beforeSegments === []) {
            $beforeSegments = $expected !== '' ? [['text' => $expected, 'marks' => []]] : [];
            $afterSegments = $replacement !== '' ? [['text' => $replacement, 'marks' => []]] : [];
        } else {
            $afterSegments = $this->applyReplacementToSegments($beforeSegments, $startUtf16, $expected, $replacement);
        }

        return [
            'kind' => 'text_replace',
            'block_id' => $blockId,
            'section_path' => $sectionPath,
            'expected' => $expected,
            'replacement' => $replacement,
            'start_utf16' => $startUtf16,
            'before_segments' => $beforeSegments,
            'after_segments' => $afterSegments,
        ];
    }

    /**
     * @param  list<string>  $targets
     * @param  array<string, mixed>  $pre
     * @return array<string, mixed>
     */
    private function buildTextCommentDiff(array $targets, array $pre): array
    {
        $blockId = is_string($pre['block_id'] ?? null) ? $pre['block_id'] : ($targets[0] ?? '');
        $body = is_string($pre['body'] ?? null) ? $pre['body'] : '';
        $sectionPath = BlockIdentitySegments::stringList($pre['section_path'] ?? null);

        return [
            'kind' => 'text_comment',
            'block_id' => $blockId,
            'section_path' => $sectionPath,
            'body' => $body,
            'parent_id' => is_string($pre['parent_id'] ?? null) ? $pre['parent_id'] : null,
            'excerpt' => is_string($pre['excerpt'] ?? null) ? $pre['excerpt'] : null,
            'citation' => is_array($pre['citation'] ?? null) ? $pre['citation'] : null,
        ];
    }

    /**
     * @param  list<string>  $targets
     * @param  array<string, mixed>  $pre
     * @return array<string, mixed>
     */
    private function buildSheetDiff(array $targets, array $pre, bool $addition): array
    {
        $sheetId = is_string($pre['sheet_id'] ?? null) ? $pre['sheet_id'] : '';
        $tableId = is_string($pre['table_id'] ?? null) ? $pre['table_id'] : '';
        $scope = is_string($pre['scope'] ?? null) ? $pre['scope'] : 'fixed_members';
        $destColId = is_string($pre['destination_column_id'] ?? null) ? $pre['destination_column_id'] : '';
        $destLetter = is_string($pre['destination_column_letter'] ?? null) ? $pre['destination_column_letter'] : '';
        $leftLetter = is_string($pre['left_column_letter'] ?? null) ? $pre['left_column_letter'] : '';
        $rightLetter = is_string($pre['right_column_letter'] ?? null) ? $pre['right_column_letter'] : '';

        $rowIds = BlockIdentitySegments::stringList(is_array($pre['row_ids'] ?? null) ? $pre['row_ids'] : $targets);

        $inputs = [];
        $symbol = $addition ? '+' : '-';
        $protected = is_array($pre['protected_row_ids'] ?? null) ? $pre['protected_row_ids'] : [];
        if (is_array($pre['expected_inputs'] ?? null)) {
            foreach ($rowIds as $index => $rowId) {
                $rowInput = $pre['expected_inputs'][$rowId] ?? null;
                if (is_array($rowInput)) {
                    $leftNum = is_array($rowInput['left'] ?? null) ? ($rowInput['left']['number'] ?? null) : null;
                    $rightNum = is_array($rowInput['right'] ?? null) ? ($rowInput['right']['number'] ?? null) : null;
                    $input = [
                        'row_id' => $rowId,
                        'left' => is_int($leftNum) || is_float($leftNum) ? $leftNum : null,
                        'right' => is_int($rightNum) || is_float($rightNum) ? $rightNum : null,
                    ];
                    if ($addition && $input['left'] !== null && $input['right'] !== null) {
                        $input['expected_after'] = $input['left'] + $input['right'];
                    }
                    $preparedRows = $pre['prepared_rows'] ?? null;
                    $expectedDest = $pre['expected_destination'] ?? null;
                    $row = is_array($preparedRows) ? ($preparedRows[$index] ?? null) : null;
                    if (is_int($row) && $row > 0 && $input['left'] !== null && $input['right'] !== null) {
                        $before = is_array($expectedDest) ? ($expectedDest[$index] ?? null) : null;
                        $beforeArr = is_array($before) ? $before : [];
                        $input['change'] = [
                            'address' => $destLetter.$row,
                            'before' => $beforeArr['formula'] ?? $beforeArr['number'] ?? $beforeArr['boolean'] ?? $beforeArr['text'] ?? null,
                            'expression' => "={$leftLetter}{$row}{$symbol}{$rightLetter}{$row}",
                            'operator' => $symbol,
                            'result' => $addition ? $input['left'] + $input['right'] : $input['left'] - $input['right'],
                            'protected' => in_array($rowId, $protected, true),
                        ];
                    }
                    $inputs[] = $input;
                }
            }
        }

        $template = $leftLetter !== '' && $rightLetter !== ''
            ? "={$leftLetter}{row}{$symbol}{$rightLetter}{row}"
            : ($addition ? 'add' : 'subtract');

        return [
            'kind' => 'sheet_fill_formula',
            'sheet_id' => $sheetId,
            'table_id' => $tableId,
            'scope' => $scope,
            'row_ids' => $rowIds,
            'destination_column_id' => $destColId,
            'destination_column_letter' => $destLetter,
            'left_column_letter' => $leftLetter,
            'right_column_letter' => $rightLetter,
            'formula_template' => $template,
            'inputs' => $inputs,
        ];
    }

    /**
     * @param  list<array{text: string, marks: list<array{type: string, attrs?: array<string, mixed>}>}>  $segments
     * @return list<array{text: string, marks: list<array{type: string, attrs?: array<string, mixed>}>}>
     */
    private function applyReplacementToSegments(array $segments, int $startUtf16, string $expected, string $replacement): array
    {
        $expectedUtf16Len = $this->utf16Length($expected);
        $endUtf16 = $startUtf16 + $expectedUtf16Len;
        $cursor = 0;
        $after = [];

        foreach ($segments as $segment) {
            $segText = $segment['text'];
            $segLen = $this->utf16Length($segText);
            $segEnd = $cursor + $segLen;

            if ($segEnd <= $startUtf16 || $cursor >= $endUtf16) {
                $after[] = $segment;
                $cursor = $segEnd;

                continue;
            }

            $localStart = max(0, $startUtf16 - $cursor);
            $localEnd = min($segLen, $endUtf16 - $cursor);
            $prefix = $this->utf16Slice($segText, 0, $localStart);
            $suffix = $this->utf16Slice($segText, $localEnd, $segLen - $localEnd);
            $replaced = $prefix.($cursor <= $startUtf16 ? $replacement : '').$suffix;
            if ($replaced !== '') {
                $after[] = [
                    'text' => $replaced,
                    'marks' => $segment['marks'],
                ];
            }

            $cursor = $segEnd;
        }

        return $after;
    }

    private function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    private function utf16Slice(string $text, int $startUnits, int $lengthUnits): string
    {
        if ($lengthUnits <= 0) {
            return '';
        }

        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $slice = substr($utf16, $startUnits * 2, $lengthUnits * 2);

        return mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE');
    }
}
