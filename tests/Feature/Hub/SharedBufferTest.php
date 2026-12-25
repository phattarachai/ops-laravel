<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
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
        ->and(new RedisSharedStore()->takeDropped('shop'))->count->toBe(100 - $kept)->from->toEqual($this->minute)->to->toEqual($this->minute)
        ->and(new RedisSharedStore()->takeDropped('shop')->count)->toBe(0);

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

it('writes on after Redis closed the connection of a long-lived process', function (): void {
    $buffer = new RedisSharedBuffer('shop');
    $buffer->add('run', $this->minute, [], members: ['before']);
    Redis::connection()->client()->rawCommand('CLIENT', 'KILL', 'ID', (string) SharedConnection::open()->client()->client('ID'));

    $buffer->add('run', $this->minute, [], members: ['after']);

    expect($buffer->read('run', $this->minute)->members)->toEqualCanonicalizing(['before', 'after']);
})->skip(! extension_loaded('redis'), 'Needs phpredis.');

it('gives a Redis that accepts and never answers no second try', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    config(['database.redis.default' => ['host' => '127.0.0.1', 'port' => (int) Str::afterLast(stream_socket_get_name($server, false), ':'), 'database' => 0], 'ops.shared.timeout_seconds' => 0.2]);
    Redis::purge('ops_shared');
    SharedConnection::register();
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');
    $startedAt = hrtime(true);

    expect(fn () => new RedisSharedBuffer('shop')->add('req', $this->minute, ['a#c' => 1]))->toThrow(Exception::class)
        ->and((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(0.7);
});

it('tells the hub how many writes it could not send, and when', function (): void {
    $buffer = new RedisSharedBuffer('shop', backOffSeconds: 0.2);
    $working = config('database.redis.ops_shared');
    $use = function (array $connection): void {
        config(['database.redis.ops_shared' => $connection]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    };

    $use([...$working, 'host' => '127.0.0.1', 'port' => 1]);
    rescue(fn () => $buffer->add('run', $this->minute, [], members: ['lost']), report: false);
    $buffer->add('run', $this->minute->addMinute(), [], members: ['lost too']);
    $use($working);
    usleep(250_000);
    $buffer->add('run', $this->minute->addMinutes(2), [], members: ['kept']);

    expect(new RedisSharedStore()->takeDropped('shop'))->count->toBe(2)
        ->from->toEqual($this->minute)
        ->to->toEqual($this->minute->addMinute());
});

it('never hands its short timeouts to the app through a pooled connection', function (): void {
    $connector = new class extends PhpRedisConnector
    {
        public array $used = [];

        protected function createClient(array $config): \Redis
        {
            $this->used = $config;

            return new \Redis;
        }
    };

    $connector->connect(SharedConnection::from(config('database.redis.default')), ['persistent' => true, 'read_timeout' => 60, 'timeout' => 60, 'max_retries' => 3, 'prefix' => 'shop_']);

    expect($connector->used)->toMatchArray(['persistent' => false, 'read_timeout' => 0.5, 'timeout' => 0.5, 'max_retries' => 0, 'prefix' => $this->prefix]);
})->skip(! extension_loaded('redis'), 'Needs phpredis.');

it('lets the count of dropped writes and the register of apps expire', function (): void {
    new RedisSharedBuffer('shop', maxBytes: 0)->add('run', $this->minute, [], members: ['dropped']);
    new RedisSharedStore()->beat('shop', ['name' => 'Shop']);

    $ttl = fn (string $key): int => (int) SharedConnection::script("return redis.call('TTL', KEYS[1])", [$key]);

    expect($ttl('{shop}:dropped'))->toBeGreaterThan(0)
        ->and($ttl('apps'))->toBeGreaterThan(0);
});

it('remembers the last drain until something empties the database', function (): void {
    $store = new RedisSharedStore;

    expect($store->lastDrain())->toBeNull();

    $store->markDrain($this->minute);

    expect($store->lastDrain()?->getTimestamp())->toBe($this->minute->getTimestamp());
});
