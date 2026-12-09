<?php

declare(strict_types=1);

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Lacodix\MembergySdk\Cache\CacheOptions;
use Lacodix\MembergySdk\Cache\ResponseCache;
use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\Exceptions\CmsAuthenticationException;
use Lacodix\MembergySdk\Exceptions\HttpRequestException;
use Lacodix\MembergySdk\Exceptions\RateLimitException;
use Lacodix\MembergySdk\Exceptions\ResourceNotFoundException;
use Lacodix\MembergySdk\Exceptions\UnsafeRequestException;
use Lacodix\MembergySdk\MembergyClient;
use Lacodix\MembergySdk\Requests\Content\ShowPageRequest;
use Lacodix\MembergySdk\Tests\Support\ArrayCache;
use Lacodix\MembergySdk\Tests\Support\MutableCacheClock;
use Lacodix\MembergySdk\Tests\Support\StrictArrayCache;
use Psr\Http\Message\RequestInterface;
use Saloon\Enums\Method;
use Saloon\Http\Auth\CertificateAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Saloon\Http\Senders\GuzzleSender;

/**
 * @return array{
 *   client: MembergyClient,
 *   public: ArrayCache,
 *   member: ArrayCache,
 *   clock: MutableCacheClock
 * }
 */
function cachedClient(
    MockClient $mock,
    ?string $token = null,
    ?ArrayCache $public = null,
    ?ArrayCache $member = null,
    ?MutableCacheClock $clock = null,
): array {
    $public ??= new ArrayCache;
    $member ??= new ArrayCache;
    $clock ??= new MutableCacheClock;
    $cache = new ResponseCache(
        publicStore: $public,
        memberStore: $member,
        options: new CacheOptions(
            prefix: 'membergy-test',
            defaultTtl: 60,
            staleTtl: 300,
            resourceTtls: ['pages' => 60],
        ),
        clock: $clock,
    );
    $connector = new MembergyConnector(
        baseUrl: 'https://api.membergy.test',
        tenant: 'demo',
        userToken: $token,
        responseCache: $cache,
        tries: 3,
        retryInterval: 0,
        cmsToken: testCmsToken(), );
    $connector->withMockClient($mock);

    return [
        'client' => MembergyClient::fromConnector($connector),
        'public' => $public,
        'member' => $member,
        'clock' => $clock,
    ];
}

/** @return array<string, string> */
function publicCacheHeaders(string $etag = '"page-v1"'): array
{
    return [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'public, max-age=60, s-maxage=60, stale-while-revalidate=300, stale-if-error=300',
        'ETag' => $etag,
        'Last-Modified' => 'Tue, 11 Aug 2026 10:00:00 GMT',
        'Vary' => 'Accept, Authorization, Cookie',
        'X-Membergy-Contract-Version' => 'cms-v1',
    ];
}

it('reuses an explicitly fresh guest page across independent clients on the same store', function (bool $hasVary) {
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Synthetic guest page';
    $headers = guestWebsiteCacheHeaders();
    if (! $hasVary) {
        unset($headers['Vary']);
    }
    $response = MockResponse::make($payload, 200, $headers);
    $mock = new MockClient([ShowPageRequest::class => static function (PendingRequest $pending) use ($response): MockResponse {
        $request = $pending->createPsrRequest();
        expect($request->hasHeader('Referer'))->toBeFalse()
            ->and($request->hasHeader('X-Livewire'))->toBeFalse();

        return $response;
    }]);
    $store = new StrictArrayCache;

    for ($request = 0; $request < 2; $request++) {
        $client = new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken());
        $client = $client->withCache($store);
        $client->connector()->withMockClient($mock);
        $sender = $client->connector()->sender();
        assert($sender instanceof GuzzleSender);
        $sender->getHandlerStack()->resolve();

        expect($client->content()->pages()->find('willkommen')->title)->toBe('Synthetic guest page');
    }

    $mock->assertSentCount(1);
})->with([true, false]);

it('keeps sending when a response cannot opt in to guest website caching', function (array $headers, bool $isJson) {
    $payload = $isJson ? contractFixture('pages/show.json') : '<html>synthetic</html>';
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make($payload, 200, $headers)]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken());
    $client = $client->withCache(new ArrayCache);
    $client->connector()->withMockClient($mock);

    foreach ([1, 2] as $request) {
        $read = fn () => $client->content()->pages()->find('willkommen');
        if ($isJson) {
            $read();
        } else {
            expect($read)->toThrow(JsonException::class);
        }
    }

    $mock->assertSentCount(2);
})->with([
    'missing policy' => [['Content-Type' => 'application/json'], true],
    'missing revalidation' => [['Content-Type' => 'application/json', 'Cache-Control' => 'private, max-age=900'], true],
    'no-store' => [[...guestWebsiteCacheHeaders(), 'Cache-Control' => 'private, max-age=900, must-revalidate, no-store'], true],
    'no-cache' => [[...guestWebsiteCacheHeaders(), 'Cache-Control' => 'private, max-age=900, must-revalidate, no-cache'], true],
    'unknown vary' => [[...guestWebsiteCacheHeaders(), 'Vary' => guestWebsiteCacheHeaders()['Vary'].', X-Preview-Mode'], true],
    'wildcard vary' => [[...guestWebsiteCacheHeaders(), 'Vary' => '*'], true],
    'sets cookie' => [[...guestWebsiteCacheHeaders(), 'Set-Cookie' => 'synthetic=yes'], true],
    'conflicting max-age' => [[...guestWebsiteCacheHeaders(), 'Cache-Control' => 'private, max-age=900, max-age=3600, must-revalidate'], true],
    'misleading media type' => [[...guestWebsiteCacheHeaders(), 'Content-Type' => 'text/jsons'], true],
    'non-JSON' => [[...guestWebsiteCacheHeaders(), 'Content-Type' => 'text/html'], false],
]);

it('keeps Referer and X-Livewire unsupported for legacy response Vary', function (?string $token) {
    $headers = guestWebsiteCacheHeaders();
    if ($token === null) {
        $headers['Cache-Control'] = 'public, max-age=60';
    }
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: $headers)]);
    ['client' => $client] = cachedClient($mock, $token);

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
})->with([null, 'synthetic-visitor']);

it('can disable the guest policy while leaving the short conditional policy active', function () {
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders()),
        MockResponse::make(contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders()),
        MockResponse::make(contractFixture('pages/show.json'), headers: publicCacheHeaders()),
    ]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken());
    $client = $client->withCache(new ArrayCache, options: new CacheOptions(
        resourceTtls: ['pages' => 60], websiteTtl: 0, websiteEnabled: false,
    ));
    $client->connector()->withMockClient($mock);

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(3);
});

it('uses the upstream guest cache directives even when application response middleware changes them', function () {
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: [
        'Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store',
    ])]);
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache(new ArrayCache);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response): Response {
        return Response::fromPsrResponse(
            $response->getPsrResponse()->withHeader('Cache-Control', guestWebsiteCacheHeaders()['Cache-Control']),
            $response->getPendingRequest(),
            $response->getPsrRequest(),
        );
    });

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
});

it('honors tighter response middleware policy before storing a response', function (bool $guest, string $directive) {
    $clock = new MutableCacheClock;
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $headers = $guest ? guestWebsiteCacheHeaders() : publicCacheHeaders();
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: $headers)]);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response) use ($guest, $directive): Response {
        $visibility = $guest ? 'private' : 'public';

        return Response::fromPsrResponse(
            $response->getPsrResponse()->withHeader('Cache-Control', "{$visibility}, {$directive}, must-revalidate"),
            $response->getPendingRequest(),
            $response->getPsrRequest(),
        );
    });

    $client->content()->pages()->find('willkommen');
    if ($directive !== 'no-store') {
        $clock->advance(4);
        $client->content()->pages()->find('willkommen');
        $mock->assertSentCount(1);
        $clock->advance(1);
    }
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
})->with([true, false])->with(['max-age=5', 'no-store']);

it('caps an application response lifetime at the original upstream allowance', function () {
    $clock = new MutableCacheClock;
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: [
        ...guestWebsiteCacheHeaders(), 'Cache-Control' => 'private, max-age=5, must-revalidate',
    ])]);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response): Response {
        return Response::fromPsrResponse(
            $response->getPsrResponse()->withHeader('Cache-Control', guestWebsiteCacheHeaders()['Cache-Control']),
            $response->getPendingRequest(),
            $response->getPsrRequest(),
        );
    });

    $client->content()->pages()->find('willkommen');
    $clock->advance(5);
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
});

it('keeps cold application transformations out of shared cache entries', function (bool $guest, string $change) {
    $store = new ArrayCache;
    $headers = $guest ? guestWebsiteCacheHeaders() : publicCacheHeaders();
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Upstream page';
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make($payload, headers: $headers)]);
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response) use ($change): Response {
        $psr = $response->getPsrResponse();
        $pending = $response->getPendingRequest();
        if ($change === 'header') {
            return Response::fromPsrResponse($psr->withHeader('ETag', '"first-visitor"'), $pending, $response->getPsrRequest());
        }

        $body = str_replace('Upstream page', 'Upstream page for the first visitor', $response->body());
        if ($change === 'in place') {
            $response->stream()->write($body);

            return $response;
        }

        $stream = $pending->getFactoryCollection()->streamFactory->createStream($body);

        return Response::fromPsrResponse($psr->withBody($stream), $pending, $response->getPsrRequest());
    });
    expect($client->content()->pages()->find('willkommen')->title)->toBe($change === 'header' ? 'Upstream page' : 'Upstream page for the first visitor');

    $etag = null;
    $independent = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $independent->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response) use (&$etag): void {
        $etag = $response->header('ETag');
    });
    expect($independent->content()->pages()->find('willkommen')->title)->toBe('Upstream page')
        ->and($etag)->toBe($headers['ETag'] ?? null);
    $mock->assertSentCount(2);
})->with([true, false])->with(['replacement', 'in place', 'header']);

it('runs each visitor transformation on a hit without changing the stored upstream body', function () {
    $store = new ArrayCache;
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Upstream page';
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make($payload, headers: guestWebsiteCacheHeaders())]);
    $ordinary = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $ordinary->connector()->withMockClient($mock);
    $ordinary->content()->pages()->find('willkommen');

    $visitor = 'first';
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static function (Response $response) use (&$visitor): void {
        $response->stream()->write(str_replace('Upstream page', "Upstream page for the {$visitor} visitor", $response->body()));
    });
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Upstream page for the first visitor');
    $visitor = 'second';
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Upstream page for the second visitor')
        ->and($ordinary->content()->pages()->find('willkommen')->title)->toBe('Upstream page')
        ->and($store->writes)->toBe(1);
    $mock->assertSentCount(1);
});

it('evicts a hit when application middleware sets no-store without fetching again on that hit', function (bool $guest, int $status) {
    $store = new ArrayCache;
    $headers = $guest ? guestWebsiteCacheHeaders() : publicCacheHeaders();
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Original page';
    $original = MockResponse::make($payload, headers: $headers);
    $payload['data']['title'] = 'Updated page';
    $mock = new MockClient([$original, MockResponse::make($payload, headers: $headers)]);
    $ordinary = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $ordinary->connector()->withMockClient($mock);
    $ordinary->content()->pages()->find('willkommen');

    $client = (new MembergyClient('https://api.membergy.test', 'demo', retryInterval: 0, cmsToken: testCmsToken()))->withCache($store);
    $client->connector()->withMockClient($mock)->middleware()->onResponse(static fn (Response $response): Response => Response::fromPsrResponse(
        $response->getPsrResponse()->withHeader('Cache-Control', 'no-store')->withStatus($status),
        $response->getPendingRequest(),
        $response->getPsrRequest(),
    ));
    if ($status === 200) {
        expect($client->content()->pages()->find('willkommen')->title)->toBe('Original page');
    } else {
        expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);
    }
    $mock->assertSentCount(1);
    expect($ordinary->content()->pages()->find('willkommen')->title)->toBe('Updated page');
    $mock->assertSentCount(2);
})->with([true, false])->with([200, 503]);

it('checks effective guest request headers and the bound route before a fresh hit', function (string $mutation) {
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(
        contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders(),
    )]);
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache(new ArrayCache);
    $client->connector()->withMockClient($mock);
    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(1);

    $client->connector()->middleware()->onRequest(static function (PendingRequest $pending) use ($mutation): void {
        match ($mutation) {
            'cross-tenant' => $pending->setUrl('https://api.membergy.test/api/v1/tenant/another/content/pages/willkommen'),
            'form path' => $pending->setUrl('https://api.membergy.test/api/v1/tenant/demo/content/forms/synthetic'),
            'cookie jar' => $pending->config()->add('cookies', new CookieJar),
            'stream auth' => $pending->config()->add('stream_context', ['http' => ['header' => 'Authorization: Bearer synthetic']]),
            'Referer' => $pending->headers()->add('Referer', 'https://website.example.test/news'),
            'X-Livewire' => $pending->headers()->add('X-Livewire', 'true'),
            'conditional headers' => $pending->config()->add('_conditional', ['Referer' => 'https://website.example.test/news']),
            default => $pending->headers()->add($mutation, 'synthetic-context'),
        };
    });

    if ($mutation === 'Authorization' || $mutation === 'Host') {
        expect(fn () => $client->content()->pages()->find('willkommen'))
            ->toThrow(UnsafeRequestException::class);
        $mock->assertSentCount(1);
    } else {
        $client->content()->pages()->find('willkommen');
        $client->content()->pages()->find('willkommen');
        $mock->assertSentCount(3);
    }
})->with(['Authorization', 'Host', 'Cookie', 'Origin', 'cookie jar', 'stream auth', 'cross-tenant', 'form path', 'Referer', 'X-Livewire', 'conditional headers']);

it('bypasses guest and conditional cache access when Guzzle middleware changes the wire representation', function (string $policy) {
    $store = new ArrayCache;
    $options = new CacheOptions(websiteEnabled: $policy !== 'conditional with guest cache disabled');
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store, options: $options);
    $headers = str_starts_with($policy, 'conditional') ? publicCacheHeaders() : guestWebsiteCacheHeaders();
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Native representation';
    $ordinary = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $ordinary->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => MockResponse::make(
        $payload, headers: $headers,
    )]));
    if ($policy !== 'cold') {
        $ordinary->content()->pages()->find('willkommen');
    }

    $payload['data']['title'] = 'First transport variant';
    $first = new PsrResponse(200, $headers, json_encode($payload, JSON_THROW_ON_ERROR));
    $payload['data']['title'] = 'Second transport variant';
    $wire = new MockHandler([$first, new PsrResponse(200, $headers, json_encode($payload, JSON_THROW_ON_ERROR)), new PsrResponse(403)]);
    $sender = $client->connector()->sender();
    assert($sender instanceof GuzzleSender);
    $sender->addMiddleware(static fn (callable $next): callable => static function (RequestInterface $request, array $options) use ($wire) {
        return $wire($request->withHeader('Accept', 'application/vnd.membergy.test+json'), $options);
    }, 'synthetic-representation');

    expect($client->content()->pages()->find('willkommen')->title)->toBe('First transport variant')
        ->and($client->content()->pages()->find('willkommen')->title)->toBe('Second transport variant')
        ->and($wire->getLastRequest()?->getHeaderLine('Accept'))->toBe('application/vnd.membergy.test+json');
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);
    expect($wire->count())->toBe(0);
    expect($ordinary->content()->pages()->find('willkommen')->title)->toBe('Native representation');
    $mock->assertSentCount(1);
    expect($store->writes)->toBe(1);
})->with(['guest', 'cold', 'conditional', 'conditional with guest cache disabled']);

it('treats an injected plain Guzzle sender as outside the guest cache contract', function () {
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache(new ArrayCache);
    (new ReflectionProperty(Connector::class, 'sender'))->setValue($client->connector(), new GuzzleSender);
    $client->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => MockResponse::make(
        contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders(),
    )]));

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
});

it('bypasses guest and conditional cache access with Guzzle client certificate options', function (string $option, bool $guest) {
    $store = new ArrayCache;
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $response = MockResponse::make(contractFixture('pages/show.json'), headers: $guest ? guestWebsiteCacheHeaders() : publicCacheHeaders());
    $client->connector()->withMockClient(new MockClient([$response]));
    $client->content()->pages()->find('willkommen');

    $path = '/synthetic/membergy-test.pem';
    if ($option === 'cert') {
        $client->connector()->authenticate(new CertificateAuthenticator($path));
    } else {
        $client->connector()->config()->add($option, $path);
    }
    $client->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => static function (PendingRequest $pending) use ($option, $path, $response): MockResponse {
        expect($pending->config()->get($option))->toBe($path);

        return $response;
    }]));
    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
    expect($store->writes)->toBe(1);
})->with(['cert', 'ssl_key'])->with([true, false]);

it('never fills or consumes the guest cache via low-level synchronous or asynchronous sends', function () {
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(
        contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders(),
    )]);
    $store = new ArrayCache;
    $client = (new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $connector = $client->connector()->withMockClient($mock);

    $connector->send(new ShowPageRequest('demo', 'willkommen'));
    $connector->sendAsync(new ShowPageRequest('demo', 'willkommen'))->wait();
    expect($store->values)->toBe([]);

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    expect($store->values)->toHaveCount(1);
    expect($connector->send(new ShowPageRequest('demo', 'willkommen'))->isCached())->toBeFalse()
        ->and($connector->sendAsync(new ShowPageRequest('demo', 'willkommen'))->wait()->isCached())->toBeFalse();
    $mock->assertSentCount(5);
});

it('shares a compatible conditional page across typed and direct synchronous reads', function (bool $typedFirst) {
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: publicCacheHeaders())]);
    ['client' => $client] = cachedClient($mock);
    $typed = fn () => $client->content()->pages()->find('willkommen')->title;
    $direct = fn () => $client->connector()->send(new ShowPageRequest('demo', 'willkommen'))->json('data.title');

    $first = $typedFirst ? $typed() : $direct();
    expect($typedFirst ? $direct() : $typed())->toBe($first);
    $mock->assertSentCount(1);
})->with([true, false]);

it('evicts the matching page variant after a direct denial while preserving another representation', function (bool $guest, int $status) {
    $headers = $guest ? guestWebsiteCacheHeaders() : publicCacheHeaders();
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Previously eligible page';
    $other = $payload;
    $other['data']['title'] = 'Other representation';
    $mock = new MockClient([
        MockResponse::make($payload, headers: $headers),
        MockResponse::make($other, headers: $headers),
        MockResponse::make(['message' => 'Authoritative denial'], $status),
        MockResponse::make(['message' => 'Synthetic upstream error'], 503),
    ]);
    $clock = new MutableCacheClock;
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), tries: 1, cmsToken: testCmsToken());
    $connector = $client->connector()->withMockClient($mock);
    $client->content()->pages()->find('willkommen');
    if (! $guest) {
        $clock->advance(60);
    }
    $connector->headers()->add('Accept', 'application/vnd.membergy.test+json');
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Other representation');

    $connector->headers()->add('Accept', 'application/json');
    if ($guest) {
        $connector->withMockClient(new MockClient([MockResponse::make($payload, headers: publicCacheHeaders())]));
        $connector->send(new ShowPageRequest('demo', 'willkommen'));
        $clock->advance(60);
        $connector->withMockClient($mock);
    }
    $probe = new ShowPageRequest('demo', 'willkommen');
    if ($guest && $status === 410) {
        $probe->headers()->add('If-None-Match', '"caller-validator"');
    }
    expect($connector->send($probe)->status())->toBe($status);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);

    $connector->headers()->add('Accept', 'application/vnd.membergy.test+json');
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Other representation');
    $mock->assertSentCount(4);
})->with([true, false])->with([401, 403, 404, 410]);

it('disables already stored conditional pages immediately while keeping the guest policy enabled', function () {
    $clock = new MutableCacheClock;
    $store = new ArrayCache;
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Public by the legacy policy';
    $warm = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache($store, clock: $clock), cmsToken: testCmsToken());
    $warm->connector()->withMockClient(new MockClient([MockResponse::make($payload, headers: publicCacheHeaders())]));
    $warm->content()->pages()->find('willkommen');

    $payload['data']['title'] = 'Fresh private guest page';
    $cache = new ResponseCache($store, options: new CacheOptions(resourceTtls: ['pages' => 0]), clock: $clock);
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: $cache, cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock = new MockClient([MockResponse::make($payload, headers: guestWebsiteCacheHeaders())]));

    expect($client->content()->pages()->find('willkommen')->title)->toBe('Fresh private guest page')
        ->and($client->content()->pages()->find('willkommen')->title)->toBe('Fresh private guest page');
    $mock->assertSentCount(1);
});

it('expires guest website entries at the local or remaining server deadline', function (int $maxAge, ?string $age, int $deadline) {
    $clock = new MutableCacheClock;
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Before deadline';
    $headers = [...guestWebsiteCacheHeaders(), 'Cache-Control' => "private, max-age={$maxAge}, must-revalidate"];
    if ($age !== null) {
        $headers['Age'] = $age;
    }
    $first = MockResponse::make($payload, 200, $headers);
    $payload['data']['title'] = 'After deadline';
    $mock = new MockClient([$first, MockResponse::make($payload, 200, $headers)]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock);

    expect($client->content()->pages()->find('willkommen')->title)->toBe('Before deadline');
    if ($deadline > 0) {
        $clock->advance($deadline - 1);
        expect($client->content()->pages()->find('willkommen')->title)->toBe('Before deadline');
        $mock->assertSentCount(1);
        $clock->advance(1);
    }

    expect($client->content()->pages()->find('willkommen')->title)->toBe('After deadline');
    $mock->assertSentCount(2);
})->with([
    'local default' => [3600, null, 900],
    'server max-age' => [300, null, 300],
    'remaining fresh lifetime below the local minimum' => [900, '601', 299],
    'already aged out' => [900, '900', 0],
    'ambiguous age' => [900, '1, 200', 0],
]);

it('expires guest pages according to their apparent age from the upstream Date', function () {
    $clock = new MutableCacheClock;
    $headers = [
        ...guestWebsiteCacheHeaders(),
        'Cache-Control' => 'private, max-age=5, must-revalidate',
        'Date' => gmdate('D, d M Y H:i:s \G\M\T', $clock->now() - 4),
    ];
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: $headers)]));

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(1);
    $clock->advance(1);
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
});

it('accounts for monotonic response transit alongside Date and Age even with a fixed wall clock', function () {
    $clock = new MutableCacheClock;
    $headers = [
        ...guestWebsiteCacheHeaders(),
        'Cache-Control' => 'private, max-age=5, must-revalidate',
        'Date' => gmdate('D, d M Y H:i:s \G\M\T', $clock->now()),
        'Age' => '4',
    ];
    $response = MockResponse::make(contractFixture('pages/show.json'), headers: $headers);
    $mock = new MockClient([
        static function () use ($response): MockResponse {
            usleep(1_025_000);

            return $response;
        },
        $response,
    ]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock);

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');
    $mock->assertSentCount(2);
});

it('does not use a guest website entry from the future after the clock rolls back', function () {
    $clock = new MutableCacheClock;
    $payload = contractFixture('pages/show.json');
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make($payload, headers: guestWebsiteCacheHeaders())]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock);

    $client->content()->pages()->find('willkommen');
    $clock->advance(-1);
    $client->content()->pages()->find('willkommen');

    $mock->assertSentCount(2);
});

it('never revalidates or serves expired guest pages after an upstream failure', function (int $status, string $exception) {
    $clock = new MutableCacheClock;
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), headers: [
            ...guestWebsiteCacheHeaders(),
            'Cache-Control' => 'private, max-age=900, must-revalidate, stale-if-error=300',
            'ETag' => '"synthetic-guest"',
        ]),
        static function (PendingRequest $pending) use ($status): MockResponse {
            expect($pending->headers()->get('If-None-Match'))->toBeNull()
                ->and($pending->headers()->get('If-Modified-Since'))->toBeNull();

            return MockResponse::make(['code' => 'cms_client_unauthenticated'], $status);
        },
        MockResponse::make(['message' => 'synthetic upstream failure'], 503),
    ]);
    $client = new MembergyClient('https://api.membergy.test', 'demo', tries: 1, responseCache: new ResponseCache(new ArrayCache, clock: $clock), cmsToken: testCmsToken());
    $client->connector()->withMockClient($mock);

    $client->content()->pages()->find('willkommen');
    $clock->advance(900);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow($exception);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);
    $mock->assertSentCount(3);
})->with([
    [401, CmsAuthenticationException::class],
    [403, HttpRequestException::class],
    [404, ResourceNotFoundException::class],
    [410, HttpRequestException::class],
    [503, HttpRequestException::class],
]);

it('scopes guest purges to the selected API instance and tenant', function (?string $resource) {
    $store = new StrictArrayCache;
    $store->set('host_application_key', 'preserved');
    $clients = [];
    $mocks = [];
    foreach ([['api-one', 'one'], ['api-one', 'two'], ['api-two', 'one']] as [$host, $tenant]) {
        $client = new MembergyClient("https://{$host}.membergy.test", $tenant, cmsToken: testCmsToken());
        $client = $client->withCache($store);
        $client->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => MockResponse::make(
            contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders(),
        )]));
        $client->content()->pages()->find('willkommen');
        $clients[] = $client;
        $mocks[] = $mock;
    }

    $clients[0]->flush($resource);
    foreach ($clients as $index => $client) {
        $client->content()->pages()->find('willkommen');
        $mocks[$index]->assertSentCount($index === 0 ? 2 : 1);
    }
    expect($store->get('host_application_key'))->toBe('preserved');
})->with([[null], ['pages']]);

it('honors unscoped ResponseCache invalidation for namespaced clients', function (?string $resource) {
    $store = new ArrayCache;
    $store->set('host-key', 'untouched');
    $cache = new ResponseCache($store);
    $mock = new MockClient([ShowPageRequest::class => MockResponse::make(contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders())]);
    $clients = [];
    foreach (['demo', 'other'] as $tenant) {
        $client = new MembergyClient('https://api.membergy.test', $tenant, responseCache: $cache, cmsToken: testCmsToken());
        $client->connector()->withMockClient($mock);
        $client->content()->pages()->find('willkommen');
        $clients[] = $client;
    }

    $cache->invalidate($resource);
    foreach ($clients as $client) {
        $client->content()->pages()->find('willkommen');
    }
    $mock->assertSentCount(4);
    expect($store->get('host-key'))->toBe('untouched');
})->with([[null], ['pages']]);

it('shares a scoped purge across equivalent spellings of the API origin', function () {
    $store = new ArrayCache;
    $client = (new MembergyClient('https://api.membergy.test/site', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $purger = (new MembergyClient('https://API.Membergy.test:443/site', 'demo', cmsToken: testCmsToken()))->withCache($store);
    $client->connector()->withMockClient($mock = new MockClient([ShowPageRequest::class => MockResponse::make(
        contractFixture('pages/show.json'), headers: guestWebsiteCacheHeaders(),
    )]));
    $client->content()->pages()->find('willkommen');
    $purger->flush('pages');
    $client->content()->pages()->find('willkommen');

    $mock->assertSentCount(2);
});

it('never fills a new guest generation from a pre-purge refresh even on retry', function (int $prePurgeStatus) {
    $store = new ArrayCache;
    $cache = new ResponseCache($store);
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: $cache, tries: 2, retryInterval: 0, cmsToken: testCmsToken());
    $purger = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache($store), cmsToken: testCmsToken());
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Refresh started before purge';
    $old = MockResponse::make($payload, headers: guestWebsiteCacheHeaders());
    $client->connector()->withMockClient(new MockClient([
        static function () use ($purger, $old, $prePurgeStatus): MockResponse {
            $purger->flush('pages');

            return $prePurgeStatus === 503 ? MockResponse::make([], 503) : $old;
        },
        $old,
    ]));
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Refresh started before purge');

    $payload['data']['title'] = 'Fetched after purge';
    $purger->connector()->withMockClient($mock = new MockClient([MockResponse::make($payload, headers: guestWebsiteCacheHeaders())]));
    expect($purger->content()->pages()->find('willkommen')->title)->toBe('Fetched after purge');
    $mock->assertSentCount(1);
})->with([200, 503]);

it('serves a fresh public response without a second network request', function () {
    $mock = new MockClient([
        ShowPageRequest::class => MockResponse::make(
            contractFixture('pages/show.json'),
            200,
            publicCacheHeaders(),
        ),
    ]);
    ['client' => $client, 'public' => $public] = cachedClient($mock);

    $first = $client->content()->pages()->find('willkommen');
    $second = $client->content()->pages()->find('willkommen');

    expect($second->uuid)->toBe($first->uuid)
        ->and($public->writes)->toBe(1);
    $mock->assertSentCount(1);
});

it('keeps compatible conditional HEAD responses separate from GET bodies', function () {
    $mock = new MockClient([
        MockResponse::make('', 200, publicCacheHeaders()),
        MockResponse::make(['title' => 'GET body'], 200, publicCacheHeaders()),
    ]);
    $connector = cachedClient($mock)['client']->connector();
    $head = new ShowPageRequest('demo', 'willkommen');
    $head->middleware()->onRequest(static function (PendingRequest $pending): void {
        $pending->setMethod(Method::HEAD);
    });

    expect($connector->send($head)->body())->toBe('')
        ->and($connector->send($head)->isCached())->toBeTrue()
        ->and($connector->send(new ShowPageRequest('demo', 'willkommen'))->json('title'))->toBe('GET body');
    $mock->assertSentCount(2);
});

it('revalidates stale entries with both validators and restores a 304 body', function (?string $token) {
    $conditional = [];
    $headers = publicCacheHeaders();
    if ($token !== null) {
        $headers['Cache-Control'] = 'private, max-age=60, stale-if-error=300';
    }
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), 200, $headers),
        function (PendingRequest $pendingRequest) use (&$conditional): MockResponse {
            $conditional = [
                'etag' => $pendingRequest->headers()->get('If-None-Match'),
                'modified' => $pendingRequest->headers()->get('If-Modified-Since'),
            ];

            return MockResponse::make('', 304);
        },
    ]);
    ['client' => $client, 'clock' => $clock] = cachedClient($mock, $token);

    $first = $client->content()->pages()->find('willkommen');
    $clock->advance(61);
    $second = $client->content()->pages()->find('willkommen');

    expect($second->uuid)->toBe($first->uuid)
        ->and($conditional)->toBe([
            'etag' => '"page-v1"',
            'modified' => 'Tue, 11 Aug 2026 10:00:00 GMT',
        ]);
    $mock->assertSentCount(2);
})->with([null, 'synthetic-member-token']);

it('fetches a typed page once without validators when the 304 forbids reuse', function (string $policy) {
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Before withdrawal';
    $old = MockResponse::make($payload, headers: publicCacheHeaders());
    $payload['data']['title'] = 'Unconditional page';
    $mock = new MockClient([
        $old,
        static function (PendingRequest $pending) use ($policy): MockResponse {
            expect($pending->headers()->get('If-None-Match'))->toBe('"page-v1"');

            return MockResponse::make('', 304, match ($policy) {
                'private' => ['Cache-Control' => 'private, max-age=60'],
                'cookie' => ['Set-Cookie' => 'synthetic=yes'],
                'no-store' => ['Cache-Control' => 'no-store'],
                default => [],
            });
        },
        static function (PendingRequest $pending) use ($payload): MockResponse {
            $wire = $pending->createPsrRequest();
            expect($wire->hasHeader('If-None-Match'))->toBeFalse()
                ->and($wire->hasHeader('If-Modified-Since'))->toBeFalse()
                ->and(hash_equals(testCmsToken(), $wire->getHeaderLine('X-Membergy-Cms-Token')))->toBeTrue();

            return MockResponse::make($payload, headers: ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
        },
    ]);
    ['client' => $client, 'clock' => $clock, 'public' => $store] = cachedClient($mock);
    if ($policy === 'consumer no-store') {
        $client->connector()->middleware()->onResponse(static function (Response $response): Response {
            if ($response->status() !== 304) {
                return $response;
            }

            return Response::fromPsrResponse(
                $response->getPsrResponse()->withHeader('Cache-Control', 'no-store'),
                $response->getPendingRequest(),
                $response->getPsrRequest(),
            );
        });
    }

    expect($client->content()->pages()->find('willkommen')->title)->toBe('Before withdrawal');
    $clock->advance(60);
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Unconditional page')
        ->and($store->values)->toBe([]);
    $mock->assertSentCount(3);
})->with(['private', 'cookie', 'no-store', 'consumer no-store']);

it('surfaces an unconditional refetch failure without retrying again', function (int $status, string $exceptionClass) {
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), headers: publicCacheHeaders()),
        MockResponse::make('', 304, ['Cache-Control' => 'no-store']),
        MockResponse::make(['code' => 'cms_client_unauthenticated'], $status),
    ]);
    ['client' => $client, 'clock' => $clock] = cachedClient($mock);

    $client->content()->pages()->find('willkommen');
    $clock->advance(60);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow($exceptionClass);
    $mock->assertSentCount(3);
})->with([[503, HttpRequestException::class], [304, HttpRequestException::class], [401, CmsAuthenticationException::class]]);

it('honors a shorter conditional lifetime set by response middleware on a 304', function () {
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'Legacy page';
    $initial = MockResponse::make($payload, headers: publicCacheHeaders());
    $payload['data']['title'] = 'Refreshed page';
    $mock = new MockClient([
        $initial,
        MockResponse::make('', 304),
        MockResponse::make($payload, headers: publicCacheHeaders()),
    ]);
    ['client' => $client, 'clock' => $clock] = cachedClient($mock);
    $client->connector()->middleware()->onResponse(static function (Response $response): Response {
        return $response->status() === 304 ? Response::fromPsrResponse(
            $response->getPsrResponse()->withHeader('Cache-Control', 'public, max-age=5'),
            $response->getPendingRequest(),
            $response->getPsrRequest(),
        ) : $response;
    });

    expect($client->content()->pages()->find('willkommen')->title)->toBe('Legacy page');
    $clock->advance(60);
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Legacy page');
    $clock->advance(4);
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Legacy page');
    $mock->assertSentCount(2);
    $clock->advance(1);
    expect($client->content()->pages()->find('willkommen')->title)->toBe('Refreshed page');
    $mock->assertSentCount(3);
});

it('ends inherited stale reuse when a conditional 304 requires revalidation', function (bool $fromMiddleware) {
    $clock = new MutableCacheClock;
    $client = new MembergyClient('https://api.membergy.test', 'demo', responseCache: new ResponseCache(new ArrayCache, clock: $clock), tries: 1, cmsToken: testCmsToken());
    $strict = 'public, max-age=5, must-revalidate';
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), headers: publicCacheHeaders()),
        MockResponse::make('', 304, ['Cache-Control' => $fromMiddleware ? 'public, max-age=5' : $strict]),
        MockResponse::make(['message' => 'Synthetic upstream failure'], 503),
    ]);
    $client->connector()->withMockClient($mock);
    if ($fromMiddleware) {
        $client->connector()->middleware()->onResponse(static fn (Response $response): Response => $response->status() === 304
            ? Response::fromPsrResponse($response->getPsrResponse()->withHeader('Cache-Control', $strict), $response->getPendingRequest(), $response->getPsrRequest())
            : $response);
    }

    $first = $client->content()->pages()->find('willkommen');
    $clock->advance(60);
    expect($client->content()->pages()->find('willkommen')->uuid)->toBe($first->uuid);
    $mock->assertSentCount(2);
    $clock->advance(5);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);
    $mock->assertSentCount(3);
})->with([false, true]);

it('leaves a caller-supplied conditional read at one send', function () {
    $mock = new MockClient([MockResponse::make('', 304, ['Cache-Control' => 'no-store'])]);
    ['client' => $client] = cachedClient($mock);
    $request = new ShowPageRequest('demo', 'willkommen');
    $request->headers()->add('If-None-Match', '"caller-validator"');

    expect($client->connector()->send($request)->status())->toBe(304);
    $mock->assertSentCount(1);
});

it('serves a still-usable stale response when revalidation returns a server error', function () {
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), 200, publicCacheHeaders()),
        MockResponse::make(['message' => 'temporary'], 503, ['Content-Type' => 'application/json']),
    ]);
    ['client' => $client, 'clock' => $clock] = cachedClient($mock);

    $first = $client->content()->pages()->find('willkommen');
    $clock->advance(61);
    $second = $client->content()->pages()->find('willkommen');

    expect($second->uuid)->toBe($first->uuid);
    $mock->assertSentCount(2);
});

it('forgets stale content after an authoritative denial before a later server error', function (int $status, ?string $token) {
    $clock = new MutableCacheClock;
    $public = new ArrayCache;
    $member = new ArrayCache;
    $headers = publicCacheHeaders();
    if ($token !== null) {
        $headers['Cache-Control'] = 'private, max-age=60, stale-if-error=300';
    }
    $mock = new MockClient([
        MockResponse::make(['title' => 'old-content-marker'], 200, $headers),
        MockResponse::make(['title' => 'unrelated-content-marker'], 200, $headers),
        MockResponse::make(['message' => 'definitive denial'], $status),
        MockResponse::make(['message' => 'temporary outage'], 503),
        MockResponse::make(['message' => 'temporary outage'], 503),
    ]);
    $cache = new ResponseCache($public, $member, new CacheOptions(defaultTtl: 60, staleTtl: 300), $clock);
    $connector = new MembergyConnector('https://api.membergy.test', 'demo', $token, responseCache: $cache, tries: 1, cmsToken: testCmsToken());
    $connector->withMockClient($mock);

    expect($connector->send(new ShowPageRequest('demo', 'revoked-page'))->status())->toBe(200);
    expect($connector->send(new ShowPageRequest('demo', 'unrelated-page'))->status())->toBe(200);
    $clock->advance(61);
    expect($connector->send(new ShowPageRequest('demo', 'revoked-page'))->status())->toBe($status);
    $final = $connector->send(new ShowPageRequest('demo', 'revoked-page'));

    expect($final->status())->toBe(503)
        ->and($final->isCached())->toBeFalse()
        ->and($final->body())->not->toContain('old-content-marker')
        ->and($final->getPendingRequest()->headers()->get('If-None-Match'))->toBeNull();
    $unrelated = $connector->send(new ShowPageRequest('demo', 'unrelated-page'));
    expect($unrelated->status())->toBe(200)
        ->and($unrelated->isCached())->toBeTrue()
        ->and($unrelated->body())->toContain('unrelated-content-marker');
    $mock->assertSentCount(5);
})->with([401, 403, 404, 410])->with([null, 'synthetic-member-token']);

it('evicts a denied stale response before exhausting the default three server-error attempts', function () {
    $clock = new MutableCacheClock;
    $payload = contractFixture('pages/show.json');
    $payload['data']['title'] = 'stale-denial-marker';
    $mock = new MockClient([
        MockResponse::make($payload, 200, publicCacheHeaders()),
        MockResponse::make(['message' => 'definitive denial'], 404),
        MockResponse::make(['message' => 'temporary outage'], 503),
        MockResponse::make(['message' => 'temporary outage'], 503),
        MockResponse::make(['message' => 'temporary outage'], 503),
    ]);
    $cache = new ResponseCache(new ArrayCache, options: new CacheOptions(defaultTtl: 60, staleTtl: 300), clock: $clock);
    $connector = new MembergyConnector('https://api.membergy.test', 'demo', responseCache: $cache, retryInterval: 0, cmsToken: testCmsToken());
    $connector->withMockClient($mock);
    $client = MembergyClient::fromConnector($connector);

    expect($client->content()->pages()->find('willkommen')->title)->toBe('stale-denial-marker');
    $clock->advance(61);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(ResourceNotFoundException::class);
    $mock->assertSentCount(2);
    expect(fn () => $client->content()->pages()->find('willkommen'))->toThrow(HttpRequestException::class);
    $mock->assertSentCount(5);
});

it('retains stale-if-error in each scope when no authoritative denial occurred', function (?string $token) {
    $headers = publicCacheHeaders();
    if ($token !== null) {
        $headers['Cache-Control'] = 'private, max-age=60, stale-if-error=300';
    }
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), 200, $headers),
        MockResponse::make(['message' => 'temporary'], 503),
    ]);
    ['client' => $client, 'clock' => $clock] = cachedClient($mock, $token);

    $first = $client->content()->pages()->find('willkommen');
    $clock->advance(61);
    expect($client->content()->pages()->find('willkommen')->uuid)->toBe($first->uuid);
    $mock->assertSentCount(2);
})->with([null, 'synthetic-member-token']);

it('caches and invalidates with strict PSR-16 stores while preserving namespaces and host keys', function (?string $token) {
    $public = new StrictArrayCache;
    $member = new StrictArrayCache;
    $public->set('host_application_key', 'preserved');
    $member->set('host_application_key', 'preserved');
    $headers = publicCacheHeaders();
    if ($token !== null) {
        $headers['Cache-Control'] = 'private, max-age=60, stale-if-error=300';
    }
    $clients = [];
    $mocks = [];
    foreach (['website:a', 'website-a', str_repeat('long_namespace', 10)] as $index => $prefix) {
        $mock = new MockClient([
            MockResponse::make(['title' => 'namespace-'.$index], 200, $headers),
            MockResponse::make(['title' => 'after-resource-invalidation'], 200, $headers),
            MockResponse::make(['title' => 'after-flush'], 200, $headers),
        ]);
        $cache = new ResponseCache($public, $member, new CacheOptions(prefix: $prefix), new MutableCacheClock);
        $connector = new MembergyConnector('https://api.membergy.test', 'demo', $token, responseCache: $cache, tries: 1, cmsToken: testCmsToken());
        $connector->withMockClient($mock);
        $client = MembergyClient::fromConnector($connector);
        // Direct sends let these synthetic payloads remain independent of DTO contracts.
        expect($connector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->json('title'))->toBe('namespace-'.$index)
            ->and($connector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->isCached())->toBeTrue();
        $mock->assertSentCount(1);
        $clients[] = [$client, $connector];
        $mocks[] = $mock;
    }

    [$client, $connector] = $clients[0];
    $client->flush('pages');
    expect($connector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->json('title'))->toBe('after-resource-invalidation');
    $client->flush();
    expect($connector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->json('title'))->toBe('after-flush')
        ->and($connector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->isCached())->toBeTrue();
    $mocks[0]->assertSentCount(3);

    foreach ([1, 2] as $index) {
        $otherConnector = $clients[$index][1];
        expect($otherConnector->send(new ShowPageRequest('demo', 'sensitive-url-marker'))->json('title'))->toBe('namespace-'.$index);
        $mocks[$index]->assertSentCount(1);
    }
    expect($public->get('host_application_key'))->toBe('preserved')
        ->and($member->get('host_application_key'))->toBe('preserved')
        ->and(implode('|', array_keys($public->inner->values)).implode('|', array_keys($member->inner->values)))
        ->not->toContain('sensitive-url-marker', 'synthetic-member-token', 'website:');
})->with([null, 'synthetic-member-token']);

it('invalidates one resource generation without clearing the host cache', function () {
    $updated = contractFixture('pages/show.json');
    $updated['data']['title'] = 'After purge';
    $mock = new MockClient([
        MockResponse::make(contractFixture('pages/show.json'), 200, publicCacheHeaders('"one"')),
        MockResponse::make($updated, 200, publicCacheHeaders('"two"')),
    ]);
    ['client' => $client, 'public' => $public] = cachedClient($mock);
    $public->set('host-application-key', 'preserved');

    expect($client->content()->pages()->find('willkommen')->title)->not->toBe('After purge');
    $client->flush('pages');
    expect($client->content()->pages()->find('willkommen')->title)->toBe('After purge')
        ->and($public->get('host-application-key'))->toBe('preserved');
    $mock->assertSentCount(2);
});

it('keeps member cache partitions outside the public store and never exposes raw tokens', function () {
    $memberPayload = contractFixture('pages/show.json');
    $memberPayload['data']['title'] = 'Member A';
    $otherPayload = contractFixture('pages/show.json');
    $otherPayload['data']['title'] = 'Member B';
    $headers = [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'private, max-age=60, stale-while-revalidate=300',
        'ETag' => '"member"',
    ];
    $public = new ArrayCache;
    $member = new ArrayCache;

    $mockA = new MockClient([
        MockResponse::make($memberPayload, 200, $headers),
    ]);
    ['client' => $clientA] = cachedClient($mockA, 'secret-token-a', $public, $member);
    expect($clientA->content()->pages()->find('willkommen')->title)->toBe('Member A')
        ->and($clientA->content()->pages()->find('willkommen')->title)->toBe('Member A');
    $mockA->assertSentCount(1);

    $mockB = new MockClient([
        MockResponse::make($otherPayload, 200, $headers),
    ]);
    ['client' => $clientB] = cachedClient($mockB, 'secret-token-b', $public, $member);
    expect($clientB->content()->pages()->find('willkommen')->title)->toBe('Member B')
        ->and(implode('|', array_keys($member->values)))->not->toContain('secret-token')
        ->and($public->values)->toBe([]);
    $mockB->assertSentCount(1);
});

it('obeys no-store for authenticated responses even when a private store exists', function () {
    $mock = new MockClient([
        MockResponse::make(
            contractFixture('pages/show.json'),
            200,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store'],
        ),
        MockResponse::make(
            contractFixture('pages/show.json'),
            200,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store'],
        ),
    ]);
    ['client' => $client, 'member' => $member] = cachedClient($mock, 'member-token');

    $client->content()->pages()->find('willkommen');
    $client->content()->pages()->find('willkommen');

    expect($member->values)->toBe([]);
    $mock->assertSentCount(2);
});

it('retries idempotent transient failures and maps an exhausted rate limit', function () {
    $retryMock = new MockClient([
        MockResponse::make(['message' => 'temporary'], 503),
        MockResponse::make(contractFixture('pages/show.json')),
    ]);
    ['client' => $retryClient] = cachedClient($retryMock);

    expect($retryClient->content()->pages()->find('willkommen')->slug)->toBe('willkommen');
    $retryMock->assertSentCount(2);

    $limitMock = new MockClient([
        MockResponse::make(['message' => 'limited'], 429, ['Retry-After' => '42']),
        MockResponse::make(['message' => 'limited'], 429, ['Retry-After' => '42']),
        MockResponse::make(['message' => 'limited'], 429, ['Retry-After' => '42']),
    ]);
    ['client' => $limitClient] = cachedClient($limitMock);

    try {
        $limitClient->content()->pages()->find('willkommen');
    } catch (RateLimitException $exception) {
        expect($exception->retryAfterSeconds)->toBe(42);
        $limitMock->assertSentCount(3);

        return;
    }

    throw new RuntimeException('Expected an exhausted rate limit exception.');
});

it('never retries a failed self-service write', function () {
    $mock = new MockClient([
        MockResponse::make(['message' => 'temporary'], 503),
    ]);
    ['client' => $client] = cachedClient($mock, 'member-token');

    expect(fn () => $client->me()->person()->update(['firstname' => 'Alex']))
        ->toThrow(HttpRequestException::class);
    $mock->assertSentCount(1);
});
