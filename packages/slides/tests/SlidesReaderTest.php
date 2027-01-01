<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Slides\Contracts\SlidesSource;
use Vaulter\Ai\Slides\Read\SlidesReader;
use Vaulter\Ai\Tests\Support\SourceScopeCases;

test('SlidesReader requires matching source scope and a valid marker', function (array $scope, ?ErrorCode $error): void {
    $source = $this->createStub(SlidesSource::class);
    $source->method('readOutline')->willReturn($scope + ['slides' => []]);
    $source->method('readSlide')->willReturn($scope + ['slide_id' => 's1', 'index' => 0, 'title' => 'Title', 'shapes' => []]);
    $source->method('readNotes')->willReturn($scope + ['slide_id' => 's1', 'notes' => 'Notes']);
    $reader = new SlidesReader($source);

    SourceScopeCases::assertRead($reader, ['kind' => 'slides_outline'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'slide_detail', 'slide_id' => 's1'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'slide_notes', 'slide_id' => 's1'], $error);
})->with(SourceScopeCases::cases());
