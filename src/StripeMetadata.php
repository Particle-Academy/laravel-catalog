<?php

declare(strict_types=1);

namespace LaravelCatalog;

use LaravelCatalog\Exceptions\StripeMetadataException;

/**
 * Turns a model's metadata into what Stripe accepts: a flat map of strings.
 *
 * The app's database stays the source of truth and keeps its nested shape. A
 * nested value goes to Stripe as one JSON string under its top-level key, so it
 * can be read back whole. What cannot fit is refused by name before it is sent,
 * never cut short or left out.
 *
 * `fancy-catalog-js` (`stripeMetadata`) does the same.
 *
 * @internal
 *
 * @see https://docs.stripe.com/api/metadata
 */
final class StripeMetadata
{
    public const MAX_KEYS = 50;

    public const MAX_KEY_LENGTH = 40;

    public const MAX_VALUE_LENGTH = 500;

    /**
     * @param  array<array-key, mixed>  $metadata  The app's own metadata.
     * @param  array<string, mixed>  $internal  The package's keys, which win on a clash.
     * @return array<array-key, string>
     *
     * @throws StripeMetadataException
     */
    public static function from(array $metadata, array $internal): array
    {
        $out = [];

        foreach (array_replace($metadata, $internal) as $key => $value) {
            if ($value === null) {
                continue; // The Stripe SDK drops nulls too.
            }

            $value = is_string($value) ? $value : json_encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR,
            );

            self::check((string) $key, $value);
            $out[$key] = $value;
        }

        // Stripe reads an empty value as "no such key", so it takes no room.
        $held = array_filter($out, fn (string $value): bool => $value !== '');

        if (count($held) > self::MAX_KEYS) {
            throw new StripeMetadataException(sprintf(
                'Stripe metadata holds at most %d keys, and this has %d, including the %d this package adds.',
                self::MAX_KEYS,
                count($held),
                count(array_intersect_key($internal, $held)),
            ));
        }

        return $out;
    }

    private static function check(string $key, string $value): void
    {
        if (mb_strlen($key) > self::MAX_KEY_LENGTH) {
            throw new StripeMetadataException(sprintf(
                'Stripe metadata key "%s" is %d characters; the limit is %d.',
                $key, mb_strlen($key), self::MAX_KEY_LENGTH,
            ));
        }

        if (strpbrk($key, '[]') !== false) {
            throw new StripeMetadataException(sprintf(
                'Stripe metadata key "%s" contains square brackets, which Stripe does not allow.', $key,
            ));
        }

        if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            throw new StripeMetadataException(sprintf(
                'Stripe metadata value "%s" is %d characters as text; the limit is %d.',
                $key, mb_strlen($value), self::MAX_VALUE_LENGTH,
            ));
        }
    }
}
