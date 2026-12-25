<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Models;

use Carbon\CarbonImmutable;
use Override;
use Phattarachai\OpsLaravel\Hub\AppKey;

/**
 * One recorder app the hub has heard from. The hub itself has no row.
 *
 * @property int $id
 * @property string $app
 * @property string $name
 * @property string $environment
 * @property array<string, mixed>|null $manifest
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $rolled_until the last minute rolled in full: its high-water mark
 * @property int $dropped
 * @property CarbonImmutable|null $dropped_at
 */
final class MonitoredApp extends OpsModel
{
    /** How far behind an app's roll-up may be before its schedule can no longer be judged. */
    private const int STALE_ROLLUP_MINUTES = 5;

    protected $table = 'ops_apps';

    /** @return list<string> every `app` value telemetry can carry, the hub's own first */
    public static function keys(): array
    {
        return [AppKey::OWN, ...array_values(self::query()->orderBy('app')->pluck('app')->all())];
    }

    public function isSilent(): bool
    {
        return $this->last_seen_at->isBefore(CarbonImmutable::now()->subMinutes($this->silentAfterMinutes()));
    }

    /** Heard from recently and rolled up to date, so a missing run really is missing. */
    public function isCurrent(): bool
    {
        return ! $this->isSilent()
            && $this->rolled_until?->isAfter(CarbonImmutable::now()->subMinutes(self::STALE_ROLLUP_MINUTES)) === true;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'last_seen_at' => 'immutable_datetime',
            'rolled_until' => 'immutable_datetime',
            'dropped' => 'integer',
            'dropped_at' => 'immutable_datetime',
        ];
    }

    private function silentAfterMinutes(): int
    {
        return max(2, (int) config('ops.hub.silent_after_minutes', 10));
    }
}
