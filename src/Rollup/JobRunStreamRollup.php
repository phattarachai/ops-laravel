<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Enums\JobRunStatus;
use Phattarachai\OpsLaravel\Models\JobRun;
use Phattarachai\OpsLaravel\Models\ScheduleRun;
use Phattarachai\OpsLaravel\Recorders\SharedJobRecorder;

/** One row per attempt, linked to its schedule run by looking the run's ULID up. */
class JobRunStreamRollup extends EntryStreamRollup
{
    public function stream(): string
    {
        return SharedJobRecorder::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        $entries = collect($entries)
            ->filter(fn (array $entry): bool => is_string($entry['job_class'] ?? null) && JobRunStatus::tryFrom((string) $this->text($entry['status'] ?? null)) !== null)
            ->map(fn (array $entry): array => [...$entry, 'schedule_run_uid' => (string) $this->text($entry['schedule_run_uid'] ?? null)])
            ->sortBy('started_ms');

        $runIds = ScheduleRun::query()
            ->where('app', $this->app)
            ->whereIn('run_uid', $entries->pluck('schedule_run_uid')->filter()->unique()->values())
            ->pluck('id', 'run_uid');

        $this->writeRows(
            $entries->map(fn (array $entry): array => $this->row($entry, $runIds[$entry['schedule_run_uid']] ?? null)),
            fn (array $rows): bool => JobRun::query()->insert($rows),
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function row(array $entry, ?int $scheduleRunId): array
    {
        return [
            'app' => $this->app,
            'schedule_run_id' => $scheduleRunId,
            'job_class' => (string) $this->text($entry['job_class']),
            'status' => (string) $entry['status'],
            'attempts' => $this->integer($entry['attempts'] ?? null, min: 1) ?? 1,
            'started_at' => $this->time($entry['started_ms'] ?? null) ?? now(),
            'finished_at' => $this->time($entry['finished_ms'] ?? null),
            'duration_ms' => $this->integer($entry['duration_ms'] ?? null),
            'wait_ms' => $this->integer($entry['wait_ms'] ?? null),
            'exception_message' => $this->text($entry['exception_message'] ?? null, 1010),
            ...collect(['uuid', 'queue', 'connection', 'exception_class', 'domain_type', 'domain_id', 'origin', 'parent_uuid'])
                ->mapWithKeys(fn (string $column): array => [$column => $this->text($entry[$column] ?? null)])
                ->all(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
