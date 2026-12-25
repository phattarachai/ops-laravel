<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Enums;

/**
 * `standalone`: one app that records, rolls up, alerts and shows its own telemetry.
 * `recorder`: only writes to the shared buffer. `hub`: standalone, plus every recorder's buffer.
 */
enum Mode: string
{
    case Standalone = 'standalone';
    case Recorder = 'recorder';
    case Hub = 'hub';

    public static function current(): self
    {
        return self::tryFrom((string) config('ops.mode')) ?? self::Standalone;
    }

    public static function isRecorder(): bool
    {
        return self::current() === self::Recorder;
    }

    public static function isHub(): bool
    {
        return self::current() === self::Hub;
    }
}
