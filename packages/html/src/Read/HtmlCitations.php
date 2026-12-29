<?php

declare(strict_types=1);

namespace Vaulter\Ai\Html\Read;

use Closure;
use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Html\Contracts\HtmlSectionSource;

/**
 * Supplies normalized `html_section` search match citations for authorized HTML resources.
 * A failure while reading one HTML resource never drops citations for the remaining resources.
 */
final readonly class HtmlCitations implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    /**
     * @param  HtmlSectionSource|(Closure(CallContext, ResourceEntry, string): list<mixed>)|null  $resolver
     */
    public function __construct(
        private HtmlSectionSource|Closure|null $resolver = null,
    ) {}

    /**
     * @param  list<ResourceEntry>  $entries
     * @return array<string, list<array<string, mixed>>>
     */
    #[Override]
    public function citationsFor(CallContext $context, ?string $query, array $entries): array
    {
        $trimmed = trim($query ?? '');
        if ($this->resolver === null || $trimmed === '' || $entries === []) {
            return [];
        }

        $citations = [];
        foreach ($entries as $entry) {
            if ($entry->resourceType !== ResourceType::Html) {
                continue;
            }

            try {
                $rawMatches = $this->resolver instanceof HtmlSectionSource
                    ? $this->resolver->searchCitations($context, $entry, $trimmed)
                    : ($this->resolver)($context, $entry, $trimmed);
            } catch (Throwable) {
                continue;
            }

            $normalized = [];
            foreach ($rawMatches as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $sectionId = $raw['section_id'] ?? null;
                $snippet = $raw['snippet'] ?? null;
                if (! is_string($sectionId) || $sectionId === '' || ! is_string($snippet)) {
                    continue;
                }

                $match = [
                    'kind' => 'html_section',
                    'section_id' => $sectionId,
                    'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET_LENGTH),
                ];

                if (is_string($raw['revision_id'] ?? null) && $raw['revision_id'] !== '') {
                    $match['revision_id'] = $raw['revision_id'];
                }
                if (is_string($raw['selection_id'] ?? null) && $raw['selection_id'] !== '') {
                    $match['selection_id'] = $raw['selection_id'];
                }
                if (is_int($raw['byte_start'] ?? null) && $raw['byte_start'] >= 0) {
                    $match['byte_start'] = $raw['byte_start'];
                }
                if (is_int($raw['byte_end'] ?? null) && $raw['byte_end'] >= 0) {
                    $match['byte_end'] = $raw['byte_end'];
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
