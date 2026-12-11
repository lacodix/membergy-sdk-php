<?php

declare(strict_types=1);

use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\DataObjects\AccessToken;
use Lacodix\MembergySdk\DataObjects\AuthResult;
use Lacodix\MembergySdk\Exceptions\AuthenticationException;
use Lacodix\MembergySdk\Exceptions\CmsAuthenticationException;
use Lacodix\MembergySdk\Exceptions\InvalidCredentialsException;
use Lacodix\MembergySdk\Exceptions\MembergyException;
use Lacodix\MembergySdk\Exceptions\RateLimitException;
use Lacodix\MembergySdk\Exceptions\RequestValidationException;
use Lacodix\MembergySdk\Exceptions\ResourceNotFoundException;
use Lacodix\MembergySdk\Exceptions\TwoFactorRequiredException;
use Lacodix\MembergySdk\MembergyClient;
use Lacodix\MembergySdk\Requests\Auth\AbstractAuthRequest;
use Lacodix\MembergySdk\Requests\Auth\CreateTokenRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestPasswordResetLinkRequest;
use Lacodix\MembergySdk\Requests\Auth\ResetPasswordRequest;
use Lacodix\MembergySdk\Requests\Auth\RevokeCurrentTokenRequest;
use PHPUnit\Framework\Assert;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Http\Response;

function authClient(MockClient $mock, ?string $token = null): MembergyClient
{
    $connector = new MembergyConnector(
        baseUrl: 'https://api.membergy.test',
        tenant: 'demo',
        userToken: $token,
        cmsToken: testCmsToken(), );
    $connector->withMockClient($mock);

    return MembergyClient::fromConnector($connector);
}

it('hydrates credentials tokens through the auth-v1 media type without leaking a stale bearer token', function () {
    $mock = new MockClient([
        CreateTokenRequest::class => MockResponse::make(contractFixture('auth/token.json')),
    ]);

    $token = authClient($mock, 'stale-token')->auth()->tokenFromCredentials(
        'member@example.test',
        'Secret-456-Ok',
        'Club website',
    );

    expect($token)->toBeInstanceOf(AccessToken::class)
        ->and($token->accessToken)->toBe('1|contract-token')
        ->and($token->tokenType)->toBe('Bearer')
        ->and($token->expiresAt?->format('c'))->toBe('2026-10-08T14:00:00+00:00')
        ->and($token->emailVerified)->toBeTrue();

    $mock->assertSent(function (CreateTokenRequest $request, Response $response): bool {
        $pending = $response->getPendingRequest();

        return $request->resolveEndpoint() === '/token'
            && $request->body()->all() === [
                'email' => 'member@example.test',
                'password' => 'Secret-456-Ok',
                'device_name' => 'Club website',
                'remember' => false,
            ]
            && $pending->headers()->get('Accept') === AbstractAuthRequest::MEDIA_TYPE
            && $pending->headers()->get('Authorization') === null;
    });
});

it('revokes the current bearer token and keeps the connector immutable', function () {
    $mock = new MockClient([
        RevokeCurrentTokenRequest::class => MockResponse::make(contractFixture('auth/revoked.json')),
    ]);
    $client = authClient($mock, 'member-token');

    $result = $client->auth()->revokeCurrentToken();

    expect($result)->toBeInstanceOf(AuthResult::class)
        ->and($result->status)->toBe('revoked')
        ->and($client->connector()->hasUserToken())->toBeTrue();

    $mock->assertSent(function (RevokeCurrentTokenRequest $request, Response $response): bool {
        $pending = $response->getPendingRequest();

        return $request->resolveEndpoint() === '/token'
            && $pending->headers()->get('Accept') === AbstractAuthRequest::MEDIA_TYPE
            && $pending->headers()->get('Authorization') === 'Bearer member-token';
    });
});

it('hydrates the captured account invitation acknowledgement', function () {
    $mock = new MockClient([MockResponse::make(contractFixture('auth/account-invitation-requested.json'), 202)]);
    $result = authClient($mock)->auth()->requestAccountInvitation('member@example.test');

    expect($result)->toBeInstanceOf(AuthResult::class)
        ->and($result->status)->toBe('invitation_requested')
        ->and($result->extra)->toBe([]);
});

it('maps captured account invitation errors to SDK exceptions', function (string $fixture, int $status, string $exceptionClass) {
    $mock = new MockClient([MockResponse::make(contractFixture($fixture), $status)]);

    try {
        authClient($mock)->auth()->requestAccountInvitation('member@example.test');
        Assert::fail('Expected an account invitation error.');
    } catch (MembergyException $exception) {
        expect($exception::class)->toBe($exceptionClass)
            ->and($exception->getPrevious())->toBeNull();
        if ($exception instanceof RequestValidationException) {
            expect($exception->errorCode)->toBe('auth_validation_failed')
                ->and($exception->errors)->toBe(['request' => ['Only an email field is allowed in the JSON body.']]);
        }
    }
})->with([
    'CMS credential rejected' => ['auth/account-invitation-unauthenticated.json', 401, CmsAuthenticationException::class],
    'invitation disabled' => ['auth/account-invitation-disabled.json', 404, ResourceNotFoundException::class],
    'invalid request' => ['auth/account-invitation-validation.json', 422, RequestValidationException::class],
    'rate limited' => ['auth/account-invitation-rate-limited.json', 429, RateLimitException::class],
]);

it('requests a reset link and submits the complete password reset body', function () {
    $mock = new MockClient([
        RequestPasswordResetLinkRequest::class => MockResponse::make(
            contractFixture('auth/reset-link-requested.json'),
        ),
        ResetPasswordRequest::class => MockResponse::make(contractFixture('auth/password-reset.json')),
    ]);
    $client = authClient($mock);

    $requested = $client->auth()->requestPasswordResetLink('member@example.test');
    $reset = $client->auth()->resetPassword(
        'reset-token',
        'member@example.test',
        'New-Password1#',
        'New-Password1#',
    );

    expect($requested->status)->toBe('reset_link_requested')
        ->and($reset->status)->toBe('password_reset');

    $mock->assertSent(fn (Request $request): bool => $request instanceof RequestPasswordResetLinkRequest
        && $request->resolveEndpoint() === '/auth/password/reset-link'
        && $request->body()->all() === ['email' => 'member@example.test']);
    $mock->assertSent(fn (Request $request): bool => $request instanceof ResetPasswordRequest
        && $request->resolveEndpoint() === '/auth/password/reset'
        && $request->body()->all() === [
            'token' => 'reset-token',
            'email' => 'member@example.test',
            'password' => 'New-Password1#',
            'password_confirmation' => 'New-Password1#',
        ]);
});

it('forwards only an explicitly supplied reset tenant without using the connector tenant by default', function (
    ?string $tenant,
) {
    $mock = new MockClient([
        RequestPasswordResetLinkRequest::class => MockResponse::make(contractFixture('auth/reset-link-requested.json')),
    ]);
    $client = authClient($mock, 'stale-visitor-token');

    $result = $client->auth()->requestPasswordResetLink('member@example.test', $tenant);

    expect($result)->toBeInstanceOf(AuthResult::class)
        ->and($result->status)->toBe('reset_link_requested')->and($result->extra)->toBe([]);
    $mock->assertSent(function (Request $request, Response $response) use ($tenant): bool {
        return $request instanceof RequestPasswordResetLinkRequest
            && $request->body()->all() === ['email' => 'member@example.test', ...($tenant === null ? [] : ['tenant' => $tenant])]
            && $response->getPendingRequest()->headers()->get('Authorization') === null
            && $response->getPendingRequest()->headers()->get('Accept') === AbstractAuthRequest::MEDIA_TYPE;
    });
    $mock->assertSentCount(1);
})->with(['explicit tenant' => ['explicit-club'], 'explicit null preserves old body' => [null]]);

it('keeps reset credentials out of validation exception diagnostics while preserving the auth errors', function () {
    $token = 'synthetic-reset-credential';
    $mock = new MockClient([
        ResetPasswordRequest::class => MockResponse::make(contractFixture('auth/validation.json'), 422),
    ]);
    try {
        authClient($mock, 'must-not-leak')->auth()->resetPassword(
            $token, 'member@example.test', 'New-Synthetic-Password-48!', 'New-Synthetic-Password-48!',
        );
        Assert::fail('Expected the existing reset validation contract.');
    } catch (RequestValidationException $exception) {
        expect($exception->errors)->toBe(['token' => ['Invalid password reset token.']])
            ->and($exception->getMessage())->not->toContain($token, 'New-Synthetic-Password-48!');
    }
    $mock->assertSent(function (Request $request, Response $response) use ($token): bool {
        return $request instanceof ResetPasswordRequest && $request->body()->get('token') === $token
            && $response->getPendingRequest()->headers()->get('Authorization') === null;
    });
    $mock->assertSentCount(1);
});

it('maps invalid credentials to the dedicated SDK exception', function () {
    $mock = new MockClient([
        CreateTokenRequest::class => MockResponse::make(
            contractFixture('auth/invalid-credentials.json'),
            401,
        ),
    ]);

    authClient($mock)->auth()->tokenFromCredentials(
        'member@example.test',
        'incorrect',
        'Club website',
    );
})->throws(InvalidCredentialsException::class);

it('maps confirmed two factor accounts to the dedicated SDK exception', function () {
    $mock = new MockClient([
        CreateTokenRequest::class => MockResponse::make(
            contractFixture('auth/two-factor-required.json'),
            409,
        ),
    ]);

    authClient($mock)->auth()->tokenFromCredentials(
        'member@example.test',
        'Secret-456-Ok',
        'Club website',
    );
})->throws(TwoFactorRequiredException::class);

it('maps the auth-v1 rate limit contract to the dedicated SDK exception', function () {
    $mock = new MockClient([
        CreateTokenRequest::class => MockResponse::make(
            contractFixture('auth/rate-limited.json'),
            429,
            ['Retry-After' => '42'],
        ),
    ]);

    try {
        authClient($mock)->auth()->tokenFromCredentials(
            'member@example.test',
            'Secret-456-Ok',
            'Club website',
        );
    } catch (RateLimitException $exception) {
        expect($exception->retryAfterSeconds)->toBe(42);

        return;
    }

    throw new RuntimeException('Expected an auth rate limit exception.');
});

it('passes auth-v1 validation errors through', function () {
    $validationMock = new MockClient([
        ResetPasswordRequest::class => MockResponse::make(contractFixture('auth/validation.json'), 422),
    ]);

    try {
        authClient($validationMock)->auth()->resetPassword(
            'invalid',
            'member@example.test',
            'New-Password1#',
            'New-Password1#',
        );
    } catch (RequestValidationException $exception) {
        expect($exception->errors)->toBe(['token' => ['Invalid password reset token.']]);

        return;
    }

    throw new RuntimeException('Expected an auth validation exception.');
});

it('maps revoked tokens to the stable authentication exception', function () {
    $unauthenticatedMock = new MockClient([
        RevokeCurrentTokenRequest::class => MockResponse::make(
            contractFixture('auth/unauthenticated.json'),
            401,
        ),
    ]);

    authClient($unauthenticatedMock, 'revoked-token')->auth()->revokeCurrentToken();
})->throws(AuthenticationException::class, 'The Membergy API rejected the supplied user token.');
