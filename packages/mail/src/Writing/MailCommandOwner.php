<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Writing;

use Override;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Writing\HostExecutorCommandOwner;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;
use Vaulter\Ai\Mail\Read\MailReader;

/**
 * CommandOwner bridging human-approved Mail draft proposals to MailCommandExecutor.
 * Only supports draft creation/reply commands and never auto-sends outbound email.
 */
final readonly class MailCommandOwner extends HostExecutorCommandOwner
{
    public const string KEY = 'vaulter.mail@1';

    /** @var list<string> */
    private const array COMMANDS = [
        CreateMailDraft::COMMAND,
        DraftMailReply::COMMAND,
    ];

    public function __construct(
        ?MailCommandExecutor $executor = null,
        private ?MailReader $reader = null,
        private ?ResourceDirectory $directory = null,
    ) {
        parent::__construct(self::KEY, self::COMMANDS, $executor, MailCommandExecutor::class);
    }

    #[Override]
    protected function assertPreconditions(CommandScope $scope, PreparedPlan $plan): void
    {
        if (! $this->supports($plan->command)) {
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
    }
}
