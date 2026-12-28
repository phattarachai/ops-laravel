<?php

declare(strict_types=1);

return [

    /*
    | Master switch. When false Ops records nothing, rolls nothing and serves no dashboard.
    */
    'enabled' => env('OPS_ENABLED', true),

    /*
    | `standalone` records, rolls up, alerts on and shows this app alone. For several apps on one
    | machine, make one the `hub` and the others `recorder`: a recorder has no ops_* tables, no
    | dashboard and no alerts, and only writes to a Redis buffer it shares with the hub.
    */
    'mode' => env('OPS_MODE', 'standalone'),

    /*
    | This app's key on the hub: a lower-case slug, unique among the apps. A recorder records
    | nothing without one. On the hub it is only the label of its own telemetry.
    */
    'app' => env('OPS_APP'),

    /*
    | The Redis buffer recorders and hub share. Host and credentials come from `connection`, one of
    | this app's Redis connections; `database` and `prefix` replace that connection's own, and must
    | be the same in every app. An app that reaches `max_megabytes` (its telemetry not yet rolled,
    | which only builds up while the hub is down) drops telemetry until the hub catches up.
    */
    'shared' => [
        'connection' => env('OPS_SHARED_REDIS_CONNECTION', 'default'),
        'database' => env('OPS_SHARED_REDIS_DB', 0),
        'prefix' => 'ops-shared:',
        'max_megabytes' => env('OPS_SHARED_MAX_MB', 16),
        'ttl_seconds' => 3 * 3600,
        'timeout_seconds' => 0.5,
    ],

    /*
    | Hub only: minutes without a report from an app before its `app.health` probe turns critical.
    */
    'hub' => [
        'silent_after_minutes' => 10,
    ],

    /*
    | The database connection the ops_* tables live on. Null uses the default connection.
    */
    'connection' => env('OPS_DB_CONNECTION'),

    /*
    | Dashboard URI prefix and the middleware it runs behind (Ops::check() is added on top).
    */
    'path' => env('OPS_PATH', 'ops'),

    'middleware' => ['web'],

    /*
    | The host Inertia page every screen renders (published by ops:install as
    | resources/js/pages/Ops.jsx). Set enabled to false to record without a dashboard.
    */
    'ui' => [
        'enabled' => true,
        'component' => 'Ops',

        // Jobs page grouping: ordered namespace prefix => group label (first match wins).
        'job_groups' => [],
        'collapsed_job_groups' => [],
    ],

    /*
    | Hot-path buffer for request, outgoing and signal counters: one hash per minute.
    | `redis` needs Redis 6.2+ (ZADD GT). `array` keeps everything in memory (tests).
    */
    'buffer' => [
        'driver' => env('OPS_BUFFER', 'redis'),
        'connection' => env('OPS_REDIS_CONNECTION'),
        'prefix' => 'ops',
        'ttl_seconds' => 3 * 3600,
    ],

    /*
    | Register ops:rollup and ops:alerts (every minute) and ops:prune (daily) on the host scheduler,
    | or ops:report (every minute) in a recorder app.
    */
    'schedule' => true,

    /*
    | Run origin stamped on every job a request dispatches: the first matching path pattern
    | wins. Scheduled tasks stamp `schedule`, artisan commands `console`.
    */
    'origins' => [
        'api/*' => 'api',
        '*' => 'web',
    ],

    /*
    | Defaults for every runtime setting. Anything here can be overridden from the settings
    | page; the stored value wins over this file.
    */
    'recorders' => [
        'requests' => [
            'enabled' => true,
            'paths' => ['*'],
            'ignore' => ['livewire/*', '_debugbar/*', 'telescope/*', 'horizon/*', 'pulse/*', 'up'],
        ],
        'outgoing' => [
            'enabled' => true,
            'ignore_hosts' => [],
        ],
        'jobs' => [
            'enabled' => true,
            'ignore' => [],
        ],
        'schedule' => [
            'enabled' => true,
        ],
        'security' => [
            'enabled' => true,
            'statuses' => [401, 403, 404, 419, 429],
        ],
        'queries' => [
            'enabled' => true,
            'threshold_ms' => 500,
        ],
        'cache' => [
            'enabled' => true,
            'sample_rate' => 0.1,
        ],
        'queues' => [
            'enabled' => true,
            'queues' => [],
        ],
        'system' => [
            'enabled' => true,
        ],
        'exceptions' => [
            'enabled' => true,
        ],
    ],

    /*
    | Server probe thresholds in percent (system.memory, system.disk, system.load = load / cpus).
    */
    'thresholds' => [
        'system.memory' => ['warning' => 85, 'critical' => 95],
        'system.disk' => ['warning' => 85, 'critical' => 95],
        'system.load' => ['warning' => 90, 'critical' => 150],
    ],

    /*
    | Release shown on deploy markers. Null detects a REVISION file or the git HEAD.
    */
    'release' => env('OPS_RELEASE'),

    /*
    | Alert channels. Mail is on by default and sends through one of the host's mailers;
    | recipients, sender, mailer and the Slack webhook are set on the settings page.
    */
    'channels' => [
        'mail' => [
            'enabled' => true,
            'recipients' => [],
            'mailer' => null,
            'from_address' => null,
            'from_name' => null,
        ],
        'slack' => [
            'enabled' => false,
            'webhook_url' => null,
        ],
    ],

    /*
    | Language of notices and the dashboard (`en` or `th`). Null follows app()->getLocale().
    */
    'locale' => null,

    'signals' => [
        'user_route_floor' => 30,

        // Routes left out of the `http.user_route` signal, by route name or URI as the Requests page
        // shows them (`*` matches anything): one page that loads hundreds of thumbnails is not a flood.
        // Their requests are still recorded.
        'user_route_ignore' => [],
    ],

    'retention' => [
        'minute_days' => 7,
        'hour_days' => 365,
        'user_days' => 30,
        'runs_days' => 30,
        // Shorter retention for the successful runs of every-minute tasks, most of the rows in
        // ops_schedule_runs. Null keeps them for runs_days; days without them read as idle.
        'routine_runs_days' => null,
        'signal_days' => 7,
    ],

    /*
    | Setting keys stored encrypted in ops_settings.
    */
    'secret_settings' => [
        'channels.slack.webhook_url',
    ],

];
