<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Data;

use DateTimeImmutable;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Enums\ErrorCode;

final readonly class TerminalSettlement
{
    public function __construct(
        public string $state,
        public ?string $receiptId,
        public ?Marker $marker,
        public ?ErrorCode $reason,
        public DateTimeImmutable $occurredAt,
    ) {}
}
