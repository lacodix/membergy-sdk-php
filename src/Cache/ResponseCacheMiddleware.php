<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Cache;

use Illuminate\Contracts\Cache\Lock;
use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\Exceptions\TransportException;
use Lacodix\MembergySdk\Exceptions\UnsafeRequestException;
use Psr\Http\Message\RequestInterface;
use Saloon\Enums\Method;
use Saloon\Http\Faking\FakeResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use SensitiveParameter;
use Throwable;

final class ResponseCacheMiddleware
{
    private const MAX_WAIT_SECONDS = 2.0;

    private const MAX_LEASE_SECONDS = 120;

    private const POLL_MICROSECONDS = 50_000;

    private ?CacheContext $context = null;

    private ?CacheEntry $entry = null;

    private ?Response $upstream = null;

    private float $requestStartedAt = 0;

    private float $responseReceivedAt = 0;

    private ?float $receivedTimestamp = null;

    private bool $upstreamForbidsReuse = false;

    private bool $cacheHit = false;

    private Method $method;

    private string $resource = 'other';

    private ?string $variant = null;

    private bool $started = false;

    private ?string $initialKey = null;

    private bool $addedValidators = false;

    private bool $refetch = false;

    private bool $unconditional = false;

    private ?Lock $refreshLock = null;

    private float $leaseExpiresAt = 0;

    public function __construct(
        private readonly ResponseCache $cache,
        private readonly string $scope,
        private readonly string $credentialFingerprint = '',
        private readonly ?string $readUrl = null,
        private readonly ?string $readResource = null,
        private readonly bool $website = false,
        private readonly string $namespace = '',
    ) {}

    public function __invoke(PendingRequest $pendingRequest): PendingRequest|FakeResponse
    {
        $retry = $this->started;
        $this->started = true;
        $this->method = $pendingRequest->getMethod();
        $this->context = null;
        $this->entry = null;
        $this->upstream = null;
        $this->upstreamForbidsReuse = false;
        $this->cacheHit = false;
        $this->addedValidators = false;

        if ($this->unconditional && ($this->method !== Method::GET || $pendingRequest->hasFakeResponse())) {
            throw new UnsafeRequestException;
        }

        if (! in_array($this->method, [Method::GET, Method::HEAD], true)) {
            $this->resource = $this->cache->resourceFor($pendingRequest);

            return $pendingRequest;
        }

        if ($this->readUrl === null || ($retry && $this->initialKey === null) || $pendingRequest->hasFakeResponse()) {
            return $pendingRequest;
        }

        // All application request middleware has run. Check the same PSR request and
        // authentication boundary the sender will use, even when no send is needed.
        $psr = $pendingRequest->createPsrRequest();
        $expected = $pendingRequest->getFactoryCollection()->uriFactory->createUri($this->readUrl);
        $variant = $this->variant($psr);
        $validRoute = $variant !== null && $psr->getMethod() === $this->method->value
            && (string) $psr->getUri()->withQuery('') === (string) $expected && $this->canCacheRequest($pendingRequest);
        $callerValidators = $psr->hasHeader('If-None-Match') || $psr->hasHeader('If-Modified-Since');
        if ($this->unconditional && (! $validRoute || $variant !== $this->variant || $callerValidators)) {
            throw new UnsafeRequestException;
        }
        if (! $validRoute) {
            return $pendingRequest;
        }

        $website = $this->website && $this->method === Method::GET;
        $guestHeaders = array_diff(array_map('strtolower', array_keys($psr->getHeaders())), [
            'accept', 'host', 'user-agent', 'x-membergy-cms-token', 'if-none-match', 'if-modified-since',
        ]) === [];
        if ($website && ! $guestHeaders) {
            return $pendingRequest;
        }
        $matchesGuest = $this->scope === 'public' && $this->method === Method::GET && $guestHeaders
            && $this->canCacheGuestTransport($pendingRequest);
        if ($website && ! $matchesGuest) {
            return $pendingRequest;
        }
        $website = $website && $this->cache->websiteEnabled() && ! $callerValidators;

        $this->variant = $variant;

        try {
            $context = $this->loadContext($pendingRequest, $website, $matchesGuest);
        } catch (Throwable) {
            return $pendingRequest;
        }

        if ($context === null || ($retry && $context->key !== $this->initialKey)) {
            // A retry can only fill the generation and variant captured before the first send.
            return $pendingRequest;
        }

        $this->initialKey = $context->key;
        if ($this->unconditional || $callerValidators) {
            $this->context = $context;
            $this->requestStartedAt = $this->monotonicSeconds();

            return $pendingRequest;
        }
        if (($hit = $this->freshResponse($context)) !== null) {
            return $hit;
        }

        if ($website && $this->monotonicSeconds() >= $this->leaseExpiresAt) {
            $this->releaseRefreshLock();
            $context = $this->coordinateRefresh($pendingRequest, $context);
            if ($context instanceof FakeResponse) {
                return $context;
            }
            if ($context === null) {
                return $pendingRequest;
            }
        }

        $this->context = $context;
        $this->requestStartedAt = $this->monotonicSeconds();
        $this->entry = $context->entry;
        if ($this->entry === null) {
            return $pendingRequest;
        }

        if (! $this->entry->isStaleUsable($this->cache->now())) {
            try {
                $this->cache->forget($context);
            } catch (Throwable) {
                // A cache failure must never make the API unavailable.
            }

            $this->entry = null;

            return $pendingRequest;
        }

        $etag = $this->entry->headers['ETag'] ?? null;
        if (is_string($etag) && $etag !== '') {
            $pendingRequest->headers()->add('If-None-Match', $etag);
            $this->addedValidators = true;
        }

        $lastModified = $this->entry->headers['Last-Modified'] ?? null;
        if (is_string($lastModified) && $lastModified !== '') {
            $pendingRequest->headers()->add('If-Modified-Since', $lastModified);
            $this->addedValidators = true;
        }

        return $pendingRequest;
    }

    public function observeResponse(Response $response): void
    {
        if ($this->cacheHit || $this->context === null || $this->variant !== $this->variant($response->getPsrRequest())) {
            return;
        }

        $this->upstream = $response;
        $this->responseReceivedAt = $this->monotonicSeconds();
        $this->receivedTimestamp = $this->cache->timestamp();
        $this->upstreamForbidsReuse = $this->cache->invalidatesVariant($this->context, $response);
        if ($this->upstreamForbidsReuse) {
            $this->forgetVariant($this->context);
        } elseif ($response->status() === 200) {
            // PSR headers are immutable, but application middleware can edit the body stream in place.
            $this->upstream = null;
            try {
                $pending = $response->getPendingRequest();
                $body = $pending->getFactoryCollection()->streamFactory->createStream($response->body());
                $this->upstream = Response::fromPsrResponse(
                    $response->getPsrResponse()->withBody($body), $pending, $response->getPsrRequest(),
                );
            } catch (Throwable) {
                // Without a snapshot the application response is served uncached.
            }
        }
    }

    public function handleResponse(Response $response): Response
    {
        if (! in_array($this->method, [Method::GET, Method::HEAD], true)) {
            if ($response->successful()) {
                try {
                    $this->cache->invalidate($this->resource, $this->namespace);
                } catch (Throwable) {
                    // Writes must succeed even if consumer-side invalidation fails.
                }
            }

            return $response;
        }

        if ($this->cacheHit) {
            if ($this->context !== null && $this->cache->invalidatesVariant($this->context, $response)) {
                $this->forgetVariant($this->context);
            }

            return $response->setCached(true);
        }

        $upstream = $this->upstream;
        if ($this->context === null || $upstream === null || $this->variant !== $this->variant($response->getPsrRequest())) {
            return $response;
        }

        $notModified = $response->status() === 304 && $upstream->status() === 304;
        if ($this->upstreamForbidsReuse || $this->cache->invalidatesVariant($this->context, $response)) {
            if (! $this->upstreamForbidsReuse) {
                $this->forgetVariant($this->context);
            }
            $this->refetch = $notModified && $this->addedValidators && $this->method === Method::GET;

            return $response;
        }

        $canWrite = $this->refreshLock === null || $this->monotonicSeconds() < $this->leaseExpiresAt;
        if ($notModified && $this->entry !== null) {
            if ($canWrite) {
                try {
                    $this->cache->touch($this->context, $this->entry, $upstream, $response);
                } catch (Throwable) {
                    // The upstream validated the body even if the store cannot renew it.
                }
            }

            return $this->cache->restore($response, $this->entry);
        }

        if ($upstream->serverError() && $response->serverError() && $this->entry?->isStaleUsable($this->cache->now())) {
            try {
                return $this->cache->restore($response, $this->entry);
            } catch (Throwable) {
                return $response;
            }
        }

        if ($canWrite) {
            try {
                $this->cache->store(
                    $this->context,
                    $response,
                    $upstream,
                    receivedAt: $this->receivedTimestamp,
                    transitSeconds: $this->responseReceivedAt - $this->requestStartedAt,
                    processingSeconds: $this->monotonicSeconds() - $this->responseReceivedAt,
                );
            } catch (Throwable) {
                // Cache stores are an optimization and deliberately fail open.
            }
        }

        return $response;
    }

    public function prepareUnconditionalFetch(): bool
    {
        if (! $this->refetch) {
            return false;
        }

        $this->refetch = false;
        $this->unconditional = true;
        $this->releaseRefreshLock();

        return true;
    }

    private function forgetVariant(CacheContext $context): void
    {
        try {
            $this->cache->forgetVariant($context);
        } catch (Throwable) {
            // A cache failure must not replace the upstream response.
        }
    }

    public function releaseRefreshLock(): void
    {
        if ($this->refreshLock !== null) {
            try {
                $this->refreshLock->release();
            } catch (Throwable) {
                // A failed release must not replace the response or exception. The lease expires.
            }
        }

        $this->refreshLock = null;
        $this->leaseExpiresAt = 0;
    }

    private function loadContext(PendingRequest $request, bool $website, bool $matchesGuest = true): ?CacheContext
    {
        return $this->cache->context(
            $request,
            $this->scope,
            $this->credentialFingerprint,
            website: $website,
            variant: $this->variant,
            resource: $this->readResource,
            namespace: $this->namespace,
            matchesGuest: $matchesGuest,
        );
    }

    private function freshResponse(CacheContext $context): ?FakeResponse
    {
        $now = $this->cache->now();
        foreach ([$context->websiteEntry, $context->entry] as $entry) {
            if ($entry !== null && $this->cache->isFresh($entry, $now)) {
                $this->cacheHit = true;
                $this->context = $context;

                return new FakeResponse($entry->body, $entry->status, $entry->headers);
            }
        }

        return null;
    }

    private function coordinateRefresh(PendingRequest $request, CacheContext $context): CacheContext|FakeResponse|null
    {
        $timeout = $request->config()->get('timeout');
        if (! is_numeric($timeout) || (float) $timeout <= 0) {
            return $context;
        }
        $lease = $this->leaseSeconds($request, (float) $timeout);
        if ($lease === null) {
            return $context;
        }

        try {
            $lock = $this->cache->refreshLock($context, $lease);
            if ($lock === null) {
                return $context;
            }

            $deadline = $this->monotonicSeconds() + min(self::MAX_WAIT_SECONDS, (float) $timeout);
            $canAcquire = true;
            while (true) {
                if ($canAcquire) {
                    $this->refreshLock = $lock;
                    $this->leaseExpiresAt = $this->monotonicSeconds() + $lease;
                    if (! $lock->get()) {
                        $this->refreshLock = null;
                        $this->leaseExpiresAt = 0;
                    }
                }

                $latest = $this->loadContext($request, website: true);
                if ($latest === null || $latest->key !== $context->key) {
                    return null;
                }
                if (($hit = $this->freshResponse($latest)) !== null) {
                    return $hit;
                }
                if ($this->refreshLock !== null) {
                    return $latest;
                }

                $remaining = $deadline - $this->monotonicSeconds();
                if ($remaining <= 0) {
                    break;
                }
                usleep((int) min(self::POLL_MICROSECONDS, $remaining * 1_000_000));
                $canAcquire = $this->monotonicSeconds() < $deadline;
            }
        } catch (Throwable) {
            return null;
        }

        throw new TransportException;
    }

    private function leaseSeconds(PendingRequest $pending, float $timeout): ?int
    {
        $request = $pending->getRequest();
        $connector = $pending->getConnector();
        $tries = max(1, $request->tries ?? $connector->tries ?? 1);
        $interval = max(0, $request->retryInterval ?? $connector->retryInterval ?? 0) / 1000;
        $exponential = $request->useExponentialBackoff ?? $connector->useExponentialBackoff ?? false;
        $backoff = $interval > 0 ? $interval * ($exponential ? 2 ** ($tries - 1) - 1 : $tries - 1) : 0;
        $connectTimeout = $pending->config()->get('connect_timeout');
        $senderDelay = $pending->config()->get('delay', 0);
        if (! is_numeric($connectTimeout) || ! is_numeric($senderDelay)) {
            return null;
        }
        $delay = (max(0, $pending->delay()->get() ?? 0) + max(0, (float) $senderDelay)) / 1000;
        $lease = ceil($tries * (max($timeout, (float) $connectTimeout) + $delay) + $backoff + 1);

        return is_finite($lease) && $lease <= self::MAX_LEASE_SECONDS ? (int) $lease : null;
    }

    private function monotonicSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function canCacheRequest(PendingRequest $pendingRequest): bool
    {
        foreach (['auth', 'body', 'curl', 'form_params', 'handler', 'headers', 'json', 'multipart', 'query', 'stream_context'] as $name) {
            if ($pendingRequest->config()->get($name) !== null) {
                return false;
            }
        }

        return in_array($pendingRequest->config()->get('cookies'), [null, false], true);
    }

    private function canCacheGuestTransport(PendingRequest $pendingRequest): bool
    {
        $connector = $pendingRequest->getConnector();
        $config = $pendingRequest->config();

        // Guzzle can add conditional headers after the PSR request is prepared.
        return $connector instanceof MembergyConnector && $connector->usesOrdinarySender()
            && $config->get('cert') === null && $config->get('ssl_key') === null && $config->get('proxy') === null
            && $config->get('_conditional') === null;
    }

    private function variant(#[SensitiveParameter] RequestInterface $request): ?string
    {
        $accept = $request->getHeader('Accept');
        if ($request->hasHeader('Cookie') || $request->hasHeader('Origin') || $request->getBody()->getSize() !== 0
            || count($accept) !== 1 || trim($accept[0]) === '') {
            return null;
        }

        return hash('sha256', serialize([$request->getMethod(), (string) $request->getUri(), $accept[0]]));
    }
}
