<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Read;

use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Read\HostSearchCitations;
use Vaulter\Ai\Mail\Contracts\MailSource;

/**
 * Supplies normalized `mail_message` search match citations for authorized mailboxes.
 */
final readonly class MailCitations extends HostSearchCitations
{
    public function __construct(?MailSource $source = null)
    {
        parent::__construct(
            search: $source instanceof MailSource ? $source->searchCitations(...) : null,
            resourceType: ResourceType::Mail,
            kind: 'mail_message',
            idField: 'message_id',
            optionalField: 'thread_id',
        );
    }
}
