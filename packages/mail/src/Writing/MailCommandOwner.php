<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Writing;

use stdClass;
use Vaulter\Ai\Core\Contracts\CommandOwner;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;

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
