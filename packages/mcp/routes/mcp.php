<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Ai\Mcp\Http\McpController;

Route::get('/.well-known/oauth-protected-resource/mcp/office', [McpController::class, 'metadata'])
    ->name('vaulter-ai-mcp.metadata');

Route::post('/mcp/office', [McpController::class, 'handle'])
    ->name('vaulter-ai-mcp.endpoint');

Route::get('/mcp/office', [McpController::class, 'methodNotAllowed']);
