<?php

namespace Goldnead\StatamicProducts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class StockRunningLow implements ShouldDispatchAfterCommit
{
    public function __construct(public string $sku, public int $stock, public int $threshold) {}
}
