<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Service\ResourceIdentity;
use DateTimeImmutable;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use LogicException;

/**
 * Maintains one absolute grant family across code exchange and refresh rotation.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class TokenRepository implements
    AccessTokenRepositoryInterface,
    AuthCodeRepositoryInterface,
    RefreshTokenRepositoryInterface
{
    private ?string $family = null;
    private int $familyExpires = 0;
    private array $replayedFamilies = [];

    /** Instances are per HTTP request and operate under the shared OAuth lock. */
    public function __construct(
        private ResourceIdentity $identity,
        private string $keyId,
        private CredentialStore $store
    ) {
    }

    /** Creates a resource-bound user access token. */
    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null
    ): AccessTokenEntityInterface {
        $token = new AccessToken($this->identity, $this->keyId);
        $token->setClient($clientEntity);
        if ($userIdentifier === null) {
            throw OAuthServerException::accessDenied('Member authorization is required.');
        }
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    /** Does not permit access-token issuance without a validated grant family. */
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        if ($this->family === null || $this->familyExpires <= time()) {
            throw OAuthServerException::accessDenied('The grant family has expired.');
        }
        $accessTokenEntity->setExpiryDateTime(new DateTimeImmutable('@' . min(
            $accessTokenEntity->getExpiryDateTime()->getTimestamp(),
            $this->familyExpires,
        )));
        $this->store->persist($accessTokenEntity, Storage::ACCESS, $this->family, $this->familyExpires);
    }

    /** Marks a previous access token revoked during refresh rotation. */
    public function revokeAccessToken(string $tokenId): void
    {
        $this->store->revoke($tokenId, Storage::ACCESS);
    }

    /** Unknown, expired and revoked access identifiers cannot authorize requests. */
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->store->unavailable($this->store->find($tokenId, Storage::ACCESS));
    }

    /** Delegates code encryption and PKCE handling to League. */
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode();
    }

    /** Creates a seven-day absolute family at the user's consent. */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->family = bin2hex(random_bytes(32));
        $this->familyExpires = time() + 604800;
        $this->store->persist($authCodeEntity, Storage::CODE, $this->family, $this->familyExpires);
    }

    /** A successfully exchanged code is consumed exactly once under the exchange lock. */
    public function revokeAuthCode(string $codeId): void
    {
        $this->store->revoke($codeId, Storage::CODE);
    }

    /** Restores only the validated code's grant family for subsequent issuance. */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return $this->restore($this->store->find($codeId, Storage::CODE), false);
    }

    /** Refresh tokens are only issued for user grants. */
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshToken();
    }

    /** Rotation inherits the original absolute expiration. */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        if (!$refreshTokenEntity instanceof RefreshToken) {
            throw new LogicException('An MCP refresh entity is required.');
        }
        $this->store->persistRefresh($refreshTokenEntity);
    }

    /** Consumes the old refresh identifier before minting its replacement. */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->store->revoke($tokenId, Storage::REFRESH);
    }

    /** Replaying a consumed refresh token invalidates all of its descendants. */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->restore($this->store->find($tokenId, Storage::REFRESH), true);
    }

    /** Applies replay revocation after a failed exchange transaction has rolled back. */
    public function persistReplayRevocations(): void
    {
        foreach ($this->replayedFamilies as $family) {
            $this->store->revokeFamily($family);
        }
    }

    /** Establishes the family only from a known, current credential record. */
    private function restore(?OAuthCredential $credential, bool $detectReplay): bool
    {
        if ($detectReplay && $credential !== null && $credential->Revoked) {
            $this->replayedFamilies[] = $credential->Family;
        }
        if ($this->store->unavailable($credential)) {
            return true;
        }
        $this->family = $credential->Family;
        $this->familyExpires = $credential->FamilyExpiresAt;
        return false;
    }
}
