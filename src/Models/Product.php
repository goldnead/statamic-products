<?php

namespace Goldnead\StatamicProducts\Models;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Support\OfferHandles;
use Goldnead\StatamicProducts\Support\RefTarget;
use Goldnead\StatamicProducts\Support\SoldHandles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A thing that is sold.
 *
 * Deliberately thin. It knows what it is called, what it costs, whether it is
 * taxed as a digital supply, and what it opens. It does not know how it is
 * presented — that is an offer — and it does not know how it is delivered —
 * that is the website.
 *
 * @property string|null $tax_class
 * @property bool $price_bound
 * @property string|null $gpsr_manufacturer
 * @property string|null $gpsr_address
 * @property string|null $gpsr_email
 * @property bool $gpsr_outside_eu
 * @property string|null $gpsr_eu_responsible
 * @property string|null $gpsr_safety_instructions
 * @property array|null $options
 * @property-read Collection<int, ProductVariant> $variants
 * @property int $id
 * @property string $handle
 * @property string $name
 * @property int|null $stock
 * @property int $stock_held
 * @property string $type
 * @property string|null $ref
 * @property int $amount_cent
 * @property string|null $interval — der Rhythmus im Wortlaut des Anbieters
 *                                 (`1 month`, `12 weeks`). Leer heisst: einmalig, kein Plan.
 * @property int|null $times — Anzahl der Abbuchungen. `null` ist ein Abo,
 *                           eine Zahl eine Ratenzahlung.
 * @property int|null $trial_days
 * @property int|null $trial_amount_cent — `null` heisst „der gewoehnliche
 *                                       Betrag", `0` heisst kostenlos.
 * @property string|null $currency
 * @property bool $digital
 * @property array<array-key, mixed>|null $grants — a JSON column, so it holds
 *                                                whatever was written into it. `grantSlugs()` is the cleaned list.
 * @property bool $active
 * @property int $brand_id
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Product extends Model
{
    use ReservesCatalogueHandle;

    public const TYPE_PHYSICAL = 'physical';

    /** A file handed over. Points at nothing. */
    public const TYPE_DOWNLOAD = 'download';

    /** A course, a members area, a community. Points at a Statamic entry. */
    public const TYPE_ACCESS = 'access';

    /** A live date: workshop, concert, webinar. Points at a `statamic-events` uuid. */
    public const TYPE_EVENT = 'event';

    /** A package of sessions. Points at a `statamic-booking` funnel handle. */
    public const TYPE_SESSIONS = 'sessions';

    /** A programme with a start, an end and a group. Points at a Statamic entry. */
    public const TYPE_COHORT = 'cohort';

    /** A paid podcast or newsletter. Points at a Statamic collection handle. */
    public const TYPE_FEED = 'feed';

    protected $guarded = [];

    /**
     * The kinds a product may be.
     *
     * **Each one is an answer, never an instruction.** Naming a product a
     * `event` says it is a live date; nothing in this addon reserves a seat
     * because of it. Delivery lives on the website and in sibling addons — some
     * of which are not built yet — and the day one of them wants to act on a
     * kind, it reads this field and does so itself.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return [
            self::TYPE_PHYSICAL,
            self::TYPE_DOWNLOAD,
            self::TYPE_ACCESS,
            self::TYPE_EVENT,
            self::TYPE_SESSIONS,
            self::TYPE_COHORT,
            self::TYPE_FEED,
        ];
    }

    /**
     * Kinds that name a thing somewhere else, and therefore need a pointer.
     *
     * Downloads and physical goods stand on their own.
     *
     * @return list<string>
     */
    public static function typesNeedingRef(): array
    {
        return array_values(array_diff(self::types(), [self::TYPE_DOWNLOAD, self::TYPE_PHYSICAL]));
    }

    protected function casts(): array
    {
        return [
            'stock' => 'integer', 'stock_held' => 'integer',
            'amount_cent' => 'integer',
            'times' => 'integer',
            'trial_days' => 'integer',
            'trial_amount_cent' => 'integer',
            'options' => 'array',
            'price_bound' => 'boolean',
            'gpsr_outside_eu' => 'boolean',
            'digital' => 'boolean',
            'grants' => 'array',
            'active' => 'boolean',
            'brand_id' => 'integer',
            'meta' => 'array',
        ];
    }

    private function hasReservedStock(): bool
    {
        return self::whereKey($this->getKey())->lockForUpdate()->value('stock_held') > 0;
    }

    protected static function booted(): void
    {
        static::saving(function (self $product): void {
            if ($product->type === self::TYPE_PHYSICAL) {
                $product->digital = false;
                $product->ref = null;
            }

            if ($product->isDirty(['handle', 'options']) && $product->exists && $product->hasReservedStock()) {
                throw ValidationException::withMessages(['handle' => __('statamic-products::messages.stock_reserved')]);
            }

            if ($product->isDirty('handle') && ProductVariant::where('sku', $product->handle)->exists()) {
                throw ValidationException::withMessages(['handle' => __('statamic-products::messages.sku_taken')]);
            }
        });

        static::deleting(function (self $product): void {
            SoldHandles::forget();
            $product->unsetRelation('variants');
            if ($product->hasReservedStock() || $product->variants()->orderBy('id')->lockForUpdate()->pluck('stock_held')->contains(fn ($held) => $held > 0)) {
                throw ValidationException::withMessages(['handle' => __('statamic-products::messages.stock_reserved')]);
            }
            if ($product->hasSoldVariant()) {
                throw ValidationException::withMessages(['handle' => __('statamic-products::messages.delete_refused_sold')]);
            }
        });

        static::creating(function (self $product): void {
            // Whose product this is. Zero on every single-brand install, and a
            // real outcome in multi-brand mode where nothing said which brand —
            // a console command, a seeder. The Control Panel then shows it to
            // nobody, which is the fail-closed half of the same decision in
            // `statamic-payments`.
            if ($product->getAttribute('brand_id') === null) {
                $product->setAttribute('brand_id', Brands::stampId());
            }
        });

        // The same freeze the controller applies to the form (see
        // `ProductsController::validated()`), held here as well: a sold handle
        // is what accesses and purchases point at, and a save that bypasses the
        // controller (a command, a seeder, a later caller) must not move it.
        static::updating(function (self $product): void {
            if ($product->isDirty('handle') && $product->hasBeenSold()) {
                throw ValidationException::withMessages([
                    'handle' => __('statamic-products::messages.handle_frozen'),
                ]);
            }
        });
    }

    /**
     * Narrow a query to what the current brand may see.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForBrand(Builder $query, ?int $brandId = null): Builder
    {
        // `readerId()`, never `stampId()`. The second answers "whose row is
        // this about to be" and lands on zero where no brand is current;
        // handed to `only()` that reads as "show the rows nobody claimed"
        // rather than "show nothing", which is a listing that looks right
        // everywhere except the one place it is wrong.
        return Brands::only($query, $brandId ?? Brands::readerId());
    }

    /**
     * The shape `statamic-payments` speaks.
     *
     * Everything the catalogue is allowed to know about this product, and
     * nothing else. `handle`, `currency` and `name` are filled in by
     * `Catalogue::find()` itself where they are missing, but they are written
     * out here anyway: this same array is what `contribute()` hands to a
     * product picker, and a picker with no labels is not a picker.
     *
     * @return array<string, mixed>
     */
    public function toCatalogueEntry(): array
    {
        $entry = [
            'handle' => $this->handle,
            'name' => $this->name,
            'amount_cent' => $this->amount_cent,
            'currency' => $this->currency(),
            'digital' => $this->digital,
            // Wem diese Zeile gehoert.
            //
            // Der Katalogeintrag ist die einzige Naht zu `statamic-payments`:
            // das Paket kennt dieses Modell nicht und darf es nicht kennen,
            // weil die Abhaengigkeit nur in eine Richtung geht. Seit dessen
            // 1.24.1 stempelt `FollowUp::brandFor()` eine Folgezahlung mit
            // dieser Angabe, statt die Marke der Vorgaengerzahlung zu erben —
            // ohne den Schluessel greift dort immer das Erbe, und ein Upsell
            // aus einem Funnel mit fremdem Produkt wird unter der falschen
            // Marke verkauft, mit deren Rechnungsserie und Absender.
            //
            // Immer mitgeschickt, auch als `0`, und darin anders als `grants`
            // und `interval` darunter. Die Null ist hier eine Aussage — „diese
            // Zeile gehoert keiner Marke", der Normalfall ohne Mandanten — und
            // drueben fuehrt sie zum Erbe mit einer `info`-Zeile. Ein
            // fehlender Schluessel dagegen saehe genauso aus wie eine aeltere
            // Fassung dieses Addons, und die beiden sind nicht dasselbe.
            'brand_id' => (int) $this->brand_id,
        ];

        // Omitted rather than sent as an empty list. `statamic-payments` reads
        // a missing key as "grants nothing" and an empty array as the same, but
        // the entitlements bridge logs the difference — and a product that was
        // never meant to open anything should not appear in that log every time
        // it is sold.
        $grants = $this->grantSlugs();

        if ($grants !== []) {
            $entry['grants'] = $grants;
        }

        // Der Zahlungsrhythmus, und nur wenn es einen gibt.
        //
        // `Subscriptions::planFor()` steigt aus, sobald `interval` leer ist —
        // ein Produkt ohne Rhythmus verhaelt sich damit wie vorher, und der
        // Schluessel taucht gar nicht erst auf. Das ist dieselbe Regel wie bei
        // `grants` darueber: weglassen statt leer schicken.
        //
        // **Ohne diese Zeilen kann ein Produkt aus der Tabelle keinen Plan
        // tragen.** Genau das war zwischen dem Katalog-Umzug und dem
        // 07.09.2026 der Fall: `statamic-payments` kann Abo, Ratenzahlung und
        // Testphase seit 1.5.0, aber es liest sie aus dem Katalog, und der gab
        // sie nicht weiter. Kein Fehler, kein Log — die Faehigkeit war
        // schlicht nicht erreichbar.
        $interval = is_string($this->interval) ? trim($this->interval) : '';

        if ($interval !== '') {
            $entry['interval'] = $interval;

            // `null` heisst „ohne Ende" und ist damit ein Abo; eine Zahl macht
            // daraus eine Ratenzahlung. Beides wird nur mitgegeben, wenn es
            // gesetzt ist — `planFor()` liest ein fehlendes `times` selbst als
            // `null`, und ein ausgeschriebenes `null` waere dieselbe Aussage
            // mit mehr Zeichen.
            foreach (['times', 'trial_days', 'trial_amount_cent'] as $feld) {
                if ($this->{$feld} !== null) {
                    $entry[$feld] = (int) $this->{$feld};
                }
            }
        }

        if ($interval === '' || $this->type === self::TYPE_PHYSICAL) {
            if (filled($this->tax_class)) {
                $entry['tax_class'] = $this->tax_class;
            }
            if ($this->price_bound) {
                $entry['price_bound'] = true;
            }
        }

        if ($this->type === self::TYPE_PHYSICAL) {
            $entry['type'] = self::TYPE_PHYSICAL;
            $entry['available'] = ! config('statamic-products.manage_stock', true) || $this->stock === null || $this->stock > $this->stock_held;
            foreach (['manufacturer', 'address', 'email', 'eu_responsible', 'safety_instructions'] as $key) {
                $value = $this->getAttribute('gpsr_'.$key);
                if (filled($value)) {
                    $entry['gpsr'][$key] = $value;
                }
            }
        }

        return $entry;
    }

    /**
     * The access slugs this product opens, cleaned.
     *
     * A row read back from the table can hold anything the column allowed —
     * nulls from a half-filled form, an integer somebody typed. Handing those
     * to the entitlements bridge is how a purchase ends with a payment, an
     * invoice and no access, which has already happened twice in this family
     * and made no noise either time.
     *
     * @return list<string>
     */
    public function grantSlugs(): array
    {
        return array_values(array_unique(array_filter(
            (array) ($this->grants ?? []),
            static fn (mixed $slug): bool => is_string($slug) && trim($slug) !== '',
        )));
    }

    public function currency(): string
    {
        // `$this->currency` would be a trap: this method is *called* `currency`,
        // so on a model built in memory rather than read back from the table
        // Eloquent falls through to relation resolution and tries to call this
        // very method as a relation. The same bite as in `statamic-offers`.
        $own = $this->attributes['currency'] ?? null;

        if (is_string($own) && $own !== '') {
            return $own;
        }

        return (string) config('statamic-payments.currency', 'EUR');
    }

    /**
     * Whether this handle is also a line in the config file.
     *
     * Config wins in the catalogue, silently and on purpose — a price in
     * version control must not be overruled by a row. Silent is right for the
     * *answer* and wrong for the *screen*: two truths about one price is
     * exactly the illness that had a checkout charge 330 while the catalogue
     * said 332, and the person who noticed was a customer.
     */
    public function isShadowedByConfig(): bool
    {
        return array_key_exists($this->handle, app(Catalogue::class)->configured());
    }

    /**
     * Whether this handle has ever been **paid** for.
     *
     * A handle is a name in version-less places: it sits on payment rows and
     * invoice lines that have to render years from now, and none of them can be
     * migrated when somebody tidies up a spelling. Renaming after a sale
     * therefore does not break anything loudly — it makes an old invoice show a
     * line whose product cannot be found any more.
     *
     * **Paid, not merely started, and that distinction is the whole method.**
     * `Checkout::start()` writes a `payments` row and its `payment_items`
     * *before* it calls the provider, at status `initiated`. Matching any row
     * meant one abandoned checkout froze the handle and made deletion refuse —
     * for ever, because `prune_unpaid_after_days` ships at `0` and nothing
     * clears those rows. A visitor who opened the checkout and closed the tab
     * could permanently lock a product nobody ever bought.
     *
     * A refund does not unfreeze it: refunds are columns on a paid row, the
     * status stays `paid`, and the invoice still exists.
     *
     * Both tables are asked. `payments.product` is the single-product column
     * from before line items existed, and rows written then are exactly the old
     * ones this guard is for.
     */
    public function hasBeenSold(): bool
    {
        return self::handleWasSold((string) $this->getOriginal('handle', $this->handle)) || $this->hasSoldVariant();
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    private function hasSoldVariant(): bool
    {
        return $this->exists && $this->variants->contains(fn (ProductVariant $variant) => $variant->hasBeenSold());
    }

    public static function handleWasSold(string $handle): bool
    {

        if ($handle === '') {
            return false;
        }

        // A listing asks this of every row. `SoldHandles::prime()` answers the
        // whole page in two queries; unprimed, or for a handle outside the
        // batch, it says nothing and the two queries below run as normal.
        $primed = SoldHandles::get($handle);

        if ($primed !== null) {
            return $primed;
        }

        // Fail *closed*: if the payment tables cannot be read, the safe answer
        // is "assume it was sold" and refuse the rename. The alternative lets a
        // transient database error unlock the one edit that cannot be undone.
        try {
            $offers = OfferHandles::forProducts([$handle]);
            $lookup = [$handle, ...OfferHandles::prefixed($offers)];

            return Payment::query()
                ->whereIn('product', $lookup)
                ->where('status', Payment::STATUS_PAID)
                ->exists()
                || PaymentItem::query()
                    ->where(fn ($query) => $query->whereIn('product', $lookup)
                        ->when($offers, fn ($query) => $query->orWhereIn('offer', array_keys($offers))))
                    ->whereHas('payment', fn ($query) => $query->where('status', Payment::STATUS_PAID))
                    ->exists();
        } catch (Throwable $e) {
            Log::warning('statamic-products: could not check whether a product has been sold; treating it as sold so its handle stays put.', [
                'handle' => $handle,
                'exception' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * What this product's `ref` points at, if anything can say.
     *
     * Three states, not two: found, gone, and nobody-here-can-tell. See
     * {@see RefTarget}.
     */
    public function refTarget(): RefTarget
    {
        return RefTarget::for($this);
    }

    /** The price as a decimal string: always a dot, always two decimals. */
    public function amount(): string
    {
        return number_format($this->amount_cent / 100, 2, '.', '');
    }
}
