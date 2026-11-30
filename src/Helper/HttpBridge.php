<?php

declare(strict_types=1);

namespace Clesson\MCP\Helper;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Adapts framework HTTP objects without emitting output or authenticating requests.
 *
 * @package Clesson\MCP
 * @subpackage Helpers
 */
final class HttpBridge
{
    /**
     * Preserves headers and body; the caller supplies a trusted absolute request URI.
     *
     * @param array<string, mixed> $serverParameters Trusted SAPI parameters, not forwarded headers.
     */
    public function request(
        HTTPRequest $request,
        string $absoluteUri,
        array $serverParameters = []
    ): ServerRequestInterface {
        if (!in_array(parse_url($absoluteUri, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('An absolute HTTP request URI is required.');
        }
        return (new ServerRequest(
            $request->httpMethod(),
            $absoluteUri,
            $request->getHeaders(),
            $request->getBody(),
            '1.1',
            $serverParameters,
        ))->withQueryParams($request->getVars())->withParsedBody($request->postVars());
    }

    /** Converts an SDK response, preserving status and protocol/authentication headers. */
    public function response(ResponseInterface $response): HTTPResponse
    {
        $result = new HTTPResponse((string) $response->getBody(), $response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            if (strtolower($name) === 'set-cookie' && count($values) > 1) {
                throw new RuntimeException('Multiple cookies require a framework-native session response.');
            }
            $result->addHeader($name, implode(', ', $values));
        }
        return $result;
    }
}
