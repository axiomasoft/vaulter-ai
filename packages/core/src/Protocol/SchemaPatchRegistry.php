<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Protocol;

use InvalidArgumentException;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Registry of additive Office v1 JSON-Schema patches contributed by core and optional adapters.
 */
final class SchemaPatchRegistry
{
    /** @var array<string, SchemaPatch> keyed by canonical feature name */
    private array $patches = [];

    /** @var array<string, string> feature alias -> canonical feature name */
    private array $aliases = [];

    /** @var array<string, string> resource_type value -> canonical feature name */
    private array $byResourceType = [];

    /** @var array<string, string> selector kind -> canonical feature name */
    private array $bySelector = [];

    /** @var array<string, string> command name -> canonical feature name */
    private array $byCommand = [];

    /** @var array<string, true> "{resourceType}\0{selectorKind}" -> true */
    private array $optInSelectors = [];

    private int $revision = 0;

    public static function withBuiltIns(): self
    {
        $registry = new self;
        $contractsDir = dirname(__DIR__, 2).'/resources/contracts';

        $registry->register(new SchemaPatch(
            feature: 'sheet_range',
            path: $contractsDir.'/office-range.patch.json',
            resourceType: ResourceType::Sheet,
            selectors: ['sheet_range'],
            optInSelectors: true,
        ));

        $registry->register(new SchemaPatch(
            feature: 'sheet_addition',
            path: $contractsDir.'/office-add.patch.json',
            aliases: ['sheet.fill_formula@2'],
            resourceType: ResourceType::Sheet,
            commands: ['sheet.fill_formula@2'],
        ));

        $registry->register(new SchemaPatch(
            feature: 'text_comments',
            path: $contractsDir.'/office-comment.patch.json',
            aliases: ['text.add_comment@1'],
            resourceType: ResourceType::Text,
            commands: ['text.add_comment@1'],
        ));

        $registry->register(new SchemaPatch(
            feature: 'search_citations',
            path: $contractsDir.'/office-search-citations.patch.json',
        ));

        $registry->register(new SchemaPatch(
            feature: 'pdf_page',
            path: $contractsDir.'/office-pdf.patch.json',
            aliases: ['pdf'],
            resourceType: ResourceType::Pdf,
            selectors: ['pdf_page'],
            optInSelectors: true,
        ));

        $registry->register(new SchemaPatch(
            feature: 'html_section',
            path: $contractsDir.'/office-html.patch.json',
            aliases: ['html'],
            resourceType: ResourceType::Html,
            selectors: ['html_section'],
            optInSelectors: true,
        ));

        return $registry;
    }

    public function register(SchemaPatch $patch): void
    {
        if ($patch->feature === '' || $patch->path === '') {
            throw new InvalidArgumentException('SchemaPatch feature and path must be non-empty strings.');
        }

        $this->patches[$patch->feature] = $patch;
        $this->aliases[$patch->feature] = $patch->feature;

        foreach ($patch->aliases as $alias) {
            if ($alias !== '') {
                $this->aliases[$alias] = $patch->feature;
            }
        }

        if ($patch->resourceType !== null && ! in_array($patch->resourceType, [ResourceType::Text, ResourceType::Sheet], true)) {
            $this->byResourceType[$patch->resourceType->value] = $patch->feature;
            $this->aliases[$patch->resourceType->value] = $patch->feature;
        }

        foreach ($patch->selectors as $selector) {
            if ($selector === '') {
                continue;
            }
            $this->bySelector[$selector] = $patch->feature;
            $this->aliases[$selector] = $patch->feature;
            if ($patch->optInSelectors && $patch->resourceType !== null) {
                $this->optInSelectors[$patch->resourceType->value."\0".$selector] = true;
            }
        }

        foreach ($patch->commands as $command) {
            if ($command === '') {
                continue;
            }
            $this->byCommand[$command] = $patch->feature;
            $this->aliases[$command] = $patch->feature;
        }

        $this->revision++;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    public function resolveFeature(string $name): ?string
    {
        if ($name === '') {
            return null;
        }

        return $this->aliases[$name] ?? null;
    }

    public function patch(string $feature): ?SchemaPatch
    {
        $canonical = $this->resolveFeature($feature);

        return $canonical === null ? null : ($this->patches[$canonical] ?? null);
    }

    /**
     * @return list<SchemaPatch>
     */
    public function all(): array
    {
        return array_values($this->patches);
    }

    public function featureForCommand(string $command): ?string
    {
        return $this->byCommand[$command] ?? null;
    }

    public function featureForResourceType(string $resourceType): ?string
    {
        return $this->byResourceType[$resourceType] ?? null;
    }

    public function featureForSelector(string $selectorKind): ?string
    {
        return $this->bySelector[$selectorKind] ?? null;
    }

    public function isOptInSelector(ResourceType $resourceType, string $selectorKind): bool
    {
        return isset($this->optInSelectors[$resourceType->value."\0".$selectorKind]);
    }

    /**
     * Collect companion search-citation patch paths from all registered adapters.
     *
     * @return list<string>
     */
    public function searchCitationPatchPaths(): array
    {
        $paths = [];
        foreach ($this->patches as $patch) {
            if ($patch->searchCitationsPath !== null && $patch->searchCitationsPath !== '') {
                $paths[] = $patch->searchCitationsPath;
            }
        }

        return array_values(array_unique($paths));
    }
}
