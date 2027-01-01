<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Read;

use stdClass;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Read\SourceScope;
use Vaulter\Ai\Mail\Contracts\MailSource;

/**
 * Authorized ResourceReader for Vaulter mailboxes supporting mail_folder_list, mail_thread, and mail_message.
 */
final readonly class MailReader implements ListsReadSelectors, ResourceReader
{
    public function __construct(
        private ?MailSource $source = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Mail;
    }

    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->source !== null ? ['mail_folder_list', 'mail_thread', 'mail_message'] : [];
    }

    /**
     * A thread read only identifies its messages. Bind the reply to the selected
     * message's headers in the same mailbox snapshot, including an optional Cc.
     *
     * @return array{from: string, to: list<string>, cc: list<string>}
     */
    public function replyHeaders(CallContext $context, ResourceEntry $resource, string $messageId, string $threadId, Marker $base): array
    {
        $message = $this->source?->readMessage($context, $resource, $messageId);
        if ($message === null || $message['message_id'] !== $messageId) {
            throw OfficeException::resourceUnavailable();
        }
        if (! SourceScope::assert($message, $context, $resource)->equals($base) || $message['thread_id'] !== $threadId) {
            throw OfficeException::preconditionFailed('The reply target changed since the read.');
        }

        return [
            'from' => $message['from'],
            'to' => $message['to'],
            'cc' => $message['cc'] ?? [],
        ];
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
            throw OfficeException::invalidInput('MailReader requires a string selector.kind.');
        }

        if ($this->source === null) {
            throw OfficeException::unsupportedContent('No MailSource is configured.');
        }

        return match ($kind) {
            'mail_folder_list' => $this->readFolderList($context, $resource, $selector, $limit, $cursor),
            'mail_thread' => $this->readThread($context, $resource, $selector, $limit, $cursor),
            'mail_message' => $this->readMessage($context, $resource, $selector, $cursor),
            default => throw OfficeException::invalidInput('MailReader only accepts mail_folder_list, mail_thread, or mail_message selectors.'),
        };
    }

    private function readFolderList(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
    ): ReadPage {
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in mail_folder_list selector.');
        }

        $resolved = $this->source?->readFolderList($context, $resource, $limit, $cursor);
        if ($resolved === null) {
            throw OfficeException::resourceUnavailable();
        }
        $marker = SourceScope::assert($resolved, $context, $resource);

        $folders = [];
        foreach ($resolved['folders'] as $folder) {
            $folders[] = (object) [
                'folder_id' => $folder['folder_id'],
                'name' => $folder['name'],
                'unread_count' => $folder['unread_count'],
                'message_count' => $folder['message_count'],
            ];
        }

        $truncated = $resolved['truncated'] ?? false;
        $nextCursor = $truncated && is_string($resolved['next_cursor'] ?? null) && $resolved['next_cursor'] !== ''
            ? $resolved['next_cursor']
            : null;

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'mail_folder_list',
                'folders' => $folders,
            ],
            truncated: $truncated,
            nextCursor: $nextCursor,
            selectorKind: 'mail_folder_list',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated,
            selectorDependencies: [],
        );
    }

    private function readThread(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
    ): ReadPage {
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'thread_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in mail_thread selector.');
        }

        $threadId = $selector->thread_id ?? null;
        if (! is_string($threadId) || $threadId === '' || strlen($threadId) > 255) {
            throw OfficeException::invalidInput('mail_thread.thread_id must be a non-empty string.');
        }

        $resolved = $this->source?->readThread($context, $resource, $threadId, $limit, $cursor);
        if ($resolved === null || $resolved['thread_id'] !== $threadId) {
            throw OfficeException::resourceUnavailable();
        }
        $marker = SourceScope::assert($resolved, $context, $resource);

        $messages = [];
        $messageIds = [];
        foreach ($resolved['messages'] as $msg) {
            $messages[] = (object) [
                'message_id' => $msg['message_id'],
                'from' => $msg['from'],
                'sent_at' => $msg['sent_at'],
                'snippet' => $msg['snippet'],
            ];
            $messageIds[] = $msg['message_id'];
        }

        $truncated = $resolved['truncated'] ?? false;
        $nextCursor = $truncated && is_string($resolved['next_cursor'] ?? null) && $resolved['next_cursor'] !== ''
            ? $resolved['next_cursor']
            : null;

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'mail_thread',
                'thread_id' => $threadId,
                'subject' => $resolved['mail_subject'],
                'messages' => $messages,
            ],
            truncated: $truncated,
            nextCursor: $nextCursor,
            selectorKind: 'mail_thread',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated,
            selectorDependencies: [
                'thread_id' => $threadId,
                'message_ids' => $messageIds,
            ],
        );
    }

    private function readMessage(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?string $cursor,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('mail_message does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'message_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in mail_message selector.');
        }

        $messageId = $selector->message_id ?? null;
        if (! is_string($messageId) || $messageId === '' || strlen($messageId) > 255) {
            throw OfficeException::invalidInput('mail_message.message_id must be a non-empty string.');
        }

        $resolved = $this->source?->readMessage($context, $resource, $messageId);
        if ($resolved === null || $resolved['message_id'] !== $messageId) {
            throw OfficeException::resourceUnavailable();
        }
        $marker = SourceScope::assert($resolved, $context, $resource);

        $data = [
            'kind' => 'mail_message',
            'message_id' => $messageId,
            'thread_id' => $resolved['thread_id'],
            'subject' => $resolved['mail_subject'],
            'from' => $resolved['from'],
            'to' => $resolved['to'],
            'sent_at' => $resolved['sent_at'],
            'text_body' => $resolved['text_body'],
        ];
        if (isset($resolved['cc'])) {
            $data['cc'] = $resolved['cc'];
        }
        if (isset($resolved['attachments'])) {
            $attachments = [];
            foreach ($resolved['attachments'] as $att) {
                $attachments[] = (object) [
                    'attachment_id' => $att['attachment_id'],
                    'filename' => $att['filename'],
                    'mime_type' => $att['mime_type'],
                    'size_bytes' => $att['size_bytes'],
                ];
            }
            $data['attachments'] = $attachments;
        }

        return new ReadPage(
            marker: $marker,
            data: (object) $data,
            truncated: false,
            nextCursor: null,
            selectorKind: 'mail_message',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'message_id' => $messageId,
                'thread_id' => $resolved['thread_id'],
                'mail_subject' => $resolved['mail_subject'],
                'from' => $resolved['from'],
                'to' => $resolved['to'],
                'cc' => $resolved['cc'] ?? [],
            ],
        );
    }
}
