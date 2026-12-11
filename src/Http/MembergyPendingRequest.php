<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Http;

use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Psr\Http\Message\RequestInterface;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

/** Applies credentials only after both Saloon PSR hooks have finished. */
final class MembergyPendingRequest extends PendingRequest
{
    /** @return class-string<Response> */
    public function getResponseClass(): string
    {
        return MembergyResponse::class;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['request' => $this->getRequest()::class];
    }

    public function createPsrRequest(): RequestInterface
    {
        $guest = $this->getRequest() instanceof RequestAccountInvitationRequest;
        if ($guest) {
            $headers = $this->headers();
            $host = array_filter($headers->all(), static fn (string $name): bool => strcasecmp($name, 'Host') === 0, ARRAY_FILTER_USE_KEY);
            $headers->set([...$host, ...RequestAccountInvitationRequest::HEADERS]);
        }

        $request = parent::createPsrRequest();
        $this->config()->merge(['allow_redirects' => false, 'debug' => false, 'on_stats' => null, 'on_headers' => null]);
        if ($guest) {
            // Guzzle can add credentials and cookies after the PSR request is built.
            $this->config()->merge([
                'auth' => null,
                'cookies' => false,
                'headers' => null,
                '_conditional' => [],
                'curl' => null,
                'stream_context' => null,
            ]);

            // Keep the PSR Host for the connector's validation and rebuild the other headers after both hooks.
            foreach (array_keys($request->getHeaders()) as $name) {
                if (strcasecmp($name, 'Host') !== 0) {
                    $request = $request->withoutHeader($name);
                }
            }
            foreach (RequestAccountInvitationRequest::HEADERS as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
        }
        $connector = $this->getConnector();
        assert($connector instanceof MembergyConnector);

        return $connector->authenticateCmsRequest($request, guest: $guest);
    }
}
