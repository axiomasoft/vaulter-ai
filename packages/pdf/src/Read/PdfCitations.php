<?php

declare(strict_types=1);

namespace Vaulter\Ai\Pdf\Read;

use Closure;
use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Pdf\Contracts\PdfPageSource;

/**
 * Supplies normalized `pdf_page` search match citations for authorized PDF resources.
 * A failure while reading one PDF never drops citations for the remaining resources.
 */
final readonly class PdfCitations implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    /**
     * @param  PdfPageSource|(Closure(CallContext, ResourceEntry, string): list<mixed>)|null  $resolver
     */
    public function __construct(
        private PdfPageSource|Closure|null $resolver = null,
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
            if ($entry->resourceType !== ResourceType::Pdf) {
                continue;
            }

            try {
                $rawMatches = $this->resolver instanceof PdfPageSource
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
                $page = $raw['page'] ?? null;
                $snippet = $raw['snippet'] ?? null;
                if (! is_int($page) || $page < 1 || ! is_string($snippet)) {
                    continue;
                }

                $match = [
                    'kind' => 'pdf_page',
                    'page' => $page,
                    'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET_LENGTH),
                ];

                if (is_string($raw['revision_id'] ?? null) && $raw['revision_id'] !== '') {
                    $match['revision_id'] = $raw['revision_id'];
                }
                if (is_string($raw['selection_id'] ?? null) && $raw['selection_id'] !== '') {
                    $match['selection_id'] = $raw['selection_id'];
                }
                if (is_array($raw['region'] ?? null)) {
                    $match['region'] = $raw['region'];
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
