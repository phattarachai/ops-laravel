<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\Signals\BuiltInSignals;

/**
 * Publishes the `app.health` probe: critical for an app that stopped sending, warning for one that
 * lost telemetry or whose telemetry the hub fails to store, and critical on the hub itself when it
 * cannot read the shared Redis. In that last case the apps are left as they were, since their
 * silence says nothing.
 */
final class AppHealthProbe
{
    public const string BUFFER_KEY = 'shared-buffer';

    private const int DROPPED_MINUTES = 15;

    public function publishBuffer(bool $readable): void
    {
        Ops::probe(
            BuiltInSignals::APP_HEALTH,
            self::BUFFER_KEY,
            $readable ? ProbeLevel::Ok : ProbeLevel::Critical,
            message: $readable ? 'The shared buffer can be read' : 'The hub cannot read the shared buffer',
        );
    }

    public function publishApps(): void
    {
        foreach (MonitoredApp::query()->get() as $app) {
            [$level, $message] = $this->reading($app);

            AppScope::run($app->app, fn () => Ops::probe(BuiltInSignals::APP_HEALTH, $app->app, $level, message: $message));
        }
    }

    /** @return array{0: ProbeLevel, 1: string} */
    private function reading(MonitoredApp $app): array
    {
        return match (true) {
            $app->isSilent() => [ProbeLevel::Critical, "{$app->app} last reported at {$app->last_seen_at->format('Y-m-d H:i')}"],
            ! $app->isCurrent() => [ProbeLevel::Warning, "{$app->app} is reporting, but its telemetry is stored only up to ".($app->rolled_until?->format('Y-m-d H:i') ?? 'nothing yet')],
            $app->dropped_at?->isAfter(now()->subMinutes(self::DROPPED_MINUTES)) === true => [ProbeLevel::Warning, "{$app->app} lost telemetry: its buffer was full, Redis was out of reach or emptied, or a minute could not be stored"],
            $app->isInMaintenance() => [ProbeLevel::Ok, "{$app->app} is in maintenance mode"],
            default => [ProbeLevel::Ok, "{$app->app} is reporting"],
        };
    }
}
