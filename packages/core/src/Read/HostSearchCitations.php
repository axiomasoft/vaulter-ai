<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Read;

use Closure;
use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;

readonly class HostSearchCitations implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    /** @param  (Closure(CallContext, ResourceEntry, string): list<mixed>)|null  $search */
    public function __construct(
        private ?Closure $search,
        private ResourceType $resourceType,
        private string $kind,
        private string $idField,
        private string $optionalField,
        private ?int $optionalFieldLimit = null,
    ) {}

    #[Override]
    public function citationsFor(CallContext $context, ?string $query, array $entries): array
    {
        $trimmed = trim($query ?? '');
        if ($this->search === null || $trimmed === '' || $entries === []) {
            return [];
        }

        $citations = [];
        foreach ($entries as $entry) {
            if ($entry->resourceType !== $this->resourceType) {
                continue;
            }

            try {
                $rawMatches = ($this->search)($context, $entry, $trimmed);
            } catch (Throwable) {
                continue;
            }

            $normalized = [];
            foreach ($rawMatches as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $id = $raw[$this->idField] ?? null;
                $snippet = $raw['snippet'] ?? null;
                if (! is_string($id) || $id === '' || ! is_string($snippet)) {
                    continue;
                }

                $match = [
                    'kind' => $this->kind,
                    $this->idField => $id,
                    'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET_LENGTH),
                ];
                $optional = $raw[$this->optionalField] ?? null;
                if (is_string($optional) && $optional !== '') {
                    $match[$this->optionalField] = $this->optionalFieldLimit === null
                        ? $optional
                        : mb_substr($optional, 0, $this->optionalFieldLimit);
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
