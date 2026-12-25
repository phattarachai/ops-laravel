<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Recorders\SharedScheduleRecorder;

/**
 * A run arrives when it starts and again when it ends, often in different minutes. A start never
 * overwrites a row, so a minute retried late cannot reopen a finished run.
 */
class ScheduleRunStreamRollup extends EntryStreamRollup
{
    private const array OUTCOME = ['status', 'finished_at', 'duration_ms', 'exit_code', 'exception_class', 'exception_message', 'updated_at'];

    public function stream(): string
    {
        return SharedScheduleRecorder::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        $rows = collect($entries)
            ->filter(fn (array $entry): bool => is_string($entry['uid'] ?? null) && ScheduleRunStatus::tryFrom((string) ($entry['status'] ?? '')) !== null)
            ->sortBy('started_ms')
            ->map($this->row(...));

        [$started, $ended] = $rows->partition(fn (array $row): bool => $row['status'] === ScheduleRunStatus::Running->value);

        foreach ($started->chunk(500) as $chunk) {
            ScheduleRun::query()->insertOrIgnore($chunk->values()->all());
        }

        foreach ($ended->chunk(500) as $chunk) {
            ScheduleRun::query()->upsert($chunk->values()->all(), ['app', 'run_uid'], self::OUTCOME);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function row(array $entry): array
    {
        return [
            'app' => $this->app,
            'run_uid' => mb_substr((string) $entry['uid'], 0, 26),
            'task' => $this->text($entry['task'] ?? '') ?? '',
            'expression' => $this->text($entry['expression'] ?? '') ?? '',
            'status' => (string) $entry['status'],
            'started_at' => $this->time($entry['started_ms'] ?? null) ?? now(),
            'finished_at' => $this->time($entry['finished_ms'] ?? null),
            'duration_ms' => $entry['duration_ms'] ?? null,
            'exit_code' => $entry['exit_code'] ?? null,
            'exception_class' => $this->text($entry['exception_class'] ?? null),
            'exception_message' => $this->text($entry['exception_message'] ?? null, 1010),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
