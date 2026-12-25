<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Phattarachai\OpsLaravel\Hub\RedisSharedBuffer;
use Phattarachai\OpsLaravel\Hub\RedisSharedStore;
use Phattarachai\OpsLaravel\Hub\SharedConnection;
use Phattarachai\OpsLaravel\Tests\TestCase;

beforeEach(function (): void {
    $this->prefix = 'ops-test-'.bin2hex(random_bytes(4)).':';
    config([
        'database.redis.client' => extension_loaded('redis') ? 'phpredis' : 'predis',
        'ops.shared.prefix' => $this->prefix,
        'ops.shared.database' => TestCase::REDIS_DATABASE,
    ]);
    SharedConnection::register();

    try {
        Redis::connection()->ping();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is not reachable.');
    }

    $this->minute = CarbonImmutable::parse('2026-10-08 10:15:00');
    $this->travelTo($this->minute->addSeconds(10));
});

afterEach(function (): void {
    rescue(fn () => SharedConnection::script("for _, key in ipairs(redis.call('KEYS', KEYS[1] .. '*')) do redis.call('DEL', key) end", ['']), report: false);
});

function sharedValue(string $key): int
{
    return (int) SharedConnection::script("return redis.call('GET', KEYS[1])", [$key]);
}

it('counts, keeps the greater maximum and collects members', function (): void {
    $buffer = new RedisSharedBuffer('shop');
    $buffer->add('req', $this->minute, ['a#c' => 1, 'a#ms' => 40, 'a#zero' => 0], ['a' => 40], ['x']);
    $buffer->add('req', $this->minute->addSeconds(30), ['a#c' => 1, 'a#ms' => 25], ['a' => 25], ['x', 'y']);

    $data = $buffer->read('req', $this->minute);

    expect($data->fields)->toBe(['a#c' => 2, 'a#ms' => 65])
        ->and($data->max('a'))->toBe(40.0)
        ->and(collect($data->members)->sort()->values()->all())->toBe(['x', 'y']);
});

it('drops writes at the cap, counts them, and accepts again once a minute was rolled', function (): void {
    $buffer = new RedisSharedBuffer('shop', maxBytes: 2000);

    foreach (range(1, 100) as $number) {
        $buffer->add('run', $this->minute, [], members: [str_pad((string) $number, 100, 'x')]);
    }

    $kept = count($buffer->read('run', $this->minute)->members);

    expect($kept)->toBeGreaterThan(5)->toBeLessThan(20)
        ->and(sharedValue('{shop}:bytes'))->toBeLessThan(2000 + 200)
        ->and(new RedisSharedStore()->takeDropped('shop'))->toBe(100 - $kept)
        ->and(new RedisSharedStore()->takeDropped('shop'))->toBe(0);

    $buffer->forget('run', $this->minute);
    $buffer->add('run', $this->minute->addMinute(), [], members: ['after']);

    expect($buffer->read('run', $this->minute->addMinute())->members)->toBe(['after']);
});

it('caps each app on its own', function (): void {
    new RedisSharedBuffer('shop', maxBytes: 100)->add('run', $this->minute, [], members: [str_repeat('x', 200)]);
    new RedisSharedBuffer('shop', maxBytes: 100)->add('run', $this->minute, [], members: ['dropped']);
    new RedisSharedBuffer('blog', maxBytes: 100)->add('run', $this->minute, [], members: ['kept']);

    expect(new RedisSharedBuffer('shop')->read('run', $this->minute)->members)->toHaveCount(1)
        ->and(new RedisSharedBuffer('blog')->read('run', $this->minute)->members)->toBe(['kept']);
});

it('stops counting minutes that expired without being rolled', function (): void {
    $buffer = new RedisSharedBuffer('shop', maxBytes: 400);
    $buffer->add('run', $this->minute->subHours(4), [], members: [str_repeat('x', 500)]);
    $buffer->add('run', $this->minute, [], members: ['fresh']);

    expect($buffer->read('run', $this->minute)->members)->toBe(['fresh'])
        ->and(sharedValue('{shop}:bytes'))->toBeLessThan(400);
});

it('gives every buffered key an expiry', function (): void {
    new RedisSharedBuffer('shop', ttlSeconds: 900)->add('req', $this->minute, ['a#c' => 1], ['a' => 1], ['x']);

    $ttls = SharedConnection::script("local ttls = {} for _, key in ipairs(redis.call('KEYS', KEYS[1] .. '*')) do ttls[#ttls + 1] = redis.call('TTL', key) end return ttls", ['']);

    expect($ttls)->toHaveCount(5)->each->toBeBetween(1, 900);
});

it('is found by the hub whatever prefix, database or URL each app uses', function (): void {
    $write = function (array $connection, string $member): void {
        config(['database.redis.default' => [...config('database.redis.default'), ...$connection], 'database.redis.options.prefix' => "{$member}_"]);
        Redis::purge('ops_shared');
        SharedConnection::register();
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        new RedisSharedBuffer('shop')->add('run', $this->minute, [], members: [$member]);
    };

    $write(['database' => 15, 'prefix' => 'shop:'], 'own-prefix');
    $write(['url' => 'redis://127.0.0.1:6379/15', 'database' => 15], 'url-database');

    expect(collect(new RedisSharedBuffer('shop')->read('run', $this->minute)->members)->sort()->values()->all())->toBe(['own-prefix', 'url-database']);
});

it('replaces the database, prefix and encoding of the connection it borrows', function (): void {
    config(['ops.shared.database' => 3]);

    $shared = SharedConnection::from(['url' => 'rediss://user:p%40ss@cache.test:6380/7?x=1', 'host' => 'ignored', 'database' => 7, 'options' => ['prefix' => 'shop_', 'serializer' => 2]]);

    expect($shared)
        ->url->toBe('rediss://user:p%40ss@cache.test:6380/3?x=1')
        ->database->toBe(3)
        ->prefix->toBe($this->prefix)
        ->options->toMatchArray(['prefix' => $this->prefix, 'serializer' => 0])
        ->read_timeout->toBe(0.5);
});

it('stops trying for a few seconds after Redis failed', function (): void {
    config(['database.redis.default' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0]]);
    Redis::purge('ops_shared');
    SharedConnection::register();
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');
    $buffer = new RedisSharedBuffer('shop');

    expect(fn () => $buffer->add('req', $this->minute, ['a#c' => 1]))->toThrow(Exception::class);

    expect(fn () => $buffer->add('req', $this->minute, ['a#c' => 1]))->not->toThrow(Exception::class);

});
