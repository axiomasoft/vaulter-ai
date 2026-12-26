<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use PDO;
use Pdo\Pgsql;
use SensitiveParameter;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Http\IdlePollBackoff;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;

/**
 * Legacy PostgreSQL LISTEN/NOTIFY (and optional Centrifugo bridge) wakeup transport.
 * Used only when a non-PG transport is not configured.
 */
final class PostgresNotifyWakeupTransport implements WakeupTransport
{
    public function __construct(
        private readonly OfficeDatabase $db,
        private readonly ConfigRepository $config,
        private readonly HttpFactory $http,
    ) {}

    public function publish(string $sessionId): void
    {
        $channel = WakeupChannel::forSession($this->db, $sessionId);
        if ($this->db->driver() === 'pgsql') {
            $this->db->connection()->statement('SELECT pg_notify(?, ?)', [$channel, '']);
        }
        $broker = $this->broker();
        if ($broker !== null) {
            $this->db->afterCommit(function () use ($broker, $channel): void {
                try {
                    $this->http->createPendingRequest()->withToken($broker['api_key'], 'apikey')->timeout(1)
                        ->withoutRedirecting()->post($broker['url'].'/api/publish', [
                            'channel' => $channel,
                            'data' => ['wake' => true],
                        ]);
                } catch (ConnectionException) {
                    // The database event remains available by cursor on reconnect.
                }
            });
        }
    }

    /** @return Closure(int): bool */
    public function subscribe(string $sessionId): Closure
    {
        $channel = WakeupChannel::forSession($this->db, $sessionId);
        $broker = $this->broker();
        $wait = $broker === null ? null : $this->centrifugo($broker, $channel);
        if ($wait !== null) {
            return $wait;
        }
        if ($this->db->driver() === 'sqlite') {
            $backoff = new IdlePollBackoff;

            return static function (int $timeout) use ($backoff): bool {
                usleep(min($timeout * 1000, $backoff->after(0)));

                return true;
            };
        }
        if ($this->db->driver() !== 'pgsql') {
            throw OfficeException::temporarilyUnavailable();
        }

        // The listener needs a dedicated, session-pinned connection to the writer.
        $config = $this->db->connection()->getConfig();
        if (! is_array($config)) {
            throw OfficeException::temporarilyUnavailable();
        }
        $config['options'] = [PDO::ATTR_PERSISTENT => false] + (is_array($config['options'] ?? null) ? $config['options'] : []);
        $pdo = (new PostgresConnector)->connect($config);
        if (! $pdo instanceof Pgsql) {
            throw OfficeException::temporarilyUnavailable();
        }
        $pdo->exec('LISTEN '.$channel);

        return static fn (int $timeout): bool => $pdo->getNotify(PDO::FETCH_ASSOC, $timeout) !== false;
    }

    /** @return array{url:string,api_key:string,token_secret:string}|null */
    private function broker(): ?array
    {
        $broker = $this->config->get('vaulter-ai.chat.centrifugo');
        if (! is_array($broker)) {
            return null;
        }
        $url = $broker['url'] ?? null;
        $key = $broker['api_key'] ?? null;
        $secret = $broker['token_secret'] ?? null;
        if (! is_string($url) || ! is_string($key) || ! is_string($secret) || $key === '' || strlen($secret) < 32
            || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('~\Ahttps?://~i', $url) !== 1) {
            throw OfficeException::invalidInput('Invalid Centrifugo chat configuration.');
        }

        return ['url' => rtrim($url, '/'), 'api_key' => $key, 'token_secret' => $secret];
    }

    /**
     * @param  array{url:string,api_key:string,token_secret:string}  $broker
     * @return Closure(int): bool|null
     */
    private function centrifugo(#[SensitiveParameter] array $broker, string $channel): ?Closure
    {
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $claims = json_encode(['sub' => $channel, 'exp' => time() + 60, 'channels' => [$channel]], JSON_THROW_ON_ERROR);
        $unsigned = $encode('{"alg":"HS256","typ":"JWT"}').'.'.$encode($claims);
        $token = $unsigned.'.'.$encode(hash_hmac('sha256', $unsigned, $broker['token_secret'], true));

        try {
            $response = $this->http->createPendingRequest()->withOptions(['stream' => true, 'read_timeout' => 2])
                ->connectTimeout(2)->timeout(2)->withoutRedirecting()
                ->post($broker['url'].'/connection/uni_http_stream', ['token' => $token]);
        } catch (ConnectionException) {
            return null;
        }

        $stream = $response->toPsrResponse()->getBody()->detach();
        if (! is_resource($stream)) {
            return null;
        }
        $frame = $response->successful() ? fgets($stream, 8192) : false;
        $connected = is_string($frame) ? json_decode($frame, true) : null;
        $connect = is_array($connected) ? ($connected['connect'] ?? null) : null;
        $version = is_array($connect) ? ($connect['version'] ?? null) : null;
        $subs = is_array($connect) ? ($connect['subs'] ?? null) : null;
        if (! is_string($version) || preg_match('/^v?(\d+\.\d+\.\d+)/', $version, $parts) !== 1
            || version_compare($parts[1], '6.9.0', '<') || ! is_array($subs) || ! isset($subs[$channel])) {
            if (@fclose($stream) === false) {
                throw OfficeException::temporarilyUnavailable();
            }

            return null;
        }
        $buffer = '';

        return static function (int $timeout) use ($stream, $channel, &$buffer): bool {
            $deadline = hrtime(true) + $timeout * 1_000_000;
            do {
                $left = (int) ceil(($deadline - hrtime(true)) / 1000);
                if ($left < 1) {
                    return false;
                }
                stream_set_timeout($stream, intdiv($left, 1000000), $left % 1000000);
                $chunk = fgets($stream, 8192);
                if ($chunk === false && ! feof($stream)) {
                    return false;
                }
                if ($chunk === false || strlen($buffer) + strlen($chunk) >= 8192) {
                    throw OfficeException::temporarilyUnavailable();
                }
                $buffer .= $chunk;
                if (! str_ends_with($buffer, "\n")) {
                    continue;
                }
                $frame = json_decode($buffer, true);
                $buffer = '';
                if (is_array($frame) && ($frame['channel'] ?? null) === $channel && isset($frame['pub'])) {
                    return true;
                }
                if (is_array($frame) && (isset($frame['disconnect']) || isset($frame['unsubscribe']))) {
                    throw OfficeException::temporarilyUnavailable();
                }
            } while (hrtime(true) < $deadline);

            return false;
        };
    }
}
