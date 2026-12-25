<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Recorders;

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Str;
use Override;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Console\ReportCommand;
use Phattarachai\OpsLaravel\Enums\ScheduleRunStatus;
use Phattarachai\OpsLaravel\Settings\OpsSettings;
use Phattarachai\OpsLaravel\Support\OpsContext;
use Symfony\Component\Uid\Ulid;

/**
 * Schedule runs of a recorder app. A run gets a ULID here: it goes into the buffer twice, at start
 * and at the end, and the hub merges the two on it. A `->command()` task runs in a child process,
 * which learns the ULID from an environment variable it inherits.
 *
 * @phpstan-type RunEntry array{uid: string, task: string, expression: string, status: string, started_ms: int, finished_ms?: int, duration_ms?: int, exit_code?: int|null, exception_class?: string, exception_message?: string}
 */
final class SharedScheduleRecorder extends ScheduleRecorder
{
    public const string STREAM = 'run';

    public const string RUN_VARIABLE = 'OPS_SCHEDULE_RUN_UID';

    /** @var array<string, RunEntry> */
    private array $opened = [];

    public function __construct(OpsSettings $settings, private readonly MinuteBuffer $buffer)
    {
        parent::__construct($settings);
    }

    /** The recorder's own every-minute task: its heartbeat already says whether it runs. */
    public static function isOwnTask(Event $task): bool
    {
        return self::taskName($task) === ReportCommand::NAME;
    }

    #[Override]
    public function starting(ScheduledTaskStarting $event): void
    {
        if (! self::isOwnTask($event->task)) {
            parent::starting($event);
        }
    }

    #[Override]
    public function skipped(ScheduledTaskSkipped $event): void
    {
        if (! self::isOwnTask($event->task)) {
            parent::skipped($event);
        }
    }

    #[Override]
    protected function open(Event $task): void
    {
        $entry = $this->entry($task, ScheduleRunStatus::Running, CarbonImmutable::now());

        $this->opened[$task->mutexName()] = $entry;
        $this->shareWithChild($entry['uid']);
        OpsContext::stampScheduleRunUid($entry['uid']);
        $this->write($entry);
    }

    #[Override]
    protected function storeSkip(Event $task, CarbonImmutable $at): void
    {
        if (! self::isOwnTask($task)) {
            $this->write($this->entry($task, ScheduleRunStatus::Skipped, $at));
        }
    }

    #[Override]
    protected function adopt(string $command): void
    {
        $uid = $this->inheritedUid();

        $uid === null ? OpsContext::stampOrigin(OpsContext::CONSOLE) : OpsContext::stampScheduleRunUid($uid);
    }

    #[Override]
    protected function detach(Event $task): void
    {
        unset($this->opened[$task->mutexName()]);
        $this->shareWithChild(null);
        OpsContext::stampOrigin(OpsContext::CONSOLE);
    }

    #[Override]
    protected function closeDetached(Event $task, ScheduleRunStatus $status): void
    {
        $uid = $this->inheritedUid();

        if ($uid === null || self::isOwnTask($task)) {
            return;
        }

        // The ULID holds the time of the start, which this process has no other way to know.
        $startedMs = (int) Ulid::fromString($uid)->getDateTime()->format('Uv');
        $finishedMs = (int) CarbonImmutable::now()->getTimestampMs();

        $this->write([
            'uid' => $uid,
            'task' => self::taskName($task),
            'expression' => $task->getExpression(),
            'status' => $status->value,
            'started_ms' => $startedMs,
            'finished_ms' => $finishedMs,
            'duration_ms' => max(0, $finishedMs - $startedMs),
            'exit_code' => $task->exitCode,
        ]);
    }

    #[Override]
    protected function close(Event $task, ScheduleRunStatus $status, array $attributes): void
    {
        $this->guard(function () use ($task, $status, $attributes): void {
            $entry = $this->opened[$task->mutexName()] ?? null;

            if ($entry === null) {
                return;
            }

            unset($this->opened[$task->mutexName()]);
            $this->shareWithChild(null);
            OpsContext::stampOrigin(OpsContext::CONSOLE);

            $finishedMs = (int) CarbonImmutable::now()->getTimestampMs();
            $this->write([...$entry, ...$attributes, 'status' => $status->value, 'finished_ms' => $finishedMs, 'duration_ms' => max(0, $finishedMs - $entry['started_ms'])]);
        });
    }

    /** @return RunEntry */
    private function entry(Event $task, ScheduleRunStatus $status, CarbonImmutable $at): array
    {
        return [
            'uid' => (string) Str::ulid($at),
            'task' => self::taskName($task),
            'expression' => $task->getExpression(),
            'status' => $status->value,
            'started_ms' => (int) $at->getTimestampMs(),
        ];
    }

    /** @param  RunEntry  $entry */
    private function write(array $entry): void
    {
        $this->buffer->add(self::STREAM, now(), [], members: [json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
    }

    private function inheritedUid(): ?string
    {
        $uid = $_ENV[self::RUN_VARIABLE] ?? getenv(self::RUN_VARIABLE);

        return is_string($uid) && Str::isUlid($uid) ? $uid : null;
    }

    /** Symfony Process hands $_ENV and getenv() down to the task's shell. */
    private function shareWithChild(?string $uid): void
    {
        if ($uid === null) {
            unset($_ENV[self::RUN_VARIABLE]);
            putenv(self::RUN_VARIABLE);

            return;
        }

        $_ENV[self::RUN_VARIABLE] = $uid;
        putenv(self::RUN_VARIABLE."={$uid}");
    }
}
