<?php

namespace Goldnead\StatamicProducts;

use Goldnead\BrandContext\Contracts\ProvidesMapObjects;
use Goldnead\BrandContext\Map\MapObjectRegistry;
use Goldnead\Entitlements\Contracts\PackageResolver;
use Goldnead\Entitlements\Support\NullPackageResolver;
use Goldnead\Entitlements\Support\ProductCatalog;
use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Cp\SuiteNav;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Http\Controllers\Cp\AccessesController;
use Goldnead\StatamicProducts\Http\Controllers\Cp\CsvController;
use Goldnead\StatamicProducts\Http\Controllers\Cp\ProductsController;
use Goldnead\StatamicProducts\Integrations\Map\ProductMapObjects;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicProducts\Support\AccessGraph;
use Goldnead\StatamicProducts\Support\AccessPackageResolver;
use Goldnead\StatamicProducts\Support\GrantableAccesses;
use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicProducts\Support\Setup;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Utility;
use Statamic\Providers\AddonServiceProvider;
use Throwable;

class ServiceProvider extends AddonServiceProvider
{
    private ?bool $variantTable = null;

    protected $viewNamespace = 'statamic-products';

    /**
     * @var array<string, mixed>
     */
    protected $vite = [
        'hotFile' => __DIR__.'/../dist/hot',
        'publicDirectory' => 'dist',
        'input' => ['resources/js/cp.js', 'resources/css/cp.css'],
    ];

    /**
     * The parent boots config off the addon directory, which is resolved
     * through the manifest and comes up empty in package test suites.
     */
    protected $config = false;

    public function register()
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/statamic-products.php', 'statamic-products');
        $this->app->bindIf(HoldsStock::class, Inventory::class);

        // Registered here rather than in `bootAddon()`, which only runs when
        // the addon is discovered through the manifest. Without it a product
        // resolves to nothing and simply cannot be bought — a failure that
        // looks like a missing product rather than a missing registration.
        // `statamic-offers` learned this the same way.
        $this->bootCatalogue()
            ->bindPackageResolver()
            ->registerGrantableAccesses();
    }

    /**
     * Die Zugaenge mit Namen fuer die Auswahlfelder von statamic-entitlements.
     *
     * Ueber ein Container-Tag und nicht ueber `Entitlements::registerProducts()`:
     * ein Tag haengt nicht davon ab, ob entitlements' Provider schon registriert
     * ist, und loest nichts auf. Den `EntitlementManager` hier aufzuloesen hiesse,
     * ihn vor `bindPackageResolver()` festzulegen (siehe dort).
     *
     * Nur wenn entitlements die Naht hat (ab 1.6.0, `ProductCatalog`). Aeltere
     * Versionen und Installationen ohne entitlements fragen nie nach.
     */
    protected function registerGrantableAccesses(): self
    {
        if (class_exists(ProductCatalog::class)) {
            $this->app->tag(GrantableAccesses::class, ProductCatalog::TAG);
        }

        return $this;
    }

    /**
     * Zugaenge fuer `Accesses` und statamic-entitlements.
     *
     * Der Graph ist `scoped`: einmal je Request gelesen, und Octane wie
     * Queue-Worker werfen ihn zwischen zwei Requests oder Jobs weg.
     *
     * Der Resolver wird **nur anstelle von entitlements' `NullPackageResolver`**
     * eingesetzt, ueber `extend()` und nicht ueber `bind()`. So gewinnt ein
     * Resolver, den die Website bindet, gleich in welcher Reihenfolge die
     * Provider laufen (adriangoldner.com bindet heute `CatalogPackageResolver`).
     * Ohne entitlements gibt es das Interface nicht, und es passiert nichts.
     *
     * Grenze: der `EntitlementManager` ist ein Singleton und haelt den Resolver,
     * den er beim ersten Aufloesen bekommt. Loest ihn jemand auf, bevor dieser
     * Provider registriert ist (etwa im register() eines frueheren Providers),
     * behaelt er den `NullPackageResolver`, und dieser Resolver greift nicht.
     */
    protected function bindPackageResolver(): self
    {
        $this->app->scoped(AccessGraph::class);

        if (! interface_exists(PackageResolver::class)) {
            return $this;
        }

        $this->app->extend(PackageResolver::class, fn (object $resolver, $app) => $resolver instanceof NullPackageResolver
            ? $app->make(AccessPackageResolver::class)
            : $resolver);

        return $this;
    }

    /**
     * Announce our objects to the funnels map.
     *
     * In `boot()` and not `bootAddon()`: the registry is wired whether or not
     * the addon was discovered through the manifest, the same reason the
     * catalogue is wired in `register()` above. brand-context's singleton is
     * bound in every provider's `register()`, so it is there by now.
     */
    public function boot()
    {
        parent::boot();

        // brand-context is only a dev requirement here (payments needs it, we do
        // not), so the provider is registered only where it is installed.
        if (interface_exists(ProvidesMapObjects::class)) {
            $this->app->make(MapObjectRegistry::class)->register(ProductMapObjects::class);
        }
    }

    public function bootAddon()
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'statamic-products');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->bootUtilities();

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'statamic-products-migrations');

        $this->publishes([
            __DIR__.'/../config/statamic-products.php' => config_path('statamic-products.php'),
        ], 'statamic-products-config');
    }

    /**
     * Teach the payment catalogue about products.
     *
     * **Two seams, and they answer different questions.**
     *
     * `extend()` is asked "what does this one handle cost". It is reached by
     * anything a browser sends, and by a provider webhook hours after the sale,
     * so it is a single indexed lookup and it does not care which brand is
     * current — a webhook has no brand, and a price that could not be resolved
     * without one would be a price that could not be resolved at all.
     *
     * `contribute()` is asked "what is there". That question only ever comes
     * from a screen, so the answer is scoped: this brand's products, the active
     * ones. It exists because a resolver is only ever handed one handle and can
     * therefore never fill a picker — the reason the product select in the
     * offer form showed three of six products and then refused the save.
     */
    protected function bootCatalogue(): self
    {
        $hasVariants = fn () => $this->variantTable ??= Schema::hasTable('product_variants');
        Catalogue::extend(function (string $handle) use ($hasVariants): ?array {
            // Cheap and early. `find()` is called once per row of a listing and
            // several times per invoice, and most of those handles are not ours.
            if ($handle === '') {
                return null;
            }

            return $this->safely('resolve a product', function () use ($handle, $hasVariants) {
                $variants = $hasVariants();
                $product = Product::query()->where('handle', $handle)->where('active', true)
                    ->when($variants, fn ($query) => $query->withExists([
                        'variants' => fn ($q) => $q->where('retired', false),
                    ]))->first();
                if (! $variants) {
                    return $product && ! $product->options ? $product->toCatalogueEntry() : null;
                }
                if ($product) {
                    return $product->getAttribute('variants_exists') ? null : $product->toCatalogueEntry();
                }

                $variant = ProductVariant::with('product')->where('sku', $handle)->where('retired', false)->where('active', true)->first();

                return $variant?->product?->active ? $variant->toCatalogueEntry() : null;
            });
        });

        Catalogue::contribute(fn (): array => $this->safely('list products', function () use ($hasVariants): array {
            $variants = $hasVariants();
            $query = Product::where('active', true)->when($variants, fn ($query) => $query->with(['variants' => fn ($q) => $q->where('retired', false)]));

            // Fail-closed, and it is the right failure for a picker: in
            // multi-brand mode with no brand current, an unscoped list would
            // offer another tenant's catalogue for sale.
            $products = Brands::only($query, Brands::readerId())
                ->orderBy('name')
                ->get();

            return $products
                ->flatMap(function (Product $product) use ($variants) {
                    if (! $variants && $product->options) {
                        return [];
                    }
                    if (! $variants || $product->variants->isEmpty()) {
                        return [$product->handle => $product->toCatalogueEntry()];
                    }

                    return $product->variants->where('active', true)->mapWithKeys(function (ProductVariant $variant) use ($product) {
                        $variant->setRelation('product', $product);

                        return [$variant->sku => $variant->toCatalogueEntry()];
                    });
                })
                ->all();
        }) ?? []);

        return $this;
    }

    /**
     * Run a catalogue callback without letting it take the site down.
     *
     * Both seams run inside a checkout and inside the Control Panel. Before the
     * addon's migration has run — the window between `composer require` and
     * `php artisan migrate`, which on a real host is minutes and on a forgotten
     * staging box is months — every query here throws "no such table:
     * products", and an uncaught throw at this point is a 500 on the checkout
     * of a site that was selling fine an hour earlier.
     *
     * **Logged, never swallowed quietly.** An empty catalogue and a broken one
     * look identical from the outside, and "nothing to sell" is the failure
     * shape this family keeps rediscovering. The log line is the number beside
     * the empty state that says which of the two it is.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn|null
     */
    protected function safely(string $what, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            Log::error("statamic-products: could not {$what}; the catalogue is answering as if this addon were not installed.", [
                'exception' => $e,
            ]);

            return null;
        }
    }

    protected function bootUtilities(): self
    {
        // Der Bildschirm bleibt eine Utility — dieselbe Route, dasselbe Recht.
        // Was fehlte, war der Weg dorthin: unter „Hilfsmittel" steht er
        // zwischen Cache und PHP-Info, und genau das hat Adrian am 03.09.2026
        // als verwirrend gemeldet. Der Abschnittsname kommt aus
        // `statamic-payments`, an dem dieses Addon ohnehin haengt — Statamic
        // uebersetzt Abschnittsnamen nicht, zwei Schreibweisen ergaeben zwei
        // halb gefuellte Abschnitte nebeneinander.
        Nav::extend(function ($nav) {
            // Erst aushaengen, dann einhaengen — sonst steht der Bildschirm
            // zweimal da: einmal unter „Hilfsmittel", wohin `Utility::register`
            // ihn haengt, und einmal hier. Die Registrierung bleibt, sie traegt
            // Route, Recht und Middleware.
            $nav->remove('Tools', 'Utilities', __('statamic-products::messages.utility_nav'));

            // `SuiteNav` gibt es erst seit payments 1.18.0, der Constraint
            // erlaubt aelter. Ohne Wache faellt die ganze CP-Navigation mit
            // "Class not found"; mit ihr bekommt eine Installation mit
            // aelterem payments einen eigenen Abschnitt, wie booking es macht.
            $section = class_exists(SuiteNav::class)
                ? SuiteNav::section()
                : __('statamic-products::messages.utility_nav');

            $nav->create(__('statamic-products::messages.utility_nav'))
                ->section($section)
                ->icon('shopping-cart')
                ->route('utilities.products')
                ->can('access products utility');

            // Zugaenge direkt darunter, aus demselben Grund wie oben.
            $nav->remove('Tools', 'Utilities', __('statamic-products::messages.accesses_title'));

            $nav->create(__('statamic-products::messages.accesses_title'))
                ->section($section)
                ->icon('key')
                ->route('utilities.product-accesses')
                ->can('access product-accesses utility');
        });

        // Inside `Utility::extend`, not straight in boot: `__()` during boot
        // resolves before core's `Localize` middleware has set the user's
        // language, and the nav entry would freeze in the application locale.
        Utility::extend(function () {
            Utility::register('products')
                ->action([ProductsController::class, 'index'])
                ->title(__('statamic-products::messages.utility_title'))
                ->navTitle(__('statamic-products::messages.utility_nav'))
                ->icon('shopping-cart')
                ->description(__('statamic-products::messages.utility_description'))
                ->docsUrl('https://github.com/goldnead/statamic-products#readme')
                ->routes(function ($router) {
                    $router->post('/', [ProductsController::class, 'store'])->name('store');
                    $router->get('csv', [CsvController::class, 'export'])->name('export');
                    $router->post('csv/preview', [CsvController::class, 'preview'])->name('preview');
                    $router->post('csv/apply', [CsvController::class, 'apply'])->name('apply');
                    // `new` before `{product}`, and `{product}` only takes digits,
                    // so neither can swallow the other.
                    //
                    // Not `/create`, though the route is named that: core's nav
                    // treats any URL ending in `/create` or `/edit` as a
                    // descendant of every item whose URL it starts with, and
                    // "Hilfsmittel" (`utilities`) starts it. That item sits in
                    // an earlier section, wins the breadcrumb and the highlight,
                    // and the create page then claims to be a utility.
                    $router->get('new', [ProductsController::class, 'create'])->name('create');
                    // The detail page reads `products` inside the controller, after
                    // the auth check, so without the table it is a 500. The guard
                    // runs first when brand-context (>= 1.27) is installed.
                    $router->get('{product}', [ProductsController::class, 'show'])
                        ->name('show')
                        ->whereNumber('product')
                        ->middleware(Setup::detailGuard(
                            'statamic-products::messages.utility_nav',
                            'products',
                        ));
                    $router->patch('{product}', [ProductsController::class, 'update'])->name('update')->whereNumber('product');
                    $router->delete('{product}', [ProductsController::class, 'destroy'])->name('destroy')->whereNumber('product');
                });

            // Zugaenge: eine eigene Utility, damit sie ein eigenes Recht hat.
            // `product-accesses` statt `accesses`, weil Utility-Kennungen im
            // ganzen CP geteilt sind. Dieselbe Routenform wie bei den Produkten,
            // `new` statt `create` aus demselben Grund.
            Utility::register('product-accesses')
                ->action([AccessesController::class, 'index'])
                ->title(__('statamic-products::messages.accesses_title'))
                ->navTitle(__('statamic-products::messages.accesses_title'))
                ->icon('key')
                ->description(__('statamic-products::messages.accesses_description'))
                ->docsUrl('https://github.com/goldnead/statamic-products#accesses')
                ->routes(function ($router) {
                    $router->post('/', [AccessesController::class, 'store'])->name('store');
                    $router->get('new', [AccessesController::class, 'create'])->name('create');
                    // The detail page reads `product_accesses` and, for the
                    // products that grant it, `products`. Without either table
                    // it is a 500, so the guard names both when brand-context
                    // (>= 1.27) is installed.
                    $router->get('{access}', [AccessesController::class, 'show'])
                        ->name('show')
                        ->whereNumber('access')
                        ->middleware(Setup::detailGuard(
                            'statamic-products::messages.accesses_title',
                            'product_accesses',
                            'products',
                        ));
                    $router->patch('{access}', [AccessesController::class, 'update'])->name('update')->whereNumber('access');
                    $router->delete('{access}', [AccessesController::class, 'destroy'])->name('destroy')->whereNumber('access');
                });
        });

        return $this;
    }
}
