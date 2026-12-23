<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Http\Request;
use stdClass;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\RegistryCommandWriteCapability;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;
use Vaulter\Ai\Mcp\CallTool;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Mcp\ToolCatalog;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

// No Sheets adapter or live text owner. Journal comments use Documents' own owner.
abstract class TextDiscoveryCase extends OfficeTestCase
{
    protected bool $bootVaulterSheets = false;

    protected bool $bootSheetsAi = false;
}

uses(TextDiscoveryCase::class);

function discoveryFixtures(): array
{
    return json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/resource-capabilities-v1.json'), true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    $fixture = discoveryFixtures();
    config()->set('vaulter-ai.profiles.matrix', $fixture['profile']);
});

function bindDiscoveryDirectory(): InMemoryResourceDirectory
{
    $directory = new InMemoryResourceDirectory;
    app()->instance(ResourceDirectory::class, $directory);
    app()->instance(CommandWriteCapability::class, new RegistryCommandWriteCapability(app(OfficeRegistry::class)));

    return $directory;
}

test('PHP and MCP discover the same command versions for each role and mode', function (string $role, string $mode, string $response): void {
    $fixture = discoveryFixtures();
    $entry = new ResourceEntry('memo-1', ResourceType::Text, 'Memo', $mode);
    $directory = bindDiscoveryDirectory();
    $directory->put('61', 'default', 'user/1', $entry, $fixture['roles'][$role]);
    $ctx = new CallContext('61', 'default', 'user/1', 'matrix');
    app()->instance(CallContextResolver::class, new class($ctx) implements CallContextResolver
    {
        public function __construct(private CallContext $ctx) {}

        public function resolve(Request $request): CallContext
        {
            return $this->ctx;
        }
    });
    $expected = $fixture['base'] + $fixture['responses'][$response];
    $caps = app(OfficeCapabilities::class)->forResource($ctx, 'memo-1');
    expect($caps)->toEqual($expected);
    $url = '/api/vaulter-ai/v1/capabilities?resource_id=memo-1';
    $this->getJson($url)->assertOk()->assertExactJson(['data' => $expected]);
    $read = $this->getJson($url.'&schema_for=office.read')->assertOk()->json('data.input_schema');
    expect(json_encode($read))->toContain('text_block')->not->toContain('sheet_');

    $principal = new McpPrincipal($ctx, ['office.read', 'office.draft'], 'issuer', 'user', 'client', 'grant');
    $list = app(ToolCatalog::class)->forResource($principal, 'memo-1');
    $expected['operations'] = array_values(array_diff($expected['operations'], ['office.commit']));
    expect($list['capabilities'])->toEqual($expected);
    $tools = array_column($list['tools'], null, 'name');
    expect($tools)->toHaveKey('office_read')->not->toHaveKey('office_commit')
        ->and(json_encode($tools['office_read']))->not->toContain('sheet_');
    if ($expected['read_only']) {
        expect($tools)->not->toHaveKeys(['office_describe', 'office_prepare']);
        $this->getJson($url.'&schema_for=office.prepare')->assertNotFound();
    } else {
        $prepare = $this->getJson($url.'&schema_for=office.prepare')->assertOk()->json('data.input_schema');
        expect(array_map(fn ($item) => $item['properties']['command']['const'], $prepare['oneOf']))->toEqualCanonicalizing($expected['commands'])
            ->and(json_decode(json_encode($tools['office_prepare']->inputSchema), true))->toEqual($prepare)
            ->and($tools['office_describe']->inputSchema->{'$defs'}->command->enum)->toEqualCanonicalizing($expected['commands']);
    }
})->with(array_map('array_values', discoveryFixtures()['cases']));

test('a configured selector or command cannot install a missing adapter in MCP', function (): void {
    $ctx = new CallContext('61', 'default', 'user/1', 'matrix');
    $tools = app(ToolCatalog::class)->forContext($ctx, ['office.read', 'office.draft']);
    $byName = array_column($tools, null, 'name');
    expect(json_encode($byName['office_read']))->not->toContain('sheet_range', 'sheet_table', 'sheet_catalog')
        ->and(json_encode($byName['office_prepare']))->not->toContain('sheet.fill_formula', 'text.replace_exact@9');
});

test('resource-scoped tools/list respects token scopes, human approval and revocation without changing legacy discovery', function (): void {
    $fixture = new McpTestFixture($this->app);
    $ctx = new CallContext('61', 'default', 'user/1', 'matrix');
    $fixture->registerPrincipal('draft', 'grant-draft', $ctx, ['office.read', 'office.draft']);
    $fixture->registerPrincipal('read', 'grant-read', $ctx, ['office.read']);
    $directory = bindDiscoveryDirectory();
    $directory->put('61', 'default', 'user/1', new ResourceEntry('memo-1', ResourceType::Text, 'Memo', 'snapshot'), ['view', 'comment']);
    $list = function (string $token, array $metadata = []) {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 17,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                ...$metadata,
            ]],
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/mcp/office', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/list',
            'HTTP_ORIGIN' => 'https://app.example.test',
        ], $body);
    };
    $meta = ['com.axiomasoft/officeResourceId' => 'memo-1'];
    $key = 'com.axiomasoft/officeCapabilities';
    $list('draft')->assertOk()->assertJsonMissingPath('result._meta');
    $draft = $list('draft', $meta)->assertOk();
    $caps = $draft->json('result._meta')[$key] ?? null;
    expect($caps['commands'] ?? null)->toBe(['text.add_comment@1'])
        ->and($caps['approval'])->toBe('human')
        ->and($caps['command_permissions'])->toBe(['text.add_comment@1' => 'comment'])
        ->and($caps['operations'])->not->toContain('office.commit')
        ->and(array_column($draft->json('result.tools'), 'name'))->toContain('office_prepare')->not->toContain('office_commit');

    $read = $list('read', $meta)->assertOk();
    expect($read->json('result._meta')[$key]['unavailable_reason'])->toBe('draft_unavailable')
        ->and($read->json('result._meta')[$key]['commands'])->toBe([])
        ->and(array_column($read->json('result.tools'), 'name'))->toBe(['office_read']);
    config()->set('vaulter-ai.profiles.matrix.approval', 'automatic');
    $automatic = $list('draft', $meta)->assertOk();
    expect(array_column($automatic->json('result.tools'), 'name'))->toBe(['office_read'])
        ->and($automatic->json('result._meta')[$key]['unavailable_reason'])->toBe('draft_unavailable');
    $list('draft', ['com.axiomasoft/officeResourceId' => null])->assertStatus(400);
    $directory->revoke('61', 'default', 'user/1', 'memo-1');
    $list('draft', $meta)->assertStatus(400)->assertJsonMissingPath('result');
});

test('a legacy MCP call can still read Documents when a profile only names unavailable commands', function (): void {
    $fixture = new McpTestFixture($this->app);
    $id = $fixture->office->node->id;
    $principal = $fixture->principals['grant-a'];
    config()->set('vaulter-ai.profiles.documents.commands', ['text.replace_exact@9', 'sheet.fill_formula@2']);
    config()->set('vaulter-ai.profiles.documents.additional_read_selectors', ['sheet_range', 'future_selector']);

    $catalog = app(ToolCatalog::class);
    $legacy = array_column($catalog->forPrincipal($principal), 'name');
    expect($legacy)->toContain('office_read')->not->toContain('office_prepare', 'office_describe');
    $caps = $catalog->forResource($principal, $id)['capabilities'];
    expect($caps['commands'])->toBe([])
        ->and($caps['unavailable_reason'])->toBe('no_supported_commands')
        ->and($caps['selectors'])->toBe(['text_outline', 'text_block']);
    $reply = app(CallTool::class)->handle($principal, 'office_read', (object) [
        'resource_id' => $id,
        'selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'],
    ]);
    expect($reply->isError)->toBeFalse()
        ->and($reply->structuredContent->result->data->block_id)->toBe('p42')
        ->and($reply->structuredContent->result->data->segments[1]->text)->toBe('15');
});

test('AI01 MCP ToolCatalog normalizes office.read and office_read identically', function (): void {
    $fixture = new McpTestFixture($this->app);
    $principal = $fixture->principals['grant-a'];
    $catalog = app(ToolCatalog::class);
    expect($catalog->findForPrincipal($principal, 'office.read')?->name)
        ->toBe($catalog->findForPrincipal($principal, 'office_read')?->name);
});
