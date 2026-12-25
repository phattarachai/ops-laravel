<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Buffer\ArrayMinuteBuffer;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;

/** In-memory and unbounded, for tests (`OPS_BUFFER=array`). */
final class ArraySharedStore implements SharedStore
{
    /** @var array<string, MinuteBuffer> */
    private array $buffers = [];

    /** @var array<string, array<string, mixed>> */
    private array $beats = [];

    private ?CarbonImmutable $lastDrain = null;

    public function buffer(string $app): MinuteBuffer
    {
        return $this->buffers[$app] ??= new ArrayMinuteBuffer;
    }

    public function beat(string $app, array $manifest): void
    {
        $this->beats[$app] = $manifest;
    }

    public function lastBeat(string $app): array
    {
        return $this->beats[$app] ?? [];
    }

    public function beats(): array
    {
        return $this->beats;
    }

    public function takeDropped(string $app): DroppedWrites
    {
        return new DroppedWrites;
    }

    public function lastDrain(): ?CarbonImmutable
    {
        return $this->lastDrain;
    }

    public function markDrain(CarbonImmutable $at): void
    {
        $this->lastDrain = $at;
    }

    public function forget(string $app): void
    {
        unset($this->beats[$app]);
    }
}
