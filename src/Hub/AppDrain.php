<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Recorders\SharedScheduleRecorder;
use Phattarachai\OpsLaravel\Rollup\StreamRollup;
use Phattarachai\OpsLaravel\Rollup\StreamRollups;
use Phattarachai\OpsLaravel\Samplers\DeployRecorder;
use Throwable;

/**
 * The hub's half of `ops:rollup`: takes the register of apps, then rolls each app's closed minutes
 * after that app's own high-water mark. The mark stops before a minute that failed, so the next run
 * tries it again; the ledger keeps what did succeed from counting twice. After a few runs the hub
 * gives such a minute up, or one bad minute would hold everything after it back until it expires.
 *
 * When schedule runs may have been lost on the way (given up, dropped by the app, older than the
 * buffer, or in a buffer something emptied) is kept on the app, see MonitoredApp::recordGap().
 */
final readonly class AppDrain
{
    /**
     * The newest closed minute of a remote app is left for the next run. A rolled minute is never
     * read again, so this is how late an app may write into one, and how far its clock may lag.
     */
    public const int LAG_MINUTES = 1;

    /** Inside the buffer's TTL of three hours. */
    private const int MAX_LOOKBACK_MINUTES = 170;

    /** Then the app is left for the next run, mark unmoved: a Redis that died halfway fails every read, slowly. */
    private const int MAX_REDIS_FAILURES = 5;

    private const int MAX_TRIES = 3;

    private const int MAX_REPORTS_PER_STREAM = 5;

    public function __construct(
        private SharedStore $store,
        private StreamRollups $rollups,
        private DeployRecorder $deploys,
    ) {}

    /** @return int minutes of streams rolled, over every app */
    public function drain(CarbonImmutable $now): int
    {
        $to = $now->subMinutes(self::LAG_MINUTES);
        $this->recordEmptied($now);
        $this->store->markDrain($now);
        $this->register();

        return (int) MonitoredApp::query()
            ->orderBy('app')
            ->get()
            ->sum(fn (MonitoredApp $app): int => (int) rescue(function () use ($app, $to): int {
                $rolled = $this->drainApp($app, $to);
                $this->detectRelease($app, $to);

                return $rolled;
            }, 0));
    }

    /** The hub could not reach the shared Redis in the minute before `$now`, so nor could the apps. */
    public function recordOutage(CarbonImmutable $now): void
    {
        foreach (MonitoredApp::query()->get() as $app) {
            $app->recordGap($now->subMinute(), $now)->save();
        }
    }

    /**
     * A flushed Redis has lost the mark of the last drain, and one that restarted from an old snapshot
     * has an older mark than the minutes already stored. Either way, what was not stored yet is gone.
     */
    private function recordEmptied(CarbonImmutable $now): void
    {
        $apps = MonitoredApp::query()->whereNotNull('rolled_until')->get();
        $expected = $apps->max('rolled_until')?->addMinutes(self::LAG_MINUTES + 1);

        if ($expected === null || $this->store->lastDrain()?->gte($expected) === true) {
            return;
        }

        foreach ($apps as $app) {
            $app->recordLoss(0)->recordGap(($app->rolled_until ?? $now)->addMinute()->min($now), $now)->save();
        }
    }

    private function register(): void
    {
        foreach ($this->store->beats() as $key => $manifest) {
            if (AppKey::isValid($key)) {
                rescue(fn () => $this->remember($key, $manifest));
            }
        }
    }

    /** @param  array<string, mixed>  $manifest */
    private function remember(string $key, array $manifest): void
    {
        $seenAt = $this->time($manifest['seen_ms'] ?? 0);
        $app = MonitoredApp::query()->firstOrNew(['app' => $key]);

        $app->fill([
            'name' => mb_substr((string) ($manifest['name'] ?? $key), 0, 255),
            'environment' => mb_substr((string) ($manifest['environment'] ?? ''), 0, 64),
            'manifest' => $manifest,
            'last_seen_at' => $seenAt,
        ]);

        if ($app->isInMaintenance()) {
            $app->recordGap($seenAt, $seenAt);
        }

        $app->save();
    }

    /**
     * After the app's own `ops:deploy` entries of the same minute were rolled, which may already
     * have marked the release.
     */
    private function detectRelease(MonitoredApp $app, CarbonImmutable $to): void
    {
        $release = $app->manifest['release'] ?? null;
        $since = $this->time($app->manifest['release_ms'] ?? $app->manifest['seen_ms'] ?? 0);

        if (is_string($release) && $release !== '' && $since->lt($to)) {
            $this->deploys->detectFor($app->app, mb_substr($release, 0, 100), $since);
        }
    }

    private function time(mixed $milliseconds): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs((int) $milliseconds, (string) config('app.timezone'))->min(CarbonImmutable::now());
    }

    private function drainApp(MonitoredApp $app, CarbonImmutable $to): int
    {
        $this->recordLosses($app, $to);

        $pending = $this->pendingMinutes($app, $to);

        if ($pending === []) {
            return 0;
        }

        $rolled = 0;
        $redisFailures = 0;
        $failed = [];

        foreach ($this->rollups->forApp($app->app, $this->store->buffer($app->app)) as $rollup) {
            $reports = 0;

            foreach ($pending as $minute) {
                try {
                    $rolled += $rollup->roll($minute) ? 1 : 0;
                } catch (Throwable $exception) {
                    $failed["{$rollup->stream()}|{$minute->getTimestamp()}"] = $minute;

                    if (++$reports <= self::MAX_REPORTS_PER_STREAM) {
                        report($exception);
                    }

                    if (SharedConnection::isRedisFailure($exception) && ++$redisFailures >= self::MAX_REDIS_FAILURES) {
                        return $rolled;
                    }
                }
            }

            $this->fold($rollup, $pending[0], $to);
        }

        $this->advance($app, $failed, $to);

        return $rolled;
    }

    /** Losses the app counted itself, and minutes the buffer no longer has after a long hub outage. */
    private function recordLosses(MonitoredApp $app, CarbonImmutable $to): void
    {
        $dropped = $this->store->takeDropped($app->app);

        if ($dropped->count > 0) {
            $app->recordLoss($dropped->count)->recordGap($dropped->from ?? $to, $dropped->to ?? $to);
        }

        $next = $app->rolled_until?->addMinute();
        $floor = $this->floor($to);

        if ($next instanceof CarbonImmutable && $next->lt($floor)) {
            $app->recordGap($next, $floor->subMinute());
        }

        $app->save();
    }

    /**
     * Up to the first minute still worth another try.
     *
     * @param  array<string, CarbonImmutable>  $failed  "stream|timestamp" => minute
     */
    private function advance(MonitoredApp $app, array $failed, CarbonImmutable $to): void
    {
        $before = $app->failed_minutes ?? [];
        $tries = array_map(fn (string $key): int => ($before[$key] ?? 0) + 1, array_combine(array_keys($failed), array_keys($failed)));
        $retried = array_filter($failed, fn (string $key): bool => $tries[$key] < self::MAX_TRIES, ARRAY_FILTER_USE_KEY);

        foreach (array_keys($tries, self::MAX_TRIES, true) as $key) {
            $app->recordLoss(1);

            if (str_starts_with($key, SharedScheduleRecorder::STREAM.'|')) {
                $app->recordGap($failed[$key], $failed[$key]);
            }
        }

        $app->update([
            'failed_minutes' => $retried === [] ? null : $tries,
            'rolled_until' => array_reduce($retried, fn (CarbonImmutable $mark, CarbonImmutable $minute): CarbonImmutable => $mark->min($minute), $to)->subMinute(),
        ]);
    }

    private function fold(StreamRollup $rollup, CarbonImmutable $from, CarbonImmutable $to): void
    {
        rescue(fn (): int => $rollup->foldHours($from->startOfHour(), $to->startOfHour()));
    }

    private function floor(CarbonImmutable $to): CarbonImmutable
    {
        return $to->subMinutes(self::MAX_LOOKBACK_MINUTES);
    }

    /** @return list<CarbonImmutable> */
    private function pendingMinutes(MonitoredApp $app, CarbonImmutable $to): array
    {
        $floor = $this->floor($to);
        $minutes = [];

        for ($minute = $app->rolled_until?->addMinute()->max($floor) ?? $floor; $minute->lt($to); $minute = $minute->addMinute()) {
            $minutes[] = $minute;
        }

        return $minutes;
    }
}
