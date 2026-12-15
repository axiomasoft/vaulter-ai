<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\RunCompletionContract;
use Vaulter\Ai\Core\Operations\RunStateReducer;

test('workspace outcomes and actions are computed from one ordered view', function (array $statuses, string $legacy, string $strict): void {
    $reducer = new RunStateReducer;
    $resources = [];
    foreach ($statuses as $i => $status) {
        $resources[] = [
            'resource_id' => (string) ($i + 1),
            'status' => $status,
            'verification' => $status === 'completed' ? ['status' => 'passed', 'mode' => 'at_commit', 'outcome' => 'passed'] : null,
        ];
    }
    foreach ([[RunCompletionContract::legacy(), $legacy], [RunCompletionContract::requireVerified(['1', '2']), $strict]] as [$contract, $expected]) {
        $view = $reducer->project('queued', $contract, $resources);
        expect($view['state'])->toBe($expected)
            ->and($view['can_resume'])->toBe(in_array($expected, ['queued', 'partially_applied', 'reconcile'], true))
            ->and($view['summary']['total_resources'])->toBe(2)
            ->and($view['summary']['confirmed_count'] + $view['summary']['remaining_count'])->toBe(2)
            ->and($view['resources'])->toBe($resources);
    }
})->with([
    [['pending', 'pending'], 'queued', 'reconcile'],
    [['running', 'awaiting_approval'], 'awaiting_approval', 'awaiting_approval'],
    [['completed', 'pending_dispatch'], 'reconcile', 'reconcile'],
    [['completed', 'committed'], 'completed', 'reconcile'],
    [['completed', 'pending'], 'partially_applied', 'reconcile'],
    [['completed', 'unavailable'], 'partially_applied', 'partially_applied'],
    [['conflict', 'failed'], 'rejected', 'rejected'],
    [['completed', 'completed'], 'completed', 'completed'],
]);

test('a stale action cannot survive the final projection or a cancellation', function (): void {
    $view = (new RunStateReducer)->project('completed', null, [['status' => 'pending', 'can_continue' => true]]);
    expect($view['can_resume'])->toBeFalse()
        ->and($view['remaining_steps'][0]['can_continue'])->toBeFalse()
        ->and($view['resources'][0]['can_continue'])->toBeFalse()
        ->and(RunStateReducer::terminal('cancelled'))->toBeTrue();
});

test('a late command observation never reopens a settled run', function (string $stored): void {
    foreach (['running', 'pending_dispatch'] as $status) {
        $resource = ['status' => $status, 'resource_id' => 'doc', 'can_continue' => true];
        $view = (new RunStateReducer)->project($stored, null, [$resource]);
        expect($view['state'])->toBe($stored)
            ->and($view['can_resume'])->toBeFalse()
            ->and($view['remaining_steps'][0]['can_continue'])->toBeFalse()
            ->and($view['resources'][0]['can_continue'])->toBeFalse();
        $strict = (new RunStateReducer)->project($stored, RunCompletionContract::requireVerified(['doc']), [$resource]);
        expect($strict['can_resume'])->toBeFalse()
            ->and($strict['resources'][0]['can_continue'])->toBeFalse();
    }
})->with(['completed', 'rejected', 'cancelled']);
