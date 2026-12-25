<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;

final readonly class StreamRollups
{
    public function __construct(
        private RequestStreamRollup $requests,
        private OutgoingStreamRollup $outgoing,
        private SignalStreamRollup $signals,
        private QueryStreamRollup $queries,
        private CacheStreamRollup $cache,
        private ScheduleRunStreamRollup $scheduleRuns,
        private JobRunStreamRollup $jobRuns,
        private QueueSampleStreamRollup $queueSamples,
        private ProbeStreamRollup $probes,
        private DeployStreamRollup $deploys,
    ) {}

    /** @return list<StreamRollup> */
    public function all(): array
    {
        return [$this->requests, $this->outgoing, $this->signals, $this->queries, $this->cache];
    }

    /**
     * Every stream a recorder app sends, schedule runs before the jobs that link to them.
     *
     * @return list<StreamRollup>
     */
    public function forApp(string $app, MinuteBuffer $buffer): array
    {
        return array_map(
            fn (StreamRollup $rollup): StreamRollup => $rollup->forApp($app, $buffer),
            [$this->scheduleRuns, $this->jobRuns, $this->queueSamples, $this->probes, $this->deploys, ...$this->all()],
        );
    }
}
