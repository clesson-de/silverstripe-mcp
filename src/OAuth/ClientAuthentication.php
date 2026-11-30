<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Applies registered public/confidential client authentication to token revocation.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class ClientAuthentication
{
    /** Requires exactly one credential mechanism and the current client policy. */
    public function authenticate(ServerRequestInterface $request): string
    {
        [$id, $secret] = $this->credentials($request);
        if (!(new ClientRepository())->validateClient($id, $secret, 'refresh_token')) {
            throw OAuthServerException::invalidClient($request);
        }
        return $id;
    }

    /** Supports RFC 6749 form credentials or HTTP Basic, never both. */
    private function credentials(ServerRequestInterface $request): array
    {
        $form = $request->getParsedBody();
        $header = $request->getHeaderLine('Authorization');
        if ($header === '') {
            if (
                !is_array($form) || !is_string($form['client_id'] ?? null)
                || (isset($form['client_secret']) && !is_string($form['client_secret']))
            ) {
                throw OAuthServerException::invalidRequest('client_id');
            }
            return [$form['client_id'], $form['client_secret'] ?? null];
        }
        if (isset($form['client_id']) || isset($form['client_secret'])) {
            throw OAuthServerException::invalidRequest('client_id', 'Use only one client authentication mechanism.');
        }
        return $this->basic($header, $request);
    }

    /** Basic credentials use form-url-decoding, not unchecked raw header values. */
    private function basic(string $header, ServerRequestInterface $request): array
    {
        $encoded = preg_match('/^Basic ([A-Za-z0-9+\/=]+)$/D', $header, $matches) === 1
            ? base64_decode($matches[1], true) : false;
        if ($encoded === false || !str_contains($encoded, ':')) {
            throw OAuthServerException::invalidClient($request);
        }
        [$id, $secret] = explode(':', $encoded, 2);
        return [urldecode($id), urldecode($secret)];
    }
}
