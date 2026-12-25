<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Models\ProbeState;

/** `Ops::probe()` calls made in a recorder app; the newest reading per signal and key wins. */
class ProbeStreamRollup extends EntryStreamRollup
{
    public const string STREAM = 'prb';

    public function stream(): string
    {
        return self::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        $rows = collect($entries)
            ->filter(fn (array $entry): bool => is_string($entry['signal'] ?? null) && ProbeLevel::tryFrom((string) $this->text($entry['level'] ?? null)) !== null)
            ->sortBy('observed_ms')
            ->map(fn (array $entry): array => [
                'app' => $this->app,
                'signal' => (string) $this->text($entry['signal'], 100),
                'key' => (string) $this->text($entry['key'] ?? ''),
                'level' => (string) $entry['level'],
                'value' => $this->float($entry['value'] ?? null),
                'message' => $this->text($entry['message'] ?? null, 500),
                'observed_at' => $this->time($entry['observed_ms'] ?? null) ?? $minute,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->keyBy(fn (array $row): string => "{$row['signal']}|{$row['key']}");

        $this->writeRows($rows, fn (array $rows): int => ProbeState::query()->upsert($rows, ['signal', 'key', 'app'], ['level', 'value', 'message', 'observed_at', 'updated_at']));
    }
}
