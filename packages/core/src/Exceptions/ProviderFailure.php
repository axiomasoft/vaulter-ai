<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Exceptions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

final class ProviderFailure
{
    /** Null leaves non-HTTP errors to the adapter's own retry policy. */
    public static function retryable(Throwable $failure): ?bool
    {
        // SDKs may wrap the original HTTP exception in a failover exception.
        do {
            if ($failure instanceof ConnectionException) {
                return true;
            }
            if ($failure instanceof RequestException) {
                $status = $failure->response->status();
                if ($status >= 400 && $status < 600) {
                    return in_array($status, [408, 429], true) || $status >= 500;
                }
            }
            $failure = $failure->getPrevious();
        } while ($failure !== null);

        return null;
    }
}
