<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Override;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Settings\OpsSettings;

/**
 * @property int $id
 * @property string $app
 * @property string|null $run_uid the recorder's own id for the run; null for runs recorded straight into the tables
 * @property string $task
 * @property string $expression
 * @property ScheduleRunStatus $status
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $duration_ms
 * @property int|null $exit_code
 * @property string|null $exception_class
 * @property string|null $exception_message
 */
final class ScheduleRun extends OpsModel
{
    use BelongsToApp;
    use MassPrunable;

    public const string EVERY_MINUTE = '* * * * *';

    protected $table = 'ops_schedule_runs';

    /**
     * Everything past `retention.runs_days`, and past the shorter `retention.routine_runs_days`
     * the successful runs of every-minute tasks. Kept among those: a run that dispatched jobs (the
     * job pages name it) and each app's latest success per task, so an old failure never becomes its last run.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $routineCutoff = self::routineCutoff();

        return self::query()
            ->where('started_at', '<', now()->subDays(app(OpsSettings::class)->int('retention.runs_days', 30)))
            ->when($routineCutoff instanceof CarbonImmutable, fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query
                ->where('started_at', '<', $routineCutoff)
                ->where('expression', self::EVERY_MINUTE)
                ->where('status', ScheduleRunStatus::Success)
                ->whereNotIn('id', self::latestRoutineIds())
                ->whereNotExists(JobRun::query()->selectRaw('1')->whereColumn('schedule_run_id', 'ops_schedule_runs.id')->toBase())));
    }

    /** Successful every-minute runs before this are pruned; null (the default) keeps them as long as any run. */
    public static function routineCutoff(): ?CarbonImmutable
    {
        $days = app(OpsSettings::class)->int('retention.routine_runs_days');

        return $days > 0 ? CarbonImmutable::now()->subDays($days) : null;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => ScheduleRunStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return list<int> */
    private static function latestRoutineIds(): array
    {
        return array_values(self::query()
            ->toBase()
            ->selectRaw('max(id) as id')
            ->where('expression', self::EVERY_MINUTE)
            ->where('status', ScheduleRunStatus::Success->value)
            ->groupBy('app', 'task')
            ->pluck('id')
            ->all());
    }
}
