# Statamic Products

The thing that is sold, with a name, a list price, and the access it grants.

`statamic-payments` knows what something costs. `statamic-offers` knows how it is presented.
`statamic-entitlements` knows that somebody has access to it. Between them sat a hole: the thing
itself existed nowhere, so every site invented it again — and on one of them it got invented twice,
as `member_packages` and `access_packages`, and the two drifted.

This addon is that missing middle and nothing more. **It keeps, it does not deliver.** It keeps what
a purchase opens (which courses, files, dates, session credits and whether the members area opens)
as an access record; what a course *shows*, which file is streamed and which credit is written stays
with the sibling addons and the website, which read it from here.

## Installation

```bash
composer require goldnead/statamic-products
php artisan migrate
```

Products then live under **Utilities → Products**.

Each product also has a screen of its own — **Offers and buyers** in a row's actions — that
shows the way back from the product: every offer that sells it, as lead product or in a
bundle, and the last fifty people who paid for it, including as an order bump or a
follow-up. The offers section is there only with `statamic-offers` installed; the buyers
section only once the payments tables exist. A missing sibling means no section, not an
empty one.

## CSV

In **Utilities → Products**, use **Export CSV** to download the current brand's catalogue.
Numeric handles and SKUs (including scientific notation) are prefixed with an apostrophe
for Excel. Import removes this prefix. Save the edited file as CSV,
choose **Import CSV**, review the old and new values, then **Apply**. Counts include both
products and variants. A preview belongs to the current user and brand for 30 minutes.
Apply reads the cached file once, checks its hash and validates it again under database locks.
Any error cancels the entire import. Allow cache space for the base64-encoded file and the stock snapshot (up to 4 MB per preview).

The same workflow is available from the application directory.

```bash
php8.3 artisan products:export products.csv
php8.3 artisan products:import products.csv --dry-run
php8.3 artisan products:import products.csv
```

In multi-brand mode add `--brand=handle` or `--brand=123` to each command.
Single-brand mode uses brand ID 0. Imports accept up to 5,000 data records and 2 MB.
Exports use UTF-8 with BOM, semicolons and decimal commas. Imports also accept Windows-1252,
tabs, comma delimiters and decimal points. An optional first line starting with `sep=`
sets the delimiter to a semicolon, comma or tab. Quote decimal commas in comma-delimited files.
Use 0 or 1 for booleans. Prices have at most two decimal places and no grouping separators.

```csv
handle;name;type;price;currency;digital;tax_class;price_bound;active;option1_name;option1_value;option2_name;option2_value;option3_name;option3_value;sku;variant_price;variant_active;stock;stock_exported;stock_threshold;gpsr_manufacturer;gpsr_address;gpsr_email;gpsr_outside_eu;gpsr_eu_responsible;gpsr_safety_instructions
```

- Use one row per current variant, or one row without a SKU for a simple product.
  Repeat matching product fields on variant rows. Retired variants remain archived.
  Products match by `handle`, variants by `sku`. New identifiers create records.
  Omitted records, columns and empty cells keep existing values. Nothing is deleted.
- To clear a nullable field enter `NULL`. For example, `stock=NULL` means unlimited stock
  and `variant_price=NULL` restores the product price. Use `'NULL` for the text NULL.
  Formula prefixes are escaped with an apostrophe on export and restored on import.
- Enter all combinations for new axes. For existing variants keep axis names and order.
  Adding values requires the complete resulting grid including any existing rows.
  Sold or reserved variants retain their combination. Only variants have a stock threshold.
- Keep `stock_exported` untouched. If stock still equals this snapshot, a later sale is preserved.
  Unlimited stock is exported as `NULL` in this column. Changing stock against an outdated
  snapshot fails. The control panel also checks stock against the preview, even without
  this column. Stock can never fall below held units.
- A complete, unchanged export can be imported again. The export warns about subscriptions,
  instalments and types requiring a reference. For these products only `name`, `price` and
  `active` may change, subject to the product form rules. Products with more than three
  axes show only the first three and must stay unchanged. New physical products require
  GPSR details just like the product form.
- Handles and SKUs in `statamic-payments.products` take precedence at checkout.
  Matching records can stay in the file unchanged. Creating or editing them fails.

A partial price update can be as small as this.

```csv
handle;price
shirt;19,90
```

## Usage

Create products under **Utilities → Products**. From there they behave like any other entry in the
payment catalogue, so nothing else has to learn about this addon:

```php
use Goldnead\StatamicPayments\Support\Checkout;

// Sell one. The handle is all `statamic-payments` needs; the amount comes from
// the server and never from the request.
$checkout = app(Checkout::class)->start('stimmwerkstatt');

abort_if($checkout === null, 404);          // no such product, or it is inactive

return redirect()->away($checkout->checkoutUrl);
```

```php
// Ask what something costs, without starting anything.
$product = app(\Goldnead\StatamicPayments\Support\Catalogue::class)->find('stimmwerkstatt');

// Or reach the row itself.
use Goldnead\StatamicProducts\Models\Product;

$product = Product::firstWhere('handle', 'stimmwerkstatt');
$product->grantSlugs();          // ['stimmwerkstatt-zugang']
$product->hasBeenSold();         // whether the handle is frozen
$product->isShadowedByConfig();  // whether a config line overrules this row
```

An offer points at a product by its handle, exactly as it pointed at a config line before:

```php
use Goldnead\StatamicOffers\Models\Offer;

Offer::create([
    'handle' => 'fruehling',
    'name' => 'Frühlingsaktion',
    'product' => 'stimmwerkstatt',
    'amount_cent' => 9900,
]);
```

## What a product is

| Field | Meaning |
| --- | --- |
| `handle` | What offers, payments and invoices call it. **Unique across every brand**, and frozen once the product has been sold. |
| `name` | What is bought. Goes into the order confirmation and onto the invoice (§ 312j BGB). |
| `type` | What kind of thing it is. **An answer, not an instruction** — see below. |
| `ref` | The pointer at the thing of that kind. Empty for a download. |
| `amount_cent` | The list price. `0` is allowed and means free. An offer may undercut it; nobody else may. |
| `currency` | Empty means the shop currency. |
| `digital` | A tax fact, not a medium: it decides the place of supply and with it the mandatory notice (§ 3a UStG). **No default** — whoever creates a product answers it. |
| `grants` | The access a paid copy opens, as a list. Empty is normal. |
| `active` | Retired rather than deleted. |
| `brand_id` | Zero on every single-brand install. An agency with three brands gets three catalogues. Travels in the catalogue entry: `statamic-payments` 1.24.1 and newer stamps a follow-up charge with it instead of inheriting the brand of the payment it follows, and reads zero as "names no brand". |

What is deliberately *not* here: discounts, sales copy, placement, bundling. That is the offer
level and it already exists in `statamic-offers`. A product has a list price and no opinion about
how it is advertised.

## The kind is an answer, not an instruction

| Kind | What it is | `ref` points at |
| --- | --- | --- |
| `download` | PDF, workbook, recording | nothing — the thing *is* the product |
| `access` | A course, a members area, a community | a Statamic entry id |
| `event` | Live event, workshop, concert, webinar | an event uuid in `statamic-events` |
| `sessions` | A package of appointments | a booking funnel handle in `statamic-booking` |
| `cohort` | A programme with a start, an end and a group | a Statamic entry id |
| `feed` | A paid podcast or newsletter | a Statamic collection handle |

**Nothing here delivers anything.** Naming a product an `event` says it is a live date; it does not
reserve a seat. Kajabi and Podia go the other way — there the product type *is* the delivery, the
course type *is* the player — and that road ends in building a course player, a community engine, a
scheduler and podcast hosting. Delivery stays on the website and in the sibling addons that do that
job. Some of them do not exist yet.

Which is why an unresolvable pointer is **shown as unresolved rather than refused**. A pointer has
three states, not two:

- **resolved** — found it, and the screen shows its name.
- **gone** — the sibling that owns that kind is installed and says there is no such thing. A real
  defect: sold, paid, nothing behind it. Flagged on the row **and counted above the table**, because
  every column in a Control Panel listing can be switched off and a catalogue that reads as tidy
  because somebody hid a column is exactly the silent failure this is for.
- **cannot be checked** — the sibling is not installed, or has not migrated. Nothing is wrong with
  the product; nobody can confirm it either. Never flagged, because a badge that cries wolf is a
  badge everyone learns to ignore.

`statamic-events` and `statamic-booking` are optional. Install them and their pointers start being
checked; leave them out and products for those kinds can still be filed.

## How it reaches the checkout

Two seams on `statamic-payments`' `Catalogue`, and they answer different questions.

- **`extend()` prices one handle.** Reached by anything a browser sends, and by a provider webhook
  hours after the sale — so it is a single indexed lookup, and it does **not** depend on which brand
  is current. A webhook has no brand, and a price that needed one could not be resolved there at all.
- **`contribute()` lists what there is.** That question only ever comes from a screen, so the answer
  is scoped: this brand's products, the active ones.

Requires `goldnead/statamic-payments` 1.15 or newer for `Catalogue::contribute()`. Without it a
product could be bought but would not appear in any picker — which is how the product select in the
offer form used to show three of six products and then refuse the save with a 422.

## Config wins

A handle may exist both here and in `config/statamic-payments.php`. **The config file wins**: a
price in version control was written on purpose, and a deploy must not be silently overruled by a
row in a table.

Silent is right for the answer and wrong for the screen, so the collision is shown — a badge on the
row and a warning in the form. Two truths about one price is the illness that had a checkout charge
330 while the catalogue said 332, and the person who noticed was a customer.

Nothing has to be migrated. A site whose prices live in a file can install this addon and never
notice it.

## Accesses

A product grants slugs (`grants`). An **access** is the record behind one slug: same handle, and it
keeps what that slug contains. **Utilities → Accesses** (own permission,
`access product-accesses utility`), with a list and a detail page built like the product's.

| Field | Meaning |
| --- | --- |
| `handle` | The grant slug. Unique across every brand, **frozen once a grant in `statamic-entitlements` carries it** (checked only when the `entitlements` table exists). A granted access cannot be deleted either. |
| `name`, `description`, `cover` | What the buyer's account shows. `cover` is an asset (`container::path`) or a URL. |
| `active`, `brand_id` | As on a product. |
| `opens_members_area` | Whoever holds it gets into the site's members area. |
| `contents` | Ordered list of `{kind, ref, label}`. For files the position is part of the download id. |
| `credits` | Credit lines `{line, session_type, kind: one_time\|subscription, count, per_month, valid_months, ended_at}`. |

**Content kinds:** `access` (another access, nested; a cycle is refused), `course` (an entry id of
the `statamic-courses` course collection), `file` (an asset, `container::path`), `event` (a uuid in
`statamic-events`). A site adds its own kinds:

```php
use Goldnead\StatamicProducts\Support\ContentKinds;

ContentKinds::register('community', 'Community-Bereich', 'Space (Kennung)');
```

Every pointer shows the same three states as a product's `ref`: found, gone, cannot be checked. A
site's own kinds are "cannot be checked" unless the site registers a resolver for them (see
[Setting it up on a site](#setting-it-up-on-a-site)); only the site knows what they point at.

In the course list, an entry of `statamic-courses` whose `kind` field is `material` is labelled
"Title (Material)" (English CP: "Title (material)"). The field is read directly; a missing `kind`
means a course, and `statamic-courses` is not required.

**Credit lines:** `line` is assigned by the model, starts at 0 and is **never handed out twice**,
not even after a line was deleted (`credit_lines_issued` counts). It is the `<index>` in the
site's idempotency key, so reusing one would make a later credit look like it already happened. An
import may bring its own `line`; the counter then moves past the highest. Once the access has been
granted a line can be **ended** (`ended_at`), not deleted, and an ended line stays ended. These rules
live in the model, so an import that bypasses the form is held to them too (a breach throws a
`ValidationException`). The screen counts lines from 1; `line` itself stays as stored.

**Session types** come from the site, with names:

```php
use Goldnead\StatamicProducts\Support\SessionTypes;

SessionTypes::register('8f0c…', 'Einzelsession');
SessionTypes::register('2b7d…', 'Gruppensession');
```

Once any are registered the form picks from them and refuses anything else (a type already stored
stays savable and shows as gone). Without a registration the field is free text and every value
shows as "cannot be checked".

**Two tabs, one access.** The detail page sends a fingerprint of the state it loaded. If somebody
saved in the meantime, the save is refused with HTTP 409 and a message instead of silently
overwriting the newer state.

Files and the cover are picked with core's own assets field and asset browser; the stored value is
the asset id, `container::path`.

**Which containers.** An access is sold, so a client's private files must not end up in one. The
site names the containers an access may take files from:

```php
use Goldnead\StatamicProducts\Support\AccessContainers;

AccessContainers::allow(['assets', 'downloads']);
```

Without that call every container is offered except the ones of `statamic-clientrooms` (its
`statamic-clientrooms.container` handle and the per-brand `<handle>-<brandId>` variants). Other
private containers are not recognised; a site that has some registers its list. The server refuses
files and covers from any other container; a value already stored stays savable and is shown as
gone with a note. With only one allowed container the container dropdown disappears.

A container that holds private files next to the sold ones (an inbox folder, imported files) can be
narrowed to one folder with a key: `AccessContainers::allow(['private_downloads' => 'downloads'])`.
The picker then opens in that folder, and the server refuses any file outside it (also `../`).
The picker itself can still browse out of the folder, because core hides subfolders in a
restricted picker and the files sit in a subfolder more often than not. Already stored values
outside the folder stay savable.

A granted access cannot be deleted, through the screen or through the model.

**On the product**, "Opens" is a picker over the accesses of the current brand and still stores
slugs, so payments and entitlements notice nothing. A slug without an access record stays valid and
is listed below the picker as unresolved, not as an error. `ref` becomes optional when one of the
granted slugs is an access, because the access then keeps the contents.

### Setting it up on a site

Everything a site tells this addon goes into the `boot()` of one of its service providers:

```php
use Goldnead\StatamicProducts\Support\AccessContainers;
use Goldnead\StatamicProducts\Support\ContentKinds;
use Goldnead\StatamicProducts\Support\SessionTypes;

ContentKinds::register('community', 'Community-Bereich', 'Space (Kennung)');
SessionTypes::register('8f0c…', 'Einzelsession');
AccessContainers::allow(['assets', 'downloads']);
```

**A site's own kind with names.** Without more, a registered kind is a text field and the person
filling the form has to know the identifier. Give it an options source and, optionally, a resolver:

```php
use Goldnead\StatamicProducts\Support\ContentKinds;
use Goldnead\StatamicProducts\Support\RefTarget;
use Statamic\Facades\Entry;

ContentKinds::register(
    'library',
    'Bibliothek',
    'Bibliothek',
    // [value => label], read when the form opens (not at boot).
    options: fn () => Entry::query()->where('collection', 'libraries')->get()
        ->mapWithKeys(fn ($e) => [$e->id() => $e->get('title')])->all(),
    // A string = found, that is its name. null = gone. RefTarget::unknowable() = cannot say.
    resolver: fn (string $ref) => Entry::find($ref)?->get('title'),
);
```

- `options` is any callable returning `[value => label]`. The access form then shows a searchable
  combobox with the names instead of a text field. If it throws, returns something else, or returns
  an empty list, a warning goes to the log and the form shows the text field. A pointer that is
  stored but not in the list (deleted, other brand) stays selectable and is shown as saved.
- `resolver` answers the pointer check: a string is the name (found), `null` means gone, a
  `RefTarget` (`resolved($name)`, `missing()`, `unknowable()`) is taken as is. If it throws, the
  pointer counts as "cannot be checked" and a warning is logged; that answer is not remembered for
  the request. Without a resolver every pointer of the kind stays "cannot be checked", also when
  there are options.
- Both are optional and independent. Existing `register($kind, $label, $refLabel)` calls behave as
  before. Saving never rejects a pointer for not being in the options.

With `goldnead/statamic-entitlements` (^1.4) installed there is nothing else to do: the addon puts
its own `PackageResolver` in place of entitlements' empty default, and a grant on an access then
covers everything the access contains. **A resolver the site binds itself always wins**, whatever
order the providers run in; the addon only replaces `NullPackageResolver`. To keep bundles off
entirely, bind a resolver that returns `[]`. Without entitlements the addon binds nothing and works
as before.

One limit: entitlements' `EntitlementManager` is a singleton and keeps the resolver it got when it
was first resolved. If something resolves it before this addon's provider has registered (in an
earlier provider's `register()`, say), it keeps the empty default and this resolver does not apply.

With entitlements 1.6 or later the addon also announces every access by name to entitlements'
product catalogue (the container tag `entitlements.product-catalog`). The grant form under
Users > Entitlements, the limits form and the "Zugänge" section on a user page then offer a picker
with names instead of a slug to type. Retired accesses are listed too, marked "(inaktiv)", because
existing grants on them still apply. With a brand chosen only that brand's accesses are offered;
with none chosen all of them, each with its brand name. Read
when a form opens, so a new access is in the picker on the next page load. Older entitlements
versions never ask, and nothing changes there.

### What a grant covers

The same rules for the resolver and for `Accesses` below:

- A grant on an access covers the `ref` of each of its contents, and through contents of kind
  `access` everything the nested access covers, at any depth. So
  `Entitlements::allows($user, 'cvt-101')` is true for a grant on an access that holds `cvt-101` two
  levels down.
- For a `course` the key is its entry id **and** the slug `statamic-courses` asks about (the entry's
  `product` field, else its slug).
- **`active` does not change what existing grants cover.** It only decides whether an access is
  offered and granted anew (picker, new sales). A retired access resolves exactly like an active
  one, held directly or nested, so buyers of a retired offer keep what they bought. To take access
  away, revoke the grant in `statamic-entitlements` (`revoke()`); deactivating does not.
- A pointer to an access without a record covers that slug and ends there.
- Cycles end; every access is entered once.
- Across all brands: slugs are unique over every brand and a grant carries none.
- All accesses are read once per request (also per Octane request and queued job), and a save or
  delete of an access is visible to the next read in the same request. If the table cannot be read
  (before `php artisan migrate`) the resolver answers "no bundles" and logs an error instead of
  failing the page. That fallback is the resolver's only: `Accesses::find()` throws.

### Reading accesses

```php
use Goldnead\StatamicProducts\Support\Accesses;

$access = Accesses::find('choiraccelerator');   // null when there is no record

$access->expand();                // every slug a grant covers, transitive, without its own
$access->creditLines();           // this access's credit lines for new grants
$access->creditLines(includeEnded: true);       // ... including ended ones, to replay an old grant
$access->contentsOf('course');    // contents of one kind, nested accesses included, in order
$access->model();                 // the Access model, to write or for its own contents only
```

`find()` also returns inactive accesses, and `expand()` and `contentsOf()` answer for them as for
active ones, because existing grants stay valid. `expand()` is the exact inverse of
the resolver: for each slug it lists, the resolver names this access.

What `find()` returns is a snapshot: after a save, call `find()` again. Accesses are read once per
request; a long-running console process (a daemon, a loop in a command) sees writes from other
processes only after `AccessGraph::forget()`. Queue workers and Octane reset it between jobs and
requests on their own. Before the migration has run, `find()` throws.

**Credits apply to the access granted directly, never through nesting.** `creditLines()` reads the
access itself and nothing it contains, so nesting a coaching access into a bundle does not credit
sessions twice.

### A private link on an event

`statamic-events` gates nothing; an event's `online_url` is public. For a paid webinar, an `event`
in an access can carry a **link for buyers** (the form field under the event, stored as
`buyer_url`, http(s) only). It never appears in `contentItems()` or `contentsOf()`. It is read
only for someone who holds the access:

```php
Accesses::buyerLinksFor($user);           // with statamic-entitlements: active grants only
Accesses::buyerLinks(['webinar-oktober']); // without: pass the slugs the viewer holds, nothing else

// [['access' => 'webinar-oktober', 'ref' => '<event uuid>', 'label' => null, 'url' => 'https://…']]
```

Nested accesses count, `active` does not; a revoked, expired or pending grant hands out nothing.
Showing the link (account page, mail) is the site's job.

## Funnels map

With `goldnead/statamic-brand-context` 1.17, products appear as objects in a funnels map: pick one
by name or handle, and the map shows its label, a link to edit it, whether it is active and its
price. Each product is identified by its handle. The map shows no number for a product; orders are
counted in `statamic-payments`.

## What it will not do

- **No course player, no community engine, no members area.** The addon says a product *is* a
  course. What a course shows stays the website's business. Otherwise an addon becomes a platform.
- **No calendar and no booking.** `statamic-events` and cal.com solve that. A product may point at
  them; it does not rebuild them.
- **No product content.** Lessons, videos and files are Statamic content and belong in collections
  and asset containers. An access *lists* them; it does not hold or serve them. A product is the
  ticket, not the show.

## Requirements

- PHP 8.2+
- Statamic 6
- `goldnead/statamic-payments` ^1.15

Optional: `goldnead/statamic-brand-context` for multi-brand catalogues,
`goldnead/statamic-entitlements` ^1.4 for grants that cover what an access contains.

## Licence

Proprietary.
