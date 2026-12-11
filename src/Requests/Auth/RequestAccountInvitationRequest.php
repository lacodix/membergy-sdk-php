<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Requests\Auth;

use Lacodix\MembergySdk\Requests\AbstractTenantRequest;
use Lacodix\MembergySdk\Requests\RedactsSensitivePayload;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Auth\NullAuthenticator;
use Saloon\Traits\Body\HasJsonBody;
use SensitiveParameter;

final class RequestAccountInvitationRequest extends AbstractTenantRequest implements HasBody
{
    use HasJsonBody;
    use RedactsSensitivePayload;

    /** @internal */
    public const HEADERS = [
        'Accept' => AbstractAuthRequest::MEDIA_TYPE,
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-store',
    ];

    protected Method $method = Method::POST;

    public function __construct(string $tenant, #[SensitiveParameter] private readonly string $email)
    {
        parent::__construct($tenant);
    }

    public function resolveEndpoint(): string
    {
        return $this->tenantEndpoint('account-invitations');
    }

    protected function defaultAuth(): NullAuthenticator
    {
        return new NullAuthenticator;
    }

    /** @return array<string, string> */
    protected function defaultHeaders(): array
    {
        return self::HEADERS;
    }

    /** @return array<string, string> */
    protected function defaultBody(): array
    {
        return ['email' => $this->email];
    }
}
