<?php

declare(strict_types=1);

use LaravelCatalog\Exceptions\MoneyPrecisionException;
use LaravelCatalog\Money;
use ParticleAcademy\Conformance\Conformance;

/*
 * The shared money table, plus the refusals a table of return values cannot
 * express. The Node and Python versions of this package run the same rows.
 */

/** Moved deliberately, with the range in composer.json. A pin that follows disk asserts nothing. */
const PINNED_SUITE_VERSION = '0.74.0';

it('runs the pinned suite version', function () {
    $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require-dev']['particle-academy/fancy-conformance'])->toBe('^'.PINNED_SUITE_VERSION);
    expect(Conformance::version())->toBe(PINNED_SUITE_VERSION);
});

it('agrees with shared/money-minor-units', function () {
    $summary = Conformance::runTable('shared/money-minor-units', static fn (array $case): mixed => match ($case['fn']) {
        'toMinorUnits' => Money::toMinorUnits($case['input']['amount'], $case['input']['exponent']),
        'formatMinorUnits' => Money::formatMinorUnits($case['input']['minor'], $case['input']['exponent']),
        'currencyExponent' => Money::currencyExponent($case['input']['currency']),
        'toMinorUnitsFor' => Money::toMinorUnitsFor($case['input']['amount'], $case['input']['currency']),
        'lineTotal' => Money::lineTotal($case['input']['unitAmount'], $case['input']['quantity']),
    });
    fwrite(STDERR, "\n".Conformance::formatSummary($summary)."\n");

    expect($summary['ok'])->toBeTrue(Conformance::formatSummary($summary));
    // Every row RAN: "ok" over zero rows would also be true.
    expect($summary['passed'])->toBe(34);
    expect($summary['skipped'])->toBe(0);
});

it('refuses more precision than the currency has', function (string $amount, int $exponent) {
    expect(fn () => Money::toMinorUnits($amount, $exponent))->toThrow(MoneyPrecisionException::class);
})->with([['0.005', 2], ['1.5', 0], ['1.0001', 3]]);

it('does not count trailing zeros as precision', function () {
    expect(Money::toMinorUnits('1.500', 2))->toBe(150);
    expect(Money::toMinorUnits('7.00', 0))->toBe(7);
});

it('refuses what is not an exact amount', function (mixed $amount) {
    expect(fn () => Money::toMinorUnits($amount))->toThrow(TypeError::class);
})->with([[19.99], [20.0], [true], [null], [[]]]);

it('refuses text that is not a plain decimal', function (string $amount) {
    expect(fn () => Money::toMinorUnits($amount))->toThrow(InvalidArgumentException::class);
})->with([[''], ['.'], ['-'], ['1,000.00'], ['$5'], ['1e3'], ['NaN'], ['1.2.3'], ['--1'], ['0x10'], ["1\n2"]]);

it('refuses a negative exponent', function () {
    expect(fn () => Money::toMinorUnits('1', -1))->toThrow(InvalidArgumentException::class);
    expect(fn () => Money::formatMinorUnits(1, -1))->toThrow(InvalidArgumentException::class);
});

it('reaches both ends of the integer range and refuses past them', function () {
    expect(Money::toMinorUnits('92233720368547758.07'))->toBe(PHP_INT_MAX);
    expect(Money::toMinorUnits('-92233720368547758.08'))->toBe(PHP_INT_MIN);
    expect(Money::formatMinorUnits(PHP_INT_MIN))->toBe('-92233720368547758.08');
    expect(fn () => Money::toMinorUnits('92233720368547758.08'))->toThrow(OverflowException::class);
    expect(fn () => Money::lineTotal(PHP_INT_MAX, 2))->toThrow(OverflowException::class);
});

it('looks the exponent up', function (string $currency, int $exponent) {
    expect(Money::currencyExponent($currency))->toBe($exponent);
})->with([['usd', 2], [' JPY ', 0], ['kwd', 3], ['XOF', 0], ['EUR', 2], ['UGX', 2], ['isk', 2], ['HUF', 2], ['TWD', 2]]);

// The examples on https://docs.stripe.com/currencies#special-cases.
it('converts an amount in a named currency', function (string $amount, string $currency, int $minor) {
    expect(Money::toMinorUnitsFor($amount, $currency))->toBe($minor);
})->with([
    ['5', 'UGX', 500], ['5.00', ' ugx ', 500], ['5', 'ISK', 500], ['-5', 'UGX', -500],
    ['10.45', 'HUF', 1045], ['800.45', 'TWD', 80045],
    ['19.99', 'USD', 1999], ['1000', 'JPY', 1000], ['1.005', 'KWD', 1005],
]);

it('refuses a fraction of a currency that cannot have one', function (string $amount, string $currency) {
    expect(fn () => Money::toMinorUnitsFor($amount, $currency))
        ->toThrow(MoneyPrecisionException::class, strtoupper($currency).' cannot have a fraction');
})->with([['5.50', 'UGX'], ['5.005', 'ugx'], ['0.01', 'ISK'], ['5.5', 'JPY']]);
