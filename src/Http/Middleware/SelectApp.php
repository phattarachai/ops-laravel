<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppScope;
use Phattarachai\OpsLaravel\Models\MonitoredApp;
use Phattarachai\OpsLaravel\Ui\Nav;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hub's app filter: `?app=shop`, `?app=self` (the hub's own telemetry) or `?app=all`. Every link
 * names its app, since two browser tabs may show two; the session remembers it for a URL without one. The area pages list routes, jobs and tasks by name, which
 * only means something within one app, so they send "all apps" to the Overview.
 */
final class SelectApp
{
    private const string SESSION_KEY = 'ops.app';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $app = $this->selected($request);

        if ($app === null && $request->isMethod('GET') && Nav::isAreaPage($request)) {
            return redirect()->route('ops.overview');
        }

        return AppScope::run($app, fn (): Response => $next($request));
    }

    private function selected(Request $request): ?string
    {
        $token = $request->query('app');

        if (is_string($token) && $this->isKnown($token)) {
            $request->session()->put(self::SESSION_KEY, $token);
        }

        $token = (string) $request->session()->get(self::SESSION_KEY, AppKey::ALL);

        return match (true) {
            $token === AppKey::SELF => AppKey::OWN,
            $token === AppKey::ALL, ! $this->isKnown($token) => null,
            default => $token,
        };
    }

    private function isKnown(string $token): bool
    {
        return in_array($token, [AppKey::ALL, AppKey::SELF], true) || MonitoredApp::query()->where('app', $token)->exists();
    }
}
