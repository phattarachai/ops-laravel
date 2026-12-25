<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Ui;

use Closure;
use Illuminate\Support\Facades\Cache;
use Phattarachai\OpsLaravel\Hub\AppKey;
use Phattarachai\OpsLaravel\Hub\AppScope;

/**
 * Every report reads through here: stale-while-revalidate (fresh 60 s, stale to 300 s),
 * versioned so refresh busts it, and closed days cached per date outside the version.
 */
final class OpsCache
{
    public const int FRESH_SECONDS = 60;

    public const int STALE_SECONDS = 300;

    /** The refresh lock expires on its own, so a failed release can't block refreshes forever. */
    public const int LOCK_SECONDS = 60;

    private const string VERSION_KEY = 'ops:ui:cache-version';

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    public static function remember(string $key, callable $callback): mixed
    {
        return Cache::flexible(self::key($key), [self::FRESH_SECONDS, self::STALE_SECONDS], self::inScope($callback), self::lock());
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    public static function rememberClosedDays(string $key, callable $callback): mixed
    {
        return Cache::flexible('ops:ui:closed:'.self::scope()."{$key}:".today()->toDateString(), [3600, 7200], self::inScope($callback), self::lock());
    }

    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 0);
    }

    public static function bust(): void
    {
        Cache::forever(self::VERSION_KEY, self::version() + 1);
    }

    /** Empty without a hub's app filter, so a standalone app keeps its keys. */
    private static function scope(): string
    {
        $app = AppScope::current();

        return $app === null ? '' : 'app:'.AppKey::token($app).':';
    }

    /**
     * A stale value is refreshed after the response, when the request's app filter is gone.
     *
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return Closure(): TValue
     */
    private static function inScope(callable $callback): Closure
    {
        $app = AppScope::current();

        return fn (): mixed => AppScope::run($app, $callback(...));
    }

    /** @return array{seconds: int} */
    private static function lock(): array
    {
        return ['seconds' => self::LOCK_SECONDS];
    }

    private static function key(string $key): string
    {
        return 'ops:ui:v'.self::version().':'.self::scope().$key;
    }
}
