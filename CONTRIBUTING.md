# Contributing to particle-academy/laravel-catalog

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

## Setup and tests

```bash
composer install
vendor/bin/pest
```

Tests are Pest, under `tests/Feature` and `tests/Unit` (`phpunit.xml` defines
both suites). The migration tests run against prefixed `catalog_*` table names,
not the defaults, so a change to the migrations or to `catalog.tables` is
covered for a prefixed install.

## Layout

`src/` holds the models (`Product`, `Price`, `ProductFeature`), the services
(`StripeCatalogService`, `StripeCheckoutService`), the `SyncProductToStripe`
job, the `ProductSyncedToStripe` event, the `Catalog` facade, `CatalogManager`
and `CatalogServiceProvider`. Migrations, factories and seeders are under
`database/`; the config is `config/catalog.php`.

## Shared fixtures

`src/Money.php` runs the `shared/money-minor-units` rows from `fancy-conformance`
in `tests/Unit/MoneyTest.php`; the Node and Python versions run the same rows.
Its refusals are tested there too, because a table of return values cannot
express them. The suite version is pinned by `PINNED_SUITE_VERSION`: move it with
the `require-dev` range.

## Stripe in tests

`tests/FakeStripeHttp.php` replaces the Stripe SDK's HTTP client, so a test sees
the request the real SDK would send and can edit a row while it is in flight.

## Traps

- **Name every foreign key on a relation.** `Product`, `Price` and
  `ProductFeature` are meant to be extended, and Laravel names a guessed key
  after the subclass.
- **Recording a sync must not move `updated_at`,** and must not stamp a row that
  changed during the job. Times have whole-second precision, so the job compares
  the row's contents, not its timestamps.
- **`src/StripeMetadata.php` and `stripeMetadata` in `fancy-catalog-js` give the
  same strings,** and so does `stripe_metadata.py` in `fancy-catalog-py`. Change
  them together. `tests/fixtures/stripe-metadata-strings.json` is the same file
  in all three.
- **Docs may only name `Catalog::` methods that exist.** `DocsTest` checks it.

## Changelog

Update `CHANGELOG.md` (`[Unreleased]`) in the same commit as the change.
