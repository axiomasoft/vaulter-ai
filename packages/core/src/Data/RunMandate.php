<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/** Validated scope derived exclusively from the host grant. */
final readonly class RunMandate
{
    /**
     * @param  array<string, Marker>  $sources
     * @param  array<string, list<string>>  $targets
     */
    public function __construct(
        public RunDelegation $grant,
        public array $sources,
        public array $targets,
    ) {}

    /** @return list<string> */
    public function resources(): array
    {
        return array_map(strval(...), array_keys($this->sources + $this->targets));
    }

    /** @return list<string> */
    public function commands(?string $resourceId = null): array
    {
        if ($resourceId !== null) {
            return $this->targets[$resourceId] ?? [];
        }

        return array_values(array_unique(array_merge([], ...array_values($this->targets))));
    }

    public function permits(OfficeOperation $operation): bool
    {
        return $operation === OfficeOperation::Read || ($this->targets !== []
            && in_array($operation, [OfficeOperation::Describe, OfficeOperation::Prepare], true));
    }

    public function check(OfficeRequest $request): void
    {
        $id = $request->input->resource_id ?? null;
        if (! $this->permits($request->operation) || ! is_string($id) || ! in_array($id, $this->resources(), true)) {
            throw OfficeException::resourceUnavailable();
        }
        if ($request->operation !== OfficeOperation::Read
            && ! in_array($request->input->command ?? null, $this->commands($id), true)) {
            throw OfficeException::resourceUnavailable();
        }
        $args = $request->input->arguments ?? null;
        $citation = is_object($args) ? ($args->citation ?? null) : null;
        $citedId = is_object($citation) ? ($citation->resource_id ?? null) : null;
        if ($citation !== null && (! is_string($citedId) || ! isset($this->sources[$citedId]))) {
            throw OfficeException::resourceUnavailable();
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->grant, JSON_THROW_ON_ERROR));
    }
}
