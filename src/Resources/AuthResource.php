<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Resources;

use JsonException;
use Lacodix\MembergySdk\DataObjects\AccessToken;
use Lacodix\MembergySdk\DataObjects\AuthResult;
use Lacodix\MembergySdk\Exceptions\HydrationException;
use Lacodix\MembergySdk\Exceptions\RequestValidationException;
use Lacodix\MembergySdk\Requests\Auth\AcceptAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Auth\CompleteTwoFactorRequest;
use Lacodix\MembergySdk\Requests\Auth\CreateTokenRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestPasswordResetLinkRequest;
use Lacodix\MembergySdk\Requests\Auth\ResetPasswordRequest;
use Lacodix\MembergySdk\Requests\Auth\RevokeCurrentTokenRequest;
use Lacodix\MembergySdk\Support\Payload;
use Saloon\Http\Response;
use SensitiveParameter;

final class AuthResource extends AbstractResource
{
    private const int INVITATION_PASSWORD_MAX_BYTES = 72;

    public function tokenFromCredentials(
        string $email,
        #[SensitiveParameter] string $password,
        string $deviceName,
        bool $remember = false,
    ): AccessToken {
        $resource = $this->withoutUserToken();
        $response = $resource->send(new CreateTokenRequest($email, $password, $deviceName, $remember));

        return AccessToken::fromArray(Payload::data(Payload::fromResponse($response)));
    }

    public function completeTwoFactor(
        #[SensitiveParameter] string $challenge,
        #[SensitiveParameter] ?string $code = null,
        #[SensitiveParameter] ?string $recoveryCode = null,
    ): AccessToken {
        $response = $this->withoutUserToken()->send(new CompleteTwoFactorRequest($challenge, $code, $recoveryCode));

        return AccessToken::fromArray(Payload::data(Payload::fromResponse($response)));
    }

    public function revokeCurrentToken(): AuthResult
    {
        $response = $this->send(new RevokeCurrentTokenRequest);

        return AuthResult::fromArray(Payload::data(Payload::fromResponse($response)));
    }

    public function requestAccountInvitation(
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] ?string $visitorIp = null,
    ): AuthResult {
        $response = $this->send(new RequestAccountInvitationRequest($this->connector->tenant(), $email, $visitorIp));

        return $this->invitationAcknowledgement($response, 202, 'invitation_requested');
    }

    public function acceptAccountInvitation(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordConfirmation,
    ): AuthResult {
        if (strlen($password) > self::INVITATION_PASSWORD_MAX_BYTES) {
            throw new RequestValidationException(
                ['password' => ['The password is too long. Choose a shorter password.']],
                errorCode: 'password_too_long',
            );
        }

        $response = $this->send(new AcceptAccountInvitationRequest(
            $this->connector->tenant(), $token, $password, $passwordConfirmation,
        ));

        return $this->invitationAcknowledgement($response, 200, 'invitation_accepted');
    }

    public function requestPasswordResetLink(string $email, ?string $tenant = null): AuthResult
    {
        $resource = $this->withoutUserToken();
        $response = $resource->send(new RequestPasswordResetLinkRequest($email, $tenant));

        return AuthResult::fromArray(Payload::data(Payload::fromResponse($response)));
    }

    public function resetPassword(
        #[SensitiveParameter] string $token,
        string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordConfirmation,
    ): AuthResult {
        $resource = $this->withoutUserToken();
        $response = $resource->send(new ResetPasswordRequest(
            $token,
            $email,
            $password,
            $passwordConfirmation,
        ));

        return AuthResult::fromArray(Payload::data(Payload::fromResponse($response)));
    }

    private function invitationAcknowledgement(#[SensitiveParameter] Response $response, int $httpStatus, string $status): AuthResult
    {
        try {
            if ($response->status() === $httpStatus && Payload::fromResponse($response) === ['data' => ['status' => $status]]) {
                return new AuthResult(status: $status);
            }
        } catch (HydrationException|JsonException) {
            // Report malformed acknowledgements without retaining the response or parser exception.
        }

        throw new HydrationException('Invalid account invitation acknowledgement.');
    }

    private function withoutUserToken(): self
    {
        return $this->connector->hasUserToken()
            ? new self($this->connector->withoutUserToken())
            : $this;
    }
}
