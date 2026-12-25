<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Redis;

/**
 * The Redis connection recorders and hub meet on: the host and credentials of one of the app's own
 * connections, but with the database, key prefix and value encoding fixed here. Each app has its
 * own `database.redis.options.prefix` and often its own database number, so sharing a connection
 * by name alone would leave every app writing where the hub never looks.
 */
final class SharedConnection
{
    public const string NAME = 'ops_shared';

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
     * phpredis and Predis take a script's keys and arguments in a different shape.
     *
     * @param  list<string>  $keys
     * @param  list<string|int|float>  $arguments
     */
    public static function script(string $script, array $keys, array $arguments = []): mixed
    {
        $connection = self::open();

        return $connection instanceof PhpRedisConnection
            ? $connection->eval($script, count($keys), ...$keys, ...$arguments)
            : $connection->command('eval', [$script, count($keys), ...$keys, ...$arguments]);
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public static function from(array $base): array
    {
        $database = (int) config('ops.shared.database', 0);
        $prefix = (string) config('ops.shared.prefix', 'ops-shared:');
        $timeout = (float) config('ops.shared.timeout_seconds', 0.5);

        return [
            ...$base,
            'url' => self::withDatabase($base['url'] ?? null, $database),
            'database' => $database,
            'prefix' => $prefix,
            'persistent' => false,
            'timeout' => $timeout,
            'read_timeout' => $timeout,
            'read_write_timeout' => $timeout,
            'max_retries' => 0,
            'options' => [...Arr::wrap($base['options'] ?? []), 'prefix' => $prefix, 'serializer' => 0, 'compression' => 0],
        ];
    }

    /** A database in the URL's path would win over the `database` key. */
    private static function withDatabase(mixed $url, int $database): ?string
    {
        return is_string($url) && $url !== ''
            ? preg_replace('~^([a-z]+://[^/?]*)(/[^?]*)?~i', "\${1}/{$database}", $url)
            : null;
    }
}
