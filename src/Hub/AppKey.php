<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

/**
 * The value of every `app` column. The app that owns the tables (standalone, or the hub itself) is
 * always `''`, so its history stays its own whatever its name becomes; a recorder's rows carry its
 * `ops.app`. `self` and `all` name the hub itself and "every app together" in URLs and rules.
 */
final class AppKey
{
    public const string OWN = '';

    public const string SELF = 'self';

    public const string ALL = 'all';

    private const string PATTERN = '/^[a-z][a-z0-9_-]{0,63}$/';

    public static function configured(): string
    {
        return (string) config('ops.app');
    }

    /** Whether a recorder may use this key: a lower-case slug, starting with a letter, that is not a reserved word. */
    public static function isValid(string $key): bool
    {
        return preg_match(self::PATTERN, $key) === 1 && ! in_array($key, [self::SELF, self::ALL], true);
    }

    /** How people see an `app` column value. */
    public static function label(string $app): string
    {
        if ($app !== self::OWN) {
            return $app;
        }

        return self::configured() !== '' ? self::configured() : (string) config('app.name');
    }

    /** The `?app=` value for an `app` column value. */
    public static function token(string $app): string
    {
        return $app === self::OWN ? self::SELF : $app;
    }
}
