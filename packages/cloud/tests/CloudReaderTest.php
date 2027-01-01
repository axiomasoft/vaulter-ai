<?php

declare(strict_types=1);

use Vaulter\Ai\Cloud\Contracts\CloudSource;
use Vaulter\Ai\Cloud\Read\CloudReader;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Tests\Support\SourceScopeCases;

test('CloudReader requires matching source scope and a valid marker', function (array $scope, ?ErrorCode $error): void {
    $source = $this->createStub(CloudSource::class);
    $source->method('readFolderTree')->willReturn($scope + ['root_folder_id' => 'root', 'nodes' => []]);
    $source->method('readNodeMeta')->willReturn($scope + ['node_id' => 'n1', 'name' => 'Test', 'node_kind' => 'file']);
    $reader = new CloudReader($source);

    SourceScopeCases::assertRead($reader, ['kind' => 'cloud_folder_tree'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'cloud_node_meta', 'node_id' => 'n1'], $error);
})->with(SourceScopeCases::cases());
