<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Rollup\StreamRollup;
use Phattarachai\OpsLaravel\Rollup\StreamRollups;
use Phattarachai\OpsLaravel\Samplers\DeployRecorder;
use Throwable;

/**
 * The hub's half of `ops:rollup`: takes the register of apps, then rolls each app's closed minutes
 * after that app's own high-water mark. The mark stops before a minute that failed, so the next run
 * tries it again until the buffer lets it go; the ledger keeps what did succeed from counting twice.
 */
final readonly class AppDrain
{
    /** Inside the buffer's TTL of three hours. */
    private const int MAX_LOOKBACK_MINUTES = 170;

    /** Then the app is left for the next run, mark unmoved: a Redis that died halfway fails every read, slowly. */
    private const int MAX_FAILURES = 5;

    public function __construct(
        private SharedStore $store,
        private StreamRollups $rollups,
        private DeployRecorder $deploys,
    ) {}

    /** @return int minutes of streams rolled, over every app */
    public function drain(CarbonImmutable $to): int
    {
        $this->register();

        return (int) MonitoredApp::query()
            ->orderBy('app')
            ->get()
            ->sum(fn (MonitoredApp $app): int => (int) rescue(fn (): int => $this->drainApp($app, $to), 0));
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
        $seenAt = CarbonImmutable::createFromTimestampMs((int) ($manifest['seen_ms'] ?? 0), (string) config('app.timezone'));
        $release = $manifest['release'] ?? null;

        MonitoredApp::query()->updateOrCreate(['app' => $key], [
            'name' => mb_substr((string) ($manifest['name'] ?? $key), 0, 255),
            'environment' => mb_substr((string) ($manifest['environment'] ?? ''), 0, 64),
            'manifest' => $manifest,
            'last_seen_at' => $seenAt->min(CarbonImmutable::now()),
        ]);

        if (is_string($release) && $release !== '') {
            $this->deploys->detectFor($key, mb_substr($release, 0, 100), $seenAt);
        }
    }

    private function drainApp(MonitoredApp $app, CarbonImmutable $to): int
    {
        $pending = $this->pendingMinutes($app, $to);
        $dropped = $this->store->takeDropped($app->app);

        if ($dropped > 0) {
            $app->update(['dropped' => $app->dropped + $dropped, 'dropped_at' => CarbonImmutable::now()]);
        }

        if ($pending === []) {
            return 0;
        }

        $rolled = 0;
        $failures = 0;
        $failedAt = null;

        foreach ($this->rollups->forApp($app->app, $this->store->buffer($app->app)) as $rollup) {
            foreach ($pending as $minute) {
                try {
                    $rolled += $rollup->roll($minute) ? 1 : 0;
                } catch (Throwable $exception) {
                    report($exception);
                    $failedAt = $failedAt === null ? $minute : $failedAt->min($minute);

                    if (++$failures >= self::MAX_FAILURES) {
                        return $rolled;
                    }
                }
            }

            $this->fold($rollup, $pending[0], $to);
        }

        $app->update(['rolled_until' => ($failedAt ?? $to)->subMinute()]);

        return $rolled;
    }

    private function fold(StreamRollup $rollup, CarbonImmutable $from, CarbonImmutable $to): void
    {
        rescue(fn (): int => $rollup->foldHours($from->startOfHour(), $to->startOfHour()));
    }

    /** @return list<CarbonImmutable> */
    private function pendingMinutes(MonitoredApp $app, CarbonImmutable $to): array
    {
        $floor = $to->subMinutes(self::MAX_LOOKBACK_MINUTES);
        $minutes = [];

        for ($minute = $app->rolled_until?->addMinute()->max($floor) ?? $floor; $minute->lt($to); $minute = $minute->addMinute()) {
            $minutes[] = $minute;
        }

        return $minutes;
    }
}
