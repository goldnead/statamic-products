<?php

namespace Goldnead\StatamicProducts\Support;

use Goldnead\StatamicProducts\Models\Access;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductValidation
{
    /**
     * Ob einer der Slugs ein Zugang mit eigenem Datensatz ist.
     *
     * @param  mixed  $grants
     */
    protected function grantsAnAccess($grants): bool
    {
        $slugs = array_values(array_filter((array) $grants, fn ($slug) => is_string($slug) && $slug !== ''));

        return $slugs !== []
            && Schema::hasTable('product_accesses')
            && Access::query()->whereIn('handle', $slugs)->exists();
    }

    public function checkReservedStock(Product|ProductVariant $item, string $field): void
    {
        if ($item->stock !== null && $item->stock < $item->stock_held) {
            throw ValidationException::withMessages([$field => __('statamic-products::messages.stock_reserved')]);
        }
    }

    public function variants(Request $request): array
    {
        return $request->validate([
            'options' => ['array', 'list', 'max:10'],
            'variant_version' => ['string'],
            'variants' => ['array', 'list', 'max:500'],
            'variants.*.id' => ['required', 'integer', 'distinct'],
            'variants.*.sku' => ['required', 'string', 'distinct', 'max:191', 'regex:/^(?=.*[a-z])[a-z0-9][a-z0-9_-]*$/'],
            'variants.*.amount_cent' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.stock_threshold' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.active' => ['boolean'],
        ], ['variants.*.sku.regex' => __('statamic-products::messages.sku_letter')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function validated(Request $request, ?Product $product = null): array
    {
        // Null unless money has already moved under this name, in which case
        // it is the one value the field may still hold. See
        // `Product::hasBeenSold()` for why a handle stops being editable.
        $frozenHandle = $product !== null && $request->input('handle') !== $product->handle && $product->hasBeenSold() ? $product->handle : null;

        if ($request->input('type') === Product::TYPE_PHYSICAL) {
            $request->mergeIfMissing(['gpsr_outside_eu' => $product->gpsr_outside_eu ?? false]);
        }

        // A PATCH may leave the existing payment plan untouched.
        $excludePricing = Rule::excludeIf(
            $request->input('type') !== Product::TYPE_PHYSICAL
            && filled($request->input('interval', $product?->interval))
        );

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            // Required with no fallback, like `digital` below: a kind decides
            // what the `ref` beside it even means, so guessing one would give
            // the pointer a meaning nobody chose.
            'type' => ['required', Rule::in(Product::types())],
            // **Required for the kinds that name something else, refused for a
            // download.** A download's thing *is* the product, so a pointer on
            // one is a leftover from a changed mind — kept, it would resolve
            // against the wrong sibling and show a name from another product's
            // world. It is nulled below rather than rejected, because changing
            // a kind is a normal edit and should not need the field cleared by
            // hand first.
            //
            // Ausser ein freigeschalteter Zugang fuehrt die Inhalte: dann steht
            // dort, worauf der Kauf zeigt, und ein zweiter Verweis hier waere
            // eine zweite Wahrheit.
            'ref' => [
                Rule::requiredIf(fn () => in_array($request->input('type'), Product::typesNeedingRef(), true)
                    && ! $this->grantsAnAccess($request->input('grants', $product?->grantSlugs() ?? []))),
                'nullable', 'string', 'max:191',
            ],
            'handle' => [
                'required', 'string', 'max:191', 'regex:/^[a-z0-9][a-z0-9_-]*$/',
                Rule::unique('products', 'handle')->ignore($product?->getKey()),
                ...($frozenHandle !== null ? [Rule::in([$frozenHandle])] : []),
            ],
            // `min:0`, not `min:1`. Zero is a real price — the lead magnet, the
            // sample chapter — and the catalogue has allowed it since refusing
            // free things pushed every free thing outside the addon.
            //
            // `integer` and not `numeric`: nobody may post "49,00" and have it
            // read as 49 cents.
            'amount_cent' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],

            // Der Zahlungsrhythmus. Leer heisst einmalig — der Normalfall,
            // und deshalb `nullable` statt eines Standardwerts: ein Default
            // machte aus jedem Produkt ein Abo.
            //
            // Freitext im Wortlaut des Anbieters (`1 month`, `12 weeks`),
            // keine Aufzaehlung. `Subscriptions::afterOneInterval()` reicht
            // ihn an Carbon weiter und faellt bei Unlesbarem auf einen Monat
            // zurueck; eine engere Regel hier beschnitte, was das
            // Zahlungs-Addon kann.
            'interval' => ['nullable', 'string', 'max:32'],

            // Ohne Anzahl ist es ein Abo, mit Anzahl eine Ratenzahlung.
            // `min:1`, weil null Abbuchungen ein Tippfehler sind und keine
            // Anweisung — `planFor()` faengt das ohnehin ab, aber ein
            // Formular soll es sagen, statt es stillschweigend zu schlucken.
            'times' => ['nullable', 'integer', 'min:1', 'max:60'],

            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],

            // `0` ist erlaubt und heisst kostenlos; leer heisst „der
            // gewoehnliche Betrag".
            'trial_amount_cent' => ['nullable', 'integer', 'min:0'],
            // **Required with no default, and that is the point of the field.**
            // It decides the place of supply and with it the mandatory tax
            // notice (§ 3a UStG). Any default is wrong for half a catalogue,
            // and a wrong default here surfaces as a tax line nobody checked.
            // `false` counts as present for `required`, so both answers pass
            // and only silence fails.
            'tax_class' => [$excludePricing, 'nullable', 'string', 'max:191'],
            'price_bound' => [$excludePricing, 'boolean'],
            'gpsr_manufacturer' => ['exclude_unless:type,physical', 'required', 'string', 'max:255'],
            'gpsr_address' => ['exclude_unless:type,physical', 'required', 'string', 'max:2000'],
            'gpsr_email' => ['exclude_unless:type,physical', 'required', 'email', 'max:255'],
            'stock' => ['exclude_unless:type,physical', 'nullable', 'integer', 'min:0', 'max:2147483647'],
            'gpsr_outside_eu' => ['exclude_unless:type,physical', 'boolean'],
            'gpsr_eu_responsible' => ['exclude_unless:type,physical', 'required_if:gpsr_outside_eu,true,1', 'nullable', 'string', 'max:2000'],
            'gpsr_safety_instructions' => ['exclude_unless:type,physical', 'nullable', 'string', 'max:10000'],
            'digital' => ['exclude_if:type,physical', 'required', 'boolean'],
            'grants' => ['nullable', 'array'],
            // `nullable`, because core's `ConvertEmptyStringsToNull` middleware
            // has already turned the blank rows of a half-filled repeater into
            // nulls by the time this runs. Without it an empty row is a 422 on
            // a form the person filled in correctly. They are dropped below.
            'grants.*' => ['nullable', 'string', 'max:191'],
            'active' => ['boolean'],
        ], [
            'handle.in' => __('statamic-products::messages.handle_frozen'),
        ]);

        // A download points at nothing. See the rule above.
        if (($data['type'] ?? null) === Product::TYPE_DOWNLOAD) {
            $data['ref'] = null;
        }

        $data['ref'] = ($data['ref'] ?? null) === '' ? null : ($data['ref'] ?? null);

        // Der Rhythmus ist der Schalter fuer die drei Felder daneben.
        //
        // Leer heisst leer: ein Formular schickt ein ungefuelltes Feld als
        // leeren String, und `planFor()` liest den zwar auch als „kein Plan",
        // aber dann staende in der Spalte etwas, das keiner gemeint hat.
        //
        // Und ohne Rhythmus werden Anzahl, Testtage und Testbetrag mit
        // geleert. Sonst bleibt an einem einmalig verkauften Produkt ein
        // `times = 3` haengen, das niemand sieht und das beim naechsten
        // Setzen eines Intervalls ploetzlich wirkt.
        //
        // **Nur wenn der Schluessel gesendet wurde.** Ein PATCH, der `interval`
        // nicht kennt, hat damit nichts gesagt; ihn als „leer" zu lesen leerte
        // Rhythmus, Anzahl, Testtage und Testbetrag und antwortete 200. Ein
        // ausdruecklich gesendetes leeres `interval` leert weiter.
        if ($request->has('interval')) {
            $intervall = trim((string) ($data['interval'] ?? ''));
            $data['interval'] = $intervall === '' ? null : $intervall;

            if ($data['interval'] === null) {
                $data['times'] = null;
                $data['trial_days'] = null;
                $data['trial_amount_cent'] = null;
            }
        } else {
            unset($data['interval']);
        }

        // **Only what was actually sent.** `$request->boolean()` answers false
        // for a key that is absent, so a PATCH that simply left `active` out
        // used to store `false`, drop the product out of the catalogue and
        // answer 200. The addon's own form sends every field, so the form never
        // saw it; anything else patching a price did.
        //
        // Physical goods always have a known supply type.
        if ($data['type'] === Product::TYPE_PHYSICAL && ! $request->boolean('gpsr_outside_eu')) {
            $data['gpsr_eu_responsible'] = null;
        }
        $data['digital'] = $data['type'] !== Product::TYPE_PHYSICAL && $request->boolean('digital');
        if ($request->has('currency')) {
            $data['currency'] = ($data['currency'] ?? null) ? strtoupper($data['currency']) : null;
        } else {
            unset($data['currency']);
        }

        if ($request->has('active')) {
            $data['active'] = $request->boolean('active');
        } else {
            unset($data['active']);
        }

        // Same rule as `active`: a key nobody sent is not a key somebody
        // emptied. Sending `grants: []` *is* a statement and still clears them.
        if ($request->has('grants')) {
            // Duplicates would grant the same access twice and log it twice;
            // blanks come from a half-filled repeater and reach the entitlements
            // bridge as a slug that opens nothing.
            $data['grants'] = array_values(array_unique(array_filter(
                (array) ($data['grants'] ?? []),
                static fn (mixed $slug): bool => is_string($slug) && trim($slug) !== '',
            )));

            // Empty means "opens nothing", and that belongs in the column as
            // `null` rather than `[]`. An empty array is a statement; `null` is
            // the absence of one, and the column is nullable because that is the
            // normal case.
            if ($data['grants'] === []) {
                $data['grants'] = null;
            }
        } else {
            unset($data['grants']);
        }

        return $data;
    }
}
