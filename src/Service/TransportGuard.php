<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Limit;
use GuzzleHttp\Psr7\Response;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Applies shared pre-authentication limits and validates configured Host and Origin.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class TransportGuard
{
    /** Rejects oversized requests and validates DNS rebinding policy before dispatch. */
    public function check(ServerRequestInterface $request): void
    {
        $this->limit($request);
        $this->authority($request);
        $middleware = new DnsRebindingProtectionMiddleware(
            allowedHosts: [$request->getUri()->getHost()],
            allowedOrigins: ServerConfiguration::config()->get(Configuration::ORIGINS),
        );
        $response = $middleware->process($request, $this->accepted());
        if ($response->getStatusCode() !== 204) {
            throw new TransportException('Host or Origin is not permitted.', 403);
        }
        if (strlen((string) $request->getBody()) > ServerConfiguration::config()->get(Limit::BODY_BYTES)) {
            throw new TransportException('Request body is too large.', 413);
        }
    }

    /** A canonical endpoint binds both hostname and port, not just the SDK's hostname allowlist. */
    private function authority(ServerRequestInterface $request): void
    {
        $uri = $request->getUri();
        $actual = parse_url($uri->getScheme() . '://' . $request->getHeaderLine('Host'));
        $defaultPort = $uri->getScheme() === 'https' ? 443 : 80;
        if (
            !is_array($actual) || !isset($actual['host'])
            || array_diff(array_keys($actual), ['scheme', 'host', 'port']) !== []
            || strcasecmp($actual['host'], $uri->getHost()) !== 0
            || ($actual['port'] ?? $defaultPort) !== ($uri->getPort() ?? $defaultPort)
        ) {
            throw new TransportException('The request authority does not match the configured endpoint.', 403);
        }
    }

    /** A synthetic handler lets the SDK perform validation without content execution. */
    private function accepted(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            /** Returns the guard's success marker, not a public operation response. */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
    }

    /** Uses the direct peer address, never a client-supplied forwarded header. */
    private function limit(ServerRequestInterface $request): void
    {
        $peer = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        if (!is_string($peer) || filter_var($peer, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('The trusted request peer address is unavailable.');
        }
        (new RuntimeStore())->limit('ip:' . $peer, ServerConfiguration::config()->get(Limit::IP_REQUESTS));
    }
}
