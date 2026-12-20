<?php

namespace Goldnead\StatamicProducts\Scopes;

use Goldnead\StatamicProducts\Http\Controllers\Cp\ProductsController;
use Illuminate\Database\Eloquent\Builder;
use Statamic\Query\Scopes\Filter;

final class LowStock extends Filter
{
    protected static $handle = 'products_low_stock';

    public static function title()
    {
        return __('statamic-products::messages.low_stock');
    }

    public function visibleTo($key)
    {
        return $key === ProductsController::SCOPE;
    }

    protected function fieldItems()
    {
        return ['value' => ['type' => 'toggle', 'display' => self::title()]];
    }

    public function badge($values)
    {
        return ! empty($values['value']) ? self::title() : null;
    }

    /** @param mixed $query */
    public function apply($query, $values)
    {
        if ($query instanceof Builder && ! empty($values['value'])) {
            $query->whereHas('variants', fn ($variants) => $variants->where('retired', false)
                ->whereColumn('stock', '<', 'stock_threshold'));
        }
    }
}
