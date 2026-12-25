<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;

/** What recorder apps and the hub share: one minute buffer per app and a register of the apps. */
interface SharedStore
{
    public function buffer(string $app): MinuteBuffer;

    /** @param  array<string, mixed>  $manifest */
    public function beat(string $app, array $manifest): void;

    /** @return array<string, mixed> the manifest one app sent last */
    public function lastBeat(string $app): array;

    /** @return array<string, array<string, mixed>> app => the manifest it sent last */
    public function beats(): array;

    /** What the app lost to a full buffer, or to a Redis it could not reach, since the last call. */
    public function takeDropped(string $app): DroppedWrites;

    /** Strike an app off the register. */
    public function forget(string $app): void;
}
