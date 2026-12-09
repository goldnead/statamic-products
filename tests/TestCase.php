<?php

namespace Goldnead\StatamicProducts\Tests;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\ServiceProvider;
use Goldnead\StatamicProducts\Support\AccessContainers;
use Goldnead\StatamicProducts\Support\ContentKinds;
use Goldnead\StatamicProducts\Support\RefTarget;
use Goldnead\StatamicProducts\Support\SessionTypes;
use Goldnead\StatamicProducts\Support\SoldHandles;
use Goldnead\StatamicProducts\Tests\Support\FakeGateway;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected const BRAND_GUARD = 'Goldnead\BrandContext\Http\Middleware\GuardSetup';

    /** A test that boots brand-context's own provider leaves the alias to it. */
    protected bool $registerGuardAlias = true;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected FakeGateway $gateway;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [
            \Goldnead\StatamicPayments\ServiceProvider::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The fake is the point, not a convenience: a test that needs the
        // network is a test that gets skipped.
        $this->gateway = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gateway);
    }

    /**
     * The addon's own tables and those of the payments sibling.
     *
     * This hook, not setUp(), on purpose: a loadMigrationsFrom() call made
     * after parent::setUp() sees the database already set up, migrates the
     * paths on top and rolls them back in tearDown, which makes every test pay
     * for a full migration. Here they join the migration the test bed runs
     * anyway.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/goldnead/statamic-payments/database/migrations');
    }

    /**
     * `AddonTestCase` boots the addon under test; the sibling it depends on is
     * a plain package here, so its routes are not registered. Only the name is
     * needed — nothing in these tests posts to it.
     */
    protected function defineRoutes($router): void
    {
        $router->post('/!/statamic-payments/webhook', fn () => response()->json(['received' => true]))
            ->name('statamic-payments.webhook');
    }

    protected function tearDown(): void
    {
        // All three are static, so one test's catalogue, one test's idea of
        // which handles have been sold, and one test's idea of whether
        // `statamic-events` is migrated would otherwise still be answering in
        // the next.
        Catalogue::forgetResolvers();
        SoldHandles::forget();
        RefTarget::forget();
        ContentKinds::forget();
        SessionTypes::forget();
        AccessContainers::forget();

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Where brand-context is in vendor, the CP detail routes name its
        // `brand.setup-guard` alias, which the package's own provider registers
        // on an install. That provider is not booted here: it would replace the
        // stand-ins the brand tests drive. Only the alias is registered, from the
        // package's own constants.
        $guard = self::BRAND_GUARD;

        if ($this->registerGuardAlias && class_exists($guard)) {
            $app['router']->aliasMiddleware($guard::ALIAS, $guard);
        }

        $app['config']->set('database.default', 'testing');
        $app['config']->set('statamic.system.multisite', false);
        $app['config']->set('statamic-payments.products', [
            'noten-paket' => ['name' => 'Notenpaket', 'amount_cent' => 2900],
        ]);
    }
}
