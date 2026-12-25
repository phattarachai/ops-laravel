<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Models\Deploy;

/** `ops:deploy` run in a recorder app. */
class DeployStreamRollup extends EntryStreamRollup
{
    public const string STREAM = 'dep';

    public function stream(): string
    {
        return self::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        foreach ($entries as $entry) {
            Deploy::query()->create([
                'app' => $this->app,
                'release' => (string) $this->text($entry['release'] ?? '', 100),
                'description' => $this->text($entry['description'] ?? null),
                'deployed_at' => $this->time($entry['deployed_ms'] ?? null) ?? $minute,
            ]);
        }
    }
}
