<?php

namespace Goldnead\StatamicProducts\Support\Csv;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicProducts\Support\ProductValidation;
use Goldnead\StatamicProducts\Support\SoldHandles;
use Goldnead\StatamicProducts\Support\VariantOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductImport
{
    public function __construct(private ProductValidation $rules, private Inventory $inventory) {}

    public function run(string $csv, int $brand, bool $apply = false, string $user = 'cli', ?array &$stocks = null): array
    {
        [$groups, $errors] = $this->parse($csv);
        try {
            return DB::transaction(function () use ($groups, $errors, $brand, $apply, $user, &$stocks) {
                $plan = [];
                $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0];
                $changes = [];
                SoldHandles::forget();
                foreach ($groups as $rows) {
                    $line = array_key_first($rows);
                    try {
                        $items = $this->prepare($rows, $brand, $line, $errors, $apply, $stocks);
                        foreach ($items as [$item, $number]) {
                            if (! $item->isDirty()) {
                                $counts['unchanged']++;

                                continue;
                            }
                            if (array_key_exists($item->handle ?? $item->sku, (array) config('statamic-payments.products', []))) {
                                $errors[$number][] = __('statamic-products::csv.taken');

                                continue;
                            }
                            $counts[$item->exists ? 'changed' : 'new']++;
                            if ($apply) {
                                $plan[] = [$item, $number];
                            }
                            $changes[] = $this->change($item, $number);
                        }
                    } catch (ValidationException $e) {
                        $errors[$line] = [...($errors[$line] ?? []), ...Arr::flatten($e->errors())];
                    }
                }
                if ($apply && ! $errors) {
                    $this->persist($plan, $user);
                }
                $summary = __('statamic-products::csv.summary', $counts);

                return compact('counts', 'summary', 'changes', 'errors');
            }, 3);
        } catch (ValidationException $e) {
            return ['summary' => '', 'changes' => [], 'errors' => $e->errors()];
        }
    }

    private function persist(array $plan, string $user): void
    {
        foreach ($plan as [$item, $line]) {
            if ($item instanceof ProductVariant) {
                $item->product()->associate($item->product);
            }
            $before = $item->getRawOriginal('stock');
            try {
                if (! $item->save()) {
                    $this->fail('format');
                }
                $this->inventory->manual($item, $before, $user);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages([$line => Arr::flatten($e->errors())]);
            }
        }
    }

    private function change(Product|ProductVariant $item, int $number): array
    {
        $fields = [];
        foreach ($item->getDirty() as $key => $value) {
            if ($key === 'brand_id') {
                continue;
            }
            $old = $item->getRawOriginal($key);
            if ($key === 'amount_cent') {
                $key = $item instanceof Product ? 'price' : 'variant_price';
                $old = ProductCsv::price($old);
                $value = ProductCsv::price($value);
            }
            if ($item instanceof ProductVariant && $key === 'active') {
                $key = 'variant_active';
            }
            $fields[$key] = [$old, $value];
        }

        return ['line' => $number, 'id' => $item->handle ?? $item->sku, 'fields' => $fields];
    }

    private function parse(string $csv): array
    {
        $groups = $skus = $errors = [];
        try {
            foreach (ProductCsv::records($csv) as $line => $row) {
                try {
                    if (blank($row['handle'] ?? null) || (array_key_exists('sku', $row) && (! $row['sku'] || isset($skus[$row['sku']])))) {
                        $this->fail('format');
                    }
                    if (isset($row['sku'])) {
                        $skus[$row['sku']] = $line;
                    }
                    foreach (['price', 'variant_price'] as $field) {
                        if (isset($row[$field])) {
                            if (! preg_match('/^([0-9]{1,8})(?:[,.]([0-9]{1,2}))?$/D', $row[$field], $parts)) {
                                $this->fail('price');
                            }
                            $row[$field] = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
                            if ($row[$field] > ($field === 'price' ? 4294967295 : 2147483647)) {
                                $this->fail('price');
                            }
                        }
                    }
                    $groups[$row['handle']][$line] = $row;
                } catch (ValidationException $e) {
                    $errors[$line] = [...($errors[$line] ?? []), ...Arr::flatten($e->errors())];
                }
            }
        } catch (ValidationException $e) {
            return [[], $e->errors()];
        }
        foreach (array_intersect_key($skus, $groups) as $line) {
            $errors[$line][] = __('statamic-products::messages.sku_taken');
        }
        if (! $groups && ! $errors) {
            $errors[1][] = __('statamic-products::csv.format');
        }
        ksort($groups, SORT_STRING);

        return [$groups, $errors];
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function prepare(array $rows, int $brand, int &$line, array &$errors, bool $apply, ?array &$stocks): array
    {
        $first = $line;
        $handle = $rows[$first]['handle'];
        $product = Product::where('handle', $handle)->when($apply, fn ($q) => $q->lockForUpdate())->first() ?? new Product(['brand_id' => $brand]);
        // A single-brand install does not filter by brand, whatever its rows are stamped with.
        if ((Brands::mode() !== Brands::SINGLE && $product->brand_id !== $brand) || (! $product->exists && ProductVariant::where('sku', $handle)->exists())) {
            $this->fail('taken');
        }
        $simple = ! isset($rows[$first]['sku']);
        $variants = $product->variants()->where('retired', false);
        $existing = ! $simple && $product->exists
            ? $variants->orderBy('id')->when($apply, fn ($q) => $q->lockForUpdate())->get()->keyBy('sku')
            : collect();
        $restricted = ProductCsv::restricted($product);
        $allowed = count($product->options ?? []) > 3 ? [] : ['name', 'price', 'active'];
        $unchanged = $product->exists;
        $items = [[$product, $first]];
        $fields = [];
        $keys = [...ProductCsv::PRODUCT, ...ProductCsv::GPSR];
        foreach ($rows as $line => $row) {
            foreach (Arr::only($row, $keys) as $key => $value) {
                if (array_key_exists($key, $fields) && $fields[$key] !== $value) {
                    $errors[$line][] = __('statamic-products::csv.conflict');

                    continue;
                }
                $fields[$key] = $value;
            }
            $variant = $existing->get($row['sku'] ?? '');
            $item = isset($row['sku']) ? $variant : $product;
            if ($stocks !== null && array_key_exists('stock', $row)) {
                $id = $row['sku'] ?? $handle;
                if (! $apply) {
                    $stocks[$id] = $item?->stock;
                } elseif ($item && array_key_exists($id, $stocks) && $item->stock !== $stocks[$id]
                    && (string) $item->stock !== (string) $row['stock']
                    && ! array_key_exists('stock_exported', $row)) {
                    $errors[$line][] = __('statamic-products::csv.stale');
                }
            }
            if (! $product->exists || (! $simple && ! $variant) || ($simple && isset($row['sku']))) {
                if ($restricted) {
                    $this->fail('restricted');
                }
                $unchanged = false;

                continue;
            }
            // An untouched stock cell stays untouched, even if the item sold since the export.
            $keepsStock = isset($row['stock_exported']) && ($row['stock'] ?? null) === $row['stock_exported'];
            $diff = ProductCsv::differences($product, $variant, $keepsStock ? Arr::except($row, ['stock', 'stock_exported']) : $row);
            if ($restricted && Arr::except($diff, $allowed)) {
                $this->fail('restricted');
            }
            if ($diff || (array_key_exists('stock_exported', $row) && array_key_exists('stock', $row) && $row['stock'] !== $row['stock_exported'])) {
                $unchanged = false;
            }
            if ($variant) {
                $items[] = [$variant, $line];
            }
        }
        $line = $first;
        if ($simple && count($rows) > 1) {
            $this->fail('format');
        }
        if ($unchanged) {
            return $items;
        }
        if ($restricted) {
            $fields = Arr::only($fields, $allowed);
        }
        if (array_key_exists('price', $fields)) {
            $fields['amount_cent'] = $fields['price'];
        }
        if (in_array($fields['type'] ?? null, Product::typesNeedingRef(), true)) {
            $this->fail('restricted');
        }
        if ($simple && ! $restricted) {
            if (array_intersect_key($rows[$first], array_flip(['variant_price', 'variant_active', 'stock_threshold', 'option1_name', 'option1_value', 'option2_name', 'option2_value', 'option3_name', 'option3_value']))) {
                $this->fail('format');
            }
            if ($product->exists && array_key_exists('stock', $rows[$first]) && $variants->exists()) {
                $this->fail('format');
            }
            $fields += $this->stock($rows[$first], $product);
        }
        $input = $fields + ($product->exists ? $product->only([...$keys, 'amount_cent', 'ref']) : ['active' => true]);
        $data = $this->rules->validated(Request::create('/', 'POST', $input), $product->exists ? $product : null);
        // Form normalization must never rewrite an omitted CSV field.
        if ($product->exists) {
            $explicit = array_keys($fields);
            if (isset($fields['type']) && $fields['type'] !== $product->type) {
                $explicit[] = 'digital';
            }
            $outsideChanged = isset($fields['gpsr_outside_eu']) && (bool) $fields['gpsr_outside_eu'] !== $product->gpsr_outside_eu;
            if ($outsideChanged) {
                $explicit[] = 'gpsr_eu_responsible';
            }
            $data = Arr::only($data, $explicit);
            foreach ($outsideChanged ? ['currency'] : ['currency', 'gpsr_eu_responsible'] as $key) {
                if (array_key_exists($key, $fields) && $fields[$key] === $product->getAttribute($key)) {
                    unset($data[$key]);
                }
            }
        }
        $product->fill($data);
        $this->rules->checkReservedStock($product, 'stock');
        if ($simple || $restricted) {
            return $items;
        }

        return $this->prepareVariants($product, $existing, [[$product, $first]], $rows, $line, $errors);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function prepareVariants(Product $product, Collection $existing, array $items, array $rows, int &$line, array &$errors): array
    {
        $matrix = [];
        foreach ($existing as $sku => $variant) {
            $variant->setRelation('product', $product);
            $matrix[$sku] = $variant->options;
        }
        $axes = array_column($product->options ?? [], 'name');
        foreach ($rows as $line => $row) {
            try {
                $sku = $row['sku'] ?? null;
                if (! $sku) {
                    $this->fail('format');
                }
                $variant = $existing->get($sku);
                if (! $variant) {
                    if (ProductVariant::where('sku', $sku)->exists() || Product::where('handle', $sku)->exists() || array_key_exists($sku, (array) config('statamic-payments.products', []))) {
                        $this->fail('taken');
                    }
                    $variant = new ProductVariant;
                    $variant->setRelation('product', $product);
                }
                $attrs = ['sku' => $sku, 'id' => $variant->id ?? 0] + $this->stock($row, $variant);
                foreach (['variant_price' => 'amount_cent', 'variant_active' => 'active', 'stock_threshold' => 'stock_threshold'] as $from => $to) {
                    if (array_key_exists($from, $row)) {
                        $attrs[$to] = $row[$from];
                    }
                }
                $valid = $this->rules->variants(Request::create('/', 'POST', ['variants' => [$attrs]]))['variants'][0];
                unset($valid['id']);
                $variant->fill($valid);
                $this->rules->checkReservedStock($variant, 'stock');
                $options = [];
                for ($i = 0; $i < 3; $i++) {
                    $prefix = 'option'.($i + 1);
                    $name = Arr::get($row, $prefix.'_name', $axes[$i] ?? null);
                    $value = Arr::get($row, $prefix.'_value', $matrix[$sku][$name] ?? null);
                    if ($name === null && $value === null && ! isset($axes[$i])) {
                        continue;
                    }
                    if (blank($name) || blank($value) || count($options) !== $i || isset($options[$name])) {
                        $this->fail('options');
                    }
                    $options[$name] = $value;
                }
                $axes = $axes ?: array_map('strval', array_keys($options));
                if (! $options || array_map('strval', array_keys($options)) !== $axes) {
                    $this->fail('options');
                }
                if (($matrix[$sku] ?? null) !== $options) {
                    if ($variant->exists && ($variant->stock_held > 0 || $variant->hasBeenSold())) {
                        $this->fail('options');
                    }
                    $variant->options = $options;
                }
                $matrix[$sku] = $options;
                $items[] = [$variant, $line];
            } catch (ValidationException $e) {
                $errors[$line] = [...($errors[$line] ?? []), ...Arr::flatten($e->errors())];
            }
        }
        if (count($items) !== count($rows) + 1) {
            return [];
        }
        // Preserve the saved order and all combinations omitted from the file.
        $options = [];
        foreach ($axes as $i => $name) {
            $values = array_unique(array_column($matrix, $name));
            $old = $product->options[$i]['values'] ?? [];
            $options[] = ['name' => $name, 'values' => array_values(array_unique([...array_intersect($old, $values), ...$values]))];
        }
        $expected = VariantOptions::combinations($options);
        if (count($matrix) !== count($expected) || array_diff(array_map('serialize', $expected), array_map('serialize', $matrix))) {
            $this->fail('options');
        }
        if ($product->options !== $options) {
            if ($product->stock_held > 0) {
                $this->fail('options');
            }
            $product->options = $options;
        }

        return $items;
    }

    private function stock(array $row, Product|ProductVariant $item): array
    {
        if (! array_key_exists('stock', $row)) {
            return [];
        }
        foreach (['stock', 'stock_exported'] as $field) {
            if (isset($row[$field]) && ! preg_match('/^(0|[1-9][0-9]{0,9})$/D', $row[$field])) {
                $this->fail('format');
            }
        }
        if ($item->exists && array_key_exists('stock_exported', $row)) {
            if ($row['stock'] === $row['stock_exported']) {
                return [];
            }
            $snapshot = $row['stock_exported'] === null ? null : (int) $row['stock_exported'];
            if ($snapshot !== $item->stock) {
                $this->fail('stale');
            }
        }

        return ['stock' => $row['stock']];
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages(['csv' => __('statamic-products::csv.'.$key)]);
    }
}
