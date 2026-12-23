<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Writing;

use stdClass;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/**
 * Immutable trusted selection boundaries bound to a read token and document version.
 * Model-supplied arguments may never override or widen these boundaries.
 */
final readonly class SelectionScope
{
    /** @var list<string> */
    private const array FORBIDDEN_ARGUMENT_KEYS = [
        'from',
        'to',
        'start',
        'end',
        'start_utf16',
        'end_utf16',
        'length_utf16',
        'selection',
        'scope',
        'range',
    ];

    /**
     * @param  list<string>  $allowedActions
     */
    public function __construct(
        public string $blockId,
        public int $startUtf16,
        public int $endUtf16,
        public int $generation,
        public int $position,
        public string $schemaRevision,
        public string $projection = 'block_utf16',
        public array $allowedActions = ['replace_exact'],
    ) {
        if ($this->blockId === '' || $this->schemaRevision === '' || $this->projection === '') {
            throw OfficeException::preconditionFailed('Selection scope requires block, schema revision, and projection.');
        }
        if ($this->startUtf16 < 0 || $this->endUtf16 < $this->startUtf16) {
            throw OfficeException::preconditionFailed('Invalid selection scope range.');
        }
        if ($this->generation < 0 || $this->position < 0) {
            throw OfficeException::preconditionFailed('Invalid selection scope version.');
        }
    }

    public static function fromReadToken(ReadTokenRecord $token, int $startUtf16, int $endUtf16): self
    {
        $blockId = $token->dependencies['block_id'] ?? null;
        if (! is_string($blockId) || $blockId === '') {
            throw OfficeException::preconditionFailed('Read token is missing target block_id.');
        }

        return new self(
            blockId: $blockId,
            startUtf16: $startUtf16,
            endUtf16: $endUtf16,
            generation: $token->marker->generation,
            position: $token->marker->position,
            schemaRevision: $token->schemaRevision,
        );
    }

    public function contains(int $startUtf16, int $lengthUtf16): bool
    {
        if ($lengthUtf16 < 0 || $startUtf16 < $this->startUtf16) {
            return false;
        }

        return ($startUtf16 + $lengthUtf16) <= $this->endUtf16;
    }

    public function assertContains(int $startUtf16, int $lengthUtf16): void
    {
        if (! $this->contains($startUtf16, $lengthUtf16)) {
            throw OfficeException::preconditionFailed('Target range is outside the trusted selection scope.');
        }
    }

    public function allowsAction(string $action): bool
    {
        return in_array($action, $this->allowedActions, true);
    }

    public function assertMatchesContext(int $generation, string $schemaRevision, string $blockId): void
    {
        if ($this->blockId !== $blockId) {
            throw OfficeException::preconditionFailed('Target block does not match selection scope.');
        }
        if ($this->generation !== $generation) {
            throw OfficeException::generationChanged();
        }
        if ($this->schemaRevision !== $schemaRevision) {
            throw OfficeException::schemaChanged();
        }
    }

    public static function assertNoArgumentOverride(stdClass $arguments): void
    {
        foreach (self::FORBIDDEN_ARGUMENT_KEYS as $key) {
            if (property_exists($arguments, $key)) {
                throw OfficeException::invalidInput("Argument '{$key}' is not allowed; selection boundaries come from the trusted read context.");
            }
        }
    }

    /**
     * @return array{block_id: string, start_utf16: int, end_utf16: int, generation: int, position: int, schema_revision: string, projection: string, allowed_actions: list<string>}
     */
    public function toArray(): array
    {
        return [
            'block_id' => $this->blockId,
            'start_utf16' => $this->startUtf16,
            'end_utf16' => $this->endUtf16,
            'generation' => $this->generation,
            'position' => $this->position,
            'schema_revision' => $this->schemaRevision,
            'projection' => $this->projection,
            'allowed_actions' => $this->allowedActions,
        ];
    }
}
