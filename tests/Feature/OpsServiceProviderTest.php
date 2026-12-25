<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Phattarachai\OpsLaravel\OpsServiceProvider;
use Phattarachai\OpsLaravel\Tests\TestCase;

it('boots the service provider', function () {
    expect($this->app->getProvider(OpsServiceProvider::class))->toBeInstanceOf(OpsServiceProvider::class);
});

it('can reach no database but its own', function () {
    expect(array_keys(config('database.connections')))->toBe(['testing'])
        ->and(config('ops.shared.database'))->toBe(TestCase::REDIS_DATABASE)
        ->and(config('database.redis.default.database'))->toBe(TestCase::REDIS_DATABASE)
        ->and(config('database.redis.cache.database'))->toBe(TestCase::REDIS_DATABASE);
});

it('merges the package config defaults', function () {
    expect(config('ops.enabled'))->toBeTrue()
        ->and(config('ops.connection'))->toBeNull()
        ->and(config('ops.path'))->toBe('ops');
});

it('publishes the config under the ops-config tag', function () {
    $published = ServiceProvider::pathsToPublish(OpsServiceProvider::class, 'ops-config');

    expect($published)->toHaveCount(1)
        ->and(array_values($published)[0])->toBe(config_path('ops.php'));
});

it('registers the rollup and prune commands on the scheduler', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode(' ');

    expect($commands)->toContain('ops:rollup')->toContain('ops:prune');
});

it('gives the scheduled commands short mutex expiries so a failed release cannot skip them for a day', function () {
    $expiries = collect(app(Schedule::class)->events())
        ->mapWithKeys(fn ($event) => [trim(strstr($event->command, 'ops:')) => [$event->withoutOverlapping, $event->expiresAt]]);

    expect($expiries->get('ops:rollup'))->toBe([true, 10])
        ->and($expiries->get('ops:alerts'))->toBe([true, 10])
        ->and($expiries->get('ops:prune'))->toBe([true, 120]);
});
