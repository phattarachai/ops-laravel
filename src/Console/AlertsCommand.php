<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Console;

use Illuminate\Console\Command;
use Phattarachai\OpsLaravel\Alerts\NoticeDispatcher;
use Phattarachai\OpsLaravel\Alerts\RuleRunner;
use Phattarachai\OpsLaravel\Models\Rule;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\Samplers\ScheduleHealthProbe;

/**
 * Evaluates every rule once (scheduled right after ops:rollup) and sends what the incident
 * lifecycle decided. A rule that throws is reported and skipped.
 */
final class AlertsCommand extends Command
{
    protected $signature = 'ops:alerts';

    protected $description = 'Evaluate Ops alert rules and send incident notices';

    public function handle(NoticeDispatcher $dispatcher, ScheduleHealthProbe $schedules): int
    {
        if (! Ops::recording()) {
            return self::SUCCESS;
        }

        rescue(fn (): int => $schedules->publish(), 0);

        $runner = RuleRunner::at(now()->toDateTimeImmutable());
        $notices = [];

        foreach (Rule::query()->orderBy('id')->get() as $rule) {
            $notices = [...$notices, ...(array) rescue(fn (): array => $runner->run($rule), [])];
        }

        $sent = $dispatcher->dispatch($notices);

        $this->components->info(count($notices)." notices, {$sent} deliveries.");

        return self::SUCCESS;
    }
}
