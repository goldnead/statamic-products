# Changelog

## Unreleased

## 1.21.1 — 2026-12-22

### Fixed

- CSV export and import on single-brand installs now include products that carry a brand id.
  Before, the export was empty and the import refused them.

## 1.21.0 — 2026-12-22

### Added

- Export and import products and variants as Excel-compatible CSV in the Products utility or via
  `products:export` and `products:import`. Includes brand scoping, a dry run, row-by-row changes,
  atomic writes and stock checks against the export snapshot.

### Fixed

- The Control Panel and catalogue now support tax classes and fixed book prices for all one-time purchases, including sheet music downloads.

## 1.20.1 — 2026-12-20

### Fixed

- Merge the package config, so `statamic-products.manage_stock` has its default without publishing. Publish it with the `statamic-products-config` tag.

## 1.20.0 — 2026-12-20

Requires `goldnead/statamic-payments` ^1.34.

### Added

- Physical products and individual SKUs support stock reservations through Payments 1.34. Blank stock is unlimited. The catalogue reports `available` after reservations. Payment fulfilment deducts stock once.
- Use `app(\Goldnead\StatamicProducts\Support\Inventory::class)->restock($sku, $quantity, $reason)` for returns. Stock movements include manual adjustments with the Control Panel user ID.
- Set an alert threshold per variant and filter products by low stock. `Goldnead\StatamicProducts\Events\StockRunningLow` fires after commit when on-hand stock falls below the threshold. Reaching the threshold resets the alert.

### Fixed

- Reserve, release and sell stock with conditional updates in ID order within each table, products first. Products without a database row or stock limit create no reservations.
- Check current reservations before renaming or deleting products and variants. Log low-stock listener failures after commit so payment fulfilment can continue.
- Keep stock checks and deletion in one transaction. Read current reservations even inside an older transaction and restock only the resolved product or variant.
- Restore missing movement indexes when restarting a partial stock migration.
- A product row shadowed by the configured catalogue keeps its stock: the configured product is what was sold.

### Known limits

- Renaming a SKU, or switching it from unlimited to limited, in the same instant as a checkout can leave that checkout unreserved.
- Under MySQL a release racing a new checkout can deadlock. InnoDB rolls back one side whole, so no stock is lost; the request fails and is retried by the customer, Stripe or the sweep.

### Upgrading

- Run the migrations before accepting orders. The stock migration can resume after a partial run. The follow-up migration records which payments already have stock reservations.
- Set `statamic-products.manage_stock` to `false` to stop new reservations and report all items as available. The binding stays active so existing holds can still be released or sold.

## 1.19.0 — 2026-12-20

### Added

- Physical products (`physical`) need no target and are always non-digital. The Control Panel requires the manufacturer's name, postal address and email for the GPSR, plus the responsible person's contact details in the EU if the manufacturer is outside the EU. The catalogue entry carries the GPSR details, including any safety instructions, and the optional tax class and fixed book price flag.
- `Product::variants()` returns one `ProductVariant` per option combination. In the Control Panel, drag options and their value tags into order, then save to generate up to 500 combinations. The table lets you edit each SKU, price in cents, stock and active status. A blank price uses the product price and blank stock means unlimited stock.
- `VariantOptions::sync()` generates and updates combinations. Renaming or reordering values in the editor keeps their SKUs, prices and stock. Removing a value deletes its unsold variants, including their prices and stock. Sold variants are retired and shown separately.
- `OfferHandles::forProducts()` finds offers that include a product handle or SKU, including other items in a bundle. `OfferHandles::prefixed()` returns the offer handles with the site's configured prefix.

### Changed

- Product handles and variant SKUs must be unique across the catalogue. Once a product has non-retired variants, use the SKU at checkout. The catalogue lists and resolves only active variants of active products and includes the parent handle in `product`. Products without current variants still use their own handle.
- Selling a variant freezes its SKU and the parent product's handle and prevents deletion of either. Unsold sibling SKUs remain editable.

### Fixed

- A paid offer now locks the handles of the products it contains, including bundle items. The product page includes buyers who paid through an offer alongside direct buyers and also shows offers and purchases for its variants.

### Upgrading

- This release requires `goldnead/statamic-payments` `^1.17` (previously `^1.15`). The sale check reads `payment_items.offer`.
- After updating, run `php artisan migrate`. These four migrations add the physical fields and variant tables and reserve existing handles and SKUs.
  - `2026_12_20_100000_add_physical_fields_to_products.php`
  - `2026_12_20_110000_create_product_variants_table.php`
  - `2026_12_20_120000_create_product_catalogue_handles.php`
  - `2026_12_20_130000_add_retired_to_product_variants.php`
- Control-Panel bundle rebuilt (JavaScript and CSS).

## 1.18.0 — 2026-11-30

Minor because the model now refuses to change the handle of a sold product (a save that bypasses the controller used to be able to), and because `ProductsController::update()` and `destroy()` (and the same actions for accesses) now take the id instead of a bound model, so a product of another brand answers 404.

### Fixed

- Saving a product with a request that does not send `interval` (or `currency`) no longer empties the payment rhythm, instalment count, trial days, trial amount and currency. Only fields that were sent are changed; an explicitly sent empty `interval` still clears them.
- Updating or deleting a product or an access of another brand now answers 404, like the detail page already did. Single-brand installs are unaffected.
- Failures that were swallowed silently now reach the log: the file pickers, course and event lists of the access form, the brand names of the access picker, the catalogue guard (with the exception itself), and an access pointing at a deleted course. The event list is logged when it is capped at 500 entries.

### Changed

- The Control Panel product page (`/cp/utilities/products/{product}`) and access page (`/cp/utilities/product-accesses/{access}`) now ask the setup guard of `goldnead/statamic-brand-context` 1.27 or newer first: on a database whose migrations have not run they show the same setup screen as the listings instead of an HTTP 500. brand-context stays optional (`suggest`); without it, or with an older version, the pages behave as before. No migration, no new config key.
- A sold product's handle is frozen on the model as well, not only in the form: a save outside the Control Panel (command, seeder, code) that changes the handle of a sold product now throws a validation error.
- Products and accesses whose target could not be checked are counted apart from those whose target is missing. The listings show a second banner for them (`dangling_unknowable_banner`, `access_unknowable_banner`) instead of showing no warning.

### Upgrading: no migration, no new config key, Control-Panel bundle unchanged.

## 1.17.1 — 2026-11-16

### Changed

- The package download no longer contains `art/` and `MARKETPLACE.md` (`export-ignore`). No code change, no migration, no new config key.

## 1.17.0 — 2026-10-21

### Added: dry run of a product (`paths()`, `react()`, `simulationAuthorized()`)

The funnels map's Probelauf asks a product what it would do when it is bought: a checkout line, one access line per grant, and the grant event for the connected automations. Nothing is charged, invoiced, sent or granted. An inactive product stops the path, an unknown one is answered as unknown. `simulationAuthorized()` is the same permission as the panel details. Needs statamic-brand-context with the simulation classes; the trait is `SimulatesProduct`.

## 1.16.0 — 2026-10-21

### Added: `ProductMapObjects::details()`

The funnels map's side panel shows what the panel's head and the card do not already say: the billing interval and the access the product grants. Nothing is repeated: the head (`MapObject::detail`) carries the price once, the card (`metric()`) the paid orders of the period once. `details()` returns null when there is nothing more to say.

### Added: `ProductMapObjects::detailsAuthorized()`

brand-context 1.20 asks the provider before it serves the panel. The answer is yes for a user with `access payments utility` (the permission that shows orders and payments in the CP), or with `access products utility` when the payments table is missing. No user, or one that cannot answer, is a no. The panel needs brand-context 1.20; on 1.19 it stays empty.

### Changed: the price reads in the CP language

The map's price line is written like the CP writes numbers: `199,00 €` in German (non-breaking space), `€199.00` in English, a currency code with a space (`CHF 199.00`) where there is no symbol. It was `199.00 EUR`.

## 1.15.0 — 2026-10-20

### Added: `ProductMapObjects::productsGranting($slug)`

Names the products whose purchase grants an entitlement slug. The funnels map uses it (via statamic-automations) to draw a product to an automation that listens to the grant, not to the product handle. Computed on demand, nothing stored.

## 1.14.0 — 2026-10-19

Minor: the product card on the funnels map shows a number.

### Added: paid orders on the product's map card

A product's card on the funnels map now shows the number of paid orders for that product in the
period. An order counts once, whether it has a line for the product or names it in the legacy
single-product column. This is the order count, not the revenue figure of the `statamic-payments`
"Orders" insight.

### Upgrading: no migration

## 1.13.0 — 2026-10-18

Minor: products can be pointed at from the funnels map.

### Added: products as map objects

Products register a map provider with `statamic-brand-context` (1.17). A funnels map can point at a
product by its handle and shows its name, a link to the Control Panel, whether it is active, and its
list price. The card shows no number: orders are counted by `statamic-payments`, and this addon does
not repeat that count.

## 1.12.0 — 2026-10-17

Minor: credit lines know when they were added (`backlog-products-guthabenzeile-added-at`).

### Added: `added_at` on every credit line

A credit line created from now on carries `added_at` (ISO 8601), set by the model when it numbers the
line. Lines from the takeover (which bring their own number) and lines saved before 1.12.0 have no
`added_at`, which means "has always been there". Once set it is fixed: a form or import that drops or
changes it gets the stored value back.

`Access::creditLinesAt($at)` and `AccessView::creditLines(includeEnded: …, at: $at)` return only the
lines that existed at a given moment (a grant time). A site that checks or replays a grant uses it, so
a line added to an already granted access neither shows up as "missing" for earlier purchases nor is
re-issued to them. `ended_at` is unchanged; `creditLines()` without `at` behaves as before.

## 1.11.1 — 2026-10-07

Patch: the file picker of a narrowed container showed nothing when the files sit in a subfolder.

### Fixed: empty file picker for `AccessContainers::allow(['container' => 'folder'])`

1.10.0 opened the picker in the folder and set core's "restrict to folder". Core hides subfolders
in a restricted picker, so a folder that holds only a subfolder (`downloads/baraye/…`) showed
"1–2 of 2" and not one row, with no way in. The picker now only starts in the folder and no longer
restricts. The boundary stays on the server, which refuses any file outside the folder, also `../`
(unchanged since 1.10.0).

## 1.11.0 — 2026-10-07

Minor: a new optional field on event contents and two read methods, nothing removed, no migration.

### Added: a private link for buyers on an event

An `event` in an access can carry a **link for buyers** (the meeting link of a paid webinar, for
example). `statamic-events` gates nothing and its `online_url` is public, so the link lives on the
access, http(s) only, and is read only for someone who holds it: `Accesses::buyerLinksFor($subject)`
reads the active grants from statamic-entitlements, `Accesses::buyerLinks($heldSlugs)` takes the
slugs. Nested accesses count; revoked, expired and pending grants do not. `contentItems()`,
`contentsOf()` and the record as array or JSON never carry the link. Links that could break out of
an `href` (quotes, angle brackets, whitespace, credentials before the host) are refused.

## 1.10.0 — 2026-10-07

Minor: `AccessContainers::allow()` takes an optional folder per container, nothing removed, no migration.

### Added: narrow an allowed container to one folder

`AccessContainers::allow(['private_downloads' => 'downloads'])` allows the container only below that
folder. The file picker in the access form opens in the folder and is restricted to it, and the
server refuses files and covers outside it, including `../` paths. Before, an allowed container was
open in full, so private folders next to the sold files could end up in a sold access. Plain
handles behave as before; values already stored outside the folder stay savable.

## 1.9.0 — 2026-10-04

Minor: new optional arguments, nothing removed, no migration.

### Added: named pickers for the content kinds a site registers

`ContentKinds::register()` takes two more optional named arguments, `options` and `resolver`. With
`options` (a callable returning `[value => label]`, read when the access form opens) the form shows
a searchable picker with names instead of a text field for that kind; a source that throws, returns
a non-array or an empty list is logged and the field stays free text. With `resolver` (a string =
found, `null` = gone, or a `RefTarget`) the pointer check can answer found or gone instead of always
"cannot be checked"; a throwing resolver is logged and counts as "cannot be checked".
`RefTarget::resolved()`, `missing()` and `unknowable()` are new for that. Calls without the new
arguments behave exactly as before.

### Changed: material in the course list

An entry of `statamic-courses` whose `kind` field is `material` is labelled "Title (Material)" (en:
"Title (material)") in the course picker of the access form. The field is read directly, so
`statamic-courses` stays optional; a missing `kind` means a course.

## 1.8.0 — 2026-10-04

### Added: accesses by name in the entitlements pickers

With `goldnead/statamic-entitlements` 1.6 or later installed, every access is registered in its
product catalogue (`GrantableAccesses`, container tag `entitlements.product-catalog`). The manual
grant form, the limits form and the "Zugänge" section on a user page offer the accesses by name
instead of asking for a slug. Retired accesses are included, marked "(inaktiv)" and listed last.
With a brand chosen in the Control Panel only that brand's accesses are offered; with none chosen,
all of them with the brand name as the group. Nothing is read at boot, and before `php artisan migrate` the
source answers with nothing. With older entitlements versions or without entitlements nothing
changes; the addon still boots without it.

## 1.7.0 — 2026-10-03

Minor: new table, new API, nothing removed.

### Added: accesses, the record behind a grant slug

New table `product_accesses` (run `php artisan migrate`), model `Access`, and a Control Panel
screen **Accesses** with its own permission (`access product-accesses utility`), a list and a
detail page with tabs and a sidebar like the product's. An access keeps what a slug opens: ordered
contents (`access`, `course`, `file`, `event`, plus kinds a site registers through
`ContentKinds::register()`), credit lines for sessions, and whether it opens the members area.

The rules that protect data outside this addon:

- a nested access may not lead back to itself;
- the handle freezes once a grant in `statamic-entitlements` carries it, and such an access
  cannot be deleted;
- a credit line's `line` is assigned by the model and never reused, and after a grant a line can
  be ended but not deleted.

Pointers show found, gone or cannot be checked, like a product's `ref`
(`RefTarget::forContent()`).

The credit-line rules hold in the model as well, for imports that bypass the form: the counter
never falls behind the stored one, a duplicate or previously issued `line` is refused, and after a
grant the handle, every line and every ended line stay as they are. Saving the detail page from a
stale tab is refused with 409 instead of overwriting the newer state.

Session types come from the site through `SessionTypes::register($id, $label)`; the form then
picks by name and refuses unknown ones. Files and the cover use core's assets field and asset
browser, limited to the containers the site allows through `AccessContainers::allow()`; without a
registration client-room containers are left out. Files from other containers are refused.

### Changed: "Opens" on a product is a picker over the accesses

Still stores slugs; payments and entitlements see no difference. Slugs without an access record
stay valid and are listed as unresolved. `ref` is optional when a granted slug is an access.

### Added: a transitive `PackageResolver` for statamic-entitlements

With `goldnead/statamic-entitlements` ^1.4 installed, a grant on an access also covers what it
contains, nested accesses included: `Entitlements::allows($user, 'cvt-101')` is true for a grant on
an access holding `cvt-101` two levels down. A course is found by its entry id and by the slug
`statamic-courses` asks about. Bound only in place of entitlements' `NullPackageResolver`, so a
resolver the site binds itself keeps winning. Without entitlements nothing is bound and the addon
boots as before (CI has a leg without it).

**`active` does not touch existing grants.** It only decides whether an access is offered and
granted anew; a retired access resolves like an active one, directly and nested, as the switch in
the Control Panel says ("existing grants stay valid"). Taking access away is `revoke()` in
statamic-entitlements. Cycles end, brands do not split the graph, all accesses are read once per request, and
a save in the same request is seen by the next read.

### Added: `Accesses::find($slug)`, a read API for sites

`->expand()` (every slug a grant covers, transitive; the inverse of the resolver),
`->creditLines()` (this access only, never through nesting; ended lines left out unless
`includeEnded: true`, for replaying an old grant), `->contentsOf($kind)` (nested accesses included,
in order, each `ref` once) and `->model()`. `find()` also returns inactive accesses, with their
full contents.

## 1.6.2 — 2026-09-22

### Fixed: the product title in the listing centered instead of aligning left

The title cell is a `<button>` so it can open the edit panel, and a browser's default
`text-align` for `<button>` is `center` — nothing in the column definition asked for that, the
cell itself is left-aligned. It only became visible once a title wrapped onto a second line. The
button now carries `text-start` explicitly, matching the pattern already used for the session
buttons in `statamic-clientrooms`.

## 1.6.1 — 2026-09-09

### Fixed: the catalogue entry names the brand the product belongs to

`toCatalogueEntry()` sent handle, name, price, currency and `digital`, and said nothing about whose
product it is. The catalogue entry is the only seam to `statamic-payments` — that package does not
know this model and must not, because the dependency runs one way only — and since its 1.24.1
`FollowUp::brandFor()` stamps a follow-up charge with the `brand_id` it finds there instead of
inheriting the brand of the payment it follows.

Without the key that fix was dead code on every install: every follow-up landed in the inherit
branch, and an upsell out of a funnel whose product belongs to another brand went on being sold
under the wrong one, with that brand's invoice series and sender on it.

Always sent, `0` included, and in that unlike `grants` and `interval` which are omitted when empty.
Zero is a statement here — "this line belongs to no brand", the normal case without tenants — and
over there it leads to the inheritance plus a line in the log. A missing key would look exactly like
an older version of this addon, and those two are not the same thing.

## 1.6.0 — 2026-09-08

### Changed: the products screen shows an empty state instead of HTTP 500 when its table is missing

The screen hangs off `Utility::register()`, so its nav entry appears the moment composer put the
package there — migrations are a separate, manual step. Between the two, `/cp/utilities/products`
answered HTTP 500, because the listing reaches for `products` while the page is being built. It now
checks before the first query and renders a setup page that names the missing table and says to run
`php artisan migrate`.

The reason does not disappear with the 500: the guarded page writes to the log why it turned
somebody away. Otherwise the site would look installed and never work.

## 1.5.0 — 2026-09-07

### New: a product can carry a payment plan

Four columns on `products`: `interval`, `times`, `trial_days`, `trial_amount_cent`. All
nullable, and `interval` is the switch — without it a product behaves exactly as before.

**This is not a new capability but a restored one.** `statamic-payments` has been able to do
subscriptions, instalments and trials since 1.5.0 — one mechanism, three faces: `times = null`
is a subscription, `times = N` an instalment plan, `trial_days` a trial
(`Subscriptions::planFor()`). The plan is read from the catalogue.

As long as the catalogue was a config, the plan sat there and worked. Since this addon moved
the products into a table, `Product::toCatalogueEntry()` passed on exactly `handle`, `name`,
`amount_cent`, `currency`, `digital` and `grants` — and so **a row from the database could no
longer carry a plan**. `planFor()` returned `null` for every table product, without an error and
without a log entry. The capability was not broken, it was unreachable.

Noticed on 2026-09-06 in a concrete place: the ChoirAccelerator page on adriangoldner.com
promises "2 × 780 EUR or 3 × 520 EUR", and while moving the purchase onto our own funnel it
turned out that our own checkout cannot offer that.

### Control Panel

Four fields in the product form, together as one decision. Count, trial days and trial amount
are disabled without an interval and are cleared along with it on save — otherwise a `times = 3`
stays hanging on a product sold once, which nobody sees and which takes effect as soon as
somebody later sets an interval.

Zero charges are rejected: that is a typo, not an instruction.

### Why no enumeration for `interval`

Free text in the provider's own wording (`1 month`, `12 weeks`).
`Subscriptions::afterOneInterval()` passes the value on to Carbon and falls back to one month on
anything unreadable instead of throwing. A stricter rule here would cut down what the payment
addon can do.

### Tests

`PaymentPlanTest` (5) and three in `ProductScreenTest`. The most important is the first: a
product **without** a plan still gets none. A migration with default values would have turned
every existing product into a subscription.

`down()` checks for the table before it drops columns — `CatalogueTest` deletes it deliberately,
to show that a missing table does not take the checkout down with it.

## 1.4.0 — 2026-09-05

### New: products in the sales section of the sidebar

The product screen is registered as a Statamic utility and therefore sat under "Utilities",
between Cache and PHP Info (Adrian, 2026-09-03, F36). It now hangs in the sales section that
`statamic-payments` names with `Cp\SuiteNav::section()`: the same section as Payments, Offers
and Funnels, so that two almost identically named sections do not stand side by side, because
Statamic does not translate section names.

Route and permission stay. The entry under "Utilities" is unhooked, otherwise the screen would
stand there twice; that is how it was in the first attempt on 09-04.

`Cp\SuiteNav` only exists from `goldnead/statamic-payments` 1.18.0 on, and the constraint still
allows `^1.15`. The call therefore sits behind `class_exists()`, as in `statamic-booking`: with
an older payments the screen gets a section "Products" of its own instead of a `Class not found`
while the whole CP navigation is being built. The shared sales section exists from payments
1.18.0 on.

Internal: `tests/Fakes/insights-table-metric.php` brought up to insights 1.2.1 (`bucketed()`
sorts the buckets explicitly).

## 1.3.0 — 2026-09-02

### New: the product shows its offers and its buyers

Until now the family only knew the forward direction: an offer points at a product, a payment row
carries its handle. From the product there was no way back, and "who bought this" meant opening
two other screens and searching.

Now every product has a page of its own (`GET utilities/products/{product}`, reached from the
listing through "Offers and buyers" in the row actions and from the edit stack). It shows the
product's facts and below them two sections:

- **Offers** — every offer that sells this product, as the main product (`product`) or in a
  bundle (`products`), with slot, price (the list price when the offer has none of its own),
  active, and a jump into the offer listing, already filtered on the handle.
- **Buyers** — the last 50 paid purchases through `payment_items` ⋈ `payments`, so including
  those bought as an order bump or after the purchase: email, date, the row's amount, refunded
  badge, jump into the payment listing.

The page is brand-scoped like the listing: in multi-brand operation a product of another brand is
a 404, and the buyer list is additionally restricted to the product's `payments.brand_id`. With
no current brand there is no page (fail-closed, as everywhere in the family).

Both sections exist only when the addon in question is installed and migrated
(`Support\Siblings`, a class check plus a table check). If it is missing, the section is
missing — `null` is "I cannot know", an empty list is "nobody", and the screen shows only the
latter as an empty state.

The jumps into the neighbouring listings are searches (`?search=`), not detail pages: neither
offers nor payments have one. If the neighbouring utility is not registered, there is no button.

## 1.2.0 — 2026-08-30

### Fixed: an abandoned purchase froze the handle forever

`hasBeenSold()` asked whether **any** payment row carried the handle. But `Checkout::start()`
writes the `payments` row and its `payment_items` **before** it calls the provider, with status
`initiated` — and `prune_unpaid_after_days` is `0` out of the box, so nobody clears them away.

Consequence: a visitor opens the checkout and closes the tab. After that the product's handle is
locked and deletion is refused, permanently, for a product nobody ever bought. The reason was
visible nowhere — the message says "has already been sold".

Now only `status = paid` counts. A refund does not lift the lock: refunds are columns on a paid
row, the status stays `paid`, and the invoice still exists.

### Fixed: a PATCH without `active` or `grants` deleted both, silently, with 200

`$request->boolean()` reads a missing key as `false`, and `(array) null` is `[]`. Anyone who
changed only the price by PATCH switched the product off and threw its grants away — and got
`200` back. Our own form always sends every field, which is why it never showed up there.

Now only what was actually sent is written. `grants: []` remains a statement and still empties.

**Both bugs had got past a green test suite**, because every fixture paid with `paid` and no test
sent a partial PATCH. Five tests for it, counter-checked: against the old state they turn red.

Found while writing the documentation — by an agent that checked the prose against the code.

## 1.1.0 — 2026-08-30

### Fixed: the types were named in German, while this family stores English

`statamic-payments` stores `paid`, `open`, `expired`. `statamic-offers` stores `bump`,
`post_purchase`, `standalone`. `statamic-booking` stores `booked`, `cancelled`. In 1.0.0 this
addon had `zugang`, `termin`, `sitzungen` and `kohorte` — German values in an English code base,
in a column a buyer reads in his own database.

New: `access`, `event`, `sessions`, `cohort`. `download` and `feed` were English already.

A migration rewrites existing rows; it is reversible, because a rollback that leaves behind
values the old code does not know is not a rollback. It was noticed during the Statamic Addon
Studio audit, a few hours after 1.0.0 and before anybody had installed it — a stored value is
fixed from the first installation on.

**Anyone who has already installed 1.0.0 only needs `php artisan migrate`.**

## 1.0.0 — 2026-08-30

First version. Requires `goldnead/statamic-payments` **1.15** — that is where
`Catalogue::contribute()` sits, without which a product would be purchasable but would appear in
no selection.

### New: a product is finally a thing

Until now a product lay spread over three places, and none of them knew what it is:
`statamic-offers` knew how to present one, `statamic-payments` knew what one costs — a line in a
config file, without a screen — and `statamic-entitlements` knew that somebody has access to it,
as a free string. The thing itself existed nowhere, so every website invented it anew. On
adriangoldner.com it was invented twice, as `member_packages` and as `access_packages`, and the
two drifted apart.

One table, one screen under **Utilities → Products**, and two connections to the payment addon's
catalogue. No more than that: **the addon delivers nothing.** What a course *shows* stays the
website's business. It says that a course exists, what it costs and what it opens.

### New: a type and a pointer

`type` and `ref`. Six types: download, access, event, sessions, cohort, feed.

**The type is a statement, not an automation.** Calling a product "event" says that it is a live
date; it reserves no seat. With Kajabi and Podia the product type is the delivery itself — the
course type *is* the player — and that road ends in building the course player, community
engine, calendar management and podcast hosting yourself. Delivery happens on the website and in
the neighbouring addons. Some of those do not exist yet.

That is why a pointer has **three** states, not two: found, gone, and *nobody here can say*.
Confusing the last two means either accusing a faultless product, or waving a broken pointer
through because the package that would have noticed it is missing. An event product can be
created before `statamic-events` is installed.

**What points at nothing is counted, not only marked.** The badge on the row says which product
is affected; the number above the table says that any are affected at all. Every column in the
Control Panel can be switched off, and a catalogue that looks clean because somebody hid a column
is exactly the silent error the field is built against.

`statamic-events` and `statamic-booking` are optional and ship as `require-dev` — so that
resolution is tested against their real migration and their real model, and not against a table
this addon made up for itself.

### The decisions inside it

**The handle is unique across all brands, even when the row is not.** It stands on payment rows
and invoices that must still be readable in years, and none of those places knows a brand — a
provider webhook least of all. An agency with three brands therefore names its products apart.
That costs something, and it costs less than a webhook that cannot price what it was sent.

**The handle of a sold product is fixed.** Renaming breaks nothing loudly — it makes an old
invoice show a row whose product nobody can find any more. Everything else about it stays
changeable; a price that could never be corrected after the first sale would be the worse rule.

**A sold product is not deleted but retired.** The delete button says no instead of silently
doing something else.

**`digital` has no preselection.** It is not a description of the medium but the statement that
decides the place of supply and thereby the mandatory note on the invoice (§ 3a UStG). Any
default is wrong for half of a catalogue, and a wrong default shows up as a tax line nobody
checked.

**Config beats table.** A price in a file is in version control and was written down
deliberately. The collision is shown anyway — badge in the listing, warning in the form —
because two truths about one price are exactly the illness that had a checkout charging 330 while
the catalogue said 332.

**Resolving prices needs no brand, listing products does.** `extend()` is reached by everything a
browser sends, and by a webhook hours after the purchase; `contribute()` only by a screen. The
one answers unfiltered, the other falls closed.

**A missing table does not take the checkout with it.** Between `composer require` and
`php artisan migrate` there are minutes on a real host and months on a forgotten staging box. In
that window the catalogue answers as if the addon were not installed — and writes it to the log,
because an empty catalogue and a broken one look the same from outside.
