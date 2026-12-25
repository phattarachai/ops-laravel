<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui;

use Illuminate\Http\Request;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Ops;

final class Nav
{
    /** @var list<array{label: string, route: string, icon: string, group: string|null}> */
    private const array PAGES = [
        ['label' => 'Overview', 'route' => 'ops.overview', 'icon' => 'layout-dashboard', 'group' => null],
        ['label' => 'Incoming', 'route' => 'ops.requests', 'icon' => 'arrow-down-left', 'group' => 'Traffic'],
        ['label' => 'Outgoing', 'route' => 'ops.outgoing', 'icon' => 'arrow-up-right', 'group' => 'Traffic'],
        ['label' => 'Jobs', 'route' => 'ops.jobs', 'icon' => 'layers', 'group' => 'Background'],
        ['label' => 'Schedules', 'route' => 'ops.schedules', 'icon' => 'calendar-clock', 'group' => 'Background'],
        ['label' => 'System', 'route' => 'ops.system', 'icon' => 'gauge', 'group' => 'Background'],
        ['label' => 'Incidents', 'route' => 'ops.incidents', 'icon' => 'bell', 'group' => 'Alerts'],
        ['label' => 'Rules', 'route' => 'ops.rules', 'icon' => 'scroll-text', 'group' => 'Alerts'],
        ['label' => 'Settings', 'route' => 'ops.settings', 'icon' => 'wrench', 'group' => 'Alerts'],
    ];

    /** The pages about one app's routes, jobs and tasks. */
    private const array AREA_ROUTES = ['ops.requests', 'ops.outgoing', 'ops.jobs', 'ops.schedules', 'ops.system'];

    public static function isAreaPage(Request $request): bool
    {
        return $request->routeIs(...self::AREA_ROUTES, ...array_map(fn (string $route): string => "{$route}.*", self::AREA_ROUTES));
    }

    /** @return list<array{label: string, url: string, icon: string, group: string|null, active: bool, external: bool}> */
    public static function items(): array
    {
        $pages = array_map(fn (array $page): array => [
            'label' => $page['label'],
            'url' => route($page['route'], AppScope::params()),
            'icon' => $page['icon'],
            'group' => $page['group'],
            'active' => self::isActive($page['route']),
            'external' => false,
        ], self::pages());

        return [...$pages, ...Ops::navLinks()];
    }

    /** @return list<array{label: string, route: string, icon: string, group: string|null}> */
    private static function pages(): array
    {
        return Mode::isHub() && AppScope::current() === null
            ? array_values(array_filter(self::PAGES, fn (array $page): bool => ! in_array($page['route'], self::AREA_ROUTES, true)))
            : self::PAGES;
    }

    private static function isActive(string $route): bool
    {
        return $route === 'ops.overview' ? request()->routeIs($route) : request()->routeIs($route, "{$route}.*");
    }
}
