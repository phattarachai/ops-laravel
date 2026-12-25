<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Hub\SharedConnection;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Models\Deploy;
use Phattarachai\OpsLaravel\Models\JobRun;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\ProbeState;
use Phattarachai\OpsLaravel\Models\QueueSample;
use Phattarachai\OpsLaravel\Models\RequestRollup;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Models\SignalRollup;
use Phattarachai\OpsLaravel\Support\OpsContext;
use Phattarachai\OpsLaravel\Tests\Fixtures\FaultyStore;
use Phattarachai\OpsLaravel\Tests\Fixtures\RecordedJob;
use Phattarachai\OpsLaravel\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

beforeEach(function (): void {
    $this->bootAs('hub');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10'));
});

/** The request the hub itself just recorded, sent again as if `$app` had served it. */
function copyHubRequestsTo(string $app): void
{
    $data = app(MinuteBuffer::class)->read('req', now());
    app(SharedStore::class)->buffer($app)->add('req', now(), $data->fields, $data->maxima, $data->members);
}

it('keeps the same route in the same minute apart for the hub and two apps', function (): void {
    Route::get('checkout', fn (): string => 'ok')->name('checkout');
    $this->get('checkout')->assertOk();
    copyHubRequestsTo('shop');
    copyHubRequestsTo('blog');
    copyHubRequestsTo('blog');
    beatFrom('shop');
    beatFrom('blog');

    rollupAt('2026-10-08 10:17:02');
    rollupAt('2026-10-08 10:17:30');

    $requests = fn (string $grain): array => RequestRollup::query()->where('grain', $grain)->where('route', 'checkout')->orderBy('app')->pluck('requests', 'app')->all();

    expect($requests('minute'))->toBe(['' => 1, 'blog' => 2, 'shop' => 1])
        ->and($requests('hour'))->toBe(['' => 1, 'blog' => 2, 'shop' => 1]);
});

it('stores runs, jobs, queue depths, probes and deploys under their app', function (): void {
    $uid = str_pad('A', 26, '0');
    $job = ['uuid' => 'j-1', 'job_class' => 'App\Jobs\Sync', 'status' => 'success', 'attempts' => 1, 'started_ms' => (int) now()->getTimestampMs(), 'finished_ms' => (int) now()->getTimestampMs(), 'duration_ms' => 12, 'schedule_run_uid' => $uid];

    foreach (['shop', 'blog'] as $app) {
        beatFrom($app, ['release' => 'v1']);
        sendFrom($app, 'run', runEntry('A', ['status' => 'running']), runEntry('A'));
        sendFrom($app, 'job', $job);
        sendFrom($app, 'que', ['connection' => 'redis', 'queue' => 'default', 'size' => 4]);
        sendFrom($app, 'prb', ['signal' => 'disk.free', 'key' => '/', 'level' => 'critical', 'value' => 2, 'message' => 'Full', 'observed_ms' => (int) now()->getTimestampMs()]);
        sendFrom($app, 'dep', ['release' => 'v2', 'description' => 'Hotfix', 'deployed_ms' => (int) now()->getTimestampMs()]);
    }

    rollupAt('2026-10-08 10:17:02');

    $shopRun = ScheduleRun::query()->where('app', 'shop')->sole();

    expect($shopRun)->status->toBe(ScheduleRunStatus::Success)->duration_ms->toBe(500)
        ->and(ScheduleRun::query()->count())->toBe(2)
        ->and(JobRun::query()->where('app', 'shop')->sole()->schedule_run_id)->toBe($shopRun->id)
        ->and(JobRun::query()->where('app', 'blog')->sole()->schedule_run_id)->not->toBe($shopRun->id)
        ->and(QueueSample::query()->whereIn('app', ['shop', 'blog'])->pluck('size')->all())->toBe([4, 4])
        ->and(ProbeState::query()->where('signal', 'disk.free')->pluck('level', 'app')->all())->toEqual(['shop' => ProbeLevel::Critical, 'blog' => ProbeLevel::Critical])
        ->and(Deploy::query()->where('app', 'shop')->pluck('release')->all())->toEqualCanonicalizing(['v1', 'v2']);
});

it('merges the start and the end of a run sent in different minutes', function (): void {
    beatFrom('shop');
    $start = runEntry('A', ['status' => 'running', 'finished_ms' => null, 'duration_ms' => null]);
    sendFrom('shop', 'run', $start);
    rollupAt('2026-10-08 10:17:02');

    expect(ScheduleRun::query()->sole()->status)->toBe(ScheduleRunStatus::Running);

    sendFrom('shop', 'run', [...$start, 'status' => 'failed', 'exit_code' => 1, 'finished_ms' => $start['started_ms'] + 52_000, 'duration_ms' => 52_000]);
    rollupAt('2026-10-08 10:19:02');

    expect(ScheduleRun::query()->sole())
        ->status->toBe(ScheduleRunStatus::Failed)
        ->exit_code->toBe(1)
        ->duration_ms->toBe(52_000)
        ->started_at->toDateTimeString()->toBe('2026-10-08 10:15:10');
});

it('keeps a high-water mark per app, so one app that fails is retried without holding back the other', function (): void {
    $store = new FaultyStore;
    $this->app->instance(SharedStore::class, $store);
    $store->failingApp = 'shop';
    $store->failingMinute = '10:15';
    beatFrom('shop');
    beatFrom('blog');
    sendFrom('shop', 'run', runEntry('A'));
    sendFrom('blog', 'run', runEntry('B'));
    $marks = fn (): array => MonitoredApp::query()->orderBy('app')->get()->mapWithKeys(fn (MonitoredApp $app): array => [$app->app => $app->rolled_until?->format('H:i')])->all();

    rollupAt('2026-10-08 10:18:02');

    expect($marks())->toBe(['blog' => '10:16', 'shop' => '10:14'])
        ->and(ScheduleRun::query()->pluck('app')->all())->toBe(['blog']);

    $store->failingApp = null;
    rollupAt('2026-10-08 10:19:02');

    expect($marks())->toBe(['blog' => '10:17', 'shop' => '10:17'])
        ->and(ScheduleRun::query()->pluck('app')->all())->toEqualCanonicalizing(['blog', 'shop']);
});

it('gives up on an app for this run after a few failures, leaving its mark where it was', function (): void {
    $store = new FaultyStore;
    $this->app->instance(SharedStore::class, $store);
    beatFrom('shop');
    rollupAt('2026-10-08 10:17:02');

    $store->failingApp = 'shop';
    $store->failingMinute = '*';
    Exceptions::fake();
    rollupAt('2026-10-08 10:46:02');

    Exceptions::assertReportedCount(5);
    expect(MonitoredApp::query()->sole()->rolled_until?->format('H:i'))->toBe('10:15');
});

it('ignores a malformed entry instead of losing the minute', function (): void {
    beatFrom('shop');
    app(SharedStore::class)->buffer('shop')->add('run', now(), [], members: ['not json', '"text"', '{"uid":"X"}']);
    sendFrom('shop', 'run', runEntry('A', ['exception_message' => "nul\0byte"]));
    sendFrom('shop', 'job', ['job_class' => 'App\Jobs\Sync', 'status' => 'nonsense']);

    rollupAt('2026-10-08 10:17:02');

    expect(ScheduleRun::query()->sole()->exception_message)->toBe('nulbyte')
        ->and(JobRun::query()->count())->toBe(0);
});

it('does not let a command run by hand on the hub adopt another app\'s run', function (): void {
    ScheduleRun::query()->create(['app' => 'shop', 'task' => 'inspire', 'expression' => '* * * * *', 'status' => ScheduleRunStatus::Running, 'started_at' => now()]);
    OpsContext::stampOrigin('console');

    event(new CommandStarting('inspire', new ArrayInput([]), new NullOutput));

    expect(OpsContext::origin())->toBe('console')
        ->and(OpsContext::scheduleRunId())->toBeNull();
});

it('takes a real recorder app from its buffer to the tables, through Redis and different prefixes', function (): void {
    $shared = ['ops.buffer.driver' => 'redis', 'ops.shared.prefix' => 'ops-test-'.bin2hex(random_bytes(4)).':', 'ops.shared.database' => TestCase::REDIS_DATABASE];
    $this->bootAs('recorder', 'shop', [...$shared, 'database.redis.options.prefix' => 'shop-']);

    try {
        Redis::connection()->ping();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is not reachable.');
    }

    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10'));
    Route::get('checkout', fn () => abort(403))->name('checkout');
    $this->get('checkout')->assertForbidden();
    RecordedJob::dispatch();
    $this->artisan('ops:report')->assertSuccessful();

    $this->bootAs('hub', null, [...$shared, 'ops.buffer.prefix' => 'ops-test-'.bin2hex(random_bytes(4)), 'database.redis.options.prefix' => 'hub-']);

    try {
        rollupAt('2026-10-08 10:17:02');

        expect(MonitoredApp::query()->sole())->app->toBe('shop')->environment->toBe('testing')
            ->and(RequestRollup::query()->where('grain', 'minute')->sole())->app->toBe('shop')->route->toBe('checkout')->status->toBe(403)
            ->and(JobRun::query()->sole())->app->toBe('shop')->job_class->toBe(RecordedJob::class)
            ->and(SignalRollup::query()->where('signal', 'http.403')->sole()->app)->toBe('shop');
    } finally {
        SharedConnection::script("for _, key in ipairs(redis.call('KEYS', KEYS[1] .. '*')) do redis.call('DEL', key) end", ['']);
    }
});
