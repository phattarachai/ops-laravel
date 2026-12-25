<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Hub\AppDrain;
use Phattarachai\OpsLaravel\Hub\AppHealthProbe;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\Rollup\StreamRollup;
use Phattarachai\OpsLaravel\Rollup\StreamRollups;
use Phattarachai\OpsLaravel\Samplers\DeployRecorder;
use Phattarachai\OpsLaravel\Samplers\QueueSampler;
use Phattarachai\OpsLaravel\Samplers\SystemSampler;
use Throwable;

/**
 * Rolls every closed minute after the high-water mark (at most 170 minutes back, inside the
 * buffer TTL) for each stream, refolds the touched hours, then advances the mark. A hub then does
 * the same for every recorder app, see AppDrain.
 */
final class RollupCommand extends Command
{
    public const string HIGH_WATER_KEY = 'ops:rollup:high-water';

    private const int MAX_LOOKBACK_MINUTES = 170;

    protected $signature = 'ops:rollup {--minutes=15 : Lookback when there is no high-water mark}';

    protected $description = 'Roll closed minutes of Ops telemetry from the buffer into the ops_* tables';

    public function handle(StreamRollups $rollups, QueueSampler $queues, SystemSampler $system, DeployRecorder $deploys, AppHealthProbe $health): int
    {
        if (! Ops::recording()) {
            return self::SUCCESS;
        }

        $to = CarbonImmutable::now()->startOfMinute();
        $pending = $this->pendingMinutes($to);
        $rolled = 0;
        $hours = 0;

        foreach ($rollups->all() as $rollup) {
            $rolled += $this->rollMinutes($rollup, $pending);
            $hours += $pending === [] ? 0 : (int) rescue(fn (): int => $rollup->foldHours($pending[0]->startOfHour(), $to->startOfHour()), 0);
        }

        Cache::forever(self::HIGH_WATER_KEY, $to->subMinute()->toDateTimeString());

        rescue(fn () => $queues->sample($to));
        rescue(fn () => $system->sample($to));
        rescue(fn () => $deploys->detect());

        if (Mode::isHub()) {
            $rolled += $this->drainApps($to, $health);
        }

        $this->components->info("Rolled {$rolled} stream minutes, folded {$hours} hour rows.");

        return self::SUCCESS;
    }

    private function drainApps(CarbonImmutable $to, AppHealthProbe $health): int
    {
        $drain = app(AppDrain::class);

        try {
            $rolled = $drain->drain($to);
        } catch (Throwable $exception) {
            report($exception);
            rescue(fn () => $drain->recordOutage($to));
            $health->publishBuffer(readable: false);

            return 0;
        }

        $health->publishBuffer(readable: true);
        $health->publishApps();

        return $rolled;
    }

    /** @param  list<CarbonImmutable>  $minutes */
    private function rollMinutes(StreamRollup $rollup, array $minutes): int
    {
        return count(array_filter($minutes, fn (CarbonImmutable $minute): bool => (bool) rescue(fn (): bool => $rollup->roll($minute), false)));
    }

    /** @return list<CarbonImmutable> */
    private function pendingMinutes(CarbonImmutable $to): array
    {
        $highWater = Cache::get(self::HIGH_WATER_KEY);
        $floor = $to->subMinutes(self::MAX_LOOKBACK_MINUTES);
        $from = is_string($highWater)
            ? CarbonImmutable::parse($highWater)->addMinute()
            : $to->subMinutes((int) $this->option('minutes'));

        $minutes = [];

        for ($minute = $from->max($floor); $minute->lt($to); $minute = $minute->addMinute()) {
            $minutes[] = $minute;
        }

        return $minutes;
    }
}
