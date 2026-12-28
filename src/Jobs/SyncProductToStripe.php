<?php

namespace LaravelCatalog\Jobs;

use LaravelCatalog\Models\Product;
use LaravelCatalog\Services\StripeCatalogService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * SyncProductToStripe
 * Created to sync a Product and all of its Prices to Stripe on a queue.
 * This keeps UI interactions fast and allows us to track last_synced_at timestamps.
 */
class SyncProductToStripe implements ShouldQueue
{
    use Queueable;

    /**
     * The product ULID to sync.
     */
    public string $productId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $productId)
    {
        $this->productId = $productId;
    }

    /**
     * Execute the job.
     */
    public function handle(StripeCatalogService $catalogService): void
    {
        $product = Product::query()
            ->with(['prices' => function ($query): void {
                $query->withoutTrashed();
            }])
            ->find($this->productId);

        if (! $product) {
            return;
        }

        // What each row held when it was read. Taken before the sync, which
        // saves the Stripe ids onto these same models.
        $sent = [];
        foreach ([$product, ...$product->prices] as $model) {
            $sent[] = [$model, $this->contents($model)];
        }

        $catalogService->syncProductAndPrices($product);

        foreach ($sent as [$model, $contents]) {
            $this->recordSync($model, $contents);
        }

        event(new \LaravelCatalog\Events\ProductSyncedToStripe($product->id));
    }

    /**
     * Stamp a row as synced, unless it was edited while the job ran.
     * Why: the columns have whole-second precision, so comparing times cannot
     * see an edit made in the same second. Comparing what the row holds can.
     *
     * @param  array<string, mixed>  $sent
     */
    private function recordSync(Model $model, array $sent): void
    {
        $model->getConnection()->transaction(function () use ($model, $sent): void {
            $current = $model->newQuery()->lockForUpdate()->find($model->getKey());

            if (! $current) {
                return;
            }

            if ($this->contents($current) === $sent) {
                $current->last_synced_at = Carbon::now();
            } elseif ($current->last_synced_at && ! $current->updated_at?->gt($current->last_synced_at)) {
                // Edited in the second of an earlier sync: that stamp would
                // still read as in sync.
                $current->last_synced_at = null;
            }

            // Recording a sync is not an edit. Moving updated_at here is what
            // left a product out of sync when the save fell in the next second.
            $current->timestamps = false;
            $current->save();
        });
    }

    /**
     * The stored columns, without the ones a sync itself writes.
     *
     * @return array<string, mixed>
     */
    private function contents(Model $model): array
    {
        return array_diff_key($model->getRawOriginal(), array_flip(['external_id', 'last_synced_at', 'updated_at']));
    }
}

