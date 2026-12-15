<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Http;

use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\Requests\Auth\AbstractAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use SensitiveParameter;
use Throwable;

/** Retains a diagnostic-safe request and buffered response, without sender exception chains. */
final class MembergyResponse extends Response
{
    public function __construct(
        #[SensitiveParameter] ResponseInterface $psrResponse,
        #[SensitiveParameter] PendingRequest $pendingRequest,
        #[SensitiveParameter] RequestInterface $psrRequest,
        #[SensitiveParameter] ?Throwable $senderException = null,
    ) {
        unset($senderException); // Never retain the sender's credential-bearing exception chain.
        $connector = $pendingRequest->getConnector();
        assert($connector instanceof MembergyConnector);
        $invitationRequest = $pendingRequest->getRequest() instanceof RequestAccountInvitationRequest;
        $visitorIp = $invitationRequest ? $psrRequest->getHeaderLine(RequestAccountInvitationRequest::VISITOR_IP_HEADER) : '';
        $redact = static function (string $value) use ($connector, $visitorIp): string {
            $value = $connector->redactCredentials($value);

            return $visitorIp === '' ? $value : str_replace($visitorIp, '[Filtered]', $value);
        };
        $streams = $pendingRequest->getFactoryCollection()->streamFactory;
        $body = (string) $psrResponse->getBody();
        $safeBody = $redact($body);
        $psrResponse = $psrResponse->withBody($streams->createStream($safeBody));
        if ($body !== $safeBody) {
            $psrResponse = $psrResponse->withoutHeader('Content-Length');
        }
        foreach ($psrResponse->getHeaders() as $name => $values) {
            $psrResponse = $psrResponse->withHeader($name, array_map($redact, $values));
        }

        $psrRequest = $psrRequest->withoutHeader('X-Membergy-Cms-Token');
        if ($invitationRequest) {
            $psrRequest = $psrRequest->withoutHeader(RequestAccountInvitationRequest::VISITOR_IP_HEADER);
        }
        if ($pendingRequest->getRequest() instanceof AbstractAccountInvitationRequest) {
            $psrRequest = $psrRequest->withoutHeader('Content-Length')->withBody($streams->createStream());
        }

        parent::__construct($psrResponse, $pendingRequest, $psrRequest);
    }

    /** @return array<string, int> */
    public function __debugInfo(): array
    {
        return ['status' => $this->status()];
    }
}
