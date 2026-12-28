<?php

declare(strict_types=1);

use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Services\StripeCatalogService;
use LaravelCatalog\StripeIdempotencyKey;
use LaravelCatalog\Tests\FakeStripeHttp;
use Stripe\Exception\ApiConnectionException;

/*
 * The idempotency key on every create, so a create whose answer was lost is not
 * done twice. The Node and Python versions of this package run the same cases.
 */
beforeEach(function () {
    $this->migrateCatalog();
    $this->stripe = FakeStripeHttp::install();
    $this->service = new StripeCatalogService;

    $this->price = fn (array $fields = []): Price => Price::create($fields + [
        'product_id' => Product::create(['name' => 'Pro', 'external_id' => 'prod_x'])->id,
        'currency' => 'USD', 'unit_amount' => 1900, 'type' => Price::TYPE_RECURRING, 'recurring_interval' => 'month',
    ]);

    /** Changes the amount and syncs, with Stripe holding the amount from before. */
    $this->reprice = function (Price $price, int $amount): void {
        $this->stripe->existingPrice = [
            'id' => $price->external_id, 'object' => 'price', 'currency' => 'usd', 'unit_amount' => $price->unit_amount,
            'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
        ];
        $price->update(['unit_amount' => $amount]);
        $this->service->syncPrice($price);
    };
});

afterEach(fn () => Stripe\ApiRequestor::setHttpClient(null));

it('sends a product again with the same key after a timeout', function () {
    $product = Product::create(['name' => 'Pro', 'metadata' => ['tier' => 2]]);
    $this->stripe->fail['post /v1/products'] = new ApiConnectionException('Timed out');
    expect(fn () => $this->service->syncProduct($product))->toThrow(ApiConnectionException::class);

    $this->stripe->fail = [];
    $this->service->syncProduct($product->fresh());

    [$first, $second] = $this->stripe->idempotencyKeys('/v1/products');
    expect($first)->toMatch('/^catalog-v1-[0-9a-f]{64}$/')->and($second)->toBe($first);
});

it('sends a price again with the same key after a timeout', function (?string $replaces) {
    $price = ($this->price)(['external_id' => $replaces]);
    $this->stripe->existingPrice = ['id' => 'price_old', 'object' => 'price', 'currency' => 'usd', 'unit_amount' => 500];
    $this->stripe->fail['post /v1/prices'] = new ApiConnectionException('Timed out');
    expect(fn () => $this->service->syncPrice($price))->toThrow(ApiConnectionException::class);

    $this->stripe->fail = [];
    $this->service->syncPrice($price->fresh());

    [$first, $second] = $this->stripe->idempotencyKeys('/v1/prices');
    expect($first)->toMatch('/^catalog-v1-[0-9a-f]{64}$/')->and($second)->toBe($first);
})->with(['a new price' => [null], 'a replacement' => ['price_old']]);

it('sends another key when the amount changed after a timeout', function () {
    $price = ($this->price)();
    $this->stripe->fail['post /v1/prices'] = new ApiConnectionException('Timed out');
    expect(fn () => $this->service->syncPrice($price))->toThrow(ApiConnectionException::class);

    $this->stripe->fail = [];
    $price->update(['unit_amount' => 2900]);
    $this->service->syncPrice($price);

    expect(array_unique($this->stripe->idempotencyKeys('/v1/prices')))->toHaveCount(2)->not->toContain(null);
});

it('sends three keys when an amount changes and changes back', function () {
    $price = ($this->price)();
    $this->service->syncPrice($price);
    ($this->reprice)($price, 2900);
    ($this->reprice)($price, 1900);

    $sent = $this->stripe->sent('post /v1/prices');
    expect($sent)->toHaveCount(3)
        ->and($sent[2])->toBe($sent[0])
        ->and(array_unique($this->stripe->idempotencyKeys('/v1/prices')))->toHaveCount(3)->not->toContain(null);
});

it('sends another key when Stripe says the price is missing', function () {
    $price = ($this->price)();
    $this->service->syncPrice($price);
    $this->stripe->fail["get /v1/prices/{$price->external_id}"] = [404, ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such price']];
    $this->service->syncPrice($price);

    $sent = $this->stripe->sent('post /v1/prices');
    expect($sent)->toHaveCount(2)
        ->and($sent[1])->toBe($sent[0])
        ->and(array_unique($this->stripe->idempotencyKeys('/v1/prices')))->toHaveCount(2)->not->toContain(null);
});

it('sends no key for a product that is not saved yet, because it has no id', function () {
    $this->service->syncProduct(new Product(['name' => 'Unsaved']));

    expect($this->stripe->idempotencyKeys('/v1/products'))->toBe([null]);
});

it('gives the same key as the other languages', function (array $case) {
    expect(StripeIdempotencyKey::for($case['kind'], $case['id'], $case['params'], $case['replaces']))->toBe($case['key']);
})->with(fn () => array_map(
    fn (array $case): array => [$case],
    array_column(json_decode((string) file_get_contents(__DIR__.'/../fixtures/stripe-idempotency-keys.json'), true, flags: JSON_THROW_ON_ERROR), null, 'name'),
));
