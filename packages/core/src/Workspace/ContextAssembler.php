<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

/**
 * Deterministic, dual byte + token budget context assembler for document-scoped AI threads.
 *
 * Priority order (highest to lowest):
 *   1. host_policy
 *   2. pinned_rules
 *   3. current selection and fresh document context
 *   4. confirmed_summary (earlier decisions)
 *   5. recent_turns (newest-first fit, returned chronologically; rejected proposals are never marked as document truth)
 */
final readonly class ContextAssembler
{
    public const int DEFAULT_MAX_BYTES = 49152;

    public const int DEFAULT_MAX_TOKENS = 12000;

    /**
     * Approximate token count safely for UTF-8 (including Cyrillic / multi-byte scripts).
     */
    public static function estimateTokens(string $text): int
    {
        $bytes = strlen($text);
        if ($bytes === 0) {
            return 0;
        }
        $chars = mb_strlen($text, 'UTF-8');

        return max(1, (int) ceil(max($bytes / 3.0, $chars / 3.2)));
    }

    /**
     * @param  array{
     *   host_policy?: string,
     *   pinned_rules?: list<string>,
     *   confirmed_summary?: string|null,
     *   document_context?: string|null,
     *   selection_text?: string|null,
     *   recent_turns?: list<array{role:string, content:string, proposal_status?:string|null}>,
     *   max_bytes?: int,
     *   max_tokens?: int
     * }  $input
     * @return array{
     *   sections: array{host_policy:string, pinned_rules:list<string>, confirmed_summary:?string, document_context:?string, selection_text:?string},
     *   messages: list<array{role:string, content:string}>,
     *   coverage: array{byte_size:int, estimated_tokens:int, max_bytes:int, max_tokens:int, truncated:bool, dropped_sections:list<string>, included_turns:int, dropped_turns:int}
     * }
     */
    public function assemble(array $input): array
    {
        $maxBytes = max(0, (int) ($input['max_bytes'] ?? self::DEFAULT_MAX_BYTES));
        $maxTokens = max(0, (int) ($input['max_tokens'] ?? self::DEFAULT_MAX_TOKENS));

        $usedBytes = 0;
        $usedTokens = 0;
        $truncated = false;
        $droppedSections = [];

        $fits = static function (string $chunk) use (&$usedBytes, &$usedTokens, $maxBytes, $maxTokens): bool {
            $b = strlen($chunk);
            $t = self::estimateTokens($chunk);

            return ($usedBytes + $b) <= $maxBytes && ($usedTokens + $t) <= $maxTokens;
        };
        $charge = static function (string $chunk) use (&$usedBytes, &$usedTokens): void {
            $usedBytes += strlen($chunk);
            $usedTokens += self::estimateTokens($chunk);
        };

        $hostPolicy = trim((string) ($input['host_policy'] ?? ''));
        if ($hostPolicy !== '') {
            if ($fits($hostPolicy)) {
                $charge($hostPolicy);
            } else {
                $hostPolicy = $this->truncateToBudget($hostPolicy, $maxBytes, $maxTokens);
                $charge($hostPolicy);
                $truncated = true;
                $droppedSections[] = 'host_policy_trimmed';
            }
        }

        $rules = [];
        foreach ($input['pinned_rules'] ?? [] as $rule) {
            $trimmed = trim((string) $rule);
            if ($trimmed === '') {
                continue;
            }
            if ($fits($trimmed)) {
                $rules[] = $trimmed;
                $charge($trimmed);
            } else {
                $truncated = true;
                if (! in_array('pinned_rules', $droppedSections, true)) {
                    $droppedSections[] = 'pinned_rules';
                }
            }
        }

        $include = function (string $section, string $value, bool $atomic = false) use (
            $fits, $charge, $maxBytes, $maxTokens, &$usedBytes, &$usedTokens, &$truncated, &$droppedSections,
        ): ?string {
            if ($value === '') {
                return null;
            }
            if (! $fits($value)) {
                $truncated = true;
                $value = $atomic ? '' : $this->truncateToBudget($value, $maxBytes - $usedBytes, $maxTokens - $usedTokens);
                $droppedSections[] = $section.($value === '' ? '' : '_trimmed');
            }
            $charge($value);

            return $value !== '' ? $value : null;
        };
        // Never propose replacing only the prefix of a user's selection.
        $includedSelection = $include('selection_text', (string) ($input['selection_text'] ?? ''), true);
        $includedDoc = $include('document_context', trim((string) ($input['document_context'] ?? '')));
        $includedSummary = $include('confirmed_summary', trim((string) ($input['confirmed_summary'] ?? '')), true);

        $rawTurns = $input['recent_turns'] ?? [];
        $keptReversed = [];
        $droppedTurns = 0;
        for ($i = count($rawTurns) - 1; $i >= 0; $i--) {
            $turn = $rawTurns[$i];
            $content = (string) ($turn['content'] ?? '');
            $role = (string) ($turn['role'] ?? 'user');
            $proposalStatus = $turn['proposal_status'] ?? null;
            if (! in_array($role, ['assistant', 'user'], true)) {
                $droppedTurns++;
                $truncated = true;
                continue;
            }
            if ($proposalStatus === 'rejected') {
                // Explicitly prevent rejected proposals from being treated as document truth.
                $content = '[Отклонённое предложение — не является частью документа]: '.$content;
            } elseif ($proposalStatus !== null && $proposalStatus !== 'applied') {
                $content = '[Неприменённое предложение — не является частью документа]: '.$content;
            }
            if ($fits($content)) {
                $keptReversed[] = ['role' => $role, 'content' => $content];
                $charge($content);
            } else {
                $droppedTurns++;
                $truncated = true;
            }
        }
        if ($droppedTurns > 0) {
            $droppedSections[] = 'recent_turns';
        }

        return [
            'sections' => [
                'host_policy' => $hostPolicy,
                'pinned_rules' => $rules,
                'confirmed_summary' => $includedSummary,
                'document_context' => $includedDoc,
                'selection_text' => $includedSelection,
            ],
            'messages' => array_reverse($keptReversed),
            'coverage' => [
                'byte_size' => $usedBytes,
                'estimated_tokens' => $usedTokens,
                'max_bytes' => $maxBytes,
                'max_tokens' => $maxTokens,
                'truncated' => $truncated,
                'dropped_sections' => $droppedSections,
                'included_turns' => count($keptReversed),
                'dropped_turns' => $droppedTurns,
            ],
        ];
    }

    private function truncateToBudget(string $text, int $maxBytes, int $maxTokens): string
    {
        $suffix = '…';
        // estimateTokens is ceil(bytes / 3) for valid UTF-8. Reserve the suffix before cutting.
        $limit = min($maxBytes, 3 * min($maxTokens, strlen($text)));
        if ($limit < strlen($suffix)) {
            return '';
        }

        return rtrim(mb_strcut($text, 0, $limit - strlen($suffix), 'UTF-8')).$suffix;
    }
}
