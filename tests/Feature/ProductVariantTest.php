<?php

namespace Goldnead\StatamicProducts\Tests\Feature;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Support\VariantOptions;
use Goldnead\StatamicProducts\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

class ProductVariantTest extends TestCase
{
    private array $shirt = [
        'handle' => 'shirt', 'name' => 'Shirt', 'type' => 'physical', 'amount_cent' => 1999,
        'active' => true, 'gpsr_manufacturer' => 'Studio', 'gpsr_address' => 'Main 1',
        'gpsr_email' => 'studio@example.org', 'tax_class' => 'standard',
    ];

    private array $sizes = [['name' => 'Size', 'values' => ['XS', 'S', 'M', 'L', 'XL', 'XXL']]];

    #[Test]
    public function mysql_backfills_existing_products_and_variants_and_resumes(): void
    {
        if (getenv('TEST_MYSQL')) {
            $this->assertSame('mysql', DB::getDriverName());
        }
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_120000_create_product_catalogue_handles.php';
        $products = [];
        foreach (['shirt', 'tee'] as $handle) {
            $product = Product::create(['handle' => $handle] + $this->shirt);
            VariantOptions::sync($product, $this->sizes);
            $products[$handle] = [$product->id, $product->variants->firstWhere('sku', $handle.'-m')->id];
        }
        DB::table('product_variants')->insert(array_map(fn ($n) => [
            'product_id' => $products['tee'][0], 'sku' => 'extra-'.$n,
            'options' => json_encode(['Size' => (string) $n]),
        ], range(1, 250)));
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertSame(264, DB::table('product_catalogue_handles')->count());
        foreach ($products as $handle => [$id, $variant]) {
            $this->assertDatabaseHas('product_catalogue_handles', ['handle' => $handle, 'product_id' => $id]);
            $this->assertDatabaseHas('product_catalogue_handles', ['handle' => $handle.'-m', 'variant_id' => $variant]);
        }
    }

    #[Test]
    public function six_sizes_create_six_skus_with_independent_prices_and_stock(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->postJson('/cp/utilities/products', $this->shirt + ['options' => $this->sizes])->assertRedirect();
        $product = Product::sole();
        $this->assertCount(6, $product->variants);
        $small = $product->variants->firstWhere('sku', 'shirt-s');
        $this->patchJson('/cp/utilities/products/'.$product->id, $this->shirt + [
            'variant_version' => $this->get('/cp/utilities/products/'.$product->id)->inertiaProps('product.values.variant_version'),
            'variants' => [['id' => $small->id, 'sku' => 'shirt-s', 'stock' => 0, 'amount_cent' => 1299]],
        ])->assertRedirect();

        $catalogue = app(Catalogue::class);
        $this->assertNull($catalogue->find('shirt'));
        $this->assertArrayNotHasKey('shirt', $catalogue->all());
        $this->assertSame(1299, $catalogue->find('shirt-s')['amount_cent']);
        $this->assertSame(1999, $catalogue->find('shirt-m')['amount_cent']);
        $this->assertSame('shirt', $catalogue->find('shirt-m')['product']);
        $this->assertSame('standard', $catalogue->all()['shirt-m']['tax_class']);
        $this->assertSame(0, $small->refresh()->stock);
        $this->assertNull($product->variants->firstWhere('sku', 'shirt-m')->stock);
        $product->variants()->update(['active' => false]);
        $this->assertNull($catalogue->find('shirt'));
        $this->assertNull($catalogue->find('shirt-s'));
        $this->assertArrayNotHasKey('shirt-s', $catalogue->all());
    }

    #[Test]
    public function combinations_survive_reordering_and_extension(): void
    {
        $product = Product::create($this->shirt);
        $options = [...$this->sizes, ['name' => 'Colour', 'values' => ['Blue', 'Red']]];
        VariantOptions::sync($product, $options);
        $this->assertCount(12, $product->variants);
        $variant = $product->variants->first();
        $variant->update(['sku' => 'custom', 'stock' => 2, 'amount_cent' => 0]);
        $options[1]['values'][] = 'Black';
        VariantOptions::sync($product, array_reverse($options));
        $this->assertCount(18, $product->variants);
        $this->assertSame(2, $variant->refresh()->stock);
        $this->assertSame(0, app(Catalogue::class)->find('custom')['amount_cent']);
    }

    #[Test]
    public function checkout_writes_the_variant_name_and_freezes_only_the_paid_sku(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $payment = app(Checkout::class)->start(['shirt-m' => 2], shipping: new Shipping('pickup', 'Pickup', 0, false))->payment;
        $item = $payment->items()->where('product', 'shirt-m')->sole();
        $this->assertSame('Shirt (M)', $item->name);
        $this->assertSame(2, $item->quantity);
        $variant = $product->variants->firstWhere('sku', 'shirt-m');
        $this->assertFalse($variant->hasBeenSold());
        $payment->update(['status' => Payment::STATUS_PAID]);
        $this->assertTrue($variant->hasBeenSold());
        $this->assertTrue($product->hasBeenSold());
        $product->variants->firstWhere('sku', 'shirt-s')->update(['sku' => 'small']);
        $this->expectException(ValidationException::class);
        $variant->update(['sku' => 'medium']);
    }

    #[Test]
    public function the_form_locks_paid_skus_and_cannot_remove_them_by_changing_options(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        app(Checkout::class)->start(['shirt-xs' => 2], shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->update(['status' => Payment::STATUS_PAID]);

        $url = '/cp/utilities/products/'.$product->id;
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('product.values.gpsr_manufacturer', 'Studio')
            ->where('product.values.variants.0.sku', 'shirt-xs')
            ->where('product.values.variants.0.sold', true)
            ->where('product.values.variants.1.sold', false));

        $values = $this->get($url)->inertiaProps('product.values');
        $values['options'] = [];
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();
        $paid = $product->refresh()->variants->sole();
        $this->assertSame('shirt-xs', $paid->sku);
        $this->assertFalse($paid->active);
        $this->assertTrue($paid->retired);
        $this->assertNull(app(Catalogue::class)->find('shirt-xs'));
        $this->assertNotNull(app(Catalogue::class)->find('shirt'));
    }

    #[Test]
    public function ambiguous_skus_roll_back_the_product(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->postJson('/cp/utilities/products', $this->shirt + [
                'options' => [['name' => 'Size', 'values' => ['S', 's']]],
            ])->assertJsonValidationErrors('options');
        $this->assertSame(0, Product::count());
    }

    #[Test]
    public function renamed_axes_and_values_keep_paid_and_custom_variants(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $variant = $product->variants->firstWhere('sku', 'shirt-m');
        $variant->update(['sku' => 'custom', 'stock' => 3, 'amount_cent' => 42]);
        app(Checkout::class)->start('custom', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->update(['status' => Payment::STATUS_PAID]);
        $variant->update(['active' => false]);
        VariantOptions::sync($product, [['name' => 'Größe', 'original_name' => 'Size', 'originals' => ['XS', 'S', 'L', 'XL', 'XXL', 'M'], 'values' => ['XS', 'S', 'L', 'XL', 'XXL', 'Medium']]]);
        $this->assertSame(['Größe' => 'Medium'], $variant->refresh()->options);
        $this->assertSame(['custom', 3, 42, false], [$variant->sku, $variant->stock, $variant->amount_cent, $variant->active]);
        $this->assertCount(6, $product->variants);
    }

    #[Test]
    public function first_colour_inherits_sizes_and_survives_removal_of_axis(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $variant = $product->variants->first();
        $variant->update(['sku' => 'custom', 'stock' => 7, 'active' => false, 'amount_cent' => 0]);
        VariantOptions::sync($product, [['name' => 'Colour', 'values' => ['Blue', 'Red']], ...$this->sizes]);
        $this->assertCount(12, $product->variants);
        $this->assertSame(['Colour' => 'Blue', 'Size' => 'XS'], $variant->refresh()->options);
        VariantOptions::sync($product, $this->sizes);
        $this->assertCount(6, $product->variants);
        $this->assertSame(['Size' => 'XS'], $variant->refresh()->options);
        $this->assertSame(['custom', 7, false, 0], [$variant->sku, $variant->stock, $variant->active, $variant->amount_cent]);
    }

    #[Test]
    public function stale_form_cannot_overwrite_variant_only_changes(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $url = '/cp/utilities/products/'.$product->id;
        $response = $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())->get($url);
        $values = $response->inertiaProps('product.values');
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();
        $values = $this->get($url)->inertiaProps('product.values');
        $product->variants()->update(['stock' => 12]);
        $this->patchJson($url, $values)->assertJsonValidationErrors('variants');
        unset($values['variant_version']);
        $this->patchJson($url, $values)->assertJsonValidationErrors('variants');
        $this->assertSame(12, $product->variants()->first()->stock);
    }

    #[Test]
    public function stale_relation_cannot_cascade_delete_a_paid_variant(): void
    {
        $product = Product::create($this->shirt);
        $product->load('variants');
        VariantOptions::sync($product->fresh(), $this->sizes);
        app(Checkout::class)->start('shirt-m', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->update(['status' => Payment::STATUS_PAID]);
        $this->expectException(ValidationException::class);
        $product->delete();
    }

    #[Test]
    public function checkout_name_fits_and_follows_axis_order_even_with_sorted_json(): void
    {
        $product = Product::create(['name' => str_repeat('Ä', 190)] + $this->shirt);
        VariantOptions::sync($product, [...$this->sizes, ['name' => 'Colour', 'values' => ['Blue']]]);
        $product->variants()->where('sku', 'shirt-xl-blue')->update(['options' => json_encode(['Colour' => 'Blue', 'Size' => 'XL'])]);
        $name = app(Checkout::class)->start('shirt-xl-blue', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->items()->where('product', 'shirt-xl-blue')->sole()->name;
        $this->assertSame(191, mb_strlen($name));
        $this->assertStringEndsWith(' (XL, Blue)', $name);
    }

    #[Test]
    public function sku_requires_a_letter(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->patchJson('/cp/utilities/products/'.$product->id, $this->shirt + [
                'variants' => [['id' => $product->variants->first()->id, 'sku' => '12345']],
            ])->assertJsonValidationErrors(['variants.0.sku' => __('statamic-products::messages.sku_letter')]);
    }

    #[Test]
    public function simple_products_resolve_without_variant_table(): void
    {
        Product::create($this->shirt);
        (require __DIR__.'/../../database/migrations/2026_12_20_120000_create_product_catalogue_handles.php')->down();
        Schema::drop('product_variants');
        $catalogue = app(Catalogue::class);
        $this->assertSame('Shirt', $catalogue->find('shirt')['name']);
        $this->assertArrayHasKey('shirt', $catalogue->all());
    }

    #[Test]
    public function variant_migration_resumes_with_existing_options_and_indexes_parent(): void
    {
        (require __DIR__.'/../../database/migrations/2026_12_20_120000_create_product_catalogue_handles.php')->down();
        Schema::drop('product_variants');
        (require __DIR__.'/../../database/migrations/2026_12_20_110000_create_product_variants_table.php')->up();
        $this->assertTrue(Schema::hasIndex('product_variants', ['product_id']));
    }

    #[Test]
    public function existing_handles_are_reserved_by_migration_and_released_on_rename(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_120000_create_product_catalogue_handles.php';
        $migration->down();
        $migration->up();
        $this->assertSame(7, DB::table('product_catalogue_handles')->count());
        $product->update(['handle' => 'tee']);
        $product->variants->first()->update(['sku' => 'custom']);
        $this->assertDatabaseMissing('product_catalogue_handles', ['handle' => 'shirt']);
        $this->assertDatabaseHas('product_catalogue_handles', ['handle' => 'custom']);
    }

    #[Test]
    public function shared_key_rejects_a_collision_even_when_model_events_are_bypassed(): void
    {
        Schema::enableForeignKeyConstraints();
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        try {
            Product::withoutEvents(fn () => Product::create(['handle' => 'shirt-m', 'digital' => false, 'brand_id' => 0] + $this->shirt));
            $this->fail('A reserved SKU was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('handle', $e->errors());
        }
        $this->assertSame(1, Product::count());
        $product->delete();
        $this->assertSame(0, DB::table('product_catalogue_handles')->count());
    }

    #[Test]
    public function replacing_a_value_never_transfers_sales_or_inventory(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, [['name' => 'Colour', 'values' => ['Red']]]);
        $red = $product->variants->sole();
        $red->update(['stock' => 8, 'amount_cent' => 500]);
        app(Checkout::class)->start('shirt-red', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->update(['status' => Payment::STATUS_PAID]);
        VariantOptions::sync($product, [['name' => 'Colour', 'values' => ['Blue']]]);
        $this->assertFalse($red->refresh()->active);
        $this->assertSame(8, $red->stock);
        $blue = $product->variants->firstWhere('sku', 'shirt-blue');
        $this->assertNull($blue->amount_cent);
        $this->assertNull($blue->stock);
        $this->assertFalse($blue->hasBeenSold());
        VariantOptions::sync($product, [['name' => 'Colour', 'values' => ['Blue', 'Green']]]);
        $this->assertTrue($red->refresh()->retired);
    }

    #[Test]
    public function collapse_prefers_stock_or_price_then_axis_order_and_retires_paid_rows(): void
    {
        $product = Product::create($this->shirt);
        $axes = [...$this->sizes, ['name' => 'Colour', 'values' => ['Red', 'Blue']]];
        VariantOptions::sync($product, $axes);
        $product->variants()->where('sku', 'shirt-s-red')->update(['stock' => 4]);
        $product->variants()->where('sku', 'shirt-m-red')->update(['amount_cent' => 0]);
        app(Checkout::class)->start('shirt-l-blue', shipping: new Shipping('pickup', 'Pickup', 0, false))->payment->update(['status' => Payment::STATUS_PAID]);
        $axes[1]['values'] = ['Blue', 'Red'];
        VariantOptions::sync($product, $axes);
        VariantOptions::sync($product, $this->sizes);
        $live = $product->variants->where('retired', false)->pluck('sku')->all();
        $this->assertCount(6, $live);
        foreach (['shirt-s-red', 'shirt-m-red', 'shirt-l-red', 'shirt-xl-blue'] as $sku) {
            $this->assertContains($sku, $live);
        }
        $this->assertFalse($product->variants->firstWhere('sku', 'shirt-l-blue')->active);
    }

    #[Test]
    public function simple_lookup_uses_one_query_after_schema_check(): void
    {
        Product::create($this->shirt);
        $catalogue = app(Catalogue::class);
        $catalogue->find('shirt');
        DB::enableQueryLog();
        $this->assertSame('Shirt', $catalogue->find('shirt')['name']);
        $this->assertCount(1, DB::getQueryLog());
    }

    #[Test]
    public function cp_shows_retired_variants_outside_editable_values(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $variant = $product->variants->firstWhere('sku', 'shirt-s');
        $variant->update(['active' => false, 'retired' => true]);

        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->get('/cp/utilities/products/'.$product->id)->assertInertia(fn ($page) => $page
            ->where('product.retired_variants', [['id' => $variant->id, 'sku' => 'shirt-s', 'label' => 'S']])
            ->has('product.values.variants', 5)
            ->missing('product.values.retired_variants'));
    }

    #[Test]
    public function cp_keeps_variant_identity_when_sorting_options_and_renaming_a_moved_tag(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, [...$this->sizes, ['name' => 'Colour', 'values' => ['Red', 'Blue', 'Green']]]);
        $url = '/cp/utilities/products/'.$product->id;
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save());
        $values = $this->get($url)->inertiaProps('product.values');
        $this->assertCount(18, $values['variants']);
        $index = array_search('shirt-m-blue', array_column($values['variants'], 'sku'), true);
        $values['variants'][$index]['amount_cent'] = 1299;
        $values['variants'][$index]['stock'] = 0;
        $values['variants'][$index]['active'] = false;
        $values['options'] = array_reverse($values['options']);
        $values['options'][1]['name'] = 'Größe';
        $values['options'][1]['originals'] = ['M', 'XS', 'S', 'L', 'XL', 'XXL'];
        $values['options'][1]['values'] = ['Medium', 'XS', 'S', 'L', 'XL', 'XXL'];
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();

        $rows = $this->get($url)->inertiaProps('product.values.variants');
        $this->assertCount(18, $rows);
        $this->assertSame(array_replace($values['variants'][$index], ['label' => 'Blue, Medium', 'options' => ['Colour' => 'Blue', 'Größe' => 'Medium']]),
            collect($rows)->firstWhere('id', $values['variants'][$index]['id']));
    }

    #[Test]
    public function cp_interleaves_new_combinations_in_saved_option_order(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, [
            ['name' => 'Size', 'values' => ['S', 'M', 'L', 'XL']],
            ['name' => 'Colour', 'values' => ['Black']],
        ]);
        $url = '/cp/utilities/products/'.$product->id;
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save());
        $values = $this->get($url)->inertiaProps('product.values');
        $values['options'][0]['originals'] = $values['options'][0]['values'] = ['XL', 'S', 'M', 'L'];
        $values['options'][1]['values'][] = 'White';
        $values['options'][1]['originals'][] = null;
        $values['variants'][3]['amount_cent'] = 1299;
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();

        $rows = $this->get($url)->inertiaProps('product.values.variants');
        $this->assertSame([
            'XL, Black', 'XL, White', 'S, Black', 'S, White',
            'M, Black', 'M, White', 'L, Black', 'L, White',
        ], array_column($rows, 'label'));
        $this->assertSame(1299, $rows[0]['amount_cent']);
        $this->assertNull($rows[1]['amount_cent']);
    }

    #[Test]
    public function cp_distinguishes_renaming_from_replacing_a_value(): void
    {
        $product = Product::create($this->shirt);
        VariantOptions::sync($product, $this->sizes);
        $small = $product->variants->firstWhere('sku', 'shirt-s');
        $small->update(['stock' => 8]);
        $url = '/cp/utilities/products/'.$product->id;
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save());
        $values = $this->get($url)->inertiaProps('product.values');
        $values['options'][0]['values'][1] = 'Small';
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Size' => 'Small'], $small->refresh()->options);
        $this->assertSame(8, $small->stock);
        $values = $this->get($url)->inertiaProps('product.values');
        $values['options'][0]['originals'][1] = null;
        $values['options'][0]['values'][1] = 'Mini';
        $this->patchJson($url, $values)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($small);
        $this->assertNull($product->variants()->where('sku', 'shirt-mini')->sole()->stock);
    }

    #[Test]
    public function cp_retries_a_transient_write_conflict(): void
    {
        $product = Product::create($this->shirt);
        $attempts = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$attempts) {
            if (str_starts_with($sql, 'update ') && str_contains($sql, 'products')) {
                if (++$attempts === 1) {
                    throw new \PDOException('database is locked');
                }
                if ($attempts === 2) {
                    throw new \PDOException('Deadlock found when trying to get lock');
                }
            }
        });
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->patchJson('/cp/utilities/products/'.$product->id, ['name' => 'Updated'] + $this->shirt)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3, $attempts);
        $this->assertSame('Updated', $product->refresh()->name);
    }
}
