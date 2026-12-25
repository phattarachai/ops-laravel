<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use DateTimeInterface;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Buffer\MinuteData;
use Throwable;

/**
 * One app's minute buffer in the shared Redis: the structures RedisMinuteBuffer uses, plus a size
 * estimate. With the hub down nothing drains it, and a Redis that never evicts would then run out
 * of memory for the apps' queues too, so an app at its cap drops telemetry and counts the drops.
 *
 * `sizes` holds bytes per minute and `bytes` their sum, recounted when a minute opens (which also
 * leaves out minutes that expired) and before a write is dropped. Minutes are named in UTC, since
 * each app has its own timezone.
 *
 * A write that failed is not kept, only counted: the next one to succeed tells the hub how many
 * there were and when, which a process that ends first (a php-fpm request, say) never does.
 */
final class RedisSharedBuffer implements MinuteBuffer
{
    /** The minute hash's own size; counters always carry a `#`, so it cannot collide. */
    private const string SIZE_FIELD = '@';

    private const string COUNT_DROPPED = <<<'LUA'
        local function dropped(key, count, from, to, ttl)
            local first, last = redis.call('HGET', key, 'from'), redis.call('HGET', key, 'to')
            redis.call('HINCRBY', key, 'count', count)
            redis.call('HSET', key, 'from', first and first < from and first or from)
            redis.call('HSET', key, 'to', last and last > to and last or to)
            redis.call('EXPIRE', key, ttl)
        end

        LUA;

    private const string REPORT_UNSENT = self::COUNT_DROPPED.'dropped(KEYS[1], ARGV[1], ARGV[2], ARGV[3], ARGV[4])';

    private const string ADD = self::COUNT_DROPPED.<<<'LUA'
        local ttl, max, minute, cutoff = ARGV[1], tonumber(ARGV[2]), ARGV[3], ARGV[4]

        local function recount()
            local total, sizes = 0, redis.call('HGETALL', KEYS[4])
            for i = 1, #sizes, 2 do
                if sizes[i] < cutoff then
                    redis.call('HDEL', KEYS[4], sizes[i])
                else
                    total = total + tonumber(sizes[i + 1])
                end
            end
            redis.call('SET', KEYS[5], total, 'EX', ttl)
            return total
        end

        if tonumber(redis.call('GET', KEYS[5]) or '0') >= max and recount() >= max then
            dropped(KEYS[6], 1, minute, minute, ttl)
            return 0
        end

        local arg, added = 8, 0
        for _ = 1, tonumber(ARGV[5]) do
            if redis.call('HINCRBY', KEYS[1], ARGV[arg], ARGV[arg + 1]) == tonumber(ARGV[arg + 1]) then
                added = added + #ARGV[arg] + 40
            end
            arg = arg + 2
        end
        for _ = 1, tonumber(ARGV[6]) do
            if redis.call('ZADD', KEYS[2], 'GT', ARGV[arg + 1], ARGV[arg]) == 1 then
                added = added + #ARGV[arg] + 90
            end
            arg = arg + 2
        end
        for _ = 1, tonumber(ARGV[7]) do
            if redis.call('SADD', KEYS[3], ARGV[arg]) == 1 then
                added = added + #ARGV[arg] + 60
            end
            arg = arg + 1
        end

        if added > 0 then
            redis.call('HINCRBY', KEYS[1], '@', added)
            redis.call('INCRBY', KEYS[5], added)
            if redis.call('HINCRBY', KEYS[4], minute, added) == added then
                recount()
            end
        end
        for i = 1, 5 do
            redis.call('EXPIRE', KEYS[i], ttl)
        end
        return 1
        LUA;

    private const string FORGET = <<<'LUA'
        local size = tonumber(redis.call('HGET', KEYS[1], '@') or '0')
        redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
        if size > 0 and redis.call('HEXISTS', KEYS[4], ARGV[1]) == 1 then
            if redis.call('HINCRBY', KEYS[4], ARGV[1], -size) <= 0 then
                redis.call('HDEL', KEYS[4], ARGV[1])
            end
            if tonumber(redis.call('GET', KEYS[5]) or '0') >= size then
                redis.call('DECRBY', KEYS[5], size)
            end
        end
        return size
        LUA;

    private float $retryAt = 0.0;

    /** @var array{count: int, from: string, to: string}|null failed writes the hub has not been told about */
    private ?array $unsent = null;

    public function __construct(
        private readonly string $app,
        private readonly int $ttlSeconds = 10800,
        private readonly int $maxBytes = 16 * 1024 * 1024,
        /** After a failed write, how long this instance stops trying: a hung Redis costs one wait. */
        private readonly float $backOffSeconds = 5,
    ) {}

    public static function droppedKey(string $app): string
    {
        return '{'.$app.'}:dropped';
    }

    public function add(string $stream, DateTimeInterface $at, array $increments, array $maxima = [], array $members = []): void
    {
        if (microtime(true) < $this->retryAt) {
            $this->countUnsent($at);

            return;
        }

        $increments = array_filter($increments);

        try {
            SharedConnection::script(self::ADD, $this->keys($stream, $at), [
                $this->ttlSeconds,
                $this->maxBytes,
                $this->minute($at->getTimestamp()),
                $this->minute($at->getTimestamp() - $this->ttlSeconds),
                count($increments),
                count($maxima),
                count($members),
                ...$this->pairs($increments),
                ...$this->pairs($maxima),
                ...$members,
            ]);
        } catch (Throwable $exception) {
            $this->retryAt = microtime(true) + $this->backOffSeconds;
            $this->countUnsent($at);

            throw $exception;
        }

        $this->reportUnsent();
    }

    public function read(string $stream, DateTimeInterface $minute): MinuteData
    {
        [$hash, $maxima, $members] = $this->keys($stream, $minute);
        $redis = SharedConnection::open();
        $fields = array_map(intval(...), (array) $redis->hGetAll($hash));
        unset($fields[self::SIZE_FIELD]);

        return new MinuteData(
            $fields,
            array_map(floatval(...), (array) $redis->zRange($maxima, 0, -1, ['withscores' => true])),
            array_values(array_map(strval(...), (array) $redis->sMembers($members))),
        );
    }

    public function forget(string $stream, DateTimeInterface $minute): void
    {
        SharedConnection::script(self::FORGET, array_slice($this->keys($stream, $minute), 0, 5), [$this->minute($minute->getTimestamp())]);
    }

    private function countUnsent(DateTimeInterface $at): void
    {
        $minute = $this->minute($at->getTimestamp());

        $this->unsent = [
            'count' => ($this->unsent['count'] ?? 0) + 1,
            'from' => min($this->unsent['from'] ?? $minute, $minute),
            'to' => max($this->unsent['to'] ?? $minute, $minute),
        ];
    }

    private function reportUnsent(): void
    {
        if ($this->unsent === null) {
            return;
        }

        SharedConnection::script(self::REPORT_UNSENT, [self::droppedKey($this->app)], [...array_values($this->unsent), $this->ttlSeconds]);
        $this->unsent = null;
    }

    /** @return list<string> the keys the scripts take, in their order */
    private function keys(string $stream, DateTimeInterface $at): array
    {
        $app = '{'.$this->app.'}';
        $base = "{$app}:{$stream}:{$this->minute($at->getTimestamp())}";

        return ["{$base}:h", "{$base}:m", "{$base}:s", "{$app}:sizes", "{$app}:bytes", self::droppedKey($this->app)];
    }

    /**
     * @param  array<string, float|int>  $values
     * @return list<string|int|float>
     */
    private function pairs(array $values): array
    {
        $pairs = [];

        foreach ($values as $key => $value) {
            array_push($pairs, (string) $key, $value);
        }

        return $pairs;
    }

    private function minute(int $timestamp): string
    {
        return gmdate('YmdHi', $timestamp);
    }
}
