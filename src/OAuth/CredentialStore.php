<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Security\MemberPolicy;
use DateTimeImmutable;
use LogicException;
use League\OAuth2\Server\Entities\TokenInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use SilverStripe\Security\Member;

/**
 * Persists digests and grant metadata under the OAuth exchange lock.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class CredentialStore
{
    /** Finds an identifier digest without storing the raw credential. */
    public function find(string $identifier, string $kind): ?OAuthCredential
    {
        return OAuthCredential::get()->filter([
            Storage::DIGEST => hash('sha256', $identifier), Storage::KIND => $kind,
        ])->first();
    }

    /** Writes a library-generated identifier and its absolute grant lifetime. */
    public function persist(TokenInterface $token, string $kind, string $family, int $familyExpires): void
    {
        if ($this->find($token->getIdentifier(), $kind) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        OAuthCredential::create([
            Storage::DIGEST => hash('sha256', $token->getIdentifier()), Storage::KIND => $kind,
            Storage::FAMILY => $family, Storage::FAMILY_EXPIRES => $familyExpires,
            Storage::CLIENT => $token->getClient()->getIdentifier(),
            Storage::MEMBER => (int) $token->getUserIdentifier(),
            Storage::EXPIRES => min($token->getExpiryDateTime()->getTimestamp(), $familyExpires),
            Storage::METADATA => $this->metadata($token),
        ])->write();
    }

    /** Captures issuance-time identity and scopes without retaining a raw credential. */
    private function metadata(TokenInterface $token): string
    {
        $member = Member::get()->byID((int) $token->getUserIdentifier())
            ?? throw new LogicException('The grant Member is unavailable.');
        return json_encode([
            'security_stamp' => (new MemberPolicy())->stamp($member),
            'scopes' => array_map(static fn ($scope): string => $scope->getIdentifier(), $token->getScopes()),
        ], JSON_THROW_ON_ERROR);
    }

    /** Revocation metadata survives until the full family lifetime expires. */
    public function revoke(string $identifier, string $kind): void
    {
        $credential = $this->find($identifier, $kind);
        if ($credential !== null) {
            $credential->Revoked = true;
            $credential->write();
        }
    }

    /** Revokes all current and future refresh descendants of a grant. */
    public function revokeFamily(string $family): void
    {
        foreach (OAuthCredential::get()->filter(Storage::FAMILY, $family) as $credential) {
            $credential->Revoked = true;
            $credential->write();
        }
    }

    /** Unknown or expired identifiers always fail closed. */
    public function unavailable(?OAuthCredential $credential): bool
    {
        if (
            $credential === null || $credential->Revoked
            || $credential->ExpiresAt <= time() || $credential->FamilyExpiresAt <= time()
        ) {
            return true;
        }
        $member = Member::get()->byID($credential->MemberID);
        $metadata = json_decode($credential->Metadata, true, flags: JSON_THROW_ON_ERROR);
        return $member === null || !(new MemberPolicy())->eligible($member)
            || !hash_equals((new MemberPolicy())->stamp($member), $metadata['security_stamp'] ?? '');
    }

    /** Refresh metadata inherits the access token's family instead of extending it. */
    public function persistRefresh(RefreshToken $token): void
    {
        $access = $this->find($token->getAccessToken()->getIdentifier(), Storage::ACCESS);
        if ($access === null) {
            throw new LogicException('A persisted access token is required before refresh issuance.');
        }
        $token->setExpiryDateTime(new DateTimeImmutable('@' . $access->FamilyExpiresAt));
        $record = clone $token->getAccessToken();
        $record->setIdentifier($token->getIdentifier());
        $record->setExpiryDateTime($token->getExpiryDateTime());
        $this->persist($record, Storage::REFRESH, $access->Family, $access->FamilyExpiresAt);
    }
}
