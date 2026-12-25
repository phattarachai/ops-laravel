<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppManifest;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Rollup\QueueSampleStreamRollup;
use Phattarachai\OpsLaravel\Samplers\QueueSampler;

/** The one command a recorder app schedules: its heartbeat, its manifest and its queue depths. */
final class ReportCommand extends Command
{
    public const string NAME = 'ops:report';

    protected $signature = self::NAME;

    protected $description = 'Tell the Ops hub this app is alive, what it schedules and how deep its queues are';

    public function handle(SharedStore $store, AppManifest $manifest, QueueSampler $queues, MinuteBuffer $buffer): int
    {
        $app = AppKey::configured();

        if (! AppKey::isValid($app)) {
            $this->components->error("Set OPS_APP to a lower-case slug such as `shop` (now `{$app}`; `self` and `all` are reserved). Nothing is recorded until then.");

            return self::FAILURE;
        }

        if (! config('ops.enabled')) {
            return self::SUCCESS;
        }

        $store->beat($app, $manifest->build($store->lastBeat($app)));

        $now = CarbonImmutable::now();
        $samples = array_map(
            fn (array $row): string => json_encode([...$row, 'bucket' => null], JSON_THROW_ON_ERROR),
            $queues->readAll($now->startOfMinute()),
        );

        if ($samples !== []) {
            $buffer->add(QueueSampleStreamRollup::STREAM, $now, [], members: $samples);
        }

        $this->components->info("Reported {$app} to the hub.");

        return self::SUCCESS;
    }
}
