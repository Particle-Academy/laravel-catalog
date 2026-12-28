<?php

declare(strict_types=1);

use LaravelCatalog\CatalogManager;

/** Agents copy these examples as they are, so a method that does not exist breaks an app. */
it('names only Catalog methods that exist', function (string $doc) {
    preg_match_all('/Catalog::([a-z][A-Za-z]*)[(]/', (string) file_get_contents(__DIR__.'/../../'.$doc), $matches);

    $missing = array_filter(array_unique($matches[1]), fn (string $method): bool => ! method_exists(CatalogManager::class, $method));

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values($missing))->toBe([]);
})->with(['README.md', 'resources/boost/guidelines/core.blade.php']);

it('says so wherever it lists a setting nothing reads', function (string $doc) {
    $source = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
        $source .= file_get_contents($file->getPathname());
    }
    $text = (string) file_get_contents(__DIR__.'/../../'.$doc);

    foreach (['auto_sync_stripe', 'queue_connection', 'broadcast_channel'] as $key) {
        // If the package starts reading one, this fails and the docs change with it.
        expect($source)->not->toContain($key)
            ->and($text)->toContain($key);
    }
    expect($text)->toContain('Nothing in this package reads')
        ->and($text)->not->toContain("config('catalog.broadcast_channel'");
})->with(['README.md', 'resources/boost/guidelines/core.blade.php', 'config/catalog.php']);
