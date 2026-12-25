<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Tests;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Override;
use Phattarachai\OpsLaravel\Hub\SharedConnection;
use Phattarachai\OpsLaravel\Ops;
use Phattarachai\OpsLaravel\OpsServiceProvider;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Tests may share a Redis server with real apps, so they stay in the last database. */
    public const int REDIS_DATABASE = 15;

    /** @var array<string, mixed> config the next application boots with, see bootAs() */
    private static array $bootConfig = [];

    #[Override]
    protected function tearDown(): void
    {
        self::$bootConfig = [];
        Ops::flush();

        parent::tearDown();
    }

    /**
     * Start over as another app of the machine: a hub with its tables, or a recorder without any.
     *
     * @param  array<string, mixed>  $config
     */
    public function bootAs(string $mode, ?string $app = null, array $config = []): void
    {
        self::$bootConfig = ['ops.mode' => $mode, 'ops.app' => $app, ...$config];
        ConsoleApplication::forgetBootstrappers();
        $this->refreshApplication();

        if ($mode !== 'recorder') {
            $this->artisan('migrate')->assertSuccessful();
        }
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [InertiaServiceProvider::class, OpsServiceProvider::class];
    }

    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('ops.buffer.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ops.shared.database', self::REDIS_DATABASE);
        $app['config']->set('database.redis.default.database', self::REDIS_DATABASE);
        $app['config']->set('database.redis.default.url');
        $app['config']->set('database.redis.cache.database', self::REDIS_DATABASE);
        $app['config']->set('database.redis.cache.url');
        $app['config']->set('database.default', 'testing');
        // Nothing else to connect to: the framework's own entries point at a local server by default.
        $app['config']->set('database.connections', ['testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        $app['config']->set('view.paths', [__DIR__.'/resources/views']);
        $app['config']->set('inertia.testing.ensure_pages_exist', false);

        foreach (self::$bootConfig as $key => $value) {
            $app['config']->set($key, $value);
        }

        // Testbench runs this after the provider's register(), which is where an app adds the connection.
        SharedConnection::register();
    }
}
