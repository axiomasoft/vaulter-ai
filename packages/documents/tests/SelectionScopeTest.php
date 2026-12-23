<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Documents\Writing\SelectionScope;

it('checks UTF-16 range containment strictly within trusted bounds', function (): void {
    $scope = new SelectionScope(
        blockId: 'blk_42',
        startUtf16: 10,
        endUtf16: 25,
        generation: 3,
        position: 12,
        schemaRevision: '2',
    );

    expect($scope->contains(10, 15))->toBeTrue()
        ->and($scope->contains(12, 5))->toBeTrue()
        ->and($scope->contains(10, 0))->toBeTrue()
        ->and($scope->contains(9, 1))->toBeFalse()
        ->and($scope->contains(20, 6))->toBeFalse()
        ->and($scope->contains(12, -1))->toBeFalse();

    $scope->assertContains(12, 5);
    expect(fn () => $scope->assertContains(20, 6))
        ->toThrow(OfficeException::class);
});

it('rejects model-supplied arguments attempting to override selection boundaries', function (string $key): void {
    $args = (object) [
        'block_id' => 'blk_42',
        'expected' => 'июнь',
        'replacement' => 'июль',
        $key => 0,
    ];

    try {
        SelectionScope::assertNoArgumentOverride($args);
        $this->fail("Expected OfficeException for forbidden key '{$key}'.");
    } catch (OfficeException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidInput);
    }
})->with(['from', 'to', 'start', 'end', 'start_utf16', 'end_utf16', 'length_utf16', 'selection', 'scope', 'range']);

it('verifies block, generation, and schema revision against trusted scope', function (): void {
    $scope = new SelectionScope(
        blockId: 'blk_42',
        startUtf16: 0,
        endUtf16: 10,
        generation: 5,
        position: 2,
        schemaRevision: '2',
    );

    $scope->assertMatchesContext(5, '2', 'blk_42');

    expect(fn () => $scope->assertMatchesContext(6, '2', 'blk_42'))
        ->toThrow(OfficeException::class)
        ->and(fn () => $scope->assertMatchesContext(5, '3', 'blk_42'))
        ->toThrow(OfficeException::class)
        ->and(fn () => $scope->assertMatchesContext(5, '2', 'blk_99'))
        ->toThrow(OfficeException::class);
});

it('checks allowed actions and rejects invalid scope geometry', function (): void {
    $scope = new SelectionScope(
        blockId: 'blk_1',
        startUtf16: 5,
        endUtf16: 10,
        generation: 1,
        position: 0,
        schemaRevision: '2',
        allowedActions: ['replace_exact'],
    );

    expect($scope->allowsAction('replace_exact'))->toBeTrue()
        ->and($scope->allowsAction('delete_block'))->toBeFalse()
        ->and($scope->toArray())->toMatchArray([
            'block_id' => 'blk_1',
            'start_utf16' => 5,
            'end_utf16' => 10,
            'generation' => 1,
            'position' => 0,
            'schema_revision' => '2',
            'projection' => 'block_utf16',
            'allowed_actions' => ['replace_exact'],
        ]);

    expect(fn () => new SelectionScope('blk_1', 10, 5, 1, 0, '2'))
        ->toThrow(OfficeException::class);
});
