<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Service\OAuthServer;
use Firebase\JWT\Key;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Mcp\Server\Transport\Http\OAuth\JwtTokenValidator;
use Mcp\Server\Authorization\AccessToken as ValidatedToken;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * Validates signature/resource and rechecks stored revocation and Member identity.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class TokenValidator implements AuthorizationTokenValidatorInterface
{
    /** Request-local validated identity for mandatory HTTP authorization-denial auditing. */
    private ?ValidatedToken $validated = null;

    /** Cryptographic validation never trusts token-provided key URLs. */
    public function validate(string $accessToken): AuthorizationResult
    {
        $this->validated = null;
        $result = $this->cryptographic($accessToken);
        $result = $result->isAllowed() ? $this->storedIdentity($result) : $result;
        $this->validated = $result->getAccessToken();
        return $result;
    }

    /** Never returns an identity from a failed or skipped bearer validation. */
    public function validatedToken(): ?ValidatedToken
    {
        return $this->validated;
    }

    /** Also verifies already-revoked JWTs for the idempotent RFC 7009 endpoint. */
    public function cryptographic(string $accessToken): AuthorizationResult
    {
        $server = new OAuthServer();
        $identity = $server->identity();
        $validator = new JwtTokenValidator(
            $identity->issuer,
            $identity->resource,
            [$server->keyId() => new Key($server->key('MCP_PUBLIC_KEY_PATH')->getKeyContents(), 'RS256')],
            tokenType: 'at+jwt'
        );
        return $validator->validate($accessToken);
    }

    /** Disabling a client or deleting/restricting a Member invalidates existing access. */
    private function storedIdentity(AuthorizationResult $result): AuthorizationResult
    {
        $token = $result->getAccessToken();
        $store = new CredentialStore();
        $record = $store->find((string) $token->getClaim('jti'), Storage::ACCESS);
        $member = Member::get()->byID((int) $token->getSubject());
        $client = (new ClientRepository())->getClientEntity($token->getClientId() ?? '');
        if (
            $store->unavailable($record) || $member === null || $client === null
            || $record->MemberID !== (int) $token->getSubject()
            || $record->ClientIdentifier !== $token->getClientId()
            || !Permission::check('CMS_ACCESS', 'any', $member)
        ) {
            return AuthorizationResult::unauthorized('invalid_token');
        }
        return $result;
    }
}
