<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Protocol;

use JsonException;
use stdClass;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/**
 * Normalizes model tool arguments at the LLM boundary, supporting `native` and `json-string`
 * projections for operations with nested selector/command unions (`office.read`, `office.prepare`).
 */
final class ModelToolArguments
{
    public const int MAX_BYTES = 65_536;

    public static function assertWithinByteLimit(int $bytes): void
    {
        if ($bytes > self::MAX_BYTES) {
            throw OfficeException::limitExceeded('Tool arguments exceed maximum byte size.');
        }
    }

    /**
     * @param  list<string>  $features
     */
    public static function decode(
        OfficeOperation $operation,
        string $mode,
        string $arguments,
        ?WireValidator $validator = null,
        array $features = [],
    ): string {
        self::assertWithinByteLimit(strlen($arguments));

        if (! mb_check_encoding($arguments, 'UTF-8')) {
            throw OfficeException::invalidInput('Tool arguments must be valid UTF-8.');
        }

        if ($mode !== 'json-string' || ! in_array($operation, [OfficeOperation::Read, OfficeOperation::Prepare], true)) {
            return $arguments;
        }

        try {
            $outer = json_decode($arguments, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw OfficeException::invalidInput('Tool arguments must be valid JSON.');
        }

        if (! $outer instanceof stdClass) {
            throw OfficeException::invalidInput('Tool arguments must be a JSON object.');
        }

        $outerVars = get_object_vars($outer);
        if (array_keys($outerVars) !== ['input_json'] || ! is_string($outerVars['input_json'])) {
            throw OfficeException::invalidInput('json-string tool arguments must contain only input_json string.');
        }

        $innerRaw = $outerVars['input_json'];
        if (! mb_check_encoding($innerRaw, 'UTF-8')) {
            throw OfficeException::invalidInput('input_json must be valid UTF-8.');
        }
        if (strlen($innerRaw) > self::MAX_BYTES) {
            throw OfficeException::limitExceeded('input_json exceeds maximum byte size.');
        }

        try {
            $inner = json_decode($innerRaw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw OfficeException::invalidInput('input_json must contain valid JSON.');
        }

        if (! $inner instanceof stdClass) {
            throw OfficeException::invalidInput('input_json must decode to a JSON object.');
        }

        if ($validator !== null) {
            $schema = $validator->operationInputSchema($operation, $features, toolAssignsCommandId: true);
            if (! $validator->isValidToolArguments($inner, $schema)) {
                throw OfficeException::invalidInput('Decoded input_json failed Office schema validation.');
            }
        }

        try {
            return json_encode($inner, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw OfficeException::invalidInput('Unable to encode normalized tool arguments.');
        }
    }
}
