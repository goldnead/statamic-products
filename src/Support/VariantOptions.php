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
    /** @param list<array{name:string, values:list<string>, original_name?:?string, originals?:list<?string>}> $options */
    public static function sync(Product $product, array $options): void
    {
        $rows = self::combinations($options);

        $previous = array_column($product->options ?? [], 'values', 'name');
        $names = $values = $clean = [];
        foreach ($options as $option) {
            $name = $option['name'];
            $labels = $option['values'];
            $clean[] = ['name' => $name, 'values' => $labels];
            $old = array_key_exists('original_name', $option) ? $option['original_name'] : $name;
            if ($old === null || ! isset($previous[$old])) {
                continue;
            }
            if (isset($names[$old]) || count($option['originals'] ?? $labels) !== count($labels)) {
                throw ValidationException::withMessages(['options' => __('statamic-products::messages.invalid_options')]);
            }
            $names[$old] = $name;
            foreach ($option['originals'] ?? $labels as $index => $from) {
                if ($from !== null && in_array($from, $previous[$old], true)) {
                    if (isset($values[$old][$from])) {
                        throw ValidationException::withMessages(['options' => __('statamic-products::messages.invalid_options')]);
                    }
                    $values[$old][$from] = $labels[$index];
                }
            }
        }

        DB::transaction(function () use ($product, $clean, $rows, $previous, $names, $values) {
            $product->options = $clean ?: null;
            $product->save();
            $existing = $product->variants()->where('retired', false)->orderBy('id')->lockForUpdate()->get();
            $missing = [];
            foreach ($rows as $row) {
                $missing[json_encode($row, JSON_THROW_ON_ERROR)] = $row;
            }

            // Batch the sale guards, including the deleting event, for this sync only.
            SoldHandles::prime($existing->pluck('sku')->all());
            try {
                $collapse = count($names) < count($previous);
                $candidates = [];
                foreach ($existing as $variant) {
                    $variant->setRelation('product', $product);
                    $current = $variant->options;
                    $target = $rows[0] ?? [];
                    $rank = [(int) ($variant->stock === null && $variant->amount_cent === null)];
                    foreach ($previous as $axis => $labels) {
                        $value = $current[$axis];
                        if (! isset($names[$axis])) {
                            $rank[] = array_search($value, $labels, true);

                            continue;
                        }
                        if (! isset($values[$axis][$value])) {
                            $target = [];
                            break;
                        }
                        $target[$names[$axis]] = $values[$axis][$value];
                    }
                    $key = json_encode($target, JSON_THROW_ON_ERROR);
                    $sold = $variant->hasBeenSold();
                    if (! isset($missing[$key]) || ($previous && ! $names) || ($collapse && $sold)) {
                        if ($sold) {
                            $variant->update(['active' => false, 'retired' => true]);
                        } else {
                            $variant->delete();
                        }

                        continue;
                    }
                    $candidates[$key][] = [$rank, $variant];
                }

                foreach ($candidates as $key => $group) {
                    usort($group, fn ($a, $b) => $a[0] <=> $b[0]);
                    [, $winner] = array_shift($group);
                    foreach ($group as [, $other]) {
                        $other->delete();
                    }
                    if ($winner->options !== $missing[$key]) {
                        $product->variants()->whereKey($winner->getKey())->update(['options' => $key]);
                    }
                    unset($missing[$key]);
                }
            } finally {
                SoldHandles::forget();
            }

            foreach ($missing as $row) {
                $sku = $product->handle.'-'.Str::slug(implode('-', $row));
                $taken = ProductVariant::where('sku', $sku)->first();
                if ($taken?->retired) {
                    $sku = substr($sku, 0, 182).'-'.Str::lower(Str::random(8));
                    $taken = ProductVariant::where('sku', $sku)->first();
                }
                if (strlen($sku) > 191 || str_ends_with($sku, '-') || $taken) {
                    throw ValidationException::withMessages(['options' => __('statamic-products::messages.sku_taken')]);
                }
                $product->variants()->create(['sku' => $sku, 'options' => $row]);
            }
            $product->unsetRelation('variants');
        });
    }

    public static function combinations(array $options): array
    {
        Validator::make(['options' => $options], [
            'options' => ['list', 'max:10'],
            'options.*' => ['array:name,values,original_name,originals'],
            'options.*.original_name' => ['nullable', 'string'],
            'options.*.originals' => ['list', 'max:500'],
            'options.*.originals.*' => ['nullable', 'string'],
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

        return $rows;
    }
}
