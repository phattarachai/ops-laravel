<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui\Reports\Schedules;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Recorders\ScheduleRecorder;
use Phattarachai\OpsLaravel\Ui\Format;
use Phattarachai\OpsLaravel\Ui\Reports\Jobs\JobIdentity;

/**
 * The live schedule (`app(Schedule::class)->events()` for this environment), grouped by the task
 * name the recorder writes (or, on a hub reading another app, the schedule that app sent), so one task scheduled by several cron calls is one row.
 */
final class ScheduledTasks
{
    public const int GRACE_MINUTES = 5;

    /**
     * @return Collection<string, Collection<int, Event>>
     */
    public static function events(): Collection
    {
        if (AppScope::isRemote()) {
            return self::remoteEvents();
        }

        // A web request has not loaded routes/console.php, where most apps keep their schedule.
        app(Kernel::class)->bootstrap();

        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => $event->runsInEnvironment(app()->environment()))
            ->groupBy(fn (Event $event): string => ScheduleRecorder::taskName($event));
    }

    /** Ticks before this have had their grace period, and a run that covered one is stored by now. */
    public static function judgedUntil(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->subMinutes(self::GRACE_MINUTES + AppScope::lagMinutes());
    }

    /**
     * When the scoped app's telemetry was lost, widened by the grace period in which a run of an
     * earlier tick may have started: such a tick says nothing.
     *
     * @return list<array{int, int}> unix seconds [from, to]
     */
    public static function gaps(): array
    {
        $gaps = AppScope::isRemote() ? MonitoredApp::query()->where('app', AppScope::current())->first()->gaps ?? [] : [];

        return array_map(fn (array $gap): array => [$gap[0] - self::GRACE_MINUTES * 60, $gap[1]], $gaps);
    }

    /** Whether Horizon hides the task, as the app that schedules it sees it. */
    public static function isSilenced(string $task): bool
    {
        return AppScope::isRemote()
            ? collect(AppScope::manifest()['schedule'] ?? [])->contains(fn (array $entry): bool => $entry['task'] === $task && $entry['silenced'])
            : JobIdentity::isSilenced($task);
    }

    public static function decode(string $token): ?string
    {
        $task = Format::fromBase64url($token);

        return $task !== null && self::events()->has($task) ? $task : null;
    }

    /**
     * Unix timestamps of every tick of the events in [$from, $to), sorted and unique.
     *
     * @param  Collection<int, Event>  $events
     * @return list<int>
     */
    public static function ticks(Collection $events, CarbonInterface $from, CarbonInterface $to, int $limit = 2000): array
    {
        $ticks = $events->flatMap(fn (Event $event): array => self::eventTicks($event, $from, $to, $limit))->unique()->sort()->values()->all();

        return array_slice($ticks, 0, $limit);
    }

    /**
     * The schedule the app sent the hub, as events that are only read, never run.
     *
     * @return Collection<string, Collection<int, Event>>
     */
    private static function remoteEvents(): Collection
    {
        return collect(AppScope::manifest()['schedule'] ?? [])
            ->groupBy('task')
            ->map(fn (Collection $entries): Collection => $entries->map(
                fn (array $entry): Event => new Event(app(CacheEventMutex::class), $entry['task'], $entry['timezone'])->cron($entry['expression']),
            )->values());
    }

    /**
     * @return list<int>
     */
    private static function eventTicks(Event $event, CarbonInterface $from, CarbonInterface $to, int $limit): array
    {
        $cron = new CronExpression($event->getExpression());
        $timezone = self::timezone($event);
        $ticks = [];
        $cursor = CarbonImmutable::instance($from);

        while (count($ticks) < $limit) {
            $next = CarbonImmutable::instance($cron->getNextRunDate($cursor, 0, true, $timezone));

            if ($next->greaterThanOrEqualTo($to)) {
                break;
            }

            $ticks[] = $next->getTimestamp();
            $cursor = $next->addMinute();
        }

        return $ticks;
    }

    private static function timezone(Event $event): string
    {
        $timezone = $event->timezone ?: config('app.timezone');

        return $timezone instanceof DateTimeZone ? $timezone->getName() : (string) $timezone;
    }
}
