<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Writing;

use stdClass;
use Vaulter\Ai\Core\Contracts\CommandOwner;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;
use Vaulter\Ai\Mail\Read\MailReader;

/**
 * CommandOwner bridging human-approved Mail draft proposals to MailCommandExecutor.
 * Only supports draft creation/reply commands and never auto-sends outbound email.
 */
final readonly class MailCommandOwner implements CommandOwner
{
    public const string KEY = 'vaulter.mail@1';

    /** @var list<string> */
    private const array COMMANDS = [
        CreateMailDraft::COMMAND,
        DraftMailReply::COMMAND,
    ];

    public function __construct(
        private ?MailCommandExecutor $executor = null,
        private ?MailReader $reader = null,
        private ?ResourceDirectory $directory = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return $this->executor !== null && in_array($command, self::COMMANDS, true);
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        if ($this->executor === null || ! in_array($plan->command, self::COMMANDS, true)) {
            throw OfficeException::unsupportedContent('No MailCommandExecutor is configured for this draft command.');
        }

        if ($plan->command === DraftMailReply::COMMAND) {
            $pre = $plan->preconditions;
            if (! is_string($pre['message_id'] ?? null) || ! is_string($pre['thread_id'] ?? null)
                || ! is_array($pre['resolved_to'] ?? null) || $pre['resolved_to'] === [] || ! is_array($pre['resolved_cc'] ?? null)) {
                throw OfficeException::preconditionFailed('Prepare the reply again with explicit recipients.');
            }
            $resource = $this->directory?->findAccessible($scope->context, $scope->resourceId, 'edit')
                ?? throw OfficeException::resourceUnavailable();
            $headers = $this->reader?->replyHeaders($scope->context, $resource, $pre['message_id'], $pre['thread_id'], $plan->base);
            if ($headers === null || $headers !== ($pre['source_recipients'] ?? null)) {
                throw OfficeException::preconditionFailed('Mail recipients changed after preparation.');
            }
        }

        return $this->executor->commit($scope, $plan);
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        if ($this->executor === null) {
            throw OfficeException::operationUnknown();
        }

        return $this->executor->status($scope);
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        if ($this->executor === null) {
            throw OfficeException::unsupportedContent('No MailCommandExecutor is configured.');
        }

        return $this->executor->verify($context, $resourceId, $receiptId, $mode);
    }
}
