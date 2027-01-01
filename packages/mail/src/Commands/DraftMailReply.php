<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Mail\Read\MailReader;
use Vaulter\Ai\Mail\Writing\MailCommandOwner;

/**
 * Human-gated command preparing an unsent email reply draft (`mail.draft_reply@1`).
 * Never auto-sends outbound email.
 */
final readonly class DraftMailReply implements OfficeCommand
{
    public const string COMMAND = 'mail.draft_reply@1';

    public function __construct(
        private OfficeRegistry $registry,
        private HostPolicy $policy,
        private Clock $clock,
        private ConfigRepository $config,
    ) {}

    public function descriptor(): CommandDescriptor
    {
        return new CommandDescriptor(
            command: self::COMMAND,
            name: 'mail.draft_reply',
            version: 1,
            resourceType: ResourceType::Mail,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['message_id', 'body'],
                'properties' => (object) [
                    'message_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'body' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 65536],
                    'reply_all' => (object) ['type' => 'boolean'],
                    'subject' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 998],
                ],
                'additionalProperties' => false,
            ],
            verification: 'mail_draft_persisted',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        if ($this->policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent('mail.draft_reply@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['message_id', 'body', 'reply_all', 'subject']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for mail.draft_reply@1.');
        }

        $messageId = $arguments->message_id ?? null;
        $body = $arguments->body ?? null;
        $replyAll = property_exists($arguments, 'reply_all') ? $arguments->reply_all : false;
        $subject = property_exists($arguments, 'subject') && $arguments->subject !== null
            ? CreateMailDraft::parseHeaderString($arguments->subject, 998)
            : null;

        if (! is_string($messageId) || $messageId === '' || strlen($messageId) > 255
            || ! is_string($body) || $body === '' || strlen($body) > 65536 || ! mb_check_encoding($body, 'UTF-8')
            || ! is_bool($replyAll)) {
            throw OfficeException::invalidInput('Invalid arguments for mail.draft_reply@1.');
        }

        $matchesMessage = $token->selectorKind === 'mail_message'
            && ($token->dependencies['message_id'] ?? null) === $messageId;
        $matchesThread = $token->selectorKind === 'mail_thread'
            && is_array($token->dependencies['message_ids'] ?? null)
            && in_array($messageId, $token->dependencies['message_ids'], true);
        $threadId = $token->dependencies['thread_id'] ?? null;
        if (! $token->completeScope || (! $matchesMessage && ! $matchesThread) || ! is_string($threadId)) {
            throw OfficeException::preconditionFailed('Read the target mail_message or containing mail_thread first.');
        }

        $reader = $this->registry->reader(ResourceType::Mail);
        if (! $reader instanceof MailReader) {
            throw OfficeException::unsupportedContent();
        }
        $headers = $reader->replyHeaders($context, $resource, $messageId, $threadId, $token->marker);
        if ($matchesMessage && ($headers['from'] !== ($token->dependencies['from'] ?? null)
            || $headers['to'] !== ($token->dependencies['to'] ?? null)
            || $headers['cc'] !== ($token->dependencies['cc'] ?? null))) {
            throw OfficeException::preconditionFailed('Mail recipients changed since the read.');
        }

        $to = [$headers['from']];
        $cc = [];
        if ($replyAll) {
            $to = array_merge($to, array_udiff($headers['to'], $to, strcasecmp(...)));
            $cc = array_values(array_udiff($headers['cc'], $to, strcasecmp(...)));
        }

        $writeMode = $resource->writeMode ?? 'snapshot';
        $owner = $this->registry->ownerFor(self::COMMAND, $writeMode)
            ?? $this->registry->owner(MailCommandOwner::KEY)
            ?? throw OfficeException::unsupportedContent();

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: self::COMMAND,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: ApprovalMode::Human,
            summary: $replyAll
                ? "Create reply-all draft to message {$messageId} (unsent)"
                : "Create reply draft to message {$messageId} (unsent)",
            targets: [$messageId],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'message_id' => $messageId,
                'thread_id' => $threadId,
                'reply_all' => $replyAll,
                'source_recipients' => $headers,
                'resolved_to' => CreateMailDraft::parseAddresses($to, requireNonEmpty: true),
                'resolved_cc' => CreateMailDraft::parseAddresses($cc, requireNonEmpty: false),
                'subject' => $subject,
                'body' => $body,
                'send' => false,
            ],
        );
    }
}
