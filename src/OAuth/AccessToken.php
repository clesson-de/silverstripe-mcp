<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Service\ResourceIdentity;
use DateTimeImmutable;
use InvalidArgumentException;
use Lcobucci\JWT\Builder;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use LogicException;
use SensitiveParameter;

/**
 * Issues resource-bound access tokens instead of League's client-audience JWTs.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class AccessToken implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    private ?CryptKeyInterface $privateKey = null;

    /** Requires deployment-configured resource identity and signing key ID. */
    public function __construct(private readonly ResourceIdentity $identity, private readonly string $keyId)
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $keyId) !== 1) {
            throw new InvalidArgumentException('A valid signing key identifier is required.');
        }
    }

    /** Accepts the signing key supplied by League's authorization server. */
    public function setPrivateKey(#[SensitiveParameter] CryptKeyInterface $privateKey): void
    {
        $this->privateKey = $privateKey;
    }

    /** Serializes the token with issuer, resource audience and explicit client binding. */
    public function toString(): string
    {
        $this->assertReady();
        $configuration = $this->signingConfiguration();
        return $this->tokenBuilder($configuration)
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();
    }

    /** Prevents accidentally issuing application-only or incomplete tokens. */
    private function assertReady(): void
    {
        if (!isset($this->identifier, $this->expiryDateTime, $this->client)) {
            throw new LogicException('Token identifier, expiry and client are required.');
        }
        if ($this->privateKey === null || $this->getIdentifier() === '' || !$this->getUserIdentifier()) {
            throw new LogicException('Member, token identifier and signing key are required.');
        }
        $this->memberIdentifier();
        if ($this->getExpiryDateTime() <= new DateTimeImmutable()) {
            throw new LogicException('Access tokens must expire in the future.');
        }
    }

    /** Builds a standard asymmetric signer without custom cryptographic primitives. */
    private function signingConfiguration(): Configuration
    {
        if ($this->privateKey === null) {
            throw new LogicException('A signing key is required.');
        }
        return Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->privateKey->getKeyContents(), $this->privateKey->getPassPhrase() ?? ''),
            InMemory::plainText('unused'),
        );
    }

    /** Builds claims shared by the MCP validator and League resource server. */
    private function tokenBuilder(Configuration $configuration): Builder
    {
        $scopes = array_map(
            static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $this->getScopes()
        );
        return $configuration->builder()
            ->withHeader('typ', 'at+jwt')->withHeader('kid', $this->keyId)
            ->issuedBy($this->identity->issuer)->permittedFor($this->identity->resource)
            ->identifiedBy($this->getIdentifier())->relatedTo($this->memberIdentifier())
            ->issuedAt(new DateTimeImmutable())->canOnlyBeUsedAfter(new DateTimeImmutable())
            ->expiresAt($this->getExpiryDateTime())
            ->withClaim('client_id', $this->getClient()->getIdentifier())
            ->withClaim('scope', implode(' ', $scopes))->withClaim('scopes', $scopes);
    }

    /** Rejects subjects that cannot represent an existing positive Member ID. */
    private function memberIdentifier(): string
    {
        $subject = $this->getUserIdentifier();
        if ($subject === null || preg_match('/^[1-9][0-9]*$/D', $subject) !== 1) {
            throw new LogicException('A positive Member identifier is required.');
        }
        return $subject;
    }
}
