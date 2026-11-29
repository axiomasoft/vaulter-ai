<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class SettleResponseBarrier
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->input('kind') !== 'commit' || ! $response instanceof JsonResponse || ! $response->isSuccessful()) {
            return $response;
        }
        $result = $response->getData(true);
        if (($result['state'] ?? null) !== 'committed' || ! Str::isUuid($result['receipt_id'] ?? null)) {
            return $response;
        }

        $ipc = (string) config('stand.settle_ipc');
        $arm = $ipc.'/arm.json';
        if (! is_file($arm)) {
            return $response;
        }
        $armed = json_decode((string) file_get_contents($arm), true, flags: JSON_THROW_ON_ERROR);
        if (($armed['run_id'] ?? null) !== config('stand.run_id')
            || ($armed['command_id'] ?? null) !== $result['command_id']) {
            return $response;
        }
        if (! @rename($arm, $ipc.'/consumed.json')) {
            return $response;
        }

        // A separate primary connection must see the command after the controller transaction.
        $primary = DB::connection();
        $observer = DB::build(['name' => 'settle_observer'] + $primary->getConfig());
        try {
            $receipt = $observer->table('v_collaboration_commands')->useWritePdo()
                ->where('id', $request->input('id'))
                ->where('proposal_id', $armed['proposal_id'])
                ->where('command_id', $armed['command_id'])
                ->where('state', 'committed')
                ->value('receipt_id');
        } finally {
            $observer->disconnect();
        }
        if ($receipt !== $result['receipt_id']) {
            throw new RuntimeException('Settle response reached the barrier before durable commit.');
        }
        $marker = json_encode([
            'settle_committed_response_dropped' => 1,
            'receipt_sha256' => hash('sha256', $receipt),
        ], JSON_THROW_ON_ERROR);
        if (file_put_contents($ipc.'/marker.tmp', $marker, LOCK_EX) === false || ! rename($ipc.'/marker.tmp', $ipc.'/marker.json')) {
            throw new RuntimeException('Could not publish the settle barrier marker.');
        }

        $deadline = hrtime(true) + 25_000_000_000;
        while (hrtime(true) < $deadline) {
            clearstatcache(true, $ipc.'/release');
            if (is_file($ipc.'/release')) {
                return response('', 503);
            }
            usleep(50_000);
        }

        throw new RuntimeException('Timed out waiting for Hub A to stop at the settle barrier.');
    }
}
