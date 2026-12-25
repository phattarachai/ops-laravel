<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Phattarachai\OpsCore\Alerts\IncidentStatus;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsCore\Alerts\RuleType;
use Phattarachai\OpsLaravel\Alerts\Channels\IncidentMail;
use Phattarachai\OpsLaravel\Alerts\DefaultRules;
use Phattarachai\OpsLaravel\Hub\DroppedWrites;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Models\Incident;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\ProbeState;
use Phattarachai\OpsLaravel\Models\Rule;
use Phattarachai\OpsLaravel\Settings\OpsSettings;
use Phattarachai\OpsLaravel\Signals\BuiltInSignals;
use Phattarachai\OpsLaravel\Tests\Fixtures\FaultyStore;

beforeEach(function (): void {
    $this->bootAs('hub');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:10'));
    Mail::fake();
    app(OpsSettings::class)->set('channels.mail.recipients', ['ops@example.test']);
});

function hubRule(array $overrides = []): Rule
{
    return Rule::query()->create(['name' => 'Job failures', 'type' => RuleType::Threshold, 'signal' => BuiltInSignals::JOB_FAILED, 'threshold' => 2, 'window_seconds' => 300, ...$overrides]);
}

function failJobs(string $app, int $times): void
{
    beatFrom($app);

    foreach (range(1, $times) as $number) {
        sendFrom($app, 'job', ['uuid' => "{$app}-{$number}", 'job_class' => 'App\Jobs\Sync', 'status' => 'failed', 'started_ms' => (int) now()->getTimestampMs(), 'finished_ms' => (int) now()->getTimestampMs()]);
    }
}

/** @return array<string, string> app => status */
function incidentsByApp(): array
{
    return Incident::query()->orderBy('app')->get()->mapWithKeys(fn (Incident $incident): array => [$incident->app => $incident->status->value])->all();
}

it('alerts on each app by itself and names it in the notice', function (): void {
    hubRule();
    failJobs('shop', 2);
    failJobs('blog', 1);

    hubAlertsAt('2026-10-08 10:17:02');

    expect(incidentsByApp())->toBe(['shop' => 'open']);
    Mail::assertSent(IncidentMail::class, fn (IncidentMail $mail): bool => str_contains($mail->envelope()->subject, 'Job failures · shop'));
});

it('opens one incident per app for the same job failing in two apps', function (): void {
    hubRule();
    failJobs('shop', 2);
    failJobs('blog', 2);

    hubAlertsAt('2026-10-08 10:17:02');
    hubAlertsAt('2026-10-08 10:18:02');

    expect(incidentsByApp())->toBe(['blog' => 'open', 'shop' => 'open'])
        ->and(Incident::query()->pluck('key')->unique()->all())->toBe(['App\Jobs\Sync']);
});

it('adds the apps up for a rule on all of them', function (): void {
    hubRule(['app' => 'all']);
    failJobs('shop', 1);
    failJobs('blog', 1);

    hubAlertsAt('2026-10-08 10:17:02');

    expect(incidentsByApp())->toBe(['all' => 'open'])
        ->and(Incident::query()->sole()->last_value)->toBe(2.0);
});

it('resolves what a rule had open for an app it no longer covers', function (): void {
    $rule = hubRule();
    failJobs('shop', 2);
    failJobs('blog', 2);
    hubAlertsAt('2026-10-08 10:17:02');

    $rule->update(['app' => 'blog']);
    hubAlertsAt('2026-10-08 10:18:02');

    expect(incidentsByApp())->toBe(['blog' => 'open', 'shop' => 'resolved']);
});

it('alerts when an app stops reporting, and resolves when it is back', function (): void {
    DefaultRules::seed();
    Rule::query()->update(['environments' => null, 'resolve_after_seconds' => 0]);
    beatFrom('shop');
    beatFrom('blog');
    hubAlertsAt('2026-10-08 10:16:02');

    expect(Incident::query()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:27:50'));
    beatFrom('blog');
    hubAlertsAt('2026-10-08 10:28:02');

    $incident = Incident::query()->sole();

    expect($incident)->app->toBe('shop')->key->toBe('shop')->status->toBe(IncidentStatus::Open)
        ->and($incident->severity->value)->toBe('critical');

    beatFrom('shop');
    hubAlertsAt('2026-10-08 10:29:02');
    hubAlertsAt('2026-10-08 10:30:02');

    expect($incident->refresh()->status)->toBe(IncidentStatus::Resolved);
});

it('blames the buffer, not the apps, when the hub cannot read it', function (): void {
    $store = new FaultyStore;
    $this->app->instance(SharedStore::class, $store);
    beatFrom('shop');
    rollupAt('2026-10-08 10:16:02');

    $store->down = true;
    rollupAt('2026-10-08 10:40:02');

    $levels = ProbeState::query()->where('signal', BuiltInSignals::APP_HEALTH)->get()->mapWithKeys(fn (ProbeState $state): array => [$state->key => $state->level])->all();

    expect($levels)->toEqual(['shared-buffer' => ProbeLevel::Critical, 'shop' => ProbeLevel::Ok]);
});

it('warns about an app that dropped telemetry', function (): void {
    $store = new FaultyStore;
    $store->droppedWrites = new DroppedWrites(7, now()->toImmutable(), now()->toImmutable());
    $this->app->instance(SharedStore::class, $store);
    beatFrom('shop');

    rollupAt('2026-10-08 10:16:02');

    expect(MonitoredApp::query()->sole()->dropped)->toBe(7)
        ->and(ProbeState::query()->where('app', 'shop')->sole()->level)->toBe(ProbeLevel::Warning);
});

it('tells a missed run of a recorder app from the schedule it sent', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-08 08:00:30'));
    $schedule = ['schedule' => [['task' => 'backup', 'expression' => '0 * * * *', 'timezone' => 'UTC', 'silenced' => false]]];

    foreach (['shop', 'blog'] as $app) {
        beatFrom($app, $schedule);
        sendFrom($app, 'run', runEntry('A'));
    }

    hubAlertsAt('2026-10-08 08:01:02');

    foreach (['09', '10'] as $hour) {
        $this->travelTo(CarbonImmutable::parse("2026-10-08 {$hour}:00:30"));
        sendFrom('blog', 'run', runEntry("B{$hour}"));
        rollupAt("2026-10-08 {$hour}:01:02");
    }

    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:29:30'));
    beatFrom('shop', $schedule);
    beatFrom('blog', $schedule);
    hubAlertsAt('2026-10-08 10:30:02');

    $levels = ProbeState::query()->where('signal', BuiltInSignals::SCHEDULE_HEALTH)->where('key', 'backup')->get()->mapWithKeys(fn (ProbeState $state): array => [$state->app => $state->level])->all();

    expect($levels['shop'])->not->toBe(ProbeLevel::Ok)
        ->and($levels['blog'] ?? ProbeLevel::Ok)->toBe(ProbeLevel::Ok);
});

it('forgets a retired app', function (): void {
    beatFrom('shop');
    rollupAt('2026-10-08 10:16:02');

    $this->artisan('ops:forget-app', ['app' => 'shop'])->assertSuccessful();
    rollupAt('2026-10-08 11:16:02');

    expect(MonitoredApp::query()->count())->toBe(0)
        ->and(ProbeState::query()->where('app', 'shop')->count())->toBe(0);

    $this->artisan('ops:forget-app', ['app' => 'shop'])->assertFailed();
});

it('keeps the worst reading of a key several apps share, for a rule on all of them', function (array $levels): void {
    hubRule(['name' => 'Disk', 'type' => RuleType::State, 'signal' => 'disk.free', 'app' => 'all', 'threshold' => 0]);

    foreach ($levels as $app => $level) {
        beatFrom($app);
        sendFrom($app, 'prb', ['signal' => 'disk.free', 'key' => '/', 'level' => $level, 'message' => "{$app} disk", 'observed_ms' => (int) now()->getTimestampMs()]);
    }

    hubAlertsAt('2026-10-08 10:17:02');

    expect(Incident::query()->sole()->severity->value)->toBe('critical');
})->with([[['shop' => 'critical', 'blog' => 'ok']], [['shop' => 'ok', 'blog' => 'critical']]]);

it('judges an app by the minutes it has stored, down to a window of one minute', function (): void {
    hubRule(['signal' => 'login.odd', 'window_seconds' => 60, 'threshold' => 3]);
    beatFrom('shop');
    app(SharedStore::class)->buffer('shop')->add('sig', now(), ['login.odd|ip#c' => 3]);

    hubAlertsAt('2026-10-08 10:17:02');

    expect(incidentsByApp())->toBe(['shop' => 'open']);
});
