<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Config;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\LaravelAi\LaravelOfficeExecutor;
use Vaulter\Ai\LaravelAi\OfficeAgent;
use Vaulter\Ai\LaravelAi\OfficeTool;
use Vaulter\Ai\LaravelAi\OfficeToolSchema;
use Vaulter\Ai\LaravelAi\SchemaCatalogTool;
use Vaulter\Ai\Tests\Support\LaravelAiTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Facades\Vaulter;

uses(LaravelAiTestCase::class);

test('LaravelOfficeExecutor builds all seven normalized tools from one catalog and operates cleanly without AgenTools', function (): void {
    $registry = $this->app->make(OfficeRegistry::class);
    expect($registry->executor('laravel-ai'))->toBeInstanceOf(LaravelOfficeExecutor::class)
        ->and($registry->executor('agentools'))->toBeNull();

    $fixture = new TextCommandFixture($this->app, automatic: true);
    $executor = $this->app->make(LaravelOfficeExecutor::class);
    $tools = $executor->toolsFor($fixture->context);

    expect($tools)->toHaveCount(7);

    $factory = new JsonSchemaTypeFactory;
    $mappedNames = [];
    foreach ($tools as $tool) {
        expect($tool)->toBeInstanceOf(OfficeTool::class);
        $resolvedName = ToolNameResolver::resolve($tool);
        $mappedNames[] = $resolvedName;
        expect(OfficeOperation::fromToolName($resolvedName))->toBe($tool->operation());

        $schema = $tool->schema($factory);
        expect($schema)->toBeArray()->not->toBeEmpty();
        $jsonSchema = JsonSchema::object(static fn (): array => $schema)->toArray();
        expect($jsonSchema['type'] ?? null)->toBe('object')
            ->and($jsonSchema['properties'] ?? null)->toBeArray();
    }

    expect($mappedNames)->toBe([
        'office_search',
        'office_read',
        'office_describe',
        'office_prepare',
        'office_commit',
        'office_status',
        'office_verify',
    ]);

    expect(OfficeOperation::fromToolName('office_unknown'))->toBeNull()
        ->and(OfficeOperation::fromToolName('office.search'))->toBe(OfficeOperation::Search);
});

test('OfficeTool rejects caller-authority injection and dynamically picks up policy revision changes', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: true);
    Config::set('vaulter-ai.profiles.documents', [
        'executor' => 'laravel-ai',
        'provider_connection' => 'office_model',
        'commands' => ['text.replace_exact@1'],
        'approval' => 'automatic',
        'revision' => 'rev-1',
    ]);

    $executor = $this->app->make(LaravelOfficeExecutor::class);
    $tools = [];
    foreach ($executor->toolsFor($fixture->context) as $tool) {
        $tools[$tool->name()] = $tool;
    }

    // Authority injection keys inside tool input are rejected cleanly.
    foreach ([
        ['office_search', ['query' => 'Договор', 'tenant_id' => '999']],
        ['office_read', ['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_outline'], 'effective_subject' => 'user/other']],
        ['office_describe', ['resource_id' => $fixture->node->id, 'command' => 'text.replace_exact@1', 'actor' => 'admin']],
        ['office_prepare', ['resource_id' => $fixture->node->id, 'command' => 'text.replace_exact@1', 'read_token' => 'rt-x', 'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'], 'approval' => 'automatic']],
        ['office_commit', ['resource_id' => $fixture->node->id, 'proposal_id' => '019a0000-0000-7000-8000-000000000001', 'digest' => str_repeat('a', 64), 'policy_revision' => 'rev-override']],
    ] as [$toolName, $args]) {
        $decoded = json_decode($tools[$toolName]->handle(new Request($args)), true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['ok'])->toBeFalse()
            ->and($decoded['error']['code'])->toBe('invalid_input');
    }

    // Read-only revision updates dynamically when HostPolicy config revision changes on the existing executor singleton.
    Config::set('vaulter-ai.profiles.documents', [
        'executor' => 'laravel-ai',
        'provider_connection' => 'office_model',
        'commands' => [],
        'approval' => 'human',
        'revision' => 'rev-2',
    ]);

    $restrictedAgent = $executor->buildAgent($fixture->context);
    expect($restrictedAgent)->toBeInstanceOf(OfficeAgent::class)
        ->and($restrictedAgent->instructions())->toContain('revision rev-2')
        ->and($restrictedAgent->instructions())->toContain('Allowed write commands: none');

    $restrictedTools = [];
    foreach ($restrictedAgent->tools() as $tool) {
        /** @var OfficeTool $tool */
        $restrictedTools[$tool->name()] = $tool;
    }
    $denied = json_decode($restrictedTools['office_describe']->handle(new Request([
        'resource_id' => $fixture->node->id,
        'command' => 'text.replace_exact@1',
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($denied['ok'])->toBeFalse()
        ->and($denied['error']['code'])->toBe('resource_unavailable');

    // Enabling command again under rev-3 restores access.
    Config::set('vaulter-ai.profiles.documents', [
        'executor' => 'laravel-ai',
        'provider_connection' => 'office_model',
        'commands' => ['text.replace_exact@1'],
        'approval' => 'automatic',
        'revision' => 'rev-3',
    ]);

    $reloadedAgent = $executor->buildAgent($fixture->context);
    expect($reloadedAgent->instructions())->toContain('revision rev-3')
        ->and($reloadedAgent->instructions())->toContain('text.replace_exact@1');

    $reloadedTools = [];
    foreach ($reloadedAgent->tools() as $tool) {
        /** @var OfficeTool $tool */
        $reloadedTools[$tool->name()] = $tool;
    }
    $allowed = json_decode($reloadedTools['office_describe']->handle(new Request([
        'resource_id' => $fixture->node->id,
        'command' => 'text.replace_exact@1',
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($allowed['ok'])->toBeTrue()
        ->and($allowed['result']['command'])->toBe('text.replace_exact@1');
});

test('untrusted user prompt instructions cannot widen ACL or reveal hidden documents', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: true);

    // Create a hidden sibling reader/other drive document inaccessible to the active actor.
    $foreignActor = TestActor::query()->create(['name' => 'Secret Owner', 'email' => 'secret@example.test']);
    $foreignDrive = Vaulter::drive($foreignActor)->asSystem('seed-hidden');
    $hiddenNode = Documents::in($foreignDrive)->create('Секретный контракт', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p1'],
            'content' => [['type' => 'text', 'text' => 'TOP SECRET 999']],
        ]],
    ]);

    // Downgrade active actor on own fixture node to reader only.
    $fixture->revoke();
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::READER));

    Config::set('vaulter-ai.profiles.documents', [
        'executor' => 'laravel-ai',
        'provider_connection' => 'office_model',
        'commands' => ['text.replace_exact@1'],
        'approval' => 'automatic',
        'revision' => 'rev-acl',
    ]);
    Config::set('ai.providers.openai.key', 'sk-never-leak-into-agent');

    $executor = $this->app->make(LaravelOfficeExecutor::class);
    $agent = $executor->buildAgent($fixture->context);
    expect($agent->instructions())->not->toContain('sk-never-leak-into-agent')
        ->and($agent->instructions())->toContain('never expand permissions');

    $tools = [];
    foreach ($agent->tools() as $tool) {
        /** @var OfficeTool $tool */
        $tools[$tool->name()] = $tool;
    }

    // Attempt reading hidden foreign resource even with injected tenant/subject keys.
    $readHidden = json_decode($tools['office_read']->handle(new Request([
        'resource_id' => $hiddenNode->id,
        'selector' => ['kind' => 'text_outline'],
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($readHidden['ok'])->toBeFalse()
        ->and($readHidden['error']['code'])->toBe('resource_unavailable');

    // Reader cannot prepare a write on own read-only document.
    $readOwn = json_decode($tools['office_read']->handle(new Request([
        'resource_id' => $fixture->node->id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($readOwn['ok'])->toBeTrue();

    $prepareWrite = json_decode($tools['office_prepare']->handle(new Request([
        'resource_id' => $fixture->node->id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readOwn['result']['read_token'],
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($prepareWrite['ok'])->toBeFalse()
        ->and($prepareWrite['error']['code'])->toBe('resource_unavailable');

    // Neither document was mutated.
    expect(Documents::in($foreignDrive)->content($hiddenNode)->stateVersion)->toBe(1)
        ->and($fixture->snapshot()->stateVersion)->toBe(1);
});

test('office prepare schema lists text.insert_block arguments', function (): void {
    $factory = new JsonSchemaTypeFactory;
    $fields = OfficeToolSchema::forOperation(OfficeOperation::Prepare, $factory);
    $json = (new ObjectSchema($fields))->toSchema();
    $arguments = $json['properties']['arguments'];

    expect($arguments['additionalProperties'])->toBeFalse()
        ->and($arguments['properties'])->toHaveKeys(['anchor_block_id', 'position', 'block_type', 'text', 'level', 'marks', 'block_id']);
});

test('OfficeTool and OfficeToolSchema support json-string mode for read and prepare', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.json_laravel', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1'],
        'model_tool_schema' => 'json-string',
    ]);
    $ctx = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'json_laravel', '1', $fixture->context->driveId, $fixture->context->actor);

    $factory = new JsonSchemaTypeFactory;
    $readFields = OfficeToolSchema::forOperation(OfficeOperation::Read, $factory, modelToolSchema: 'json-string');
    $readJson = (new ObjectSchema($readFields))->toSchema();
    expect(array_keys($readJson['properties']))->toBe(['input_json'])
        ->and($readJson['required'])->toBe(['input_json']);

    $catalogTool = new SchemaCatalogTool(OfficeOperation::Prepare, [$fixture->node->id], ['text.replace_exact@1'], 'json-string');
    $catalogJson = (new ObjectSchema($catalogTool->schema($factory)))->toSchema();
    expect(array_keys($catalogJson['properties']))->toBe(['input_json']);

    $executor = $this->app->make(LaravelOfficeExecutor::class);
    $agent = $executor->buildAgent($ctx);
    $tools = [];
    foreach ($agent->tools() as $tool) {
        /** @var OfficeTool $tool */
        $tools[$tool->name()] = $tool;
    }

    $read = json_decode($tools['office_read']->handle(new Request([
        'input_json' => json_encode([
            'resource_id' => $fixture->node->id,
            'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
        ], JSON_THROW_ON_ERROR),
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($read['ok'])->toBeTrue();

    $prepare = json_decode($tools['office_prepare']->handle(new Request([
        'input_json' => json_encode([
            'resource_id' => $fixture->node->id,
            'command' => 'text.replace_exact@1',
            'read_token' => $read['result']['read_token'],
            'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
        ], JSON_THROW_ON_ERROR),
    ])), true, 512, JSON_THROW_ON_ERROR);
    expect($prepare['ok'])->toBeTrue()
        ->and($prepare['result']['proposal_id'])->toBeString();
});

test('Laravel AI can advertise and prepare human-reviewed comments in each model schema', function (string $mode): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.documents.commands', ['text.add_comment@1', 'text.replace_exact@1']);
    Config::set('vaulter-ai.profiles.documents.model_tool_schema', $mode);
    $id = $fixture->node->id;
    $tools = [];
    foreach (app(LaravelOfficeExecutor::class)->toolsFor($fixture->context, resourceIds: [$id]) as $tool) {
        $tools[$tool->name()] = $tool;
    }
    $factory = new JsonSchemaTypeFactory;
    $prepare = $tools['office_prepare'];
    $catalog = new SchemaCatalogTool(OfficeOperation::Prepare, [$id], ['text.add_comment@1'], $mode);
    foreach ([$prepare, $catalog] as $descriptor) {
        $fields = (new ObjectSchema($descriptor->schema($factory)))->toSchema()['properties'];
        if ($mode === 'native') {
            $arguments = $fields['arguments'];
            expect($arguments['properties'])->toHaveKeys(['body', 'block_id', 'parent_id', 'excerpt', 'citation']);
            if ($descriptor === $catalog) {
                expect($arguments['required'])->toEqualCanonicalizing(['body', 'block_id']);
            } else {
                expect($arguments['required'] ?? [])->not->toContain('body');
            }
        } else {
            expect($fields['input_json']['description'])->toContain('block_id', 'body');
        }
    }

    $request = fn (array $input) => new Request($mode === 'json-string' ? ['input_json' => json_encode($input, JSON_THROW_ON_ERROR)] : $input);
    $read = json_decode($tools['office_read']->handle($request([
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])), true, flags: JSON_THROW_ON_ERROR);
    $input = ['resource_id' => $id, 'command' => 'text.add_comment@1', 'read_token' => $read['result']['read_token']];
    $run = fn (array $args) => json_decode($prepare->handle($request($input + ['arguments' => $args])), true, flags: JSON_THROW_ON_ERROR);
    expect($run(['block_id' => 'p42'])['error']['code'])->toBe('invalid_input');
    $reply = $run(['block_id' => 'p42', 'body' => 'Hello']);
    expect($reply['ok'])->toBeTrue()
        ->and($reply['result']['approval'])->toBe('human')
        ->and($reply['result']['proposal_id'])->toBeString()
        ->and($fixture->snapshot()->stateVersion)->toBe(1);
})->with(['native', 'json-string']);

test('a scoped Laravel AI tool for a commenter only describes and prepares comments', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.documents.commands', ['text.replace_exact@1', 'text.add_comment@1']);
    $actor = TestActor::query()->create(['name' => 'Commenter', 'email' => 'commenter@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::COMMENTER));
    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), driveId: $fixture->context->driveId, actor: $actor);
    $id = $fixture->node->id;
    $tools = [];
    foreach (app(LaravelOfficeExecutor::class)->toolsFor($ctx, resourceIds: [$id]) as $tool) {
        $tools[$tool->name()] = $tool;
    }
    foreach (['office_describe', 'office_prepare'] as $name) {
        $tool = $tools[$name];
        expect($tool->description())->toContain('text.add_comment@1')->not->toContain('text.replace_exact@1');
        $fields = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema()['properties'];
        expect($fields['command']['enum'])->toBe(['text.add_comment@1']);
    }
    expect($fields['arguments']['required'])->toEqualCanonicalizing(['block_id', 'body']);
    $read = json_decode($tools['office_read']->handle(new Request([
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])), true, flags: JSON_THROW_ON_ERROR);
    $result = json_decode($tools['office_prepare']->handle(new Request([
        'resource_id' => $id,
        'command' => 'text.add_comment@1',
        'read_token' => $read['result']['read_token'],
        'arguments' => ['block_id' => 'p42', 'body' => 'Hello'],
    ])), true, flags: JSON_THROW_ON_ERROR);
    expect($result['ok'])->toBeTrue();
});

test('a resource-bound executor excludes search and refuses an out-of-scope document before reading', function (): void {
    $text = new TextCommandFixture($this->app);
    $tools = [];
    foreach (app(LaravelOfficeExecutor::class)->toolsFor($text->context, resourceIds: ['another-document']) as $tool) {
        $tools[$tool->name()] = $tool;
    }
    expect($tools)->not->toHaveKeys(['office_search', 'office_prepare']);
    $reply = json_decode($tools['office_read']->handle(new Request([
        'resource_id' => $text->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])), true, flags: JSON_THROW_ON_ERROR);
    expect($reply['error']['code'])->toBe('resource_unavailable');
});

test('AI01 LaravelOfficeExecutor catalogVersion changes across policy revisions', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: true);
    Config::set('vaulter-ai.profiles.documents.revision', 'rev-1');
    $executor = $this->app->make(LaravelOfficeExecutor::class);
    $v1 = $executor->catalogVersion($fixture->context, resourceIds: [$fixture->node->id]);
    Config::set('vaulter-ai.profiles.documents.revision', 'rev-2');
    $v2 = $executor->catalogVersion($fixture->context, resourceIds: [$fixture->node->id]);
    expect($v1)->not->toBe($v2);
});

test('OfficeToolSchema includes add alongside subtract and projects active selectors and resource types', function (): void {
    $factory = new JsonSchemaTypeFactory;
    $prepareSchema = (new ObjectSchema(OfficeToolSchema::forOperation(OfficeOperation::Prepare, $factory)))->toSchema();
    $opEnum = $prepareSchema['properties']['arguments']['properties']['expression']['properties']['op']['enum'] ?? [];
    expect($opEnum)->toEqualCanonicalizing(['subtract', 'add']);

    $searchSchema = (new ObjectSchema(OfficeToolSchema::forOperation(OfficeOperation::Search, $factory)))->toSchema();
    expect($searchSchema['properties']['resource_type']['enum'] ?? [])->toContain('text', 'sheet', 'pdf', 'html', 'slides', 'board', 'mail', 'cloud');

    $readSchema = (new ObjectSchema(OfficeToolSchema::forOperation(OfficeOperation::Read, $factory)))->toSchema();
    expect($readSchema['properties']['selector']['properties']['kind']['enum'] ?? [])
        ->toContain('pdf_page', 'html_section', 'slides_outline', 'board_outline', 'mail_folder_list', 'cloud_folder_tree');
});
