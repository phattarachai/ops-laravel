<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

it('upgrades the tables of a standalone app, locking them in the order ops:rollup does', function (): void {
    config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false], 'ops.connection' => 'legacy']);
    $migrations = collect(glob(dirname(__DIR__, 3).'/database/migrations/*.php'))->sort()->values();
    $migrations->reject(fn (string $path): bool => str_contains($path, 'add_app'))->each(fn (string $path) => (require $path)->up());
    DB::connection('legacy')->table('ops_rollup_ledger')->insert(['stream' => 'req', 'bucket' => '2026-10-08 10:15:00']);

    $changed = [];
    Event::listen(function (QueryExecuted $query) use (&$changed): void {
        if ($query->connectionName === 'legacy' && Str::startsWith($query->sql, ['alter table', 'create unique index', 'create index', 'drop index'])) {
            $changed[] = Str::match('/ops_\w+?(?=")/', Str::after($query->sql, Str::startsWith($query->sql, 'alter') ? 'table' : ' on '));
        }
    });

    (require $migrations->first(fn (string $path): bool => str_contains($path, 'add_app')))->up();

    expect(collect($changed)->reject('ops_apps')->first())->toBe('ops_rollup_ledger')
        ->and(DB::connection('legacy')->table('ops_rollup_ledger')->value('app'))->toBe('');
});
