<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Service\ResourceIdentity;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Enforces MCP resource indicators and S256 beyond League's default grant policy.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final readonly class RequestPolicy
{
    /** Binds authorization and token requests to one deployment-configured resource. */
    public function __construct(private ResourceIdentity $identity)
    {
    }

    /** Requires resource binding and S256 for public and confidential clients alike. */
    public function authorization(ServerRequestInterface $request): void
    {
        $parameters = $request->getQueryParams();
        $this->resource($parameters);
        if (($parameters['code_challenge_method'] ?? null) !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'PKCE S256 is required.');
        }
        $challenge = $parameters['code_challenge'] ?? null;
        if (!is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1) {
            throw OAuthServerException::invalidRequest('code_challenge', 'A SHA-256 PKCE challenge is required.');
        }
    }

    /** Token requests may not change resources or enable unrelated grant types. */
    public function token(ServerRequestInterface $request): void
    {
        $parameters = $request->getParsedBody();
        if (!is_array($parameters)) {
            throw OAuthServerException::invalidRequest('grant_type', 'A form-encoded token request is required.');
        }
        $this->resource($parameters);
        if (!in_array($parameters['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true)) {
            throw OAuthServerException::unsupportedGrantType();
        }
    }

    /**
     * Rejects absent, multiple or foreign resource indicators rather than ignoring them.
     *
     * @param array<string, mixed> $parameters
     */
    private function resource(array $parameters): void
    {
        if (($parameters['resource'] ?? null) !== $this->identity->resource) {
            throw OAuthServerException::invalidRequest('resource', 'The configured MCP resource is required.');
        }
    }
}
