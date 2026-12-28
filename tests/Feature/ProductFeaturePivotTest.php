<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Models\ProductFeature;

/** `product_feature_configs.id` is a ULID primary key, so something must fill it. */
beforeEach(function () {
    $this->migrateCatalog();
    $this->product = Product::create(['name' => 'Pro']);
    $this->seats = ProductFeature::create(['key' => 'seats', 'name' => 'Seats', 'type' => 'resource']);
    $this->sso = ProductFeature::create(['key' => 'sso', 'name' => 'SSO', 'type' => 'boolean']);
});

it('attaches a feature and gives the row a ULID', function () {
    $this->product->productFeatures()->attach($this->seats->id, ['enabled' => true, 'included_quantity' => 5]);

    $row = DB::table('product_feature_configs')->sole();

    expect(Str::isUlid($row->id))->toBeTrue()
        ->and($row->product_id)->toBe($this->product->id)
        ->and($row->product_feature_id)->toBe($this->seats->id)
        ->and((int) $row->included_quantity)->toBe(5)
        ->and($row->created_at)->not->toBeNull();
});

it('syncs, keeping the id of a row that stays', function () {
    $this->product->productFeatures()->sync([$this->seats->id => ['included_quantity' => 5]]);
    $id = DB::table('product_feature_configs')->value('id');

    $changes = $this->product->productFeatures()->sync([
        $this->seats->id => ['included_quantity' => 9],
        $this->sso->id => ['enabled' => true],
    ]);

    expect($changes['attached'])->toBe([$this->sso->id])
        ->and($changes['updated'])->toBe([$this->seats->id])
        ->and(DB::table('product_feature_configs')->where('product_feature_id', $this->seats->id)->value('id'))->toBe($id)
        ->and((int) DB::table('product_feature_configs')->where('id', $id)->value('included_quantity'))->toBe(9);

    $this->product->productFeatures()->sync([$this->sso->id]);

    expect(DB::table('product_feature_configs')->pluck('product_feature_id')->all())->toBe([$this->sso->id]);
});

it('attaches from the feature side too', function () {
    $this->sso->products()->attach($this->product->id, ['enabled' => true]);

    expect($this->product->productFeatures()->sole()->key)->toBe('sso');
});

it('keeps an id the caller supplies, and leaves pivot values as they were', function () {
    $id = (string) Str::ulid();
    $this->product->productFeatures()->attach($this->seats->id, ['id' => $id, 'config' => '{"warn_at":80}']);

    expect(DB::table('product_feature_configs')->value('id'))->toBe($id);

    $pivot = $this->product->productFeatures()->sole()->pivot;

    // `config` stays the raw JSON string it always was: a cast would change
    // what an app that decodes it itself reads.
    expect($pivot)->toBeInstanceOf(Pivot::class)
        ->and($pivot->config)->toBe('{"warn_at":80}');
});

it('writes to a renamed pivot table', function () {
    config(['catalog.tables.product_feature_configs' => 'catalog_configs']);
    Illuminate\Support\Facades\Schema::rename('product_feature_configs', 'catalog_configs');

    $this->product->productFeatures()->attach($this->sso->id);

    expect(DB::table('catalog_configs')->count())->toBe(1);
});
