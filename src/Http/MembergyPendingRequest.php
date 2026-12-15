<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Http;

use JsonException;
use Lacodix\MembergySdk\Connectors\MembergyConnector;
use Lacodix\MembergySdk\Exceptions\RequestValidationException;
use Lacodix\MembergySdk\Exceptions\TransportException;
use Lacodix\MembergySdk\Exceptions\UnsafeRequestException;
use Lacodix\MembergySdk\Requests\Auth\AbstractAccountInvitationRequest;
use Lacodix\MembergySdk\Requests\Auth\RequestAccountInvitationRequest;
use Psr\Http\Message\RequestInterface;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Saloon\Repositories\Body\StringBodyRepository;
use SensitiveParameter;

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

    public function executeFatalPipeline(#[SensitiveParameter] FatalRequestException $throwable): void
    {
        if ($this->getRequest() instanceof AbstractAccountInvitationRequest) {
            $throwable = new FatalRequestException(new TransportException, $this);
        }

        parent::executeFatalPipeline($throwable);
    }

    public function createPsrRequest(): RequestInterface
    {
        $connector = $this->getConnector();
        assert($connector instanceof MembergyConnector);
        $operation = $this->getRequest();
        $invitationBody = null;
        if ($operation instanceof AbstractAccountInvitationRequest) {
            $headers = $this->headers();
            $host = array_filter($headers->all(), static fn (string $name): bool => strcasecmp($name, 'Host') === 0, ARRAY_FILTER_USE_KEY);
            $headers->set([...$host, ...AbstractAccountInvitationRequest::HEADERS]);
            try {
                $invitationBody = json_encode($operation->payload(), JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RequestValidationException([]);
            }
            $this->setBody(new StringBodyRepository($invitationBody));
        }

        $request = parent::createPsrRequest();
        $this->config()->merge(['allow_redirects' => false, 'debug' => false, 'on_stats' => null, 'on_headers' => null]);
        if ($invitationBody !== null) {
            $factories = $this->getFactoryCollection();
            $uri = $request->getUri();
            $expectedUri = $factories->uriFactory->createUri($connector->resolveBaseUrl().$operation->resolveEndpoint());
            if ($uri->getScheme() !== 'https' || $uri->getPath() !== $expectedUri->getPath()) {
                throw new UnsafeRequestException;
            }

            $connector->assertAccountInvitationTransport();
            $this->secureInvitationOptions();

            // Keep the PSR Host for the connector's validation and rebuild the other headers after both hooks.
            foreach (array_keys($request->getHeaders()) as $name) {
                if (strcasecmp($name, 'Host') !== 0) {
                    $request = $request->withoutHeader($name);
                }
            }
            foreach (AbstractAccountInvitationRequest::HEADERS as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            if ($operation instanceof RequestAccountInvitationRequest && ($visitorIp = $operation->visitorIp()) !== null) {
                $request = $request->withHeader(RequestAccountInvitationRequest::VISITOR_IP_HEADER, $visitorIp);
            }
            $request = $request->withMethod($operation->getMethod()->value)
                ->withUri($uri->withQuery(''), true)
                ->withBody($factories->streamFactory->createStream($invitationBody));
        }

        return $connector->authenticateCmsRequest($request, guest: $invitationBody !== null);
    }

    private function secureInvitationOptions(): void
    {
        // Saloon reads these options after the PSR hooks. Guzzle uses them when selecting its handler and applying TLS.
        $config = $this->config();
        $options = $config->all() + ['verify' => true, 'protocols' => ['https']];
        $verify = $options['verify'];
        if ($verify !== true && (! is_string($verify) || str_contains($verify, '://') || ! is_file($verify) || ! is_readable($verify))) {
            throw new UnsafeRequestException;
        }
        if (! is_array($options['protocols']) || ! in_array('https', $options['protocols'], true)) {
            throw new UnsafeRequestException;
        }

        // Raw options can override the handshake or carry additional trust policy. Require the built-in options.
        if (array_key_exists('handler', $options) || ! in_array($options['curl'] ?? null, [null, []], true)
            || ! in_array($options['stream_context'] ?? null, [null, []], true)) {
            throw new UnsafeRequestException;
        }

        $config->merge([
            'verify' => $verify,
            'protocols' => ['https'],
            'base_uri' => null,
            'idn_conversion' => false,
            'auth' => null,
            'cookies' => false,
            'headers' => null,
            '_conditional' => [],
            'body' => null,
            'json' => null,
            'form_params' => null,
            'multipart' => null,
            'query' => null,
            'decode_content' => true,
            'expect' => false,
            'sink' => null,
            'on_trailers' => null,
            'progress' => null,
            'curl' => null,
            'stream_context' => null,
            '_curl_retries' => 2, // Guzzle's CurlFactory stops before a rewind retry at this value.
        ]);
    }
}
