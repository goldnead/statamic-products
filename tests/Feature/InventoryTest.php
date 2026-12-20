<?php

namespace Goldnead\StatamicProducts\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Support\Stock;
use Goldnead\StatamicProducts\Events\StockRunningLow;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\ServiceProvider;
use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicProducts\Support\VariantOptions;
use Goldnead\StatamicProducts\Tests\TestCase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\User;

class InventoryTest extends TestCase
{
    private function product(string $handle = 'shirt', ?int $stock = null): Product
    {
        return Product::create([
            'handle' => $handle, 'name' => $handle, 'type' => 'physical', 'amount_cent' => 1999,
            'active' => true, 'gpsr_manufacturer' => 'Studio', 'gpsr_address' => 'Main 1',
            'gpsr_email' => 'studio@example.org', 'stock' => $stock,
        ]);
    }

    private function payment(): Payment
    {
        return Payment::create(['product' => 'shirt', 'provider_id' => uniqid(), 'amount_cent' => 1999]);
    }

    /** SQLite omits FOR UPDATE. Preserve the request as a comment for query assertions. */
    private function traceLocks(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite') {
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value)
                {
                    return $value === true ? '/* for update */' : '';
                }
            });
        }
    }

    public function test_a_row_shadowed_by_the_config_file_keeps_its_stock(): void
    {
        $shirt = $this->product(stock: 2);
        config(['statamic-payments.products.shirt' => ['amount_cent' => 100]]);
        $payment = $this->payment();

        $this->assertTrue(app(Inventory::class)->hold($payment, [['handle' => 'shirt', 'quantity' => 1]]));
        $this->assertSame([2, 0], [$shirt->fresh()->stock, $shirt->fresh()->stock_held]);
        $this->assertSame(0, DB::table('product_stock_holds')->count());
    }

    public function test_direct_deletes_keep_stock_locks_through_delete(): void
    {
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $variant = $shirt->variants()->sole();
        $variant->update(['stock' => 1]);
        $inventory = app(Inventory::class);
        $payment = $this->payment();
        $this->assertTrue($inventory->hold($payment, [['handle' => $variant->sku, 'quantity' => 1]]));
        try {
            $shirt->delete();
            $this->fail('Cascade would delete a reserved variant');
        } catch (ValidationException $error) {
            $this->assertTrue($variant->fresh()->stock_held === 1);
        }
        $inventory->release($payment);

        $this->traceLocks();
        $level = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($event) use (&$queries) {
            $sql = str_replace(['"', '`'], '', strtolower($event->sql));
            if (preg_match('/^(select|delete).*? from (products|product_variants)\b/', $sql, $match)
                && ($match[1] === 'delete' || str_contains($sql, 'for update'))) {
                $queries[] = [$match[1], $match[2], DB::transactionLevel()];
            }
        });
        $this->assertTrue($variant->delete());
        $this->assertTrue($shirt->delete());
        $this->assertSame([
            ['select', 'product_variants', $level + 1],
            ['delete', 'product_variants', $level + 1],
            ['select', 'products', $level + 1],
            ['select', 'product_variants', $level + 1],
            ['delete', 'products', $level + 1],
        ], $queries);
    }

    public function test_stock_migration_restores_each_missing_movement_index(): void
    {
        $this->product('album', 2);
        app(Inventory::class)->restock('album', 1, 'Return');
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_140000_add_stock_tracking.php';
        foreach (['handle', 'payment_id'] as $column) {
            Schema::table('product_stock_movements', fn ($table) => $table->dropIndex([$column]));
            $migration->up();
            $this->assertTrue(Schema::hasIndex('product_stock_movements', [$column]));
        }
        $this->assertDatabaseHas('product_stock_movements', ['handle' => 'album', 'stock_after' => 3]);
    }

    public function test_restock_resolves_without_locks_and_baskets_lock_products_first(): void
    {
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $variant = $shirt->variants()->sole();
        $variant->update(['stock' => 1]);
        $album = $this->product('album', 2);
        $inventory = app(Inventory::class);
        $this->traceLocks();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $inventory->restock('album', 3, 'Return');
        $inventory->restock($variant->sku, 2, 'Return');
        $sql = strtolower(implode("\n", array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('for update', $sql);
        $this->assertSame(2, substr_count($sql, ' + '));
        $this->assertSame(5, $album->refresh()->stock);
        $this->assertSame(3, $variant->refresh()->stock);
        $payment = $this->payment();
        $this->assertTrue($inventory->hold($payment, [
            ['handle' => $variant->sku, 'quantity' => 1], ['handle' => 'album', 'quantity' => 1],
        ]));
        $this->assertSame(['album', $variant->sku], DB::table('product_stock_movements')->where('type', 'hold')->orderBy('id')->pluck('handle')->all());
    }

    public function test_hold_release_and_commit_read_current_reservations_in_outer_transaction(): void
    {
        $product = $this->product('shirt', 2);
        $payment = $this->payment();
        $inventory = app(Inventory::class);
        $this->traceLocks();
        DB::enableQueryLog();
        DB::flushQueryLog();
        DB::transaction(function () use ($inventory, $payment) {
            $lines = [['handle' => 'shirt', 'quantity' => 1]];
            $this->assertTrue($inventory->hold($payment, $lines));
            $this->assertTrue($inventory->hold($payment, $lines));
            $inventory->release($payment);
            $this->assertTrue($inventory->commit($payment));
        });
        $reads = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_starts_with($sql, 'select') && str_contains($sql, 'product_stock_holds'));
        DB::disableQueryLog();
        $this->assertCount(3, $reads);
        foreach ($reads as $sql) {
            $this->assertStringContainsString('for update', strtolower($sql));
        }
        $this->assertSame(0, $product->refresh()->stock_held);
        $this->assertSame(1, $product->stock);
    }

    public function test_hold_set_migration_recovers_existing_reservations(): void
    {
        $product = $this->product('shirt', 2);
        $payment = $this->payment();
        $inventory = app(Inventory::class);
        $this->assertTrue($inventory->hold($payment, [['handle' => 'shirt', 'quantity' => 1]]));
        Schema::drop('product_stock_hold_sets');
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_140100_create_product_stock_hold_sets.php';
        $migration->up();
        $migration->up();
        $inventory->release($payment);
        $this->assertSame(0, $product->refresh()->stock_held);
        $this->assertDatabaseCount('product_stock_hold_sets', 1);
    }

    public function test_commit_without_hold_succeeds_for_unlimited_and_disabled_stock(): void
    {
        $product = $this->product();
        foreach ([true, false] as $enabled) {
            config(['statamic-products.manage_stock' => $enabled]);
            if (! $enabled) {
                $product->update(['stock' => 0]);
            }
            $payment = $this->payment();
            $payment->items()->create(['product' => 'shirt', 'quantity' => 1, 'amount_cent' => 1999, 'kind' => 'primary', 'name' => 'Shirt']);
            $this->assertTrue(app(Inventory::class)->commit($payment));
        }
        $this->assertDatabaseCount('product_stock_hold_sets', 0);
        $this->assertDatabaseCount('product_stock_holds', 0);
        $this->assertDatabaseCount('product_stock_movements', 0);
    }

    public function test_disabling_stock_keeps_binding_and_drains_existing_holds(): void
    {
        $product = $this->product('shirt', 2);
        $sale = $this->payment();
        $cancel = $this->payment();
        $lines = [['handle' => 'shirt', 'quantity' => 1]];
        foreach ([$sale, $cancel] as $payment) {
            $this->assertTrue(app(HoldsStock::class)->hold($payment, $lines));
        }
        app()->offsetUnset(HoldsStock::class);
        config(['statamic-products.manage_stock' => false]);
        (new ServiceProvider(app()))->register();
        $inventory = app(HoldsStock::class);
        $this->assertInstanceOf(Inventory::class, $inventory);
        $new = $this->payment();
        $this->assertTrue($inventory->hold($new, $lines));
        $this->assertTrue($inventory->commit($new));
        $this->assertDatabaseCount('product_stock_holds', 2);
        $inventory->release($cancel);
        $this->assertTrue($inventory->commit($sale));
        $this->assertSame(1, $product->refresh()->stock);
        $this->assertSame(0, $product->stock_held);
    }

    public function test_disabled_catalogue_ignores_zero_stock_and_holds(): void
    {
        $this->product('album', 1);
        $this->assertTrue(app(Inventory::class)->hold($this->payment(), [['handle' => 'album', 'quantity' => 1]]));
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $shirt->variants()->update(['stock' => 0]);
        config(['statamic-products.manage_stock' => false]);
        foreach (['album', 'shirt-m'] as $handle) {
            $this->assertTrue(app(Catalogue::class)->find($handle)['available']);
        }
    }

    public function test_external_product_needs_no_stock_row(): void
    {
        config(['statamic-payments.products.cd' => ['type' => 'physical', 'name' => 'CD', 'amount_cent' => 1999]]);
        $inventory = app(Inventory::class);
        $payment = $this->payment();
        $payment->items()->create(['product' => 'cd', 'quantity' => 1, 'amount_cent' => 1999, 'kind' => 'primary', 'name' => 'CD']);
        $line = ['handle' => 'cd', 'quantity' => 1];
        $this->assertTrue($inventory->hold($payment, [$line]));
        $this->assertTrue($inventory->commit($payment));
        $this->assertDatabaseCount('product_stock_movements', 0);
        $album = $this->product('album', 1);
        $mixed = $this->payment();
        $this->assertTrue($inventory->hold($mixed, [$line, ['handle' => 'album', 'quantity' => 1]]));
        $this->assertTrue($inventory->commit($mixed));
        $this->assertSame(0, $album->refresh()->stock);
        $this->assertDatabaseCount('product_stock_holds', 1);
    }

    public function test_unlimited_variant_can_be_renamed_during_checkout(): void
    {
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $variant = $shirt->variants()->sole();
        $payment = $this->payment();
        $payment->items()->create(['product' => 'shirt-m', 'quantity' => 1, 'amount_cent' => 1999, 'kind' => 'primary', 'name' => 'M']);
        $inventory = app(Inventory::class);
        $this->assertTrue($inventory->hold($payment, [['handle' => 'shirt-m', 'quantity' => 1]]));
        $this->assertSame(0, $variant->refresh()->stock_held);
        $variant->update(['sku' => 'medium']);
        $this->assertTrue($inventory->commit($payment));
        $this->assertDatabaseCount('product_stock_holds', 0);
        $this->assertDatabaseCount('product_stock_movements', 0);
    }

    public function test_stale_models_and_sync_cannot_change_reserved_items(): void
    {
        $album = $this->product('album', 1);
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $variant = $shirt->variants()->sole();
        $variant->update(['stock' => 1]);
        $this->assertTrue(app(Inventory::class)->hold($this->payment(), [
            ['handle' => 'album', 'quantity' => 1], ['handle' => 'shirt-m', 'quantity' => 1],
        ]));
        foreach ([
            fn () => $album->update(['handle' => 'record']),
            fn () => $album->delete(),
            fn () => $variant->update(['sku' => 'medium']),
            fn () => $variant->delete(),
            fn () => VariantOptions::sync($shirt, []),
        ] as $change) {
            try {
                $change();
                $this->fail('Reserved item changed');
            } catch (ValidationException $error) {
                $this->assertStringContainsString(__('statamic-products::messages.stock_reserved'), $error->getMessage());
            }
        }
    }

    public function test_throwing_listener_is_logged_after_outer_commit(): void
    {
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $shirt->variants()->update(['stock' => 1, 'stock_threshold' => 1]);
        $payment = $this->payment();
        $inventory = app(Inventory::class);
        $this->assertTrue($inventory->hold($payment, [['handle' => 'shirt-m', 'quantity' => 1]]));
        Log::spy();
        $levels = [];
        Event::listen(StockRunningLow::class, function () use (&$levels) {
            $levels[] = DB::transactionLevel();
            throw new \RuntimeException('Listener failed');
        });
        DB::transaction(function () use ($payment, $inventory, &$levels) {
            $this->assertTrue($inventory->commit($payment));
            $this->assertSame([], $levels);
        });
        $this->assertSame([0], $levels);
        Log::shouldHaveReceived('error')->once();
        $this->assertSame(0, $shirt->variants()->sole()->stock);
    }

    public function test_stock_migration_resumes_after_partial_setup(): void
    {
        $product = $this->product('album', 3);
        Schema::drop('product_stock_movements');
        Schema::table('product_variants', fn ($table) => $table->dropColumn('stock_low'));
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_140000_add_stock_tracking.php';
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('product_stock_movements'));
        $this->assertTrue(Schema::hasColumn('product_variants', 'stock_low'));
        $this->assertSame(3, $product->refresh()->stock);
    }

    public function test_reservations_follow_id_order_across_reversed_baskets(): void
    {
        $this->product('zulu', 2);
        $this->product('alpha', 2);
        $lines = [['handle' => 'alpha', 'quantity' => 1], ['handle' => 'zulu', 'quantity' => 1]];
        foreach ([$lines, array_reverse($lines)] as $basket) {
            $payment = $this->payment();
            $this->assertTrue(app(Inventory::class)->hold($payment, $basket));
            $this->assertSame(['zulu', 'alpha'], DB::table('product_stock_movements')->where('payment_id', $payment->id)->orderBy('id')->pluck('handle')->all());
        }
    }

    public function test_paid_checkout_sells_the_sku_once_and_warns_once_per_crossing(): void
    {
        Event::fake([StockRunningLow::class]);
        $product = $this->product();
        VariantOptions::sync($product, [['name' => 'Size', 'values' => ['M']]]);
        $variant = $product->variants()->sole();
        $variant->update(['stock' => 2, 'stock_threshold' => 2]);
        $inventory = app(Inventory::class);
        foreach ([1, 0] as $remaining) {
            $payment = app(Checkout::class)->start('shirt-m', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment;
            $this->assertSame($remaining + 1, $variant->refresh()->stock);
            $payment->update(['status' => Payment::STATUS_PAID]);
            DB::transaction(fn () => Stock::commit($payment));
            $this->assertSame('committed', $payment->refresh()->stock_status);
            $this->assertTrue($inventory->commit($payment));
            $inventory->release($payment);
            $this->assertSame($remaining, $variant->refresh()->stock);
            $this->assertDatabaseHas('product_stock_holds', ['payment_id' => $payment->id, 'handle' => 'shirt-m', 'status' => 'committed']);
        }
        $this->assertSame(2, DB::table('product_stock_movements')->where('type', 'sale')->count());
        $this->assertFalse(app(Catalogue::class)->find('shirt-m')['available']);
        Event::assertDispatchedTimes(StockRunningLow::class, 1);
        $inventory->restock('shirt-m', 2, 'Return');
        $this->assertDatabaseHas('product_stock_movements', ['type' => 'restock', 'reason' => 'Return', 'quantity' => 2]);
        $this->assertTrue(app(Catalogue::class)->all()['shirt-m']['available']);
        $payment = $this->payment();
        $this->assertTrue($inventory->hold($payment, [['handle' => 'shirt-m', 'quantity' => 1]]));
        $this->assertTrue($inventory->commit($payment));
        Event::assertDispatchedTimes(StockRunningLow::class, 2);
    }

    public function test_release_and_late_sale_respect_other_holds_and_roll_back_entire_basket(): void
    {
        $inventory = app(Inventory::class);
        $a = $this->product('album', 2);
        $b = $this->product('book', 1);
        $this->product('cd');
        $line = ['handle' => 'album', 'quantity' => 1];
        $book = [['handle' => 'book', 'quantity' => 1]];
        $basket = [$line, $line, ...$book, ['handle' => 'cd', 'quantity' => 100]];
        $first = $this->payment();
        $second = $this->payment();
        $this->assertFalse($inventory->commit($first));
        $this->assertTrue($inventory->hold($first, $basket));
        $this->assertTrue($inventory->hold($first, $basket));
        $this->assertFalse(app(Catalogue::class)->find('album')['available']);
        $this->assertTrue(app(Catalogue::class)->find('cd')['available']);
        $inventory->release($first);
        $inventory->release($first);
        $this->assertTrue($inventory->hold($second, $book));
        $this->assertFalse($inventory->hold($this->payment(), $basket));
        $this->assertFalse($inventory->commit($first));
        $this->assertSame(2, $a->refresh()->stock);
        $this->assertSame(0, $a->stock_held);
        $this->assertDatabaseCount('product_stock_movements', 5);
        $inventory->release($second);
        $this->assertTrue($inventory->commit($first));
        $this->assertSame(0, $a->refresh()->stock);
        $this->assertSame(0, $b->refresh()->stock);
        $this->assertNull(Product::where('handle', 'cd')->sole()->stock);
    }

    public function test_cp_records_user_and_filters_low_variants(): void
    {
        $user = tap(User::make()->email('cp@example.org')->makeSuper())->save();
        $this->actingAs($user);
        $shirt = $this->product();
        VariantOptions::sync($shirt, [['name' => 'Size', 'values' => ['M']]]);
        $album = $this->product('album', 5);
        $url = '/cp/utilities/products';
        foreach ([$shirt, $album] as $product) {
            $path = $url.'/'.$product->id;
            $values = $this->get($path)->inertiaProps('product.values');
            if ($product === $shirt) {
                $values['variants'][0]['stock'] = 1;
                $values['variants'][0]['stock_threshold'] = 2;
            } else {
                $values['stock'] = 3;
            }
            $this->patchJson($path, $values)->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('product_stock_movements', ['type' => 'manual', 'handle' => 'shirt-m', 'stock_after' => 1, 'user_id' => $user->id()]);
        $this->assertDatabaseHas('product_stock_movements', ['type' => 'manual', 'handle' => 'album', 'quantity' => -2, 'user_id' => $user->id()]);
        $this->assertContains('products_low_stock', array_column($this->get($url)->inertiaProps('filters'), 'handle'));
        $filters = base64_encode(json_encode(['products_low_stock' => ['value' => true]]));
        $this->getJson($url.'?filters='.urlencode($filters))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.handle', 'shirt');
    }

    public function test_direct_commit_uses_payment_items_once_and_respects_reservations(): void
    {
        $item = $this->product('shirt', 2);
        $inventory = app(Inventory::class);
        $other = $this->payment();
        $this->assertTrue($inventory->hold($other, [['handle' => 'shirt', 'quantity' => 1]]));
        $payment = $this->payment();
        $payment->items()->create(['product' => 'shirt', 'quantity' => 2, 'amount_cent' => 1999, 'kind' => 'primary', 'name' => 'Shirt']);
        $this->assertFalse($inventory->commit($payment));
        $inventory->release($other);
        $this->assertTrue($inventory->commit($payment));
        $this->assertTrue($inventory->commit($payment));
        $this->assertSame(0, $item->refresh()->stock);
    }

    public function test_cp_cannot_remove_reserved_stock(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save());
        $item = $this->product('shirt', 1);
        $url = '/cp/utilities/products/'.$item->id;
        $payment = $this->payment();
        $this->assertTrue(app(Inventory::class)->hold($payment, [['handle' => 'shirt', 'quantity' => 1]]));
        $values = $this->get($url)->inertiaProps('product.values');
        $values['stock'] = 0;
        $this->patchJson($url, $values)->assertJsonValidationErrors('stock');
        $this->deleteJson($url)->assertJsonValidationErrors('handle');
        $this->assertTrue(app(Inventory::class)->commit($payment));
    }

    public function test_two_connections_cannot_reserve_the_last_unit(): void
    {
        $this->product('shirt', 1);
        $first = $this->payment();
        $second = $this->payment();
        $lines = [['handle' => 'shirt', 'quantity' => 1]];
        $inventory = app(Inventory::class);
        $default = DB::getDefaultConnection();
        $config = DB::connection()->getConfig();
        unset($config['name']);
        $file = null;
        if (DB::getDriverName() === 'sqlite') {
            $file = tempnam(__DIR__, 'stock');
            DB::statement('VACUUM INTO ?', [$file]);
            $config['database'] = $file;
            $config['busy_timeout'] = 1;
        }
        config(['database.connections.writer' => $config, 'database.connections.contender' => $config]);
        try {
            DB::setDefaultConnection('writer');
            $this->assertNotSame(DB::connection()->getPdo(), DB::connection('contender')->getPdo());
            DB::transaction(function () use ($inventory, $first, $second, $lines, $file) {
                $this->assertTrue($inventory->hold($first, $lines));
                if ($file !== null) {
                    DB::setDefaultConnection('contender');
                    try {
                        $inventory->hold($second, $lines);
                        $this->fail('Expected SQLite writer contention.');
                    } catch (QueryException $error) {
                        $this->assertStringContainsString('database is locked', $error->getMessage());
                    } finally {
                        DB::setDefaultConnection('writer');
                    }
                }
            });
            DB::setDefaultConnection('contender');
            $this->assertFalse($inventory->hold($second, $lines));
            $this->assertDatabaseCount('product_stock_holds', 1);
            $this->assertSame(1, Product::where('handle', 'shirt')->sole()->stock_held);
            $inventory->release($first);
            $this->assertTrue($inventory->hold($second, $lines));
            $this->assertTrue($inventory->commit($second));
            DB::setDefaultConnection('writer');
            $item = Product::where('handle', 'shirt')->sole();
            $this->assertSame(0, $item->stock);
            $this->assertSame(0, $item->stock_held);
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('writer');
            DB::purge('contender');
            if ($file !== null) {
                unlink($file);
            }
        }
    }
}
