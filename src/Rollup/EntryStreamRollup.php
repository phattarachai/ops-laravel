<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Rollup;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Phattarachai\OpsLaravel\Buffer\MinuteData;
use Phattarachai\OpsLaravel\Models\RollupLedger;
use RuntimeException;

/**
 * A stream of whole records rather than counters: what a recorder app would have written straight
 * to the tables, sent as JSON set members. Only the hub rolls these.
 */
abstract class EntryStreamRollup extends StreamRollup
{
    /** What an integer column holds on every database: Postgres has no unsigned type. */
    protected const int MAX_INTEGER = 2_147_483_647;

    private const int MIN_TIME_MS = 946_684_800_000;

    /** SQLSTATE classes of a value or row the database will never take, whoever tries. */
    private const array REFUSED_STATES = ['21', '22', '23'];

    /** @param  list<array<string, mixed>>  $entries */
    abstract protected function store(array $entries, CarbonImmutable $minute): void;

    protected function write(CarbonImmutable $minute, MinuteData $data): void
    {
        $entries = array_values(array_filter(array_map(fn (string $member): mixed => json_decode($member, true), $data->members), is_array(...)));

        if ($entries !== []) {
            $this->store($entries, $minute);
        }
    }

    /**
     * Write in chunks. A chunk the database refuses goes row by row, so a bad row costs only itself:
     * failing the minute would lose every row in it, and hold the app's mark back meanwhile.
     *
     * @param  iterable<array-key, array<string, mixed>>  $rows
     * @param  Closure(array<int, mixed>): mixed  $write
     */
    protected function writeRows(iterable $rows, Closure $write): void
    {
        $refused = 0;
        $reason = null;

        foreach (collect($rows)->chunk(500) as $chunk) {
            if (! $this->refusal($write, array_values($chunk->all())) instanceof QueryException) {
                continue;
            }

            foreach ($chunk as $row) {
                $refusal = $this->refusal($write, [$row]);
                $refused += $refusal instanceof QueryException ? 1 : 0;
                $reason ??= $refusal;
            }
        }

        if ($reason instanceof QueryException) {
            report(new RuntimeException("The database refused {$refused} `{$this->stream()}` rows of {$this->app}.", previous: $reason));
        }
    }

    /** A whole number that fits its column: out of range is brought to the nearest that does, not a number is null. */
    protected function integer(mixed $value, int $min = 0): ?int
    {
        return is_numeric($value) ? (int) max($min, min(self::MAX_INTEGER, (float) $value)) : null;
    }

    protected function float(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** Recorders send epoch milliseconds, since their timezone need not be the hub's. */
    protected function time(mixed $milliseconds): ?CarbonImmutable
    {
        return is_numeric($milliseconds) && $milliseconds >= self::MIN_TIME_MS && $milliseconds <= now()->addDay()->getTimestampMs()
            ? CarbonImmutable::createFromTimestampMs((int) $milliseconds, (string) config('app.timezone'))
            : null;
    }

    /** Cut to the column, without the NUL bytes Postgres refuses: one bad value would fail the whole minute. */
    protected function text(mixed $value, int $length = 255): ?string
    {
        return is_scalar($value) ? mb_substr(str_replace("\0", '', (string) $value), 0, $length) : null;
    }

    /**
     * Write inside a savepoint, so a refusal leaves the minute's transaction usable.
     *
     * @param  Closure(array<int, mixed>): mixed  $write
     * @param  list<array<string, mixed>>  $rows
     */
    private function refusal(Closure $write, array $rows): ?QueryException
    {
        try {
            RollupLedger::query()->getConnection()->transaction(fn (): mixed => $write($rows));

            return null;
        } catch (QueryException $exception) {
            return in_array(substr((string) $exception->getCode(), 0, 2), self::REFUSED_STATES, true) ? $exception : throw $exception;
        }
    }
}
