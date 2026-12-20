<?php

namespace Goldnead\StatamicProducts\Support;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\InsufficientStock;
use Goldnead\StatamicProducts\Events\StockRunningLow;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class Inventory implements HoldsStock
{
    public function hold(Payment $payment, array $lines): bool
    {
        if (! config('statamic-products.manage_stock', true)) {
            return true;
        }

        $quantities = [];
        foreach ($lines as $line) {
            if ($line['quantity'] < 1 || $line['handle'] === '') {
                return false;
            }
            $handle = $line['handle'];
            $quantities[$handle] = ($quantities[$handle] ?? 0) + $line['quantity'];
        }

        return $quantities !== [] && $this->transition($payment, 'held', $quantities);
    }

    public function release(Payment $payment): void
    {
        $this->transition($payment, 'released');
    }

    public function commit(Payment $payment): bool
    {
        return $this->transition($payment, 'committed');
    }

    /** @param array<string,int> $requested */
    // ponytail: known limits, all need an admin edit or a release in the same instant as a checkout.
    // A SKU renamed or switched from unlimited to limited mid-checkout is read from the old state
    // and not reserved. A release racing a new checkout can deadlock in MySQL: InnoDB rolls back
    // one side whole (no stock lost), the checkout errors, Stripe or the sweep retries.
    // Upgrade path: lock items in key order before the skip decision, insert holds first.
    private function transition(Payment $payment, string $target, array $requested = []): bool
    {
        try {
            return DB::transaction(function () use ($payment, $target, $requested) {
                // A surrounding transaction may already have an older snapshot.
                Payment::query()->lockForUpdate()->findOrFail($payment->id);
                // A unique insert checks for history without locking an empty InnoDB range.
                // Keep the marker only when this transaction actually creates holds.
                $key = ['payment_id' => $payment->id];
                $first = DB::table('product_stock_hold_sets')->insertOrIgnore($key) === 1;
                $holds = $first ? collect() : DB::table('product_stock_holds')->where($key)->lockForUpdate()->get();
                $current = $holds->first()?->status;
                if ($current !== 'held' && ($target === 'released' || ! config('statamic-products.manage_stock', true)
                    || ($target === 'committed' && $current === 'committed'))) {
                    if ($first) {
                        DB::table('product_stock_hold_sets')->where($key)->delete();
                    }

                    return true;
                }
                if ($target === 'committed' && $current === null) {
                    $requested = $this->paymentLines($payment);
                    if (! $requested) {
                        throw new InsufficientStock;
                    }
                }

                $lines = $requested ?: $holds->pluck('quantity', 'handle')->all();
                $items = [];
                foreach ($lines as $handle => $quantity) {
                    $item = $this->item($handle);
                    if ($item?->stock === null && ($target === 'held' || $current !== 'held')) {
                        unset($lines[$handle]);

                        continue;
                    }
                    if (! $item) {
                        throw new InsufficientStock;
                    }
                    $items[$handle] = $item;
                }
                if ($target === 'held' && $current !== null) {
                    return $current === 'held' && $holds->pluck('quantity', 'handle')->all() == $lines;
                }

                if ($first && ! $items) {
                    DB::table('product_stock_hold_sets')->where($key)->delete();
                }

                uasort($items, fn ($a, $b) => [$a instanceof ProductVariant, $a->getKey()] <=> [$b instanceof ProductVariant, $b->getKey()]);
                foreach ($items as $handle => $item) {
                    $this->move($payment, $item, (string) $handle, $lines[$handle], $target, $current);
                }

                return true;
            });
        } catch (InsufficientStock) {
            // Never let payments mark a broken reservation as released.
            if ($target === 'released') {
                throw new InsufficientStock;
            }

            // Roll back the whole basket, including movements and low stock flags.
            return false;
        }
    }

    /** Only reconstruct a basket when no reservation history exists.
     * @return array<string,int>
     */
    private function paymentLines(Payment $payment): array
    {
        $catalogue = app(Catalogue::class);
        $lines = [];
        foreach ($payment->items()->lockForUpdate()->get() as $item) {
            if ($item->isShipping()) {
                continue;
            }
            $entry = $catalogue->find($item->product);
            if ($item->quantity < 1) {
                throw new InsufficientStock;
            }
            $handles = $entry ? $catalogue->physicalHandles($entry) : [$item->product];
            foreach ($handles as $handle) {
                $lines[$handle] = ($lines[$handle] ?? 0) + $item->quantity;
            }
        }

        return $lines;
    }

    private function item(string $handle): Product|ProductVariant|null
    {
        // The config file wins in the catalogue, so a shadowed row is not what was sold.
        if (array_key_exists($handle, (array) config('statamic-payments.products', []))) {
            return null;
        }

        return ProductVariant::where('sku', $handle)->first()
            ?? Product::where('handle', $handle)->first();
    }

    private function move(Payment $payment, Product|ProductVariant $item, string $handle, int $quantity, string $target, ?string $current): void
    {
        $key = ['payment_id' => $payment->id, 'handle' => $handle];
        $change = ['status' => $target, 'updated_at' => now()];
        $query = $item->newQuery()->whereKey($item->getKey())
            ->where($item instanceof Product ? 'handle' : 'sku', $handle);

        if ($current === 'held') {
            $query->where('stock_held', '>=', $quantity);
        } else {
            if ($item instanceof Product && $item->options) {
                throw new InsufficientStock;
            }
            $query->where('active', true)->whereRaw('stock >= stock_held + ?', [$quantity]);
            if ($item instanceof ProductVariant) {
                $query->where('retired', false);
            }
        }

        if ($target === 'held') {
            $type = 'hold';
            $changed = $query->increment('stock_held', $quantity);
        } elseif ($target === 'released') {
            $type = 'release';
            $changed = $query->decrement('stock_held', $quantity);
        } else {
            $type = 'sale';
            $changes = [];
            if ($current === 'held') {
                $query->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>=', $quantity));
                $changes['stock_held'] = DB::raw("stock_held - $quantity");
            }
            $changed = $query->decrement('stock', $quantity, $changes);
        }
        if ($changed !== 1) {
            throw new InsufficientStock;
        }

        // Read our write for the ledger, even if another payment won the row first.
        $item->refresh();
        $before = $item->stock;
        if ($type === 'sale' && $before !== null) {
            $before += $quantity;
            $this->checkThreshold($item);
        }

        if ($current === null) {
            DB::table('product_stock_holds')->insert($key + $change + ['quantity' => $quantity, 'created_at' => now()]);
        } else {
            if (DB::table('product_stock_holds')->where($key)->where('status', $current)->update($change) !== 1) {
                throw new InsufficientStock;
            }
        }
        $this->record($item, $type, $quantity, $before, $payment->id);
    }

    public function restock(string $sku, int $quantity, string $reason): void
    {
        if ($quantity < 1 || trim($reason) === '') {
            throw new InvalidArgumentException;
        }
        DB::transaction(function () use ($sku, $quantity, $reason) {
            // Resolve without locking a missing SKU. Only update the matching owner.
            $item = $this->item($sku) ?? throw new InsufficientStock;
            $query = $item->newQuery()->whereKey($item->getKey())
                ->where($item instanceof Product ? 'handle' : 'sku', $sku);
            $before = null;
            if ((clone $query)->whereNotNull('stock')->increment('stock', $quantity) === 1) {
                $item->refresh();
                $before = $item->stock - $quantity;
                $this->checkThreshold($item);
            } else {
                // Unlimited stock still gets a ledger entry. Reject a renamed or deleted owner.
                $item = $query->whereNull('stock')->lockForUpdate()->first() ?? throw new InsufficientStock;
            }
            $this->record($item, 'restock', $quantity, $before, reason: $reason);
        });
    }

    /** Called inside the CP save transaction while the item is locked. */
    public function manual(Product|ProductVariant $item, ?int $before, string $userId): void
    {
        if ($before !== $item->stock) {
            $delta = $before === null || $item->stock === null ? null : $item->stock - $before;
            $this->record($item, 'manual', $delta, $before, userId: $userId);
        }
        $this->checkThreshold($item);
    }

    private function checkThreshold(Product|ProductVariant $item): void
    {
        if (! $item instanceof ProductVariant) {
            return;
        }
        $low = $item->stock !== null && $item->stock_threshold !== null && $item->stock < $item->stock_threshold;
        if ($low === $item->stock_low) {
            return;
        }
        ProductVariant::whereKey($item->getKey())->update(['stock_low' => $low]);
        if ($low) {
            $event = new StockRunningLow($item->sku, $item->stock, $item->stock_threshold);
            DB::afterCommit(function () use ($event) {
                try {
                    event($event);
                } catch (Throwable $error) {
                    Log::error('StockRunningLow listener failed', ['sku' => $event->sku, 'exception' => $error]);
                }
            });
        }
    }

    private function record(Product|ProductVariant $item, string $type, ?int $quantity, ?int $before, ?int $paymentId = null, ?string $userId = null, ?string $reason = null): void
    {
        DB::table('product_stock_movements')->insert([
            'handle' => $item instanceof Product ? $item->handle : $item->sku,
            'type' => $type, 'quantity' => $quantity, 'payment_id' => $paymentId,
            'stock_before' => $before, 'stock_after' => $item->stock,
            'user_id' => $userId, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
