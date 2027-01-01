<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Vaulter\Ai\Core\Contracts\ProviderSecretStore;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\DatabaseProviderSecretStore;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

beforeEach(function (): void {
    config()->set('vaulter-ai.secret_store.keys', [1 => str_repeat('a', 32), 2 => str_repeat('b', 32)]);
});

test('provider secret reads execute inside the requested tenant transaction', function (): void {
    $runner = new class implements TransactionRunner
    {
        public ?string $tenant = null;

        public function run(Connection $connection, Closure $callback, ?string $tenantId = null, int $attempts = 3): mixed
        {
            $this->tenant = $tenantId;
            try {
                return (new DefaultTransactionRunner)->run($connection, $callback, $tenantId, $attempts);
            } finally {
                $this->tenant = null;
            }
        }

        public function afterCommit(Connection $connection, Closure $callback): void
        {
            $connection->afterCommit($callback);
        }
    };
    $db = new OfficeDatabase($this->app['db'], config(), $runner);
    $store = $this->app->makeWith(DatabaseProviderSecretStore::class, ['db' => $db]);
    $store->put('Acme:01', 'demo', 'openai', 'tenant-secret');

    $reads = [];
    $db->connection()->listen(function (QueryExecuted $query) use ($runner, &$reads): void {
        if (str_contains($query->sql, 'ai_provider_secrets')) {
            $reads[] = [$runner->tenant, $query->connection->transactionLevel()];
        }
    });

    expect($store->resolve('demo', 'Acme:01')->apiKey())->toBe('tenant-secret')
        ->and($store->maskText('tenant-secret', 'Acme:01'))->toBe('[REDACTED]')
        ->and($reads)->toBe([['Acme:01', 1], ['Acme:01', 1]]);
});

test('masking caches decrypted keys per tenant and refreshes on writes, rotation and scope reset', function (): void {
    $store = $this->app->make(DatabaseProviderSecretStore::class);
    $store->put('Acme', 'demo', 'openai', 'first-key');
    $store->put('Acme', 'other', 'openai', 'other-key');
    $store->put('acme', 'demo', 'openai', 'second-key');

    $reads = 0;
    $this->app->make(OfficeDatabase::class)->connection()->listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'ai_provider_secrets') && str_starts_with($query->sql, 'select')) {
            $reads++;
        }
    });
    $text = 'first-key other-key second-key';
    expect($store->maskText($text, ' Acme '))->toBe('[REDACTED] [REDACTED] second-key')
        ->and($store->maskText($text, 'acme'))->toBe('first-key other-key [REDACTED]');
    config()->set('vaulter-ai.secret_store.keys.1', 'changed-master-key');
    expect($store->maskText($text, 'Acme'))->toBe('[REDACTED] [REDACTED] second-key')
        ->and($reads)->toBe(2);
    config()->set('vaulter-ai.secret_store.keys.1', str_repeat('a', 32));

    $store->put(' Acme ', ' demo ', 'openai', 'fresh-key');
    expect($store->maskText('first-key fresh-key', 'Acme'))->toBe('first-key [REDACTED]');
    $store->delete('Acme', 'demo');
    expect($store->maskText('fresh-key other-key', 'Acme'))->toBe('fresh-key [REDACTED]');

    expect($store->rotate(2, 'Acme', 'other'))->toBe(1);
    $before = $reads;
    expect($store->maskText($text, 'Acme'))->toBe('first-key [REDACTED] second-key')
        ->and($store->maskText($text, 'acme'))->toBe('first-key other-key [REDACTED]')
        ->and($reads)->toBe($before + 1);

    expect($store->rotate(2))->toBe(1);
    $before = $reads;
    expect($store->maskText($text, 'acme'))->toBe('first-key other-key [REDACTED]')
        ->and($reads)->toBe($before + 1);

    $this->app->forgetScopedInstances();
    expect($this->app->make(ProviderSecretStore::class))->not->toBe($store);
});

test('masking does not retain keys from a rolled-back outer transaction', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $store = $this->app->make(DatabaseProviderSecretStore::class);
    $store->put('a', 'demo', 'openai', 'original-key');
    $text = 'original-key temporary-key';
    expect($store->maskText($text, 'a'))->toBe('[REDACTED] temporary-key');

    expect(fn () => $db->transaction(function () use ($store, $text): void {
        $store->put('a', 'demo', 'openai', 'temporary-key');
        expect($store->maskText($text, 'a'))->toBe('original-key [REDACTED]');
        throw new RuntimeException('Roll back the key change');
    }, 'a'))->toThrow(RuntimeException::class, 'Roll back the key change');

    expect($store->maskText($text, 'a'))->toBe('[REDACTED] temporary-key');
});

test('resolve invalidates stale masking cache when another worker updates the credential', function (): void {
    $store = $this->app->make(DatabaseProviderSecretStore::class);
    $other = $this->app->makeWith(DatabaseProviderSecretStore::class);
    $store->put('a', 'demo', 'openai', 'old-secret');
    expect($store->maskText('old-secret', 'a'))->toBe('[REDACTED]');

    $other->put('a', 'demo', 'openai', 'new-secret');
    expect($store->resolve('demo', 'a')->apiKey())->toBe('new-secret')
        ->and($store->maskText('new-secret old-secret', 'a'))->toBe('[REDACTED] old-secret');
});

test('nested provider secret reads preserve the PostgreSQL outer tenant even on cache hits', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $store = $this->app->make(DatabaseProviderSecretStore::class);
    $store->put('a', 'demo', 'openai', 'tenant-secret');
    $store->maskText('tenant-secret', 'a');

    $db->transaction(function () use ($store): void {
        expect($store->resolve('demo', 'a')->apiKey())->toBe('tenant-secret');
    }, 'a');

    foreach ([null, 'b'] as $tenant) {
        $db->transaction(function () use ($store, $db): void {
            $sql = "SELECT current_setting('vaulter.tenant_id', true)";
            $before = $db->connection()->scalar($sql);
            expect(fn () => $store->resolve('demo', 'a'))->toThrow(OfficeException::class)
                ->and(fn () => $store->maskText('tenant-secret', 'a'))->toThrow(OfficeException::class)
                ->and($db->connection()->scalar($sql))->toBe($before);
        }, $tenant);
    }
})->group('engine:pgsql');

test('only provider secret version one can fall back to APP_KEY', function (array $keys): void {
    config()->set('vaulter-ai.secret_store.keys', $keys);
    config()->set('vaulter-ai.secret_store.key_version', 2);
    $store = app(DatabaseProviderSecretStore::class);

    expect(fn () => $store->rotate())->toThrow(RuntimeException::class, 'vaulter-ai.secret_store.keys.2');
    expect(fn () => $store->put('tenant', 'provider', 'openai', 'test-secret'))
        ->toThrow(RuntimeException::class, 'vaulter-ai.secret_store.keys.2');
    expect($store->inspect('tenant', 'provider'))->toBeNull();

    $store->put('tenant', 'provider', 'openai', 'test-secret', keyVersion: 1);
    expect(fn () => $store->rotate(2))->toThrow(RuntimeException::class, 'vaulter-ai.secret_store.keys.2');
    expect($store->resolve('provider', 'tenant')->apiKey())->toBe('test-secret');
})->with([[[]], [[2 => '']], [[2 => '   ']]]);

test('removing a provider master disables reads and rotation even with a cached derived key', function (): void {
    $store = app(DatabaseProviderSecretStore::class);
    $store->put('tenant', 'provider', 'openai', 'test-secret', keyVersion: 2);
    config()->set('vaulter-ai.secret_store.keys', []);

    expect(fn () => $store->resolve('provider', 'tenant'))->toThrow(OfficeException::class);
    expect(fn () => $store->rotate(1))->toThrow(RuntimeException::class, 'vaulter-ai.secret_store.keys.2');
});
