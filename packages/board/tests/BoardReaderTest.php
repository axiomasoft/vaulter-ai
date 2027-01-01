<?php

declare(strict_types=1);

use Vaulter\Ai\Board\Contracts\BoardSource;
use Vaulter\Ai\Board\Read\BoardReader;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Tests\Support\SourceScopeCases;

test('BoardReader requires matching source scope and a valid marker', function (array $scope, ?ErrorCode $error): void {
    $source = $this->createStub(BoardSource::class);
    $source->method('readOutline')->willReturn($scope + ['node_count' => 0, 'edge_count' => 0, 'frames' => []]);
    $source->method('readFrame')->willReturn($scope + ['frame_id' => 'f1', 'title' => 'Title', 'nodes' => [], 'edges' => []]);
    $reader = new BoardReader($source);

    SourceScopeCases::assertRead($reader, ['kind' => 'board_outline'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'board_frame', 'frame_id' => 'f1'], $error);
})->with(SourceScopeCases::cases());
