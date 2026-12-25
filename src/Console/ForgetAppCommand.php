<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Console;

use Illuminate\Console\Command;
use Phattarachai\OpsLaravel\Hub\SharedStore;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\ProbeState;

/** For an app that was retired or renamed: it stops alerting, and its telemetry ages out as usual. */
final class ForgetAppCommand extends Command
{
    protected $signature = 'ops:forget-app {app : The OPS_APP of an app that no longer reports}';

    protected $description = 'Take a retired app off the Ops hub, so its silence no longer alerts';

    public function handle(SharedStore $store): int
    {
        $app = (string) $this->argument('app');

        if (MonitoredApp::query()->where('app', $app)->doesntExist()) {
            $this->components->error("The hub knows no app called {$app}.");

            return self::FAILURE;
        }

        $store->forget($app);
        ProbeState::query()->where('app', $app)->delete();
        MonitoredApp::query()->where('app', $app)->delete();

        $this->components->info("{$app} forgotten. If it is still running it comes back with its next report.");

        return self::SUCCESS;
    }
}
