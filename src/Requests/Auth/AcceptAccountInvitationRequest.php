<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Requests\Auth;

use SensitiveParameter;

final class AcceptAccountInvitationRequest extends AbstractAccountInvitationRequest
{
    public function __construct(
        string $tenant,
        #[SensitiveParameter] private readonly string $token,
        #[SensitiveParameter] private readonly string $password,
        #[SensitiveParameter] private readonly string $passwordConfirmation,
    ) {
        parent::__construct($tenant);
    }

    public function resolveEndpoint(): string
    {
        return $this->tenantEndpoint('account-invitations/accept');
    }

    public function payload(): array
    {
        return [
            'token' => $this->token,
            'password' => $this->password,
            'password_confirmation' => $this->passwordConfirmation,
        ];
    }
}
