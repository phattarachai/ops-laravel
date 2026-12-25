<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Console;

use Illuminate\Console\Command;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Rollup\DeployStreamRollup;
use Phattarachai\OpsLaravel\Samplers\DeployRecorder;

final class DeployCommand extends Command
{
    protected $signature = 'ops:deploy {release? : Release name or SHA (default: detected)} {--description= : Shown on the deploy marker}';

    protected $description = 'Record a deploy marker for the Ops charts';

    public function handle(DeployRecorder $deploys): int
    {
        $release = $this->argument('release') ?? DeployRecorder::currentRelease();

        if (! is_string($release) || $release === '') {
            $this->components->error('No release given and none could be detected.');

            return self::FAILURE;
        }

        $description = $this->option('description');
        $this->record($deploys, $release, is_string($description) ? $description : null);
        $this->components->info("Deploy {$release} recorded.");

        return self::SUCCESS;
    }

    private function record(DeployRecorder $deploys, string $release, ?string $description): void
    {
        if (! Mode::isRecorder()) {
            $deploys->record($release, $description);

            return;
        }

        app(MinuteBuffer::class)->add(DeployStreamRollup::STREAM, now(), [], members: [
            json_encode(['release' => $release, 'description' => $description, 'deployed_ms' => (int) now()->getTimestampMs()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        ]);
    }
}
