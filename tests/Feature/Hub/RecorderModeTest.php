<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\Recorders\SharedScheduleRecorder;
use Phattarachai\OpsLaravel\Support\OpsContext;
use Phattarachai\OpsLaravel\Tests\Fixtures\RecordedJob;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->bootAs('recorder', 'shop');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10'));
});

/** @return list<array<string, mixed>> */
function buffered(string $stream): array
{
    return array_map(fn (string $member): array => json_decode($member, true), app(MinuteBuffer::class)->read($stream, now())->members);
}

it('has no dashboard, no tables and only ops:report on its scheduler', function (): void {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => trim((string) strstr((string) $event->command, 'ops:')))->all();

    expect(Route::has('ops.overview'))->toBeFalse()
        ->and($commands)->toBe(['ops:report'])
        ->and(collect(app('migrator')->paths())->filter(fn (string $path): bool => str_contains($path, 'ops-laravel')))->toBeEmpty()
        ->and(array_keys(Artisan::all()))->toContain('ops:report')->not->toContain('ops:rollup', 'ops:alerts', 'ops:prune');
});

it('records requests, jobs, schedule runs, probes and deploys without a query', function (): void {
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    Route::get('hello', fn (): string => 'hi');
    $task = app(Schedule::class)->command('inspire')->hourly();

    $this->get('hello')->assertOk();
    RecordedJob::dispatch();
    event(new ScheduledTaskStarting($task));
    $task->exitCode = 0;
    event(new ScheduledTaskFinished($task, 0.1));
    Ops::probe('disk.free', '/', ProbeLevel::Warning, 9.5, 'Low');
    $this->artisan('ops:deploy', ['release' => 'v2'])->assertSuccessful();
    $this->artisan('ops:report')->assertSuccessful();

    expect($queries)->toBe(0)
        ->and(app(MinuteBuffer::class)->read('req', now())->isEmpty())->toBeFalse()
        ->and(buffered('job'))->toHaveCount(1)
        ->and(array_column(buffered('run'), 'status'))->toEqualCanonicalizing(['running', 'success'])
        ->and(array_unique(array_column(buffered('run'), 'uid')))->toHaveCount(1)
        ->and(buffered('prb')[0])->toMatchArray(['signal' => 'disk.free', 'level' => 'warning'])
        ->and(buffered('dep')[0]['release'])->toBe('v2');
});

it('tells the hub what it schedules, leaving out its own report', function (): void {
    app(Schedule::class)->command('inspire')->dailyAt('02:00')->timezone('Asia/Bangkok');

    $this->artisan('ops:report')->assertSuccessful();

    expect(app(SharedStore::class)->beats()['shop'])
        ->seen_ms->toBe((int) now()->getTimestampMs())
        ->environment->toBe('testing')
        ->schedule->toBe([['task' => 'inspire', 'expression' => '0 2 * * *', 'timezone' => 'Asia/Bangkok', 'silenced' => false]]);
});

it('keeps reporting while in maintenance, and says so', function (): void {
    expect(app(Schedule::class)->events()[0]->runsInMaintenanceMode())->toBeTrue();

    $this->artisan('ops:report')->assertSuccessful();
    expect(app(SharedStore::class)->beats()['shop']['maintenance'])->toBeFalse();
});

it('tells the hub since when it runs a release', function (): void {
    config(['ops.release' => 'v1']);
    $this->artisan('ops:report')->assertSuccessful();
    $since = fn (): int => app(SharedStore::class)->beats()['shop']['release_ms'];
    $first = $since();

    $this->travel(5)->minutes();
    $this->artisan('ops:report')->assertSuccessful();
    expect($since())->toBe($first);

    config(['ops.release' => 'v2']);
    $this->artisan('ops:report')->assertSuccessful();
    expect($since())->toBe((int) now()->getTimestampMs());
});

it('does not record its own report as a schedule run', function (): void {
    event(new ScheduledTaskStarting(app(Schedule::class)->events()[0]));

    expect(buffered('run'))->toBeEmpty();
});

it('hands the run id to the process a command task runs in, and takes it back after', function (): void {
    $task = app(Schedule::class)->command('inspire')->hourly();
    $child = fn (): string => tap(Process::fromShellCommandline('printf %s "$OPS_SCHEDULE_RUN_UID"'))->mustRun()->getOutput();

    event(new ScheduledTaskStarting($task));
    $uid = buffered('run')[0]['uid'];

    expect($child())->toBe($uid);

    OpsContext::stampOrigin('console');
    event(new CommandStarting('inspire', new ArrayInput([]), new NullOutput));
    RecordedJob::dispatch();

    expect(OpsContext::origin())->toBe('schedule')
        ->and(buffered('job')[0]['schedule_run_uid'])->toBe($uid);

    $task->exitCode = 0;
    event(new ScheduledTaskFinished($task, 0.1));

    expect($child())->toBe('')
        ->and(getenv(SharedScheduleRecorder::RUN_VARIABLE))->toBeFalse();
});

it('reports the end of a background run from the process that sees it end', function (): void {
    $task = app(Schedule::class)->command('inspire')->hourly()->runInBackground();

    event(new ScheduledTaskStarting($task));
    $started = buffered('run')[0];
    event(new ScheduledTaskFinished($task, 0.01));

    expect(buffered('run'))->toBe([$started]);

    // The schedule:finish process, two minutes on, with the environment the task was launched with.
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:17:10'));
    putenv(SharedScheduleRecorder::RUN_VARIABLE.'='.$started['uid']);
    $task->exitCode = 1;

    try {
        event(new ScheduledBackgroundTaskFinished($task));
    } finally {
        putenv(SharedScheduleRecorder::RUN_VARIABLE);
    }

    expect(buffered('run'))->toHaveCount(1)
        ->and(buffered('run')[0])->toMatchArray([...$started, 'status' => 'failed', 'exit_code' => 1, 'duration_ms' => 120_000]);
});

it('records nothing and says why without a usable app key', function (?string $key): void {
    $this->bootAs('recorder', $key);
    RecordedJob::dispatch();

    expect(Ops::recording())->toBeFalse()
        ->and(buffered('job'))->toBeEmpty();

    $this->artisan('ops:report')->expectsOutputToContain('Set OPS_APP')->assertFailed();
})->with(['missing' => [null], 'reserved' => ['all'], 'not a slug' => ['My Shop']]);

it('never lets a broken shared Redis into the app', function (): void {
    $this->bootAs('recorder', 'shop', ['ops.buffer.driver' => 'redis', 'database.redis.default' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0]]);
    Route::get('hello', fn (): string => 'hi');

    $this->get('hello')->assertOk();
    RecordedJob::dispatch();
    Ops::probe('disk.free', '/', ProbeLevel::Ok);
    event(new ScheduledTaskStarting(app(Schedule::class)->command('inspire')->hourly()));

    expect(Ops::recording())->toBeTrue();
});
