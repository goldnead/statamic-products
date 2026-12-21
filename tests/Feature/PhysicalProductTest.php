<?php

namespace Goldnead\StatamicProducts\Tests\Feature;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

class PhysicalProductTest extends TestCase
{
    private array $goods = [
        'handle' => 'notes', 'name' => 'Notes', 'type' => 'physical', 'amount_cent' => 999,
        'active' => true, 'gpsr_manufacturer' => 'Studio', 'gpsr_address' => 'Main 1',
        'gpsr_email' => 'studio@example.org',
    ];

    #[Test]
    public function physical_goods_keep_tax_class_and_fixed_price_even_with_a_plan(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->postJson('/cp/utilities/products', $this->goods + [
                'interval' => '1 month', 'tax_class' => 'reduced', 'price_bound' => true,
            ])
            ->assertRedirect();

        $entry = app(Catalogue::class)->find('notes');
        $this->assertSame('1 month', $entry['interval']);
        $this->assertSame('reduced', $entry['tax_class']);
        $this->assertTrue($entry['price_bound']);
    }

    #[Test]
    public function physical_goods_need_no_pointer_and_cannot_be_digital(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->postJson('/cp/utilities/products', $this->goods + ['digital' => true, 'tax_class' => 'reduced', 'price_bound' => true])
            ->assertRedirect();

        $product = Product::sole();
        $this->assertFalse($product->digital);
        $product->update(['digital' => true, 'ref' => 'old']);
        $this->assertNull($product->refresh()->ref);
        $this->assertFalse($product->digital);

        $entry = app(Catalogue::class)->find('notes');
        $this->assertSame('physical', $entry['type']);
        $this->assertSame('reduced', $entry['tax_class']);
        $this->assertTrue($entry['price_bound']);
        $this->assertSame(['manufacturer' => 'Studio', 'address' => 'Main 1', 'email' => 'studio@example.org'], $entry['gpsr']);
    }

    #[Test]
    public function gpsr_fields_and_non_eu_contact_are_required(): void
    {
        $this->actingAs(tap(User::make()->email('cp@example.org')->makeSuper())->save())
            ->postJson('/cp/utilities/products', ['gpsr_manufacturer' => '', 'gpsr_address' => '', 'gpsr_email' => '', 'gpsr_outside_eu' => true] + $this->goods)
            ->assertJsonValidationErrors(['gpsr_manufacturer', 'gpsr_address', 'gpsr_email', 'gpsr_eu_responsible']);
        $this->postJson('/cp/utilities/products', $this->goods + ['gpsr_outside_eu' => true, 'gpsr_eu_responsible' => 'Berlin'])
            ->assertRedirect();
        $this->assertSame('Berlin', Product::sole()->toCatalogueEntry()['gpsr']['eu_responsible']);
    }
}
