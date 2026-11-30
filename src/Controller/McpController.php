<?php

declare(strict_types=1);

namespace Clesson\MCP\Controller;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Helper\HttpBridge;
use Clesson\MCP\OAuth\TokenValidator;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Service\ToolServer;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StreamableHttpTransport;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Serves token-authenticated MCP content operations, never CMS session credentials.
 *
 * @package Clesson\MCP
 * @subpackage Controllers
 */
class McpController extends EndpointController
{
    /** Every request validates bearer identity. URL example: /mcp */
    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            $identity = (new OAuthServer())->identity();
            return $this->dispatch($this->psrRequest($request, $identity->resource));
        });
    }

    /** Uses one actual provider registry for SDK dispatch and transport-level scope challenges. */
    private function dispatch(ServerRequestInterface $request): HTTPResponse
    {
        $tools = new ToolServer();
        $server = $tools->build();
        $validator = new TokenValidator();
        $transport = new StreamableHttpTransport(
            $request,
            middleware: $this->middleware($validator, $tools->scopePolicy()),
            maxBodyBytes: ServerConfiguration::config()->get(Limit::BODY_BYTES),
        );
        $response = $server->run($transport);
        $this->auditRejection($response, $validator);
        return (new HttpBridge())->response($response);
    }

    /** Authorization inspection and SDK dispatch enforce the same configured body cap. */
    private function middleware(TokenValidator $validator, ScopePolicy $policy): array
    {
        return [
            new CorsMiddleware(allowedOrigins: ServerConfiguration::config()->get(Configuration::ORIGINS)),
            new AuthorizationMiddleware(
                $validator,
                (new OAuthServer())->identity()->metadata(),
                $policy,
                maxBodyBytes: ServerConfiguration::config()->get(Limit::BODY_BYTES),
            ),
        ];
    }

    /** Step-up denials remain audited even though no content handler may run before fresh consent. */
    private function auditRejection(ResponseInterface $response, TokenValidator $validator): void
    {
        if ($response->getStatusCode() !== 403) {
            return;
        }
        $token = $validator->validatedToken();
        (new AuditWriter())->write('mcp_authorization', 'denied', [
            'member' => $token === null ? null : (int) $token->getSubject(),
            'client' => $token?->getClientId(),
        ]);
    }
}
