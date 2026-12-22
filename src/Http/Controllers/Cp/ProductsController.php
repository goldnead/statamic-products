<?php

namespace Goldnead\StatamicProducts\Http\Controllers\Cp;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Http\Resources\Cp\ListedProduct;
use Goldnead\StatamicProducts\Http\Resources\Cp\ProductsCollection;
use Goldnead\StatamicProducts\Models\Access;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicProducts\Support\ProductContext;
use Goldnead\StatamicProducts\Support\ProductValidation;
use Goldnead\StatamicProducts\Support\RefTarget;
use Goldnead\StatamicProducts\Support\Setup;
use Goldnead\StatamicProducts\Support\SoldHandles;
use Goldnead\StatamicProducts\Support\VariantOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Statamic\Facades\Scope;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Http\Requests\FilteredRequest;
use Statamic\Query\Scopes\Filters\Concerns\QueriesFilters;
use Statamic\Statamic;

/**
 * Products in the Control Panel.
 *
 * The screen this addon exists for. Until now the only place a price could be
 * changed was a config file, which meant a deploy, which meant a developer.
 */
class ProductsController extends CpController
{
    use QueriesFilters;

    public const SCOPE = 'statamic-products-products';

    public function index(FilteredRequest $request)
    {
        $this->authorizeAccess();

        // Before the branch, so the listing's own XHR is guarded too — it hits
        // the same table and would answer 500 behind a page that rendered fine.
        // The payment tables are deliberately not in this list: `SoldHandles`
        // already treats an unreadable payment table as "everything is sold",
        // logs it and keeps the screen, and a catalogue is worth reading on a
        // site that has not migrated payments yet.
        if ($setup = Setup::guard(__('statamic-products::messages.utility_nav'), 'products', 'product_variants', 'product_catalogue_handles')) {
            return $setup;
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return $this->json($request);
        }

        $counts = $this->targetCounts();
        $dangling = $counts['missing'];
        $unknowable = $counts['unknowable'];

        return Inertia::render('statamic-products::Products/Index', [
            'filters' => Scope::filters(self::SCOPE),
            'listingUrl' => cp_route('utilities.products'),
            'csv' => [
                'exportUrl' => cp_route('utilities.products.export'),
                'previewUrl' => cp_route('utilities.products.preview'),
                'applyUrl' => cp_route('utilities.products.apply'),
                't' => __('statamic-products::csv'),
            ],
            'createUrl' => cp_route('utilities.products.create'),
            'sortColumn' => 'name',
            'sortDirection' => 'asc',
            // Scoped like the listing itself. Unscoped, a brand with no
            // products of its own gets the listing's flat "no results" instead
            // of the empty state that explains what a product is and offers to
            // make one — because somebody else's catalogue exists.
            'hasAny' => Product::query()->forBrand()->exists(),
            // **Eine Zahl, die sich nicht abschalten laesst.**
            //
            // Das Abzeichen an der Zeile sagt *welches* Produkt ins Leere
            // zeigt, aber jede Spalte im Control Panel ist ueber den
            // Spaltenwaehler abwaehlbar — die Namensspalte eingeschlossen. Eine
            // Liste, die sich sauber liest, weil jemand eine Spalte ausgeblendet
            // hat, ist genau der stille Fehler, den dieses Feld sichtbar machen
            // soll. Also steht die Zahl darueber, wo keine Einstellung sie
            // wegnimmt.
            'danglingCount' => $dangling,
            // Fertig formuliert, mit Einzahl und Mehrzahl. Der Bildschirm setzt
            // keinen Satz zusammen — das ist dieselbe Regel, nach der jedes
            // andere Label hier schon fertig ankommt, und sie faellt sonst
            // genau bei dem Text um, der eine Zahl enthaelt.
            'danglingBanner' => $dangling > 0
                ? trans_choice('statamic-products::messages.dangling_banner', $dangling, ['count' => $dangling])
                : null,
            // Nicht pruefbar ist keine Entwarnung und kein Fehler: getrennt
            // gezaehlt, damit der Bildschirm „0 kaputt" nicht mehr sagt, wenn
            // in Wahrheit nur niemand nachsehen konnte.
            'unknowableCount' => $unknowable,
            'unknowableBanner' => $unknowable > 0
                ? trans_choice('statamic-products::messages.dangling_unknowable_banner', $unknowable, ['count' => $unknowable])
                : null,
            't' => $this->strings(),
        ]);
    }

    /**
     * The empty form. There is no record yet for a detail page to stand on, so
     * creating is a page of its own, like "Create Entry" in core; everything
     * after the first save happens on the detail page.
     */
    public function create()
    {
        $this->authorizeAccess();

        if ($setup = Setup::guard(__('statamic-products::messages.utility_nav'), 'products', 'product_variants', 'product_catalogue_handles')) {
            return $setup;
        }

        return Inertia::render('statamic-products::Products/Create', [
            'storeUrl' => cp_route('utilities.products.store'),
            'indexUrl' => cp_route('utilities.products'),
            'form' => $this->formContext(),
            't' => $this->strings(),
        ]);
    }

    /**
     * What the form needs besides the record: vocabulary the server owns, so the
     * screen has none of its own to drift from the model's.
     *
     * @return array<string, mixed>
     */
    protected function formContext(): array
    {
        return [
            'currency' => (string) config('statamic-payments.currency', 'EUR'),
            // The handles the config file already claims. Handed to the form so
            // the collision is visible *while typing a handle*, rather than
            // after a purchase went through at the other price.
            'configuredHandles' => array_keys(app(Catalogue::class)->configured()),
            // What a product can be, with the label and the one line that says
            // what its pointer is expected to hold.
            'types' => collect(Product::types())->map(fn (string $type) => [
                'value' => $type,
                'label' => __('statamic-products::messages.type_'.$type),
                'description' => __('statamic-products::messages.type_'.$type.'_description'),
                'ref_label' => __('statamic-products::messages.ref_'.$type),
                'needs_ref' => in_array($type, Product::typesNeedingRef(), true),
            ])->all(),
            // Die Auswahl fuer „Schaltet frei (Zugänge)": die Zugaenge dieser
            // Marke. Gespeichert wird weiter der Slug, Zahlungen und Vergaben
            // merken vom Picker nichts.
            'accesses' => $this->accessOptions(),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function accessOptions(): array
    {
        if (! Schema::hasTable('product_accesses')) {
            return [];
        }

        return Access::query()->forBrand()->orderBy('name')->get(['handle', 'name'])
            ->map(fn (Access $access) => ['value' => $access->handle, 'label' => $access->name])
            ->values()
            ->all();
    }

    /**
     * Die Slugs dieses Produkts, zu denen es keinen Zugang gibt.
     *
     * Bestand, kein Fehler: bis zur Uebernahme fuehrt die Website manche
     * Zugaenge noch selbst. Vergeben werden sie weiter; das Formular sagt nur,
     * dass hier nicht steht, was sie enthalten.
     *
     * @return list<string>
     */
    protected function unresolvedGrants(Product $product): array
    {
        $slugs = $product->grantSlugs();

        if ($slugs === [] || ! Schema::hasTable('product_accesses')) {
            return $slugs;
        }

        $known = Access::query()->whereIn('handle', $slugs)->pluck('handle')->all();

        return array_values(array_diff($slugs, $known));
    }

    /**
     * One product: its form, and what the rest of the family knows about it.
     *
     * The detail page *is* the form, the way a collection entry's is. Below it
     * sit the offers that sell the product and the people who bought it. Either
     * section is present only when the sibling that owns the data is installed
     * and migrated — `null` here is "cannot know", an
     * empty list is "nobody", and the screen shows them differently.
     */
    public function show(Request $request, int $product)
    {
        $this->authorizeAccess();

        // Scoped, not implicitly bound: `{product}` is an id anyone can type,
        // and in multi-brand mode another brand's product is not this brand's
        // to see — least of all its buyers' e-mail addresses. Same rule as
        // the listing, a 404 rather than a 403 so that the id gives nothing
        // away.
        $product = Product::query()->forBrand()->findOrFail($product);

        SoldHandles::prime([$product->handle, ...$product->variants->pluck('sku')->all()]);

        // The row as the listing serves it: the form's values, plus the two
        // warnings that belong on top of it (pointer gone, config wins).
        $row = (new ListedProduct($product))->toArray($request);

        // The saved axes define the row order, including combinations added later.
        $positions = [];
        foreach ($product->options ?? [] as $axis) {
            $positions[$axis['name']] = array_flip($axis['values']);
        }

        return Inertia::render('statamic-products::Products/Show', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'retired_variants' => $product->variants->where('retired', true)->values()->map(fn (ProductVariant $variant) => [
                    ...$variant->only(['id', 'sku']),
                    'label' => $variant->label($product),
                ])->all(),
                'values' => $row['edit_values'] + [
                    'stock' => $product->stock,
                    'variant_version' => $this->variantVersion($product),
                    'options' => array_map(fn ($axis) => $axis + [
                        'original_name' => $axis['name'], 'originals' => $axis['values'],
                    ], $product->options ?? []),
                    'variants' => $product->variants->where('retired', false)->values()->map(fn (ProductVariant $variant) => [
                        ...$variant->only(['id', 'sku', 'amount_cent', 'stock', 'stock_threshold', 'active']),
                        'label' => $variant->label($product),
                        'options' => $variant->options,
                        'sold' => $variant->hasBeenSold(),
                    ])->sortBy(function ($row) use ($positions) {
                        $rank = [];
                        foreach ($positions as $axis => $values) {
                            $rank[] = $values[$row['options'][$axis]];
                        }

                        return $rank;
                    })->values()->all(),
                ],
                'ref_missing' => $row['ref_missing'],
                'shadowed' => $row['shadowed'],
                'sold' => $product->hasBeenSold(),
                'unresolved_grants' => $this->unresolvedGrants($product),
            ],
            'form' => $this->formContext(),
            'updateUrl' => cp_route('utilities.products.update', $product->id),
            'deleteUrl' => cp_route('utilities.products.destroy', $product->id),
            'offers' => ProductContext::offers($product),
            'buyers' => ProductContext::buyers($product),
            'buyersLimit' => ProductContext::BUYERS_LIMIT,
            'indexUrl' => cp_route('utilities.products'),
            't' => $this->strings(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAccess();

        $product = $this->saveProduct($request, new Product);

        // To the new product's own page, not back: "back" is the empty create
        // form, and the next thing anyone does is look at what they made.
        return redirect(cp_route('utilities.products.show', $product->id))
            ->with('message', __('statamic-products::messages.saved', ['name' => $product->name]));
    }

    public function update(Request $request, int $product)
    {
        $this->authorizeAccess();

        // Scoped like `show()`: the id is typed by anyone, and another
        // brand's product is a 404, not an edit.
        $product = Product::query()->forBrand()->findOrFail($product);

        $this->saveProduct($request, $product);

        return back()->with('message', __('statamic-products::messages.saved', ['name' => $product->name]));
    }

    private function variantVersion(Product $product): string
    {
        return hash('sha256', json_encode([
            ['options' => array_column($product->options ?? [], 'values', 'name')] + $product->getAttributes(),
            $product->variants->sortBy('id')->values()->map(function (ProductVariant $variant) use ($product) {
                $variant->setRelation('product', $product);

                return ['options' => $variant->options] + $variant->getAttributes();
            }),
        ], JSON_THROW_ON_ERROR));
    }

    private function saveProduct(Request $request, Product $product): Product
    {
        SoldHandles::forget();
        if ($product->exists) {
            SoldHandles::prime([$product->handle, ...$product->variants->pluck('sku')->all()]);
        }
        try {
            $data = $this->validated($request, $product->exists ? $product : null);
        } finally {
            SoldHandles::forget();
        }
        $input = app(ProductValidation::class)->variants($request);

        $id = $product->getKey();

        return DB::transaction(function () use ($id, $data, $input) {
            $product = new Product;
            if ($id !== null) {
                $product = Product::query()->forBrand()->lockForUpdate()->findOrFail($id);
                $product->setRelation('variants', $product->variants()->lockForUpdate()->get());
                if (($product->variants->isNotEmpty() || isset($input['variant_version']))
                    && $this->variantVersion($product) !== ($input['variant_version'] ?? null)) {
                    throw ValidationException::withMessages(['variants' => __('statamic-products::messages.stale_form')]);
                }
            }

            $inventory = app(Inventory::class);
            $userId = (string) auth()->id();
            $before = $product->stock;
            $product->fill($data);
            app(ProductValidation::class)->checkReservedStock($product, 'stock');
            $product->save();
            $inventory->manual($product, $before, $userId);
            foreach ($input['variants'] ?? [] as $i => $attributes) {
                $variant = $product->variants->where('retired', false)->find($attributes['id']);
                abort_unless($variant instanceof ProductVariant, 404);
                unset($attributes['id']);
                if ($variant->sku !== $attributes['sku'] && ProductVariant::where('sku', $attributes['sku'])->exists()) {
                    throw ValidationException::withMessages(["variants.$i.sku" => __('statamic-products::messages.sku_taken')]);
                }
                $before = $variant->stock;
                $variant->fill($attributes);
                app(ProductValidation::class)->checkReservedStock($variant, "variants.$i.stock");
                $variant->save();
                $inventory->manual($variant, $before, $userId);
            }

            if (isset($input['options']) && $input['options'] !== ($product->options ?? [])) {
                VariantOptions::sync($product, $input['options']);
            }

            return $product;
        }, 3);
    }

    public function destroy(Request $request, int $product)
    {
        $this->authorizeAccess();

        $product = Product::query()->forBrand()->findOrFail($product);

        // **Sold products are never deleted, only retired.** The handle is on
        // payment rows and invoice lines that still have to render; deleting
        // the row behind it is how an old invoice starts showing a blank line.
        // Refused rather than silently turned into a deactivation, because a
        // delete button that quietly does something else is worse than one that
        // says no.
        if ($product->hasBeenSold()) {
            throw ValidationException::withMessages([
                'handle' => __('statamic-products::messages.delete_refused_sold'),
            ]);
        }

        DB::transaction(function () use ($product) {
            $locked = Product::query()->forBrand()->lockForUpdate()->findOrFail($product->id);
            $locked->variants()->lockForUpdate()->get();
            $locked->delete();
        });

        // Not back: back is the detail page of a row that no longer exists.
        return redirect(cp_route('utilities.products'))
            ->with('message', __('statamic-products::messages.deleted'));
    }

    protected function validated(Request $request, ?Product $product = null): array
    {
        return app(ProductValidation::class)->validated($request, $product);
    }

    /**
     * Wie viele Produkte dieser Marke auf etwas zeigen, das es nicht gibt.
     *
     * Ueber den ganzen Katalog, nicht ueber die aktuelle Seite: „auf Seite drei
     * sind zwei kaputt" ist keine Auskunft, die jemand beim Oeffnen bekommt.
     *
     * Der Preis dafuer ist ein Durchlauf beim Aufbau des Bildschirms — bei
     * Terminen eine Abfrage fuer alle zusammen ({@see RefTarget::prime()}), bei
     * Eintraegen und Collections Zugriffe auf den Stache, der ohnehin im
     * Speicher liegt. Ein Produktkatalog hat Dutzende Zeilen, keine Millionen;
     * waechst er, gehoert die Zahl in einen Cache und nicht weg.
     */
    protected function targetCounts(): array
    {
        $products = Product::query()->forBrand()->get();

        RefTarget::prime($products);

        $states = $products->map(fn (Product $product) => $product->refTarget()->state);

        return [
            'missing' => $states->filter(fn (string $state) => $state === RefTarget::MISSING)->count(),
            'unknowable' => $states->filter(fn (string $state) => $state === RefTarget::UNKNOWABLE)->count(),
        ];
    }

    protected function json(FilteredRequest $request)
    {
        $query = Product::query()->forBrand();

        if ($search = trim((string) $request->get('search', ''))) {
            $this->applySearch($query, $search);
        }

        $badges = $this->queryFilters($query, $request->filters, ['scope' => self::SCOPE]);

        [$column, $direction] = $this->order($request);
        $query->orderBy($column, $direction);

        $page = $query->paginate(Statamic::cpPerPage($request->get('perPage')));

        // Two queries for the page instead of two per row. Every row asks
        // whether its handle has taken money — the answer decides whether the
        // handle field is locked — and twenty-five rows asking separately is
        // fifty queries for a question that is one `whereIn`. Primed here and
        // not inside the resource, so it is certainly done before the first row
        // is built rather than probably.
        $rows = $page->getCollection();
        $rows->load('variants');
        SoldHandles::prime([...$rows->pluck('handle')->all(), ...$rows->pluck('variants')->flatten()->pluck('sku')->all()]);

        // Dieselbe Rechnung fuer die Zeiger: sonst kostet jede Zeile eine
        // `Schema::hasTable()` plus eine eigene Abfrage.
        RefTarget::prime($page->getCollection());

        return (new ProductsCollection($page))
            ->columnPreferenceKey('statamic-products.products.columns')
            ->additional(['meta' => ['activeFilterBadges' => $badges]]);
    }

    protected function authorizeAccess(): void
    {
        // Through the Gate, where `Utility::register` puts the permission and
        // where the route's `can:` middleware looks.
        abort_unless(Gate::allows('access products utility'), 403);
    }

    /**
     * @param  Builder<Product>  $query
     */
    protected function applySearch(Builder $query, string $term): void
    {
        // `%` and `_` are LIKE wildcards; the ESCAPE clause is spelled out
        // because SQLite, unlike MySQL and Postgres, has no default one.
        $escaped = addcslashes($term, '%_\\');

        $query->where(function (Builder $q) use ($escaped) {
            foreach (['name', 'handle', 'ref'] as $column) {
                $q->orWhereRaw($column." LIKE ? ESCAPE '\\'", ['%'.$escaped.'%']);
            }
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function order(FilteredRequest $request): array
    {
        // A positive list: `sort` comes from the query string and would
        // otherwise order by any column in the table.
        $sortable = [
            'name' => 'name',
            'handle' => 'handle',
            'type' => 'type',
            'amount' => 'amount_cent',
            'digital' => 'digital',
            'active' => 'active',
        ];

        $requested = (string) $request->get('sort', 'name');
        $direction = strtolower((string) $request->get('order', 'asc')) === 'desc' ? 'desc' : 'asc';

        return [$sortable[$requested] ?? 'name', $direction];
    }

    /**
     * @return array<string, string>
     */
    protected function strings(): array
    {
        return [
            'title' => __('statamic-products::messages.utility_title'),
            'utilities' => __('Utilities'),
            'empty_heading' => __('statamic-products::messages.empty_heading'),
            'empty_title' => __('statamic-products::messages.empty_title'),
            'empty_description' => __('statamic-products::messages.empty_description'),
            'new' => __('statamic-products::messages.new_product'),
            'create_title' => __('statamic-products::messages.create_product'),
            'edit' => __('statamic-products::messages.edit_product'),
            'section_basics' => __('statamic-products::messages.section_basics'),
            'section_price' => __('statamic-products::messages.section_price'),
            'section_supply' => __('statamic-products::messages.section_supply'),
            'section_visibility' => __('statamic-products::messages.section_visibility'),
            'field_active_help' => __('statamic-products::messages.field_active_help'),
            'delete_title' => __('statamic-products::messages.delete_title'),
            'delete_body' => __('statamic-products::messages.delete_body', ['name' => ':name']),
            'delete_refused_sold' => __('statamic-products::messages.delete_refused_sold'),
            'field_name' => __('statamic-products::messages.field_name'),
            'field_name_help' => __('statamic-products::messages.field_name_help'),
            'field_handle' => __('statamic-products::messages.field_handle'),
            'field_handle_help' => __('statamic-products::messages.field_handle_help'),
            'handle_frozen' => __('statamic-products::messages.handle_frozen'),
            'field_amount' => __('statamic-products::messages.field_amount'),
            'field_amount_help' => __('statamic-products::messages.field_amount_help'),
            'field_plan' => __('statamic-products::messages.field_plan'),
            'field_plan_help' => __('statamic-products::messages.field_plan_help'),
            'field_interval' => __('statamic-products::messages.field_interval'),
            'field_interval_placeholder' => __('statamic-products::messages.field_interval_placeholder'),
            'field_times' => __('statamic-products::messages.field_times'),
            'field_times_placeholder' => __('statamic-products::messages.field_times_placeholder'),
            'field_trial_days' => __('statamic-products::messages.field_trial_days'),
            'field_trial_amount' => __('statamic-products::messages.field_trial_amount'),
            'field_currency' => __('statamic-products::messages.field_currency'),
            'field_currency_help' => __('statamic-products::messages.field_currency_help'),
            'tax_class' => __('statamic-products::messages.tax_class'),
            'price_bound' => __('statamic-products::messages.price_bound'),
            'gpsr_manufacturer' => __('statamic-products::messages.gpsr_manufacturer'),
            'gpsr_address' => __('statamic-products::messages.gpsr_address'),
            'gpsr_email' => __('statamic-products::messages.gpsr_email'),
            'gpsr_outside_eu' => __('statamic-products::messages.gpsr_outside_eu'),
            'gpsr_eu_responsible' => __('statamic-products::messages.gpsr_eu_responsible'),
            'gpsr_safety_instructions' => __('statamic-products::messages.gpsr_safety_instructions'),
            'option_name' => __('statamic-products::messages.option_name'),
            'option_values' => __('statamic-products::messages.option_values'),
            'add_value' => __('statamic-products::messages.add_value'),
            'remove_value' => __('statamic-products::messages.remove_value'),
            'add_option' => __('statamic-products::messages.add_option'),
            'remove_option' => __('statamic-products::messages.remove_option'),
            'option_help' => __('statamic-products::messages.option_help'),
            'sku' => __('statamic-products::messages.sku'),
            'stock_threshold' => __('statamic-products::messages.stock_threshold'),
            'stock' => __('statamic-products::messages.stock'),
            'variant_price' => __('statamic-products::messages.variant_price'),
            'combination' => __('statamic-products::messages.combination'),
            'variant_retired' => __('statamic-products::messages.variant_retired'),
            'variant_help' => __('statamic-products::messages.variant_help'),
            'variant_active' => __('statamic-products::messages.variant_active'),
            'field_digital' => __('statamic-products::messages.field_digital'),
            'field_digital_help' => __('statamic-products::messages.field_digital_help'),
            'digital_yes' => __('statamic-products::messages.digital_yes'),
            'digital_no' => __('statamic-products::messages.digital_no'),
            'field_grants' => __('statamic-products::messages.field_grants'),
            'field_grants_help' => __('statamic-products::messages.field_grants_help'),
            'field_grants_placeholder' => __('statamic-products::messages.field_grants_placeholder'),
            'grants_unresolved' => __('statamic-products::messages.grants_unresolved'),
            'field_type' => __('statamic-products::messages.field_type'),
            'field_type_help' => __('statamic-products::messages.field_type_help'),
            'field_ref_help' => __('statamic-products::messages.field_ref_help'),
            'ref_missing_badge' => __('statamic-products::messages.ref_missing_badge'),
            'ref_missing_warning' => __('statamic-products::messages.ref_missing_warning'),
            'field_active' => __('statamic-products::messages.field_active'),
            'shadowed_badge' => __('statamic-products::messages.shadowed_badge'),
            'shadowed_warning' => __('statamic-products::messages.shadowed_warning'),
            'sold_note' => __('statamic-products::messages.sold_note'),
            'yes' => __('statamic-products::messages.yes'),
            'no' => __('statamic-products::messages.no'),
            'save' => __('Save'),
            'cancel' => __('Cancel'),
            'edit_action' => __('Edit'),
            'delete_action' => __('Delete'),
            'show_action' => __('statamic-products::messages.show_action'),
            'back_to_list' => __('statamic-products::messages.back_to_list'),
            'facts_heading' => __('statamic-products::messages.facts_heading'),
            'section_offers' => __('statamic-products::messages.section_offers'),
            'section_offers_hint' => __('statamic-products::messages.section_offers_hint'),
            'offers_empty' => __('statamic-products::messages.offers_empty'),
            'section_buyers' => __('statamic-products::messages.section_buyers'),
            'section_buyers_hint' => __('statamic-products::messages.section_buyers_hint'),
            'buyers_empty' => __('statamic-products::messages.buyers_empty'),
            'col_offer' => __('statamic-products::messages.col_offer'),
            'col_slot' => __('statamic-products::messages.col_slot'),
            'col_price' => __('statamic-products::messages.col_price'),
            'col_active' => __('statamic-products::messages.column_active'),
            'col_buyer' => __('statamic-products::messages.col_buyer'),
            'col_paid_at' => __('statamic-products::messages.col_paid_at'),
            'col_amount' => __('statamic-products::messages.col_amount'),
            'list_price_badge' => __('statamic-products::messages.list_price_badge'),
            'bundle_badge' => __('statamic-products::messages.bundle_badge'),
            'refunded_badge' => __('statamic-products::messages.refunded_badge'),
            'kind_bump' => __('statamic-products::messages.kind_bump'),
            'kind_upsell' => __('statamic-products::messages.kind_upsell'),
            'open_offer' => __('statamic-products::messages.open_offer'),
            'open_payment' => __('statamic-products::messages.open_payment'),
            'no_email' => __('statamic-products::messages.no_email'),
            'grants_none' => __('statamic-products::messages.grants_none'),
        ];
    }
}
