<?php

declare(strict_types=1);

namespace LaravelCatalog;

/**
 * The idempotency key of a Stripe create. When Stripe did the create but its answer
 * was lost, the next sync sends the same key and gets that object back instead of
 * making a second one.
 *
 * `fancy-catalog-js` (`stripeIdempotencyKey`) and `fancy-catalog-py`
 * (`stripe_idempotency_key`) give the same key for the same parameters.
 *
 * @internal
 *
 * @see https://docs.stripe.com/api/idempotent_requests
 */
final class StripeIdempotencyKey
{
    /** Change it whenever the key is made in another way. */
    private const VERSION = 'catalog-v1';

    /**
     * Everything the create sends is in the key, because Stripe refuses a used key
     * with other parameters. So is the Stripe id being replaced: without it, an
     * amount changed and changed back would get the archived first price.
     *
     * Null for a row without an id. Two such rows can look the same, and with one key
     * Stripe would give both the same object.
     *
     * @param  'product'|'price'  $kind
     * @param  array<string, mixed>  $params
     */
    public static function for(string $kind, int|string|null $id, array $params, ?string $replaces = null): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $pairs = self::pairs($params);
        usort($pairs, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return self::VERSION.'-'.hash('sha256', json_encode(
            [self::VERSION, $kind, (string) $id, (string) $replaces, $pairs],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
                | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * The parameters as names and texts, the way the Stripe SDK sends them:
     * `['recurring[interval]', 'month']`. A number and the same number as text are
     * one value to Stripe, and a row read back from a database may hold either.
     *
     * @param  array<array-key, mixed>  $params
     * @return list<array{0: string, 1: string}>
     */
    private static function pairs(array $params, string $parent = ''): array
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $name = $parent === '' ? (string) $key : "{$parent}[{$key}]";
            if (is_array($value)) {
                array_push($pairs, ...self::pairs($value, $name));
            } else {
                $pairs[] = [$name, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
            }
        }

        return $pairs;
    }
}
