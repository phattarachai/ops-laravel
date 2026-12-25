<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Models\QueueSample;
use Phattarachai\OpsLaravel\Samplers\QueueSampler;

class QueueSampleStreamRollup extends EntryStreamRollup
{
    public const string STREAM = 'que';

    public function stream(): string
    {
        return self::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        $rows = collect($entries)
            ->filter(fn (array $entry): bool => is_string($entry['connection'] ?? null) && is_string($entry['queue'] ?? null))
            ->map(fn (array $entry): array => [
                'app' => $this->app,
                'bucket' => $minute,
                'connection' => (string) $this->text($entry['connection'], 64),
                'queue' => (string) $this->text($entry['queue']),
                'size' => $this->integer($entry['size'] ?? null) ?? 0,
                'pending' => $this->integer($entry['pending'] ?? null),
                'delayed' => $this->integer($entry['delayed'] ?? null),
                'reserved' => $this->integer($entry['reserved'] ?? null),
                'oldest_wait_seconds' => $this->integer($entry['oldest_wait_seconds'] ?? null),
            ])
            ->keyBy(fn (array $row): string => "{$row['connection']}|{$row['queue']}");

        $this->writeRows($rows, fn (array $rows): int => QueueSample::query()->upsert($rows, ['bucket', 'connection', 'queue', 'app'], QueueSampler::DEPTHS));
    }
}
