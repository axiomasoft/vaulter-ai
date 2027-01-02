<?php

declare(strict_types=1);

use Vaulter\Ai\Collaboration\Internal\AncestorPrecondition;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;

test('the journal binds only applicable protection attributes including currently absent flags', function (): void {
    $policy = new ContentProtectionPolicy(
        hiddenAttributes: [
            ['attribute' => 'locked', 'node_types' => ['blockquote']],
            ['attribute' => 'level', 'node_types' => ['heading']],
        ],
        readOnlyAttributes: [
            ['attribute' => 'access', 'node_types' => ['blockquote'], 'values' => ['private']],
            ['attribute' => 'locked', 'node_types' => ['blockquote']],
        ],
    );
    $path = [['type' => 'doc'], ['type' => 'blockquote', 'attrs' => ['access' => 'team/α', 'color' => 'blue']]];
    $condition = AncestorPrecondition::forBlock('terms', $path, $policy);
    expect($condition)->toBe([
        'block_id' => 'terms',
        'ancestor_version' => 1,
        'ancestor_attributes' => [[], ['access', 'locked']],
        'expected_ancestor_hash' => hash('sha256', '[["doc",[]],["blockquote",[["access","team/α"]]]]'),
    ]);

    $path[1]['attrs']['color'] = 'red';
    expect(AncestorPrecondition::forBlock('terms', $path, $policy))->toBe($condition);
    $path[1]['attrs']['locked'] = true;
    expect(AncestorPrecondition::forBlock('terms', $path, $policy)['expected_ancestor_hash'])
        ->not->toBe($condition['expected_ancestor_hash']);
});
