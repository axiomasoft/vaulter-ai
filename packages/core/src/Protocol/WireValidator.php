<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Protocol;

use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Validates Office SDK v1 wire envelopes against contracts/office-v1.schema.json (Draft 2020-12)
 * plus additive adapter patches from SchemaPatchRegistry, and enforces HTTP transport boundaries.
 */
final class WireValidator
{
    /**
     * The largest operation body read. Requests are small by design (reads and results travel in the
     * response); the bound keeps a client from making the server decode megabytes of JSON.
     */
    public const int MAX_HTTP_BODY_BYTES = 1_048_576;

    private readonly SchemaPatchRegistry $patches;

    private readonly bool $sheetRange;

    private readonly bool $sheetAddition;

    /** @var list<string> */
    private readonly array $features;

    private readonly stdClass $schema;

    private readonly Validator $validator;

    private ?self $withSheetRangeCache = null;

    private ?self $withSheetAdditionCache = null;

    /** @var array<string, self> */
    private array $featureCache = [];

    /** @param list<string> $features */
    public function __construct(
        private readonly ?string $schemaPath = null,
        bool $sheetRange = false,
        bool $sheetAddition = false,
        array $features = [],
        ?SchemaPatchRegistry $patches = null,
    ) {
        $this->patches = $patches ?? SchemaPatchRegistry::withBuiltIns();
        $normalized = $this->normalizeFeatures($sheetRange, $sheetAddition, $features);
        $this->features = $normalized;
        $this->sheetRange = in_array('sheet_range', $normalized, true);
        $this->sheetAddition = in_array('sheet_addition', $normalized, true);

        $path = $this->schemaPath ?? dirname(__DIR__, 2).'/resources/contracts/office-v1.schema.json';
        $decoded = self::readJson($path);
        if (! $decoded instanceof stdClass) {
            throw new RuntimeException("Office schema root at [{$path}] must be a JSON object.");
        }

        $appliedPatches = [];
        $hasSearchCitations = false;
        foreach ($normalized as $feature) {
            $patch = $this->patches->patch($feature);
            if ($patch === null || isset($appliedPatches[$patch->path])) {
                continue;
            }
            $appliedPatches[$patch->path] = true;
            self::applyAdditions($decoded, $patch->path);
            if ($patch->feature === 'search_citations') {
                $hasSearchCitations = true;
            }
        }

        if ($hasSearchCitations) {
            foreach ($this->patches->searchCitationPatchPaths() as $citationPatchPath) {
                if (! isset($appliedPatches[$citationPatchPath])) {
                    $appliedPatches[$citationPatchPath] = true;
                    self::applyAdditions($decoded, $citationPatchPath);
                }
            }
        }

        $this->schema = $decoded;
        $this->validator = new Validator;
    }

    public function schema(): stdClass
    {
        return $this->schema;
    }

    public function patchRegistry(): SchemaPatchRegistry
    {
        return $this->patches;
    }

    public function forResourceType(ResourceType $resourceType): self
    {
        $feature = $this->patches->featureForResourceType($resourceType->value);

        return $feature !== null ? $this->withFeatures([$feature]) : $this;
    }

    /**
     * Build isolated v1 schemas for discovery. Enabling patches alone would leave
     * unrelated baseline selectors and commands in the resulting alternatives.
     *
     * @param  list<string>  $selectors
     * @param  list<string>  $commands
     */
    public function forDiscovery(array $selectors, array $commands, bool $searchCitations = false): self
    {
        $selectors = array_values(array_unique($selectors));
        $commands = array_values(array_unique($commands));
        $features = [...$selectors, ...$commands];
        if ($searchCitations) {
            $features[] = 'search_citations';
        }
        $copy = new self($this->schemaPath, features: $features, patches: $this->patches);
        $defs = $copy->schema->{'$defs'} ?? null;
        if (! $defs instanceof stdClass) {
            throw new RuntimeException('Office schema definitions are missing.');
        }
        foreach (['selector', 'readData', 'prepareInput', 'describeResult'] as $name) {
            $definition = $defs->{$name} ?? null;
            $branches = $definition instanceof stdClass ? ($definition->oneOf ?? null) : null;
            if (! is_array($branches)) {
                throw new RuntimeException("Office discovery alternatives are missing for {$name}.");
            }
            $read = $name === 'selector' || $name === 'readData';
            $choices = [];
            foreach ($branches as $branch) {
                $ref = $branch instanceof stdClass ? ($branch->{'$ref'} ?? null) : null;
                $choice = is_string($ref) && str_starts_with($ref, '#/$defs/')
                    ? ($defs->{substr($ref, strlen('#/$defs/'))} ?? null)
                    : $branch;
                $properties = $choice instanceof stdClass ? ($choice->properties ?? null) : null;
                $field = $properties instanceof stdClass ? ($properties->{$read ? 'kind' : 'command'} ?? null) : null;
                $value = $field instanceof stdClass ? ($field->const ?? null) : null;
                if (in_array($value, $read ? $selectors : $commands, true)) {
                    $choices[] = $branch;
                }
            }
            $defs->{$name} = $choices === [] ? (object) ['not' => new stdClass] : (object) ['oneOf' => $choices];
        }
        $defs->command = $commands === [] ? (object) ['not' => new stdClass] : (object) ['enum' => $commands];

        $resourceTypes = ['text', 'sheet'];
        foreach ($this->patches->all() as $patch) {
            if ($patch->resourceType === null) {
                continue;
            }
            $hasSelector = array_intersect($patch->selectors, $selectors) !== [];
            $hasCommand = array_intersect($patch->commands, $commands) !== [];
            if ($hasSelector || $hasCommand) {
                $resourceTypes[] = $patch->resourceType->value;
            }
        }
        $defs->resourceType = (object) ['enum' => array_values(array_unique($resourceTypes))];

        return $copy;
    }

    public function withSheetRange(): self
    {
        if ($this->sheetRange) {
            return $this;
        }

        return $this->withSheetRangeCache ??= $this->withFeatures(['sheet_range']);
    }

    public function withSheetAddition(): self
    {
        if ($this->sheetAddition) {
            return $this;
        }

        return $this->withSheetAdditionCache ??= $this->withFeatures(['sheet_addition']);
    }

    /** @param list<string> $features */
    public function withFeatures(array $features): self
    {
        $combined = $this->normalizeFeatures($this->sheetRange, $this->sheetAddition, [...$this->features, ...$features]);
        if ($combined === $this->features && ! in_array('search_citations', $combined, true)) {
            return $this;
        }

        $key = $this->patches->revision()."\0".implode("\0", $combined);

        return $this->featureCache[$key] ??= new self($this->schemaPath, features: $combined, patches: $this->patches);
    }

    /**
     * @param  list<string>  $features
     * @return list<string>
     */
    private function normalizeFeatures(bool $sheetRange, bool $sheetAddition, array $features): array
    {
        $canonical = [];
        if ($sheetRange) {
            $canonical['sheet_range'] = true;
        }
        if ($sheetAddition) {
            $canonical['sheet_addition'] = true;
        }
        foreach ($features as $feature) {
            if ($feature === '') {
                continue;
            }
            $resolved = $this->patches->resolveFeature($feature);
            if ($resolved !== null) {
                $canonical[$resolved] = true;
            }
        }
        $list = array_keys($canonical);
        sort($list, SORT_STRING);

        return $list;
    }

    private static function readJson(string $path): mixed
    {
        $raw = file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException("Unable to read Office schema file at [{$path}].");
        }

        try {
            return json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Invalid JSON in Office schema file at [{$path}].", 0, $e);
        }
    }

    private static function applyAdditions(stdClass $schema, string $path): void
    {
        $patch = self::readJson($path);
        if (! is_array($patch) || $patch === []) {
            throw new RuntimeException("Office schema patch [{$path}] must be a nonempty list.");
        }

        // This patch only adds named properties and appends alternatives to existing arrays.
        foreach ($patch as $addition) {
            if (
                ! $addition instanceof stdClass
                || ($addition->op ?? null) !== 'add'
                || ! is_string($addition->path ?? null)
                || ! str_starts_with($addition->path, '/$defs/')
                || ! property_exists($addition, 'value')
            ) {
                throw new RuntimeException("Invalid addition in Office schema patch [{$path}].");
            }

            $parts = explode('/', substr($addition->path, 1));
            $key = array_pop($parts);
            $target = &$schema;
            foreach ($parts as $part) {
                if ($target instanceof stdClass && property_exists($target, $part)) {
                    $target = &$target->{$part};
                } elseif (is_array($target) && ctype_digit($part) && array_key_exists((int) $part, $target)) {
                    $target = &$target[(int) $part];
                } else {
                    throw new RuntimeException("Missing parent for Office schema addition at [{$addition->path}].");
                }
            }

            if ($key === '-' && is_array($target)) {
                $target[] = $addition->value;
            } elseif ($target instanceof stdClass && $key !== '-' && ! property_exists($target, $key)) {
                $target->{$key} = $addition->value;
            } else {
                throw new RuntimeException("Unexpected target for Office schema addition at [{$addition->path}].");
            }

            unset($target);
        }
    }

    /**
     * Validate any wire message (request, success, failure) against office-v1.schema.json.
     */
    public function isValidMessage(stdClass $message): bool
    {
        return $this->validator->validate($message, $this->schema)->isValid();
    }

    public function assertValidMessage(stdClass $message): void
    {
        $result = $this->validator->validate($message, $this->schema);
        if (! $result->isValid()) {
            $error = $result->error();
            $formatted = $error !== null ? json_encode((new ErrorFormatter)->format($error), JSON_UNESCAPED_UNICODE) : 'unknown';
            throw new RuntimeException('Office wire message failed schema validation: '.$formatted);
        }
    }

    public function isValidRequest(stdClass $envelope): bool
    {
        return ! property_exists($envelope, 'ok')
            && ! property_exists($envelope, 'result')
            && ! property_exists($envelope, 'error')
            && $this->isValidMessage($envelope);
    }

    public function isValidDispatchRequest(stdClass $envelope): bool
    {
        return $this->validatorForDispatchEnvelope($envelope)->isValidRequest($envelope);
    }

    public function toolInputSchema(OfficeOperation $operation): stdClass
    {
        return $this->operationInputSchema($operation, toolAssignsCommandId: true);
    }

    /**
     * Build the standalone operation input JSON Schema for the requested operation and enabled features.
     *
     * @param  list<string>  $features
     */
    public function operationInputSchema(
        OfficeOperation $operation,
        array $features = [],
        bool $toolAssignsCommandId = false,
    ): stdClass {
        $validator = $this->withFeatures($features);

        $name = substr($operation->value, strlen('office.')).'Input';
        $definitions = $validator->schema->{'$defs'} ?? null;
        if (! $definitions instanceof stdClass) {
            throw new RuntimeException('Office schema definitions are missing.');
        }
        $input = $definitions->{$name} ?? null;
        if (! $input instanceof stdClass) {
            throw new RuntimeException('Office tool input schema is missing.');
        }

        $used = $validator->inputDefinitions($definitions, [$name => true], $input);
        $subset = array_intersect_key(get_object_vars($definitions), $used);
        $rootInput = clone $input;
        if ($toolAssignsCommandId && $operation === OfficeOperation::Commit) {
            $required = $rootInput->required ?? null;
            if (is_array($required)) {
                $rootInput->required = array_values(array_filter($required, static fn (mixed $field): bool => $field !== 'command_id'));
            }
        }
        unset($subset[$name]);

        $root = get_object_vars($rootInput);
        if (! isset($root['type']) && isset($root['oneOf'])) {
            $root['type'] = 'object';
            $root['required'] = ['resource_id', 'command', 'read_token', 'arguments'];
            $root['properties'] = (object) [
                'resource_id' => (object) ['$ref' => '#/$defs/id'],
                'command' => (object) ['$ref' => '#/$defs/id'],
                'read_token' => (object) ['$ref' => '#/$defs/id'],
                'arguments' => (object) ['type' => 'object'],
            ];
            $root['additionalProperties'] = false;
        }
        if ($subset !== []) {
            $root['$defs'] = $subset;
        }
        $schema = json_decode(json_encode((object) $root, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        return $schema instanceof stdClass ? $schema : throw new RuntimeException('Malformed Office tool input schema.');
    }

    public function isValidToolArguments(stdClass $arguments, stdClass $schema): bool
    {
        return $this->validator->validate($arguments, $schema)->isValid();
    }

    /** @param array<string,true> $used
     * @return array<string,true>
     */
    private function inputDefinitions(stdClass $definitions, array $used, mixed $node): array
    {
        if ($node instanceof stdClass) {
            $ref = $node->{'$ref'} ?? null;
            if (is_string($ref) && str_starts_with($ref, '#/$defs/')) {
                $name = substr($ref, strlen('#/$defs/'));
                if (! isset($used[$name])) {
                    $used[$name] = true;
                    $used = $this->inputDefinitions($definitions, $used, $definitions->{$name} ?? null);
                }
            }
            $node = get_object_vars($node);
        }
        if (is_array($node)) {
            foreach ($node as $child) {
                $used = $this->inputDefinitions($definitions, $used, $child);
            }
        }

        return $used;
    }

    /**
     * Parse raw HTTP JSON body following the three transport boundaries from agent-sdk.md:
     *  1. Malformed JSON, non-object, missing string operation, or unknown operation => transport 400 {"error":"invalid_request"}
     *  2. Known operation with integer version !== 1 => HTTP 400 v1 envelope with unsupported_version
     *  3. Known operation v1 failing schema (missing/bad fields, extra envelope keys) => HTTP 400 v1 envelope with invalid_input
     *
     * A body above MAX_HTTP_BODY_BYTES is refused before it is decoded (transport 413).
     *
     * @return array{ok: true, request: OfficeRequest}|array{ok: false, kind: 'invalid_request'}|array{ok: false, kind: 'too_large'}|array{ok: false, kind: 'envelope', operation: OfficeOperation, error_code: ErrorCode}
     */
    public function parseHttpPayload(string $rawBody): array
    {
        return $this->parseHttpPayloadWith($rawBody, allowOptInSelectors: false);
    }

    /**
     * @return array{ok: true, request: OfficeRequest}|array{ok: false, kind: 'invalid_request'}|array{ok: false, kind: 'too_large'}|array{ok: false, kind: 'envelope', operation: OfficeOperation, error_code: ErrorCode}
     */
    public function parseDispatchHttpPayload(string $rawBody): array
    {
        return $this->parseHttpPayloadWith($rawBody, allowOptInSelectors: true);
    }

    /**
     * @return array{ok: true, request: OfficeRequest}|array{ok: false, kind: 'invalid_request'}|array{ok: false, kind: 'too_large'}|array{ok: false, kind: 'envelope', operation: OfficeOperation, error_code: ErrorCode}
     */
    private function parseHttpPayloadWith(string $rawBody, bool $allowOptInSelectors): array
    {
        if (strlen($rawBody) > self::MAX_HTTP_BODY_BYTES) {
            return ['ok' => false, 'kind' => 'too_large'];
        }
        if (trim($rawBody) === '') {
            return ['ok' => false, 'kind' => 'invalid_request'];
        }

        try {
            $decoded = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['ok' => false, 'kind' => 'invalid_request'];
        }

        if (! $decoded instanceof stdClass) {
            return ['ok' => false, 'kind' => 'invalid_request'];
        }

        if (! property_exists($decoded, 'operation') || ! is_string($decoded->operation)) {
            return ['ok' => false, 'kind' => 'invalid_request'];
        }

        $operation = OfficeOperation::tryFrom($decoded->operation);
        if ($operation === null) {
            return ['ok' => false, 'kind' => 'invalid_request'];
        }

        if (property_exists($decoded, 'version') && is_int($decoded->version) && $decoded->version !== 1) {
            return [
                'ok' => false,
                'kind' => 'envelope',
                'operation' => $operation,
                'error_code' => ErrorCode::UnsupportedVersion,
            ];
        }

        $validator = $allowOptInSelectors ? $this->validatorForDispatchEnvelope($decoded) : $this;
        if (
            property_exists($decoded, 'ok')
            || property_exists($decoded, 'result')
            || property_exists($decoded, 'error')
            || ! $validator->isValidMessage($decoded)
            || ! property_exists($decoded, 'input')
            || ! $decoded->input instanceof stdClass
        ) {
            return [
                'ok' => false,
                'kind' => 'envelope',
                'operation' => $operation,
                'error_code' => ErrorCode::InvalidInput,
            ];
        }

        return [
            'ok' => true,
            'request' => new OfficeRequest(
                version: 1,
                operation: $operation,
                input: $decoded->input,
            ),
        ];
    }

    private function validatorForDispatchEnvelope(stdClass $envelope): self
    {
        $input = $envelope->input ?? null;
        $operation = $envelope->operation ?? null;
        if (! $input instanceof stdClass || ! is_string($operation)) {
            return $this;
        }

        if ($operation === OfficeOperation::Describe->value || $operation === OfficeOperation::Prepare->value) {
            $command = $input->command ?? null;
            if (is_string($command)) {
                $feature = $this->patches->featureForCommand($command);
                if ($feature !== null) {
                    return $this->withFeatures([$feature]);
                }
            }

            return $this;
        }

        if ($operation === OfficeOperation::Search->value) {
            $resourceType = $input->resource_type ?? null;
            if (is_string($resourceType)) {
                $feature = $this->patches->featureForResourceType($resourceType);
                if ($feature !== null) {
                    return $this->withFeatures([$feature]);
                }
            }

            return $this;
        }

        if ($operation !== OfficeOperation::Read->value) {
            return $this;
        }

        $selector = $input->selector ?? null;
        $kind = $selector instanceof stdClass ? ($selector->kind ?? null) : null;
        if (is_string($kind)) {
            $feature = $this->patches->featureForSelector($kind);
            if ($feature !== null) {
                return $this->withFeatures([$feature]);
            }
        }

        return $this;
    }
}
