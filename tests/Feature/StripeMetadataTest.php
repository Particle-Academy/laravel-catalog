<?php

declare(strict_types=1);

use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Services\StripeCatalogService;
use LaravelCatalog\Tests\FakeStripeHttp;

/** Stripe metadata is flat: string values, 50 keys, 40-character keys, 500-character values. */
beforeEach(function () {
    $this->migrateCatalog();
    $this->stripe = FakeStripeHttp::install();
    $this->service = new StripeCatalogService;
});

afterEach(fn () => Stripe\ApiRequestor::setHttpClient(null));

it('sends nested product metadata as one JSON string per top-level key', function () {
    $metadata = ['storefront' => ['plan' => ['show' => true, 'recommended' => false]], 'tier' => 'gold', 'seats' => 5, 'beta' => true, 'gone' => null];
    $product = Product::create(['name' => 'Pro', 'lookup_key' => 'pro', 'metadata' => $metadata]);

    $this->service->syncProduct($product);

    expect($this->stripe->metadataSentTo('/v1/products'))->toBe([
        'storefront' => '{"plan":{"show":true,"recommended":false}}',
        'tier' => 'gold',
        'seats' => '5',
        'beta' => 'true',
        'product_id' => $product->id,
        'product_lookup_key' => 'pro',
    ]);

    // The app's own copy keeps its shape, so the storefront helpers still work.
    expect($product->fresh()->metadata)->toBe($metadata)
        ->and($product->fresh()->isStorefrontPlan())->toBeTrue();
});

it('sends nested price metadata the same way, on create and on update', function () {
    $product = Product::create(['name' => 'Pro', 'external_id' => 'prod_x']);
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'USD', 'unit_amount' => 1900, 'recurring_interval' => 'month',
        'metadata' => ['limits' => ['path' => 'a/b', 'name' => 'Größe'], 'seats_included' => 3],
    ]);

    $expected = ['limits' => '{"path":"a/b","name":"Größe"}', 'seats_included' => '3', 'price_id' => $price->id, 'product_id' => $product->id];

    $this->service->syncPrice($price);
    expect($this->stripe->metadataSentTo('/v1/prices'))->toBe($expected);

    $this->stripe->existingPrice = [
        'id' => $price->external_id, 'object' => 'price', 'unit_amount' => 1900, 'currency' => 'usd',
        'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
    ];
    $this->service->syncPrice($price);
    expect($this->stripe->metadataSentTo('/v1/prices/'.$price->external_id))->toBe($expected);
});

it('refuses metadata Stripe cannot hold, by name, before sending anything', function (array $metadata, string $message) {
    $product = Product::create(['name' => 'Pro', 'metadata' => $metadata]);

    expect(fn () => $this->service->syncProduct($product))
        ->toThrow(LaravelCatalog\Exceptions\StripeMetadataException::class, $message);
    expect($this->stripe->requests)->toBe([]);

    $priced = Product::create(['name' => 'Pro', 'external_id' => 'prod_x']);
    $price = Price::create(['product_id' => $priced->id, 'currency' => 'USD', 'unit_amount' => 1, 'type' => 'one_time', 'metadata' => $metadata]);
    expect(fn () => $this->service->syncPrice($price))
        ->toThrow(LaravelCatalog\Exceptions\StripeMetadataException::class, $message);
    expect($this->stripe->requests)->toBe([]);
})->with([
    'long value' => [['notes' => str_repeat('é', 501)], '"notes" is 501 characters'],
    'long nested value' => [['storefront' => ['copy' => str_repeat('x', 500)]], '"storefront" is 511 characters'],
    'long key' => [[str_repeat('k', 41) => 'v'], 'is 41 characters'],
    'bracket in key' => [['a[b]' => 'v'], 'square brackets'],
    'too many keys' => [array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 50)), 'v'), 'at most 50'],
]);

it('accepts metadata exactly at the limits, counted in characters', function () {
    // 48 of the app's keys plus product_id and product_lookup_key is 50.
    $metadata = array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 47)), 'v') + [str_repeat('k', 40) => str_repeat('é', 500)];
    $this->service->syncProduct(Product::create(['name' => 'Pro', 'lookup_key' => 'pro', 'metadata' => $metadata]));

    expect($this->stripe->metadataSentTo('/v1/products'))->toHaveCount(50);
});

it('does not count an empty value, which Stripe treats as no key', function () {
    $metadata = array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 49)), 'v') + ['cleared' => ''];
    $this->service->syncProduct(Product::create(['name' => 'Pro', 'metadata' => $metadata]));

    expect($this->stripe->requests)->toHaveCount(1);
});
