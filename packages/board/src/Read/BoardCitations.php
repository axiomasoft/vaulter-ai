<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Read;

use Override;
use Throwable;
use Vaulter\Ai\Board\Contracts\BoardSource;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Supplies normalized `board_node` search match citations for authorized boards.
 */
final readonly class BoardCitations implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    public function __construct(
        private ?BoardSource $source = null,
    ) {}

    /**
     * @param  list<ResourceEntry>  $entries
     * @return array<string, list<array<string, mixed>>>
     */
    #[Override]
    public function citationsFor(CallContext $context, ?string $query, array $entries): array
    {
        $trimmed = trim($query ?? '');
        if ($this->source === null || $trimmed === '' || $entries === []) {
            return [];
        }

        $citations = [];
        foreach ($entries as $entry) {
            if ($entry->resourceType !== ResourceType::Board) {
                continue;
            }

            try {
                $rawMatches = $this->source->searchCitations($context, $entry, $trimmed);
            } catch (Throwable) {
                continue;
            }

            $normalized = [];
            foreach ($rawMatches as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $nodeId = $raw['node_id'] ?? null;
                $snippet = $raw['snippet'] ?? null;
                if (! is_string($nodeId) || $nodeId === '' || ! is_string($snippet)) {
                    continue;
                }

                $match = [
                    'kind' => 'board_node',
                    'node_id' => $nodeId,
                    'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET_LENGTH),
                ];
                if (is_string($raw['frame_id'] ?? null) && $raw['frame_id'] !== '') {
                    $match['frame_id'] = $raw['frame_id'];
                }

                $normalized[] = $match;
                if (count($normalized) >= self::MAX_MATCHES_PER_RESOURCE) {
                    break;
                }
            }

            if ($normalized !== []) {
                $citations[$entry->resourceId] = $normalized;
            }
        }

        return $citations;
    }
}
