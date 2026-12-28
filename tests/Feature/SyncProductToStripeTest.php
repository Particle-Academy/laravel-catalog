<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use LaravelCatalog\Events\ProductSyncedToStripe;
use LaravelCatalog\Jobs\SyncProductToStripe;
use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Services\StripeCatalogService;
use LaravelCatalog\Tests\FakeStripeHttp;

/** What `isOutOfSync()` says after the job, in the cases a clock gets wrong. */
beforeEach(function () {
    $this->migrateCatalog();
    Event::fake([ProductSyncedToStripe::class]);
    Carbon::setTestNow('2026-01-01 12:00:00');

    $this->stripe = FakeStripeHttp::install();
    $this->product = Product::create(['name' => 'Pro']);
    $this->price = Price::create([
        'product_id' => $this->product->id, 'currency' => 'USD', 'unit_amount' => 1900, 'recurring_interval' => 'month',
    ]);
    $this->sync = fn () => (new SyncProductToStripe($this->product->id))->handle(new StripeCatalogService);
});

afterEach(function () {
    Carbon::setTestNow();
    Stripe\ApiRequestor::setHttpClient(null);
});

it('is in sync after the job when a save lands in the next second', function () {
    $nextSecond = fn () => Carbon::setTestNow(Carbon::getTestNow()->addSecond());
    Product::saving($nextSecond);
    Price::saving($nextSecond);

    ($this->sync)();

    expect($this->product->fresh()->last_synced_at)->not->toBeNull()
        ->and($this->price->fresh()->last_synced_at)->not->toBeNull()
        ->and($this->product->fresh()->isOutOfSync())->toBeFalse();
    Event::assertDispatched(ProductSyncedToStripe::class);
});

it('does not move updated_at to record a sync', function () {
    ($this->sync)();
    Carbon::setTestNow('2026-01-01 13:00:00');
    ($this->sync)();

    $product = $this->product->fresh();
    expect($product->updated_at->toDateTimeString())->toBe('2026-01-01 12:00:00')
        ->and($product->last_synced_at->toDateTimeString())->toBe('2026-01-01 13:00:00');
});

it('stays out of sync when the product is edited during the job', function (string $editedAt) {
    $this->stripe->during = function (string $method, string $path) use ($editedAt) {
        if (str_starts_with($path, '/v1/prices')) {
            Carbon::setTestNow($editedAt);
            Product::find($this->product->id)->update(['name' => 'Pro Max']);
            Carbon::setTestNow('2026-01-01 12:00:09');
        }
    };

    ($this->sync)();

    expect($this->product->fresh()->name)->toBe('Pro Max')
        ->and($this->product->fresh()->isOutOfSync())->toBeTrue();

    // The next run sends the edit, and only then is it in sync.
    $this->stripe->during = null;
    ($this->sync)();
    expect($this->product->fresh()->isOutOfSync())->toBeFalse();
})->with(['same second' => '2026-01-01 12:00:00', 'later second' => '2026-01-01 12:00:05']);

it('stays out of sync when a price is edited during the job', function () {
    $this->stripe->during = function (string $method, string $path) {
        if ($method === 'post' && $path === '/v1/prices') {
            Price::find($this->price->id)->update(['unit_amount' => 2900]);
        }
    };

    ($this->sync)();

    expect($this->price->fresh()->unit_amount)->toBe(2900)
        ->and($this->product->fresh()->isOutOfSync())->toBeTrue();
});

it('stays out of sync when an already synced product is edited in the second it was last synced', function () {
    ($this->sync)();
    expect($this->product->fresh()->isOutOfSync())->toBeFalse();

    // Second run, same second: the old stamp equals the new updated_at.
    $this->stripe->existingPrice = [
        'id' => 'price_2', 'object' => 'price', 'unit_amount' => 1900, 'currency' => 'usd',
        'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
    ];
    $this->stripe->during = fn () => Product::find($this->product->id)->update(['name' => 'Pro Max']);

    ($this->sync)();

    expect($this->product->fresh()->isOutOfSync())->toBeTrue();
});
