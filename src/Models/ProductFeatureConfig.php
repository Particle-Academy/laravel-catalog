<?php

namespace LaravelCatalog\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * ProductFeatureConfig pivot
 * Why: `product_feature_configs` has a ULID primary key with no default, so an
 * `attach()` or `sync()` without a pivot model inserts a row with no id and fails.
 *
 * No casts on purpose: `config` has always reached apps as the stored JSON string.
 */
class ProductFeatureConfig extends Pivot
{
    use HasUlids;

    /**
     * Resolve the table name from config (default `product_feature_configs`).
     */
    public function getTable(): string
    {
        return config('catalog.tables.product_feature_configs') ?? 'product_feature_configs';
    }
}
