<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Cache;

final readonly class CacheEntry
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $body,
        public int $status,
        public array $headers,
        public int $storedAt,
        public int $expiresAt,
        public int $staleUntil,
        public int $ttl,
        public int $staleTtl,
        public bool $freshOnly = false,
        public ?float $freshUntil = null,
    ) {}

    /** @param array<string, mixed> $value */
    public static function fromArray(array $value): ?self
    {
        $headers = $value['headers'] ?? null;
        if (! is_array($headers)) {
            return null;
        }

        $normalizedHeaders = [];
        foreach ($headers as $name => $header) {
            if (! is_string($name) || ! is_string($header)) {
                return null;
            }

            $normalizedHeaders[$name] = $header;
        }

        $body = $value['body'] ?? null;
        $status = $value['status'] ?? null;
        $storedAt = $value['stored_at'] ?? null;
        $expiresAt = $value['expires_at'] ?? null;
        $staleUntil = $value['stale_until'] ?? null;
        $ttl = $value['ttl'] ?? null;
        $staleTtl = $value['stale_ttl'] ?? null;
        $freshUntil = $value['fresh_until'] ?? null;

        if (
            ! is_string($body)
            || ! is_int($status)
            || ! is_int($storedAt)
            || ! is_int($expiresAt)
            || ! is_int($staleUntil)
            || ! is_int($ttl)
            || ! is_int($staleTtl)
            || ($freshUntil !== null && ! is_int($freshUntil) && ! is_float($freshUntil))
        ) {
            return null;
        }

        return new self(
            body: $body,
            status: $status,
            headers: $normalizedHeaders,
            storedAt: $storedAt,
            expiresAt: $expiresAt,
            staleUntil: $staleUntil,
            ttl: $ttl,
            staleTtl: $staleTtl,
            freshOnly: ($value['fresh_only'] ?? false) === true,
            freshUntil: $freshUntil,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'body' => $this->body,
            'status' => $this->status,
            'headers' => $this->headers,
            'stored_at' => $this->storedAt,
            'expires_at' => $this->expiresAt,
            'stale_until' => $this->staleUntil,
            'ttl' => $this->ttl,
            'stale_ttl' => $this->staleTtl,
            'fresh_only' => $this->freshOnly,
            'fresh_until' => $this->freshUntil,
        ];
    }

    public function isFresh(int $now): bool
    {
        return $this->storedAt <= $now && $this->expiresAt > $now;
    }

    public function isStaleUsable(int $now): bool
    {
        return ! $this->freshOnly && $this->storedAt <= $now && $this->staleUntil > $now;
    }

    public function revalidated(int $now, ?int $ttl = null, ?int $staleTtl = null): self
    {
        $ttl ??= $this->ttl;
        $staleTtl ??= $this->staleTtl;

        return new self(
            body: $this->body,
            status: $this->status,
            headers: $this->headers,
            storedAt: $now,
            expiresAt: $now + $ttl,
            staleUntil: $now + $ttl + $staleTtl,
            ttl: $ttl,
            staleTtl: $staleTtl,
            freshOnly: $this->freshOnly,
            freshUntil: $this->freshUntil,
        );
    }
}
