<?php

declare(strict_types=1);

namespace LaravelCatalog\Tests;

use Closure;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stripe at the HTTP seam: the real SDK builds each request, nothing leaves the
 * process, and `$requests` holds what would have gone on the wire.
 */
final class FakeStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** Runs while a request is "in flight", so a test can edit a row mid-sync. */
    public ?Closure $during = null;

    /** @var array<string, mixed> What a `GET /v1/prices/{id}` answers. */
    public array $existingPrice = [];

    private int $sequence = 0;

    public static function install(): self
    {
        config(['cashier.secret' => 'fake-not-a-key']);
        ApiRequestor::setHttpClient($fake = new self);

        return $fake;
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params];

        if ($this->during) {
            ($this->during)($method, $path);
        }

        $body = $method === 'get' && str_starts_with($path, '/v1/prices/')
            ? $this->existingPrice
            : ['id' => (str_contains($path, 'prices') ? 'price_' : 'prod_').++$this->sequence, 'object' => 'fake'];

        return [json_encode($body), 200, []];
    }

    /** @return array<string, mixed> The metadata of the last write to a path. */
    public function metadataSentTo(string $prefix): array
    {
        foreach (array_reverse($this->requests) as $request) {
            if ($request['method'] === 'post' && str_starts_with($request['path'], $prefix)) {
                return $request['params']['metadata'] ?? [];
            }
        }

        throw new \RuntimeException("Nothing was sent to {$prefix}.");
    }
}
