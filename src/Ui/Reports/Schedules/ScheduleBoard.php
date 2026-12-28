<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui\Reports\Schedules;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phattarachai\OpsCore\Schedule\MissedTicks;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Models\Deploy;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Ui\Format;
use Phattarachai\OpsLaravel\Ui\OpsCache;
use Phattarachai\OpsLaravel\Ui\Reports\Jobs\RunSql;
use Phattarachai\OpsLaravel\Ui\TimeRange;
use stdClass;

/**
 * One row per scheduled task: the live schedule merged with `ops_schedule_runs` for runs /
 * failed / skipped / p95 in the window, the last non-skipped run and the missed ticks of the last
 * 24 h (a tick with no run or skip starting within five minutes). Each cron expression's ticks
 * count only after the first recorded row with that expression, so a changed schedule never
 * judges the old one; the tick at that opening minute is left out. Ticks within the grace period
 * of an `ops_deploys` row are excused: cron can fire mid-cutover with nothing to record it. So are
 * ticks whose telemetry a hub lost, see ScheduledTasks::gaps().
 */
final class ScheduleBoard
{
    /** @var list<string> */
    private const array HEALTH_ORDER = ['failing', 'missed', 'ok', 'no_data'];

    /** How many of a task's last finished runs decide whether it is still failing, see stillFailing(). */
    private const int RECENT_RUNS = 4;

    /**
     * @return list<array<string, mixed>>
     */
    public static function tasks(TimeRange $range): array
    {
        return OpsCache::remember("schedules:board:v2:{$range->key}", fn (): array => self::freshTasks($range));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function task(string $task, TimeRange $range): ?array
    {
        return collect(self::tasks($range))->firstWhere('task', $task);
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  list<int>  $seen  sorted run / skip start timestamps
     * @param  array<string, CarbonImmutable>  $recordingSince  the task's first recorded row per expression
     * @param  list<array{int, int}>  $excused  deploy windows and telemetry gaps, see deployWindows()
     */
    public static function missed(Collection $events, array $seen, array $recordingSince, array $excused = [], ?CarbonImmutable $now = null): ?int
    {
        $tracked = $events->filter(fn (Event $event): bool => isset($recordingSince[$event->getExpression()]));

        if ($tracked->isEmpty()) {
            return null;
        }

        $now ??= CarbonImmutable::now();
        $to = ScheduledTasks::judgedUntil($now);
        $ticks = $tracked
            ->groupBy(fn (Event $event): string => $event->getExpression())
            ->flatMap(fn (Collection $group, string $expression): array => ScheduledTasks::ticks($group, self::countFrom($recordingSince[$expression], $now), $to))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return MissedTicks::count($ticks, $seen, ScheduledTasks::GRACE_MINUTES * 60, $excused);
    }

    /**
     * @return Collection<string, CarbonImmutable>
     */
    public static function firstSeen(): Collection
    {
        return ScheduleRun::query()
            ->toBase()
            ->selectRaw('task, min(started_at) as first_at')
            ->groupBy('task')
            ->pluck('first_at', 'task')
            ->map(fn (mixed $at): CarbonImmutable => CarbonImmutable::parse((string) $at));
    }

    /**
     * Each deploy of the last 24 h as an excused [from, to] window, padded by the grace period on
     * both sides: `deployed_at` is when Ops noticed the release (the first `ops:rollup` on it, or
     * `ops:deploy`), so the cutover tick falls just before it.
     *
     * @return list<array{int, int}>
     */
    public static function deployWindows(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $pad = ScheduledTasks::GRACE_MINUTES * 60;

        return Deploy::query()
            ->where('deployed_at', '>=', $now->subDay()->subSeconds($pad))
            ->oldest('deployed_at')
            ->get(['deployed_at'])
            ->map(fn (Deploy $deploy): array => [$deploy->deployed_at->getTimestamp() - $pad, $deploy->deployed_at->getTimestamp() + $pad])
            ->values()
            ->all();
    }

    /**
     * When each task's current cron expressions were first recorded, exact inside the missed
     * window. Before it only "is there an older row" matters, since missed() counts 24 h at most:
     * the newest older row answers that from an index, where min(started_at) reads the whole table.
     *
     * @param  Collection<string, Collection<int, Event>>  $events
     * @param  Collection<array-key, Collection<int, stdClass>>  $recent  see recentRuns()
     * @return array<string, array<string, CarbonImmutable>>
     */
    private static function recordingSince(Collection $events, Collection $recent): array
    {
        $older = self::unionAll($events->flatMap(fn (Collection $group, string $task): array => $group
            ->map(fn (Event $event): string => $event->getExpression())
            ->unique()
            ->map(fn (string $expression): Builder => ScheduleRun::query()
                ->select(['task', 'expression', 'started_at'])
                ->where('task', $task)
                ->where('expression', $expression)
                ->where('started_at', '<', self::missedWindowStart())
                ->latest('started_at')
                ->limit(1))
            ->all()));

        $since = [];

        foreach ([...$older, ...$recent->flatten(1)] as $run) {
            $since[$run->task][$run->expression] ??= CarbonImmutable::parse((string) $run->started_at);
        }

        return $since;
    }

    private static function countFrom(CarbonImmutable $recordingSince, CarbonImmutable $now): CarbonImmutable
    {
        return $recordingSince->max($now->subDay())->startOfMinute()->addMinute();
    }

    /** @return list<array<string, mixed>> */
    private static function freshTasks(TimeRange $range): array
    {
        $scheduled = ScheduledTasks::events();
        $stats = self::stats($range);
        $last = self::lastRuns($scheduled);
        $finished = self::lastFinishedStatuses($scheduled);
        $recent = self::recentRuns();
        $recordingSince = self::recordingSince($scheduled, $recent);
        $excused = [...self::deployWindows(), ...ScheduledTasks::gaps()];

        return $scheduled
            ->map(fn (Collection $events, string $task): array => self::row(
                $task,
                $events,
                $stats->get($task),
                $last->get($task),
                self::missed($events, self::startTimes($recent->get($task)), $recordingSince[$task] ?? [], $excused),
                $finished[$task] ?? [],
            ))
            ->sortBy(fn (array $row): array => [array_search($row['health'], self::HEALTH_ORDER, true), $row['name']])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  array{runs: int, failed: int, skipped: int, p95: ?float}|null  $stats
     * @param  list<ScheduleRunStatus>  $finished  see lastFinishedStatuses()
     * @return array<string, mixed>
     */
    private static function row(string $task, Collection $events, ?array $stats, ?ScheduleRun $lastRun, ?int $missed, array $finished): array
    {
        $failed = $stats['failed'] ?? 0;
        $expressions = $events->map(fn (Event $event): string => $event->getExpression())->unique()->values()->all();
        $nextDue = $events->map(fn (Event $event): CarbonImmutable => CarbonImmutable::instance($event->nextRunDate())->setTimezone((string) config('app.timezone')))->min();
        $p95 = $stats['p95'] ?? null;

        return [
            'task' => $task,
            'name' => class_basename($task),
            'namespace' => str_contains($task, '\\') ? Str::beforeLast($task, '\\') : null,
            'token' => Format::base64url($task),
            'expressions' => $expressions,
            'cadence' => CronCadence::describe($expressions),
            'silenced' => ScheduledTasks::isSilenced($task),
            'next_due' => Format::date($nextDue),
            'next_due_at' => $nextDue?->toIso8601String(),
            'runs' => $stats['runs'] ?? 0,
            'failed' => $failed,
            'still_failing' => self::stillFailing($finished),
            'skipped' => $stats['skipped'] ?? 0,
            'missed' => $missed,
            'p95' => Format::duration($p95),
            'p95_seconds' => $p95 === null ? null : round($p95, 3),
            'last_run_at' => Format::date($lastRun?->started_at) ?? '—',
            'last_run_at_iso' => $lastRun?->started_at->toIso8601String(),
            'last_status' => $lastRun?->status->value,
            'last_duration' => Format::duration($lastRun?->duration_ms === null ? null : $lastRun->duration_ms / 1000),
            ...self::health(self::healthOf($lastRun, $failed, $missed)),
        ];
    }

    /**
     * @return array{health: string, health_label: string, health_color: string}
     */
    private static function health(string $health): array
    {
        return [
            'health' => $health,
            'health_label' => match ($health) {
                'failing' => 'Failing',
                'missed' => 'Missed runs',
                'no_data' => 'No data',
                default => 'Healthy',
            },
            'health_color' => match ($health) {
                'failing' => 'danger',
                'missed' => 'warning',
                'no_data' => 'gray',
                default => 'success',
            },
        ];
    }

    private static function healthOf(?ScheduleRun $lastRun, int $failed, ?int $missed): string
    {
        return match (true) {
            ! $lastRun instanceof ScheduleRun && $missed === null => 'no_data',
            $lastRun?->status === ScheduleRunStatus::Failed || $failed > 0 => 'failing',
            ($missed ?? 0) > 0 => 'missed',
            default => 'ok',
        };
    }

    /**
     * @return Collection<string, array{runs: int, failed: int, skipped: int, p95: ?float}>
     */
    private static function stats(TimeRange $range): Collection
    {
        $sql = RunSql::make();

        return ScheduleRun::query()
            ->where('started_at', '>=', $range->start)
            ->where('started_at', '<', $range->end)
            ->toBase()
            ->selectRaw(implode(', ', [
                'task',
                RunSql::countWhere(RunSql::RAN).' as runs',
                RunSql::countWhere("status = 'failed'").' as failed',
                RunSql::countWhere("status = 'skipped'").' as skipped',
                $sql->percentiles('duration', 'duration_ms', RunSql::RAN, [0.95]),
            ]))
            ->groupBy('task')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->task => [
                'runs' => (int) $row->runs,
                'failed' => (int) $row->failed,
                'skipped' => (int) $row->skipped,
                'p95' => self::seconds($sql->percentile($row, 'duration', 0.95)),
            ]]);
    }

    private static function seconds(?float $milliseconds): ?float
    {
        return $milliseconds === null ? null : $milliseconds / 1000;
    }

    /**
     * The latest non-skipped run of each scheduled task: one index lookup per task, where
     * max(id) grouped by task reads the whole table.
     *
     * @param  Collection<string, Collection<int, Event>>  $events
     * @return Collection<string, ScheduleRun>
     */
    private static function lastRuns(Collection $events): Collection
    {
        return self::unionAll($events->keys()->map(fn (string $task): Builder => ScheduleRun::query()
            ->where('task', $task)
            ->where('status', '<>', ScheduleRunStatus::Skipped->value)
            ->latest('started_at')
            ->latest('id')
            ->limit(1)))->keyBy('task');
    }

    /**
     * The status of each task's last finished runs in the missed window, newest first. A running one
     * is left out: it says nothing yet about whether the task recovered.
     *
     * @param  Collection<string, Collection<int, Event>>  $events
     * @return array<string, list<ScheduleRunStatus>>
     */
    private static function lastFinishedStatuses(Collection $events): array
    {
        $runs = self::unionAll($events->keys()->map(fn (string $task): Builder => ScheduleRun::query()
            ->select(['id', 'task', 'status', 'started_at'])
            ->where('task', $task)
            ->whereIn('status', [ScheduleRunStatus::Success->value, ScheduleRunStatus::Failed->value])
            ->where('started_at', '>=', self::missedWindowStart())
            ->latest('started_at')
            ->latest('id')
            ->limit(self::RECENT_RUNS)));

        $statuses = [];

        foreach ($runs->sortByDesc(fn (ScheduleRun $run): array => [$run->started_at->getTimestamp(), $run->id]) as $run) {
            $statuses[$run->task][] = $run->status;
        }

        return $statuses;
    }

    /**
     * One failure stops counting as soon as a later run succeeds. A task that keeps failing in between,
     * at least half of its last runs, is still failing even when the latest one succeeded.
     *
     * @param  list<ScheduleRunStatus>  $finished  newest first
     */
    private static function stillFailing(array $finished): bool
    {
        $failed = count(array_filter($finished, fn (ScheduleRunStatus $status): bool => $status === ScheduleRunStatus::Failed));

        return ($finished[0] ?? null) === ScheduleRunStatus::Failed
            || ($failed > 1 && $failed * 2 >= count($finished));
    }

    /**
     * @param  Collection<array-key, Builder<ScheduleRun>>  $queries
     * @return Collection<int, ScheduleRun>
     */
    private static function unionAll(Collection $queries): Collection
    {
        $first = $queries->shift();

        return $first instanceof Builder
            ? $queries->reduce(fn (Builder $union, Builder $query): Builder => $union->unionAll($query), $first)->get()
            : collect();
    }

    /**
     * Every run and skip in the missed window, oldest first. Plain rows: an every-minute task alone
     * brings 1,445 of them, each minute.
     *
     * @return Collection<array-key, Collection<int, stdClass>>
     */
    private static function recentRuns(): Collection
    {
        return ScheduleRun::query()
            ->where('started_at', '>=', self::missedWindowStart())
            ->oldest('started_at')
            ->toBase()
            ->get(['task', 'expression', 'started_at'])
            ->groupBy('task');
    }

    /**
     * @param  Collection<int, stdClass>|null  $runs
     * @return list<int>
     */
    private static function startTimes(?Collection $runs): array
    {
        return array_values(($runs ?? collect())->map(fn (object $run): int => (int) strtotime((string) $run->started_at))->all());
    }

    private static function missedWindowStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subDay()->subMinutes(ScheduledTasks::GRACE_MINUTES);
    }
}
