<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Exercises the tagged SDK without publishing a site endpoint.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class ProtocolTest extends TestCase
{
    /** Legacy clients can negotiate without a persistent transport session. */
    public function testLegacyInitializationIsSupported(): void
    {
        $response = $this->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new stdClass(),
                'clientInfo' => ['name' => 'contract-client', 'version' => '1.0'],
            ],
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2025-11-25', $this->body($response)['result']['protocolVersion']);
    }

    /** The current stateless protocol era uses body metadata and matching headers. */
    public function testModernDiscoveryIsSupported(): void
    {
        $response = $this->dispatch($this->modernRequest(), [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertContains('2026-07-28', $this->body($response)['result']['supportedVersions']);
    }

    /** Contradictory protocol metadata is refused before dispatch. */
    public function testModernProtocolHeaderMismatchIsRejected(): void
    {
        $response = $this->dispatch($this->modernRequest(), [
            'MCP-Protocol-Version' => '2025-11-25',
            'Mcp-Method' => 'server/discover',
        ]);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32020, $this->body($response)['error']['code']);
    }

    /** A browser's foreign Origin cannot be bypassed by a valid local Host. */
    public function testForeignOriginIsRejected(): void
    {
        $response = $this->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Origin' => 'https://attacker.example.test',
        ]);
        self::assertSame(403, $response->getStatusCode());
    }

    /** Body size limits reject the actual oversized request. */
    public function testOversizedBodyIsRejected(): void
    {
        $response = $this->dispatch(['oversized' => str_repeat('x', 1024)], maxBodyBytes: 128);
        self::assertSame(413, $response->getStatusCode());
    }

    /**
     * Runs a sessionless SDK transport with its standard security middleware.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function dispatch(array $body, array $headers = [], int $maxBodyBytes = 1048576): ResponseInterface
    {
        $request = new ServerRequest(
            'POST',
            'http://localhost/mcp',
            $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'],
            json_encode($body, JSON_THROW_ON_ERROR),
        );
        $server = Server::builder()->setServerInfo('Contract Server', '0.1.0')->build();
        return $server->run(new StreamableHttpTransport($request, maxBodyBytes: $maxBodyBytes));
    }

    /**
     * Provides a modern request without relying on connection state.
     *
     * @return array<string, mixed>
     */
    private function modernRequest(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'server/discover',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            ]],
        ];
    }

    /**
     * Decodes a JSON transport response for protocol assertions.
     *
     * @return array<string, mixed>
     */
    private function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
