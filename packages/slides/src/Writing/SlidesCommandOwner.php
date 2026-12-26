<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Writing;

use stdClass;
use Vaulter\Ai\Core\Contracts\CommandOwner;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Slides\Commands\AddSlide;
use Vaulter\Ai\Slides\Commands\ReplaceSlideText;
use Vaulter\Ai\Slides\Commands\UpdateSlideNotes;
use Vaulter\Ai\Slides\Contracts\SlidesCommandExecutor;

/**
 * CommandOwner bridging human-approved Slides proposals to the host SlidesCommandExecutor SPI.
 */
final readonly class SlidesCommandOwner implements CommandOwner
{
    public const string KEY = 'vaulter.slides@1';

    /** @var list<string> */
    private const array COMMANDS = [
        ReplaceSlideText::COMMAND,
        UpdateSlideNotes::COMMAND,
        AddSlide::COMMAND,
    ];

    public function __construct(
        private ?SlidesCommandExecutor $executor = null,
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
        if ($this->executor === null) {
            throw OfficeException::unsupportedContent('No SlidesCommandExecutor is configured.');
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
            throw OfficeException::unsupportedContent('No SlidesCommandExecutor is configured.');
        }

        return $this->executor->verify($context, $resourceId, $receiptId, $mode);
    }
}
