<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Mail\Contracts\MailSource;
use Vaulter\Ai\Mail\Read\MailReader;
use Vaulter\Ai\Tests\Support\SourceScopeCases;

test('MailReader requires matching source scope and a valid marker', function (array $scope, ?ErrorCode $error): void {
    $source = $this->createStub(MailSource::class);
    $source->method('readFolderList')->willReturn($scope + ['folders' => []]);
    $source->method('readThread')->willReturn($scope + ['thread_id' => 'th1', 'mail_subject' => 'Title', 'messages' => []]);
    $source->method('readMessage')->willReturn($scope + [
        'message_id' => 'm1',
        'thread_id' => 'th1',
        'mail_subject' => 'Title',
        'from' => 'from@example.test',
        'to' => ['to@example.test'],
        'sent_at' => '2026-12-20T10:00:00Z',
        'text_body' => 'Body',
    ]);
    $reader = new MailReader($source);

    SourceScopeCases::assertRead($reader, ['kind' => 'mail_folder_list'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'mail_thread', 'thread_id' => 'th1'], $error);
    SourceScopeCases::assertRead($reader, ['kind' => 'mail_message', 'message_id' => 'm1'], $error);
})->with(SourceScopeCases::cases());
