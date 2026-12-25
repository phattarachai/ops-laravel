<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Tests\Fixtures;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Buffer\MinuteData;
use Phattarachai\OpsLaravel\Hub\ArraySharedStore;
use Phattarachai\OpsLaravel\Hub\DroppedWrites;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use RedisException;

/** An in-memory store that fails on demand: altogether, or for one app's runs in one minute (`*` for every minute). */
final class FaultyStore implements SharedStore
{
    public bool $down = false;

    public ?string $failingApp = null;

    public string $failingMinute = '';

    public ?DroppedWrites $droppedWrites = null;

    private ArraySharedStore $store;

    public function __construct()
    {
        $this->store = new ArraySharedStore;
    }

    public function buffer(string $app): MinuteBuffer
    {
        return new readonly class($this, $app, $this->store->buffer($app)) implements MinuteBuffer
        {
            public function __construct(private FaultyStore $faults, private string $app, private MinuteBuffer $buffer) {}

            public function add(string $stream, DateTimeInterface $at, array $increments, array $maxima = [], array $members = []): void
            {
                $this->buffer->add($stream, $at, $increments, $maxima, $members);
            }

            public function read(string $stream, DateTimeInterface $minute): MinuteData
            {
                throw_if($stream === 'run' && $this->app === $this->faults->failingApp && in_array($this->faults->failingMinute, [$minute->format('H:i'), '*'], true), RedisException::class, 'read error on connection');

                return $this->buffer->read($stream, $minute);
            }

            public function forget(string $stream, DateTimeInterface $minute): void
            {
                $this->buffer->forget($stream, $minute);
            }
        };
    }

    public function beat(string $app, array $manifest): void
    {
        $this->store->beat($app, $manifest);
    }

    public function lastBeat(string $app): array
    {
        return $this->store->lastBeat($app);
    }

    public function beats(): array
    {
        throw_if($this->down, RedisException::class, 'Connection refused');

        return $this->store->beats();
    }

    public function takeDropped(string $app): DroppedWrites
    {
        return $this->droppedWrites ?? new DroppedWrites;
    }

    public function lastDrain(): ?CarbonImmutable
    {
        return $this->store->lastDrain();
    }

    public function markDrain(CarbonImmutable $at): void
    {
        $this->store->markDrain($at);
    }

    public function forget(string $app): void
    {
        $this->store->forget($app);
    }
}
