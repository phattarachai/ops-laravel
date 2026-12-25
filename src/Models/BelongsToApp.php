<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Phattarachai\OpsLaravel\Hub\AppScope;

/** Telemetry with an `app` column: reads follow AppScope, and nothing changes while it is unset. */
trait BelongsToApp
{
    protected static function bootBelongsToApp(): void
    {
        static::addGlobalScope('app', function (Builder $query): void {
            $app = AppScope::current();

            if ($app !== null) {
                $query->where($query->qualifyColumn('app'), $app);
            }
        });
    }
}
