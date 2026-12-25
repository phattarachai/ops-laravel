<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use DateTimeZone;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Phattarachai\OpsLaravel\Recorders\ScheduleRecorder;
use Phattarachai\OpsLaravel\Recorders\SharedScheduleRecorder;
use Phattarachai\OpsLaravel\Samplers\DeployRecorder;
use Phattarachai\OpsLaravel\Settings\OpsSettings;
use Phattarachai\OpsLaravel\Ui\Reports\Jobs\JobIdentity;
use Phattarachai\OpsLaravel\Ui\Reports\Jobs\JobQueues;

/**
 * What only the app itself knows and the hub needs: its schedule (to tell a missed run), its
 * Horizon plan, its release and its environment. `ops:report` sends it every minute, which also
 * makes it the app's heartbeat.
 */
final readonly class AppManifest
{
    public function __construct(private OpsSettings $settings) {}

    /**
     * @param  array<string, mixed>  $previous  the manifest sent last
     * @return array{seen_ms: int, name: string, environment: string, maintenance: bool, release: string|null, release_ms: int, requests: bool, schedule: list<array{task: string, expression: string, timezone: string, silenced: bool}>, supervisors: list<array<string, mixed>>, silenced: list<string>}
     */
    public function build(array $previous = []): array
    {
        $now = (int) now()->getTimestampMs();
        $release = DeployRecorder::currentRelease();

        return [
            'seen_ms' => $now,
            'name' => (string) config('app.name'),
            'environment' => (string) app()->environment(),
            'maintenance' => app()->isDownForMaintenance(),
            'release' => $release,
            'release_ms' => ($previous['release'] ?? null) === $release ? (int) ($previous['release_ms'] ?? $now) : $now,
            'requests' => $this->settings->bool('recorders.requests.enabled'),
            'schedule' => $this->schedule(),
            'supervisors' => JobQueues::supervisors(),
            'silenced' => array_values(array_filter((array) config('horizon.silenced', []), is_string(...))),
        ];
    }

    /** @return list<array{task: string, expression: string, timezone: string, silenced: bool}> */
    private function schedule(): array
    {
        return array_values(collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => $event->runsInEnvironment(app()->environment()) && ! SharedScheduleRecorder::isOwnTask($event))
            ->map(fn (Event $event): array => [
                'task' => mb_substr(ScheduleRecorder::taskName($event), 0, 255),
                'expression' => $event->getExpression(),
                'timezone' => $this->timezone($event),
                'silenced' => JobIdentity::isSilenced(ScheduleRecorder::taskName($event)),
            ])
            ->all());
    }

    private function timezone(Event $event): string
    {
        $timezone = $event->timezone ?: config('app.timezone');

        return $timezone instanceof DateTimeZone ? $timezone->getName() : (string) $timezone;
    }
}
