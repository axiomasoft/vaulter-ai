<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;

/**
 * Derives deterministic, prefix-isolated wakeup channel identifiers for chat sessions.
 */
final class WakeupChannel
{
    private const string PREFIX = 'vaulter_ai_';

    public const string PATTERN = self::PREFIX.'{digest}';

    public function __construct(
        private readonly Request $request,
        private readonly CallContextResolver $resolver,
        private readonly OfficeDatabase $db,
        private readonly ChatWorkspace $chat,
    ) {}

    public function join(?Authenticatable $user, string $digest): bool
    {
        $sessionId = $this->request->input('session_id');
        if ($user === null || $user !== $this->request->user() || ! is_string($sessionId)
            || ! hash_equals(self::forSession($this->db, $sessionId), self::PREFIX.$digest)) {
            return false;
        }

        $context = $this->resolver->resolve($this->request);

        return $context !== null && $this->chat->canSubscribeToWakeups($context, $sessionId);
    }

    public static function forSession(OfficeDatabase $db, string $sessionId): string
    {
        return self::PREFIX.substr(hash('sha256', $db->table('ai_chat_sessions').':'.$sessionId), 0, 48);
    }
}
