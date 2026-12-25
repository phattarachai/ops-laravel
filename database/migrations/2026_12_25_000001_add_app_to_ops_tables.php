<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Names the source app on every telemetry row, for a hub that stores several apps. `''` is the app
 * that owns the tables, so existing rows need no backfill. `app` goes last in each unique key, which
 * keeps the key useful to the queries that lead with its other columns.
 */
return new class extends Migration
{
    /**
     * The ledger comes first, as in `ops:rollup`: the other way round, a rollup during the migration
     * and the migration would each wait for a table the other has locked.
     *
     * @var array<string, list<string>> table => the columns of its unique key, before `app`
     */
    private const array UNIQUE_KEYS = [
        'ops_rollup_ledger' => ['stream', 'bucket'],
        'ops_http_rollups' => ['grain', 'bucket', 'route', 'method', 'status', 'segment'],
        'ops_http_user_rollups' => ['bucket', 'route', 'user_id'],
        'ops_outgoing_rollups' => ['grain', 'bucket', 'endpoint', 'method', 'status', 'outcome'],
        'ops_signal_rollups' => ['bucket', 'signal', 'key'],
        'ops_signal_values' => ['bucket', 'signal', 'key', 'field', 'value'],
        'ops_probe_states' => ['signal', 'key'],
        'ops_slow_queries' => ['bucket', 'hash'],
        'ops_cache_rollups' => ['bucket', 'key'],
        'ops_queue_samples' => ['bucket', 'connection', 'queue'],
    ];

    /** @var list<string> */
    private const array KEYLESS_TABLES = ['ops_job_runs', 'ops_schedule_runs', 'ops_deploys', 'ops_incidents'];

    public function up(): void
    {
        $schema = $this->schema();

        $this->createApps($schema);

        foreach ([...array_keys(self::UNIQUE_KEYS), ...self::KEYLESS_TABLES] as $table) {
            $this->addColumn($schema, $table, 'app', fn (Blueprint $blueprint) => $blueprint->string('app', 64)->default(''));
        }

        foreach (self::UNIQUE_KEYS as $table => $columns) {
            $this->widenUniqueKey($schema, $table, $columns);
        }

        $this->addColumn($schema, 'ops_rules', 'app', fn (Blueprint $blueprint) => $blueprint->string('app', 64)->nullable());
        $this->addColumn($schema, 'ops_schedule_runs', 'run_uid', fn (Blueprint $blueprint) => $blueprint->string('run_uid', 26)->nullable());
        $this->addIndex($schema, 'ops_schedule_runs', ['app', 'run_uid'], unique: true);
        $this->addIndex($schema, 'ops_schedule_runs', ['app', 'started_at']);
        $this->addIndex($schema, 'ops_schedule_runs', ['app', 'task', 'started_at']);
        $this->addIndex($schema, 'ops_job_runs', ['app', 'started_at']);
    }

    public function down(): void
    {
        // Intentionally empty, as in the telemetry migration.
    }

    private function createApps(Builder $schema): void
    {
        if ($schema->hasTable('ops_apps')) {
            return;
        }

        $schema->create('ops_apps', function (Blueprint $table): void {
            $table->id();
            $table->string('app', 64)->unique();
            $table->string('name');
            $table->string('environment', 64);
            $table->json('manifest')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamp('rolled_until')->nullable();
            $table->unsignedBigInteger('dropped')->default(0);
            $table->timestamp('dropped_at')->nullable();
            $table->json('gaps')->nullable();
            $table->json('failed_minutes')->nullable();
            $table->timestamps();
        });
    }

    private function addColumn(Builder $schema, string $table, string $column, Closure $definition): void
    {
        if ($schema->hasTable($table) && ! $schema->hasColumn($table, $column)) {
            $schema->table($table, $definition);
        }
    }

    /** @param  list<string>  $columns */
    private function addIndex(Builder $schema, string $table, array $columns, bool $unique = false): void
    {
        if ($schema->hasTable($table) && ! $schema->hasIndex($table, $columns)) {
            $schema->table($table, fn (Blueprint $blueprint) => $unique ? $blueprint->unique($columns) : $blueprint->index($columns));
        }
    }

    /**
     * The new key exists before the old one goes. The old one is found by its columns, since a host
     * that built its own tables may have named it differently.
     *
     * @param  list<string>  $columns
     */
    private function widenUniqueKey(Builder $schema, string $table, array $columns): void
    {
        if (! $schema->hasTable($table)) {
            return;
        }

        if (! $schema->hasIndex($table, [...$columns, 'app'], 'unique')) {
            $schema->table($table, fn (Blueprint $blueprint) => $blueprint->unique([...$columns, 'app'], "{$table}_app_key"));
        }

        $old = collect($schema->getIndexes($table))->first(fn (array $index): bool => $index['unique'] && $index['columns'] === $columns);

        if ($old !== null) {
            $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($old['name']));
        }
    }

    private function schema(): Builder
    {
        return Schema::connection(config('ops.connection'));
    }
};
