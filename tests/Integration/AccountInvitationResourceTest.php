<?php

declare(strict_types=1);

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Lacodix\MembergySdk\Cache\ResponseCache;
use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\DataObjects\AuthResult;
use Lacodix\MembergySdk\Exceptions\AuthenticationException;
use Lacodix\MembergySdk\Exceptions\CmsAuthenticationException;
use Lacodix\MembergySdk\Exceptions\HttpRequestException;
use Lacodix\MembergySdk\Exceptions\HydrationException;
use Lacodix\MembergySdk\Exceptions\MembergyException;
use Lacodix\MembergySdk\Exceptions\RateLimitException;
use Lacodix\MembergySdk\Exceptions\RequestValidationException;
use Lacodix\MembergySdk\Exceptions\ResourceNotFoundException;
use Lacodix\MembergySdk\Exceptions\TransportException;
use Lacodix\MembergySdk\Exceptions\UnsafeRequestException;
use Lacodix\MembergySdk\MembergyClient;
use Lacodix\MembergySdk\Requests\Auth\AcceptAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Me\ShowTenantAccessRequest;
use Lacodix\MembergySdk\Tests\Support\ForbiddenCache;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Saloon\Enums\Method;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Senders\GuzzleSender;
use Saloon\Repositories\Body\JsonBodyRepository;
use Saloon\Repositories\Body\StringBodyRepository;

// Transport unit evidence. The response bodies in this file are constructed for the tests.
const ACCOUNT_INVITATION_ACK = '{"data":{"status":"invitation_requested"}}';
const ACCOUNT_INVITATION_ACCEPTED_ACK = '{"data":{"status":"invitation_accepted"}}';

function accountInvitationMockClient(MockClient $mock, ?string $cmsToken, ?string $visitorToken = null): MembergyClient
{
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', $visitorToken, retryInterval: 0, cmsToken: $cmsToken);
    $connector->withMockClient($mock);

    return MembergyClient::fromConnector($connector);
}

function accountInvitationRequest(bool $accept): AcceptAccountInvitationRequest|RequestAccountInvitationRequest
{
    return $accept
        ? new AcceptAccountInvitationRequest('my-club', 'test-token', 'test-password', 'test-confirmation')
        : new RequestAccountInvitationRequest('my-club', 'visitor@example.test');
}

function useAccountInvitationWireFixture(MembergyConnector $connector, MockHandler $wire): void
{
    $sender = $connector->sender();
    assert($sender instanceof GuzzleSender);
    $guzzle = new GuzzleClient([...$sender->getGuzzleClient()->getConfig(), 'handler' => HandlerStack::create($wire)]);
    $connector->withMockClient(new MockClient(['*' => static fn (): MockResponse => new class($guzzle) extends MockResponse
    {
        public function __construct(private readonly GuzzleClient $guzzle)
        {
            parent::__construct();
        }

        public function getException(PendingRequest $pendingRequest): ?Throwable
        {
            // Saloon calls this after its request pipeline. Use the resulting options with an isolated fake wire.
            $request = $pendingRequest->createPsrRequest();
            $options = $pendingRequest->config()->all();
            Assert::assertArrayNotHasKey('handler', $options);
            try {
                $response = $this->guzzle->send($request, $options);
            } catch (ConnectException $exception) {
                return new FatalRequestException($exception, $pendingRequest);
            } catch (GuzzleRequestException $exception) {
                $response = $exception->getResponse() ?? throw $exception;
            }

            $this->status = $response->getStatusCode();
            $this->headers->set($response->getHeaders());
            $this->body = new StringBodyRepository((string) $response->getBody());

            return null;
        }
    }]));
}

it('sends account invitation acceptance through the scoped Guzzle wire and preserves the next member request', function (array $bodyOptions) {
    $store = new ForbiddenCache;
    $connector = new MembergyConnector('https://api.membergy.test:8443/prefix', 'my-public-club', 'visitor-bearer',
        responseCache: new ResponseCache($store, $store), cmsToken: testCmsToken());
    $wire = new MockHandler([
        new PsrResponse(200, ['Set-Cookie' => 'session=response-cookie; Path=/'], ACCOUNT_INVITATION_ACCEPTED_ACK),
        new PsrResponse(200),
    ]);
    useAccountInvitationWireFixture($connector, $wire);

    $jar = CookieJar::fromArray(['session' => 'caller-cookie'], 'api.membergy.test');
    $sink = Utils::streamFor('');
    $log = static fn () => Assert::fail('The sender must suppress transport diagnostics.');
    $connector->headers()->merge([
        'rEfErEr' => 'https://website.example.test/member',
        'X-Website-Context' => 'caller-context',
    ]);
    $connector->config()->merge([
        'cookies' => $jar,
        'headers' => ['X-Forwarded-Host' => 'website.example.test'],
        '_conditional' => ['X-Real-IP' => '192.0.2.11'],
    ]);
    $connector->middleware()->onRequest(static function (PendingRequest $pending) use ($bodyOptions, $log, $sink): void {
        if (! str_ends_with($pending->getRequest()->resolveEndpoint(), '/account-invitations/accept')) {
            return;
        }

        $pending->headers()->merge([
            'Authorization' => 'Bearer middleware-header',
            'Cookie' => 'session=middleware-cookie',
            'Accept' => 'text/html',
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'public, max-age=60',
            'Content-Length' => '100',
            'X-Membergy-Cms-Token' => 'caller-override',
        ]);
        $pending->config()->merge([
            ...$bodyOptions,
            'allow_redirects' => true,
            'auth' => ['caller-user', 'caller-password'],
            'query' => ['tracking' => 'sender-query'],
            'decode_content' => 'gzip',
            'expect' => true,
            'debug' => true,
            'on_stats' => $log,
            'on_headers' => $log,
            'sink' => $sink,
        ]);
        $pending->setMethod(Method::GET);
        $pending->query()->add('tracking', 'caller-query');
        $body = $pending->body();
        assert($body instanceof JsonBodyRepository);
        $body->merge(['token' => 'caller-token', 'email' => 'caller@example.test']);
    });

    $client = MembergyClient::fromConnector($connector);
    $token = 'accept/token+test';
    $password = 'New "website" password';
    $result = $client->auth()->acceptAccountInvitation($token, $password, $password);

    expect($result)->toBeInstanceOf(AuthResult::class)
        ->and($result->status)->toBe('invitation_accepted')
        ->and($result->extra)->toBe([])
        ->and($wire)->toHaveCount(1);
    $request = $wire->getLastRequest();
    assert($request instanceof RequestInterface);
    expect($request->getMethod())->toBe('POST')
        ->and(json_decode((string) $request->getBody(), true))->toBe([
            'token' => $token,
            'password' => $password,
            'password_confirmation' => $password,
        ])
        ->and((string) $request->getUri())->toBe('https://api.membergy.test:8443/prefix/api/v1/tenant/my-public-club/account-invitations/accept')
        ->and(array_keys(array_change_key_case($request->getHeaders())))->toEqualCanonicalizing([
            'host', 'accept', 'content-type', 'cache-control', 'x-membergy-cms-token', 'content-length',
        ])
        ->and($request->getHeaderLine('Host'))->toBe('api.membergy.test:8443')
        ->and($request->getHeaderLine('Accept'))->toBe('application/vnd.membergy.auth-v1+json')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and($request->getHeaderLine('Cache-Control'))->toBe('no-store')
        ->and($request->getHeaderLine('Content-Length'))->toBe((string) strlen((string) $request->getBody()))
        ->and(hash_equals(testCmsToken(), $request->getHeaderLine('X-Membergy-Cms-Token')))->toBeTrue()
        ->and($wire->getLastOptions()['allow_redirects'])->toBeFalse()
        ->and($wire->getLastOptions()['debug'])->toBeFalse()
        ->and((string) $sink)->toBe('');

    $connector->send(new ShowTenantAccessRequest('my-public-club'));

    $memberRequest = $wire->getLastRequest();
    assert($memberRequest instanceof RequestInterface);
    expect($memberRequest->getHeaderLine('Authorization'))->toBe('Bearer visitor-bearer')
        ->and($memberRequest->getHeaderLine('Cookie'))->toBe('session=caller-cookie')
        ->and($memberRequest->getHeaderLine('Referer'))->toBe('https://website.example.test/member')
        ->and($memberRequest->getHeaderLine('X-Website-Context'))->toBe('caller-context')
        ->and($memberRequest->getHeaderLine('X-Forwarded-Host'))->toBe('website.example.test')
        ->and($memberRequest->getHeaderLine('X-Real-IP'))->toBe('192.0.2.11')
        ->and($wire)->toHaveCount(0)
        ->and($store->reads)->toBe(0)
        ->and($store->writes)->toBe(0);
})->with([
    'raw body option' => [['body' => '{"token":"sender-token"}']],
    'JSON option' => [['json' => ['email' => 'sender@example.test']]],
    'form option' => [['form_params' => ['email' => 'sender@example.test']]],
    'multipart option' => [['multipart' => [['name' => 'token', 'contents' => 'sender-token']]]],
]);

it('sends an email-only auth-v1 POST with the configured CMS credential and no visitor identity or cache access', function () {
    $store = new ForbiddenCache;
    $connector = new MembergyConnector('https://api.membergy.test/prefix', 'my-public-club', 'visitor-bearer',
        responseCache: new ResponseCache($store, $store), cmsToken: testCmsToken());
    $accepted = new PsrResponse(202, [
        'Content-Type' => 'application/vnd.membergy.auth-v1+json',
        'Cache-Control' => 'public, max-age=300',
        'Set-Cookie' => 'session=response-cookie; Path=/',
    ], ACCOUNT_INVITATION_ACK);
    $wire = new MockHandler([$accepted, $accepted]);
    useAccountInvitationWireFixture($connector, $wire);

    $override = new TokenAuthenticator('custom-bearer');
    $jar = CookieJar::fromArray(['session' => 'caller-cookie'], 'api.membergy.test');
    $headers = ['Authorization' => 'Bearer default-header', 'cOoKiE' => 'session=default-header', 'X-Membergy-Cms-Token' => 'cms-override'];
    $connector->authenticate($override)->headers()->merge($headers);
    $connector->config()->merge([
        'auth' => ['test-user', 'test-password'],
        'cookies' => $jar,
        'headers' => ['authorization' => 'Bearer sender-header'],
        '_conditional' => ['Cookie' => 'session=conditional-header'],
    ]);
    $connector->middleware()->onRequest(static function (PendingRequest $pending): void {
        $pending->headers()->add('authorization', 'Bearer middleware-header');
        $body = $pending->body();
        assert($body instanceof JsonBodyRepository);
        $body->merge(['email' => 'caller@example.test', 'token' => 'caller-token']);
    });
    $client = MembergyClient::fromConnector($connector);
    $email = 'visitor+website@example.test';

    foreach ([1, 0] as $responsesRemaining) {
        $result = $client->auth()->requestAccountInvitation($email);
        expect($result)->toBeInstanceOf(AuthResult::class)
            ->and($result->status)->toBe('invitation_requested')
            ->and($result->extra)->toBe([])
            ->and($wire)->toHaveCount($responsesRemaining);

        $request = $wire->getLastRequest();
        assert($request instanceof RequestInterface);
        expect($request->getMethod())->toBe('POST')
            ->and((string) $request->getUri())->toBe('https://api.membergy.test/prefix/api/v1/tenant/my-public-club/account-invitations')
            ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe(['email' => $email])
            ->and($request->getHeaderLine('Accept'))->toBe('application/vnd.membergy.auth-v1+json')
            ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and($request->getHeaderLine('Cache-Control'))->toBe('no-store')
            ->and(hash_equals(testCmsToken(), $request->getHeaderLine('X-Membergy-Cms-Token')))->toBeTrue()
            ->and($request->hasHeader('Authorization'))->toBeFalse()
            ->and($request->hasHeader('Cookie'))->toBeFalse();
    }

    expect($connector->getAuthenticator())->toBe($override)
        ->and($connector->hasUserToken())->toBeTrue()
        ->and($connector->headers()->all())->toMatchArray($headers)
        ->and($connector->config()->get('cookies'))->toBe($jar)
        ->and($jar->getCookieByName('session')?->getValue())->toBe('caller-cookie')
        ->and($store->reads)->toBe(0)
        ->and($store->writes)->toBe(0);
});

it('sends an explicit visitor IP only on the opted-in invitation request', function () {
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $response = new PsrResponse(202, [], ACCOUNT_INVITATION_ACK);
    $wire = new MockHandler([$response, $response]);
    useAccountInvitationWireFixture($connector, $wire);
    $connector->headers()->merge(['X-Membergy-Client-IP' => '192.0.2.90', 'X-Forwarded-For' => '192.0.2.91']);
    $auth = MembergyClient::fromConnector($connector)->auth();

    $auth->requestAccountInvitation('visitor@example.test', '2001:db8::1');
    expect($wire->getLastRequest()?->getHeader('X-Membergy-Client-IP'))->toBe(['2001:db8::1'])
        ->and($wire->getLastRequest()?->hasHeader('X-Forwarded-For'))->toBeFalse();

    $auth->requestAccountInvitation('visitor@example.test');
    expect($wire->getLastRequest()?->hasHeader('X-Membergy-Client-IP'))->toBeFalse();
});

it('omits an unusable explicit invitation visitor IP', function (string $visitorIp) {
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK)]);
    useAccountInvitationWireFixture($connector, $wire);

    MembergyClient::fromConnector($connector)->auth()->requestAccountInvitation('visitor@example.test', $visitorIp);

    expect($wire->getLastRequest()?->hasHeader('X-Membergy-Client-IP'))->toBeFalse();
})->with(['empty' => '', 'multiple' => '192.0.2.1, 192.0.2.2', 'multiline' => "192.0.2.1\r\n192.0.2.2"]);

it('does not retain the invitation visitor IP in response diagnostics', function () {
    $visitorIp = '2001:db8::51';
    $mock = new MockClient([MockResponse::make([
        'message' => 'Fixture for '.$visitorIp,
    ], 429, ['Retry-After' => '42', 'X-Diagnostic' => 'Fixture for '.$visitorIp])]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();

    try {
        $connector->send(new RequestAccountInvitationRequest('my-club', 'visitor@example.test', $visitorIp));
        Assert::fail('Expected the rate-limited response to throw.');
    } catch (RequestException $exception) {
        $response = $exception->getResponse();
        expect($exception->getMessage())->not->toContain($visitorIp);
    }

    expect($response->status())->toBe(429)
        ->and($response->getPsrRequest()->hasHeader('X-Membergy-Client-IP'))->toBeFalse()
        ->and($response->json('message'))->toBe('Fixture for [Filtered]')
        ->and($response->header('X-Diagnostic'))->toBe('Fixture for [Filtered]')
        ->and($response->header('Retry-After'))->toBe('42');
});

it('keeps only SDK invitation headers at the Guzzle boundary and preserves caller headers for member requests', function () {
    $connector = new MembergyConnector('https://api.membergy.test:8443', 'my-club', 'visitor-bearer', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK), new PsrResponse(200)]);
    useAccountInvitationWireFixture($connector, $wire);

    $callerHeaders = [
        'Forwarded' => 'for=192.0.2.10;proto=https',
        'rEfErEr' => 'https://website.example.test/member',
        'Origin' => 'https://website.example.test',
        'X-Correlation-Id' => 'caller-correlation',
        'X-Website-Context' => 'caller-context',
    ];
    $connector->headers()->merge($callerHeaders);
    $connector->config()->merge([
        'headers' => ['X-Forwarded-Host' => 'website.example.test'],
        '_conditional' => ['X-Real-IP' => '192.0.2.11'],
    ]);
    $connector->middleware()->onRequest(static function (PendingRequest $pending): void {
        $pending->headers()->add('x-forwarded-for', '192.0.2.12');
        if ($pending->getRequest() instanceof RequestAccountInvitationRequest) {
            $pending->headers()->merge([
                'accept' => 'text/html',
                'Content-Type' => 'text/plain',
                'Cache-Control' => 'public, max-age=60',
                'Content-Length' => '100',
                'X-Membergy-Cms-Token' => 'caller-override',
            ]);
        }
    });
    $client = MembergyClient::fromConnector($connector);

    $client->auth()->requestAccountInvitation('visitor@example.test');

    $request = $wire->getLastRequest();
    assert($request instanceof RequestInterface);
    expect(array_keys(array_change_key_case($request->getHeaders())))->toEqualCanonicalizing([
        'host', 'accept', 'content-type', 'cache-control', 'x-membergy-cms-token', 'content-length',
    ])->and($request->getHeaderLine('Host'))->toBe('api.membergy.test:8443')
        ->and($request->getHeaderLine('Accept'))->toBe('application/vnd.membergy.auth-v1+json')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and($request->getHeaderLine('Cache-Control'))->toBe('no-store')
        ->and($request->getHeaderLine('Content-Length'))->toBe((string) strlen((string) $request->getBody()))
        ->and(hash_equals(testCmsToken(), $request->getHeaderLine('X-Membergy-Cms-Token')))->toBeTrue();

    $client->connector()->send(new ShowTenantAccessRequest('my-club'));

    $memberRequest = $wire->getLastRequest();
    assert($memberRequest instanceof RequestInterface);
    foreach ($callerHeaders as $name => $value) {
        expect($memberRequest->getHeaderLine($name))->toBe($value);
    }
    expect($memberRequest->getHeaderLine('Authorization'))->toBe('Bearer visitor-bearer')
        ->and($memberRequest->getHeaderLine('X-Forwarded-For'))->toBe('192.0.2.12')
        ->and($memberRequest->getHeaderLine('X-Forwarded-Host'))->toBe('website.example.test')
        ->and($memberRequest->getHeaderLine('X-Real-IP'))->toBe('192.0.2.11');
});

it('uses a guest invitation from a member client and retains its bearer for subsequent member requests', function () {
    $seen = [];
    $mock = new MockClient(['*' => static function (PendingRequest $pending) use (&$seen): MockResponse {
        $seen[] = $pending->createPsrRequest()->getHeaderLine('Authorization');

        return $pending->getRequest() instanceof RequestAccountInvitationRequest
            ? MockResponse::make(ACCOUNT_INVITATION_ACK, 202)
            : MockResponse::make();
    }]);
    $client = accountInvitationMockClient($mock, testCmsToken(), 'visitor-bearer');

    $client->auth()->requestAccountInvitation('visitor@example.test');
    $client->connector()->send(new ShowTenantAccessRequest('my-club'));

    expect($seen)->toBe(['', 'Bearer visitor-bearer']);
});

it('rejects a missing or invalid CMS credential before sending an invitation', function (?string $cmsToken, bool $accept) {
    $mock = new MockClient;
    $client = accountInvitationMockClient($mock, $cmsToken, 'visitor-bearer');

    expect(fn () => $accept
        ? $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-password')
        : $client->auth()->requestAccountInvitation('visitor@example.test'))->toThrow(CmsAuthenticationException::class);
    $mock->assertSentCount(0);
})->with([null, '', "invalid\ncredential"])->with(['request' => false, 'acceptance' => true]);

it('requires an HTTPS origin for account invitation operations', function (bool $accept) {
    $connector = new MembergyConnector('http://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK)]);
    useAccountInvitationWireFixture($connector, $wire);

    expect(fn () => $connector->send(accountInvitationRequest($accept)))->toThrow(UnsafeRequestException::class)
        ->and($wire->getLastRequest())->toBeNull();
})->with(['request' => false, 'acceptance' => true]);

it('rejects account invitation options that prevent a verified vendor handshake', function (string $option, mixed $value, bool $accept) {
    $mock = new MockClient([MockResponse::make()]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();
    $connector->middleware()->onRequest(static function (PendingRequest $pending) use ($option, $value): void {
        $pending->config()->merge([$option => $value]);
    });

    expect(fn () => $connector->send(accountInvitationRequest($accept)))->toThrow(UnsafeRequestException::class);
    $mock->assertSentCount(0);
})->with([
    'explicitly disabled verification' => ['verify', false],
    'null verification override' => ['verify', null],
    'empty CA path' => ['verify', ''],
    'missing CA file' => ['verify', __DIR__.'/absent-ca-bundle.pem'],
    'raw cURL options' => ['curl', ['body_as_string' => true]],
    'raw stream TLS policy' => ['stream_context', ['ssl' => ['cafile' => __FILE__]]],
])->with(['request' => false, 'acceptance' => true]);

it('keeps secure Guzzle options and removes transport diagnostics for account invitations only', function (bool $accept) {
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', 'visitor-bearer',
        connectTimeout: 2.5, requestTimeout: 7.5, cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(200), new PsrResponse(200)]);
    useAccountInvitationWireFixture($connector, $wire);
    $callback = static fn () => Assert::fail('The fixture must never invoke this diagnostic callback.');
    $file = __FILE__; // Only the passthrough of the configured path is exercised by this fake wire.
    $options = [
        'verify' => $file,
        'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        'crypto_method_max' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        'proxy' => ['no' => ['api.membergy.test']],
        'connect_timeout' => 2.5,
        'timeout' => 7.5,
    ];
    $connector->config()->merge([...$options, 'progress' => $callback, 'on_trailers' => $callback]);

    $connector->send(accountInvitationRequest($accept));

    $sent = $wire->getLastOptions();
    Assert::assertArrayNotHasKey('progress', $sent);
    Assert::assertArrayNotHasKey('on_trailers', $sent);
    expect($sent)->toMatchArray($options)->and($sent['protocols'])->toBe(['https']);

    $connector->send(new ShowTenantAccessRequest('my-club'));

    expect($wire->getLastOptions())->toMatchArray([...$options, 'progress' => $callback, 'on_trailers' => $callback])
        ->and($wire->getLastRequest()?->getHeaderLine('Authorization'))->toBe('Bearer visitor-bearer');
})->with(['request' => false, 'acceptance' => true]);

it('requires the ordinary account invitation sender and its unmodified effective stack', function (string $transport, bool $accept) {
    // The independent Saloon fixture ensures the configured handler is never invoked, even on failure.
    $mock = new MockClient([MockResponse::make()]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();
    $sender = $connector->sender();
    assert($sender instanceof GuzzleSender);
    $unexpectedCall = static fn () => Assert::fail('The fixture must never run transport extensions.');
    $stack = $sender->getGuzzleClient()->getConfig('handler');
    assert($stack instanceof HandlerStack);
    match ($transport) {
        'handler' => $stack->setHandler($unexpectedCall),
        'middleware' => $stack->push($unexpectedCall, 'fixture-middleware'),
        'replacement stack' => $sender->setHandlerStack(clone $stack),
        'request option' => $connector->middleware()->onRequest(static function (PendingRequest $pending) use ($unexpectedCall): void {
            $pending->config()->merge(['handler' => $unexpectedCall]);
        }),
        default => throw new LogicException('Unknown transport test case.'),
    };

    expect(fn () => $connector->send(accountInvitationRequest($accept)))->toThrow(UnsafeRequestException::class);
    $mock->assertSentCount(0);
})->with(['handler', 'middleware', 'replacement stack', 'request option'])->with(['request' => false, 'acceptance' => true]);

it('checks the account invitation stack again after request middleware on a deferred send', function (bool $accept) {
    $mock = new MockClient([MockResponse::make()]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();
    $sender = $connector->sender();
    assert($sender instanceof GuzzleSender);
    $connector->middleware()->onRequest(static function () use ($sender): void {
        $sender->getHandlerStack()->push(static fn () => Assert::fail('The fixture must never compose this stack.'));
    });

    $promise = $connector->sendAsync(accountInvitationRequest($accept));

    expect(fn () => $promise->wait())->toThrow(UnsafeRequestException::class);
    $mock->assertSentCount(0);
})->with(['request' => false, 'acceptance' => true]);

it('skips the caller retry callback on low-level account invitation sends', function (bool $accept) {
    $mock = new MockClient([MockResponse::make([], 503), MockResponse::make()]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();
    $retryCalls = 0;
    $retry = static function () use (&$retryCalls): bool {
        $retryCalls++;

        return true;
    };

    expect(fn () => $connector->sendAndRetry(accountInvitationRequest($accept), 4, handleRetry: $retry))
        ->toThrow(RequestException::class)
        ->and($retryCalls)->toBe(0);
    $mock->assertSentCount(1);
})->with(['request' => false, 'acceptance' => true]);

it('retains a bodyless diagnostic request and keeps the low-level account invitation response available', function (bool $accept) {
    $upstreamBody = ['message' => 'Synthetic upstream feedback.'];
    $mock = new MockClient([MockResponse::make($upstreamBody, 200, ['Retry-After' => '42'])]);
    $connector = accountInvitationMockClient($mock, testCmsToken())->connector();
    $request = accountInvitationRequest($accept);

    $response = $connector->send($request);
    $diagnostic = $response->getPsrRequest();

    expect((string) $diagnostic->getBody())->toBe('')
        ->and($diagnostic->hasHeader('Content-Length'))->toBeFalse()
        ->and($diagnostic->hasHeader('X-Membergy-Cms-Token'))->toBeFalse()
        ->and($diagnostic->getMethod())->toBe('POST')
        ->and($diagnostic->getUri()->getPath())->toBe('/api/v1'.$request->resolveEndpoint())
        ->and($response->json())->toBe($upstreamBody)
        ->and($response->header('Retry-After'))->toBe('42')
        ->and($response->getPendingRequest()->getRequest())->toBe($request);
})->with(['request' => false, 'acceptance' => true]);

it('guards PHP serialization of account invitation requests and pending requests', function (bool $accept) {
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $request = accountInvitationRequest($accept);
    $pending = $connector->createPendingRequest($request);

    expect(fn () => serialize($request))->toThrow(LogicException::class, 'Account invitation requests cannot be serialized.')
        ->and(fn () => serialize($pending))->toThrow(LogicException::class);
})->with(['request' => false, 'acceptance' => true]);

it('rejects rewritten invitation origins, paths and Host headers before sending', function (string $rewrite, bool $accept) {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK)]);
    useAccountInvitationWireFixture($client->connector(), $wire);
    $client->connector()->middleware()->onRequest(static function (PendingRequest $pending) use ($rewrite): void {
        match ($rewrite) {
            'origin' => $pending->setUrl('https://foreign.invalid/account-invitations'),
            'scheme' => $pending->setUrl(str_replace('https:', 'http:', $pending->getUrl())),
            'path' => $pending->setUrl('https://api.membergy.test/api/v1/tenant/another-club/account-invitations/accept'),
            'host' => $pending->headers()->add('hOsT', 'foreign.invalid'),
            default => throw new LogicException('Unknown rewrite test case.'),
        };
    });

    expect(fn () => $accept
        ? $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-password')
        : $client->auth()->requestAccountInvitation('visitor@example.test'))->toThrow(UnsafeRequestException::class)
        ->and($wire->getLastRequest())->toBeNull();
})->with(['origin', 'scheme', 'path', 'host'])->with(['request' => false, 'acceptance' => true]);

it('requires the exact accepted acknowledgement and keeps malformed responses out of diagnostics', function (int $status, string $body) {
    $mock = new MockClient([MockResponse::make($body, $status)]);
    $client = accountInvitationMockClient($mock, testCmsToken());

    try {
        $client->auth()->requestAccountInvitation('visitor@example.test');
        Assert::fail('Expected an invalid acknowledgement.');
    } catch (HydrationException $exception) {
        expect($exception->getMessage())->toBe('Invalid account invitation acknowledgement.')
            ->and($exception->getPrevious())->toBeNull();
    }

    $mock->assertSentCount(1);
})->with([
    'other success status' => [200, ACCOUNT_INVITATION_ACK],
    'missing body' => [202, ''],
    'malformed JSON' => [202, '{"data":"private-data"'],
    'unexpected status' => [202, '{"data":{"status":"private-status"}}'],
    'non-string status' => [202, '{"data":{"status":true}}'],
    'unexpected data field' => [202, '{"data":{"status":"invitation_requested","email":"private@example.test"}}'],
    'unexpected envelope field' => [202, '{"data":{"status":"invitation_requested"},"meta":{"account_id":1}}'],
]);

it('uses local account invitation request validation messages and allowlisted fields', function () {
    $mock = new MockClient([MockResponse::make([
        'code' => 'auth_validation_failed',
        'message' => 'Private upstream details.',
        'errors' => [
            'email' => ['Private address feedback.', ['invalid entry'], testCmsToken().' / visitor-bearer'],
            'password' => ['An unrelated field.'],
            'unexpected' => ['Private upstream details.'],
        ],
    ], 422)]);
    $client = accountInvitationMockClient($mock, testCmsToken(), 'visitor-bearer');

    try {
        $client->auth()->requestAccountInvitation('invalid email');
        Assert::fail('Expected a validation exception.');
    } catch (RequestValidationException $exception) {
        expect($exception->errors)->toBe(['email' => ['Enter a valid email address.']])
            ->and($exception->errorCode)->toBe('auth_validation_failed')
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private upstream details.', 'invalid email');
    }

    $mock->assertSentCount(1);
});

it('keeps unrelated auth response fields out of typed account invitation failures', function (bool $accept) {
    $mock = new MockClient([MockResponse::make([
        'code' => 'auth_two_factor_required',
        'challenge' => 'synthetic-only-challenge',
        'expires_at' => '2026-12-12T12:00:00Z',
    ], 409)]);
    $client = accountInvitationMockClient($mock, testCmsToken());

    expect(fn () => $accept
        ? $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-confirmation')
        : $client->auth()->requestAccountInvitation('visitor@example.test'))->toThrow(HttpRequestException::class);
    $mock->assertSentCount(1);
})->with(['request' => false, 'acceptance' => true]);

it('maps CMS and visitor authentication separately and preserves rate limits and HTTP status without replaying the POST', function (
    int $status,
    string $code,
    string $exceptionClass,
) {
    $failure = MockResponse::make(['code' => $code, 'message' => 'Private upstream details.'], $status, ['Retry-After' => '42']);
    $mock = new MockClient([$failure, $failure]);
    $client = accountInvitationMockClient($mock, testCmsToken());

    try {
        $client->auth()->requestAccountInvitation('visitor@example.test');
        Assert::fail('Expected an invitation request failure.');
    } catch (MembergyException $exception) {
        expect($exception::class)->toBe($exceptionClass)
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private upstream details.');
        if ($exception instanceof RateLimitException) {
            expect($exception->retryAfterSeconds)->toBe(42);
        }
        if ($exception instanceof HttpRequestException) {
            expect($exception->status)->toBe($status);
        }
    }

    $mock->assertSentCount(1);
})->with([
    'CMS credential rejected' => [401, 'cms_client_unauthenticated', CmsAuthenticationException::class],
    'visitor authentication rejected' => [401, 'auth_unauthenticated', AuthenticationException::class],
    'rate limited' => [429, 'auth_rate_limited', RateLimitException::class],
    'server unavailable' => [503, '', HttpRequestException::class],
]);

it('detaches a transport failure from the request and never replays the invitation', function () {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', retryInterval: 0, cmsToken: testCmsToken());
    $wire = new MockHandler([
        static fn (RequestInterface $request): ConnectException => new ConnectException('Private transport details.', $request),
        new PsrResponse(202, [], ACCOUNT_INVITATION_ACK),
    ]);
    useAccountInvitationWireFixture($client->connector(), $wire);
    $fatal = null;
    $client->connector()->middleware()->onFatalException(static function (FatalRequestException $failure) use (&$fatal): void {
        $fatal = $failure->getPrevious();
    });

    try {
        $client->auth()->requestAccountInvitation('visitor@example.test');
        Assert::fail('Expected an invitation transport failure.');
    } catch (TransportException $exception) {
        expect($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private transport details.', 'visitor@example.test');
    }

    expect($wire)->toHaveCount(1)
        ->and($fatal)->toBeInstanceOf(TransportException::class);
});

it('redacts the invitation email in request diagnostics', function () {
    $email = 'visitor@example.test';
    $request = new RequestAccountInvitationRequest('my-club', $email);
    $client = accountInvitationMockClient(new MockClient([MockResponse::make(ACCOUNT_INVITATION_ACK, 202)]), testCmsToken());
    $debug = static fn () => Assert::fail('The sensitive request must suppress debug hooks.');
    $request->debugRequest($debug)->debugResponse($debug);
    $client->connector()->send($request);

    expect($request->__debugInfo())->toBe(['endpoint' => '/tenant/my-club/account-invitations', 'payload' => '[redacted]']);
    expect((new ReflectionMethod($client->auth(), 'requestAccountInvitation'))->getParameters()[0]->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('rejects malformed account invitation acceptance acknowledgements without retaining the response', function (int $status, string $body) {
    $mock = new MockClient([MockResponse::make($body, $status)]);
    $client = accountInvitationMockClient($mock, testCmsToken());

    try {
        $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-password');
        Assert::fail('Expected an invalid acknowledgement.');
    } catch (HydrationException $exception) {
        expect($exception->getMessage())->toBe('Invalid account invitation acknowledgement.')
            ->and($exception->getPrevious())->toBeNull();
    }

    $mock->assertSentCount(1);
})->with([
    'other HTTP success' => [202, ACCOUNT_INVITATION_ACCEPTED_ACK],
    'missing body' => [200, ''],
    'malformed JSON' => [200, '{"data":"private-data"'],
    'invitation request status' => [200, ACCOUNT_INVITATION_ACK],
    'status alias' => [200, '{"data":{"status":"accepted"}}'],
    'non-string status' => [200, '{"data":{"status":true}}'],
    'unwrapped status' => [200, '{"status":"invitation_accepted"}'],
    'extra data field' => [200, '{"data":{"status":"invitation_accepted","token":"private-token"}}'],
    'extra envelope field' => [200, '{"data":{"status":"invitation_accepted"},"meta":{"account_id":1}}'],
]);

it('consumes the backend account invitation acceptance captures', function (string $fixture, int $status, ?string $exceptionClass) {
    $mock = new MockClient([MockResponse::make(contractFixture('auth/'.$fixture.'.json'), $status, ['Retry-After' => '60'])]);
    $client = accountInvitationMockClient($mock, testCmsToken());

    try {
        $result = $client->auth()->acceptAccountInvitation(str_repeat('a', 64), 'Synthetic password 42', 'Synthetic password 42');
        expect($exceptionClass)->toBeNull()->and($result->status)->toBe('invitation_accepted')->and($result->extra)->toBe([]);
    } catch (MembergyException $exception) {
        expect($exception::class)->toBe($exceptionClass)->and($exception->getPrevious())->toBeNull();
        if ($exception instanceof RequestValidationException) {
            expect(array_keys($exception->errors))->toBe(['token', 'password', 'password_confirmation'])
                ->and($exception->errorCode)->toBe('auth_validation_failed');
        }
        if ($exception instanceof RateLimitException) {
            expect($exception->retryAfterSeconds)->toBe(60);
        }
    }

    $mock->assertSentCount(1);
})->with([
    'accepted' => ['account-invitation-accepted', 200, null],
    'not found' => ['account-invitation-accept-not-found', 404, ResourceNotFoundException::class],
    'rate limited' => ['account-invitation-accept-rate-limited', 429, RateLimitException::class],
    'unauthenticated' => ['account-invitation-accept-unauthenticated', 401, CmsAuthenticationException::class],
    'validation' => ['account-invitation-accept-validation', 422, RequestValidationException::class],
]);

it('maps account invitation acceptance failures by HTTP status without following redirects or retrying', function (int $status, string $expected) {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', retryInterval: 0, cmsToken: testCmsToken());
    $client->connector()->config()->add('allow_redirects', ['strict' => true]);
    $wire = new MockHandler([
        new PsrResponse($status, ['Retry-After' => '42', 'Location' => 'https://api.membergy.test/private-target'],
            '{"code":"auth_two_factor_required","challenge":"private-challenge","message":"private-details"}'),
        new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK),
    ]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    try {
        $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-password');
        Assert::fail('Expected an invitation acceptance failure.');
    } catch (MembergyException $exception) {
        expect($exception::class)->toBe($expected)
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('private-details', 'private-challenge', 'private-target');
        if ($exception instanceof RateLimitException) {
            expect($exception->retryAfterSeconds)->toBe(42);
        }
        if ($exception instanceof HttpRequestException) {
            expect($exception->status)->toBe($status);
        }
    }

    expect($wire)->toHaveCount(1);
})->with([
    'redirect' => [307, HydrationException::class],
    'CMS credential rejected' => [401, CmsAuthenticationException::class],
    'CMS credential forbidden' => [403, CmsAuthenticationException::class],
    'invitation unusable' => [404, ResourceNotFoundException::class],
    'unexpected client error' => [409, HttpRequestException::class],
    'rate limited' => [429, RateLimitException::class],
    'server unavailable' => [503, HttpRequestException::class],
]);

it('uses local account invitation acceptance validation messages and allowlisted fields', function () {
    $token = 'accept/token+test';
    $password = 'New "website" password';
    $confirmation = $password.' confirmation';
    $client = new MembergyClient('https://api.membergy.test', 'my-club', 'visitor-bearer', cmsToken: testCmsToken());
    $body = json_encode([
        'code' => 'auth_validation_failed:'.$token,
        'message' => 'Private upstream details.',
        'errors' => [
            'token' => ['Private token feedback.'],
            'password' => ['Use a stronger password.', $password, ['invalid entry']],
            'password_confirmation' => ['Confirmation must match.', rawurlencode($confirmation), $confirmation],
            'request' => ['Private request feedback.'],
            'email' => ['An unrelated field.'],
            $token => [testCmsToken().' / visitor-bearer'],
        ],
    ], JSON_THROW_ON_ERROR);
    $wire = new MockHandler([new PsrResponse(422, [], $body), new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK)]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    try {
        $client->auth()->acceptAccountInvitation($token, $password, $confirmation);
        Assert::fail('Expected an invitation acceptance validation failure.');
    } catch (RequestValidationException $exception) {
        expect($exception->errors)->toBe([
            'token' => ['Use a valid account invitation link.'],
            'password' => ['Enter a password that meets the Membergy password requirements.'],
            'password_confirmation' => ['Confirm the password using the same value.'],
            'request' => ['Only token, password and password_confirmation are allowed in the JSON body.'],
        ])->and($exception->errorCode)->toBeNull()
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private upstream details.', $token, $password, $confirmation);
    }

    $request = $wire->getLastRequest();
    assert($request instanceof RequestInterface);
    expect(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['password_confirmation'])->toBe($confirmation)
        ->and($wire)->toHaveCount(1);
});

it('rejects account invitation passwords over 72 bytes without sending a request', function (string $password) {
    $token = 'synthetic-invitation-credential';
    $client = new MembergyClient('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK)]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    try {
        $client->auth()->acceptAccountInvitation($token, $password, $password);
        Assert::fail('Expected the SDK to reject the password before sending.');
    } catch (RequestValidationException $exception) {
        expect($exception->errorCode)->toBe('password_too_long')
            ->and($exception->errors)->toBe(['password' => ['The password is too long. Choose a shorter password.']])
            ->and($exception->getPrevious())->toBeNull()
            ->and((string) $exception)->not->toContain($token)
            ->and((string) $exception)->not->toContain($password);
    }

    expect($wire->getLastRequest())->toBeNull();
})->with([
    '73 ASCII bytes' => [str_repeat('a', 70).'Ab1'],
    '73 UTF-8 bytes' => [str_repeat('é', 35).'Ab1'],
]);

it('sends account invitation passwords of exactly 72 bytes unchanged', function (string $password) {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK)]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    $result = $client->auth()->acceptAccountInvitation('test-token', $password, $password);

    $request = $wire->getLastRequest();
    assert($request instanceof RequestInterface);
    expect($result->status)->toBe('invitation_accepted')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'token' => 'test-token',
            'password' => $password,
            'password_confirmation' => $password,
        ]);
})->with([
    '72 ASCII bytes' => [str_repeat('a', 69).'Ab1'],
    '72 UTF-8 bytes' => [' '.str_repeat('é', 34).'Ab1'],
]);

it('rejects unencodable account invitation acceptance parameters without retaining the input or sending', function () {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK)]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    try {
        $client->auth()->acceptAccountInvitation('test-token', "test-password\xff", 'test-confirmation');
        Assert::fail('Expected an invitation acceptance validation failure.');
    } catch (RequestValidationException $exception) {
        expect($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('test-token', 'test-password', 'test-confirmation');
    }

    expect($wire->getLastRequest())->toBeNull();
});

it('detaches account invitation acceptance transport failures and marks all three public parameters sensitive', function () {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', retryInterval: 0, cmsToken: testCmsToken());
    $wire = new MockHandler([
        static fn (RequestInterface $request): ConnectException => new ConnectException((string) $request->getBody(), $request),
        new PsrResponse(200, [], ACCOUNT_INVITATION_ACCEPTED_ACK),
    ]);
    useAccountInvitationWireFixture($client->connector(), $wire);

    try {
        $client->auth()->acceptAccountInvitation('test-token', 'test-password', 'test-confirmation');
        Assert::fail('Expected an invitation acceptance transport failure.');
    } catch (TransportException $exception) {
        expect($exception->getPrevious())->toBeNull()
            ->and((string) $exception)->not->toContain('test-token', 'test-password', 'test-confirmation');
    }

    $parameters = (new ReflectionMethod($client->auth(), 'acceptAccountInvitation'))->getParameters();
    expect(array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters))
        ->toBe(['token', 'password', 'passwordConfirmation']);
    foreach ($parameters as $parameter) {
        expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
    }
    expect($wire)->toHaveCount(1);
});
