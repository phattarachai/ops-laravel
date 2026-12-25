<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Redis connection recorders and hub meet on: the host and credentials of one of the app's own
 * connections, but with the database, key prefix and value encoding fixed here. Each app has its
 * own `database.redis.options.prefix` and often its own database number, so sharing a connection
 * by name alone would leave every app writing where the hub never looks.
 */
final class SharedConnection
{
    public const string NAME = 'ops_shared';

    /** How phpredis words a connection the server had already closed. */
    private const array LOST_MESSAGES = ['went away', 'Connection lost', 'Connection closed', 'Connection reset', 'Broken pipe', 'socket', 'read error'];

    public static function register(): void
    {
        $base = config('database.redis.'.config('ops.shared.connection', 'default'));

        if (is_array($base)) {
            config(['database.redis.'.self::NAME => self::from($base)]);
        }
    }

    public static function open(): Connection
    {
        return Redis::connection(self::NAME);
    }

    /**
     * Run a script, once more on a new connection if Redis had closed this one: a long-lived worker
     * finds that out only by writing, and Laravel reconnects but leaves the lost write to the caller.
     * One that failed by timing out is not tried again, since it would only wait twice. If only the
     * answer was lost, the second try counts the write again: rare, and one write.
     *
     * @param  list<string>  $keys
     * @param  list<string|int|float>  $arguments
     */
    public static function script(string $script, array $keys, array $arguments = []): mixed
    {
        $startedAt = hrtime(true);

        try {
            return self::evaluate($script, $keys, $arguments);
        } catch (Throwable $exception) {
            $hasTimedOut = (hrtime(true) - $startedAt) / 1e9 >= self::timeout() / 2;

            if ($hasTimedOut || ! Str::contains($exception->getMessage(), self::LOST_MESSAGES)) {
                throw $exception;
            }

            return self::evaluate($script, $keys, $arguments);
        }
    }

    /** Redis itself failed, not what was made of its answer. */
    public static function isRedisFailure(Throwable $exception): bool
    {
        return is_a($exception, 'RedisException') || is_a($exception, 'Predis\PredisException');
    }

    /**
     * `database.redis.options` applies to every connection and wins over a connection's own keys, so
     * what must hold is repeated in `options`. Above all `persistent`: a pooled socket would go back
     * to the app with these short timeouts on it.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public static function from(array $base): array
    {
        $database = (int) config('ops.shared.database', 0);
        $prefix = (string) config('ops.shared.prefix', 'ops-shared:');
        $fixed = ['prefix' => $prefix, 'persistent' => false, 'timeout' => self::timeout(), 'read_timeout' => self::timeout(), 'max_retries' => 0];

        return [
            ...$base,
            'url' => self::withDatabase($base['url'] ?? null, $database),
            'database' => $database,
            ...$fixed,
            'read_write_timeout' => self::timeout(),
            'options' => [...Arr::wrap($base['options'] ?? []), ...$fixed, 'serializer' => 0, 'compression' => 0],
        ];
    }

    /**
     * phpredis and Predis take a script's keys and arguments in a different shape.
     *
     * @param  list<string>  $keys
     * @param  list<string|int|float>  $arguments
     */
    private static function evaluate(string $script, array $keys, array $arguments): mixed
    {
        $connection = self::open();

        return $connection instanceof PhpRedisConnection
            ? $connection->eval($script, count($keys), ...$keys, ...$arguments)
            : $connection->command('eval', [$script, count($keys), ...$keys, ...$arguments]);
    }

    private static function timeout(): float
    {
        return (float) config('ops.shared.timeout_seconds', 0.5);
    }

    /** A database in the URL's path would win over the `database` key. */
    private static function withDatabase(mixed $url, int $database): ?string
    {
        return is_string($url) && $url !== ''
            ? preg_replace('~^([a-z]+://[^/?]*)(/[^?]*)?~i', "\${1}/{$database}", $url)
            : null;
    }
}
