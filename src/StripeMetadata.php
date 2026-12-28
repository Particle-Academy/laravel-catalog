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

            $value = is_string($value) ? $value : self::json($value);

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

    /**
     * JSON exactly as JavaScript writes it, so every language sends Stripe the
     * same text. `json_encode` differs only in how it writes some floats.
     */
    private static function json(mixed $value): string
    {
        if (is_float($value)) {
            return self::number($value);
        }

        if (! is_array($value)) {
            return json_encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR,
            );
        }

        if (array_is_list($value)) {
            return '['.implode(',', array_map(self::json(...), $value)).']';
        }

        $pairs = [];
        foreach ($value as $key => $item) {
            $pairs[] = self::json((string) $key).':'.self::json($item);
        }

        return '{'.implode(',', $pairs).'}';
    }

    /** A float as JavaScript writes it: `5`, `0.00001`, `1.5e-7`, `1e+21`. */
    private static function number(float $value): string
    {
        if (! is_finite($value)) {
            return 'null';
        }
        if ($value === 0.0) {
            return '0';
        }

        // The shortest digits that read back as the same float, whatever the
        // `serialize_precision` setting is.
        [$mantissa, $exponent] = explode('E', sprintf('%.*H', -1, abs($value)).'E0');
        [$whole, $fraction] = explode('.', $mantissa.'.');
        $digits = ltrim($whole.$fraction, '0');
        $point = strlen($digits) - strlen($fraction) + (int) $exponent;
        $digits = rtrim($digits, '0');
        $count = strlen($digits);

        $text = match (true) {
            $point > 21 || $point <= -6 => $digits[0].($count > 1 ? '.'.substr($digits, 1) : '')
                .'e'.($point > 0 ? '+' : '-').abs($point - 1),
            $point <= 0 => '0.'.str_repeat('0', -$point).$digits,
            $point >= $count => str_pad($digits, $point, '0'),
            default => substr($digits, 0, $point).'.'.substr($digits, $point),
        };

        return ($value < 0 ? '-' : '').$text;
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
