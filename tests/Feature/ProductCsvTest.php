<?php

namespace Goldnead\StatamicProducts\Tests\Feature;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicProducts\Support\Csv\ProductCsv;
use Goldnead\StatamicProducts\Support\Csv\ProductImport;
use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicProducts\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class ProductCsvTest extends TestCase
{
    private const URL = '/cp/utilities/products/csv';

    private const GOODS = "handle;name;price;type;gpsr_manufacturer;gpsr_address;gpsr_email;sku;option1_name;option1_value;stock;variant_price;stock_threshold\nshirt;Shirt;19,90;physical;Shop;Weg;shop@example.org;shirt-s;Größe;S;5;18.99;2\nshirt;Shirt;19,90;physical;Shop;Weg;shop@example.org;shirt-m;Größe;M;8;;";

    private function runCsv(string $csv, int $brand = 0): array
    {
        return app(ProductImport::class)->run($csv, $brand, true);
    }

    private function goods(): Product
    {
        $report = $this->runCsv(self::GOODS);
        $this->assertEmpty($report['errors'], json_encode($report));

        return Product::sole();
    }

    private function download(string $handle = 'book', int $brand = 0): Product
    {
        return Product::create(['name' => 'Secret', 'handle' => $handle, 'brand_id' => $brand, 'digital' => true, 'amount_cent' => 100, 'type' => 'download']);
    }

    private function export(): string
    {
        return ProductCsv::export(0, fn () => null);
    }

    public function test_excel_round_trip_preserves_variants_and_literal_prefixes(): void
    {
        $product = $this->goods();
        $this->assertSame(1990, $product->amount_cent);
        $this->assertSame(1899, $product->variants->first()->amount_cent);
        foreach (['=1+1', '+test', '-test', '@test', "\ttest", "\rtest", "'=literal", 'NULL', "'NULL", "'text", "\"a\";\nÖ\\"] as $i => $name) {
            $this->download("book$i")->update(['name' => $name]);
        }
        $csv = $this->export();
        $this->assertStringStartsWith("\xEF\xBB\xBFhandle;name;type;price;currency;digital;tax_class;price_bound;active;option1_name;option1_value;option2_name;option2_value;option3_name;option3_value;sku;variant_price;variant_active;stock;stock_exported;stock_threshold;gpsr_manufacturer;gpsr_address;gpsr_email;gpsr_outside_eu;gpsr_eu_responsible;gpsr_safety_instructions\r\n", $csv);
        $this->assertStringContainsString('shirt;Shirt;physical;19,90', $csv);
        foreach (['=1+1', '+test', '-test', '@test', "\ttest", "\rtest"] as $name) {
            $this->assertStringContainsString("'".$name, $csv);
        }
        $report = $this->runCsv($csv);
        $this->assertEmpty($report['errors'], json_encode($report));
        $this->assertSame(['new' => 0, 'changed' => 0, 'unchanged' => 14], $report['counts']);
        $this->assertSame($csv, $this->export());
        $this->assertSame(2, DB::table('product_stock_movements')->count());
    }

    public function test_single_brand_install_includes_products_stamped_with_a_brand(): void
    {
        $this->download('book', 1);
        $csv = $this->export();
        $this->assertStringContainsString('Secret', $csv);
        $report = $this->runCsv(str_replace('Secret', 'Changed', $csv));
        $this->assertEmpty($report['errors'], json_encode($report));
        $this->assertSame('Changed', Product::sole()->name);
        $this->assertSame(1, Product::sole()->brand_id);
    }

    public function test_windows_tab_comma_and_decimal_prices(): void
    {
        $this->download();
        $this->assertEmpty($this->runCsv("handle\tname\tprice\nbook\tGr\xf6\xdfe\t19.90")['errors']);
        $this->assertSame('Größe', Product::sole()->name);
        $this->assertSame(1990, Product::sole()->amount_cent);
        $this->assertEmpty($this->runCsv("handle,price\nbook,\"0,29\"")['errors']);
        foreach (['1.000', '1.000,00', '19,999', '-1', '1e2', '1,2.3'] as $bad) {
            $this->assertArrayHasKey(2, $this->runCsv("handle;price\nbook;$bad")['errors']);
        }
        $this->assertSame(29, Product::sole()->amount_cent);
    }

    public function test_invalid_file_and_conflicting_product_rows_write_nothing(): void
    {
        $this->download();
        $report = $this->runCsv("handle;name;type;price;digital\nbook;Changed;;;\nnew;New;physical;10;\nother;Other;download;12;invalid");
        $this->assertSame([3, 4], array_keys($report['errors']));
        $this->assertSame('Secret', Product::sole()->name);
        $this->assertArrayHasKey(3, $this->runCsv(str_replace('Shirt;19,90;physical;Shop;Weg;shop@example.org;shirt-m', 'Other;19,90;physical;Shop;Weg;shop@example.org;shirt-m', self::GOODS))['errors']);
        $this->assertSame(0, ProductVariant::count());
    }

    public function test_partial_updates_keep_missing_variants_and_journal_explicit_null(): void
    {
        $this->goods();
        $report = $this->runCsv("handle;sku;name;stock;variant_price;variant_active\nshirt;shirt-s;;NULL;;0");
        $this->assertEmpty($report['errors'], json_encode($report));
        $this->assertSame('Shirt', Product::sole()->name);
        $this->assertSame(8, ProductVariant::whereSku('shirt-m')->first()->stock);
        $small = ProductVariant::whereSku('shirt-s')->first();
        $this->assertNull($small->stock);
        $this->assertSame(1899, $small->amount_cent);
        $this->assertFalse($small->active);
        $this->assertDatabaseHas('product_stock_movements', ['handle' => 'shirt-s', 'type' => 'manual', 'stock_before' => 5, 'stock_after' => null]);
        $this->assertEmpty($this->runCsv("handle;sku;option1_value\nshirt;shirt-l;L")['errors']);
        $this->assertSame(['S', 'M', 'L'], Product::sole()->options[0]['values']);
    }

    public function test_sale_and_reserved_stock_are_protected(): void
    {
        $this->goods();
        $csv = $this->export();
        $small = ProductVariant::whereSku('shirt-s')->first();
        $inventory = app(Inventory::class);
        $payment = fn () => Payment::create(['product' => 'shirt-s', 'provider_id' => uniqid(), 'amount_cent' => 1899]);
        $sale = $payment();
        $this->assertTrue($inventory->hold($sale, [['handle' => 'shirt-s', 'quantity' => 1]]));
        $this->assertTrue($inventory->commit($sale));
        $this->assertTrue($inventory->hold($payment(), [['handle' => 'shirt-s', 'quantity' => 2]]));
        $this->assertDatabaseHas('product_stock_movements', ['handle' => 'shirt-s', 'type' => 'sale', 'stock_after' => 4]);
        $this->assertEmpty($this->runCsv($csv)['errors']);
        $this->assertSame(4, $small->refresh()->stock);
        $this->assertSame([__('statamic-products::csv.stale')], $this->runCsv(str_replace(';5;5;', ';9;5;', $csv))['errors'][2]);
        $this->assertArrayHasKey(2, $this->runCsv("handle;sku;stock\nshirt;shirt-s;1")['errors']);
        $this->assertSame(4, $small->refresh()->stock);
    }

    public function test_restricted_records_warn_and_refuse_changes(): void
    {
        $this->download('sub')->update(['interval' => '1 month']);
        $this->download('ref')->update(['type' => 'access', 'ref' => 'private']);
        $this->download('many')->update(['options' => array_fill(0, 4, ['name' => 'axis', 'values' => ['x']])]);
        $warnings = [];
        $csv = ProductCsv::export(0, function ($handle) use (&$warnings) {
            $warnings[] = $handle;
        });
        $this->assertSame(['sub', 'ref', 'many'], $warnings);
        $this->assertEmpty($this->runCsv($csv)['errors']);
        $this->assertCount(3, $this->runCsv("handle;digital\nsub;0\nref;0\nmany;0")['errors']);
    }

    public function test_limits_and_malformed_input_fail_closed(): void
    {
        foreach ([str_repeat('x', 2097153), "handle\n".str_repeat("x\n", 5001), "handle;name\nbook;\"broken", "handle;name;name\nbook;x;y", "handle;typo\nbook;x"] as $csv) {
            $this->assertNotEmpty($this->runCsv($csv)['errors']);
        }
        $this->assertSame(0, Product::count());
    }

    public function test_utility_requires_permission(): void
    {
        $role = tap(Role::make('only-cp')->addPermission('access cp'))->save();
        $this->actingAs(tap(User::make()->email('user@example.org')->assignRole($role))->save());
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/preview')->assertForbidden();
        $this->postJson(self::URL.'/apply')->assertForbidden();
    }

    private function loginAs(string $name): void
    {
        $this->actingAs(tap(User::make()->email($name.'@example.org')->makeSuper())->save());
    }

    public function test_preview_bound_to_user_and_expiry_and_rechecked_on_apply(): void
    {
        $this->loginAs('admin');
        $this->goods();
        $this->get(self::URL)->assertOk()->assertDownload('products.csv');
        $preview = fn () => $this->postJson(self::URL.'/preview', ['file' => UploadedFile::fake()->createWithContent('products.csv', "handle;sku;stock;stock_exported\nshirt;shirt-s;9;5")])->assertOk()->assertJsonPath('changes.0.fields.stock.0', 5)->json('token');
        $token = $preview();
        $admin = auth()->user();
        $this->actingAs(User::make()->id('second')->email('second@example.org')->makeSuper());
        $this->postJson(self::URL.'/apply', compact('token'))->assertStatus(422);
        $this->actingAs($admin);
        $this->travel(31)->minutes();
        $this->postJson(self::URL.'/apply', compact('token'))->assertStatus(422);
        $token = $preview();
        $small = ProductVariant::whereSku('shirt-s')->first();
        $small->update(['stock' => 4]);
        $this->postJson(self::URL.'/apply', compact('token'))->assertOk()->assertJsonPath('errors.2.0', __('statamic-products::csv.stale'));
        $this->assertSame(4, $small->refresh()->stock);
    }

    public function test_brand_scope_cli_dry_run_and_cp_cache(): void
    {
        $manager = new class
        {
            public int $id = 1;

            public function multiBrandEnabled()
            {
                return true;
            }

            public function hasCurrent()
            {
                return true;
            }

            public function currentId()
            {
                return $this->id;
            }

            public function runFor($id, $callback)
            {
                $this->id = $id;

                return $callback();
            }
        };
        $this->app->instance('brand-context', $manager);
        $this->loginAs('admin');
        $this->download('foreign', 2)->variants()->create(['sku' => 'foreign-s', 'options' => ['Size' => 'S']]);
        $this->download('local', 1)->update(['name' => 'Local']);
        $this->get(self::URL)->assertDontSee('Secret')->assertSee('Local');
        $report = $this->runCsv("handle;sku;name;option1_name;option1_value\nforeign;;New;;\nlocal;foreign-s;;Size;S", 1);
        $this->assertCount(2, $report['errors']);
        $this->assertStringNotContainsString('Secret', json_encode($report));
        $token = $this->postJson(self::URL.'/preview', ['file' => UploadedFile::fake()->createWithContent('test.csv', "handle;name\nlocal;Changed")])->assertOk()->json('token');
        $manager->id = 2;
        $this->postJson(self::URL.'/apply', compact('token'))->assertStatus(422);
        $manager->id = 1;
        $this->from('/cp/utilities/products')->post(self::URL.'/apply', compact('token'), ['X-Inertia' => 'true'])
            ->assertRedirect('/cp/utilities/products')->assertSessionHas('message');
        $file = tempnam(sys_get_temp_dir(), 'products');
        try {
            $this->artisan('products:export', ['datei' => $file])->assertFailed();
            $this->artisan('products:export', ['datei' => $file, '--brand' => '1'])->assertSuccessful();
            $this->assertStringContainsString('Changed', file_get_contents($file));
            $this->assertStringNotContainsString('Secret', file_get_contents($file));
            file_put_contents($file, "handle;name;type;digital;price\nnew;New;download;1;10");
            $this->artisan('products:import', ['datei' => $file])->assertFailed();
            $this->artisan('products:import', ['datei' => $file, '--brand' => '2', '--dry-run' => true])->assertSuccessful();
            $this->assertSame(2, Product::count());
            $this->artisan('products:import', ['datei' => $file, '--brand' => '2'])->assertSuccessful();
            $this->assertSame(2, Product::whereHandle('new')->first()->brand_id);
        } finally {
            unlink($file);
        }
    }

    public function test_simple_physical_stock_and_gpsr_validation_use_form_rules(): void
    {
        $csv = "handle;name;type;price;gpsr_manufacturer;gpsr_email;gpsr_address;gpsr_outside_eu;stock;tax_class;price_bound\nnotes;Noten;physical;4.50;Studio;mail@example.org;Weg;0;10;reduced;1";
        $this->assertArrayHasKey(2, $this->runCsv(str_replace(';0;10;', ';1;10;', $csv))['errors']);
        $this->assertEmpty($this->runCsv($csv)['errors']);
        $product = Product::sole();
        $this->assertTrue($product->price_bound);
        $this->assertSame('reduced', $product->tax_class);
        $this->assertStringContainsString(';10;10;', $this->export());
        $product->update(['stock_held' => 3]);
        $this->assertArrayHasKey(2, $this->runCsv("handle;stock\nnotes;2")['errors']);
        $this->assertEmpty($this->runCsv("handle;stock;tax_class\nnotes;NULL;NULL")['errors']);
        $this->assertNull($product->refresh()->stock);
        $this->assertNull($product->tax_class);
        $this->assertDatabaseHas('product_stock_movements', ['handle' => 'notes', 'stock_before' => 10, 'stock_after' => null]);
    }

    public function test_three_axes_require_complete_combinations_and_unique_skus(): void
    {
        $this->download();
        $csv = "handle;sku;option1_name;option1_value;option2_name;option2_value;option3_name;option3_value\nbook;b1;Size;S;Color;Red;Style;A\nbook;b2;Size;M;Color;Red;Style;A";
        $this->assertNotEmpty($this->runCsv(str_replace('b2;', 'b1;', $csv))['errors']);
        $this->assertNotEmpty($this->runCsv($csv."\nbook;b3;Size;M;Color;Blue;Style;A")['errors']);
        $this->assertSame(0, ProductVariant::count());
        $this->assertEmpty($this->runCsv($csv)['errors']);
        $this->assertSame(3, $this->runCsv($this->export())['counts']['unchanged']);
        $this->assertEmpty($this->runCsv("handle;sku;option1_value\nbook;b1;L")['errors']);
        $this->assertSame('L', ProductVariant::whereSku('b1')->first()->options['Size']);
    }

    public function test_late_save_veto_rolls_back_products_variants_and_journal(): void
    {
        ProductVariant::saving(fn (ProductVariant $variant) => $variant->sku === 'shirt-m' ? false : null);
        $this->assertArrayHasKey(3, $this->runCsv(self::GOODS)['errors']);
        $this->assertSame(0, Product::count());
        $this->assertSame(0, ProductVariant::count());
        $this->assertDatabaseCount('product_stock_movements', 0);
        $this->assertDatabaseCount('product_catalogue_handles', 0);
    }

    public function test_cp_rejects_oversize_uploads_and_tampered_cache(): void
    {
        $this->loginAs('admin');
        $this->postJson(self::URL.'/preview', ['file' => UploadedFile::fake()->create('products.csv', 2049)])->assertJsonValidationErrors('file');
        $token = $this->postJson(self::URL.'/preview', ['file' => UploadedFile::fake()->createWithContent('products.csv', self::GOODS)])
            ->assertJsonPath('counts.new', 3)->json('token');
        $this->assertSame(0, Product::count());
        cache()->put('products:csv:0:'.auth()->id().':'.$token, str_replace('Shirt', 'Other', self::GOODS));
        $this->postJson(self::URL.'/apply', compact('token'))->assertStatus(422);
        $this->assertSame(0, Product::count());
    }

    private function previewToken(string $csv): string
    {
        return $this->postJson(self::URL.'/preview', ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)])->assertJsonPath('errors', [])->json('token');
    }

    public function test_preview_remembers_stock_without_export_column(): void
    {
        $this->loginAs('admin');
        $this->goods();
        $token = $this->previewToken("handle;sku;stock\nshirt;shirt-s;9\nshirt;shirt-m;8");
        ProductVariant::query()->decrement('stock');
        $this->postJson(self::URL.'/apply', compact('token'))->assertJsonPath('errors.2.0', __('statamic-products::csv.stale'))->assertJsonPath('errors.3.0', __('statamic-products::csv.stale'));
        $this->assertSame(4, ProductVariant::whereSku('shirt-s')->value('stock'));
    }

    public function test_simple_stock_snapshot_includes_unlimited(): void
    {
        $this->loginAs('admin');
        $this->runCsv("handle;name;type;price;gpsr_manufacturer;gpsr_email;gpsr_address\nnotes;Noten;physical;4.50;Studio;mail@example.org;Weg");
        $token = $this->previewToken("handle;stock\nnotes;8");
        $csv = $this->export();
        Product::sole()->update(['stock' => 5]);
        $this->postJson(self::URL.'/apply', compact('token'))->assertJsonPath('errors.2.0', __('statamic-products::csv.stale'));
        $this->assertSame([__('statamic-products::csv.stale')], $this->runCsv(str_replace(';;NULL;', ';8;NULL;', $csv))['errors'][2]);
        $this->assertSame(5, Product::sole()->stock);
    }

    public function test_unlimited_snapshot_is_explicit(): void
    {
        $this->download();
        $this->assertStringContainsString(';NULL;', $this->export());
    }

    public function test_configured_keys_only_block_writes(): void
    {
        $this->goods();
        $this->download();
        config(['statamic-payments.products' => array_fill_keys(['book', 'shirt-s', 'new', 'new-s'], [])]);
        $this->assertEmpty($this->runCsv($this->export())['errors']);
        foreach (["handle;name\nbook;Other", "handle;sku;stock\nshirt;shirt-s;9", "handle;name;type;price;digital\nnew;New;download;2;1", "handle;sku;option1_value\nshirt;new-s;L"] as $csv) {
            $this->assertArrayHasKey(2, app(ProductImport::class)->run($csv, 0)['errors']);
        }
    }

    public function test_excel_numeric_identifiers_round_trip(): void
    {
        $this->goods()->update(['handle' => '00123']);
        ProductVariant::whereSku('shirt-s')->update(['sku' => '1e5']);
        $csv = $this->export();
        $this->assertStringContainsString("'00123;", $csv);
        $this->assertStringContainsString(";'1e5;", $csv);
        $this->assertSame(3, $this->runCsv($csv)['counts']['unchanged']);
    }

    public function test_preview_skips_retired_models(): void
    {
        $product = $this->goods();
        $product->variants()->create(['sku' => 'old', 'options' => [], 'retired' => true]);
        ProductVariant::retrieved(fn ($v) => $this->assertFalse($v->retired));
        $this->assertEmpty(app(ProductImport::class)->run(self::GOODS, 0)['errors']);
    }

    public function test_5000_rows_with_limited_memory(): void
    {
        for ($i = 0; $i < 5000; $i += 100) {
            Product::insert(array_map(fn ($n) => ['handle' => 'p'.$n, 'name' => 'Book', 'type' => 'download', 'digital' => true, 'amount_cent' => 100], range($i, $i + 99)));
        }
        $csv = $this->export();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = memory_get_usage();
        $this->assertSame(5000, $this->runCsv($csv)['counts']['unchanged']);
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $start);
    }

    public function test_windows_preview_cache_is_utf8(): void
    {
        $this->loginAs('admin');
        $token = $this->previewToken(mb_convert_encoding(self::GOODS, 'Windows-1252', 'UTF-8'));
        $this->assertTrue(mb_check_encoding(cache()->get('products:csv:0:'.auth()->id().':'.$token), 'UTF-8'));
        $this->postJson(self::URL.'/apply', compact('token'))->assertJsonPath('errors', []);
        $this->assertSame('Größe', Product::sole()->options[0]['name']);
    }

    public function test_preview_shows_responsible_removal(): void
    {
        $this->goods()->update(['gpsr_outside_eu' => true, 'gpsr_eu_responsible' => 'Shop']);
        $report = app(ProductImport::class)->run("handle;gpsr_outside_eu;gpsr_eu_responsible\nshirt;0;Shop", 0);
        $this->assertSame(['Shop', null], $report['changes'][0]['fields']['gpsr_eu_responsible']);
    }

    public function test_conflict_keeps_other_row_errors(): void
    {
        $this->goods();
        $errors = $this->runCsv("handle;name;sku;stock\nshirt;A;shirt-s;5\nshirt;B;shirt-m;8\nshirt;A;shirt-l;bad")['errors'];
        $this->assertArrayHasKey(3, $errors);
        $this->assertArrayHasKey(4, $errors);
    }

    public function test_excel_separator_directives(): void
    {
        $this->download();
        foreach ([';', ',', "\t"] as $sep) {
            $this->assertEmpty($this->runCsv("sep=$sep\r\nhandle{$sep}name\r\nbook{$sep}Test")['errors']);
        }
    }

    public function test_all_types_round_trip_and_restricted_edits(): void
    {
        $this->goods();
        $this->download();
        $this->download('sub')->update(['interval' => '1 month']);
        foreach (Product::typesNeedingRef() as $type) {
            $this->download($type)->update(['type' => $type, 'ref' => 'private']);
        }
        $many = $this->download('many');
        $many->update(['options' => array_map(fn ($name) => compact('name') + ['values' => ['x']], ['a', 'b', 'c', 'd'])]);
        $many->variants()->create(['sku' => 'four', 'options' => array_fill_keys(['a', 'b', 'c', 'd'], 'x')]);
        $csv = $this->export();
        $report = $this->runCsv($csv);
        $this->assertEmpty($report['errors']);
        $this->assertEmpty($report['changes']);
        $this->assertSame(2, $this->runCsv("handle;name;price;active\nsub;Sub;3;0\naccess;Access;4;0")['counts']['changed']);
        $this->assertSame(400, Product::whereHandle('access')->value('amount_cent'));
        $this->assertSame('private', Product::whereHandle('access')->value('ref'));
        foreach (["handle;name\nmany;Other", "handle;sku;stock\nmany;four;2", "handle;tax_class\nsub;other", "handle;stock\naccess;3", "handle;name\nsub;NULL"] as $bad) {
            $this->assertArrayHasKey(2, $this->runCsv($bad)['errors']);
        }

        // A sale after the export must not block an otherwise untouched row.
        $many->variants()->update(['stock' => 4]);
        $this->assertEmpty($this->runCsv("handle;sku;stock;stock_exported\nmany;four;5;5")['errors']);
        $this->assertSame(4, $many->variants()->value('stock'));
    }

    public function test_empty_variant_label_has_no_suffix(): void
    {
        $variant = $this->download()->variants()->create(['sku' => 'audio', 'options' => []]);
        $this->assertSame('Secret', $variant->toCatalogueEntry()['name']);
    }
}
