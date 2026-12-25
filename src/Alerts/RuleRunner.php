<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Alerts;

use DateTimeImmutable;
use Phattarachai\OpsCore\Alerts\AlertEngine;
use Phattarachai\OpsCore\Alerts\IncidentNotice;
use Phattarachai\OpsCore\Alerts\IncidentStatus;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\Incident;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Models\Rule;

/**
 * Evaluates a rule once, or on a hub once per app it covers: every app on its own by default, one
 * app, or all apps counted together. Each app has its own incidents, so the same job failing in two
 * apps is two incidents.
 */
final readonly class RuleRunner
{
    /** @param  array<string, string>  $environments  app => the environment it runs in, for the rule's environment list */
    private function __construct(private DateTimeImmutable $now, private array $environments) {}

    public static function at(DateTimeImmutable $now): self
    {
        $environments = [AppKey::OWN => (string) app()->environment()];

        return new self($now, Mode::isHub() ? [...$environments, ...MonitoredApp::query()->orderBy('app')->pluck('environment', 'app')->all()] : $environments);
    }

    /** @return list<IncidentNotice> */
    public function run(Rule $rule): array
    {
        if (! Mode::isHub()) {
            return app(AlertEngine::class)->runRule($rule->toSpec(), $this->now, $this->environments[AppKey::OWN]);
        }

        $targets = $this->targets($rule);
        $notices = [];

        foreach ($targets as $app) {
            $notices = [...$notices, ...(array) rescue(fn (): array => $this->runFor($rule, $app), [])];
        }

        foreach ($this->abandoned($rule, $targets) as $app) {
            $notices = [...$notices, ...(array) rescue(fn (): array => $this->runFor($rule, $app, applies: false), [])];
        }

        return $notices;
    }

    /** @return list<IncidentNotice> */
    private function runFor(Rule $rule, string $app, bool $applies = true): array
    {
        $together = $app === AppKey::ALL;
        $spec = $rule->toSpec($together ? null : AppKey::label($app), $applies);
        $environment = $this->environments[$app] ?? $this->environments[AppKey::OWN];

        return AppScope::run(
            $together ? null : $app,
            fn (): array => app()->makeWith(AlertEngine::class, ['app' => $app])->runRule($spec, $this->now, $environment),
        );
    }

    /** @return list<string> */
    private function targets(Rule $rule): array
    {
        return match ($rule->app) {
            null => array_map(strval(...), array_keys($this->environments)),
            AppKey::SELF => [AppKey::OWN],
            default => [$rule->app],
        };
    }

    /**
     * Apps with an open incident the rule no longer covers, since it was narrowed or the app was
     * forgotten: nothing would ever resolve those.
     *
     * @param  list<string>  $targets
     * @return list<string>
     */
    private function abandoned(Rule $rule, array $targets): array
    {
        return array_values(Incident::query()
            ->where('rule_id', $rule->id)
            ->where('status', IncidentStatus::Open)
            ->whereNotIn('app', $targets)
            ->distinct()
            ->pluck('app')
            ->all());
    }
}
