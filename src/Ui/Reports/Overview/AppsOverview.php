<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui\Reports\Overview;

use Illuminate\Support\Collection;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Ui\Format;
use Phattarachai\OpsLaravel\Ui\TimeFilter;

/**
 * A hub's "all apps" additions to the Overview: one row per app, and what needs attention app by
 * app, since the same job name in two apps is two different jobs.
 */
final readonly class AppsOverview
{
    private const array TONES = ['danger', 'warning'];

    public function __construct(private TimeFilter $filter, private OverviewReport $report) {}

    /** @return array{apps: list<array<string, mixed>>, attention: list<array<string, mixed>>} */
    public function props(): array
    {
        $known = MonitoredApp::query()->orderBy('app')->get()->keyBy('app');
        $areas = collect(MonitoredApp::keys())
            ->mapWithKeys(fn (string $app): array => [AppKey::token($app) => AppScope::run($app, fn (): Collection => collect($this->report->areas())->keyBy('key'))]);

        return [
            'apps' => $areas->map(fn (Collection $app, string $token): array => $this->row($token, $app, $known->get($token)))->values()->all(),
            'attention' => $areas->flatMap(fn (Collection $app, string $token): array => $this->attention($token, $app))->values()->all(),
        ];
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $areas
     * @return array<string, mixed>
     */
    private function row(string $token, Collection $areas, ?MonitoredApp $app): array
    {
        return [
            'app' => $this->label($token),
            'url' => route('ops.overview', ['app' => $token, ...$this->filter->params()]),
            'health' => $this->health($areas, $app),
            'last_seen' => Format::date($app?->last_seen_at),
            'last_seen_iso' => $app?->last_seen_at->toIso8601String(),
            'requests' => $areas['incoming']['stats'][0]['value'],
            'server_errors' => $areas['incoming']['stats'][1]['value'],
            'failed_jobs' => $areas['jobs']['stats'][1]['value'],
            'failed_runs' => $areas['schedules']['stats'][1]['value'],
            'open_incidents' => $areas['incidents']['stats'][0]['value'],
        ];
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $areas
     * @return array{tone: string, label: string}|null null when nothing is wrong
     */
    private function health(Collection $areas, ?MonitoredApp $app): ?array
    {
        if ($app?->isSilent() === true) {
            return ['tone' => 'danger', 'label' => 'Silent'];
        }

        return $areas->pluck('health')
            ->filter(fn (array $health): bool => in_array($health['tone'], self::TONES, true))
            ->sortBy(fn (array $health): int => (int) array_search($health['tone'], self::TONES, true))
            ->first();
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $areas
     * @return list<array<string, mixed>>
     */
    private function attention(string $token, Collection $areas): array
    {
        return array_values($areas
            ->flatMap(fn (array $area): array => $area['attention'])
            ->map(fn (array $row): array => [...$row, 'app' => $this->label($token), 'url' => $row['url'].(str_contains($row['url'], '?') ? '&' : '?').'app='.$token])
            ->all());
    }

    private function label(string $token): string
    {
        return AppKey::label($token === AppKey::SELF ? AppKey::OWN : $token);
    }
}
