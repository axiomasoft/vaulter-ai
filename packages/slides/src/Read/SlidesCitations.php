<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Read;

use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Slides\Contracts\SlidesSource;

/**
 * Supplies normalized `slides_slide` search match citations for authorized presentations.
 */
final readonly class SlidesCitations implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    public function __construct(
        private ?SlidesSource $source = null,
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
            if ($entry->resourceType !== ResourceType::Slides) {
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
                $slideId = $raw['slide_id'] ?? null;
                $snippet = $raw['snippet'] ?? null;
                if (! is_string($slideId) || $slideId === '' || ! is_string($snippet)) {
                    continue;
                }

                $match = [
                    'kind' => 'slides_slide',
                    'slide_id' => $slideId,
                    'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET_LENGTH),
                ];
                if (is_string($raw['shape_id'] ?? null) && $raw['shape_id'] !== '') {
                    $match['shape_id'] = $raw['shape_id'];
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
