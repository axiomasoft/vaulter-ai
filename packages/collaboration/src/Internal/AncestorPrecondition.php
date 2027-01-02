<?php

declare(strict_types=1);

namespace Vaulter\Ai\Collaboration\Internal;

use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;

/** Bind the hub's live block to the root-to-parent path checked at registration. */
final class AncestorPrecondition
{
    /**
     * @param  list<array<string, mixed>>  $ancestors
     * @return array{block_id: string, ancestor_version: int, ancestor_attributes: list<list<string>>, expected_ancestor_hash: string}
     */
    public static function forBlock(string $blockId, array $ancestors, ContentProtectionPolicy $policy): array
    {
        $rules = [...$policy->hiddenAttributes, ...$policy->readOnlyAttributes];
        $selectors = [];
        $path = [];
        foreach ($ancestors as $node) {
            $type = $node['type'] ?? null;
            if (! is_string($type) || $type === '') {
                throw OfficeException::preconditionFailed();
            }
            $names = [];
            foreach ($rules as $rule) {
                $types = $rule['node_types'] ?? [];
                if ($types === [] || in_array($type, $types, true)) {
                    $names[] = $rule['attribute'];
                }
            }
            $names = array_unique($names);
            sort($names, SORT_STRING);
            // Include absent keys in the selector so adding a protection flag changes the hash.
            $selectors[] = $names;
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
            $values = [];
            foreach ($names as $name) {
                if (array_key_exists($name, $attrs)) {
                    $values[] = [$name, RichTextBlockExtractor::sortRecursive($attrs[$name])];
                }
            }
            $path[] = [$type, $values];
        }

        $encoded = json_encode(
            $path,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        );

        return [
            'block_id' => $blockId,
            'ancestor_version' => 1,
            'ancestor_attributes' => $selectors,
            'expected_ancestor_hash' => hash('sha256', $encoded),
        ];
    }
}
