<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Requests\Auth;

use SensitiveParameter;

final class RequestAccountInvitationRequest extends AbstractAccountInvitationRequest
{
    public const VISITOR_IP_HEADER = 'X-Membergy-Client-IP';

    public function __construct(
        string $tenant,
        #[SensitiveParameter] private readonly string $email,
        #[SensitiveParameter] private readonly ?string $visitorIp = null,
    ) {
        parent::__construct($tenant);
    }

    public function visitorIp(): ?string
    {
        return $this->visitorIp !== null && filter_var($this->visitorIp, FILTER_VALIDATE_IP) !== false
            ? $this->visitorIp
            : null;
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
