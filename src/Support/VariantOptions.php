<?php

namespace Goldnead\StatamicProducts\Support;

use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VariantOptions
{
    /** @param list<array{name:string, values:list<string>}> $options */
    public static function sync(Product $product, array $options): void
    {
        Validator::make(['options' => $options], [
            'options' => ['list', 'max:10'],
            'options.*' => ['array:name,values'],
            'options.*.name' => ['required', 'string', 'distinct:ignore_case', 'max:100'],
            'options.*.values' => ['required', 'array', 'list', 'max:500'],
            'options.*.values.*' => ['required', 'string', 'max:100'],
        ])->validate();

        $rows = $options === [] ? [] : [[]];
        foreach ($options as $option) {
            $values = $option['values'];
            if (count($values) !== count(array_unique($values)) || count($values) * count($rows) > 500) {
                throw ValidationException::withMessages(['options' => __('statamic-products::messages.invalid_options')]);
            }
            $next = [];
            foreach ($rows as $row) {
                foreach ($values as $value) {
                    $next[] = $row + [$option['name'] => $value];
                }
            }
            $rows = $next;
        }

        DB::transaction(function () use ($product, $options, $rows) {
            $previous = $product->options ?? [];
            $names = self::mapping(array_column($previous, 'name'), array_column($options, 'name'));
            $byName = array_column($options, 'values', 'name');
            $values = [];
            foreach ($previous as $option) {
                $name = $option['name'];
                $values[$name] = isset($names[$name])
                    ? self::mapping($option['values'], $byName[$names[$name]])
                    : [];
            }

            $product->options = $options ?: null;
            $product->save();
            $existing = $product->variants()->get();
            $missing = [];
            foreach ($rows as $row) {
                $missing[json_encode($row, JSON_THROW_ON_ERROR)] = $row;
            }

            // New axes start at their first value. When collapsing an axis,
            // keep its first value and run normal sale guards on the rest.
            foreach ($existing as $variant) {
                $target = $rows[0] ?? [];
                foreach ($previous as $option) {
                    $name = $option['name'];
                    $value = $variant->options[$name];
                    if (! isset($names[$name]) && $value === $option['values'][0]) {
                        continue;
                    }
                    if (! isset($values[$name][$value])) {
                        $target = [];
                        break;
                    }
                    $target[$names[$name]] = $values[$name][$value];
                }
                $key = json_encode($target, JSON_THROW_ON_ERROR);
                if (! isset($missing[$key])) {
                    $variant->delete();

                    continue;
                }

                unset($missing[$key]);
                if ($variant->options !== $target) {
                    // Only relabel the existing combination, including paid
                    // SKUs. Never bypass the guard for edits to SKU or owner.
                    $product->variants()->whereKey($variant->getKey())->update(['options' => $key]);
                }
            }

            foreach ($missing as $row) {
                $sku = $product->handle.'-'.Str::slug(implode('-', $row));
                if (strlen($sku) > 191 || str_ends_with($sku, '-') || ProductVariant::where('sku', $sku)->exists()) {
                    throw ValidationException::withMessages(['options' => __('statamic-products::messages.sku_taken')]);
                }
                $product->variants()->create(['sku' => $sku, 'options' => $row]);
            }
            $product->unsetRelation('variants');
        });
    }

    /** Match unchanged labels first, then pair remaining edits in form order. */
    private static function mapping(array $old, array $new): array
    {
        $added = array_values(array_diff($new, $old));
        $map = [];
        foreach ($old as $label) {
            if (in_array($label, $new, true)) {
                $map[$label] = $label;
            } elseif ($added !== []) {
                $map[$label] = array_shift($added);
            }
        }

        return $map;
    }
}
