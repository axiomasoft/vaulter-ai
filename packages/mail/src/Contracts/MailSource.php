<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized Mail reads and search citations.
 */
interface MailSource
{
    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     generation?: int,
     *     position?: int,
     *     truncated?: bool,
     *     next_cursor?: ?string,
     *     folders: list<array{folder_id: string, name: string, unread_count: int, message_count: int}>
     * }|null
     */
    public function readFolderList(
        CallContext $context,
        ResourceEntry $resource,
        ?int $limit,
        ?string $cursor,
    ): ?array;

    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     thread_id: string,
     *     mail_subject: string,
     *     generation?: int,
     *     position?: int,
     *     truncated?: bool,
     *     next_cursor?: ?string,
     *     messages: list<array{message_id: string, from: string, sent_at: string, snippet: string}>
     * }|null
     */
    public function readThread(
        CallContext $context,
        ResourceEntry $resource,
        string $threadId,
        ?int $limit,
        ?string $cursor,
    ): ?array;

    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     message_id: string,
     *     thread_id: string,
     *     mail_subject: string,
     *     from: string,
     *     to: list<string>,
     *     cc?: list<string>,
     *     sent_at: string,
     *     text_body: string,
     *     generation?: int,
     *     position?: int,
     *     attachments?: list<array{attachment_id: string, filename: string, mime_type: string, size_bytes: int}>
     * }|null
     */
    public function readMessage(
        CallContext $context,
        ResourceEntry $resource,
        string $messageId,
    ): ?array;

    /**
     * @return list<mixed>
     */
    public function searchCitations(
        CallContext $context,
        ResourceEntry $resource,
        string $query,
    ): array;
}
