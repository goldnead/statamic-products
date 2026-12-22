<?php

namespace Goldnead\StatamicProducts\Support\Csv;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Validation\ValidationException;

final class ProductCsv
{
    public const MAX_BYTES = 2097152;

    public const PRODUCT = ['handle', 'name', 'type', 'price', 'currency', 'digital', 'tax_class', 'price_bound', 'active'];

    public const GPSR = ['gpsr_manufacturer', 'gpsr_address', 'gpsr_email', 'gpsr_outside_eu', 'gpsr_eu_responsible', 'gpsr_safety_instructions'];

    public const HEADER = [...self::PRODUCT, 'option1_name', 'option1_value', 'option2_name', 'option2_value', 'option3_name', 'option3_value', 'sku', 'variant_price', 'variant_active', 'stock', 'stock_exported', 'stock_threshold', ...self::GPSR];

    private const BOM = "\xEF\xBB\xBF";

    public static function restricted(Product $product): bool
    {
        return filled($product->interval) || count($product->options ?? []) > 3 || in_array($product->type, Product::typesNeedingRef(), true);
    }

    public static function export(int $brand, callable $warn): string
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, self::BOM);
        fputcsv($stream, self::HEADER, ';', '"', '', "\r\n");
        foreach (Brands::only(Product::query(), $brand)->with(['variants' => fn ($q) => $q->where('retired', false)->orderBy('id')])->lazyById(100) as $product) {
            if (self::restricted($product)) {
                $warn($product->handle);
            }
            foreach ($product->variants->isEmpty() ? [null] : $product->variants as $variant) {
                $row = self::row($product, $variant);
                fputcsv($stream, array_map(fn ($key) => $key === 'stock_exported' && $row[$key] === null ? 'NULL' : self::escape($row[$key] ?? '', $key), self::HEADER), ';', '"', '', "\r\n");
            }
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private static function row(Product $product, ?ProductVariant $variant): array
    {
        $stock = ($variant ?? $product)->stock;
        $row = $product->only([...self::PRODUCT, ...self::GPSR]);
        $row['price'] = self::price($product->amount_cent);
        $row['stock'] = $row['stock_exported'] = $stock;
        if ($variant) {
            $variant->setRelation('product', $product);
            $row['sku'] = $variant->sku;
            $row['variant_price'] = self::price($variant->amount_cent);
            $row['variant_active'] = $variant->active;
            $row['stock_threshold'] = $variant->stock_threshold;
            foreach (array_slice($product->options ?? [], 0, 3) as $i => $axis) {
                $prefix = 'option'.($i + 1);
                $row[$prefix.'_name'] = $axis['name'];
                $row[$prefix.'_value'] = $variant->options[$axis['name']] ?? '';
            }
        }

        return $row;
    }

    /** Compare supplied cells in the same units as the parsed import. */
    public static function differences(Product $product, ?ProductVariant $variant, array $row): array
    {
        $current = self::row($product, $variant);
        $current['price'] = $product->amount_cent;
        $current['variant_price'] = $variant?->amount_cent;
        unset($row['stock_exported']);
        foreach ($row as $key => $value) {
            $stored = $current[$key] ?? null;
            if (is_bool($stored)) {
                $stored = (int) $stored;
            }
            if ($stored === null ? $value === null : (string) $stored === (string) $value && $value !== null) {
                unset($row[$key]);
            }
        }

        return $row;
    }

    public static function price(?int $cent): ?string
    {
        return $cent === null ? null : sprintf('%d,%02d', intdiv($cent, 100), $cent % 100);
    }

    private static function escape(mixed $value, string $key): string
    {
        $text = is_bool($value) ? (string) (int) $value : (string) $value;

        return (in_array($key, ['handle', 'sku'], true) && is_numeric($text)) || $text === 'NULL' || preg_match("/^['=+@\\t\\r-]/", $text) ? "'".$text : $text;
    }

    private static function decode(string $value, string $key): ?string
    {
        if ($value === 'NULL') {
            return null;
        }

        return (in_array($key, ['handle', 'sku'], true) && str_starts_with($value, "'") && is_numeric(substr($value, 1))) || $value === "'NULL" || preg_match("/^'['=+@\\t\\r-]/", $value) ? substr($value, 1) : $value;
    }

    /** Yield sparse records. An absent key means keep, a null value means clear. */
    public static function records(string $csv): \Generator
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw ValidationException::withMessages([1 => __('statamic-products::csv.limit')]);
        }
        if (str_starts_with($csv, self::BOM)) {
            $csv = substr($csv, 3);
        } elseif (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        if (! mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw ValidationException::withMessages([1 => __('statamic-products::csv.format')]);
        }
        $directive = preg_match('/^sep=([;,\t])(?:\r\n?|\n)/i', $csv, $matches);
        if ($directive) {
            $csv = substr($csv, strlen($matches[0]));
        }
        $first = substr($csv, 0, strcspn($csv, "\r\n"));
        $separator = $matches[1] ?? $first[strcspn($first, ";,\t")] ?? ';';
        $header = str_getcsv($first, $separator, '"', '');
        if (! in_array('handle', $header, true) || array_diff($header, self::HEADER) || count(array_unique($header)) !== count($header)) {
            throw ValidationException::withMessages([1 => __('statamic-products::csv.format')]);
        }

        // Consume a whole quoted cell, including embedded newlines. Refuse unclosed quotes.
        $pattern = '/\G(?:"((?:[^"]++|"")*+)"|([^"'.$separator.'\r\n]*+))(['.$separator.']|\r\n?|\n|\z)/';
        $offset = strlen($first) + (str_starts_with(substr($csv, strlen($first), 2), "\r\n") ? 2 : 1);
        for ($line = 2 + $directive; $offset < strlen($csv); $line++) {
            if ($line > 5001 + $directive) {
                throw ValidationException::withMessages([$line => __('statamic-products::csv.limit')]);
            }
            $cells = [];
            do {
                if (! preg_match($pattern, $csv, $match, 0, $offset) || count($cells) >= count($header)) {
                    throw ValidationException::withMessages([$line => __('statamic-products::csv.format')]);
                }
                $offset += strlen($match[0]);
                $cells[] = str_replace('""', '"', $match[1]).$match[2];
            } while ($match[3] === $separator);
            if ($cells === ['']) {
                continue;
            }
            if (count($cells) !== count($header)) {
                yield $line => [];

                continue;
            }
            $record = [];
            foreach ($header as $i => $key) {
                if ($cells[$i] !== '') {
                    $record[$key] = self::decode($cells[$i], $key);
                }
            }
            yield $line => $record;
        }
    }
}
