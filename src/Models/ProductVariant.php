<?php

namespace Goldnead\StatamicProducts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * @property string $sku
 * @property array<string, string> $options
 * @property int|null $amount_cent
 * @property int|null $stock
 * @property int $stock_held
 * @property int|null $stock_threshold
 * @property bool $stock_low
 * @property bool $retired
 * @property bool $active
 * @property-read Product $product
 */
class ProductVariant extends Model
{
    use ReservesCatalogueHandle;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['options' => 'array', 'retired' => 'boolean', 'active' => 'boolean', 'amount_cent' => 'integer', 'stock' => 'integer', 'stock_held' => 'integer', 'stock_threshold' => 'integer', 'stock_low' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    private function hasReservedStock(): bool
    {
        return self::whereKey($this->getKey())->lockForUpdate()->value('stock_held') > 0;
    }

    protected static function booted(): void
    {
        static::saving(function (self $variant): void {
            if ($variant->isDirty(['sku', 'product_id']) && $variant->exists && $variant->hasReservedStock()) {
                throw ValidationException::withMessages(['sku' => __('statamic-products::messages.stock_reserved')]);
            }

            if ($variant->exists && $variant->isDirty(['sku', 'product_id', 'options']) && $variant->hasBeenSold()) {
                throw ValidationException::withMessages(['sku' => __('statamic-products::messages.handle_frozen')]);
            }

            if ($variant->isDirty('sku') && ! preg_match('/[a-z]/i', $variant->sku)) {
                throw ValidationException::withMessages(['sku' => __('statamic-products::messages.sku_letter')]);
            }

            if ($variant->isDirty('sku') && (Product::where('handle', $variant->sku)->exists()
                || array_key_exists($variant->sku, (array) config('statamic-payments.products', [])))) {
                throw ValidationException::withMessages(['sku' => __('statamic-products::messages.sku_taken')]);
            }
        });

        static::deleting(function (self $variant): void {
            if ($variant->hasReservedStock()) {
                throw ValidationException::withMessages(['options' => __('statamic-products::messages.stock_reserved')]);
            }

            if ($variant->hasBeenSold()) {
                throw ValidationException::withMessages(['options' => __('statamic-products::messages.sold_options')]);
            }
        });
    }

    public function hasBeenSold(): bool
    {
        return Product::handleWasSold($this->getOriginal('sku', $this->sku));
    }

    /** @return array<string, string> */
    public function getOptionsAttribute(string $json): array
    {
        $values = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        ksort($values);
        $axes = array_flip(array_column($this->product->options ?? [], 'name'));

        return array_replace(array_intersect_key($axes, $values), $values);
    }

    public function label(Product $product): string
    {
        $this->setRelation('product', $product);

        return implode(', ', $this->options);
    }

    /** @return array<string, mixed> */
    public function toCatalogueEntry(): array
    {
        $product = $this->product;
        $label = $this->label($product);
        $suffix = $label === '' ? '' : ' ('.mb_substr($label, 0, 187).')';

        return [
            'handle' => $this->sku,
            'available' => ! config('statamic-products.manage_stock', true) || $this->stock === null || $this->stock > $this->stock_held,
            'product' => $product->handle,
            // Payments 1.34 otherwise takes the parent handle as the physical item.
            'products' => [$this->sku],
            'name' => mb_substr($product->name, 0, 191 - mb_strlen($suffix)).$suffix,
            'amount_cent' => $this->amount_cent ?? $product->amount_cent,
        ] + $product->toCatalogueEntry();
    }
}
