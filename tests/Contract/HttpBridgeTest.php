<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use Clesson\MCP\Helper\HttpBridge;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SilverStripe\Control\HTTPRequest;

/**
 * Protects transport framing and authentication headers at the framework boundary.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class HttpBridgeTest extends TestCase
{
    /** The bridge preserves the actual Host so the guard can reject spoofing. */
    public function testRequestPreservesBodyAndHeadersWithoutTrustingHost(): void
    {
        $request = new HTTPRequest('POST', 'mcp', [], [], '{"jsonrpc":"2.0"}');
        $request->addHeader('Host', 'attacker.example.test');
        $request->addHeader('Authorization', 'Bearer contract-placeholder');
        $request->addHeader('MCP-Protocol-Version', '2025-11-25');
        $result = (new HttpBridge())->request($request, 'https://cms.example.test/mcp');
        self::assertSame('cms.example.test', $result->getUri()->getHost());
        self::assertSame('attacker.example.test', $result->getHeaderLine('Host'));
        self::assertSame('Bearer contract-placeholder', $result->getHeaderLine('Authorization'));
        self::assertSame('2025-11-25', $result->getHeaderLine('MCP-Protocol-Version'));
        self::assertSame('{"jsonrpc":"2.0"}', (string) $result->getBody());
    }

    /** Token endpoint form fields and query parameters survive conversion. */
    public function testFormAndQueryArePreserved(): void
    {
        $request = new HTTPRequest('POST', 'oauth/token', ['state' => 'state'], ['grant_type' => 'authorization_code']);
        $result = (new HttpBridge())->request($request, 'https://cms.example.test/oauth/token?state=state');
        self::assertSame(['state' => 'state'], $result->getQueryParams());
        self::assertSame(['grant_type' => 'authorization_code'], $result->getParsedBody());
    }

    /** Authentication and backoff responses are not replaced by framework HTML. */
    public function testResponsePreservesAuthenticationStatusAndHeaders(): void
    {
        $result = (new HttpBridge())->response(new Response(401, [
            'WWW-Authenticate' => 'Bearer resource_metadata="https://cms.example.test/.well-known/oauth-protected-resource/mcp"',
            'Retry-After' => '10',
            'Content-Type' => 'application/json',
        ], '{"error":"invalid_token"}'));
        self::assertSame(401, $result->getStatusCode());
        self::assertStringContainsString('resource_metadata=', $result->getHeader('WWW-Authenticate'));
        self::assertSame('10', $result->getHeader('Retry-After'));
        self::assertSame('{"error":"invalid_token"}', $result->getBody());
    }

    /** An unsupported session response fails explicitly rather than corrupting cookies. */
    public function testMultipleCookiesAreNotSilentlyCombined(): void
    {
        $this->expectException(RuntimeException::class);
        (new HttpBridge())->response(new Response(200, ['Set-Cookie' => ['first=one', 'second=two']]));
    }
}
