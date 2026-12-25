<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

function rollupAt(string $time): void
{
    test()->travelTo(CarbonImmutable::parse($time));
    test()->artisan('ops:rollup')->assertSuccessful();
}

function hubAlertsAt(string $time): void
{
    rollupAt($time);
    test()->artisan('ops:alerts')->assertSuccessful();
}

/** Write as a recorder app would, straight into its shared buffer: `['c' => 1]` counters or whole entries. */
function sendFrom(string $app, string $stream, array ...$entries): void
{
    app(SharedStore::class)->buffer($app)->add($stream, now(), [], members: array_map(fn (array $entry): string => (string) json_encode($entry), $entries));
}

/** The heartbeat of a recorder app. */
function beatFrom(string $app, array $manifest = []): void
{
    app(SharedStore::class)->beat($app, ['seen_ms' => (int) now()->getTimestampMs(), 'name' => ucfirst($app), 'environment' => 'testing', 'schedule' => [], ...$manifest]);
}

/** One finished schedule run, as SharedScheduleRecorder sends it. */
function runEntry(string $uid, array $overrides = []): array
{
    return ['uid' => str_pad($uid, 26, '0'), 'task' => 'backup', 'expression' => '0 * * * *', 'status' => 'success', 'started_ms' => (int) now()->getTimestampMs(), 'finished_ms' => (int) now()->getTimestampMs() + 500, 'duration_ms' => 500, ...$overrides];
}

/** Make the database refuse the job runs of one queue, as a column would refuse a value it cannot hold. */
function refuseJobsOn(string $queue): void
{
    DB::statement(DB::getDriverName() === 'sqlite'
        ? "create trigger refuse_jobs before insert on ops_job_runs when new.queue = '{$queue}' begin select raise(abort, 'refused'); end"
        : "alter table ops_job_runs add constraint refuse_jobs check (queue <> '{$queue}')");
}

/** The props of an Inertia page: inertiaProps() is missing in the oldest supported Inertia. */
function pageProps(TestResponse $response, ?string $key = null): mixed
{
    return data_get(AssertableInertia::fromTestResponse($response)->toArray()['props'], $key);
}
