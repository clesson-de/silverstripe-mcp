<?php

declare(strict_types=1);

namespace Clesson\MCP\Controller;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\TransportException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Serves public discovery metadata only; never reveals CMS content.
 *
 * @package Clesson\MCP
 * @subpackage Controllers
 */
class MetadataController extends EndpointController
{
    /** Public GET discovery. URL example: /.well-known/oauth-protected-resource/mcp */
    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            if ($request->httpMethod() !== 'GET') {
                throw new TransportException('Metadata requires GET.', 405);
            }
            $server = new OAuthServer();
            $identity = $server->identity();
            $protected = str_contains($request->getURL(), 'oauth-protected-resource');
            $this->psrRequest($request, $protected ? $identity->resource : $identity->issuer);
            $document = $protected ? $identity->metadata()->jsonSerialize() : $this->authorizationMetadata();
            return (new HTTPResponse(json_encode($document, JSON_THROW_ON_ERROR)))
                ->addHeader('Content-Type', 'application/json')->addHeader('Cache-Control', 'no-store');
        });
    }

    /** Uses only trusted configuration for authorization-server endpoint advertisement. */
    private function authorizationMetadata(): array
    {
        $issuer = (new OAuthServer())->identity()->issuer;
        return [
            'issuer' => $issuer, 'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token', 'scopes_supported' => array_keys(Access::permissions()),
            'revocation_endpoint' => $issuer . '/revoke',
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }
}
