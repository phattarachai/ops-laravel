<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Closure;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Models\MonitoredApp;

/**
 * The app every telemetry query is limited to, applied by the BelongsToApp global scope. Null, the
 * only value outside a hub, reads every row.
 */
final class AppScope
{
    private static ?string $app = null;

    /** @var array<string, mixed>|null */
    private static ?array $manifest = null;

    public static function current(): ?string
    {
        return self::$app;
    }

    /** Reading an app other than the running one, whose schedule, queues, routes and users are not ours. */
    public static function isRemote(): bool
    {
        return self::$app !== null && self::$app !== AppKey::OWN;
    }

    /**
     * The query that keeps a hub's link on the app it was built for, whatever another browser tab picks.
     *
     * @return array{app?: string}
     */
    public static function params(): array
    {
        return match (true) {
            ! Mode::isHub() => [],
            self::$app === null => ['app' => AppKey::ALL],
            default => ['app' => AppKey::token(self::$app)],
        };
    }

    /** How many minutes later than the hub's own the telemetry in scope is stored. */
    public static function lagMinutes(): int
    {
        return Mode::isHub() && self::$app !== AppKey::OWN ? AppDrain::LAG_MINUTES : 0;
    }

    /**
     * What the scoped remote app last said about itself, see AppManifest.
     *
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        return self::$manifest ??= self::isRemote()
            ? MonitoredApp::query()->where('app', self::$app)->first()->manifest ?? []
            : [];
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(?string $app, Closure $callback): mixed
    {
        [$previousApp, $previousManifest] = [self::$app, self::$manifest];
        [self::$app, self::$manifest] = [$app, null];

        try {
            return $callback();
        } finally {
            [self::$app, self::$manifest] = [$previousApp, $previousManifest];
        }
    }
}
