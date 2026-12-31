# Laravel Catalog Package

[![Fancified](art/fancified.svg)](https://particle.academy)

[![Powered by Tynn](https://img.shields.io/endpoint?url=https%3A%2F%2Ftynn.ai%2Fo%2Fparticle-academy%2Flaravel-catalog%2Fbadge.json)](https://tynn.ai/o/particle-academy/laravel-catalog)

A Laravel package for managing Stripe catalog (Products and Prices) via a facade API. Built for apps that bring their own UI.

> **Important**: Every Product must have at least one Price before it can be synced to Stripe. Plans are Products with recurring Prices - there is no separate Plan model.

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/laravel-catalog/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Core Concepts](#core-concepts)
  - [Products, Plans, and Prices](#products-plans-and-prices)
  - [Price Requirements](#price-requirements)
- [Usage](#usage)
  - [Using the Catalog Facade](#using-the-catalog-facade)
  - [Creating Products](#creating-products)
  - [Creating Prices](#creating-prices)
  - [Working with Plans](#working-with-plans)
  - [Syncing to Stripe](#syncing-to-stripe)
  - [Creating Checkout Sessions](#creating-checkout-sessions)
  - [Fulfilling Payments](#fulfilling-payments)
- [Building an Admin UI](#building-an-admin-ui)
- [Integration with FMS](#integration-with-fms)
- [Testing](#testing)
- [Common Patterns](#common-patterns)

## Features

- **Product Management**: Create, edit, and manage Stripe products with full CRUD operations
- **Price Management**: Manage recurring (subscription) and one-time prices for products
- **Plans Support**: Plans are simply Products with recurring Prices - no separate model needed
- **Stripe Sync**: Sync products and prices to Stripe when you call it, directly or on a queue
- **Facade API**: Complete programmatic access via `Catalog` facade - bring your own UI
- **Product Features**: Support for product features and feature configurations via FMS integration
- **Checkout Integration**: Ready-to-use Stripe Checkout session creation for subscriptions and one-time payments
- **Queue Support**: Background sync jobs for better performance
- **Event Broadcasting**: Real-time sync status updates via Laravel Broadcasting
- **Soft Deletes**: Products and Prices use soft deletes to preserve financial history
- **Metadata Support**: Flexible metadata storage for custom product configurations
- **Storefront Configuration**: Built-in support for storefront plan visibility and recommendations

## Requirements

- Laravel 13+
- PHP 8.4+
- Laravel Cashier ^15.0 or ^16.0
- Stripe PHP SDK ^13.0, ^16.0, or ^17.0

## Installation

### Step 1: Install via Composer

```bash
composer require particle-academy/laravel-catalog
```

The package will auto-discover and register its service provider.

### Step 2: Publish Configuration (Optional)

```bash
php artisan vendor:publish --tag=catalog-config
```

This creates `config/catalog.php` where you can customize:
- **Table names** (see [Custom table names](#custom-table-names) below)
- Whether the package loads Cashier's migrations

It also lists three settings that have no effect yet; see
[Configuration File](#configuration-file).

### Step 3: Run Migrations

The package auto-loads its own four migrations:

```bash
php artisan migrate
```

- **Catalog migrations** (auto-loaded):
  - `create_products_table` - Products table with Stripe sync fields
  - `create_prices_table` - Prices table for recurring and one-time pricing
  - `create_product_features_table` - Product features table
  - `create_product_feature_configs_table` - Product-feature pivot table
  - `add_lookup_key_to_catalog_tables` - `lookup_key` on products + prices

**Cashier migrations are NOT auto-loaded.** Catalog depends on Cashier,
but auto-registering Cashier's `create_subscriptions_table` would be fatal
for a host app that already owns a `subscriptions` table. You decide who
owns those tables:

- **Greenfield Cashier app** — let Catalog load them:
  `CATALOG_LOAD_CASHIER_MIGRATIONS=true` (or set
  `catalog.load_cashier_migrations` in `config/catalog.php`).
- **App with existing subscription infra** — leave it off (the default)
  and manage Cashier yourself if needed:
  `php artisan vendor:publish --tag=cashier-migrations`.

## Custom table names

Catalog's four table names are config-driven, so you don't have to fork
the package when your schema differs — e.g. your app already has its own
`products` table and you need catalog's prefixed as `catalog_products`.
Override any of them in `config/catalog.php`:

```php
'tables' => [
    'products'                => 'catalog_products',
    'prices'                  => 'catalog_prices',
    'product_features'        => 'catalog_product_features',
    'product_feature_configs' => 'catalog_product_feature_configs',
],
```

Both the models (`Product` / `Price` / `ProductFeature`, including the
`product_feature_configs` pivot relationship) and **every** migration the
package ships read these values, so models, relationships, Stripe sync,
and schema all stay in sync from a single change.

The migrations also **self-skip** (no error) when there is nothing to do
— the target table already exists, a foreign-key target table is absent
at apply time, or an added column is already there. So they can sit early
in your chronological migration order and you can build the real tables
later in your own migration if you prefer. (Same shape as `laravel-fms`
v0.7.0's `fms.tables` block.)

A prefixed install is covered by the test suite: the migration tests run
against `catalog_*` names, not the defaults.

## Configuration

### Environment Variables

Add these to your `.env` file:

```env
# Stripe Configuration (via Laravel Cashier)
STRIPE_KEY=your_stripe_key
STRIPE_SECRET=your_stripe_secret
```

### Configuration File

After publishing, edit `config/catalog.php`:

```php
return [
    // Let this package load Cashier's migrations
    'load_cashier_migrations' => env('CATALOG_LOAD_CASHIER_MIGRATIONS', false),

    // Table names: see "Custom table names" above
    'tables' => [
        'products' => 'products',
        'prices' => 'prices',
        'product_features' => 'product_features',
        'product_feature_configs' => 'product_feature_configs',
    ],
];
```

Nothing in this package reads these three settings today, so changing them has
no effect:

| Setting | What happens instead |
|---|---|
| `auto_sync_stripe` | Saving a product or price never syncs it. [Dispatch the job yourself](#syncing-when-a-product-is-saved). |
| `queue_connection` | The job runs on your app's default connection, unless you choose one when you dispatch it. |
| `broadcast_channel` | The sync event always uses the private channel `admin.products`. |

## Core Concepts

### Products, Plans, and Prices

- **Products**: Containers that hold pricing information. Can represent subscription plans, one-time purchases, or add-ons.
- **Plans**: Products with recurring Prices. There is no separate "Plan" model. A plan is a Product that:
  - Has at least one recurring Price (`type = 'recurring'`)
  - Is optionally marked for storefront display (`metadata->storefront->plan->show = true`)
- **Prices**: Define the actual pricing (amount, currency, interval). Every Product **must** have at least one Price.

### Price Requirements

**Critical**: Products cannot be synced to Stripe without at least one Price. Always create a Price when creating a Product:

```php
// ❌ WRONG - Product without Price
$product = Product::create(['name' => 'My Product']);
Catalog::syncProduct($product); // Will fail or create incomplete Stripe product

// ✅ CORRECT - Product with Price
$product = Product::create(['name' => 'My Product']);
Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2900,
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'month',
]);
Catalog::syncProductAndPrices($product); // Success!
```

### Tiered and custom-amount prices (v0.13.0+)

`unit_amount` is **nullable**, because Stripe sets none on a `tiered` or
`custom_unit_amount` price — the tiers carry the money. It is omitted from the
Stripe payload entirely when null.

```php
Price::create([
    'product_id' => $product->id,
    'unit_amount' => null,          // the tiers below carry it
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'month',
    'billing_scheme' => 'tiered',
    'tiers_mode' => 'graduated',
    'tiers' => [
        ['up_to' => 1000, 'unit_amount' => 0],   // first 1,000 included
        ['up_to' => 'inf', 'unit_amount' => 1],  // then 1 cent each, unbounded
    ],
]);
```

That last shape is the answer to "first N included, then priced per unit,
forever": it is a **pricing** question and belongs on the Price. The entitlement
side (`laravel-fms`'s `overage_limit`) is a *ceiling* and deliberately has no
unbounded mode.

`Price::amountCents()` returns `?int` from 0.13.0 — a tiered price has no
amount. Amounts are always whole minor units, never a float: "cents" in these
names is a misnomer kept for compatibility, since JPY has no cent and KWD has
three decimal places. Icelandic króna and Ugandan shillings have no fractions, but
Stripe takes their amounts with two decimals: 5 UGX is `500`. Convert what a person
typed with `Money::toMinorUnitsFor('5000', 'UGX')`, which knows this for each currency.

## Usage

### Using the Catalog Facade

All catalog functionality is accessible via the `Catalog` facade, making it easy to use without the UI:

```php
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

// Sync a product to Stripe (requires at least one Price)
$product = Product::with('prices')->find('product-id');
if ($product->prices->isEmpty()) {
    throw new \Exception('Product must have at least one Price before syncing.');
}
Catalog::syncProduct($product);

// Sync a price to Stripe
$price = Price::find('price-id');
Catalog::syncPrice($price);

// Sync product and all its prices (recommended)
Catalog::syncProductAndPrices($product);

// Test Stripe connection
$result = Catalog::testConnection();
// Returns: ['success' => true, 'message' => 'Connection successful']

// Create checkout session for subscription
$checkout = Catalog::subscriptionCheckout(
    owner: $user,
    price: $price, // Must be a recurring price
    successUrl: route('subscriptions.success'),
    cancelUrl: route('subscriptions.cancel'),
    metadata: ['source' => 'admin_panel'] // Optional
);

// Create checkout session for one-time payment
$checkout = Catalog::oneTimeCheckout(
    owner: $user,
    price: $price, // Must be a one-time price
    quantity: 1,
    successUrl: route('payments.success'),
    cancelUrl: route('payments.cancel'),
    metadata: [] // Optional
);

// Get checkout URLs directly (convenience methods)
$url = Catalog::getSubscriptionCheckoutUrl($user, $price, $successUrl, $cancelUrl);
$url = Catalog::getOneTimeCheckoutUrl($user, $price, 1, $successUrl, $cancelUrl);

// Access services directly if needed
Catalog::catalogService()->testConnection();
Catalog::checkoutService()->oneTimeCheckout(...);
```

### Important Notes

- **Products Must Have Prices**: A Product cannot be synced to Stripe without at least one Price. Always create a Price when creating a Product.
- **Plans are Products**: There is no separate "Plan" model. Plans are Products with recurring Prices and storefront metadata.
- **Price Types**: Prices can be `recurring` (subscriptions) or `one_time` (one-time purchases).
- **Sync Before Checkout**: Always ensure Products/Prices are synced to Stripe before creating checkout sessions.

> For detailed explanations of Products, Plans, and Prices, see [Core Concepts](#core-concepts) above.

### Creating Products

```php
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

// Create a product (plan)
$product = Product::create([
    'name' => 'Pro Plan',
    'description' => 'Perfect for growing teams',
    'active' => true,
    'order' => 1,
    'metadata' => [
        'storefront' => [
            'plan' => [
                'show' => true,        // Show on storefront
                'recommended' => true,  // Mark as recommended
            ],
        ],
    ],
]);

// IMPORTANT: Create at least one Price for the Product
// Recurring monthly price (makes this a "plan")
$monthlyPrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2900, // $29.00 in cents
    'currency' => 'USD',
    'recurring_interval' => 'month',
    'recurring_interval_count' => 1,
    'type' => Price::TYPE_RECURRING,
    'active' => true,
]);

// You can add multiple prices to the same product
// Yearly price (same product, different billing interval)
$yearlyPrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 29000, // $290.00 in cents (save $58/year)
    'currency' => 'USD',
    'recurring_interval' => 'year',
    'recurring_interval_count' => 1,
    'type' => Price::TYPE_RECURRING,
    'active' => true,
]);
```

### Creating Prices

```php
use LaravelCatalog\Models\Price;

// Recurring monthly price (for subscription plans)
$monthlyPrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2900, // $29.00 in cents
    'currency' => 'USD',
    'recurring_interval' => 'month',
    'recurring_interval_count' => 1,
    'recurring_trial_period_days' => 14, // Optional trial period
    'type' => Price::TYPE_RECURRING,
    'active' => true,
]);

// Recurring yearly price
$yearlyPrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 29000, // $290.00 in cents
    'currency' => 'USD',
    'recurring_interval' => 'year',
    'recurring_interval_count' => 1,
    'type' => Price::TYPE_RECURRING,
    'active' => true,
]);

// One-time price (for add-ons or one-time purchases)
$oneTimePrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 9900, // $99.00 in cents
    'currency' => 'USD',
    'type' => Price::TYPE_ONE_TIME,
    'active' => true,
]);

// Using factory (recommended for tests)
$recurringPrice = Price::factory()
    ->for($product)
    ->create([
        'type' => Price::TYPE_RECURRING,
        'recurring_interval' => 'month',
    ]);

$oneTimePrice = Price::factory()
    ->for($product)
    ->oneTime()
    ->create([
        'unit_amount' => 9900,
    ]);
```

### Working with Plans

Since plans are Products with recurring Prices, you can query them like this:

```php
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

// Get all products that are plans (have recurring prices and are marked for storefront)
$plans = Product::whereHas('prices', function ($query) {
    $query->where('type', Price::TYPE_RECURRING);
})
->whereJsonContains('metadata->storefront->plan->show', true)
->with(['prices' => function ($query) {
    $query->where('type', Price::TYPE_RECURRING);
}])
->orderBy('order')
->get();

// Get the recommended plan
$recommendedPlan = Product::whereJsonContains('metadata->storefront->plan->recommended', true)
    ->with('prices')
    ->first();

// Check if a product is a plan
if ($product->isStorefrontPlan()) {
    // This is a plan shown on the storefront
}

// Get all recurring prices for a product (its plan options)
$planPrices = $product->prices()->where('type', Price::TYPE_RECURRING)->get();
```

### Syncing to Stripe

#### Manual Sync

```php
use LaravelCatalog\Jobs\SyncProductToStripe;

// Dispatch sync job
SyncProductToStripe::dispatch($product->id);

// Or sync directly
use LaravelCatalog\Services\StripeCatalogService;

$catalogService = app(StripeCatalogService::class);
$catalogService->syncProduct($product);
```

The job sets `last_synced_at` on the product and its prices, and
`$product->isOutOfSync()` reads it. A row edited while the job runs is not marked
as synced, so `isOutOfSync()` stays `true` until the next sync sends the edit.

When Stripe answers with an error, the sync throws Stripe's exception and
`external_id` stays as it was, so you can sync again. The one exception is a price
Stripe says does not exist: the sync creates it again.

Every create carries an idempotency key. Sync again within 24 hours, before you edit the row:
Stripe then returns what a lost create already made.

Syncing a product that is already on Stripe clears its description there when yours
is empty or `null`. `unit_label` and `images` are cleared only by an empty string and an
empty list; `null` leaves what Stripe has. Stripe has no way to clear a statement
descriptor.

#### Metadata on Stripe

Your database keeps `metadata` exactly as you wrote it, nested or not. Stripe
accepts only a flat list of strings, so its copy is written like this:

| In your app | On Stripe |
|---|---|
| `['tier' => 'gold']` | `tier` = `gold` |
| `['seats' => 5, 'beta' => true]` | `seats` = `5`, `beta` = `true` |
| `['storefront' => ['plan' => ['show' => true]]]` | `storefront` = `{"plan":{"show":true}}` |
| `['note' => null]` | not sent |

Stripe allows 50 keys (including the two or three this package adds), 40
characters in a key, 500 in a value, and no square brackets in a key. A product
or price over a limit is not sent: the sync throws `StripeMetadataException`,
which names the key. Nothing is shortened or dropped.

#### Syncing when a product is saved

The package does not sync on save, whatever `auto_sync_stripe` is set to.
Dispatch the job where your app saves the product or its prices:

```php
use LaravelCatalog\Jobs\SyncProductToStripe;

$product->update(['name' => 'Pro Plus']);

SyncProductToStripe::dispatch($product->id);

// On a connection and queue you choose
SyncProductToStripe::dispatch($product->id)
    ->onConnection('redis')
    ->onQueue('stripe');
```

Do not dispatch it from the model's `saved` or `updated` event. The job saves the
product and its prices too, so it would keep dispatching itself.

### Creating Checkout Sessions

#### Subscription Checkout

```php
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Price;
use App\Models\User;

$user = User::find(1);
$price = Price::find($priceId);

// Ensure price has been synced to Stripe first
if (!$price->stripePriceId()) {
    Catalog::syncProductAndPrices($price->product);
}

$checkout = Catalog::subscriptionCheckout(
    owner: $user,
    price: $price,
    successUrl: route('subscriptions.success'),
    cancelUrl: route('subscriptions.cancel'),
    metadata: ['source' => 'admin_panel']
);

// Redirect to Stripe Checkout
return redirect($checkout->asStripeCheckoutSession()->url);
```

#### One-Time Payment Checkout

```php
use LaravelCatalog\Facades\Catalog;

$checkout = Catalog::oneTimeCheckout(
    owner: $user,
    price: $oneTimePrice,
    quantity: 1,
    successUrl: route('payments.success'),
    cancelUrl: route('payments.cancel'),
);

return redirect($checkout->asStripeCheckoutSession()->url);
```

### Fulfilling Payments

> **`successUrl` is not proof of payment.** A customer who pays and closes the
> tab never reaches it, and reaching it does not mean the payment cleared.
> Granting access on the redirect alone gives some customers nothing they paid
> for, and gives others access they did not pay for. Neither failure raises an
> error.

Fulfilment belongs on the webhook. You do not need to build one: this package
depends on **Laravel Cashier**, which already registers a signed endpoint.

```
POST /stripe/webhook        (route name: cashier.webhook)
```

Cashier handles subscription lifecycle events itself, and dispatches
`WebhookReceived` for **every** payload type before doing so. One-time payments
are therefore a listener, not a controller, route and signature check of your
own.

#### 1. Put your own identifier in the checkout metadata

This is what lets you reconcile a payment without depending on the browser
coming back. Do it when you create the session:

```php
$order = Order::create([...]);   // your own record, still unpaid

$checkout = Catalog::oneTimeCheckout(
    owner: $user,
    price: $oneTimePrice,
    quantity: 1,
    successUrl: route('payments.success'),
    cancelUrl: route('payments.cancel'),
    metadata: ['order_id' => (string) $order->id],
);
```

#### 2. Listen for the completed session

```php
namespace App\Listeners;

use Laravel\Cashier\Events\WebhookReceived;

class FulfilOrder
{
    public function handle(WebhookReceived $event): void
    {
        if (($event->payload['type'] ?? null) !== 'checkout.session.completed') {
            return;
        }

        $session = $event->payload['data']['object'] ?? [];

        // Check payment_status, NOT $session['status'] === 'complete'.
        // A session can be complete and still unpaid — delayed payment
        // methods clear later, and some never clear at all.
        if (($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $orderId = $session['metadata']['order_id'] ?? null;

        if ($orderId === null) {
            return;   // Another product sold through the same Stripe account.
        }

        $order = Order::find($orderId);

        if ($order === null || $order->isPaid()) {
            return;   // Unknown, or already handled — see idempotency below.
        }

        $order->markPaid($session['id'] ?? null);
    }
}
```

Laravel discovers listeners in `app/Listeners` automatically. Confirm it is
wired with `php artisan event:list | grep WebhookReceived`.

#### 3. Configure Stripe

```dotenv
STRIPE_KEY=pk_test_...
STRIPE_SECRET=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

**Set `STRIPE_WEBHOOK_SECRET`.** Without it Cashier does not verify signatures,
and the endpoint will accept anything posted to it. Then point a Stripe webhook
at `/stripe/webhook` and subscribe to `checkout.session.completed`.

Test locally with the Stripe CLI:

```bash
stripe listen --forward-to localhost:8000/stripe/webhook
stripe trigger checkout.session.completed
```

#### When your app has its own subscriptions table

Cashier dispatches `WebhookReceived` first and then runs its own handler. For
subscription events, and when a customer is deleted, that handler looks up the
customer and writes to **Cashier's** `subscriptions` and `subscription_items`
tables. If your app keeps a `subscriptions` table of its own with other columns,
that write fails after your listener has run. Stripe then gets an error and sends
the event again.

Keep the signed endpoint and leave those handlers out. Turn Cashier's routes off
and register your own in a service provider:

```php
use App\Http\Controllers\StripeWebhookController;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Cashier;

public function register(): void
{
    Cashier::ignoreRoutes();
}

public function boot(): void
{
    // Outside the "web" group, so there is no CSRF check to exclude.
    Route::post('stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
        ->name('cashier.webhook');
}
```

The signature check stays, because it is in the constructor you inherit:

```php
namespace App\Http\Controllers;

use Laravel\Cashier\Http\Controllers\WebhookController;

class StripeWebhookController extends WebhookController
{
    // Your listener on WebhookReceived handles these. Cashier's tables do not exist here.
    protected function handleCustomerSubscriptionCreated(array $payload)
    {
        return $this->successMethod();
    }

    protected function handleCustomerSubscriptionUpdated(array $payload)
    {
        return $this->successMethod();
    }

    protected function handleCustomerSubscriptionDeleted(array $payload)
    {
        return $this->successMethod();
    }

    // Cashier also forgets the customer's stripe_id here. Do that in your listener.
    protected function handleCustomerDeleted(array $payload)
    {
        return $this->successMethod();
    }
}
```

`ignoreRoutes()` also removes Cashier's `cashier.payment` page. Register that
route yourself if you use it to confirm payments.

#### Fulfilment must be idempotent

Stripe **retries** deliveries, so the same event arrives more than once. If you
also fulfil on the `successUrl` redirect — reasonable, since it makes the happy
path instant — then the two race each other, and in practice they collide
often. Guard on your own record's state (the `$order->isPaid()` check above)
rather than assuming one delivery.

Do not let a fulfilment failure bubble out of the listener either: a non-2xx
response tells Stripe to redeliver, so a permanently failing order is retried
indefinitely. Log it and return.

### Using Factories in Tests

The package includes factories that are automatically available:

```php
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

// Create a product
$product = Product::factory()->create();

// Create a product with prices
$product = Product::factory()->create();
$price = Price::factory()->for($product)->create();

// Create a recurring price
$recurringPrice = Price::factory()
    ->for($product)
    ->create([
        'type' => Price::TYPE_RECURRING,
        'recurring_interval' => 'month',
    ]);

// Create a one-time price
$oneTimePrice = Price::factory()
    ->for($product)
    ->oneTime()
    ->create();
```

## Building an Admin UI

The package has no UI dependencies. Build your own admin interface using only the `Catalog` facade and Eloquent models.

### Key Principles

1. **Use the Catalog Facade**: All Stripe operations go through `LaravelCatalog\Facades\Catalog`
2. **Products Must Have Prices**: Always create at least one Price when creating a Product
3. **Plans are Products**: Filter Products with recurring Prices to get plans
4. **Sync Before Checkout**: Ensure Products/Prices are synced to Stripe before creating checkout sessions

### Example: Custom Admin Controller

```php
<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

class ProductsController extends Controller
{
    public function index()
    {
        $products = Product::with('prices')
            ->orderBy('order')
            ->paginate(20);
        
        return view('admin.products.index', compact('products'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'unit_amount' => 'required|integer|min:1', // Price amount in cents
            'currency' => 'required|string|size:3',
            'recurring_interval' => 'required_if:type,recurring|in:month,year,week,day',
            'type' => 'required|in:recurring,one_time',
        ]);

        // Create product
        $product = Product::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'active' => true,
        ]);

        // IMPORTANT: Create at least one price (required for Stripe sync)
        $price = Price::create([
            'product_id' => $product->id,
            'unit_amount' => $validated['unit_amount'],
            'currency' => $validated['currency'],
            'type' => $validated['type'],
            'recurring_interval' => $validated['type'] === 'recurring' 
                ? $validated['recurring_interval'] 
                : null,
            'recurring_interval_count' => $validated['type'] === 'recurring' ? 1 : null,
            'active' => true,
        ]);

        // Sync to Stripe
        Catalog::syncProductAndPrices($product);

        return redirect()->route('admin.products.index')
            ->with('success', 'Product created and synced to Stripe.');
    }

    public function sync(Product $product)
    {
        // Ensure product has at least one price
        if ($product->prices->isEmpty()) {
            return redirect()->back()
                ->with('error', 'Product must have at least one Price before syncing.');
        }

        try {
            Catalog::syncProductAndPrices($product);
            return redirect()->back()
                ->with('success', 'Product synced to Stripe successfully.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Sync failed: ' . $e->getMessage());
        }
    }
}
```

### Example: Plans Management

**Remember**: Plans are Products with recurring Prices. There is no separate Plan model.

```php
<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\Price;

class PlansController extends Controller
{
    public function index()
    {
        // Get all products that are plans (have recurring prices and marked for storefront)
        $plans = Product::whereHas('prices', function ($query) {
            $query->where('type', Price::TYPE_RECURRING);
        })
        ->whereJsonContains('metadata->storefront->plan->show', true)
        ->with(['prices' => function ($query) {
            $query->where('type', Price::TYPE_RECURRING);
        }])
        ->orderBy('order')
        ->get();
        
        return view('admin.plans.index', compact('plans'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'monthly_amount' => 'required|integer|min:1', // At least monthly price required
            'yearly_amount' => 'nullable|integer|min:1',
            'show_on_storefront' => 'boolean',
            'recommended' => 'boolean',
        ]);

        // Create product with plan metadata
        $metadata = [];
        if ($validated['show_on_storefront'] ?? false) {
            $metadata['storefront']['plan']['show'] = true;
            if ($validated['recommended'] ?? false) {
                $metadata['storefront']['plan']['recommended'] = true;
            }
        }

        $product = Product::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'metadata' => $metadata,
            'active' => true,
        ]);

        // IMPORTANT: Create at least one recurring price (required)
        Price::create([
            'product_id' => $product->id,
            'unit_amount' => $validated['monthly_amount'],
            'currency' => 'USD',
            'type' => Price::TYPE_RECURRING,
            'recurring_interval' => 'month',
            'recurring_interval_count' => 1,
            'active' => true,
        ]);

        // Create yearly price if provided (optional, same product)
        if (isset($validated['yearly_amount'])) {
            Price::create([
                'product_id' => $product->id,
                'unit_amount' => $validated['yearly_amount'],
                'currency' => 'USD',
                'type' => Price::TYPE_RECURRING,
                'recurring_interval' => 'year',
                'recurring_interval_count' => 1,
                'active' => true,
            ]);
        }

        // Sync to Stripe
        Catalog::syncProductAndPrices($product);

        return redirect()->route('admin.plans.index')
            ->with('success', 'Plan created and synced to Stripe.');
    }
}
```

### Example: Using FMS for Feature Management

```php
<?php

use ParticleAcademy\Fms\Facades\FMS;
use LaravelCatalog\Models\Product;

// Check if user can access a feature based on their subscription
if (FMS::canAccess('advanced-editing', $user)) {
    // User has access to advanced editing feature
}

// Get remaining quantity for resource features
$remaining = FMS::remaining('api-calls', $user);

// Check feature access in controller
public function edit(Product $product)
{
    if (!FMS::canAccess('edit-products', auth()->user())) {
        abort(403, 'You do not have permission to edit products.');
    }
    
    return view('admin.products.edit', compact('product'));
}
```

See the [FMS Integration](#integration-with-fms) section below for more details.

## Testing

The package includes comprehensive tests. Run them with:

```bash
php artisan test tests/Feature/Catalog/
```

### Test Setup

The package migrations are automatically loaded in tests. Ensure your test database is set up:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
```

## Package Structure

```
laravel-catalog/
├── src/
│   ├── Models/
│   │   ├── Product.php
│   │   ├── Price.php
│   │   └── ProductFeature.php
│   ├── Services/
│   │   ├── StripeCatalogService.php
│   │   └── StripeCheckoutService.php
│   ├── Jobs/
│   │   └── SyncProductToStripe.php
│   ├── Events/
│   │   └── ProductSyncedToStripe.php
│   ├── Facades/
│   │   └── Catalog.php
│   ├── CatalogManager.php
│   └── CatalogServiceProvider.php
├── database/
│   ├── migrations/
│   ├── factories/
│   └── seeders/
└── config/
    └── catalog.php
```

## Quick Start Guide

1. **Install the package**:
   ```bash
   composer require particle-academy/laravel-catalog
   ```

2. **Run migrations**:
   ```bash
   php artisan migrate
   ```

3. **Publish config** (optional):
   ```bash
   php artisan vendor:publish --tag=catalog-config
   ```

4. **Create your first product with price**:
   ```php
   use LaravelCatalog\Models\Product;
   use LaravelCatalog\Models\Price;
   use LaravelCatalog\Facades\Catalog;
   
   // Create product
   $product = Product::create([
       'name' => 'Pro Plan',
       'description' => 'Perfect for growing teams',
       'active' => true,
   ]);
   
   // IMPORTANT: Create at least one Price (required for Stripe sync)
   $price = Price::create([
       'product_id' => $product->id,
       'unit_amount' => 2900, // $29.00 in cents
       'currency' => 'USD',
       'type' => Price::TYPE_RECURRING,
       'recurring_interval' => 'month',
       'recurring_interval_count' => 1,
       'active' => true,
   ]);
   
   // Sync to Stripe
   Catalog::syncProductAndPrices($product);
   ```

5. **Build your own admin UI** (optional):

   Use the `Catalog` facade to build a custom admin interface. See [Building an Admin UI](#building-an-admin-ui) above.

## Integration with FMS

Laravel Catalog integrates seamlessly with the [Laravel Feature Management System (FMS)](https://github.com/Particle-Academy/laravel-feature-management-system) package for feature-based access control.

### Installing FMS

```bash
composer require particle-academy/laravel-fms
```

### How Integration Works

1. **Automatic Configuration**: When FMS is installed, Catalog automatically configures FMS to use Catalog's `ProductFeature` model.

2. **Product Features**: Products can have features attached via the `productFeatures()` relationship. These features are managed through the `ProductFeature` model.

3. **Feature Access Control**: Use FMS to check feature access based on user subscriptions:

```php
use ParticleAcademy\Fms\Facades\FMS;
use LaravelCatalog\Models\Product;

// Check if user has access to a feature
if (FMS::canAccess('advanced-editing', $user)) {
    // User has access
}

// Get remaining quantity for resource features
$remaining = FMS::remaining('api-calls', $user);
```

### Example: Feature-Based Product Access

```php
// In your controller
use ParticleAcademy\Fms\Facades\FMS;

public function show(Product $product)
{
    // Check if user has access to this product's features
    $features = $product->productFeatures;
    
    foreach ($features as $feature) {
        if (!FMS::canAccess($feature->key, auth()->user())) {
            abort(403, "You don't have access to {$feature->name}");
        }
    }
    
    return view('products.show', compact('product'));
}
```

### Configuring Features for Catalog

Define features in `config/fms.php`:

```php
return [
    'features' => [
        'manage-products' => [
            'name' => 'Manage Products',
            'description' => 'Create, edit, and delete products',
            'type' => 'boolean',
            'enabled' => fn($user) => $user->hasRole('admin'),
        ],
        
        'product-creations' => [
            'name' => 'Product Creations',
            'description' => 'Monthly product creation limit',
            'type' => 'resource',
            'limit' => 100,
            'usage' => fn($user) => Product::where('created_by', $user->id)
                ->whereMonth('created_at', now()->month)
                ->count(),
        ],
    ],
];
```

### Using FMS Middleware

Protect catalog routes with FMS:

```php
use ParticleAcademy\Fms\Http\Middleware\RequireFeature;

Route::prefix('admin')->middleware([
    'auth',
    RequireFeature::class . ':manage-products'
])->group(function () {
    Route::get('/products', [ProductController::class, 'index']);
});
```

For more detailed FMS integration examples, see the [FMS Integration Guide](https://github.com/Particle-Academy/laravel-feature-management-system/blob/main/INTEGRATION.md).

## Broadcasting

`SyncProductToStripe` broadcasts `ProductSyncedToStripe` on the private channel `admin.products` when it finishes. Authorize that channel in `routes/channels.php`:

```php
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('admin.products', function ($user) {
    return $user->isAdmin(); // Adjust based on your auth logic
});
```

## Common Patterns

### Pattern 1: Creating a Plan with Multiple Prices

```php
$product = Product::create([
    'name' => 'Pro Plan',
    'metadata' => ['storefront' => ['plan' => ['show' => true]]],
]);

// Monthly price
Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2900,
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'month',
]);

// Yearly price (same product)
Price::create([
    'product_id' => $product->id,
    'unit_amount' => 29000,
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'year',
]);
```

### Pattern 2: Syncing Before Checkout

```php
use LaravelCatalog\Facades\Catalog;

$price = Price::find($priceId);

// Ensure price is synced before creating checkout
if (!$price->external_id) {
    Catalog::syncProductAndPrices($price->product);
    $price->refresh();
}

// Now create checkout
$checkout = Catalog::subscriptionCheckout(
    $user,
    $price,
    route('success'),
    route('cancel')
);
```

### Pattern 3: Querying Plans vs Products

```php
// Get all plans (products with recurring prices marked for storefront)
$plans = Product::whereHas('prices', function ($q) {
    $q->where('type', Price::TYPE_RECURRING);
})
->whereJsonContains('metadata->storefront->plan->show', true)
->get();

// Get all products (including one-time purchases)
$allProducts = Product::with('prices')->get();

// Get one-time products (add-ons)
$addons = Product::whereHas('prices', function ($q) {
    $q->where('type', Price::TYPE_ONE_TIME);
})
->whereJsonContains('metadata->storefront->addon->show', true)
->get();
```

## License

MIT

---

## ⭐ Star Fancy Dev Kit

If this package is useful to you, a quick ⭐ on the repo really helps us build a better kit. Thank you!
