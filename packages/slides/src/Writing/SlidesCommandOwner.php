<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Writing;

use Vaulter\Ai\Core\Writing\HostExecutorCommandOwner;
use Vaulter\Ai\Slides\Commands\AddSlide;
use Vaulter\Ai\Slides\Commands\ReplaceSlideText;
use Vaulter\Ai\Slides\Commands\UpdateSlideNotes;
use Vaulter\Ai\Slides\Contracts\SlidesCommandExecutor;

/**
 * CommandOwner bridging human-approved Slides proposals to the host SlidesCommandExecutor SPI.
 */
final readonly class SlidesCommandOwner extends HostExecutorCommandOwner
{
    public const string KEY = 'vaulter.slides@1';

    /** @var list<string> */
    private const array COMMANDS = [
        ReplaceSlideText::COMMAND,
        UpdateSlideNotes::COMMAND,
        AddSlide::COMMAND,
    ];

    public function __construct(
        ?SlidesCommandExecutor $executor = null,
    ) {
        parent::__construct(self::KEY, self::COMMANDS, $executor, SlidesCommandExecutor::class);
    }
}
