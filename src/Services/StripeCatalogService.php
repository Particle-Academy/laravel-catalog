<?php

namespace LaravelCatalog\Services;

use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\StripeIdempotencyKey;
use LaravelCatalog\StripeMetadata;
use Illuminate\Support\Facades\Log;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * StripeCatalogService
 * Created to sync Products and Prices to Stripe's catalog using the stripe-php SDK.
 * Provides full catalog management from our app without needing Stripe dashboard.
 */
class StripeCatalogService
{
    protected StripeClient $stripe;

    public function __construct()
    {
        $this->stripe = new StripeClient(['api_key' => config('cashier.secret')]);
    }

    /**
     * Sync a Product to Stripe.
     * Creates or updates the Stripe Product and saves the external_id.
     */
    public function syncProduct(Product $product): Product
    {
        try {
            $stripeProductData = [
                'name' => $product->name,
                // Null when it was created without one and not read again; the database says true.
                'active' => $product->active ?? true,
                'metadata' => StripeMetadata::from($product->metadata(), [
                    'product_id' => $product->id,
                    // Store lookup_key in metadata because Stripe Products do not support lookup keys directly.
                    'product_lookup_key' => $product->lookupKey(),
                ]),
            ];

            // Only include description if it's not null and not empty
            if (! empty($product->description)) {
                $stripeProductData['description'] = $product->description;
            }

            if ($product->statement_descriptor) {
                $stripeProductData['statement_descriptor'] = $product->statement_descriptor;
            }

            if ($product->unit_label) {
                $stripeProductData['unit_label'] = $product->unit_label;
            }

            if ($product->images && count($product->images) > 0) {
                $stripeProductData['images'] = $product->images;
            }

            if ($product->external_id) {
                // Stripe keeps a field the request leaves out, and clears one that
                // is sent empty. For unit_label and images null means the app does
                // not manage the field, so whatever Stripe has stays. Stripe has no
                // way to clear statement_descriptor.
                $stripeProductData['description'] = (string) $product->description;
                if ($product->unit_label !== null) {
                    $stripeProductData['unit_label'] = $product->unit_label;
                }
                if ($product->images !== null) {
                    $stripeProductData['images'] = $product->images ?: '';
                }

                $stripeProduct = $this->stripe->products->update($product->external_id, $stripeProductData);
            } else {
                // Create new Stripe product
                $key = StripeIdempotencyKey::for('product', $product->id, $stripeProductData);
                $stripeProduct = $this->stripe->products->create($stripeProductData, array_filter(['idempotency_key' => $key]));
                $product->external_id = $stripeProduct->id;
                $product->save();
            }

            return $product;
        } catch (ApiErrorException $e) {
            // Log error and rethrow or handle gracefully
            Log::error('Stripe product sync failed', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Test Stripe connection by listing products.
     * Created to verify Stripe API authentication is working correctly.
     */
    public function testConnection(): array
    {
        try {
            $products = $this->stripe->products->all(['limit' => 10]);

            return [
                'success' => true,
                'message' => sprintf('Success! Connected to Stripe. Found %d product(s) in your Stripe account.', count($products->data)),
                'product_count' => count($products->data),
            ];
        } catch (\Throwable $e) {
            // Log the underlying Stripe error for operators, but return a
            // generic message to callers — raw API errors can leak account
            // identifiers, key prefixes, and other implementation details
            // that admins shouldn't see in the UI.
            Log::error('catalog.stripe.test_connection_failed', [
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Could not reach Stripe. Check your API credentials and try again.',
            ];
        }
    }

    /**
     * Sync a Price to Stripe.
     * Creates or updates the Stripe Price and saves the external_id.
     * Note: Stripe prices are immutable, so if pricing changes, a new price is created.
     */
    public function syncPrice(Price $price): Price
    {
        try {
            // Ensure product is synced first (refresh relationship to get latest external_id)
            $price->load('product');
            if (! $price->product->external_id) {
                $this->syncProduct($price->product);
                // Refresh price relationship to get updated product
                $price->refresh();
            }

            $stripePriceData = [
                'product' => $price->product->external_id,
                'currency' => strtolower($price->currency),
                'active' => $price->active ?? true,
                'metadata' => StripeMetadata::from($price->metadata(), [
                    // Shared internal ID allowing us to link archived and replacement Stripe Prices.
                    'price_id' => $price->sharedPriceId(),
                    'product_id' => $price->product_id,
                    'lookup_key' => $price->lookup_key,
                ]),
            ];

            // Sent only when there IS one. Stripe sets no unit amount on a
            // `tiered` or `custom_unit_amount` price — the tiers carry the money
            // — and passing `unit_amount` alongside `tiers` is an API error.
            // Passing 0 instead would be worse: a free price, silently.
            if ($price->unit_amount !== null) {
                $stripePriceData['unit_amount'] = (int) $price->unit_amount;
            }

            // Stripe Prices support lookup_key NATIVELY, and the metadata copy
            // above is not a substitute: `prices.list(lookup_keys: [...])` only
            // reads the real field, which is the entire reason a lookup key
            // exists. Sent only when set — passing null would clear a key that
            // is already on the Stripe price.
            //
            // `transfer_lookup_key` is what makes this survive this service's
            // own lifecycle. Prices are immutable, so a changed amount archives
            // the old price and creates a new one below; without the transfer,
            // that create fails with "lookup key already exists" the first time
            // anyone changes the price of something that has a key.
            if ($price->lookup_key) {
                $stripePriceData['lookup_key'] = $price->lookup_key;
                $stripePriceData['transfer_lookup_key'] = true;
            }

            if ($price->billing_scheme) {
                $stripePriceData['billing_scheme'] = $price->billing_scheme;
            }

            if ($price->billing_scheme === 'tiered' && $price->tiers) {
                $stripePriceData['tiers'] = $price->tiers;
                if ($price->tiers_mode) {
                    $stripePriceData['tiers_mode'] = $price->tiers_mode;
                }
            }

            if ($price->transform_quantity) {
                $stripePriceData['transform_quantity'] = $price->transform_quantity;
            }

            if ($price->custom_unit_amount) {
                $stripePriceData['custom_unit_amount'] = $price->custom_unit_amount;
            }

            // A price without `recurring` is a one-time price. Stripe takes no `type`.
            // A price created without a type is recurring in the database, but its
            // model does not know that until it is read again.
            $recurring = ($price->type ?? Price::TYPE_RECURRING) === Price::TYPE_RECURRING;
            if ($recurring) {
                $stripePriceData['recurring'] = [
                    'interval' => $price->recurring_interval,
                    'interval_count' => $price->recurring_interval_count ?? 1,
                ];

                if ($price->recurring_trial_period_days) {
                    $stripePriceData['recurring']['trial_period_days'] = $price->recurring_trial_period_days;
                }

                // Usage-based pricing configuration
                if ($price->pricing_model === Price::PRICING_MODEL_USAGE_RECURRING) {
                    $stripePriceData['recurring']['usage_type'] = 'metered';
                } else {
                    $stripePriceData['recurring']['usage_type'] = 'licensed';
                }
            }

            $existingPrice = $price->external_id ? $this->findStripePrice($price->external_id) : null;

            if ($existingPrice) {
                // Compare key fields to see if we need a new price
                // Both sides normalised to null: Stripe returns
                // `unit_amount: null` for a tiered price, and this side may
                // hold null or an integer that arrived from JSON as a
                // string. `!==` between null and 0 is a difference; between
                // "1999" and 1999 it is also a difference, and either one
                // archives a live price and churns its id for nothing.
                $pricingChanged = ! self::sameAmount($existingPrice->unit_amount, $price->unit_amount)
                    || $existingPrice->currency !== strtolower($price->currency)
                    || isset($existingPrice->recurring) !== $recurring
                    || ($recurring && (
                        $existingPrice->recurring->interval !== $price->recurring_interval
                        || $existingPrice->recurring->interval_count !== ($price->recurring_interval_count ?? 1)
                        || ($existingPrice->recurring->usage_type ?? 'licensed') !== ($stripePriceData['recurring']['usage_type'] ?? 'licensed')
                    ))
                    || ($existingPrice->billing_scheme ?? 'per_unit') !== ($stripePriceData['billing_scheme'] ?? 'per_unit')
                    || ($existingPrice->tiers_mode ?? null) !== ($stripePriceData['tiers_mode'] ?? null)
                    || self::comparableTiers($existingPrice->tiers ?? []) !== self::comparableTiers($stripePriceData['tiers'] ?? [])
                    // Compared order-INSENSITIVELY: these are maps, and the two sides
                    // come from different places -- Stripe returns its own key order,
                    // we build ours. A plain json_encode compare called identical
                    // pricing "changed", archiving a live price and creating a
                    // replacement, which churns the price id and orphans whatever
                    // referenced it. `tiers` above stays ordered: it is a list.
                    || ! self::sameShape($existingPrice->transform_quantity ?? [], $stripePriceData['transform_quantity'] ?? [])
                    || self::comparableCustomAmount($existingPrice->custom_unit_amount ?? null) !== self::comparableCustomAmount($stripePriceData['custom_unit_amount'] ?? null);

                if ($pricingChanged) {
                    // Prices are immutable: archive the old one, then create its
                    // replacement. If either fails, external_id still names the
                    // old price, so the next sync does this again.
                    $this->stripe->prices->update($price->external_id, ['active' => false]);
                    $this->createStripePrice($price, $stripePriceData);
                } else {
                    // Just update metadata/active status
                    $updates = [
                        'active' => $price->active ?? true,
                        'metadata' => $stripePriceData['metadata'],
                    ];

                    // Changing ONLY the lookup key leaves pricing untouched,
                    // so it lands here rather than in the archive-and-replace
                    // branch. Omitting it would make that edit a silent
                    // no-op: saved locally, never sent, and a lookup by the
                    // new key finds nothing.
                    if ($price->lookup_key) {
                        $updates['lookup_key'] = $price->lookup_key;
                        $updates['transfer_lookup_key'] = true;
                    }

                    $this->stripe->prices->update($price->external_id, $updates);
                }
            } else {
                $this->createStripePrice($price, $stripePriceData);
            }

            return $price;
        } catch (ApiErrorException $e) {
            // Log error and rethrow or handle gracefully
            Log::error('Stripe price sync failed', [
                'price_id' => $price->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * The price Stripe holds, or null when Stripe says there is none.
     *
     * Any other error is thrown: after a timeout or a rate limit the price may well
     * exist, and creating it again would leave two on sale.
     */
    private function findStripePrice(string $id): ?StripeObject
    {
        try {
            // Stripe leaves the tiers out unless they are asked for.
            return $this->stripe->prices->retrieve($id, ['expand' => ['tiers']]);
        } catch (ApiErrorException $e) {
            if ($e->getStripeCode() === ErrorObject::CODE_RESOURCE_MISSING) {
                return null;
            }

            throw $e;
        }
    }

    /** @param  array<string, mixed>  $data */
    private function createStripePrice(Price $price, array $data): void
    {
        // external_id still names the price this one replaces, if there is one.
        $key = StripeIdempotencyKey::for('price', $price->id, $data, $price->external_id);
        $price->external_id = $this->stripe->prices->create($data, array_filter(['idempotency_key' => $key]))->id;
        $price->save();
    }

    /**
     * Sync a Product and all its Prices to Stripe.
     */
    public function syncProductAndPrices(Product $product): Product
    {
        // Sync product first
        $this->syncProduct($product);

        // Sync all prices for this product
        foreach ($product->prices as $price) {
            $this->syncPrice($price);
        }

        return $product->fresh();
    }

    /**
     * Do two unit amounts mean the same money?
     *
     * `null` is a real value here — a `tiered` or `custom_unit_amount` price has
     * no unit amount, and Stripe returns null for it — so `null` and `0` must
     * compare as DIFFERENT: one is "the tiers carry the money", the other is
     * free.
     *
     * Everything non-null is compared as an integer. The two sides come from
     * different places: Stripe's SDK hands back an int, while this side may hold
     * a numeric string depending on the driver and the cast. `!==` between
     * `"1999"` and `1999` is a difference, and a false difference here archives
     * a live price and creates a replacement, churning the price id and
     * orphaning whatever referenced it — silently. That is the same failure the
     * `sameShape` comparison below exists to prevent, on a scalar.
     */
    protected static function sameAmount(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        return (int) $a === (int) $b;
    }

    /**
     * Tiers in one form, so the ones Stripe returns compare with the ones it was
     * sent. Stripe returns every amount twice (`unit_amount` and
     * `unit_amount_decimal`), null for what was left out, and `up_to: null` for the
     * `inf` it was given.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function comparableTiers(mixed $tiers): array
    {
        $amount = static function (mixed $decimal, mixed $whole): string {
            $value = (string) ($decimal ?? $whole ?? 0);

            return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
        };

        return array_map(static fn (array $tier): array => [
            (string) ($tier['up_to'] ?? 'inf'),
            $amount($tier['flat_amount_decimal'] ?? null, $tier['flat_amount'] ?? null),
            $amount($tier['unit_amount_decimal'] ?? null, $tier['unit_amount'] ?? null),
        ], array_values(json_decode((string) json_encode($tiers), true) ?? []));
    }

    /**
     * The limits of a customer-chosen amount, or null when there is none. Stripe
     * takes `enabled` but does not return it, and returns null for a limit that
     * was left out.
     *
     * @return array{0: ?int, 1: ?int, 2: ?int}|null
     */
    private static function comparableCustomAmount(mixed $custom): ?array
    {
        $custom = json_decode((string) json_encode($custom), true);
        if (! $custom || ! ($custom['enabled'] ?? true)) {
            return null;
        }

        return array_map(
            static fn (string $limit): ?int => isset($custom[$limit]) ? (int) $custom[$limit] : null,
            ['maximum', 'minimum', 'preset'],
        );
    }

    /** Deep equality that ignores map key order. Lists keep theirs. */
    protected static function sameShape(mixed $a, mixed $b): bool
    {
        $a = is_object($a) ? json_decode((string) json_encode($a), true) : $a;
        $b = is_object($b) ? json_decode((string) json_encode($b), true) : $b;

        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }

        if (array_is_list($a) || array_is_list($b)) {
            if (! array_is_list($a) || ! array_is_list($b) || count($a) !== count($b)) {
                return false;
            }

            foreach ($a as $i => $item) {
                if (! self::sameShape($item, $b[$i])) {
                    return false;
                }
            }

            return true;
        }

        ksort($a);
        ksort($b);

        if (array_keys($a) !== array_keys($b)) {
            return false;
        }

        foreach ($a as $k => $v) {
            if (! self::sameShape($v, $b[$k])) {
                return false;
            }
        }

        return true;
    }

}

