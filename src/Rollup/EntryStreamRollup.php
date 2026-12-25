<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Phattarachai\OpsLaravel\Buffer\MinuteData;

/**
 * A stream of whole records rather than counters: what a recorder app would have written straight
 * to the tables, sent as JSON set members. Only the hub rolls these.
 */
abstract class EntryStreamRollup extends StreamRollup
{
    /** @param  list<array<string, mixed>>  $entries */
    abstract protected function store(array $entries, CarbonImmutable $minute): void;

    protected function write(CarbonImmutable $minute, MinuteData $data): void
    {
        $entries = array_values(array_filter(array_map(fn (string $member): mixed => json_decode($member, true), $data->members), is_array(...)));

        if ($entries !== []) {
            $this->store($entries, $minute);
        }
    }

    /** Recorders send epoch milliseconds, since their timezone need not be the hub's. */
    protected function time(mixed $milliseconds): ?CarbonImmutable
    {
        return is_numeric($milliseconds)
            ? CarbonImmutable::createFromTimestampMs((int) $milliseconds, (string) config('app.timezone'))
            : null;
    }

    /** Cut to the column, without the NUL bytes Postgres refuses: one bad value would fail the whole minute. */
    protected function text(mixed $value, int $length = 255): ?string
    {
        return is_scalar($value) ? mb_substr(str_replace("\0", '', (string) $value), 0, $length) : null;
    }
}
