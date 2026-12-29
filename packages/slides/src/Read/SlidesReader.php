<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Read;

use stdClass;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Slides\Contracts\SlidesSource;

/**
 * Authorized ResourceReader for Vaulter presentations supporting slides_outline, slide_detail, and slide_notes.
 */
final readonly class SlidesReader implements ListsReadSelectors, ResourceReader
{
    public function __construct(
        private ?SlidesSource $source = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Slides;
    }

    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->source !== null ? ['slides_outline', 'slide_detail', 'slide_notes'] : [];
    }

    public function read(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?string $afterReceipt,
    ): ReadPage {
        $kind = $selector->kind ?? null;
        if (! is_string($kind)) {
            throw OfficeException::invalidInput('SlidesReader requires a string selector.kind.');
        }

        if ($this->source === null) {
            throw OfficeException::unsupportedContent('No SlidesSource is configured.');
        }

        return match ($kind) {
            'slides_outline' => $this->readOutline($context, $resource, $selector, $limit, $cursor),
            'slide_detail' => $this->readSlideDetail($context, $resource, $selector, $cursor),
            'slide_notes' => $this->readSlideNotes($context, $resource, $selector, $cursor),
            default => throw OfficeException::invalidInput('SlidesReader only accepts slides_outline, slide_detail, or slide_notes selectors.'),
        };
    }

    private function readOutline(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
    ): ReadPage {
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'query']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in slides_outline selector.');
        }

        $query = property_exists($selector, 'query') ? $selector->query : null;
        if ($query !== null && (! is_string($query) || strlen($query) > 512 || ! mb_check_encoding($query, 'UTF-8'))) {
            throw OfficeException::invalidInput('slides_outline.query must be valid UTF-8 up to 512 bytes.');
        }

        $resolved = $this->source?->readOutline($context, $resource, $query, $limit, $cursor);
        if ($resolved === null) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertScope($resolved, $context, $resource);

        $slides = [];
        foreach ($resolved['slides'] as $slide) {
            $item = [
                'slide_id' => $slide['slide_id'],
                'index' => $slide['index'],
                'title' => $slide['title'],
            ];
            if (isset($slide['layout']) && $slide['layout'] !== '') {
                $item['layout'] = $slide['layout'];
            }
            if (isset($slide['has_notes'])) {
                $item['has_notes'] = $slide['has_notes'];
            }
            $slides[] = (object) $item;
        }

        $truncated = $resolved['truncated'] ?? false;
        $nextCursor = $truncated && is_string($resolved['next_cursor'] ?? null) && $resolved['next_cursor'] !== ''
            ? $resolved['next_cursor']
            : null;
        $marker = new Marker($resolved['generation'] ?? 1, $resolved['position'] ?? 1);

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'slides_outline',
                'slides' => $slides,
            ],
            truncated: $truncated,
            nextCursor: $nextCursor,
            selectorKind: 'slides_outline',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated && $query === null,
            selectorDependencies: ['query' => $query],
        );
    }

    private function readSlideDetail(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?string $cursor,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('slide_detail does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'slide_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in slide_detail selector.');
        }

        $slideId = $selector->slide_id ?? null;
        if (! is_string($slideId) || $slideId === '' || strlen($slideId) > 255) {
            throw OfficeException::invalidInput('slide_detail.slide_id must be a non-empty string.');
        }

        $resolved = $this->source?->readSlide($context, $resource, $slideId);
        if ($resolved === null || $resolved['slide_id'] !== $slideId) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertScope($resolved, $context, $resource);

        $shapes = [];
        $shapeTexts = [];
        foreach ($resolved['shapes'] as $shape) {
            $shapes[] = (object) [
                'shape_id' => $shape['shape_id'],
                'type' => $shape['type'],
                'text' => $shape['text'],
            ];
            $shapeTexts[$shape['shape_id']] = $shape['text'];
        }

        $data = [
            'kind' => 'slide_detail',
            'slide_id' => $slideId,
            'index' => $resolved['index'],
            'title' => $resolved['title'],
            'shapes' => $shapes,
        ];
        if (isset($resolved['layout']) && $resolved['layout'] !== '') {
            $data['layout'] = $resolved['layout'];
        }

        $marker = new Marker($resolved['generation'] ?? 1, $resolved['position'] ?? 1);

        return new ReadPage(
            marker: $marker,
            data: (object) $data,
            truncated: false,
            nextCursor: null,
            selectorKind: 'slide_detail',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'slide_id' => $slideId,
                'shape_texts' => $shapeTexts,
            ],
        );
    }

    private function readSlideNotes(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?string $cursor,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('slide_notes does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'slide_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in slide_notes selector.');
        }

        $slideId = $selector->slide_id ?? null;
        if (! is_string($slideId) || $slideId === '' || strlen($slideId) > 255) {
            throw OfficeException::invalidInput('slide_notes.slide_id must be a non-empty string.');
        }

        $resolved = $this->source?->readNotes($context, $resource, $slideId);
        if ($resolved === null || $resolved['slide_id'] !== $slideId) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertScope($resolved, $context, $resource);

        $marker = new Marker($resolved['generation'] ?? 1, $resolved['position'] ?? 1);

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'slide_notes',
                'slide_id' => $slideId,
                'notes' => $resolved['notes'],
            ],
            truncated: false,
            nextCursor: null,
            selectorKind: 'slide_notes',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'slide_id' => $slideId,
                'notes' => $resolved['notes'],
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function assertScope(array $resolved, CallContext $context, ResourceEntry $resource): void
    {
        if (array_key_exists('resource_id', $resolved) && $resolved['resource_id'] !== $resource->resourceId) {
            throw OfficeException::resourceUnavailable();
        }
        if (array_key_exists('tenant_id', $resolved) && $resolved['tenant_id'] !== $context->tenantId) {
            throw OfficeException::resourceUnavailable();
        }
        if (array_key_exists('subject', $resolved) && $resolved['subject'] !== $context->effectiveSubject) {
            throw OfficeException::resourceUnavailable();
        }
    }
}
