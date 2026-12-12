<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Requests\Auth;

use Lacodix\MembergySdk\Requests\AbstractTenantRequest;
use Lacodix\MembergySdk\Requests\RedactsSensitivePayload;
use LogicException;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Auth\NullAuthenticator;
use Saloon\Traits\Body\HasJsonBody;

/** @internal */
abstract class AbstractAccountInvitationRequest extends AbstractTenantRequest implements HasBody
{
    use HasJsonBody;
    use RedactsSensitivePayload;

    public const HEADERS = [
        'Accept' => AbstractAuthRequest::MEDIA_TYPE,
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-store',
    ];

    protected Method $method = Method::POST;

    /** @return array<string, string> */
    abstract public function payload(): array;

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
        return $this->payload();
    }

    /** @return array<never, never> */
    final public function __serialize(): array
    {
        throw new LogicException('Account invitation requests cannot be serialized.');
    }
}
