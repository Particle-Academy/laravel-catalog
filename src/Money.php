<?php

declare(strict_types=1);

namespace LaravelCatalog;

use InvalidArgumentException;
use LaravelCatalog\Exceptions\MoneyPrecisionException;
use OverflowException;
use TypeError;

/**
 * Money in integer minor units, with no float anywhere in the path.
 *
 * A price's `unit_amount` is a whole number of the currency's smallest unit:
 * 1999 for $19.99, 1000 for JPY 1000, 1005 for KWD 1.005. `(int) (19.99 * 100)`
 * is 1998 in PHP as in every IEEE-754 language, and rounding only moves the
 * error (`8.615 * 1000` is 8614.999...). So the conversion works on the digits.
 *
 * Pinned by the shared `shared/money-minor-units` conformance suite, which the
 * Node and Python versions of this package also run.
 */
final class Money
{
    /**
     * Currencies whose amounts Stripe takes as they are. Stripe also lists UGX as
     * zero-decimal, but takes its amounts with two decimals: see below.
     */
    public const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * Currencies that have no fractions, but whose amounts Stripe takes with two
     * decimals that are always 00: 5 UGX is 500.
     * https://docs.stripe.com/currencies#special-cases
     */
    public const WHOLE_UNIT_CURRENCIES = ['ISK', 'UGX'];

    /**
     * Currencies with three minor digits. Stripe also wants these amounts to be
     * a multiple of 10. That is an API rule, not arithmetic, so it is not
     * enforced here.
     */
    public const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /**
     * How many minor digits Stripe's amounts in a currency have: 0, 2 or 3.
     */
    public static function currencyExponent(string $currency): int
    {
        $code = strtoupper(trim($currency));

        return match (true) {
            in_array($code, self::ZERO_DECIMAL_CURRENCIES, true) => 0,
            in_array($code, self::THREE_DECIMAL_CURRENCIES, true) => 3,
            default => 2,
        };
    }

    /**
     * An amount in a named currency to whole minor units: '5' UGX is 500.
     *
     * Unlike `toMinorUnits`, it knows the currency, so it also refuses a fraction
     * of one that has two decimals on Stripe but no fractions (ISK, UGX).
     *
     * @param  string|int  $amount
     *
     * @throws MoneyPrecisionException when the currency cannot have the amount's fraction
     * @throws InvalidArgumentException when it is not a plain decimal
     * @throws OverflowException when the result does not fit an int
     * @throws TypeError for anything but a string or an int
     */
    public static function toMinorUnitsFor(mixed $amount, string $currency): int
    {
        $code = strtoupper(trim($currency));
        $exponent = self::currencyExponent($code);

        if ($exponent === 0 || in_array($code, self::WHOLE_UNIT_CURRENCIES, true)) {
            try {
                self::toMinorUnits($amount, 0);
            } catch (MoneyPrecisionException) {
                throw new MoneyPrecisionException("{$code} cannot have a fraction. Round it deliberately before converting.");
            }
        }

        return self::toMinorUnits($amount, $exponent);
    }

    /**
     * A plain decimal amount to whole minor units, exactly. "19.99" is 1999.
     *
     * The parameter is `mixed` so that a float is REFUSED. Declared as
     * `string|int`, a caller without strict types would have its float turned
     * into a string on the way in, after the precision is already gone.
     *
     * @param  string|int  $amount
     *
     * @throws MoneyPrecisionException when the amount has more digits than the currency
     * @throws InvalidArgumentException when it is not a plain decimal
     * @throws OverflowException when the result does not fit an int
     * @throws TypeError for anything but a string or an int
     */
    public static function toMinorUnits(mixed $amount, int $exponent = 2): int
    {
        if (! is_string($amount) && ! is_int($amount)) {
            throw new TypeError(sprintf(
                'An amount must be a decimal string or an int, %s given. A float has already lost the digits this needs.',
                get_debug_type($amount),
            ));
        }
        self::assertExponent($exponent);

        if (preg_match('/^([+-]?)(?=[.]?[0-9])([0-9]*)(?:[.]([0-9]*))?$/D', trim((string) $amount), $m) !== 1) {
            throw new InvalidArgumentException('The amount is not a plain decimal number.');
        }

        $fraction = rtrim($m[3] ?? '', '0');
        if (strlen($fraction) > $exponent) {
            throw new MoneyPrecisionException(
                "The amount has more than {$exponent} decimal places. Round it deliberately before converting.",
            );
        }

        $digits = ltrim($m[2].str_pad($fraction, $exponent, '0'), '0');
        $minor = filter_var(($m[1] === '-' && $digits !== '' ? '-' : '').($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT);
        if ($minor === false) {
            throw new OverflowException('The amount does not fit an integer of minor units.');
        }

        return $minor;
    }

    /**
     * Whole minor units back to a plain decimal string. 7 is "0.07".
     *
     * No symbol, no separators, no locale: this is the machine form.
     */
    public static function formatMinorUnits(int $minor, int $exponent = 2): string
    {
        self::assertExponent($exponent);
        if ($exponent === 0) {
            return (string) $minor;
        }

        // ltrim, not abs(): abs(PHP_INT_MIN) is a float.
        $digits = str_pad(ltrim((string) $minor, '-'), $exponent + 1, '0', STR_PAD_LEFT);

        return ($minor < 0 ? '-' : '').substr($digits, 0, -$exponent).'.'.substr($digits, -$exponent);
    }

    /**
     * Unit amount times quantity, exactly.
     *
     * @throws OverflowException where PHP would quietly return a float
     */
    public static function lineTotal(int $unitAmount, int $quantity): int
    {
        $total = $unitAmount * $quantity;
        if (! is_int($total)) {
            throw new OverflowException('The line total does not fit an integer of minor units.');
        }

        return $total;
    }

    private static function assertExponent(int $exponent): void
    {
        if ($exponent < 0) {
            throw new InvalidArgumentException("A minor-unit exponent cannot be negative; got {$exponent}.");
        }
    }
}
