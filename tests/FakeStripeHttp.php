<?php

declare(strict_types=1);

namespace LaravelCatalog\Tests;

use Closure;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Throwable;

/**
 * Stripe at the HTTP seam: the real SDK builds each request, nothing leaves the
 * process, and `$requests` holds what would have gone on the wire.
 */
final class FakeStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>, headers: list<string>}> */
    public array $requests = [];

    /** Runs while a request is "in flight", so a test can edit a row mid-sync. */
    public ?Closure $during = null;

    /** @var array<string, mixed> What a `GET /v1/prices/{id}` answers. */
    public array $existingPrice = [];

    /**
     * Failures by request, such as `'post /v1/prices'`: an exception to throw, or
     * the HTTP status and the `error` body Stripe answers with.
     *
     * @var array<string, Throwable|array{0: int, 1: array<string, string>}>
     */
    public array $fail = [];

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
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params, 'headers' => $headers];

        if ($this->during) {
            ($this->during)($method, $path);
        }

        $failure = $this->fail["{$method} {$path}"] ?? null;
        if ($failure instanceof Throwable) {
            throw $failure;
        }
        if ($failure) {
            return [json_encode(['error' => $failure[1]]), $failure[0], []];
        }

        // Stripe leaves the tiers out unless the request expands them.
        $hidden = in_array('tiers', $params['expand'] ?? [], true) ? [] : ['tiers' => true];
        $body = $method === 'get' && str_starts_with($path, '/v1/prices/')
            ? array_diff_key($this->existingPrice, $hidden)
            : ['id' => (str_contains($path, 'prices') ? 'price_' : 'prod_').++$this->sequence, 'object' => 'fake'];

        return [json_encode($body), 200, []];
    }

    /** @return list<array<string, mixed>> The params of each request like `'post /v1/prices'`. */
    public function sent(string $request): array
    {
        return array_column(array_filter($this->requests, fn (array $r): bool => "{$r['method']} {$r['path']}" === $request), 'params');
    }

    /** @return list<string|null> The idempotency key of each create on a path, null where none was sent. */
    public function idempotencyKeys(string $path): array
    {
        $creates = array_filter($this->requests, fn (array $r): bool => $r['method'] === 'post' && $r['path'] === $path);

        return array_values(array_map(function (array $request): ?string {
            foreach ($request['headers'] as $header) {
                if (str_starts_with($header, 'Idempotency-Key: ')) {
                    return substr($header, strlen('Idempotency-Key: '));
                }
            }

            return null;
        }, $creates));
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
