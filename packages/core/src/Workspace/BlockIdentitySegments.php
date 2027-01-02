<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use JsonException;

/**
 * Shared parser for TipTap block identity JSON and proposal string-list preconditions.
 */
final class BlockIdentitySegments
{
    /** @return list<string> */
    public static function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return list<array{text: string, marks: list<array{type: string, attrs?: array<string, mixed>}>}>
     */
    public static function fromIdentity(mixed $identity): array
    {
        if (! is_string($identity) || $identity === '') {
            return [];
        }

        try {
            $node = json_decode($identity, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($node) || ! is_array($node['content'] ?? null)) {
            return [];
        }

        $segments = [];
        foreach ($node['content'] as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['type'] ?? null) === 'text' && is_string($child['text'] ?? null) && $child['text'] !== '') {
                $segments[] = [
                    'text' => $child['text'],
                    'marks' => self::parseMarks($child['marks'] ?? null),
                ];
            } else {
                $segments[] = [
                    'text' => "\u{FFFC}",
                    'marks' => [],
                ];
            }
        }

        return $segments;
    }

    /**
     * @return list<array{type: string, attrs?: array<string, mixed>}>
     */
    private static function parseMarks(mixed $rawMarks): array
    {
        $items = [];
        if (is_array($rawMarks)) {
            $items = $rawMarks;
        } elseif (is_string($rawMarks) && $rawMarks !== '') {
            foreach (explode("\n", $rawMarks) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $items[] = $decoded;
                    }
                } catch (JsonException) {
                    continue;
                }
            }
        }

        $marks = [];
        foreach ($items as $mark) {
            if (! is_array($mark) || ! is_string($mark['type'] ?? null) || $mark['type'] === '') {
                continue;
            }
            $entry = ['type' => $mark['type']];
            if (is_array($mark['attrs'] ?? null)) {
                $attrs = array_filter($mark['attrs'], is_string(...), ARRAY_FILTER_USE_KEY);
                if ($attrs !== []) {
                    $entry['attrs'] = $attrs;
                }
            }
            $marks[] = $entry;
        }

        return $marks;
    }
}
