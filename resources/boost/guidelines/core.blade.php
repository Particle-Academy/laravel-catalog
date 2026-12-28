## Laravel Catalog Package

This package provides Stripe catalog (Products and Prices) management via a facade API. Built for apps that bring their own UI. Plans are Products with recurring Prices - there is no separate Plan model.

### Features

- **Product Management**: Create, edit, and manage Stripe products with full CRUD operations
- **Price Management**: Manage recurring (subscription) and one-time prices for products
- **Plans Support**: Plans are simply Products with recurring Prices - no separate model needed
- **Stripe Sync**: Sync products and prices to Stripe when you call it, directly or on a queue
- **Facade API**: Stripe sync and checkout via the `Catalog` facade; products and prices are Eloquent models - bring your own UI
- **Product Features**: Support for product features and feature configurations via FMS integration
- **Checkout Integration**: Ready-to-use Stripe Checkout session creation for subscriptions and one-time payments

### File Structure

- `src/CatalogManager.php` - Main facade implementation providing unified interface
- `src/Services/StripeCatalogService.php` - Handles Stripe product/price synchronization
- `src/Services/StripeCheckoutService.php` - Handles Stripe Checkout session creation
- `src/Models/Product.php` - Product model with Stripe sync fields
- `src/Models/Price.php` - Price model for recurring and one-time pricing
- `src/Models/ProductFeature.php` - Product features model for FMS integration
- `src/Facades/Catalog.php` - Facade for accessing catalog functionality

### Core Concepts

**Important**: Every Product must have at least one Price before it can be synced to Stripe. Plans are Products with recurring Prices - there is no separate Plan model.

### Configuration

Publish the configuration file:

@verbatim
<code-snippet name="Publish Catalog config" lang="bash">
php artisan vendor:publish --tag=catalog-config
</code-snippet>
@endverbatim

Configure in `config/catalog.php`:

@verbatim
<code-snippet name="Catalog Configuration" lang="php">
return [
    // Override table names when your schema differs (e.g. prefixed).
    // Models AND migrations read these; create migrations self-skip when
    // the table exists or an FK target is absent.
    'tables' => [
        'products' => 'products',
        'prices' => 'prices',
        'product_features' => 'product_features',
        'product_feature_configs' => 'product_feature_configs',
    ],
];
</code-snippet>
@endverbatim

Nothing in this package reads `auto_sync_stripe`, `queue_connection` or
`broadcast_channel` today, although the config file lists them. Saving a product
does not sync it, the job uses the app's default queue connection, and the sync
event always broadcasts on the private channel `admin.products`. Dispatch the job
yourself, as shown under "Syncing to Stripe".

When your app already has a `products` table, prefix catalog's
(`catalog_products`, etc.) via the `tables` block — no fork needed. This
mirrors `laravel-fms` v0.7.0's `fms.tables`.

### Using the Catalog Facade

@verbatim
<code-snippet name="Catalog Facade Usage" lang="php">
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;

// Products and prices are Eloquent models
$product = Product::create([
    'name' => 'Pro Plan',
    'description' => 'Professional features',
    'metadata' => ['key' => 'value'],
]);

$price = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2999, // in cents
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'month',
]);

// Sync the product and its prices to Stripe
Catalog::syncProductAndPrices($product);

// Create a checkout session (the sync gave the stored price its Stripe id)
$checkout = Catalog::subscriptionCheckout(
    $user,
    $price->refresh(),
    route('checkout.success'),
    route('checkout.cancel'),
);
</code-snippet>
@endverbatim

### Creating Products

@verbatim
<code-snippet name="Create Product" lang="php">
use LaravelCatalog\Models\Product;

$product = Product::create([
    'name' => 'Basic Plan',
    'description' => 'Basic features',
    'active' => true,
    'metadata' => ['plan_type' => 'basic'],
]);
</code-snippet>
@endverbatim

### Creating Prices

@verbatim
<code-snippet name="Create Price" lang="php">
use LaravelCatalog\Models\Price;

// Recurring price (subscription)
$recurringPrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 2999, // $29.99 in cents
    'currency' => 'USD',
    'type' => Price::TYPE_RECURRING,
    'recurring_interval' => 'month',
    'recurring_interval_count' => 1,
]);

// One-time price
$oneTimePrice = Price::create([
    'product_id' => $product->id,
    'unit_amount' => 9999, // $99.99 in cents
    'currency' => 'USD',
    'type' => Price::TYPE_ONE_TIME,
]);
</code-snippet>
@endverbatim

### Syncing to Stripe

@verbatim
<code-snippet name="Sync to Stripe" lang="php">
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Jobs\SyncProductToStripe;
use LaravelCatalog\Models\Product;

// Sync one product and its prices now
Catalog::syncProductAndPrices($product);

// Sync on a queue, and record `last_synced_at`
SyncProductToStripe::dispatch($product->id);

// On a connection and queue you choose
SyncProductToStripe::dispatch($product->id)->onConnection('redis')->onQueue('stripe');

// Sync every product
Product::query()->each(function (Product $product): void {
    SyncProductToStripe::dispatch($product->id);
});
</code-snippet>
@endverbatim

Dispatch the job where the app saves a product or price, not from the model's
`saved` or `updated` event: the job saves those models too, so it would keep
dispatching itself.

### Creating Checkout Sessions

@verbatim
<code-snippet name="Create Checkout Session" lang="php">
use LaravelCatalog\Facades\Catalog;

// Subscription checkout
$checkout = Catalog::subscriptionCheckout(
    $user,
    $price,
    route('checkout.success'),
    route('checkout.cancel'),
);

// One-time payment checkout
$checkout = Catalog::oneTimeCheckout(
    $user,
    $oneTimePrice,
    1, // quantity
    route('checkout.success'),
    route('checkout.cancel'),
);

// Redirect to checkout
return redirect($checkout->url);
</code-snippet>
@endverbatim

### Working with Product Features

@verbatim
<code-snippet name="Product Features" lang="php">
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\ProductFeature;

// Attach feature to product
$product = Product::find($productId);
$feature = ProductFeature::where('key', 'advanced-editing')->first();

$product->productFeatures()->attach($feature->id, [
    'enabled' => true,
    'included_quantity' => 100,
]);

// Check if product has feature
if ($product->productFeatures()->where('key', 'advanced-editing')->exists()) {
    // Product has feature
}
</code-snippet>
@endverbatim

### Integration with FMS

When FMS is installed, Catalog automatically configures FMS to use Catalog's `ProductFeature` model:

@verbatim
<code-snippet name="FMS Integration" lang="php">
use ParticleAcademy\Fms\Facades\FMS;
use LaravelCatalog\Models\Price;

// Check feature access for user's subscription
$user = auth()->user();
$subscription = $user->subscriptions()->active()->first();

// Cashier stores the Stripe price id; a catalog price keeps it in `external_id`
$product = $subscription
    ? Price::where('external_id', $subscription->stripe_price)->first()?->product
    : null;

if ($product) {
    foreach ($product->productFeatures as $feature) {
        if (FMS::canAccess($feature->key, $user)) {
            // Feature is available
        }
    }
}
</code-snippet>
@endverbatim

### Best Practices

- Always create at least one Price before syncing a Product to Stripe
- Use the `Catalog` facade for sync and checkout, and the `Product` and `Price` models for everything else
- Dispatch `SyncProductToStripe` rather than syncing during a request
- Use metadata fields for custom product configurations
- Use Product Features with FMS for feature-based access control
- Always handle Stripe API errors gracefully
