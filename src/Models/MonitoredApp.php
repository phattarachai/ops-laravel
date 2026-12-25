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
 * @property list<array{int, int}>|null $gaps unix seconds [from, to] in which telemetry was lost, oldest first
 * @property array<string, int>|null $failed_minutes "stream|timestamp" => runs it failed in
 */
final class MonitoredApp extends OpsModel
{
    /** How far behind an app's roll-up may be before its schedule can no longer be judged. */
    private const int STALE_ROLLUP_MINUTES = 5;

    /** As long as the schedule pages look back for a missed run. */
    private const int KEEP_GAPS_DAYS = 15;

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

    public function isInMaintenance(): bool
    {
        return ($this->manifest['maintenance'] ?? false) === true;
    }

    /** Telemetry of these minutes, both included, is lost: a run that is not there may well have run. */
    public function recordGap(CarbonImmutable $from, CarbonImmutable $to): self
    {
        $oldest = CarbonImmutable::now()->subDays(self::KEEP_GAPS_DAYS)->getTimestamp();
        $gaps = collect([...$this->gaps ?? [], [$from->startOfMinute()->getTimestamp(), $to->startOfMinute()->getTimestamp() + 59]])
            ->filter(fn (array $gap): bool => $gap[1] >= $oldest)
            ->sortBy(fn (array $gap): int => $gap[0]);
        $merged = [];

        foreach ($gaps as [$start, $end]) {
            $last = array_key_last($merged);

            if ($last !== null && $start <= $merged[$last][1] + 1) {
                $merged[$last][1] = max($merged[$last][1], $end);

                continue;
            }

            $merged[] = [$start, $end];
        }

        return $this->fill(['gaps' => $merged]);
    }

    /** Makes the app's health a warning for a while, see AppHealthProbe. 0 writes: how many is unknown. */
    public function recordLoss(int $writes): self
    {
        return $this->fill(['dropped' => $this->dropped + $writes, 'dropped_at' => CarbonImmutable::now()]);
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
            'gaps' => 'array',
            'failed_minutes' => 'array',
        ];
    }

    private function silentAfterMinutes(): int
    {
        return max(2, (int) config('ops.hub.silent_after_minutes', 10));
    }
}
