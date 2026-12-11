<?php

declare(strict_types=1);

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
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
use Lacodix\MembergySdk\Exceptions\TransportException;
use Lacodix\MembergySdk\Exceptions\UnsafeRequestException;
use Lacodix\MembergySdk\MembergyClient;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Me\ShowTenantAccessRequest;
use Lacodix\MembergySdk\Tests\Support\ForbiddenCache;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Senders\GuzzleSender;

// Transport unit evidence. The response bodies in this file are constructed for the tests.
const ACCOUNT_INVITATION_ACK = '{"data":{"status":"invitation_requested"}}';

function accountInvitationMockClient(MockClient $mock, ?string $cmsToken, ?string $visitorToken = null): MembergyClient
{
    $connector = new MembergyConnector('https://api.membergy.test', 'my-club', $visitorToken, retryInterval: 0, cmsToken: $cmsToken);
    $connector->withMockClient($mock);

    return MembergyClient::fromConnector($connector);
}

function useAccountInvitationMockHandler(MembergyConnector $connector, MockHandler $wire): void
{
    $sender = $connector->sender();
    assert($sender instanceof GuzzleSender);
    $sender->getHandlerStack()->setHandler($wire);
}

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
    useAccountInvitationMockHandler($connector, $wire);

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

it('keeps only SDK invitation headers at the Guzzle boundary and preserves caller headers for member requests', function () {
    $connector = new MembergyConnector('https://api.membergy.test:8443', 'my-club', 'visitor-bearer', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK), new PsrResponse(200)]);
    useAccountInvitationMockHandler($connector, $wire);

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

it('rejects a missing or invalid CMS credential before sending an invitation', function (?string $cmsToken) {
    $mock = new MockClient;
    $client = accountInvitationMockClient($mock, $cmsToken, 'visitor-bearer');

    expect(fn () => $client->auth()->requestAccountInvitation('visitor@example.test'))->toThrow(CmsAuthenticationException::class);
    $mock->assertSentCount(0);
})->with([null, '', "invalid\ncredential"]);

it('rejects rewritten invitation origins and Host headers before the sender receives the request', function (bool $rewriteHost) {
    $client = new MembergyClient('https://api.membergy.test', 'my-club', cmsToken: testCmsToken());
    $wire = new MockHandler([new PsrResponse(202, [], ACCOUNT_INVITATION_ACK)]);
    useAccountInvitationMockHandler($client->connector(), $wire);
    $client->connector()->middleware()->onRequest(static function (PendingRequest $pending) use ($rewriteHost): void {
        if ($rewriteHost) {
            $pending->headers()->add('hOsT', 'foreign.invalid');

            return;
        }
        $pending->setUrl('https://foreign.invalid/account-invitations');
    });

    expect(fn () => $client->auth()->requestAccountInvitation('visitor@example.test'))->toThrow(UnsafeRequestException::class)
        ->and($wire->getLastRequest())->toBeNull();
})->with(['origin' => false, 'Host header' => true]);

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

it('retains safe email validation and redacts reflected credentials', function () {
    $mock = new MockClient([MockResponse::make([
        'code' => 'auth_validation_failed',
        'message' => 'Private upstream details.',
        'errors' => ['email' => ['Use a valid email address.', ['invalid entry'], testCmsToken().' / visitor-bearer']],
    ], 422)]);
    $client = accountInvitationMockClient($mock, testCmsToken(), 'visitor-bearer');

    try {
        $client->auth()->requestAccountInvitation('invalid email');
        Assert::fail('Expected a validation exception.');
    } catch (RequestValidationException $exception) {
        expect($exception->errors)->toBe(['email' => ['Use a valid email address.', '[redacted] / [redacted]']])
            ->and($exception->errorCode)->toBe('auth_validation_failed')
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private upstream details.', 'invalid email');
    }

    $mock->assertSentCount(1);
});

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
    useAccountInvitationMockHandler($client->connector(), $wire);

    try {
        $client->auth()->requestAccountInvitation('visitor@example.test');
        Assert::fail('Expected an invitation transport failure.');
    } catch (TransportException $exception) {
        expect($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain('Private transport details.', 'visitor@example.test');
    }

    expect($wire)->toHaveCount(1);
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
