<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('chat sessions preserve and filter opaque resource IDs byte for byte', function (): void {
    $context = new CallContext('tenant', 'project', 'user/1');
    $directory = new InMemoryResourceDirectory;
    app()->instance(ResourceDirectory::class, $directory);
    $chat = app(ChatWorkspace::class);
    $chat->open($context);
    $bindings = [];
    foreach (['drive:42', 'Drive:42', '42', '0', '01ARZ3NDEKTSV4RRFFQ69G5FAV', str_repeat('é', 127).'x'] as $id) {
        $directory->put('tenant', 'project', 'user/1', new ResourceEntry($id, ResourceType::Text, 'Document'));
        $bindings[$chat->open($context, resourceId: $id)] = $id;
    }

    foreach ($bindings as $sessionId => $id) {
        $sessions = $chat->sessions($context, null, $id)['sessions'];
        expect(array_column($sessions, 'session_id'))->toBe([$sessionId])
            ->and(array_column($sessions, 'resource_id'))->toBe([$id]);
    }
});

test('chat rejects invalid resource IDs when opening and filtering', function (string $id): void {
    $context = new CallContext('tenant', 'project', 'user/1');
    $chat = app(ChatWorkspace::class);
    $invalid = static function (OfficeException $exception): void {
        expect($exception->errorCode)->toBe(ErrorCode::InvalidInput);
    };

    expect(fn () => $chat->open($context, resourceId: $id))->toThrow($invalid)
        ->and(fn () => $chat->sessions($context, null, $id))->toThrow($invalid);
})->with([
    'empty' => '',
    '256 bytes' => str_repeat('é', 128),
    'embedded NUL' => "drive:\0",
    'invalid UTF-8' => "\xff",
]);

test('chat refuses to bind a resource alias returned under the requested key', function (): void {
    $context = new CallContext('tenant', 'project', 'user/1');
    $entry = new ResourceEntry('2', ResourceType::Text, 'Document');
    app()->instance(ResourceDirectory::class, Mockery::mock(ResourceDirectory::class, [
        'findAccessible' => $entry,
        'filterAccessible' => ['002' => $entry],
    ]));

    expect(fn () => app(ChatWorkspace::class)->open($context, resourceId: '002'))
        ->toThrow(function (OfficeException $exception): void {
            expect($exception->errorCode)->toBe(ErrorCode::ResourceUnavailable);
        });
    expect(app(OfficeDatabase::class)->query('ai_chat_sessions')->count())->toBe(0);
});

test('HTTP resource filters preserve the exact ID supplied when opening a chat', function (): void {
    app()->instance(CallContextResolver::class, new class implements CallContextResolver
    {
        public function resolve(Request $request): CallContext
        {
            return new CallContext('tenant', 'project', 'user/1');
        }
    });

    $directory = new InMemoryResourceDirectory;
    app()->instance(ResourceDirectory::class, $directory);
    $kernel = app(Kernel::class);
    $url = '/office/chat/sessions';
    $sessions = [];
    foreach (['drive:42', 'drive:42 '] as $id) {
        $directory->put('tenant', 'project', 'user/1', new ResourceEntry($id, ResourceType::Text, 'Document'));
        $request = Request::create(
            $url,
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['resource_id' => $id], JSON_THROW_ON_ERROR),
        );
        $sessions[$id] = TestResponse::fromBaseResponse($kernel->handle($request))
            ->assertCreated()->assertJsonPath('data.resource_id', $id)->json('data.session_id');
    }

    TestResponse::fromBaseResponse($kernel->handle(Request::create($url)))
        ->assertOk()->assertJsonCount(2, 'data.sessions');
    TestResponse::fromBaseResponse($kernel->handle(Request::create($url.'?resource_id=drive%3A42%20')))
        ->assertOk()->assertJsonCount(1, 'data.sessions')
        ->assertJsonPath('data.sessions.0.session_id', $sessions['drive:42 '])
        ->assertJsonPath('data.sessions.0.resource_id', 'drive:42 ');

    foreach (['resource_id=', 'resource_id[]=drive%3A42', 'resource_id=drive%3A42%00'] as $query) {
        TestResponse::fromBaseResponse($kernel->handle(Request::create($url.'?'.$query)))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_input');
    }
});

test('the chat resource ID migration preserves bindings and the scope index on repeat runs', function (): void {
    $db = app(OfficeDatabase::class);
    $connection = $db->connection();
    $table = $db->table('ai_chat_sessions');
    $schema = $connection->getSchemaBuilder();
    $grammar = $connection->getQueryGrammar();
    $sessions = $grammar->wrapTable($table);
    $index = $db->table('ai_chat_sessions_resource_scope');
    if ($db->driver() === 'pgsql') {
        // Restore the released UUID column while retaining its dependent index.
        $check = $grammar->wrap($connection->getTablePrefix().$table.'_resource_id_check');
        $connection->statement("ALTER TABLE {$sessions} DROP CONSTRAINT {$check}, ALTER COLUMN resource_id TYPE uuid USING resource_id::uuid");
    } else {
        // Restore the released nullable text column without the byte-length check.
        $indexSql = $connection->scalar("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = ?", [$index]);
        Assert::assertIsString($indexSql);
        $connection->statement("DROP INDEX {$grammar->wrap($index)}");
        $connection->statement("ALTER TABLE {$sessions} DROP COLUMN resource_id");
        $connection->statement("ALTER TABLE {$sessions} ADD COLUMN resource_id text NULL");
        $connection->statement($indexSql);
    }

    $context = new CallContext('tenant', 'project', 'user/1');
    $chat = app(ChatWorkspace::class);
    $unbound = $chat->open($context);
    $bound = $chat->open($context);
    $uuid = $db->newUuid();
    $db->query('ai_chat_sessions')->where('session_id', $bound)->update(['resource_id' => $uuid]);
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000715_allow_opaque_chat_resource_ids.php';
    $up = [$migration, 'up'];
    Assert::assertIsCallable($up);
    $up();
    if ($db->driver() === 'pgsql') {
        $column = $schema->getColumn($table, 'resource_id');
        expect($column['type'])->toBe('character varying(255)')
            ->and($column['collation'])->toBe('C');
    }
    expect($db->query('ai_chat_sessions')->where('session_id', $bound)->value('resource_id'))->toBe($uuid);
    $db->query('ai_chat_sessions')->where('session_id', $bound)->update(['resource_id' => 'drive:42']);
    $up();

    expect($db->query('ai_chat_sessions')->where('session_id', $bound)->value('resource_id'))->toBe('drive:42')
        ->and($db->query('ai_chat_sessions')->where('session_id', $unbound)->value('resource_id'))->toBeNull()
        ->and($schema->hasIndex($table, $index))->toBeTrue();

    $copy = (array) $db->query('ai_chat_sessions')->where('session_id', $bound)->first();
    $insert = static fn (?string $id): bool => $db->transaction(fn () => $db->query('ai_chat_sessions')
        ->insert(['session_id' => $db->newUuid(), 'resource_id' => $id] + $copy));
    expect($insert(null))->toBeTrue()
        ->and($insert(str_repeat('é', 127).'x'))->toBeTrue();

    foreach (['', str_repeat('é', 128)] as $invalid) {
        expect(fn () => $db->transaction(fn () => $db->query('ai_chat_sessions')
            ->where('session_id', $bound)->update(['resource_id' => $invalid])))->toThrow(QueryException::class)
            ->and(fn (): bool => $insert($invalid))->toThrow(QueryException::class);
    }
});
