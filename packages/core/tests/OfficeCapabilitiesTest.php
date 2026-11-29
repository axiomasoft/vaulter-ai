<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

function bindCapabilitiesDirectory(object $test): array
{
    $directory = new InMemoryResourceDirectory;
    $book = new ResourceEntry('book-17', ResourceType::Sheet, 'Budget', 'sheets');
    $doc = new ResourceEntry('doc-1', ResourceType::Text, 'Contract', 'documents');
    $directory->put('61', 'default', 'user/editor', $book, ['view', 'edit']);
    $directory->put('61', 'default', 'user/editor', $doc, ['view', 'edit']);
    $directory->put('61', 'default', 'user/reader', $book, ['view']);
    app()->instance(ResourceDirectory::class, $directory);
    app()->instance(CommandWriteCapability::class, new class implements CommandWriteCapability
    {
        public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
        {
            return true;
        }
    });

    $editor = new CallContext('61', 'default', 'user/editor', 'default', '1');
    $reader = new CallContext('61', 'default', 'user/reader', 'default', '1');
    app()->instance(CallContextResolver::class, new class($editor, $reader) implements CallContextResolver
    {
        public function __construct(
            private readonly CallContext $editor,
            private readonly CallContext $reader,
        ) {}

        public function resolve(Request $request): ?CallContext
        {
            return match ($request->bearerToken()) {
                'editor-token' => $this->editor,
                'reader-token' => $this->reader,
                default => null,
            };
        }
    });

    return [$editor, $reader, $directory];
}

test('OfficeCapabilities computes profile and per-resource capabilities with ACL and opt-in flags', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai-sheets.range_read.max_cells', 100);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1', 'sheet.fill_formula@2'],
        'additional_read_selectors' => ['sheet_range'],
    ]);

    [$editor, $reader] = bindCapabilitiesDirectory($this);

    /** @var OfficeCapabilities $caps */
    $caps = $this->app->make(OfficeCapabilities::class);

    $editorBook = $caps->forResource($editor, 'book-17');
    expect($editorBook['version'])->toBe(1)
        ->and($editorBook['resource_id'])->toBe('book-17')
        ->and($editorBook['resource_type'])->toBe('sheet')
        ->and($editorBook['selectors'])->toBe(['sheet_catalog', 'sheet_table', 'sheet_range'])
        ->and($editorBook['commands'])->toBe(['sheet.fill_formula@1', 'sheet.fill_formula@2'])
        ->and($editorBook['operations'])->toBe([
            'office.read', 'office.describe', 'office.prepare', 'office.commit', 'office.status', 'office.verify',
        ])
        ->and($editorBook['limits'])->toBe([
            'read_max_rows' => 20,
            'read_max_bytes' => 16384,
            'range_max_cells' => 100,
        ]);

    $readerBook = $caps->forResource($reader, 'book-17');
    expect($readerBook['commands'])->toBe([])
        ->and($readerBook['operations'])->toBe(['office.read', 'office.status', 'office.verify']);

    $editorDoc = $caps->forResource($editor, 'doc-1');
    expect($editorDoc['selectors'])->toBe(['text_outline', 'text_block'])
        ->and($editorDoc['limits']['range_max_cells'])->toBeNull();
});

test('GET /capabilities enforces headers, schema_for filtering, duplicate query guards, and ACL', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai-sheets.range_read.max_cells', 100);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1', 'sheet.fill_formula@2'],
        'additional_read_selectors' => ['sheet_range'],
    ]);

    [, , $directory] = bindCapabilitiesDirectory($this);

    $this->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17')
        ->assertStatus(401)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'authentication_required');

    foreach ([
        '/api/vaulter-ai/v1/capabilities',
        '/api/vaulter-ai/v1/capabilities?resource_id=',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.search',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office_read',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&resource_id=doc-1',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.read&schema_for=office.status',
    ] as $badUrl) {
        $this->withToken('editor-token')->getJson($badUrl)
            ->assertStatus(400)
            ->assertHeader('Vaulter-Office-Discovery', '1')
            ->assertJsonPath('error.code', 'invalid_input');
    }

    $readRes = $this->withToken('editor-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.read')
        ->assertOk()
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertHeader('Vary', 'Authorization, Cookie');
    expect($readRes->headers->get('Cache-Control'))->toContain('no-store')
        ->and($readRes->json('data.input_schema.type'))->toBe('object')
        ->and(json_encode($readRes->json('data.input_schema')))->toContain('sheet_range');

    $commitRes = $this->withToken('editor-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.commit')
        ->assertOk();
    expect($commitRes->json('data.input_schema.required'))->toContain('command_id');

    $this->withToken('reader-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.commit')
        ->assertStatus(404)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'resource_unavailable');

    $directory->revoke('61', 'default', 'user/reader', 'book-17');
    $this->withToken('reader-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17')
        ->assertStatus(404)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'resource_unavailable');
});

test('office.read refuses sheet_range with unsupported_content when disabled in profile', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['sheet.fill_formula@1'],
        'additional_read_selectors' => [],
    ]);

    [$editor] = bindCapabilitiesDirectory($this);

    /** @var Office $office */
    $office = $this->app->make(Office::class);
    $res = $office->handle($editor, new OfficeRequest(
        version: 1,
        operation: OfficeOperation::Read,
        input: (object) [
            'resource_id' => 'book-17',
            'selector' => (object) [
                'kind' => 'sheet_range',
                'sheet_id' => 'budget',
                'range' => 'E2:E3',
            ],
        ],
    ));

    expect($res->ok)->toBeFalse()
        ->and($res->errorCode?->value)->toBe('unsupported_content');
});
