<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Cache;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Saloon\Enums\Method;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

final class ResponseCache
{
    private const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    private const VARY_HEADERS = ['accept', 'authorization', 'cookie', 'origin', 'x-membergy-cms-token'];

    private const STORED_HEADERS = [
        'Content-Type',
        'Cache-Control',
        'ETag',
        'Last-Modified',
        'Vary',
        'X-Membergy-Contract-Version',
    ];

    public function __construct(
        private readonly CacheInterface $publicStore,
        private readonly ?CacheInterface $memberStore = null,
        private readonly CacheOptions $options = new CacheOptions,
        private readonly CacheClock $clock = new SystemCacheClock,
        private readonly ?LockProvider $publicLockProvider = null,
    ) {}

    public function context(
        PendingRequest $pendingRequest,
        string $scope,
        string $credentialFingerprint = '',
        bool $website = false,
        ?string $variant = null,
        ?string $resource = null,
        string $namespace = '',
        bool $matchesGuest = true,
    ): ?CacheContext {
        $store = $this->storeForScope($scope);
        if ($store === null) {
            return null;
        }

        $resource ??= $this->resourceFor($pendingRequest);
        $group = 'resource:'.$resource;
        $generations = [$this->generation($store, '', 'all'), $this->generation($store, '', $group)];
        if ($namespace !== '') {
            $generations[] = $this->generation($store, $namespace, 'all');
            $generations[] = $this->generation($store, $namespace, $group);
        }
        $variant ??= serialize([
            $pendingRequest->getMethod()->value,
            (string) $pendingRequest->getUri(),
            $pendingRequest->headers()->get('Accept', 'application/json'),
        ]);
        $identity = serialize([
            'upstream-v1', // Entries from before upstream capture may contain application content.
            $namespace,
            $generations,
            $scope,
            $credentialFingerprint,
            $variant,
        ]);
        $key = hash('sha256', $this->options->prefix.'|response|'.$identity);
        $websiteKey = $scope === 'public' && $matchesGuest ? hash('sha256', $this->options->prefix.'|guest-response|'.$identity) : null;

        return new CacheContext(
            $store,
            $key,
            $resource,
            $scope,
            $this->options->ttlFor($resource) > 0 ? $this->entry($store, $key) : null,
            $website && $websiteKey !== null,
            $websiteKey,
            $website && $websiteKey !== null ? $this->entry($store, $websiteKey) : null,
        );
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    public function timestamp(): float
    {
        return $this->clock instanceof SystemCacheClock ? microtime(true) : (float) $this->now();
    }

    public function websiteEnabled(): bool
    {
        return $this->options->websiteEnabled;
    }

    public function refreshLock(CacheContext $context, int $lease): ?Lock
    {
        return $context->websiteKey === null
            ? null
            : $this->publicLockProvider?->lock(hash('sha256', 'membergy-refresh|'.$context->websiteKey), $lease);
    }

    public function isFresh(CacheEntry $entry, int $now): bool
    {
        return $entry->isFresh($now)
            && (! $entry->freshOnly || $this->timestamp() < min(
                $entry->freshUntil ?? $entry->expiresAt,
                $entry->storedAt + $this->options->websiteTtl,
            ));
    }

    public function forget(CacheContext $context): void
    {
        $context->store->delete($context->key);
    }

    public function forgetVariant(CacheContext $context): void
    {
        try {
            $this->forget($context);
        } finally {
            if ($context->websiteKey !== null) {
                $context->store->delete($context->websiteKey);
            }
        }
    }

    public function invalidatesVariant(CacheContext $context, Response $response): bool
    {
        $reuseContext = $response->status() === 200 && ! $context->website ? null : $context;

        return in_array($response->status(), [401, 403, 404, 410], true)
            || ! $this->allowsReuse($response, $reuseContext);
    }

    public function store(
        CacheContext $context,
        Response $response,
        ?Response $upstream = null,
        ?float $receivedAt = null,
        float $transitSeconds = 0,
        float $processingSeconds = 0,
    ): void {
        $upstream ??= $response;
        if ($this->invalidatesVariant($context, $upstream) || $this->invalidatesVariant($context, $response)) {
            $this->forgetVariant($context);

            return;
        }

        if ($response->status() !== 200 || $upstream->status() !== 200) {
            return;
        }

        $body = $upstream->body();
        if ($response !== $upstream && ($response->body() !== $body
            || $response->getPsrResponse()->withoutHeader('Cache-Control')->getHeaders()
                !== $upstream->getPsrResponse()->withoutHeader('Cache-Control')->getHeaders())) {
            return;
        }

        $storedAt = $this->timestamp();
        $receivedAt ??= $storedAt;
        $processingSeconds = max($processingSeconds, $storedAt - $receivedAt);
        $initial = $this->lifetime($context, $upstream, $receivedAt, $transitSeconds, $processingSeconds);
        $final = $response === $upstream ? $initial : $this->lifetime($context, $response, $receivedAt, $transitSeconds, $processingSeconds);
        if ($initial === null || $final === null || $initial['guest'] !== $final['guest']) {
            $this->discardResponse($context);

            return;
        }

        $guest = $initial['guest'];
        $now = (int) $storedAt;
        $ttlLimit = PHP_INT_MAX - max(0, $now);
        $remaining = min($initial['ttl'], $final['ttl']);
        $ttl = $remaining >= $ttlLimit ? $ttlLimit : (int) ceil($remaining);
        $staleTtl = min($initial['stale'], $final['stale'], PHP_INT_MAX - max(0, $now) - $ttl);
        $entry = new CacheEntry(
            body: $body,
            status: $upstream->status(),
            headers: $this->storedHeaders($upstream),
            storedAt: $now,
            expiresAt: $now + $ttl,
            staleUntil: $now + $ttl + $staleTtl,
            ttl: $ttl,
            staleTtl: $staleTtl,
            freshOnly: $guest,
            freshUntil: $guest ? $storedAt + $remaining : null,
        );

        if ($guest && $context->websiteKey !== null) {
            $this->forget($context);
            $context->store->set($context->websiteKey, $entry->toArray(), $ttl);

            return;
        }

        if ($context->website && $context->websiteKey !== null) {
            $context->store->delete($context->websiteKey);
        }
        $context->store->set($context->key, $entry->toArray(), $ttl + $staleTtl);
    }

    /** @return array{guest: bool, ttl: int|float, stale: int}|null */
    private function lifetime(
        CacheContext $context,
        Response $response,
        float $receivedAt,
        float $transitSeconds,
        float $processingSeconds,
    ): ?array {
        $control = $this->cacheControl($response) ?? [];
        $isPublic = $control['public'] ?? null;
        $isPrivate = $control['private'] ?? null;
        $scopeIsPublic = $context->scope === 'public';
        $guest = $context->website && $this->hasPrivateGuestPolicy($control);
        $compatible = $guest || ($scopeIsPublic
            ? $isPublic === true && $isPrivate === null
            : $isPrivate === true && $isPublic === null);
        if (! $compatible || ! $this->isJson($response)) {
            return null;
        }

        $body = $response->body();
        $emptyHead = $response->getPsrRequest()->getMethod() === Method::HEAD->value && $body === '';
        if (! $emptyHead && ! json_validate($body)) {
            return null;
        }

        $serverTtl = $this->maxAge($context, $control) ?? 0;
        $configuredTtl = $guest ? $this->options->websiteTtl : $this->options->ttlFor($context->resource);
        $age = $guest ? $this->guestAge($response, $receivedAt, $transitSeconds, $processingSeconds) : $this->age($response);
        if ($age === null || $serverTtl <= $age || $configuredTtl <= 0) {
            return null;
        }

        return [
            'guest' => $guest,
            'ttl' => min($serverTtl - $age, $configuredTtl),
            'stale' => $guest ? 0 : min($this->options->staleTtl, max(
                $this->seconds($control['stale-if-error'] ?? null),
                $this->seconds($control['stale-while-revalidate'] ?? null),
            )),
        ];
    }

    public function allowsReuse(Response $response, ?CacheContext $context = null): bool
    {
        $control = $this->cacheControl($response);
        $psr = $response->getPsrResponse();
        if ($control === null || isset($control['no-store']) || isset($control['no-cache']) || $psr->hasHeader('Set-Cookie')) {
            return false;
        }

        $websiteResponse = $context?->website === true && $response->status() === 200;
        if ($context !== null && ! $websiteResponse && isset($control[$context->scope === 'public' ? 'private' : 'public'])) {
            return false;
        }

        $allowedVary = self::VARY_HEADERS;
        // The website context also requires the ordinary sender and the prepared header allowlist.
        if ($websiteResponse && $this->hasPrivateGuestPolicy($control) && $this->isJson($response)
            && ! $response->getPsrRequest()->hasHeader('Referer') && ! $response->getPsrRequest()->hasHeader('X-Livewire')) {
            $allowedVary = [...$allowedVary, 'referer', 'x-livewire'];
        }

        return ! $psr->hasHeader('Vary') || array_diff(
            array_map('trim', explode(',', strtolower($psr->getHeaderLine('Vary')))), $allowedVary,
        ) === [];
    }

    /** @param array<string, string|true> $control */
    private function hasPrivateGuestPolicy(array $control): bool
    {
        return ($control['private'] ?? null) === true && ! isset($control['public'])
            && ($control['must-revalidate'] ?? null) === true && ! isset($control['s-maxage'])
            && $this->seconds($control['max-age'] ?? null) > 0;
    }

    public function touch(CacheContext $context, CacheEntry $entry, Response ...$policies): CacheEntry
    {
        $ttl = $entry->ttl;
        $staleTtl = $entry->staleTtl;
        foreach ($policies as $policy) {
            $control = $this->cacheControl($policy) ?? [];
            if (isset($control['must-revalidate'])) {
                $staleTtl = 0;
            }
            $maxAge = $this->maxAge($context, $control);
            if ($maxAge !== null) {
                $age = $this->age($policy);
                $ttl = min($ttl, $age === null ? 0 : max(0, $maxAge - $age));
            }
        }

        if ($ttl === 0) {
            $this->forget($context);

            return $entry;
        }

        $entry = $entry->revalidated($this->now(), $ttl, $staleTtl);
        $context->store->set(
            $context->key,
            $entry->toArray(),
            $entry->ttl + $entry->staleTtl,
        );

        return $entry;
    }

    public function restore(Response $response, CacheEntry $entry): Response
    {
        $pendingRequest = $response->getPendingRequest();
        $factories = $pendingRequest->getFactoryCollection();
        $psrResponse = $factories->responseFactory
            ->createResponse($entry->status)
            ->withBody($factories->streamFactory->createStream($entry->body));

        foreach ($entry->headers as $name => $value) {
            $psrResponse = $psrResponse->withHeader($name, $value);
        }

        $responseClass = $pendingRequest->getResponseClass();
        $cached = $responseClass::fromPsrResponse(
            psrResponse: $psrResponse,
            pendingRequest: $pendingRequest,
            psrRequest: $response->getPsrRequest(),
        );
        $cached->setCached(true);

        return $cached;
    }

    public function invalidate(?string $resource = null, string $namespace = ''): void
    {
        if ($resource !== null && preg_match('/^[a-z0-9-]+$/', $resource) !== 1) {
            throw new \InvalidArgumentException('The Membergy cache resource is invalid.');
        }

        $generation = $resource === null ? 'all' : 'resource:'.$resource;
        $stores = [$this->publicStore];
        if ($this->memberStore !== null && $this->memberStore !== $this->publicStore) {
            $stores[] = $this->memberStore;
        }

        foreach ($stores as $store) {
            if (! $store->set($this->generationKey($namespace, $generation), bin2hex(random_bytes(12)))) {
                throw new RuntimeException('Unable to invalidate the Membergy response cache.');
            }
        }
    }

    public function resourceFor(PendingRequest $pendingRequest): string
    {
        $path = trim((string) parse_url($pendingRequest->getUrl(), PHP_URL_PATH), '/');

        if (preg_match(
            '#/content/(post-categories|pages|posts|menus|images?|files?|events|boilerplates|newsletter|search)(?:/|$)#',
            $path,
            $matches,
        ) === 1) {
            return match ($matches[1]) {
                'image', 'images' => 'images',
                'file', 'files' => 'files',
                default => $matches[1],
            };
        }

        if (str_contains($path, '/me/')) {
            return 'self-service';
        }

        if (str_contains($path, '/forms/')) {
            return 'forms';
        }

        if (str_contains($path, '/auth/') || str_ends_with($path, '/token')) {
            return 'auth';
        }

        return 'other';
    }

    /** @return array<string, string> */
    private function storedHeaders(Response $response): array
    {
        $headers = [];
        foreach (self::STORED_HEADERS as $name) {
            $value = $this->headerLine($response, $name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    private function headerLine(Response $response, string $name): string
    {
        return $response->getPsrResponse()->getHeaderLine($name);
    }

    private function isJson(Response $response): bool
    {
        $types = $response->getPsrResponse()->getHeader('Content-Type');
        $type = strtolower(trim(explode(';', $types[0] ?? '', 2)[0]));

        return count($types) === 1 && preg_match('~\Aapplication/(?:json|[a-z0-9._+-]+\+json)\z~', $type) === 1;
    }

    /** @return array<string, string|true>|null */
    private function cacheControl(Response $response): ?array
    {
        $line = strtolower($this->headerLine($response, 'Cache-Control'));
        if ($line === '') {
            return [];
        }

        $directives = [];
        foreach (explode(',', $line) as $directive) {
            if (preg_match('/\A([a-z][a-z0-9_-]*)(?:[ \t]*=[ \t]*("[0-9]+"|[a-z0-9._-]+))?\z/', trim($directive), $parts) !== 1
                || isset($directives[$parts[1]])) {
                return null;
            }

            $directives[$parts[1]] = isset($parts[2]) ? trim($parts[2], '"') : true;
        }

        return $directives;
    }

    private function seconds(string|bool|null $value): int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    /** @param array<string, string|true> $control */
    private function maxAge(CacheContext $context, array $control): ?int
    {
        $value = $context->scope === 'public' && isset($control['s-maxage']) ? $control['s-maxage'] : ($control['max-age'] ?? null);

        return $value === null ? null : $this->seconds($value);
    }

    private function age(Response $response): ?int
    {
        $values = $response->getPsrResponse()->getHeader('Age');
        if ($values === []) {
            return 0;
        }

        return count($values) === 1 && ctype_digit($values[0]) ? (int) $values[0] : null;
    }

    private function guestAge(Response $response, float $receivedAt, float $transitSeconds, float $processingSeconds): ?float
    {
        $age = $this->age($response);
        if ($age === null) {
            return null;
        }

        $dates = $response->getPsrResponse()->getHeader('Date');
        $apparentAge = 0.0;
        if ($dates !== []) {
            $date = count($dates) === 1 ? DateTimeImmutable::createFromFormat('!'.self::HTTP_DATE_FORMAT, $dates[0], new DateTimeZone('GMT')) : false;
            if ($date === false || $date->format(self::HTTP_DATE_FORMAT) !== $dates[0]) {
                return null;
            }
            $apparentAge = max(0.0, $receivedAt - $date->getTimestamp());
        }

        // Apparent age and Age plus transit are both estimates of age at receipt.
        return max($apparentAge, $age + $transitSeconds) + $processingSeconds;
    }

    private function discardResponse(CacheContext $context): void
    {
        if ($context->website) {
            $this->forgetVariant($context);
        } else {
            $this->forget($context);
        }
    }

    private function entry(CacheInterface $store, string $key): ?CacheEntry
    {
        $value = $store->get($key);

        return is_array($value) ? CacheEntry::fromArray($value) : null;
    }

    private function storeForScope(string $scope): ?CacheInterface
    {
        return $scope === 'public' ? $this->publicStore : $this->memberStore;
    }

    private function generation(CacheInterface $store, string $namespace, string $name): string
    {
        $value = $store->get($this->generationKey($namespace, $name), '1');

        return is_string($value) || is_int($value) ? (string) $value : '1';
    }

    private function generationKey(string $namespace, string $name): string
    {
        return hash('sha256', serialize([$this->options->prefix, 'generation', $namespace, $name]));
    }
}
