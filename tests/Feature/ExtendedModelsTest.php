<?php

declare(strict_types=1);

use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\ProductFeature;

class ExtendedPlan extends Product {}
class ExtendedRate extends Price {}
class ExtendedPerk extends ProductFeature {}

/** A relation that lets Laravel guess the key names it after the subclass. */
beforeEach(fn () => $this->migrateCatalog());

it('reads and writes prices through a Product subclass', function () {
    $plan = ExtendedPlan::create(['name' => 'Pro']);
    $price = $plan->prices()->create(['currency' => 'USD', 'unit_amount' => 1900, 'active' => true]);

    expect($price->product_id)->toBe($plan->id)
        ->and($plan->prices()->count())->toBe(1)
        ->and($plan->activePrices()->count())->toBe(1);
});

it('reads and writes features through a Product subclass', function () {
    $plan = ExtendedPlan::create(['name' => 'Pro']);
    $feature = ProductFeature::create(['key' => 'sso', 'name' => 'SSO']);
    $plan->productFeatures()->attach($feature->id);

    expect($plan->productFeatures()->sole()->key)->toBe('sso');
});

it('reads and writes products through a ProductFeature subclass', function () {
    $product = Product::create(['name' => 'Pro']);
    $perk = ExtendedPerk::create(['key' => 'sso', 'name' => 'SSO']);
    $perk->products()->attach($product->id);

    expect($perk->products()->sole()->id)->toBe($product->id);
});

it('finds the product of a Price subclass', function () {
    $product = Product::create(['name' => 'Pro']);
    $rate = ExtendedRate::create(['product_id' => $product->id, 'currency' => 'USD', 'unit_amount' => 1900]);

    expect($rate->product->id)->toBe($product->id);
});
