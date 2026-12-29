<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use stdClass;
use Vaulter\Ai\Core\Enums\OfficeOperation;

/**
 * Tracks tool call progress within a chat run to prevent repeated reads without progress
 * and consecutive identical validation errors. State can be rebuilt from persisted tool
 * messages or ledger steps after a worker restart.
 */
final class ToolProgress
{
    public const int REPEAT_HINT_THRESHOLD = 2;

    public const int REPEAT_STOP_THRESHOLD = 3;

    public const int VALIDATION_ERROR_STOP_THRESHOLD = 3;

    public const string DIAGNOSTIC_REPEATED_READ = 'repeated_read';

    public const string DIAGNOSTIC_REPEATED_VALIDATION_ERROR = 'repeated_validation_error';

    /** @var array<string, array{marker: string|null, count: int}> */
    private array $readCounts = [];

    private ?string $lastValidationErrorKey = null;

    private int $validationErrorCount = 0;

    /**
     * Record a completed tool message and return progress status.
     *
     * @param  array<string, mixed>  $message
     * @return array{status: 'ok'|'hint'|'stop', diagnostic?: string, count: int}
     */
    public function recordMessage(array $message): array
    {
        $name = is_string($message['name'] ?? null) ? $message['name'] : '';
        $arguments = $message['arguments'] ?? null;
        $response = $message['response'] ?? null;

        if ($name === '' || ! is_array($response)) {
            return ['status' => 'ok', 'count' => 0];
        }

        // Check for consecutive identical validation errors (without leaking raw content).
        $error = $response['error'] ?? null;
        $errorCode = $response['error_code'] ?? (is_array($error) ? ($error['code'] ?? null) : null);
        if (($response['ok'] ?? true) === false && $errorCode === 'invalid_input') {
            $errKey = $this->validationErrorKey($name, $arguments, $response);
            if ($errKey === $this->lastValidationErrorKey) {
                $this->validationErrorCount++;
            } else {
                $this->lastValidationErrorKey = $errKey;
                $this->validationErrorCount = 1;
            }

            if ($this->validationErrorCount >= self::VALIDATION_ERROR_STOP_THRESHOLD) {
                return [
                    'status' => 'stop',
                    'diagnostic' => self::DIAGNOSTIC_REPEATED_VALIDATION_ERROR,
                    'count' => $this->validationErrorCount,
                ];
            }

            return ['status' => 'ok', 'count' => $this->validationErrorCount];
        }

        // Reset consecutive validation error streak on any non-validation-error response.
        $this->lastValidationErrorKey = null;
        $this->validationErrorCount = 0;

        $operation = OfficeOperation::fromToolName($name);
        if ($operation !== OfficeOperation::Read) {
            return ['status' => 'ok', 'count' => 0];
        }

        $args = $this->normalizeArgs($arguments);
        $resourceId = is_string($args['resource_id'] ?? null) ? $args['resource_id'] : '';
        $selector = $this->extractSelector($args);
        $marker = $this->extractMarker($args, $response);
        $cursor = $this->extractCursor($args);

        // Include cursor in the key when present so adjacent pages with the same marker
        // are not treated as repeated reads.
        $resultFingerprint = $this->fingerprint($response);
        $key = hash('sha256', json_encode([
            'op' => $operation->value,
            'resource_id' => $resourceId,
            'selector' => $selector,
            'cursor' => $cursor,
            'result' => $resultFingerprint,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        $existing = $this->readCounts[$key] ?? null;
        if ($existing === null || $existing['marker'] !== $marker) {
            $this->readCounts[$key] = ['marker' => $marker, 'count' => 1];

            return ['status' => 'ok', 'count' => 1];
        }

        $count = $existing['count'] + 1;
        $this->readCounts[$key]['count'] = $count;

        if ($count >= self::REPEAT_STOP_THRESHOLD) {
            return [
                'status' => 'stop',
                'diagnostic' => self::DIAGNOSTIC_REPEATED_READ,
                'count' => $count,
            ];
        }

        if ($count >= self::REPEAT_HINT_THRESHOLD) {
            return [
                'status' => 'hint',
                'diagnostic' => self::DIAGNOSTIC_REPEATED_READ,
                'count' => $count,
            ];
        }

        return ['status' => 'ok', 'count' => $count];
    }

    /**
     * Rebuild counters from persisted tool messages after a worker restart.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function rebuildFromMessages(array $messages): void
    {
        $this->readCounts = [];
        $this->lastValidationErrorKey = null;
        $this->validationErrorCount = 0;

        foreach ($messages as $message) {
            if (($message['role'] ?? null) === 'tool') {
                $this->recordMessage($message);
            }
        }
    }

    /**
     * Remove older editor selection snapshots before a new model call, keeping the latest
     * snapshot and preserving all tool messages (including proposal/receipt IDs).
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function pruneSnapshots(array $messages, int $keepLatest = 1): array
    {
        if ($keepLatest < 0) {
            $keepLatest = 0;
        }

        $snapshotIndices = [];
        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'user' && array_key_exists('selection', $message)) {
                $snapshotIndices[] = $index;
            }
        }

        $excess = count($snapshotIndices) - $keepLatest;
        if ($excess <= 0) {
            return $messages;
        }

        $toRemove = array_slice($snapshotIndices, 0, $excess);
        foreach ($toRemove as $idx) {
            unset($messages[$idx]['selection']);
        }

        return $messages;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function normalizeArgs(mixed $arguments): array
    {
        if ($arguments instanceof stdClass) {
            return get_object_vars($arguments);
        }

        return is_array($arguments) ? $arguments : [];
    }

    /**
     * @param  array<array-key, mixed>  $args
     * @return array<array-key, mixed>
     */
    private function extractSelector(array $args): array
    {
        $selector = $args['selector'] ?? $args;
        if ($selector instanceof stdClass) {
            $selector = get_object_vars($selector);
        }
        if (! is_array($selector)) {
            return [];
        }

        // Exclude pagination cursors and volatile revision fields from selector comparison.
        unset(
            $selector['cursor'],
            $selector['page_token'],
            $selector['next_cursor'],
            $selector['expected_revision'],
            $selector['revision'],
            $selector['marker'],
        );
        ksort($selector, SORT_STRING);

        return $selector;
    }

    /**
     * @param  array<array-key, mixed>  $args
     * @param  array<array-key, mixed>  $response
     */
    private function extractMarker(array $args, array $response): ?string
    {
        $result = is_array($response['result'] ?? null) ? $response['result'] : [];
        foreach (['marker', 'revision', 'etag'] as $field) {
            if (is_string($result[$field] ?? null) && $result[$field] !== '') {
                return $result[$field];
            }
            if (is_int($result[$field] ?? null)) {
                return (string) $result[$field];
            }
            if (is_string($args[$field] ?? null) && $args[$field] !== '') {
                return $args[$field];
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $args
     */
    private function extractCursor(array $args): ?string
    {
        $selector = $args['selector'] ?? [];
        if ($selector instanceof stdClass) {
            $selector = get_object_vars($selector);
        }
        $sources = is_array($selector) ? [$args, $selector] : [$args];
        foreach ($sources as $src) {
            foreach (['cursor', 'page_token', 'next_cursor'] as $field) {
                if (is_string($src[$field] ?? null) && $src[$field] !== '') {
                    return $src[$field];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function fingerprint(array $response): string
    {
        return hash('sha256', json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function validationErrorKey(string $toolName, mixed $arguments, array $response): string
    {
        $argsHash = hash('sha256', json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $error = $response['error'] ?? null;
        $message = is_array($error) && is_string($error['message'] ?? null)
            ? $error['message']
            : (is_string($response['safe_error'] ?? null) ? $response['safe_error'] : '');

        return hash('sha256', $toolName.'|'.$argsHash.'|'.hash('sha256', $message));
    }
}
