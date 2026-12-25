<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Recorders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Override;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Enums\JobRunStatus;
use Phattarachai\OpsLaravel\Settings\OpsSettings;
use Phattarachai\OpsLaravel\Support\OpsContext;
use Throwable;

/**
 * Job attempts of a recorder app: the row JobRecorder would insert, sent through the buffer with
 * the ULID of the schedule run that dispatched it instead of a row id.
 */
final class SharedJobRecorder extends JobRecorder
{
    public const string STREAM = 'job';

    /** @var array<string, string|null> attempt => schedule run ULID, taken before the job can change the context */
    private array $runUids = [];

    public function __construct(OpsSettings $settings, private readonly MinuteBuffer $buffer)
    {
        parent::__construct($settings);
    }

    #[Override]
    protected function startMeta(Job $job, string $connection, CarbonInterface $startedAt): array
    {
        $meta = parent::startMeta($job, $connection, $startedAt);
        $this->runUids[$this->attemptKey($meta)] = OpsContext::scheduleRunUid();

        return $meta;
    }

    #[Override]
    protected function store(array $meta, JobRunStatus $status, ?Throwable $exception): void
    {
        $runUid = Arr::pull($this->runUids, $this->attemptKey($meta));
        $finishedAt = CarbonImmutable::now();

        $this->buffer->add(self::STREAM, $finishedAt, [], members: [json_encode([
            ...Arr::except($meta, ['started_at', 'schedule_run_id']),
            'uid' => (string) Str::ulid(),
            'schedule_run_uid' => $runUid,
            'status' => $status->value,
            'started_ms' => (int) $meta['started_at']->getTimestampMs(),
            'finished_ms' => (int) $finishedAt->getTimestampMs(),
            'duration_ms' => (int) $meta['started_at']->diffInMilliseconds($finishedAt),
            'exception_class' => $exception instanceof Throwable ? $exception::class : null,
            'exception_message' => $exception instanceof Throwable ? Str::limit($exception->getMessage(), 1000) : null,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
    }

    /** @param  array{uuid: string|null, job_class: string, attempts: int, started_at: CarbonInterface}  $meta */
    private function attemptKey(array $meta): string
    {
        return "{$meta['uuid']}|{$meta['job_class']}|{$meta['attempts']}|{$meta['started_at']->getTimestampMs()}";
    }
}
