<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Protocol;

use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Metadata describing an additive RFC 6902 JSON-Patch file extending office-v1.schema.json.
 */
final readonly class SchemaPatch
{
    /**
     * @param  list<string>  $aliases  Additional feature names that activate this patch.
     * @param  list<string>  $selectors  Read selector kinds introduced by this patch.
     * @param  list<string>  $commands  Versioned command names introduced by this patch.
     */
    public function __construct(
        public string $feature,
        public string $path,
        public array $aliases = [],
        public ?ResourceType $resourceType = null,
        public array $selectors = [],
        public array $commands = [],
        public bool $optInSelectors = false,
        public ?string $searchCitationsPath = null,
    ) {}
}
