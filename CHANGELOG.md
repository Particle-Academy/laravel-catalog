# Changelog

All notable changes to this project are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0:** breaking changes land in MINOR releases. Until 1.0 the minor
> number is not a compatibility promise — read the entry, not the version.

> This file starts at 0.9.2. Earlier releases predate it; `git log` is the
> record for those.

## [Unreleased]

### Changed

- Docs: how to receive Stripe webhooks in an app that has its own `subscriptions` table.

## [0.16.2] - 2026-12-28

### Fixed

- **A lost answer from Stripe no longer makes a second product or price.** When Stripe
  created one but the answer never arrived, for example after a timeout, the next sync
  created another. Every create now carries an idempotency key, so the next sync gets the
  first one back.

  What to do: nothing to turn on. After an error, sync again within 24 hours and before
  you edit the product or price: Stripe may forget the key after that, and changed
  fields count as a new create. Two things to know during those 24 hours. If Stripe
  answered a create with a server error (500), it repeats that error to every retry, so
  look in the Stripe Dashboard for what was made. And if you delete a product at Stripe
  and clear its `external_id`, an unchanged product gets the deleted id back: change a
  field, such as its metadata, before you sync.

## [0.16.1] - 2026-12-28

**If you have tiered prices, or prices where the customer chooses the amount:** until
now every sync replaced those prices at Stripe. You may find archived copies there, and
subscriptions on older copies keep running on them.

### Fixed

- **A Stripe error no longer makes a second price.** `syncPrice` took every error as
  "Stripe does not have this price" and created another one: after a timeout, a rate
  limit, a wrong key, or when a later update failed. Now it creates a price again only
  when Stripe says it does not exist (`resource_missing`). Any other error is thrown, and `external_id` stays
  as it was.

  What to do: usually nothing. A `SyncProductToStripe` job that hits such an error now
  fails, and runs again if your queue has retries. If you call `syncPrice` yourself, be
  ready for Stripe's exception and sync again.

  To find second prices that were already made, list the active ones that share a
  `price_id`. This only reads:

  ```php
  $active = [];
  $prices = Laravel\Cashier\Cashier::stripe()->prices->all(['active' => true, 'limit' => 100]);
  foreach ($prices->autoPagingIterator() as $price) {
      $active[$price->metadata['price_id'] ?? ''][] = $price->id;
  }
  unset($active['']); // prices this package did not make
  $duplicates = array_filter($active, fn (array $ids) => count($ids) > 1);
  ```

  Per `price_id`, the price in your own `external_id` is the current one. Look at the
  subscriptions on the others before you archive them in Stripe: a customer on an
  old price keeps paying it.
- **A tiered price is no longer replaced on every sync.** Stripe leaves the tiers out
  of its answer unless they are asked for, and returns them in another form, so they
  always looked changed: each sync archived the price and made a new one. The same
  happened to a price where the customer chooses the amount. Nothing to do. The
  archived copies can stay.
- **A removed description is now removed at Stripe too.** It was left out of the
  update, so Stripe kept the old one. Usually nothing to do. If somebody typed a
  description only in Stripe's dashboard, put it in your app before the next sync, which
  clears it otherwise.
- **An emptied unit label or image list is now cleared at Stripe too.** Only an empty
  string or an empty list clears it. `null` means your app does not manage the field, and
  what Stripe has stays. Nothing to do if you store `null`. If you store an empty value and
  keep the real one only in Stripe's dashboard, store `null` instead. A statement
  descriptor cannot be cleared at Stripe.
- **A price switched between recurring and one-time is now replaced at Stripe,** like any
  other change of pricing. Switching to one-time was never noticed, and switching to
  recurring read a value that was not there. Usually nothing to do. A price you
  switched earlier is replaced on its next sync.
- **A one-time price is created without `type`.** Stripe's API has no such parameter; a
  price without `recurring` is one-time. Nothing to do. If creating a one-time price
  failed, sync it again.
- **A price created without a `type` is synced as recurring,** which is what the database
  stores. Syncing the model straight after creating it sent a one-time price. Usually
  nothing to do. If you create prices without a `type`, sync them once more: one that is
  one-time at Stripe is then replaced by a recurring one.
- **A product or price created without `active` is synced as active,** which is what the
  database stores. Syncing the model straight after creating it sent an empty value.
  Nothing to do.

## [0.16.0] - 2026-12-28

**If you sell in Ugandan shillings (UGX), check your prices before you upgrade.
If you have no UGX prices, do nothing.**

Stripe takes UGX amounts with two decimals that are always 00: 5 UGX is `500`
([special cases](https://docs.stripe.com/currencies#special-cases)). This package
treated UGX as a currency without decimals. So a price stored as `5000` to mean
5,000 UGX has been charging 50 UGX. Upgrading does not change the stored number or
what Stripe charges for it, but the same price now also reads as 50 UGX.

To list them (this only reads):

```php
LaravelCatalog\Models\Price::query()
    ->whereRaw('UPPER(currency) = ?', ['UGX'])
    ->get(['id', 'product_id', 'unit_amount', 'tiers', 'custom_unit_amount', 'external_id']);
```

Each of them charges its amount divided by 100. Compare that with the price you meant:

- If they match, leave the price alone.
- If you meant 100 times more, multiply the amount by 100, once, and sync the
  product. Do the same for amounts in its tiers or custom amount. A Stripe price
  cannot be edited, so the sync archives the old one and creates a new one.
  Subscriptions already running stay on the old price until you move them.
- An amount that is not a multiple of 100 is wrong either way: UGX has no fractions.

There is no migration, because only you know which amount was meant.

### Fixed

- **BREAKING for UGX:** `Money::currencyExponent('UGX')` is now `2`, not `0`, and UGX
  is no longer in `Money::ZERO_DECIMAL_CURRENCIES`.
  `Money::toMinorUnits('5000', Money::currencyExponent('UGX'))` is `500000`, and
  `Money::formatMinorUnits(5000, Money::currencyExponent('UGX'))` is `"50.00"`.
  If you multiply UGX amounts by 100 yourself to correct for the old answer, stop
  when you upgrade.

### Added

- `Money::toMinorUnitsFor('5000', 'UGX')` converts an amount in a named currency. It refuses
  a fraction the currency cannot have, such as `5.50` UGX, ISK or JPY, with
  `MoneyPrecisionException`. `Money::toMinorUnits()` takes only a number of decimals, so it cannot
  tell UGX from USD and accepts `5.50`. `Money::WHOLE_UNIT_CURRENCIES` lists ISK
  and UGX. Nothing to do; use it where you convert what a person typed.

### Changed

- Tests: the fancy-conformance pin moved to 0.74.0, which has eight new rows for UGX,
  ISK, HUF and TWD (dev-only). Nothing to do.

## [0.15.0] - 2026-12-28

No migration, and nothing to change in your code unless an entry says so.

### Fixed

- `$product->productFeatures()->attach()` and `->sync()` (and
  `$feature->products()`) failed with `NOT NULL constraint failed:
  product_feature_configs.id`. The row now gets its ULID from a new pivot model,
  `LaravelCatalog\Models\ProductFeatureConfig`. An `id` you pass yourself is still
  used, so a workaround keeps working and can be removed.
- `isOutOfSync()` could stay `true` after a successful `SyncProductToStripe` job,
  when the save fell in the next second. Recording a sync no longer changes
  `updated_at` on the product or its prices. If you used `updated_at` to see when
  a product was last synced, read `last_synced_at`.
- A product or price edited while `SyncProductToStripe` was running was marked as
  synced although Stripe never got the edit. It now stays out of sync until the
  next sync.
- Nested product and price metadata, such as the documented `storefront.plan.*`,
  was sent to Stripe as nested fields, which Stripe does not accept. Each nested
  value is now sent as one JSON string under its top-level key. Metadata in your
  own database is unchanged. If you read this metadata from Stripe, decode the JSON.
- Metadata over Stripe's limits (50 keys, 40-character keys, 500-character
  values, no square brackets in keys) is refused with a `StripeMetadataException`
  that names the key, before that product or price is sent. If you catch Stripe's
  `ApiErrorException` for this case, catch the new exception too.
- A number with decimals inside metadata now reaches Stripe as the same text the
  Node and Python packages send, whatever PHP's `serialize_precision` is: `5.0` as
  `5`, `0.00001` rather than `1.0e-5`. Nothing to do unless you compare that
  text on Stripe.
- Docs: the README, the Boost guide and the config file said that
  `auto_sync_stripe`, `queue_connection` and `broadcast_channel` do something.
  Nothing in this package reads them. The docs now say so and show how to dispatch
  `SyncProductToStripe`. The settings stay in the config file and behave as
  before. If you relied on `auto_sync_stripe`, your products were not being
  synced: dispatch the job where you save them.
- Docs: the Boost guide named `Catalog` methods that do not exist
  (`createProduct`, `createPrice`, `createCheckoutSession`, `syncAllProducts`,
  `queueSyncProduct`), and a `product()` method that Cashier's subscription does
  not have. It now shows the real calls. If an agent wrote code from it, check for
  those names.
- A class extending `Product` or `ProductFeature` looked for foreign keys named
  after itself, such as `my_product_id`. `prices()`, `activePrices()`,
  `productFeatures()` and `products()` now always use `product_id` and
  `product_feature_id`. If you overrode these relations only to name the keys,
  you can remove the overrides.

### Changed

- Tests: the fancy-conformance pin moved from 0.71.0 to 0.72.0 (dev-only). No runtime change; nothing to do.
- Tests: the fancy-conformance pin moved from 0.70.0 to 0.71.0 (dev-only). No runtime change; nothing to do.

## [0.14.0] - 2026-12-26

### Added

- **Exact money conversion** in `LaravelCatalog\Money`:
  `Money::toMinorUnits('19.99', 2)` is `1999`, `Money::formatMinorUnits(1999, 2)`
  is `'19.99'`, `Money::lineTotal($unitAmount, $quantity)`, and
  `Money::currencyExponent('JPY')` is `0`. No float is involved, so
  `(int) (19.99 * 100) = 1998` cannot happen. Input it cannot convert exactly is
  refused: a float, text that is not a plain decimal, a result past
  `PHP_INT_MAX`, or more decimals than the currency has
  (`MoneyPrecisionException`). New classes; nothing to do unless you convert
  prices by hand, in which case use these instead.
- Tests: the shared `shared/money-minor-units` suite from `fancy-conformance`,
  a new dev dependency. The Node and Python versions run the same 26 rows.

### Changed

- Tests: the fancy-conformance pin moved from 0.69.0 to 0.70.0 (dev-only). No runtime change; nothing to do.
- Dropped the unused `pestphp/pest-plugin-laravel` dev dependency. No test
  called its helpers, and its last release (2026-07-29) is past the org's
  third-party freshness bar. Dev-only: nothing a consumer installs changes.
  **Consumer action: none.**
- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- Tests: the Feature suite boots a first-party Laravel kernel (`tests/TestCase.php`) instead of `orchestra/testbench`, which is removed from `require-dev`; Pest moves to `^5.0`, and `composer test` now runs it. The migration helpers call `Artisan::call()` rather than a mocked console. Same 29 tests, same 116 assertions. No runtime change; nothing to do.

## 0.13.0 - 2026-08-19

**Two migrations, and they run against live billing data.** Back up your
`prices` and `products` tables (and `feature_usages`, if you also run
`laravel-fms` 0.11.0) before `php artisan migrate`. Both migrations are strict
widenings, so nothing existing can be lost on the way up; the rollbacks refuse
rather than truncate.

Rationale and the operator procedure: `.ai/plans/fancy-commerce-gating-rulings.md`.

### Fixed

- **A tiered price could not be stored at all**, in a package that models
  `tiers`, `tiers_mode` and `custom_unit_amount`, sends them to Stripe and
  compares them on the way back. Two separate reasons, both fixed here:

  1. **`prices.unit_amount` was `unsignedInteger` NOT NULL.** Stripe sets *no*
     unit amount on a `tiered` or `custom_unit_amount` price — the tiers carry
     the money — so one had to be invented, and then sent to Stripe alongside
     `tiers`, which is an API error at best and a per-unit charge instead of a
     tiered one if it is not.

     It is now **nullable `unsignedBigInteger`**. `unit_amount` is omitted from
     the Stripe payload entirely when null, on both the create and the compare
     path. Bigint because the old ceiling was 4,294,967,295 minor units — about
     **$42.9M**, and far less in a zero-decimal currency (JPY 4.29bn is roughly
     $28M). It stays UNSIGNED: Stripe rejects a negative unit amount, and a
     credit is a coupon or a credit note.

  2. **Eight columns the models declare were never created by any migration** —
     `billing_scheme`, `tiers`, `tiers_mode`, `transform_quantity`,
     `custom_unit_amount`, `pricing_model`, `nickname` and `last_synced_at` on
     `prices`, plus `last_synced_at` on `products`. All are in `$fillable`, six
     are cast, and `StripeCatalogService::syncPrice()` branches on three. With
     no column behind them, writing threw and reading returned null forever — so
     `$price->billing_scheme` was always null, the `'tiered'` branch could never
     fire, and **the entire advanced-pricing feature set was dead code.**

     This is the same defect as `lookup_key` (#4, fixed in 0.11.0), seven more
     times, and it is why fixing `unit_amount` alone would not have been enough.

  **What to do:** back up, then `php artisan migrate`. Nothing is backfilled and
  no existing behaviour changes — an existing per-unit price reads
  `billing_scheme = null`, which is the same null its model attribute returned
  before. **If you type `unit_amount` anywhere**, note that
  `Price::amountCents()` now returns `?int`; a tiered price has no amount.

  **Rolling back:** `migrate:rollback` restores `NOT NULL` only when no price is
  null and none exceeds the old ceiling. Otherwise it throws and names the rows,
  because writing 0 over a tiered price's null would turn it into a free one.

- **`pricingChanged` compared unit amounts with `!==`.** Prices are immutable,
  so "changed" means archive the live price and create a replacement — a churned
  price id and orphaned references, silently. The two sides come from different
  places: Stripe's SDK returns an int, this side may hold a numeric string
  depending on driver and cast, and `"1999" !== 1999`. Amounts are now compared
  through `sameAmount()`, which normalises to an integer and keeps `null`
  distinct from `0` — one means "the tiers carry the money", the other means
  free.

  Same class of fix as the key-order comparison in 0.12.0, on a scalar.

## 0.12.0 - 2026-08-18

### Fixed

- **Key order was treated as a pricing change, archiving live prices for
  nothing.** `transform_quantity` and `custom_unit_amount` were compared with
  `json_encode`. Both are maps, and the two sides come from different places -
  Stripe returns its own key order, this package builds its own - so identical
  pricing compared unequal. Prices are immutable, so "changed" means archive the
  old price and create a replacement: a churned price id, anything referencing
  the old one orphaned, and nothing reporting it.

  Both are now compared without regard to key order. `tiers` deliberately stays
  order-sensitive, because it is a list and its order is part of the meaning.

  The Node twin had the identical defect and is fixed in its 0.5.0.

### Changed

- `tests/Unit` is now collected by the suite. The directory existed and no
  testsuite included it, so anything placed there ran nowhere and reported green.


## [0.11.0] — 2026-08-07

### Added

- **`LaravelCatalog\LiveContract`** — the PHP half of the catalog's Live
  Contract. Declares which broadcast events this package emits and which client
  query keys each one invalidates, matching `catalogLive` in
  `@particle-academy/fancy-catalog`.

  A parity test on each side asserts the two lists match. That test is the
  point: drift between a mirror pair is silent, because a renamed event does not
  throw — the browser listens for a name nobody broadcasts, the cache is never
  invalidated, and the UI quietly stops updating.

  **What you must do:** nothing. The constant is additive and nothing reads it
  unless a host wires it up.


## [0.10.0] — 2026-08-07

### Changed

- **BREAKING — PHP 8.2 is no longer supported.** `require.php` moves from `^8.2` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.2, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- **BREAKING — Laravel 11 and 12 are no longer supported.** The framework requirement narrows from `^11.0|^12.0|^13.0` to `^13.0`.

  **What you must do:** on Laravel 13, nothing. On 11 or 12, stay on the previous release until you upgrade the framework.

- CI now tests PHP 8.4 with Laravel 13 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.


## [0.9.5] — 2026-07-31

### Fixed

- **The `add_lookup_key_to_catalog_tables` migration now reads
  `config('catalog.tables.*')` instead of naming `products` / `prices`
  literally.** Shipped that way in 0.9.4, it broke `migrate:fresh` outright for
  every install that renames or prefixes the catalog tables — the documented,
  supported configuration that every other migration in this package already
  honoured.

  **What you must do:**

  - **Default table names (`products` / `prices`) — nothing.** The migration
    resolves to exactly the same names it used before.
  - **Prefixed or renamed tables — upgrade and run `php artisan migrate`.** The
    0.9.4 run failed before recording itself, so the migration is still pending
    and applies cleanly against your real tables. If you held back at 0.9.1
    because of this, 0.9.4's laravel-fms range widening (and with it
    laravel-fms 0.8.0) is now reachable.
  - **Prefixed tables *and* MySQL — check your own `products` table for a stray
    `lookup_key`.** MySQL does not roll DDL back, so the first half of the
    broken migration committed: the column and its unique index landed on
    whatever unprefixed `products` table you had — very likely your
    application's own, which is the reason to prefix in the first place. Drop
    the index and the column if you find them. Postgres and SQLite rolled the
    whole migration back, so there is nothing to clean up there.

  Reported in [#7](https://github.com/Particle-Academy/laravel-catalog/issues/7).

- **The migration self-skips instead of failing when there is nothing to do.**
  The create migrations already defer to the consumer when a foreign-key target
  is missing at apply time, so a catalog table can legitimately be absent when
  this one runs — and `Schema::table()` on a missing table is a hard error, not
  the no-op that case calls for. It now skips a missing table and a column that
  is already present, matching the self-skip the rest of the package documents.

- **Rollback drops the right index on a prefixed install.** `down()` derived the
  unique index name from the literal table name, so it looked for
  `products_lookup_key_unique` where Laravel had created
  `catalog_products_lookup_key_unique`. It now derives it from the resolved name.

### Added

- **A test suite.** The package shipped none, which is why a hardcoded table
  name reached a release. `composer install && vendor/bin/pest` covers the
  migrations, and CI now runs it on every push and PR.

  The migration tests run against **non-default** table names on purpose: a
  migration test that only exercises the defaults passes whether or not the
  config is ever read, and would have passed against the 0.9.4 bug. Eight of the
  nine fail against the pre-fix migration, with the reporter's exact error.

### Documentation

- **Added "Fulfilling Payments".** The checkout docs ended at the redirect to
  Stripe, and nothing in the README or this changelog mentioned webhooks — so
  the obvious reading was that `successUrl` means paid. It does not: a customer
  who pays and closes the tab never reaches it, and reaching it does not mean
  the payment cleared. Following the docs literally shipped either unfulfilled
  paid orders or free product, and neither raises an error.

  The new section documents what was already true but undiscoverable: this
  package depends on Cashier, which already serves a signed `POST /stripe/webhook`
  and dispatches `WebhookReceived` for every payload type — so one-time
  fulfilment is a listener, not a route and signature check of your own. It also
  covers the three things that are easy to get wrong: checking `payment_status`
  rather than a `complete` session status, putting your own id in the checkout
  `metadata` (the `metadata:` parameter existed but no example used it), and
  making fulfilment idempotent against Stripe's retries and the redirect race.

  Reported from an integration that hit all three.

## [0.9.4] — 2026-07-28

### Changed

- Widened the `particle-academy/laravel-fms` requirement from `^0.2|…|^0.8` to `>=0.2 <2.0`, so a sibling
  minor release is an upgrade and not a resolver conflict. **No action needed** —
  widening a range only adds candidates; the version you have today still resolves.

  A caret on a `0.x` range locks the MINOR, so every one of these pinned a
  sibling at whatever it happened to be on the day it was written, and each
  sibling release then read as a conflict to Composer/npm rather than an
  upgrade. Nothing in this package was using an API the newer minors removed
  — the range was the whole problem.

## [0.9.3] — 2026-07-27

### Changed

- **Allow `particle-academy/laravel-fms` `^0.8`.** 0.8.0 corrects the `usage` /
  `remaining` callback signature to `($user, $context)`. This package defines no
  such callbacks, so the change does not reach it — but the old ceiling would
  have made 0.8.0 unreachable for anyone installing both.

## [0.9.2] — 2026-07-27

### Fixed

- **`lookup_key` was used everywhere and never existed as a column.** It was in
  `$fillable` on Product and Price, cast on Product, exposed through a
  `lookupKey()` accessor, and read during Stripe sync — and no migration created
  it on either table.

  Two failure modes, and the second is the one that mattered:

  1. `Product::create([... 'lookup_key' => 'x'])` threw — no such column.
  2. **Reading failed silently.** `lookupKey()` returned null forever, so every
     synced product wrote `product_lookup_key => null` into its Stripe metadata.
     Nothing errored; the metadata was quietly useless.

  Reported by
  [GuardCard.net](https://github.com/Particle-Academy/laravel-catalog/issues/4),
  who hit it integrating catalog + fms.

  **What you have to do: nothing.** Run `php artisan migrate`. The column is
  nullable and NULLs do not collide in a unique index on any supported driver,
  so existing rows are untouched and there is nothing to backfill.

- **Price lookup keys never reached Stripe's own `lookup_key` field.** The value
  was written into Stripe *metadata* only. Stripe Prices support `lookup_key`
  natively, and `prices.list(lookup_keys: [...])` reads only the real field — so
  the one thing a lookup key is for did not work, even once the column existed.

  Prices are immutable, so this package archives a price and creates a
  replacement whenever the amount or interval changes. The replacement now
  carries `transfer_lookup_key`, without which that create fails with
  *"lookup key already exists"* the first time anyone changes the price of
  something that has a key. **Fixing the column alone would have introduced that
  failure**, which is why both land together.

  Changing *only* the lookup key leaves pricing untouched and so takes the
  metadata-update path; that path now sends the key too, instead of saving it
  locally and never transmitting it.

### Added

- **This changelog.** The package had none.

### Notes

`lookup_key` is not a second `external_id`, and the two are close to opposites:

| | |
|---|---|
| `external_id` | **Stripe's** opaque id (`prod_…` / `price_…`), assigned by Stripe and saved back after a sync. |
| `lookup_key` | **Yours** — a stable, human-readable handle so application code says `pro-monthly` rather than a ULID or a Stripe id that changes. |

That distinction is what makes it load-bearing: a price change mints a new Stripe
id, and the lookup key is the thing that survives the swap.
