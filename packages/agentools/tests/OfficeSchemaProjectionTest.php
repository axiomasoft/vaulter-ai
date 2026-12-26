<?php

declare(strict_types=1);

use Vaulter\Ai\AgenTools\OfficeToolDescriptorRegistry;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\ModelToolArguments;
use Vaulter\Ai\Core\Protocol\SchemaPatch;
use Vaulter\Ai\Core\Protocol\SchemaPatchRegistry;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Html\Read\HtmlSectionReader;
use Vaulter\Ai\Pdf\Read\PdfPageReader;
use Vaulter\Ai\Slides\Contracts\SlidesSource;
use Vaulter\Ai\Slides\Read\SlidesReader;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('OfficeToolDescriptorRegistry projects WireValidator schemas in native mode and input_json in json-string mode', function (): void {
    $validator = new WireValidator;
    $native = new OfficeToolDescriptorRegistry;
    $readDesc = $native->descriptor('office_read');
    expect($readDesc)->not->toBeNull();

    $schemaObj = json_decode(json_encode($readDesc?->inputSchema, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($schemaObj->type ?? null)->toBe('object')
        ->and($validator->isValidToolArguments((object) [
            'resource_id' => 'book-17',
            'selector' => (object) ['kind' => 'sheet_table', 'sheet_id' => 'budget', 'table_id' => 'monthly', 'columns' => ['expenses']],
        ], $schemaObj))->toBeTrue()
        ->and($validator->isValidToolArguments((object) [
            'resource_id' => 'book-17',
            'selector' => (object) ['kind' => 'sheet_table', 'sheet_id' => 'budget', 'table_id' => 'monthly'],
        ], $schemaObj))->toBeFalse();

    config()->set('vaulter-ai.profiles.json_mode', [
        'executor' => 'agentools',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1'],
        'model_tool_schema' => 'json-string',
    ]);
    $ctx = new CallContext('61', 'default', 'user/1', 'json_mode', '1');
    $jsonRegistry = (new OfficeToolDescriptorRegistry($this->app->make(HostPolicy::class)))->forContext($ctx);

    $jsonRead = $jsonRegistry->descriptor('office_read');
    $jsonPrepare = $jsonRegistry->descriptor('office_prepare');
    $jsonSearch = $jsonRegistry->descriptor('office_search');
    expect($jsonRead?->inputSchema['required'] ?? null)->toBe(['input_json'])
        ->and(array_keys($jsonRead?->inputSchema['properties'] ?? []))->toBe(['input_json'])
        ->and($jsonPrepare?->inputSchema['required'] ?? null)->toBe(['input_json'])
        ->and($jsonSearch?->inputSchema['required'] ?? null)->toBe(['query']);
});

test('ModelToolArguments decodes valid json-string arguments and rejects malformed or oversized payloads', function (): void {
    $validator = new WireValidator;

    $valid = json_encode([
        'input_json' => json_encode([
            'resource_id' => 'book-17',
            'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'E2:E3'],
        ], JSON_THROW_ON_ERROR),
    ], JSON_THROW_ON_ERROR);

    $decoded = ModelToolArguments::decode(
        OfficeOperation::Read,
        'json-string',
        $valid,
        $validator,
        ['sheet_range'],
    );
    expect(json_decode($decoded, true, 512, JSON_THROW_ON_ERROR))->toBe([
        'resource_id' => 'book-17',
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'E2:E3'],
    ]);

    foreach ([
        '[]',
        json_encode(['input_json' => json_encode(['tenantId' => 't2'], JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
        json_encode(['input_json' => '{}', 'extra' => 1], JSON_THROW_ON_ERROR),
        json_encode([
            'input_json' => json_encode([
                'resource_id' => 'book-17',
                'selector' => ['kind' => 'sheet_table', 'sheet_id' => 'budget', 'table_id' => 'monthly'],
            ], JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR),
    ] as $invalid) {
        expect(fn () => ModelToolArguments::decode(OfficeOperation::Read, 'json-string', $invalid, $validator))
            ->toThrow(OfficeException::class);
    }

    $tooLarge = json_encode(['input_json' => str_repeat('a', ModelToolArguments::MAX_BYTES + 1)], JSON_THROW_ON_ERROR);
    try {
        ModelToolArguments::decode(OfficeOperation::Read, 'json-string', $tooLarge, $validator);
        $this->fail('Expected limit_exceeded exception.');
    } catch (OfficeException $e) {
        expect($e->errorCode)->toBe(ErrorCode::LimitExceeded);
    }
});

test('AI01 OfficeToolDescriptorRegistry catalogVersion changes when policy revision changes', function (): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/host-capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
    config()->set('vaulter-ai.profiles.ai01_proj', $fixture['profile']);
    $ctx = new CallContext('61', 'default', 'user/1', 'ai01_proj', '1');
    $registry = (new OfficeToolDescriptorRegistry($this->app->make(HostPolicy::class)))->forContext($ctx);
    $v1 = $registry->catalogVersion($ctx, []);
    config()->set('vaulter-ai.profiles.ai01_proj.revision', 'rev-2');
    $v2 = $registry->catalogVersion($ctx, []);
    expect($v1)->not->toBe($v2);
});

test('OfficeToolDescriptorRegistry enabledFeatures inspects all readers and search_citations with injected WireValidator', function (): void {
    $slidesSource = new class implements SlidesSource
    {
        public function readOutline(CallContext $context, ResourceEntry $resource, ?string $query, ?int $limit, ?string $cursor): ?array
        {
            return null;
        }

        public function readSlide(CallContext $context, ResourceEntry $resource, string $slideId): ?array
        {
            return null;
        }

        public function readNotes(CallContext $context, ResourceEntry $resource, string $slideId): ?array
        {
            return null;
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [];
        }
    };

    $officeRegistry = $this->freshRegistry();
    $officeRegistry->registerReader(new PdfPageReader(static fn (): ?array => null));
    $officeRegistry->registerReader(new HtmlSectionReader(static fn (): ?array => null));
    $officeRegistry->registerReader(new SlidesReader($slidesSource));

    $patches = SchemaPatchRegistry::withBuiltIns();
    $patches->register(new SchemaPatch(
        feature: 'slides',
        path: dirname(__DIR__, 2).'/slides/resources/contracts/office-slides.patch.json',
        resourceType: ResourceType::Slides,
        selectors: ['slides_outline', 'slide_detail', 'slide_notes'],
    ));
    $validator = new WireValidator(patches: $patches);

    config()->set('vaulter-ai.profiles.all_selectors', [
        'executor' => 'agentools',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1'],
        'additional_read_selectors' => ['pdf_page', 'html_section', 'search_citations'],
    ]);

    $ctx = new CallContext('61', 'default', 'user/1', 'all_selectors', '1');
    $descriptors = (new OfficeToolDescriptorRegistry(
        policy: $this->app->make(HostPolicy::class),
        officeRegistry: $officeRegistry,
        validator: $validator,
    ))->forContext($ctx);

    $readSchemaJson = json_encode($descriptors->descriptor('office_read')?->inputSchema, JSON_THROW_ON_ERROR);
    expect($readSchemaJson)
        ->toContain('pdf_page')
        ->toContain('html_section')
        ->toContain('slides_outline')
        ->toContain('slide_detail');
});
