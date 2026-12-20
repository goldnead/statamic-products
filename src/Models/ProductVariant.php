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
 * @property bool $active
 * @property-read Product $product
 */
class ProductVariant extends Model
{
    use ReservesCatalogueHandle;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['options' => 'array', 'active' => 'boolean', 'amount_cent' => 'integer', 'stock' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $variant): void {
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
            if ($variant->hasBeenSold()) {
                throw ValidationException::withMessages(['options' => __('statamic-products::messages.sold_options')]);
            }
        });
    }

    public function hasBeenSold(): bool
    {
        return Product::handleWasSold($this->getOriginal('sku', $this->sku));
    }

    public function label(Product $product): string
    {
        $values = $this->options;
        $ordered = [];
        foreach ($product->options ?? [] as $option) {
            $name = $option['name'];
            if (isset($values[$name])) {
                $ordered[$name] = $values[$name];
            }
        }

        return implode(', ', $ordered + $values);
    }

    /** @return array<string, mixed> */
    public function toCatalogueEntry(): array
    {
        $product = $this->product;
        $suffix = ' ('.mb_substr($this->label($product), 0, 187).')';

        return [
            'handle' => $this->sku,
            'product' => $product->handle,
            'name' => mb_substr($product->name, 0, 191 - mb_strlen($suffix)).$suffix,
            'amount_cent' => $this->amount_cent ?? $product->amount_cent,
        ] + $product->toCatalogueEntry();
    }
}
