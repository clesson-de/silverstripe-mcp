<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\OAuth\AccessToken;
use Clesson\MCP\Service\ResourceIdentity;
use DateTimeImmutable;
use Firebase\JWT\Key;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use LogicException;
use Mcp\Server\Transport\Http\OAuth\JwtTokenValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Verifies real signed League entities against the tagged MCP SDK validator.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class AccessTokenTest extends TestCase
{
    private string $privateKey = '';
    private string $publicKey;

    /** Generates ephemeral test keys without persisting credentials. */
    protected function setUp(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $this->privateKey)) {
            throw new RuntimeException('Could not generate ephemeral contract-test key.');
        }
        $details = openssl_pkey_get_details($key);
        if ($details === false) {
            throw new RuntimeException('Could not obtain contract-test public key.');
        }
        $this->publicKey = $details['key'];
    }

    /** A real signed token is accepted only for its configured MCP resource. */
    public function testSignedTokenHasResourceAudienceAndMemberSubject(): void
    {
        $serialized = $this->token()->toString();
        $result = $this->validator()->validate($serialized);
        self::assertTrue($result->isAllowed(), $result->getErrorDescription() ?? '');
        $claims = $this->claims($serialized);
        self::assertSame('https://cms.example.test/mcp', $claims['aud']);
        self::assertSame('17', $claims['sub']);
        self::assertSame('desktop-client', $claims['client_id']);
        self::assertSame(Access::READ, $claims['scope']);
    }

    /** Tokens cannot be reused against another MCP server or their OAuth client. */
    public function testWrongAudiencesAreRejected(): void
    {
        $serialized = $this->token()->toString();
        foreach (['https://other.example.test/mcp', 'desktop-client'] as $audience) {
            $result = $this->validator(audience: $audience)->validate($serialized);
            self::assertFalse($result->isAllowed());
            self::assertSame(401, $result->getStatusCode());
        }
    }

    /** A signature valid for another issuer does not authorize this CMS. */
    public function testWrongIssuerIsRejected(): void
    {
        $result = $this->validator(issuer: 'https://other.example.test/oauth')->validate($this->token()->toString());
        self::assertFalse($result->isAllowed());
        self::assertSame(401, $result->getStatusCode());
    }

    /** Tampering with claims invalidates the asymmetric signature. */
    public function testChangedMemberIsRejected(): void
    {
        $parts = explode('.', $this->token()->toString());
        $claims = $this->claims(implode('.', $parts));
        $claims['sub'] = '99';
        $parts[1] = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        self::assertFalse($this->validator()->validate(implode('.', $parts))->isAllowed());
    }

    /** Token entities cannot issue memberless grants. */
    public function testMissingMemberIsRejected(): void
    {
        $token = new AccessToken($this->identity(), 'test-key');
        $this->expectException(LogicException::class);
        $token->toString();
    }

    /** A supplied non-Member subject is not accepted as an application principal. */
    public function testNonMemberSubjectIsRejected(): void
    {
        $token = $this->token();
        $token->setUserIdentifier('desktop-client');
        $this->expectException(LogicException::class);
        $token->toString();
    }

    /** Expired entities fail before serialization. */
    public function testExpiredTokenIsRejected(): void
    {
        $token = $this->token();
        $token->setExpiryDateTime(new DateTimeImmutable('-1 minute'));
        $this->expectException(LogicException::class);
        $token->toString();
    }

    /** Constructs a League entity with verified resource-specific serialization. */
    private function token(): AccessToken
    {
        $token = new AccessToken($this->identity(), 'test-key');
        $token->setIdentifier('contract-token');
        $token->setUserIdentifier('17');
        $token->setExpiryDateTime(new DateTimeImmutable('+10 minutes'));
        $client = $this->createStub(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn('desktop-client');
        $token->setClient($client);
        $scope = $this->createStub(ScopeEntityInterface::class);
        $scope->method('getIdentifier')->willReturn(Access::READ);
        $token->addScope($scope);
        $token->setPrivateKey(new CryptKey($this->privateKey, null, false));
        return $token;
    }

    /** Creates a validator with a fixed public key and strict access-token type. */
    private function validator(
        string $audience = 'https://cms.example.test/mcp',
        string $issuer = 'https://cms.example.test/oauth',
    ): JwtTokenValidator {
        return new JwtTokenValidator(
            issuer: $issuer,
            audience: $audience,
            keys: ['test-key' => new Key($this->publicKey, 'RS256')],
            tokenType: 'at+jwt',
        );
    }

    /** Uses configured endpoints rather than incoming client values. */
    private function identity(): ResourceIdentity
    {
        return new ResourceIdentity('https://cms.example.test/mcp', 'https://cms.example.test/oauth');
    }

    /**
     * Reads claims for assertions only; production verification uses the SDK.
     *
     * @return array<string, mixed>
     */
    private function claims(string $serialized): array
    {
        $payload = explode('.', $serialized)[1];
        return json_decode(base64_decode(strtr($payload, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
    }
}
