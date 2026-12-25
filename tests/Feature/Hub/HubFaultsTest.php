<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Hub\ArraySharedStore;
use Phattarachai\OpsLaravel\Hub\DroppedWrites;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Models\Deploy;
use Phattarachai\OpsLaravel\Models\JobRun;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\ProbeState;
use Phattarachai\OpsLaravel\Models\QueueSample;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Signals\BuiltInSignals;
use Phattarachai\OpsLaravel\Tests\Fixtures\FaultyStore;
use Phattarachai\OpsLaravel\Ui\Reports\Schedules\ScheduleTimeline;

const HOURLY = ['schedule' => [['task' => 'backup', 'expression' => '0 * * * *', 'timezone' => 'UTC', 'silenced' => false]]];

beforeEach(function (): void {
    $this->bootAs('hub');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10'));
});

function jobEntry(array $overrides = []): array
{
    return ['uuid' => 'j-1', 'job_class' => 'App\Jobs\Sync', 'queue' => 'default', 'status' => 'success', 'started_ms' => (int) now()->getTimestampMs(), ...$overrides];
}

function faultyStore(): FaultyStore
{
    return tap(new FaultyStore, fn (FaultyStore $store) => app()->instance(SharedStore::class, $store));
}

function mark(string $app = 'shop'): ?string
{
    return MonitoredApp::query()->where('app', $app)->sole()->rolled_until?->format('H:i');
}

function probe(string $signal, string $key, string $app = 'shop'): ?ProbeState
{
    return ProbeState::query()->where('app', $app)->where('signal', $signal)->where('key', $key)->first();
}

/** Every hour from `$from` to `$to` the app reports and runs its hourly task, with or without the hub running. */
function runHourly(int $from, int $to, bool $rollup): void
{
    foreach (range($from, $to) as $hour) {
        test()->travelTo(CarbonImmutable::parse('2026-10-08 00:00:20')->addHours($hour));
        beatFrom('shop', HOURLY);
        sendFrom('shop', 'run', runEntry("R{$hour}"));

        if ($rollup) {
            rollupAt(now()->addMinutes(2)->toDateTimeString());
        }
    }
}

it('fits numbers and times into their columns', function (): void {
    beatFrom('shop');
    sendFrom('shop', 'job', jobEntry(['wait_ms' => 2_246_400_000, 'duration_ms' => -5, 'attempts' => 'many', 'finished_ms' => 9.0e18]));
    sendFrom('shop', 'run', runEntry('A', ['exit_code' => 1.0e30, 'duration_ms' => 'long']));
    sendFrom('shop', 'que', ['connection' => 'redis', 'queue' => 'default', 'size' => 99_999_999_999, 'pending' => 'x', 'oldest_wait_seconds' => 4_000_000_000]);
    sendFrom('shop', 'prb', ['signal' => 'disk.free', 'key' => '/', 'level' => 'ok', 'value' => 'none']);

    rollupAt('2026-10-08 10:17:02');

    expect(JobRun::query()->sole())->wait_ms->toBe(2_147_483_647)->duration_ms->toBe(0)->attempts->toBe(1)->finished_at->toBeNull()
        ->and(ScheduleRun::query()->sole())->exit_code->toBe(2_147_483_647)->duration_ms->toBeNull()
        ->and(QueueSample::query()->where('app', 'shop')->sole())->size->toBe(2_147_483_647)->pending->toBeNull()->oldest_wait_seconds->toBe(2_147_483_647)
        ->and(probe('disk.free', '/')->value)->toBeNull();
});

it('reads a list where a text belongs as no text, instead of losing the minute', function (): void {
    beatFrom('shop');
    sendFrom('shop', 'job', jobEntry(['uuid' => ['x'], 'schedule_run_uid' => ['x']]), jobEntry(['status' => ['success']]));

    rollupAt('2026-10-08 10:17:02');

    expect(JobRun::query()->sole()->uuid)->toBeNull();
});

it('loses only the row the database refuses, and says so once', function (): void {
    refuseJobsOn('poison');
    beatFrom('shop');
    sendFrom('shop', 'job', jobEntry(['uuid' => 'a']), jobEntry(['uuid' => 'b', 'queue' => 'poison']), jobEntry(['uuid' => 'c', 'queue' => 'poison']), jobEntry(['uuid' => 'd']));
    Exceptions::fake();

    rollupAt('2026-10-08 10:17:02');

    expect(JobRun::query()->pluck('uuid')->all())->toEqualCanonicalizing(['a', 'd'])
        ->and(mark())->toBe('10:15');
    Exceptions::assertReportedCount(1);
});

it('gives up on a minute that fails run after run, and moves on', function (): void {
    $store = faultyStore();
    $store->failingApp = 'shop';
    $store->failingMinute = '10:15';
    Exceptions::fake();
    beatFrom('shop', HOURLY);
    sendFrom('shop', 'run', runEntry('A'));

    rollupAt('2026-10-08 10:17:02');
    rollupAt('2026-10-08 10:18:02');

    expect(mark())->toBe('10:14');

    rollupAt('2026-10-08 10:19:02');

    expect(mark())->toBe('10:17')
        ->and(MonitoredApp::query()->sole())->dropped->toBe(1)->gaps->toBe([[now()->setTime(10, 15)->getTimestamp(), now()->setTime(10, 15, 59)->getTimestamp()]])
        ->and(probe(BuiltInSignals::APP_HEALTH, 'shop')->level)->toBe(ProbeLevel::Warning);
});

it('keeps an app current while one of its tables cannot be written', function (): void {
    Exceptions::fake();
    Schema::drop('ops_queue_samples');

    foreach (range(0, 11) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10')->addMinutes($minute));
        beatFrom('shop');
        sendFrom('shop', 'que', ['connection' => 'redis', 'queue' => 'default', 'size' => $minute]);
        sendFrom('shop', 'job', jobEntry(['uuid' => "j-{$minute}"]));
        rollupAt(now()->startOfMinute()->addSeconds(50)->toDateTimeString());
    }

    expect(MonitoredApp::query()->sole())->isCurrent()->toBeTrue()->gaps->toBeNull()->dropped->toBeGreaterThan(5)
        ->and(JobRun::query()->count())->toBe(10);
});

it('warns when an app reports but its telemetry is no longer stored', function (): void {
    $store = faultyStore();
    beatFrom('shop');
    rollupAt('2026-10-08 10:17:02');

    expect(probe(BuiltInSignals::APP_HEALTH, 'shop')->level)->toBe(ProbeLevel::Ok);

    $store->failingApp = 'shop';
    $store->failingMinute = '*';
    Exceptions::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:30:10'));
    beatFrom('shop');
    rollupAt('2026-10-08 10:31:02');

    expect(probe(BuiltInSignals::APP_HEALTH, 'shop'))->level->toBe(ProbeLevel::Warning)->message->toContain('10:15');
});

it('does not call runs missed that the hub was down for, and still sees a run missed after', function (): void {
    runHourly(0, 2, rollup: true);
    runHourly(3, 9, rollup: false);
    hubAlertsAt('2026-10-08 09:10:02');

    expect(ScheduleRun::query()->count())->toBe(6)
        ->and(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup'))->level->toBe(ProbeLevel::Ok)->value->toBe(0.0);

    $slots = AppScope::run('shop', fn (): array => ScheduleTimeline::day(CarbonImmutable::parse('2026-10-08'), [['task' => 'backup', 'name' => 'backup', 'cadence' => ['kind' => 'other']]]));

    expect($slots[0]['missed'])->toBe([]);

    foreach (['2026-10-08 10:09:30', '2026-10-08 10:10:30'] as $time) {
        $this->travelTo(CarbonImmutable::parse($time));
        beatFrom('shop', HOURLY);
        hubAlertsAt(CarbonImmutable::parse($time)->toDateTimeString());
    }

    expect(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup'))->level->toBe(ProbeLevel::Warning)->value->toBe(1.0);
});

it('does not call runs missed whose telemetry was dropped', function (): void {
    $store = faultyStore();
    runHourly(6, 7, rollup: true);

    $this->travelTo(CarbonImmutable::parse('2026-10-08 08:10:10'));
    $store->droppedWrites = new DroppedWrites(3, CarbonImmutable::parse('2026-10-08 07:58:00'), CarbonImmutable::parse('2026-10-08 08:05:00'));
    beatFrom('shop', HOURLY);
    hubAlertsAt('2026-10-08 08:11:02');

    expect(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup'))->level->toBe(ProbeLevel::Ok);
});

it('does not call runs missed while the shared Redis was unreachable', function (): void {
    $store = faultyStore();
    runHourly(6, 7, rollup: true);
    Exceptions::fake();
    $store->down = true;

    foreach (range(58, 63) as $minute) {
        rollupAt(CarbonImmutable::parse('2026-10-08 07:00:02')->addMinutes($minute)->toDateTimeString());
    }

    $store->down = false;
    $this->travelTo(CarbonImmutable::parse('2026-10-08 08:10:10'));
    beatFrom('shop', HOURLY);
    hubAlertsAt('2026-10-08 08:11:02');

    expect(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup'))->level->toBe(ProbeLevel::Ok);
});

it('leaves an app in maintenance alone', function (): void {
    runHourly(6, 7, rollup: true);

    foreach (range(55, 70) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-10-08 07:00:10')->addMinutes($minute));
        beatFrom('shop', [...HOURLY, 'maintenance' => true]);
        hubAlertsAt(now()->addSeconds(20)->toDateTimeString());
    }

    expect(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup')->level)->toBe(ProbeLevel::Ok)
        ->and(probe(BuiltInSignals::APP_HEALTH, 'shop'))->level->toBe(ProbeLevel::Ok)->message->toContain('maintenance');
});

it('still stores what a slow app sends into the minute that just closed', function (): void {
    beatFrom('shop');
    sendFrom('shop', 'run', runEntry('A'));
    rollupAt('2026-10-08 10:16:01');

    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:59'));
    sendFrom('shop', 'run', runEntry('B'));
    rollupAt('2026-10-08 10:17:01');

    expect(ScheduleRun::query()->count())->toBe(2);
});

it('marks one release once, whichever of the deploy and the heartbeat comes first', function (string $deployedAt): void {
    $this->travelTo(CarbonImmutable::parse("2026-10-08 {$deployedAt}"));
    sendFrom('shop', 'dep', ['release' => 'v2', 'description' => 'Hotfix', 'deployed_ms' => (int) now()->getTimestampMs()]);

    foreach (['10:15:10', '10:16:10', '10:17:10', '10:18:10'] as $time) {
        $this->travelTo(CarbonImmutable::parse("2026-10-08 {$time}"));
        beatFrom('shop', ['release' => 'v2', 'release_ms' => CarbonImmutable::parse('2026-10-08 10:15:10')->getTimestampMs()]);
        rollupAt(now()->addSeconds(20)->toDateTimeString());
    }

    expect(Deploy::query()->sole())->release->toBe('v2')->description->toBe('Hotfix');
})->with(['deploy first' => ['10:14:50'], 'heartbeat first' => ['10:16:40']]);

it('dates a release from when the app first ran it, not from when the hub was back', function (): void {
    beatFrom('shop', ['release' => 'v1']);
    rollupAt('2026-10-08 10:17:02');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 16:00:10'));
    beatFrom('shop', ['release' => 'v2', 'release_ms' => CarbonImmutable::parse('2026-10-08 11:30:00')->getTimestampMs()]);

    rollupAt('2026-10-08 16:02:02');

    expect(Deploy::query()->where('release', 'v2')->sole()->deployed_at->format('H:i'))->toBe('11:30');
});

it('records a gap when the shared store was emptied or rolled back, and only then', function (?string $lastDrain): void {
    beatFrom('shop', HOURLY);
    rollupAt('2026-10-08 10:17:02');
    rollupAt('2026-10-08 10:18:02');

    expect(MonitoredApp::query()->sole()->gaps)->toBeNull();

    $store = app()->instance(SharedStore::class, new ArraySharedStore);
    $lastDrain === null ?: $store->markDrain(CarbonImmutable::parse($lastDrain));
    beatFrom('shop', HOURLY);
    rollupAt('2026-10-08 10:19:02');

    $gap = [[now()->setTime(10, 17)->getTimestamp(), now()->setTime(10, 19, 59)->getTimestamp()]];
    expect(MonitoredApp::query()->sole()->gaps)->toBe($gap)
        ->and(probe(BuiltInSignals::APP_HEALTH, 'shop'))->level->toBe(ProbeLevel::Warning)->message->toContain('emptied');

    rollupAt('2026-10-08 10:20:02');

    expect(MonitoredApp::query()->sole()->gaps)->toBe($gap);
})->with(['flushed' => [null], 'restarted from an old snapshot' => ['2026-10-08 10:17:00']]);

it('does not call a run missed that a flush took', function (): void {
    runHourly(1, 9, rollup: true);
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:00:05'));
    beatFrom('shop', HOURLY);
    sendFrom('shop', 'run', runEntry('R10'));
    app()->instance(SharedStore::class, new ArraySharedStore);
    beatFrom('shop', HOURLY);

    hubAlertsAt('2026-10-08 10:01:02');

    foreach (range(2, 12) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-10-08 10:00:30')->addMinutes($minute - 1));
        beatFrom('shop', HOURLY);
        hubAlertsAt(CarbonImmutable::parse('2026-10-08 10:00:02')->addMinutes($minute)->toDateTimeString());
    }

    expect(probe(BuiltInSignals::SCHEDULE_HEALTH, 'backup')->level)->toBe(ProbeLevel::Ok);
});
