<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui;

use Inertia\Inertia;
use Inertia\Response;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\MonitoredApp;

/**
 * Every dashboard screen renders the one host page component (`Ops` by default, the stub that
 * ops:install publishes) with a `view` prop naming the screen, plus the shared `ops` prop.
 */
final class UiPage
{
    private const string FLASH_KEY = 'ops.flash';

    /** @param  array<string, mixed>  $props */
    public static function render(string $view, array $props = []): Response
    {
        return Inertia::render((string) config('ops.ui.component', 'Ops'), [
            ...$props,
            ...self::flash(),
            'view' => $view,
            'ops' => [
                'locale' => Format::locale(),
                'nav' => Nav::items(),
                'home_url' => route('ops.overview', AppScope::params()),
                'app_name' => config('app.name'),
                'environment' => app()->environment(),
                ...(Mode::isHub() ? ['apps' => self::apps()] : []),
            ],
        ]);
    }

    /**
     * A toast for the next page, translated through the package's JSON lang files.
     *
     * @param  array<string, string|int>  $vars
     */
    public static function toast(string $text, array $vars = [], string $tone = 'success'): void
    {
        session()->flash(self::FLASH_KEY, ['message' => __($text, $vars, Format::locale()), 'tone' => $tone]);
    }

    /**
     * The app filter of a hub.
     *
     * @return array{selected: string, silent_since: ?string, options: list<array{value: string, label: string}>}
     */
    private static function apps(): array
    {
        $current = AppScope::current();

        return [
            'selected' => $current === null ? AppKey::ALL : AppKey::token($current),
            'silent_since' => self::silentSince(),
            'options' => array_map(fn (string $app): array => ['value' => AppKey::token($app), 'label' => AppKey::label($app)], MonitoredApp::keys()),
        ];
    }

    /** When the selected app was last heard, once that is too long ago. */
    private static function silentSince(): ?string
    {
        $app = AppScope::isRemote() ? MonitoredApp::query()->where('app', AppScope::current())->first() : null;

        return $app?->isSilent() === true ? Format::date($app->last_seen_at) : null;
    }

    /** @return array{flash?: array{message: array{message: string, tone: string}}} */
    private static function flash(): array
    {
        $flash = session(self::FLASH_KEY);

        return is_array($flash) ? ['flash' => ['message' => $flash]] : [];
    }
}
