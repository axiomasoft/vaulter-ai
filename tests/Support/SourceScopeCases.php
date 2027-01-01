<?php

declare(strict_types=1);

namespace Vaulter\Ai\Tests\Support;

use Generator;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final class SourceScopeCases
{
    public static function cases(): Generator
    {
        $valid = ['resource_id' => 'r1', 'tenant_id' => 't1', 'subject' => 'user/1', 'generation' => 7, 'position' => 0];
        yield 'valid marker' => [$valid, null];

        foreach (array_keys($valid) as $field) {
            $missing = $valid;
            unset($missing[$field]);
            yield "missing $field" => [$missing, ErrorCode::InvalidInput];
        }

        foreach (['resource_id', 'tenant_id', 'subject'] as $field) {
            yield "wrong $field" => [[$field => 'other'] + $valid, ErrorCode::ResourceUnavailable];
        }

        foreach (['generation', 'position'] as $field) {
            yield "null $field" => [[$field => null] + $valid, ErrorCode::InvalidInput];
            yield "string $field" => [[$field => '1'] + $valid, ErrorCode::InvalidInput];
            yield "negative $field" => [[$field => -1] + $valid, ErrorCode::InvalidInput];
            yield "unsafe $field" => [[$field => Marker::MAX_SAFE_INTEGER + 1] + $valid, ErrorCode::InvalidInput];
        }
    }

    public static function assertRead(ResourceReader $reader, array $selector, ?ErrorCode $error): void
    {
        $context = new CallContext('t1', 'p1', 'user/1');
        $resource = new ResourceEntry('r1', $reader->resourceType(), 'Test');
        $read = fn () => $reader->read($context, $resource, (object) $selector, null, null, null);

        if ($error === null) {
            expect($read()->marker->toArray())->toBe(['generation' => 7, 'position' => 0]);

            return;
        }

        expect($read)->toThrow(function (OfficeException $e) use ($error): void {
            expect($e->errorCode)->toBe($error);
        });
    }
}
