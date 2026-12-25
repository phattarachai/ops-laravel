<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia;
use Phattarachai\OpsCore\Alerts\IncidentStatus;
use Phattarachai\OpsCore\Alerts\RuleType;
use Phattarachai\OpsCore\Alerts\Severity;
use Phattarachai\OpsLaravel\Enums\JobRunStatus;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\Incident;
use Phattarachai\OpsLaravel\Models\JobRun;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\QueueSample;
use Phattarachai\OpsLaravel\Models\RequestRollup;
use Phattarachai\OpsLaravel\Models\Rule;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\Ui\Format;

beforeEach(function (): void {
    $this->bootAs('hub', 'hub');
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:15:20'));
    Ops::auth(fn (Request $request): bool => true);

    foreach (['shop', 'blog'] as $app) {
        MonitoredApp::query()->create(['app' => $app, 'name' => ucfirst($app), 'environment' => 'production', 'last_seen_at' => now(), 'rolled_until' => now()->startOfMinute()->subMinute(), 'manifest' => [
            'schedule' => [['task' => "{$app}:backup", 'expression' => '0 * * * *', 'timezone' => 'UTC', 'silenced' => false]],
        ]]);
        JobRun::query()->create(['app' => $app, 'job_class' => 'App\Jobs\Sync', 'status' => $app === 'shop' ? JobRunStatus::Failed : JobRunStatus::Success, 'started_at' => now()->subHour(), 'attempts' => 1]);
    }
});

it('offers every app and opens on all of them, without the one-app pages', function (): void {
    $this->get(route('ops.overview'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('ops.apps.selected', 'all')
        ->where('ops.apps.options', [['value' => 'self', 'label' => 'hub'], ['value' => 'blog', 'label' => 'blog'], ['value' => 'shop', 'label' => 'shop']])
        ->where('ops.nav', fn ($nav): bool => collect($nav)->pluck('label')->intersect(['Incoming', 'Jobs', 'Schedules'])->isEmpty())
        ->etc());

    $this->get(route('ops.jobs'))->assertRedirect(route('ops.overview'));
});

it('compares the apps on the overview and says which one needs attention', function (): void {
    QueueSample::query()->create(['app' => 'shop', 'bucket' => now()->subMinutes(2), 'connection' => 'redis', 'queue' => 'default', 'size' => 3]);
    QueueSample::query()->create(['app' => 'blog', 'bucket' => now()->subMinute(), 'connection' => 'redis', 'queue' => 'default', 'size' => 4]);

    $this->get(route('ops.overview'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('apps', 3)
        ->where('apps.1.app', 'blog')->where('apps.1.health', null)->where('apps.1.failed_jobs', '0')
        ->where('apps.2.app', 'shop')->where('apps.2.health.tone', 'danger')->where('apps.2.failed_jobs', '1')
        ->where('areas.3.key', 'jobs')->where('areas.3.url', null)
        ->where('areas.5.stats.0.value', '7')
        ->has('attention', 1)
        ->where('attention.0.app', 'shop')
        ->where('attention.0.url', fn (string $url): bool => str_contains($url, 'app=shop'))
        ->etc());
});

it('marks a silent app', function (): void {
    MonitoredApp::query()->where('app', 'blog')->update(['last_seen_at' => now()->subHour()]);

    $this->get(route('ops.overview'))->assertInertia(fn (AssertableInertia $page) => $page->where('apps.1.health', ['tone' => 'danger', 'label' => 'Silent'])->etc());
});

it("says on a silent app's own pages since when it is silent", function (): void {
    MonitoredApp::query()->where('app', 'blog')->update(['last_seen_at' => now()->subHour()]);
    $silentSince = fn (string $app): ?string => $this->get(route('ops.schedules', ['app' => $app]))->inertiaProps('ops.apps.silent_since');

    expect($silentSince('blog'))->toBe('8 Oct 09:15')
        ->and($silentSince('shop'))->toBeNull()
        ->and($silentSince('self'))->toBeNull();
});

it('shows one app and remembers the choice for the next page', function (): void {
    $token = Format::base64url('App\Jobs\Sync');

    $this->get(route('ops.jobs', ['app' => 'blog']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('ops.apps.selected', 'blog')->has('jobs', 1)->where('jobs.0.failed', 0)->etc());
    $this->get(route('ops.jobs.show', ['token' => $token]))->assertOk();
    $this->get(route('ops.jobs.show', ['token' => $token, 'app' => 'self']))->assertNotFound();
    $this->get(route('ops.overview', ['app' => 'blog']))->assertInertia(fn (AssertableInertia $page) => $page->missing('apps')->where('areas.3.stats.1.value', '0')->etc());

    expect(AppScope::current())->toBeNull();
});

it('names the app in every link, so a tab keeps its app when another tab picks a different one', function (): void {
    $token = Format::base64url('App\Jobs\Sync');

    $page = $this->get(route('ops.jobs', ['app' => 'shop', 'window' => '7d']))->inertiaProps();
    $this->get(route('ops.jobs', ['app' => 'blog']));

    expect($page['jobs'][0]['url'])->toBe(route('ops.jobs.show', ['token' => $token, 'app' => 'shop', 'window' => '7d']))
        ->and($page['ops']['home_url'])->toBe(route('ops.overview', ['app' => 'shop']))
        ->and(collect($page['ops']['nav'])->every(fn (array $item): bool => str_ends_with((string) $item['url'], '?app=shop')))->toBeTrue();
    $this->get($page['jobs'][0]['url'])->assertInertia(fn (AssertableInertia $shown) => $shown->where('ops.apps.selected', 'shop')->etc());

    $overview = $this->get(route('ops.overview', ['app' => 'all', 'window' => '7d']))->inertiaProps();

    expect($overview['attention'][0]['url'])->toBe(route('ops.jobs.show', ['token' => $token, 'app' => 'shop', 'window' => '7d']))
        ->and($overview['apps'][1]['url'])->toBe(route('ops.overview', ['app' => 'blog', 'window' => '7d']))
        ->and($overview['areas'][0]['url'])->toBe(route('ops.incidents', ['app' => 'all']));
});

it('reads the schedule of the app it shows, not its own', function (): void {
    ScheduleRun::query()->create(['app' => 'shop', 'task' => 'shop:backup', 'expression' => '0 * * * *', 'status' => 'success', 'started_at' => now()->startOfHour(), 'finished_at' => now()->startOfHour(), 'duration_ms' => 10]);

    $this->get(route('ops.schedules', ['app' => 'shop']))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('tasks', fn ($tasks): bool => collect($tasks)->pluck('task')->all() === ['shop:backup'])
        ->etc());
    $this->get(route('ops.schedules.show', ['token' => Format::base64url('shop:backup')]))->assertOk();
});

it("shows a remote app's next run in the hub's timezone and does not call an hour of lost telemetry missed", function (): void {
    MonitoredApp::query()->where('app', 'shop')->update([
        'manifest' => json_encode(['schedule' => [['task' => 'stock:import', 'expression' => '*/5 * * * *', 'timezone' => 'Asia/Bangkok', 'silenced' => false]]]),
        'gaps' => json_encode([[now()->setTime(7, 0)->getTimestamp(), now()->setTime(7, 59, 59)->getTimestamp()]]),
    ]);
    ScheduleRun::query()->create(['app' => 'shop', 'task' => 'stock:import', 'expression' => '*/5 * * * *', 'status' => ScheduleRunStatus::Success, 'started_at' => now()->setTime(6, 0)]);

    $page = $this->get(route('ops.schedules', ['app' => 'shop', 'view' => 'timeline']))->inertiaProps();

    expect($page['tasks'][0]['next_due_at'])->toEndWith('+00:00')
        ->and(array_keys(array_filter(array_column($page['timeline']['tasks'][0]['hours'], 'missed'))))->toBe([8, 9, 10]);
});

it('opens every page for a recorder app', function (string $route): void {
    RequestRollup::query()->create(['app' => 'shop', 'bucket' => now()->subHour()->startOfHour(), 'grain' => 'hour', 'method' => 'GET', 'route' => 'checkout', 'status' => 200, 'requests' => 1, 'sum_ms' => 5, 'max_ms' => 5]);

    $this->get(route($route, ['app' => 'shop']))->assertOk();
})->with(['ops.overview', 'ops.requests', 'ops.outgoing', 'ops.jobs', 'ops.schedules', 'ops.system', 'ops.incidents', 'ops.rules', 'ops.settings']);

it('names the app of an incident and lists one app at a time', function (): void {
    $rule = Rule::query()->create(['name' => 'Failures', 'type' => RuleType::Threshold, 'signal' => 'job.failed', 'threshold' => 1]);

    foreach (['shop', 'blog'] as $app) {
        Incident::query()->create(['app' => $app, 'rule_id' => $rule->id, 'key' => 'Sync', 'status' => IncidentStatus::Open, 'severity' => Severity::Warning, 'opened_at' => now(), 'last_breached_at' => now(), 'peak_value' => 1, 'last_value' => 1]);
    }

    $this->get(route('ops.incidents'))->assertInertia(fn (AssertableInertia $page) => $page->has('incidents', 2)->where('incidents.0.app', 'blog')->etc());
    $this->get(route('ops.incidents', ['app' => 'shop']))->assertInertia(fn (AssertableInertia $page) => $page->has('incidents', 1)->where('incidents.0.app', 'shop')->etc());
});

it('limits a rule to a known app', function (): void {
    $rule = ['name' => 'Failures', 'type' => 'threshold', 'signal' => 'job.failed', 'severity' => 'warning', 'threshold' => 1, 'window_seconds' => 300, 'cooldown_seconds' => 900, 'resolve_after_seconds' => 300, 'active' => true, 'notify_on_resolve' => true];

    $this->post(route('ops.rules.store'), [...$rule, 'app' => 'unknown'])->assertSessionHasErrors('app');
    $this->post(route('ops.rules.store'), [...$rule, 'app' => 'shop'])->assertSessionHasNoErrors();

    expect(Rule::query()->sole()->app)->toBe('shop');
});

it('says nothing about apps outside a hub', function (): void {
    $this->bootAs('standalone');
    Ops::auth(fn (Request $request): bool => true);

    $this->get(route('ops.overview', ['app' => 'shop']))->assertInertia(fn (AssertableInertia $page) => $page->missing('ops.apps')->missing('apps')->where('areas.3.key', 'jobs')->whereNot('areas.3.url', null)->etc());
    $this->get(route('ops.rules'))->assertInertia(fn (AssertableInertia $page) => $page->where('options.apps', [])->etc());
});
