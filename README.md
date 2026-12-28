# Ops for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/phattarachai/ops-laravel.svg?style=flat-square)](https://packagist.org/packages/phattarachai/ops-laravel)
[![Tests](https://img.shields.io/github/actions/workflow/status/phattarachai/ops-laravel/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/phattarachai/ops-laravel/actions/workflows/run-tests.yml?query=branch%3Amain)
[![Code Style](https://img.shields.io/github/actions/workflow/status/phattarachai/ops-laravel/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/phattarachai/ops-laravel/actions/workflows/fix-php-code-style-issues.yml?query=branch%3Amain)
[![PHPStan](https://img.shields.io/github/actions/workflow/status/phattarachai/ops-laravel/phpstan.yml?branch=main&label=phpstan&style=flat-square)](https://github.com/phattarachai/ops-laravel/actions/workflows/phpstan.yml?query=branch%3Amain)
[![PHP Version](https://img.shields.io/packagist/dependency-v/phattarachai/ops-laravel/php?style=flat-square&label=php&logo=php&logoColor=white)](https://packagist.org/packages/phattarachai/ops-laravel)
![Laravel Version](https://img.shields.io/badge/laravel-12%20%7C%2013-FF2D20?style=flat-square&logo=laravel&logoColor=white)
[![Total Downloads](https://img.shields.io/packagist/dt/phattarachai/ops-laravel.svg?style=flat-square)](https://packagist.org/packages/phattarachai/ops-laravel)

Self-hosted Laravel monitoring that replaces Pulse: request, job, schedule and outgoing-HTTP telemetry, rollups, an
Inertia React dashboard, and alerting by mail and Slack. The framework-free math (rollups, latency histograms, alert rule
evaluation, incident lifecycle) lives in `core/`, under the `Phattarachai\OpsCore` namespace.

> **Status: 0.x.** The API can still change between minor versions until `v1.0`.

## What it records

| Recorder | Source | Lands in |
| --- | --- | --- |
| Incoming requests | terminable middleware (after the response is sent) → Redis minute buffer | `ops_http_rollups` (route × method × status × segment, minute + hour, latency histogram), `ops_http_user_rollups` (user × route per hour) |
| Outgoing calls | Laravel `Http` client events — every client, no per-integration code | `ops_outgoing_rollups` (endpoint × method × status × outcome) |
| Jobs | queue events, one row per attempt (wait, origin, parent job, schedule run) | `ops_job_runs` |
| Schedule | scheduler events, incl. skipped runs and `->command()` child processes | `ops_schedule_runs` |
| Security | 401 / 403 / 404 / 419 / 429 per IP and user, failed logins | `ops_signal_*` (`http.403`, `auth.failed`, …) |
| Host signals | `Ops::signal('cross_tenant', key: "user:{$id}", meta: ['tenant' => $slug])` | `ops_signal_rollups`, `ops_signal_values` |
| Probes | `Ops::probe('network', 'vpn', ProbeLevel::Critical, message: 'down')` | `ops_probe_states` |

A recorder never breaks the request or job it measures: every write is wrapped and fails silently. `ops:rollup` (every
minute) rolls each closed minute exactly once, `ops:alerts` (every minute, right after) evaluates the rules, and
`ops:prune` (daily) applies retention. All three are put on the scheduler for you.

## Install

```bash
composer require phattarachai/ops-laravel
php artisan migrate
php artisan ops:install      # config, the Ops page stub, @ops Vite alias, Tailwind wiring, default alert rules
npm run build
```

Requirements: Laravel 12 or 13, Inertia 2/3 with React, Tailwind v4, Redis 6.2+ for the buffer (`OPS_BUFFER=array`
keeps it in memory, for tests).

Migrations skip any table that already exists, so a host that built its own `ops_*` tables keeps its history.

## Dashboard

`/ops` (config `ops.path`): Overview, Incoming, Outgoing, Jobs, Schedules, Incidents, Rules and Settings. Every screen
renders the published `resources/js/pages/Ops.jsx`, which you can edit to render inside your own layout:

```jsx
import { Ops } from '@ops'
import { AppLayout } from '@/layouts/AppLayout'

export default (props) => <Ops {...props} layout={AppLayout} />   // any component taking { toolbar, children }
```

Text is English or Thai (`ops.locale`, default `app()->getLocale()`).

### Access

Local is always allowed. Elsewhere register a callback, or define a `viewOps` gate:

```php
Ops::auth(fn (Request $request) => $request->user()?->isAdmin() ?? false);
```

## Alerts

Rules live in `ops_rules` and are edited on the Rules page. Types: `threshold` (count per key in a window, or distinct
values of a meta field), `rate` (one signal as a share of another), `absence` (silent for N seconds) and `state` (a probe
at warning / critical). An incident opens once per rule × key, re-notifies after the cooldown (at once when it
escalates), and resolves after the rule has been clear for a while. Built-in signals: `job.run`, `job.failed`,
`schedule.run`, `schedule.failed`, `outgoing.call`, `outgoing.failed`, `http.user_route`, `http.{status}`, `auth.failed`.

`ops:install` seeds starting rules (production only): 403 ≥ 20 and 429 ≥ 10 per IP/user in 5 minutes, cross-tenant
probing ≥ 3 distinct tenants in 10 minutes, failed logins, one user flooding one route, repeated job failures, and
scheduled task health.

A page that loads many small files (thumbnails, avatars) can pass 120 requests a minute in normal use. List such routes
under **Settings › Retention & signals**, or in `signals.user_route_ignore`, and the flood rule never sees them. Their requests
still show on the Requests page.

A rule's **Remind about warnings** switch (`remind_warnings`) decides whether warning-level incidents get reminders.
Turn it off and a warning notifies when it opens and when it resolves, while critical incidents keep their reminders.
The seeded `schedule-health` rule has it off.

### Schedule health

`ops:alerts` publishes each scheduled task's last 24 h as the `schedule.health` probe. The Schedules page shows the
same numbers. The page marks a task **failing** when any run in the window failed. The probe is critical only while the
task is still failing: its last finished run failed, or at least half of its last four did (two or more). So the
incident of a single failure resolves once a later run succeeds. A task has **missed runs** (warning) when a cron tick
had no run or skip starting within 5 minutes after it. Three things keep that count honest:

- **Changed schedules.** Each cron expression is judged only from its first recorded run on that expression, so moving
  `dailyAt('01:06')` to `dailyAt('03:30')` doesn't count the new 03:30 tick as missed before it has ever run.
- **Deploys.** Ticks within 5 minutes either side of a deploy in `ops_deploys` are excused. During the cutover, cron
  can fire into a half-swapped release that records nothing. A deploy is recorded at the first `ops:rollup` on a new
  release (`OPS_RELEASE`, `REVISION` or git HEAD), or when the deploy script runs `php artisan ops:deploy`.
- **Maintenance mode.** While the app is down, `schedule:run` drops tasks that aren't `evenInMaintenanceMode()` without
  firing any event. Ops records those due ticks as `skipped` runs instead, so a long `migrate` behind `artisan down`
  doesn't read as missed. These rows come from the scheduler process itself, which makes them a more reliable signal
  than guessing the length of a deploy.

A `->runInBackground()` task shows as `running` until its process ends, then gets the real exit code and duration from
Laravel's `schedule:finish`. A process that is killed before that leaves its run `running`. So does a background task of a
recorder app that runs `->user()` through a `sudo` that drops the environment, which is how the run is recognised,
and on Laravel 12 a background run that `withoutOverlapping()` held back.

Channels are configured on the Settings page, each with a **Send test** button:

- **Mail** (on by default) — recipients, sender and one of your `config('mail.mailers')`.
- **Slack** — an incoming-webhook URL, stored encrypted.
- Your own: `Ops::channel('telegram', fn () => new TelegramChannel)` implementing `Phattarachai\OpsCore\Alerts\Contracts\IncidentChannel`.

## Several apps, one dashboard

Apps on one machine can share a dashboard. One app is the **hub**: it owns the `ops_*` tables, the dashboard and the
alerts. The others are **recorders**: they have no `ops_*` tables, no dashboard and no alerts, hold no credentials for
the hub's database, and only write to a Redis buffer they share with it. An app that sets no mode is `standalone`, which
is everything above.

```ini
# the hub                     # each recorder
OPS_MODE=hub                  OPS_MODE=recorder
OPS_APP=hub                   OPS_APP=shop
OPS_SHARED_REDIS_DB=0         OPS_SHARED_REDIS_DB=0
```

1. **Hub:** upgrade, set the variables, `php artisan migrate`, then `php artisan ops:install` (it adds the `app-health`
   alert rule) and `npm run build`.
2. **Recorder:** `composer require phattarachai/ops-laravel`, set the variables, `php artisan ops:install` (publishes the
   config, nothing else), then `php artisan ops:report` to check it. That command is the only one on its scheduler.

`OPS_APP` is a lower-case slug, unique among the apps. A recorder without a valid one records nothing, and `ops:report`
says so. Recorders are configured in their own `config/ops.php`: the hub's Settings page changes the hub's recorders only.

**The shared Redis.** Host and credentials come from one of the app's own connections (`OPS_SHARED_REDIS_CONNECTION`,
default `default`). The database number and the key prefix don't: they are `OPS_SHARED_REDIS_DB` and
`config('ops.shared.prefix')`, so apps with their own `REDIS_PREFIX` still meet the hub. Every app that can write there is
trusted: it could write as another app.

- **When the hub is down,** each app buffers up to `OPS_SHARED_MAX_MB` (default 16) and for three hours at most. At the
  cap it drops new telemetry and counts what it dropped, so a Redis with `noeviction` never fills up because of Ops.
- **When Redis is down,** a refused connection costs a recorder next to nothing. One that hangs costs about a second: the
  0.5 s of `ops.shared.timeout_seconds`, twice, because Laravel connects a second time. That process then stops trying for
  five seconds. Under php-fpm every request starts over, so while Redis hangs each request that records something waits
  that second. Lower the timeout if that is too much.
- **When something flushes that Redis database,** or Redis restarts from an old snapshot, the telemetry the hub had not
  stored yet is lost, up to two minutes while the hub runs. The hub notices at its next run, records those minutes as a
  gap for every app and warns through `app.health`. Give the buffer a database that nothing runs `FLUSHDB` on.
- **High-water marks are per app.** An app whose minute fails to roll is retried from that minute on the next run, while
  the others move on. A row the database refuses is skipped and reported; a minute that fails three runs in a row is given up.
- **Telemetry of the apps is a minute behind the hub's own.** The hub leaves an app's newest closed minute for the next run,
  because a minute already stored is not read again. Keep the clocks together (NTP): an app whose clock is more than a minute
  behind the hub's loses telemetry. So does one that takes longer than a minute to write.
- **Lost telemetry is not a missed run.** The hub remembers when it lost an app's telemetry (it was down for longer than
  the buffer lasts, the buffer was full or emptied, Redis was out of reach) and doesn't judge the scheduled runs of that time.

**What `ops:report` sends** every minute: the app's schedule with its timezones (how the hub knows a run was missed), its
Horizon supervisors, release and environment, and its queue depths. It is also the heartbeat. The `app.health` probe turns
critical when an app has not reported for `ops.hub.silent_after_minutes` (default 10), and warns when it lost telemetry or
the hub is behind with storing it. An app in maintenance mode keeps reporting, and its skipped runs don't count as missed.
If the hub can't read the shared Redis it alerts on that instead of calling every app silent. A silent app's own pages say
since when, with "Silent" in place of "Healthy".

**Rules** are evaluated for each app separately by default, with an incident per app and the app's name in the notice. A
rule can also be limited to one app, or count all apps together. A rule's environments are compared with the app's own.

**The dashboard** opens on all apps: totals, a row per app, and what needs attention. Incoming, Outgoing, Jobs, Schedules
and System show one app at a time, picked in the toolbar, because route, job and task names repeat between apps. User
names and route URIs are resolved for the hub's own telemetry only.

`php artisan ops:forget-app shop` takes a retired app off the hub. Its telemetry stays until retention removes it.

### Moving from standalone apps to a hub

An app that becomes a recorder leaves its own `ops_*` tables behind, unread. The hub starts its history from the first
report. Drop the old tables when you no longer need them.

## Host hooks

```php
Ops::segmentUsing(fn (User $user) => $user->role->value);          // the "segment" requests are split by
Ops::outgoingEndpointUsing(fn ($request) => 'vendor.orders');       // name outgoing calls (default: host)
Ops::resolveUsersUsing(fn (array $ids) => [...]);                   // id => ['name' => …, 'detail' => …, 'url' => …]
Ops::overviewBlocks(fn (TimeRange $range) => [...]);                // extra Overview status blocks
Ops::jobRunLinksUsing(fn (array $uuids) => [...]);                  // run uuid => [['label' => …, 'url' => …]] in a job's Latest runs
Ops::navLinks([['label' => 'Horizon', 'url' => url('horizon')]]);   // extra sidebar links
Ops::withoutRecording(fn () => ...);                                // skip telemetry for a block
```

`jobRunLinksUsing` is called once per job page with the uuids of the runs on screen, so answer with one grouped query.
A job page opened with `?run=<uuid>` highlights that run (all its attempts), adding it to the table when it is older than
the latest 30 — link back to it from your own logs.

Runtime settings (recorders on/off, ignore lists, retention, channels) are stored in `ops_settings`; a stored value wins
over the `config/ops.php` default of the same key.

Set `retention.routine_runs_days` (at least 1; 2 is a good value) to keep the successful runs of every-minute tasks for a
shorter time than `retention.runs_days`: they are most of the rows in `ops_schedule_runs`. Failures, skips, runs that
dispatched jobs and each task's latest success stay for `runs_days`, and missed-run alerts, which look back 24 hours, are
unaffected. Counts and charts of an every-minute task then only reach that far back.

## Development

```bash
composer install
vendor/bin/pest              # composer test
vendor/bin/pint              # composer format
vendor/bin/phpstan analyse   # composer analyse — larastan level 5, baselined
```

`core/` was the separate package `phattarachai/ops-core` before it moved in here. The namespace is unchanged, so an app that
imports a `Phattarachai\OpsCore` class needs no code change: updating this package removes the old one from the lock.

## License

MIT. See [LICENSE](LICENSE).

## ผู้พัฒนา

พัฒนาและดูแลโดย [บริษัท ภัทรชัย อาร์ทิซาน จำกัด](https://phattarachai.dev) (Phattarachai Artisan)
บริษัทที่ปรึกษาและพัฒนาเว็บ ที่เรียนรู้และแบ่งปันกับชุมชน Laravel
แพ็กเกจนี้แบ่งปันให้ชุมชนนำไปใช้และต่อยอดได้อย่างอิสระ

ดูแพ็กเกจอื่นของเราได้ที่ [phattarachai.dev/open-source](https://phattarachai.dev/open-source)
และติดต่อเราได้ที่ [phattarachai.dev](https://phattarachai.dev/#contact)
