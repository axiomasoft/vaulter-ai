<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Vaulter\Ai\Core\Persistence\OfficeDatabase;

/**
 * Derives deterministic, prefix-isolated wakeup channel identifiers for chat sessions.
 */
final class WakeupChannel
{
    public static function forSession(OfficeDatabase $db, string $sessionId): string
    {
        return 'vaulter_ai_'.substr(hash('sha256', $db->table('ai_chat_sessions').':'.$sessionId), 0, 48);
    }
}
