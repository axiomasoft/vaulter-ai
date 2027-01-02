<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Projection;

use JsonException;
use RuntimeException;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Documents\Content\TipTap\LinkSchemeValidator;

/**
 * Normalizes TipTap rich-text ASTs and extracts addressable paragraph/heading blocks with
 * Fragment.fromArray mark-run merging, U+FFFC inline leaf mapping, heading paths, and duplicate checks.
 */
final readonly class RichTextBlockExtractor
{
    public const string LEAF_TOKEN = "\u{FFFC}";

    /** @var list<string> */
    private const array ADDRESSABLE_KINDS = ['paragraph', 'heading'];

    /**
     * @param  array<string, mixed>  $doc
     * @return list<ExtractedTextBlock>
     */
    public function extract(array $doc, ?ContentProtectionPolicy $policy = null): array
    {
        if (($doc['type'] ?? null) !== 'doc') {
            throw OfficeException::unsupportedContent('Root document node must have type doc.');
        }

        /** @var array<int, array{label:string,id:?string}> $headingStack */
        $headingStack = [];
        /** @var array<string, true> $seenBlockIds */
        $seenBlockIds = [];
        /** @var list<ExtractedTextBlock> $blocks */
        $blocks = [];

        $children = $doc['content'] ?? [];
        if (is_array($children)) {
            $hiddenIds = $policy === null ? [] : self::hiddenBlockIds($doc, $policy);
            if ($policy !== null && isset($hiddenIds[''])) {
                // IDs alone cannot distinguish visible and hidden legacy headings.
                return $this->extract(self::visibleTree($doc, $policy));
            }
            $this->walkChildren($children, null, $headingStack, $seenBlockIds, $blocks, $hiddenIds);
        }

        return $blocks;
    }

    /**
     * Retain only section boundaries from hidden subtrees so earlier headings cannot reappear.
     *
     * @param  array<string,mixed>  $node
     * @return array<string,mixed>
     */
    public static function visibleTree(array $node, ContentProtectionPolicy $policy, bool $hidden = false): array
    {
        $hidden = $hidden || ! $policy->canReadNode($node);
        if ($hidden && ($node['type'] ?? null) === 'heading') {
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

            return ['type' => 'heading', 'attrs' => ['level' => $attrs['level'] ?? 1]];
        }
        $visible = [];
        if (is_array($node['content'] ?? null)) {
            foreach ($node['content'] as $child) {
                if (is_array($child)) {
                    $filtered = self::visibleTree(array_filter($child, is_string(...), ARRAY_FILTER_USE_KEY), $policy, $hidden);
                    if ($filtered !== []) {
                        $visible[] = $filtered;
                    }
                }
            }
            $node['content'] = $visible;
        }

        return $hidden ? ($visible === [] ? [] : ['type' => 'doc', 'content' => $visible]) : $node;
    }

    /**
     * Compute wire segments from a stored normalized block node.
     *
     * @param  array<string, mixed>  $formattedNode
     * @return list<array{text: string, marks: list<string>, href?: string}>
     */
    public static function wireSegmentsFromFormattedNode(array $formattedNode, bool $includeHref = false): array
    {
        $content = $formattedNode['content'] ?? [];
        if (! is_array($content) || $content === []) {
            return [];
        }

        $segments = [];
        foreach ($content as $child) {
            if (! is_array($child)) {
                continue;
            }
            $type = $child['type'] ?? null;
            if ($type === 'text') {
                $text = $child['text'] ?? '';
                if (! is_string($text) || $text === '') {
                    continue;
                }
                $marks = [];
                $href = null;
                if (isset($child['marks']) && is_array($child['marks'])) {
                    foreach ($child['marks'] as $mark) {
                        if (is_array($mark) && is_string($mark['type'] ?? null) && $mark['type'] !== '') {
                            $marks[] = $mark['type'];
                            if ($includeHref && $mark['type'] === 'link') {
                                $attributes = $mark['attrs'] ?? null;
                                $value = is_array($attributes) ? ($attributes['href'] ?? null) : null;
                                $href = is_string($value) ? LinkSchemeValidator::sanitize($value) : null;
                            }
                        }
                    }
                }
                $segments[] = [
                    'text' => $text,
                    'marks' => array_values(array_unique($marks)),
                    ...($href === null ? [] : ['href' => $href]),
                ];
            } else {
                $segments[] = [
                    'text' => self::LEAF_TOKEN,
                    'marks' => [],
                ];
            }
        }

        return $segments;
    }

    /**
     * Merge adjacent text nodes carrying identical marks+attrs, drop empty text nodes, and preserve inline leaves.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public static function normalizeBlock(array $node): array
    {
        $rawContent = $node['content'] ?? null;
        if (! is_array($rawContent)) {
            return $node;
        }

        $normalized = [];
        foreach ($rawContent as $child) {
            if (! is_array($child)) {
                continue;
            }

            /** @var array<string, mixed> $child */
            $type = $child['type'] ?? null;
            if ($type === 'text') {
                $text = $child['text'] ?? '';
                if (! is_string($text) || $text === '') {
                    continue;
                }
                $marks = isset($child['marks']) && is_array($child['marks']) ? $child['marks'] : [];
                if ($marks === []) {
                    unset($child['marks']);
                }

                $lastIdx = array_key_last($normalized);
                if (
                    $lastIdx !== null
                    && ($normalized[$lastIdx]['type'] ?? null) === 'text'
                    && self::markSignature(is_array($normalized[$lastIdx]['marks'] ?? null) ? $normalized[$lastIdx]['marks'] : [])
                    === self::markSignature($marks)
                ) {
                    $prevText = is_string($normalized[$lastIdx]['text'] ?? null) ? $normalized[$lastIdx]['text'] : '';
                    $normalized[$lastIdx]['text'] = $prevText.$text;

                    continue;
                }
            }

            $normalized[] = $child;
        }

        if ($normalized === []) {
            unset($node['content']);
        } else {
            $node['content'] = $normalized;
        }

        return $node;
    }

    /**
     * @param  array<mixed>  $children
     * @param  array<int, array{label:string,id:?string}>  $headingStack
     * @param  array<string, true>  $seenBlockIds
     * @param  array<string,true>  $hiddenIds
     * @param  list<ExtractedTextBlock>  $blocks
     */
    private function walkChildren(
        array $children,
        ?string $parentId,
        array &$headingStack,
        array &$seenBlockIds,
        array &$blocks,
        array $hiddenIds,
    ): void {
        foreach ($children as $child) {
            if (! is_array($child)) {
                continue;
            }
            $type = $child['type'] ?? null;
            if (! is_string($type)) {
                continue;
            }

            /** @var array<string, mixed> $child */
            $attrs = isset($child['attrs']) && is_array($child['attrs']) ? $child['attrs'] : [];
            $rawBlockId = $attrs['blockId'] ?? null;

            if (in_array($type, self::ADDRESSABLE_KINDS, true)) {
                if (! is_string($rawBlockId) || $rawBlockId === '') {
                    // Non-addressable legacy block without blockId: still update heading stack if heading.
                    if ($type === 'heading') {
                        $normalized = self::normalizeBlock($child);
                        $this->pushHeading($headingStack, $attrs['level'] ?? 1, $this->plainText($normalized));
                    }

                    continue;
                }

                if (isset($seenBlockIds[$rawBlockId])) {
                    throw OfficeException::unsupportedContent("Duplicate blockId [{$rawBlockId}] in document.");
                }
                $seenBlockIds[$rawBlockId] = true;

                $normalized = self::normalizeBlock($child);
                $plainText = $this->plainText($normalized);

                if ($type === 'heading') {
                    $this->pushHeading($headingStack, $attrs['level'] ?? 1, $plainText, $rawBlockId);
                }

                if (isset($hiddenIds[$rawBlockId])) {
                    continue;
                }

                ksort($headingStack);
                $visibleHeadings = $hiddenIds === [] ? $headingStack : array_filter(
                    $headingStack,
                    static fn (array $heading): bool => $heading['id'] === null || ! isset($hiddenIds[$heading['id']]),
                );
                $headingPath = array_column($visibleHeadings, 'label');
                $headingBlockIds = array_column($visibleHeadings, 'id');

                $searchText = trim(implode(' ', [...$headingPath, $plainText]));
                try {
                    $encodedNode = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } catch (JsonException $e) {
                    throw new RuntimeException('Failed to serialize normalized text block.', 0, $e);
                }

                $blocks[] = new ExtractedTextBlock(
                    blockId: $rawBlockId,
                    parentId: $parentId,
                    ordinal: count($blocks),
                    nodeKind: $type,
                    headingPath: $headingPath,
                    plainText: $plainText,
                    searchText: $searchText,
                    formattedNode: $normalized,
                    sourceHashBinary: hash('sha256', $encodedNode, true),
                    headingBlockIds: $headingBlockIds,
                );

                continue;
            }

            if (isset($child['content']) && is_array($child['content'])) {
                $childParent = is_string($rawBlockId) && $rawBlockId !== '' ? $rawBlockId : $parentId;
                $this->walkChildren($child['content'], $childParent, $headingStack, $seenBlockIds, $blocks, $hiddenIds);
            }
        }
    }

    /**
     * @param  array<int, array{label:string,id:?string}>  $stack
     */
    private function pushHeading(array &$stack, mixed $rawLevel, string $text, ?string $id = null): void
    {
        $level = is_numeric($rawLevel) ? (int) $rawLevel : 1;
        $level = max(1, min(6, $level));
        foreach (array_keys($stack) as $existingLevel) {
            if ($existingLevel >= $level) {
                unset($stack[$existingLevel]);
            }
        }
        $trimmed = trim($text);
        if ($trimmed !== '') {
            $stack[$level] = ['label' => $trimmed, 'id' => $id];
        }
    }

    /** @param array<string, mixed> $block */
    private function plainText(array $block): string
    {
        $content = $block['content'] ?? [];
        if (! is_array($content)) {
            return '';
        }

        $out = '';
        foreach ($content as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['type'] ?? null) === 'text') {
                $text = $child['text'] ?? '';
                if (is_string($text)) {
                    $out .= $text;
                }
            } else {
                $out .= self::LEAF_TOKEN;
            }
        }

        return $out;
    }

    /** @param array<mixed> $marks */
    public static function markSignature(array $marks): string
    {
        if ($marks === []) {
            return '';
        }

        $encoded = [];
        foreach ($marks as $mark) {
            if (! is_array($mark)) {
                continue;
            }
            $encoded[] = json_encode(self::sortRecursive($mark), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        sort($encoded, SORT_STRING);

        return implode("\n", $encoded);
    }

    public static function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sortRecursive(...), $value);
        }
        ksort($value, SORT_STRING);

        return array_map(self::sortRecursive(...), $value);
    }

    /**
     * Find an addressable block by blockId along with its ancestor node chain.
     *
     * @param  array<string, mixed>  $document
     * @return array{path: list<int>, rawBlock: array<string, mixed>, ancestors: list<array<string, mixed>>}|null
     */
    public static function findBlockWithAncestors(array $document, string $blockId): ?array
    {
        return self::searchBlockWithAncestors($document, $blockId, [], []);
    }

    /**
     * @param  array<string,mixed>  $document
     * @return array<string,true>
     */
    public static function hiddenBlockIds(array $document, ContentProtectionPolicy $policy): array
    {
        $hidden = [];
        foreach (self::protectedBlockModes($document, $policy) as $id => $mode) {
            if ($mode === 'hidden') {
                $hidden[$id] = true;
            }
        }

        return $hidden;
    }

    /**
     * @param  list<string>  $path
     * @param  list<mixed>  $ids
     * @param  array<string,true>  $hiddenIds
     * @return list<string>
     */
    public static function visiblePath(array $path, array $ids, array $hiddenIds): array
    {
        if ($hiddenIds === []) {
            return $path;
        }
        if (count($ids) !== count($path)) {
            return [];
        }

        $visible = [];
        foreach ($path as $index => $label) {
            $id = $ids[$index];
            if (($id === null && ! isset($hiddenIds[''])) || (is_string($id) && $id !== '' && ! isset($hiddenIds[$id]))) {
                $visible[] = $label;
            }
        }

        return $visible;
    }

    /**
     * Evaluate ContentProtectionPolicy across all addressable blocks in a document AST.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, 'read_only'|'hidden'>
     */
    public static function protectedBlockModes(array $document, ContentProtectionPolicy $policy): array
    {
        if ($policy->isEmpty()) {
            return [];
        }

        $modes = [];
        self::collectProtectedModes($document, $policy, [], $modes);

        return $modes;
    }

    /**
     * Enforce that the target block (including all ancestor containers) is editable under ContentProtectionPolicy.
     *
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>>|null The checked ancestors, or null if no path was checked.
     */
    public static function assertBlockEditable(array $document, string $blockId, ContentProtectionPolicy $policy): ?array
    {
        if ($policy->isEmpty()) {
            return null;
        }

        $found = self::findBlockWithAncestors($document, $blockId);
        if ($found === null) {
            return null;
        }

        $mode = $policy->modeForPath([...$found['ancestors'], $found['rawBlock']]);
        if ($mode === 'hidden') {
            throw OfficeException::resourceUnavailable();
        }
        if ($mode === 'read_only') {
            throw OfficeException::unsupportedContent('content_protected');
        }

        return $found['ancestors'];
    }

    /**
     * Extract sanitized JSON items for EditorContextSchema, omitting hidden subtrees.
     *
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>>
     */
    public static function sanitizedItemsForContext(array $document, ContentProtectionPolicy $policy): array
    {
        $items = [];
        self::collectContextItems($document, $policy, [], $items);

        return $items;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<int>  $path
     * @param  list<array<string, mixed>>  $ancestors
     * @return array{path: list<int>, rawBlock: array<string, mixed>, ancestors: list<array<string, mixed>>}|null
     */
    private static function searchBlockWithAncestors(array $node, string $blockId, array $path, array $ancestors): ?array
    {
        $content = $node['content'] ?? null;
        if (! is_array($content)) {
            return null;
        }

        $nextAncestors = [...$ancestors, self::lightweightNode($node)];
        foreach (array_values($content) as $index => $child) {
            if (! is_array($child)) {
                continue;
            }
            $childPath = [...$path, $index];
            $attrs = $child['attrs'] ?? null;
            if (is_array($attrs) && ($attrs['blockId'] ?? null) === $blockId) {
                return [
                    'path' => $childPath,
                    'rawBlock' => self::stringKeyed($child),
                    'ancestors' => $nextAncestors,
                ];
            }
            $nested = self::searchBlockWithAncestors($child, $blockId, $childPath, $nextAncestors);
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<array<string, mixed>>  $ancestors
     * @param  array<string, 'read_only'|'hidden'>  $modes
     */
    private static function collectProtectedModes(array $node, ContentProtectionPolicy $policy, array $ancestors, array &$modes): void
    {
        $content = $node['content'] ?? null;
        if (! is_array($content)) {
            return;
        }

        $nextAncestors = [...$ancestors, self::lightweightNode($node)];
        foreach ($content as $child) {
            if (! is_array($child)) {
                continue;
            }
            $typedChild = self::stringKeyed($child);
            $type = is_string($typedChild['type'] ?? null) ? $typedChild['type'] : '';
            $attrs = is_array($typedChild['attrs'] ?? null) ? $typedChild['attrs'] : [];
            $blockId = $attrs['blockId'] ?? null;
            if (is_string($blockId) && $blockId !== '' && in_array($type, ['paragraph', 'heading'], true)) {
                $mode = $policy->modeForPath([...$nextAncestors, $typedChild]);
                if ($mode !== 'editable') {
                    $modes[$blockId] = $mode;
                }
            } elseif ($type === 'heading' && ! $policy->canReadPath([...$nextAncestors, $typedChild])) {
                // An unaddressable hidden heading requires conservative path filtering too.
                $modes[''] = 'hidden';
            }
            self::collectProtectedModes($typedChild, $policy, $nextAncestors, $modes);
        }
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<array<string, mixed>>  $ancestors
     * @param  list<array<string, mixed>>  $items
     */
    private static function collectContextItems(array $node, ContentProtectionPolicy $policy, array $ancestors, array &$items): void
    {
        $content = $node['content'] ?? null;
        if (! is_array($content)) {
            return;
        }

        $nextAncestors = [...$ancestors, self::lightweightNode($node)];
        foreach ($content as $child) {
            if (! is_array($child)) {
                continue;
            }
            $typedChild = self::stringKeyed($child);
            $mode = $policy->modeForPath([...$nextAncestors, $typedChild]);
            if ($mode === 'hidden') {
                continue;
            }
            $type = is_string($typedChild['type'] ?? null) ? $typedChild['type'] : '';
            $attrs = is_array($typedChild['attrs'] ?? null) ? $typedChild['attrs'] : [];
            $blockId = $attrs['blockId'] ?? null;
            if (is_string($blockId) && $blockId !== '' && in_array($type, ['paragraph', 'heading'], true)) {
                $normalized = self::normalizeBlock($typedChild);
                $text = '';
                $inlineNodes = $normalized['content'] ?? null;
                if (is_array($inlineNodes)) {
                    foreach ($inlineNodes as $inline) {
                        if (is_array($inline) && is_string($inline['text'] ?? null)) {
                            $text .= $inline['text'];
                        }
                    }
                }
                $item = [
                    'block_id' => $blockId,
                    'type' => $type,
                    'text' => $text,
                ];
                if ($mode === 'read_only') {
                    $item['protection'] = 'read_only';
                }
                $items[] = $item;
            }
            self::collectContextItems($typedChild, $policy, $nextAncestors, $items);
        }
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, mixed>
     */
    private static function lightweightNode(array $node): array
    {
        $light = [];
        if (is_string($node['type'] ?? null)) {
            $light['type'] = $node['type'];
        }
        if (is_array($node['attrs'] ?? null)) {
            $light['attrs'] = $node['attrs'];
        }

        return $light;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $node): array
    {
        return array_filter($node, is_string(...), ARRAY_FILTER_USE_KEY);
    }
}
