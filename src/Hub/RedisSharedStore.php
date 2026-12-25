<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;

final class RedisSharedStore implements SharedStore
{
    private const string APPS = 'apps';

    /** @var array<string, MinuteBuffer> */
    private array $buffers = [];

    public function __construct(
        private readonly int $ttlSeconds = 10800,
        private readonly int $maxBytes = 16 * 1024 * 1024,
    ) {}

    public function buffer(string $app): MinuteBuffer
    {
        return $this->buffers[$app] ??= new RedisSharedBuffer($app, $this->ttlSeconds, $this->maxBytes);
    }

    public function beat(string $app, array $manifest): void
    {
        SharedConnection::open()->hSet(self::APPS, $app, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function beats(): array
    {
        $beats = [];

        foreach ((array) SharedConnection::open()->hGetAll(self::APPS) as $app => $json) {
            $manifest = json_decode((string) $json, true);

            if (is_array($manifest)) {
                $beats[(string) $app] = $manifest;
            }
        }

        return $beats;
    }

    public function takeDropped(string $app): int
    {
        return (int) SharedConnection::script("local n = redis.call('GET', KEYS[1]) redis.call('DEL', KEYS[1]) return tonumber(n or '0')", [RedisSharedBuffer::droppedKey($app)]);
    }

    public function forget(string $app): void
    {
        SharedConnection::open()->hDel(self::APPS, $app);
        SharedConnection::open()->del(RedisSharedBuffer::droppedKey($app));
    }
}
