<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Requests\Auth;

use SensitiveParameter;

final class RequestAccountInvitationRequest extends AbstractAccountInvitationRequest
{
    public function __construct(string $tenant, #[SensitiveParameter] private readonly string $email)
    {
        parent::__construct($tenant);
    }

    public function resolveEndpoint(): string
    {
        return $this->tenantEndpoint('account-invitations');
    }

    public function payload(): array
    {
        return ['email' => $this->email];
    }
}
