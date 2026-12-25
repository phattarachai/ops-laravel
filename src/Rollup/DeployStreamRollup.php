<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Models\Deploy;

/**
 * `ops:deploy` run in a recorder app. The hub may have marked the release already, from the app's
 * heartbeat: that marker then takes the time and description given here.
 */
class DeployStreamRollup extends EntryStreamRollup
{
    public const string STREAM = 'dep';

    private const int SAME_DEPLOY_MINUTES = 10;

    public function stream(): string
    {
        return self::STREAM;
    }

    protected function store(array $entries, CarbonImmutable $minute): void
    {
        foreach ($entries as $entry) {
            $at = $this->time($entry['deployed_ms'] ?? null) ?? $minute;
            $release = (string) $this->text($entry['release'] ?? '', 100);

            $deploy = Deploy::query()
                ->where('app', $this->app)
                ->where('release', $release)
                ->whereBetween('deployed_at', [$at->subMinutes(self::SAME_DEPLOY_MINUTES), $at->addMinutes(self::SAME_DEPLOY_MINUTES)])
                ->latest('deployed_at')
                ->firstOr(fn (): Deploy => new Deploy);

            $deploy->fill(['app' => $this->app, 'release' => $release, 'description' => $this->text($entry['description'] ?? null) ?? $deploy->description, 'deployed_at' => $at])->save();
        }
    }
}
