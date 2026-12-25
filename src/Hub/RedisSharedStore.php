<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;

final class RedisSharedStore implements SharedStore
{
    private const string APPS = 'apps';

    private const string LAST_DRAIN = 'last-drain';

    /** Refreshed by every report, so it only goes when no app has reported for a week. */
    private const int APPS_TTL_SECONDS = 7 * 86400;

    /** Refreshed by every drain. */
    private const int LAST_DRAIN_TTL_SECONDS = 7 * 86400;

    private const string TAKE_DROPPED = <<<'LUA'
        local dropped = redis.call('HMGET', KEYS[1], 'count', 'from', 'to')
        redis.call('DEL', KEYS[1])
        return dropped
        LUA;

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
        SharedConnection::open()->expire(self::APPS, self::APPS_TTL_SECONDS);
    }

    public function lastBeat(string $app): array
    {
        $manifest = json_decode((string) SharedConnection::open()->hGet(self::APPS, $app), true);

        return is_array($manifest) ? $manifest : [];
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

    public function takeDropped(string $app): DroppedWrites
    {
        [$count, $from, $to] = array_pad((array) SharedConnection::script(self::TAKE_DROPPED, [RedisSharedBuffer::droppedKey($app)]), 3, null);

        return new DroppedWrites((int) $count, $this->minute($from), $this->minute($to));
    }

    public function lastDrain(): ?CarbonImmutable
    {
        $timestamp = SharedConnection::open()->get(self::LAST_DRAIN);

        return is_numeric($timestamp) ? CarbonImmutable::createFromTimestamp((int) $timestamp) : null;
    }

    public function markDrain(CarbonImmutable $at): void
    {
        SharedConnection::open()->setEx(self::LAST_DRAIN, self::LAST_DRAIN_TTL_SECONDS, (string) $at->getTimestamp());
    }

    public function forget(string $app): void
    {
        SharedConnection::open()->hDel(self::APPS, $app);
        SharedConnection::open()->del(RedisSharedBuffer::droppedKey($app));
    }

    private function minute(mixed $minute): ?CarbonImmutable
    {
        return is_string($minute) && $minute !== '' ? CarbonImmutable::createFromFormat('!YmdHi', $minute, 'UTC') : null;
    }
}
