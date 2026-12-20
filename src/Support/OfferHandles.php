<?php

namespace Goldnead\StatamicProducts\Support;

use Illuminate\Support\Facades\DB;

final class OfferHandles
{
    /** @return array<string, list<string>> Offer handle to matching catalogue handles. */
    public static function forProducts(array $handles): array
    {
        if (! Siblings::installed(Siblings::OFFERS)) {
            return [];
        }

        $matches = [];
        $candidates = DB::table('offers')
            ->whereIn('product', $handles)
            ->orWhereNotNull('products')
            ->select('handle', 'product', 'products');

        foreach ($candidates->cursor() as $offer) {
            $products = json_decode($offer->products ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $found = array_intersect([$offer->product, ...($products ?? [])], $handles);
            if ($found) {
                $matches[$offer->handle] = array_values($found);
            }
        }

        return $matches;
    }

    public static function prefixed(array $offers): array
    {
        $prefix = config('statamic-offers.handle_prefix') ?: 'offer:';

        return array_map(fn ($handle) => $prefix.$handle, array_keys($offers));
    }
}
