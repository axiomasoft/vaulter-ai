<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Ai\Core\Http\ChatWorkspaceController;
use Vaulter\Ai\Core\Http\ProposalWorkspaceController;
use Vaulter\Ai\Core\Http\RunWorkspaceController;

$prefix = config('vaulter-ai.workspace_prefix', 'office');
$middleware = config('vaulter-ai.workspace_middleware', ['web']);

Route::prefix(is_string($prefix) ? trim($prefix, '/') : 'office')
    ->middleware(is_array($middleware) ? $middleware : ['web'])
    ->group(static function (): void {
        Route::get('/proposals', [ProposalWorkspaceController::class, 'index'])->name('vaulter-ai.workspace.proposals.index');
        Route::get('/proposals/{id}', [ProposalWorkspaceController::class, 'show'])->name('vaulter-ai.workspace.proposals.show');
        Route::post('/proposals/{id}/decision', [ProposalWorkspaceController::class, 'decide'])->name('vaulter-ai.workspace.proposals.decide');
        Route::get('/runs/{id}', [RunWorkspaceController::class, 'show'])->name('vaulter-ai.workspace.runs.show');
        Route::post('/runs/{id}/resume', [RunWorkspaceController::class, 'resume'])->name('vaulter-ai.workspace.runs.resume');
        Route::post('/chat/sessions', [ChatWorkspaceController::class, 'open'])->name('vaulter-ai.workspace.chat.open');
        Route::get('/chat/sessions', [ChatWorkspaceController::class, 'index'])->name('vaulter-ai.workspace.chat.index');
        Route::get('/chat/sessions/{id}', [ChatWorkspaceController::class, 'show'])->name('vaulter-ai.workspace.chat.show');
        Route::patch('/chat/sessions/{id}', [ChatWorkspaceController::class, 'update'])->name('vaulter-ai.workspace.chat.update');
        Route::delete('/chat/sessions/{id}', [ChatWorkspaceController::class, 'destroy'])->name('vaulter-ai.workspace.chat.destroy');
        Route::post('/chat/sessions/{id}/archive', [ChatWorkspaceController::class, 'archive'])->name('vaulter-ai.workspace.chat.archive');
        Route::post('/chat/sessions/{id}/unarchive', [ChatWorkspaceController::class, 'unarchive'])->name('vaulter-ai.workspace.chat.unarchive');
        Route::get('/chat/sessions/{id}/rules', [ChatWorkspaceController::class, 'rulesIndex'])->name('vaulter-ai.workspace.chat.rules.index');
        Route::post('/chat/sessions/{id}/rules', [ChatWorkspaceController::class, 'rulesStore'])->name('vaulter-ai.workspace.chat.rules.store');
        Route::patch('/chat/sessions/{id}/rules/{ruleId}', [ChatWorkspaceController::class, 'rulesUpdate'])->name('vaulter-ai.workspace.chat.rules.update');
        Route::delete('/chat/sessions/{id}/rules/{ruleId}', [ChatWorkspaceController::class, 'rulesDestroy'])->name('vaulter-ai.workspace.chat.rules.destroy');
        Route::post('/chat/sessions/{id}/proposals/{proposalId}/confirm', [ChatWorkspaceController::class, 'confirmProposal'])->name('vaulter-ai.workspace.chat.proposals.confirm');
        Route::post('/chat/sessions/{id}/proposals/{proposalId}/reject', [ChatWorkspaceController::class, 'rejectProposal'])->name('vaulter-ai.workspace.chat.proposals.reject');
        Route::post('/chat/sessions/{id}/messages', [ChatWorkspaceController::class, 'post'])->name('vaulter-ai.workspace.chat.messages');
        Route::get('/chat/sessions/{id}/events', [ChatWorkspaceController::class, 'events'])->name('vaulter-ai.workspace.chat.events');
        Route::post('/chat/sessions/{id}/runs/{runId}/cancel', [ChatWorkspaceController::class, 'cancel'])->name('vaulter-ai.workspace.chat.cancel');
        Route::post('/chat/sessions/{id}/runs/{runId}/retry', [ChatWorkspaceController::class, 'retry'])->name('vaulter-ai.workspace.chat.retry');
    });
