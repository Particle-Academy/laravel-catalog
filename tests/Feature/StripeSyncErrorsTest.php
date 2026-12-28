<?php

declare(strict_types=1);

use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Services\StripeCatalogService;
use LaravelCatalog\Tests\FakeStripeHttp;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;

/*
 * What a sync does to a price Stripe already has. The Node and Python versions of
 * this package run the same cases.
 */
beforeEach(function () {
    $this->migrateCatalog();
    $this->stripe = FakeStripeHttp::install();
    $this->product = Product::create(['name' => 'Pro', 'external_id' => 'prod_x']);

    /** A stored price, and the one Stripe holds for it. */
    $this->price = function (array $stored = [], array $atStripe = []): Price {
        $this->stripe->existingPrice = $atStripe + [
            'id' => 'price_old', 'object' => 'price', 'active' => true, 'currency' => 'usd', 'unit_amount' => 1900,
            'billing_scheme' => 'per_unit', 'tiers_mode' => null, 'transform_quantity' => null, 'custom_unit_amount' => null,
            'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
        ];

        return Price::create($stored + [
            'product_id' => $this->product->id, 'external_id' => 'price_old', 'currency' => 'USD', 'unit_amount' => 1900,
            'type' => Price::TYPE_RECURRING, 'recurring_interval' => 'month',
        ]);
    };
    $this->sync = fn (Price $price) => (new StripeCatalogService)->syncPrice($price);
});

afterEach(fn () => Stripe\ApiRequestor::setHttpClient(null));

const SERVER_ERROR = [500, ['type' => 'api_error', 'message' => 'Oops']];
const MISSING_PRICE = [404, ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such price']];

dataset('failures', [
    'timeout' => fn () => new ApiConnectionException('Timed out'),
    'rate limit' => fn () => [429, ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Slow down']],
    'wrong key' => fn () => [401, ['type' => 'invalid_request_error', 'message' => 'Invalid API Key']],
    'server error' => fn () => SERVER_ERROR,
]);

it('creates the price again when Stripe says it is missing', function () {
    $price = ($this->price)();
    $this->stripe->fail['get /v1/prices/price_old'] = MISSING_PRICE;

    ($this->sync)($price);

    expect($this->stripe->sent('post /v1/prices'))->toHaveCount(1)
        ->and($price->fresh()->external_id)->not->toBe('price_old');
});

it('makes no second price when reading the old one fails', function (mixed $failure) {
    $price = ($this->price)();
    $this->stripe->fail['get /v1/prices/price_old'] = $failure;

    expect(fn () => ($this->sync)($price))->toThrow(ApiErrorException::class)
        ->and($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and($price->fresh()->external_id)->toBe('price_old');
})->with('failures');

it('makes no second price when an update fails', function (mixed $failure) {
    $price = ($this->price)();
    $this->stripe->fail['post /v1/prices/price_old'] = $failure;

    expect(fn () => ($this->sync)($price))->toThrow(ApiErrorException::class)
        ->and($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and($price->fresh()->external_id)->toBe('price_old');
})->with('failures');

it('makes no second price when an update says something is missing', function () {
    $price = ($this->price)();
    $this->stripe->fail['post /v1/prices/price_old'] = MISSING_PRICE;

    expect(fn () => ($this->sync)($price))->toThrow(ApiErrorException::class)
        ->and($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and($price->fresh()->external_id)->toBe('price_old');
});

it('makes no replacement when the old price cannot be archived', function () {
    $price = ($this->price)(['unit_amount' => 2900]);
    $this->stripe->fail['post /v1/prices/price_old'] = SERVER_ERROR;

    expect(fn () => ($this->sync)($price))->toThrow(ApiErrorException::class)
        ->and($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and($price->fresh()->external_id)->toBe('price_old');
});

it('tries a failed replacement once, and the next sync makes it', function () {
    $price = ($this->price)(['unit_amount' => 2900]);
    $this->stripe->fail['post /v1/prices'] = SERVER_ERROR;

    expect(fn () => ($this->sync)($price))->toThrow(ApiErrorException::class)
        ->and($this->stripe->sent('post /v1/prices'))->toHaveCount(1)
        ->and($price->fresh()->external_id)->toBe('price_old');

    $this->stripe->fail = [];
    ($this->sync)($price->fresh());
    expect($this->stripe->sent('post /v1/prices'))->toHaveCount(2)
        ->and($price->fresh()->external_id)->not->toBe('price_old');
});

// The shape Stripe returns tiers in is not the shape it takes them in.
const TIERED_AT_STRIPE = [
    'unit_amount' => null, 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated',
    'tiers' => [
        ['flat_amount' => null, 'flat_amount_decimal' => null, 'unit_amount' => 500, 'unit_amount_decimal' => '500', 'up_to' => 10],
        ['flat_amount' => 1000, 'flat_amount_decimal' => '1000', 'unit_amount' => null, 'unit_amount_decimal' => '0.5', 'up_to' => null],
    ],
];

it('keeps a tiered price whose tiers did not change', function (array $first, array $last) {
    $price = ($this->price)(
        ['unit_amount' => null, 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => [$first, $last]],
        TIERED_AT_STRIPE,
    );

    ($this->sync)($price);

    expect($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and($price->fresh()->external_id)->toBe('price_old')
        ->and($this->stripe->sent('post /v1/prices/price_old'))->toHaveCount(1)
        ->and($this->stripe->sent('post /v1/prices/price_old')[0])->toHaveKey('metadata');
})->with([
    'as Stripe takes them' => [
        ['up_to' => 10, 'unit_amount' => 500], ['up_to' => 'inf', 'flat_amount' => 1000, 'unit_amount_decimal' => '0.5'],
    ],
    'written another way' => [
        ['unit_amount_decimal' => '500.00', 'flat_amount' => 0, 'up_to' => 10],
        ['unit_amount_decimal' => '0.50', 'flat_amount' => 1000, 'up_to' => null],
    ],
]);

it('replaces a tiered price whose tiers changed', function (array $last) {
    $price = ($this->price)(
        [
            'unit_amount' => null, 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated',
            'tiers' => [['up_to' => 10, 'unit_amount' => 500], $last],
        ],
        TIERED_AT_STRIPE,
    );

    ($this->sync)($price);

    expect($this->stripe->sent('post /v1/prices'))->toHaveCount(1)
        ->and($this->stripe->sent('post /v1/prices/price_old'))->toHaveCount(1)
        ->and($this->stripe->sent('post /v1/prices/price_old')[0])->not->toHaveKey('metadata');
})->with([
    'unit amount' => [['up_to' => 'inf', 'flat_amount' => 1000, 'unit_amount_decimal' => '0.6']],
    'flat amount' => [['up_to' => 'inf', 'flat_amount' => 2000, 'unit_amount_decimal' => '0.5']],
    'limit' => [['up_to' => 20, 'flat_amount' => 1000, 'unit_amount_decimal' => '0.5']],
]);

it('replaces a customer-chosen amount only when its limits changed', function (int $minimum, int $created) {
    $price = ($this->price)(
        ['unit_amount' => null, 'custom_unit_amount' => ['enabled' => true, 'minimum' => $minimum]],
        ['unit_amount' => null, 'custom_unit_amount' => ['maximum' => null, 'minimum' => 500, 'preset' => null]],
    );

    ($this->sync)($price);

    expect($this->stripe->sent('post /v1/prices'))->toHaveCount($created);
})->with(['the same' => [500, 0], 'changed' => [600, 1]]);

it('replaces a price switched between recurring and one-time', function (array $stored, array $atStripe, int $created) {
    $price = ($this->price)($stored, $atStripe);

    ($this->sync)($price);

    $creates = $this->stripe->sent('post /v1/prices');
    expect($creates)->toHaveCount($created)
        ->and($price->fresh()->external_id === 'price_old')->toBe($created === 0);
    if ($created) {
        expect($this->stripe->sent('post /v1/prices/price_old'))->toHaveCount(1)
            ->and($this->stripe->sent('post /v1/prices/price_old')[0])->not->toHaveKey('metadata')
            ->and(isset($creates[0]['recurring']))->toBe($price->isRecurring());
    }
})->with([
    'to one-time' => [['type' => Price::TYPE_ONE_TIME, 'recurring_interval' => null], [], 1],
    'to recurring' => [[], ['recurring' => null], 1],
    'still one-time' => [['type' => Price::TYPE_ONE_TIME, 'recurring_interval' => null], ['recurring' => null], 0],
]);

it('takes a price saved without a type as recurring, like the database does', function (?string $external, int $created) {
    $fields = ['product_id' => $this->product->id, 'external_id' => $external, 'currency' => 'USD', 'unit_amount' => 1900, 'recurring_interval' => 'month'];
    ($this->price)();
    ($this->sync)(Price::create($fields));

    $creates = $this->stripe->sent('post /v1/prices');
    expect($creates)->toHaveCount($created);
    if ($created) {
        expect($creates[0]['recurring']['interval'])->toBe('month');
    }
})->with(['new' => [null, 1], 'on Stripe' => ['price_old', 0]]);

it('takes a product and a price saved without active as active, like the database does', function () {
    $product = Product::create(['name' => 'Plain']);
    app(StripeCatalogService::class)->syncProduct($product);
    ($this->sync)(Price::create(['product_id' => $this->product->id, 'currency' => 'USD', 'unit_amount' => 1900, 'recurring_interval' => 'month']));

    expect($this->stripe->sent('post /v1/products')[0]['active'])->toBe('true')
        ->and($this->stripe->sent('post /v1/prices')[0]['active'])->toBe('true');
});

it('creates a one-time price without a type, which Stripe does not know', function () {
    $price = ($this->price)(['type' => Price::TYPE_ONE_TIME, 'recurring_interval' => null, 'external_id' => null]);

    ($this->sync)($price);

    expect($this->stripe->sent('post /v1/prices')[0])->not->toHaveKeys(['type'])
        ->not->toHaveKeys(['recurring']);
});

it('sends a lookup key when only that changed, and none when there is none', function (?string $key, array $sent) {
    ($this->sync)(($this->price)(['lookup_key' => $key]));

    $update = $this->stripe->sent('post /v1/prices/price_old')[0];
    expect($this->stripe->sent('post /v1/prices'))->toBe([])
        ->and(array_intersect_key($update, ['lookup_key' => 1, 'transfer_lookup_key' => 1]))->toBe($sent);
})->with([
    'a key' => ['pro-monthly', ['lookup_key' => 'pro-monthly', 'transfer_lookup_key' => 'true']],
    'no key' => [null, []],
]);

it('clears a removed description, and leaves fields the app does not manage alone', function () {
    $this->product->update(['description' => null, 'unit_label' => null, 'images' => null]);

    (new StripeCatalogService)->syncProduct($this->product);

    $sent = $this->stripe->sent('post /v1/products/prod_x')[0];
    expect($sent['description'])->toBe('')
        ->and($sent)->not->toHaveKey('unit_label')
        ->and($sent)->not->toHaveKey('images');
});

it('clears fields the app emptied', function () {
    $this->product->update(['description' => '', 'unit_label' => '', 'images' => []]);

    (new StripeCatalogService)->syncProduct($this->product);

    $sent = $this->stripe->sent('post /v1/products/prod_x')[0];
    expect($sent)->toMatchArray(['description' => '', 'unit_label' => '', 'images' => ''])
        // Stripe documents no way to clear this one.
        ->and($sent)->not->toHaveKey('statement_descriptor');
});

it('sends what a product has, and leaves empty fields out of a new one', function () {
    $fields = ['description' => 'All of it', 'unit_label' => 'seat', 'images' => ['https://example.com/a.png']];
    $this->product->update($fields);
    (new StripeCatalogService)->syncProduct($this->product);
    (new StripeCatalogService)->syncProduct(Product::create(['name' => 'New', 'description' => '', 'unit_label' => '', 'images' => []]));

    $created = $this->stripe->sent('post /v1/products')[0];
    expect($this->stripe->sent('post /v1/products/prod_x')[0])->toMatchArray($fields)
        ->and(array_intersect_key($created, $fields))->toBe([]);
});
