<?php

declare(strict_types=1);

/**
 * Architectural layering for vaulter-ai.
 *
 *   core ─▶ (no Vaulter host domain, no LLM SDK, no other AI package)
 *   drive ─▶ core, Vaulter\Drive, Vaulter\Configuration
 *   documents ─▶ core, drive, Vaulter\Documents, Vaulter\Drive, Vaulter\Support
 *   sheets ─▶ core, drive, Vaulter\Sheets, Vaulter\Documents, Vaulter\Drive, Vaulter\Support
 *   html, pdf, slides, board, mail, cloud ─▶ core only (host-agnostic SPI adapters)
 *   collaboration ─▶ core, documents, Vaulter\Collaboration
 *   laravel-ai ─▶ core, Laravel\Ai
 *   agentools ─▶ core, AgenTools
 *   mcp ─▶ core only (never depends on host domains or LLM SDKs)
 *
 * Keeping the adapters decoupled from each other and core decoupled from every
 * owner and LLM SDK is what makes the split composer packages installable on
 * their own.
 */
const AI_CORE = 'Vaulter\Ai\Core';
const AI_DRIVE = 'Vaulter\Ai\Drive';
const AI_DOCUMENTS = 'Vaulter\Ai\Documents';
const AI_HTML = 'Vaulter\Ai\Html';
const AI_PDF = 'Vaulter\Ai\Pdf';
const AI_SHEETS = 'Vaulter\Ai\Sheets';
const AI_SLIDES = 'Vaulter\Ai\Slides';
const AI_BOARD = 'Vaulter\Ai\Board';
const AI_MAIL = 'Vaulter\Ai\Mail';
const AI_CLOUD = 'Vaulter\Ai\Cloud';
const AI_COLLABORATION = 'Vaulter\Ai\Collaboration';
const AI_LARAVEL_AI = 'Vaulter\Ai\LaravelAi';
const AI_AGENTOOLS = 'Vaulter\Ai\AgenTools';
const AI_MCP = 'Vaulter\Ai\Mcp';

arch('core does not depend on any owner adapter, LLM SDK, or Vaulter host domain')
    ->expect(AI_CORE)
    ->not->toUse([
        AI_DRIVE,
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
        'Vaulter\Documents',
        'Vaulter\Drive',
        'Vaulter\Sheets',
        'Vaulter\Collaboration',
        'Laravel\Ai',
        'AgenTools',
    ]);

arch('shared Drive resolution depends on neither owner adapter nor other host domains')
    ->expect(AI_DRIVE)
    ->not->toUse([
        AI_DOCUMENTS,
        AI_SHEETS,
        AI_HTML,
        AI_PDF,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
        'Vaulter\Documents',
        'Vaulter\Sheets',
        'Vaulter\Collaboration',
        'Laravel\Ai',
        'AgenTools',
    ]);

arch('documents adapter does not depend on sheets, other domain adapters, collaboration, MCP, or LLM SDKs')
    ->expect(AI_DOCUMENTS)
    ->not->toUse([
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
        'Vaulter\Sheets',
        'Vaulter\Collaboration',
        'Laravel\Ai',
        'AgenTools',
    ]);

arch('sheets adapter does not depend on documents adapter, other domain adapters, collaboration, MCP, or LLM SDKs')
    ->expect(AI_SHEETS)
    ->not->toUse([
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
        'Vaulter\Collaboration',
        'Laravel\Ai',
        'AgenTools',
    ]);

foreach ([
    'html' => AI_HTML,
    'pdf' => AI_PDF,
    'slides' => AI_SLIDES,
    'board' => AI_BOARD,
    'mail' => AI_MAIL,
    'cloud' => AI_CLOUD,
    'mcp' => AI_MCP,
] as $label => $namespace) {
    $forbidden = array_values(array_diff([
        AI_DRIVE,
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
    ], [$namespace]));

    arch("{$label} adapter depends only on core and never on sibling adapters, host domains, or LLM SDKs")
        ->expect($namespace)
        ->not->toUse([
            ...$forbidden,
            'Vaulter\Documents',
            'Vaulter\Drive',
            'Vaulter\Sheets',
            'Vaulter\Collaboration',
            'Laravel\Ai',
            'AgenTools',
        ]);
}

arch('collaboration adapter does not depend on sheets, other domain adapters, MCP, or LLM SDKs')
    ->expect(AI_COLLABORATION)
    ->not->toUse([
        AI_DRIVE,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
        'Vaulter\Sheets',
        'Laravel\Ai',
        'AgenTools',
    ]);

arch('laravel-ai adapter does not depend on AgenTools or domain adapters')
    ->expect(AI_LARAVEL_AI)
    ->not->toUse([
        AI_DRIVE,
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_AGENTOOLS,
        AI_MCP,
        'AgenTools',
    ]);

arch('agentools adapter does not depend on Laravel AI or domain adapters')
    ->expect(AI_AGENTOOLS)
    ->not->toUse([
        AI_DRIVE,
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_MCP,
        'Laravel\Ai',
    ]);

arch('production code never reaches into test namespaces')
    ->expect([
        AI_CORE,
        AI_DRIVE,
        AI_DOCUMENTS,
        AI_HTML,
        AI_PDF,
        AI_SHEETS,
        AI_SLIDES,
        AI_BOARD,
        AI_MAIL,
        AI_CLOUD,
        AI_COLLABORATION,
        AI_LARAVEL_AI,
        AI_AGENTOOLS,
        AI_MCP,
    ])
    ->not->toUse([
        'Vaulter\Ai\Tests',
        'Vaulter\Ai\Core\Tests',
        'Vaulter\Ai\Drive\Tests',
        'Vaulter\Ai\Documents\Tests',
        'Vaulter\Ai\Html\Tests',
        'Vaulter\Ai\Pdf\Tests',
        'Vaulter\Ai\Sheets\Tests',
        'Vaulter\Ai\Slides\Tests',
        'Vaulter\Ai\Board\Tests',
        'Vaulter\Ai\Mail\Tests',
        'Vaulter\Ai\Cloud\Tests',
        'Vaulter\Ai\Collaboration\Tests',
        'Vaulter\Ai\LaravelAi\Tests',
        'Vaulter\Ai\AgenTools\Tests',
        'Vaulter\Ai\Mcp\Tests',
    ]);
