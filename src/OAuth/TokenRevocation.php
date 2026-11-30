<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Service\OAuthServer;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Defuse\Crypto\Exception\BadFormatException;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Revokes complete grant families without revealing whether a supplied token exists.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class TokenRevocation
{
    use CryptTrait;

    /** Library encryption is reused; no independent credential encoding is introduced. */
    public function __construct()
    {
        $this->setEncryptionKey((new OAuthServer())->encryptionKey());
    }

    /** RFC 7009 invalid/unknown tokens deliberately return the same successful response. */
    public function revoke(ServerRequestInterface $request): void
    {
        $client = (new ClientAuthentication())->authenticate($request);
        $form = $request->getParsedBody();
        if (!is_array($form) || !is_string($form['token'] ?? null) || $form['token'] === '') {
            throw OAuthServerException::invalidRequest('token');
        }
        $record = $this->find($form['token']);
        if ($record !== null && $record->ClientIdentifier === $client) {
            (new CredentialStore())->revokeFamily($record->Family);
        }
        (new AuditWriter())->write('oauth_revocation', 'completed', ['client' => $client]);
    }

    /** Both access JWTs and encrypted refresh credentials resolve to stored digest identities. */
    private function find(string $token): ?OAuthCredential
    {
        if (substr_count($token, '.') === 2) {
            return $this->accessCredential($token);
        }
        try {
            $payload = json_decode($this->decrypt($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException | JsonException $exception) {
            return null;
        } catch (LogicException $exception) {
            if (!$exception->getPrevious() instanceof BadFormatException) {
                throw $exception;
            }
            return null;
        }
        return is_array($payload) && is_string($payload['refresh_token_id'] ?? null)
            ? (new CredentialStore())->find($payload['refresh_token_id'], Storage::REFRESH) : null;
    }

    /** Only cryptographically valid JWT identities may resolve to access grant families. */
    private function accessCredential(string $token): ?OAuthCredential
    {
        $result = (new TokenValidator())->cryptographic($token);
        return $result->isAllowed()
            ? (new CredentialStore())->find((string) $result->getAccessToken()->getClaim('jti'), Storage::ACCESS)
            : null;
    }
}
