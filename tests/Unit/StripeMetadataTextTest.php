<?php

declare(strict_types=1);

use LaravelCatalog\StripeMetadata;

/** The Node and Python packages run this same file, so all three send the same text. */
dataset('strings', function () {
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/stripe-metadata-strings.json'), true, 512, JSON_THROW_ON_ERROR);

    foreach ($cases as $case) {
        yield $case['name'] => [$case['value'], $case['text']];
    }
});

it('writes a value as the shared text', function (mixed $value, string $text) {
    expect(StripeMetadata::from(['key' => $value], []))->toBe(['key' => $text]);
})->with('strings');

it('does not depend on the serialize_precision setting', function () {
    $before = ini_set('serialize_precision', '17');

    try {
        expect(StripeMetadata::from(['key' => [0.1]], []))->toBe(['key' => '[0.1]']);
    } finally {
        ini_set('serialize_precision', (string) $before);
    }
});
