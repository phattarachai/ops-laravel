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
                'size' => (int) ($entry['size'] ?? 0),
                'pending' => $entry['pending'] ?? null,
                'delayed' => $entry['delayed'] ?? null,
                'reserved' => $entry['reserved'] ?? null,
                'oldest_wait_seconds' => $entry['oldest_wait_seconds'] ?? null,
            ])
            ->keyBy(fn (array $row): string => "{$row['connection']}|{$row['queue']}");

        QueueSample::query()->upsert($rows->values()->all(), ['bucket', 'connection', 'queue', 'app'], QueueSampler::DEPTHS);
    }
}
