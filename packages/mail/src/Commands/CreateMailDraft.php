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
use Vaulter\Ai\Mail\Writing\MailCommandOwner;

/**
 * Human-gated command preparing an unsent email draft (`mail.create_draft@1`).
 * Never auto-sends outbound email and enforces strict RFC header-injection guards.
 */
final readonly class CreateMailDraft implements OfficeCommand
{
    public const string COMMAND = 'mail.create_draft@1';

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
            name: 'mail.create_draft',
            version: 1,
            resourceType: ResourceType::Mail,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['to', 'subject', 'body'],
                'properties' => (object) [
                    'to' => (object) [
                        'type' => 'array',
                        'items' => (object) ['type' => 'string', 'minLength' => 3, 'maxLength' => 320],
                        'minItems' => 1,
                        'maxItems' => 50,
                        'uniqueItems' => true,
                    ],
                    'cc' => (object) [
                        'type' => 'array',
                        'items' => (object) ['type' => 'string', 'minLength' => 3, 'maxLength' => 320],
                        'maxItems' => 50,
                        'uniqueItems' => true,
                    ],
                    'subject' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 998],
                    'body' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 65536],
                    'folder_id' => (object) ['type' => 'string', 'minLength' => 1],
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
            throw OfficeException::unsupportedContent('mail.create_draft@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['to', 'cc', 'subject', 'body', 'folder_id']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for mail.create_draft@1.');
        }

        $to = self::parseAddresses($arguments->to ?? null, requireNonEmpty: true);
        $cc = property_exists($arguments, 'cc') ? self::parseAddresses($arguments->cc, requireNonEmpty: false) : [];
        $subject = self::parseHeaderString($arguments->subject ?? null, 998);
        $body = $arguments->body ?? null;
        $folderId = property_exists($arguments, 'folder_id') ? $arguments->folder_id : null;

        if (! is_string($body) || $body === '' || strlen($body) > 65536 || ! mb_check_encoding($body, 'UTF-8')
            || ($folderId !== null && (! is_string($folderId) || $folderId === '' || strlen($folderId) > 255))) {
            throw OfficeException::invalidInput('Invalid arguments for mail.create_draft@1.');
        }

        if (! $token->completeScope
            || ! in_array($token->selectorKind, ['mail_folder_list', 'mail_thread', 'mail_message'], true)) {
            throw OfficeException::preconditionFailed('Read mailbox context before preparing mail.create_draft@1.');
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
            summary: "Create email draft “{$subject}” (unsent)",
            targets: [$folderId ?? 'mail:drafts'],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'to' => $to,
                'cc' => $cc,
                'subject' => $subject,
                'body' => $body,
                'folder_id' => $folderId,
                'send' => false,
            ],
        );
    }

    /**
     * @return list<string>
     */
    public static function parseAddresses(mixed $raw, bool $requireNonEmpty): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 50) {
            throw OfficeException::invalidInput('Recipient list must be a list of up to 50 email addresses.');
        }
        if ($requireNonEmpty && $raw === []) {
            throw OfficeException::invalidInput('At least one recipient email address is required.');
        }

        $seen = [];
        $addresses = [];
        foreach ($raw as $item) {
            if (! is_string($item) || strlen($item) < 3 || strlen($item) > 320
                || preg_match('/[\r\n\x00-\x1F\x7F]/', $item) === 1
                || filter_var($item, FILTER_VALIDATE_EMAIL) === false) {
                throw OfficeException::invalidInput('Invalid email address in recipient list.');
            }
            $key = strtolower($item);
            if (isset($seen[$key])) {
                throw OfficeException::invalidInput('Duplicate email address in recipient list.');
            }
            $seen[$key] = true;
            $addresses[] = $item;
        }

        return $addresses;
    }

    public static function parseHeaderString(mixed $raw, int $maxBytes): string
    {
        if (! is_string($raw) || $raw === '' || strlen($raw) > $maxBytes
            || ! mb_check_encoding($raw, 'UTF-8')
            || preg_match('/[\r\n\x00-\x1F\x7F]/', $raw) === 1) {
            throw OfficeException::invalidInput('Mail header value must be valid single-line UTF-8.');
        }

        return $raw;
    }
}
