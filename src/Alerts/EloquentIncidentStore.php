<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Alerts;

use Illuminate\Database\Eloquent\Builder;
use Phattarachai\OpsCore\Alerts\Contracts\IncidentStore;
use Phattarachai\OpsCore\Alerts\Incident as CoreIncident;
use Phattarachai\OpsCore\Alerts\IncidentStatus;
use Phattarachai\OpsLaravel\Models\Incident;

final readonly class EloquentIncidentStore implements IncidentStore
{
    /** @param  string|null  $app  the app incidents are read for and saved under; null outside a hub, where there is one */
    public function __construct(private ?string $app = null) {}

    public function openFor(int|string $ruleId): array
    {
        return Incident::query()
            ->where('rule_id', $ruleId)
            ->when($this->app !== null, fn (Builder $query) => $query->where('app', $this->app))
            ->where('status', IncidentStatus::Open)
            ->get()
            ->map(fn (Incident $incident): CoreIncident => $incident->toCore())
            ->values()
            ->all();
    }

    public function save(CoreIncident $incident): CoreIncident
    {
        $model = $incident->id === null ? new Incident : Incident::query()->findOrNew($incident->id);
        $model->fill(Incident::attributesFrom($incident));

        if ($this->app !== null) {
            $model->app = $this->app;
        }

        $model->save();

        return $incident->withId($model->id);
    }
}
