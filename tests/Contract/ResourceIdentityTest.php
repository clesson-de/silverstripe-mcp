<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Service\ResourceIdentity;
use InvalidArgumentException;
use Mcp\Server\Exception\InvalidArgumentException as SdkInvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies resource discovery and canonical URL restrictions.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class ResourceIdentityTest extends TestCase
{
    /** Metadata points to configured URLs and requests read-only initial access. */
    public function testMetadataUsesConfiguredResource(): void
    {
        $identity = new ResourceIdentity('https://cms.example.test/subsite/mcp', 'https://cms.example.test/oauth');
        $metadata = $identity->metadata();
        self::assertSame('/.well-known/oauth-protected-resource/subsite/mcp', $metadata->getMetadataPath());
        self::assertSame([Access::READ], $metadata->getScopesSupported());
        self::assertSame([$identity->issuer], $metadata->jsonSerialize()['authorization_servers']);
        self::assertSame($identity->resource, $metadata->getResource());
    }

    /** SDK transport development exceptions remain limited to loopback hosts. */
    public function testLoopbackDevelopmentIsSupported(): void
    {
        $identity = new ResourceIdentity('http://127.0.0.1:8080/mcp', 'http://127.0.0.1:8080/oauth');
        self::assertSame($identity->resource, $identity->metadata()->getResource());
    }

    /** The SDK refuses public plaintext, wildcard listeners and credentials. */
    #[DataProvider('unsafe_urls')]
    public function testUnsafeResourceUrlsAreRejected(string $url): void
    {
        $this->expectException(SdkInvalidArgumentException::class);
        new ResourceIdentity($url, 'https://cms.example.test/oauth');
    }

    /**
     * Provides endpoints unsuitable for canonical public resource identity.
     *
     * @return array<string, array{string}>
     */
    public static function unsafe_urls(): array
    {
        return [
            'plaintext' => ['http://cms.example.test/mcp'],
            'wildcard listener' => ['https://0.0.0.0/mcp'],
            'relative' => ['/mcp'],
        ];
    }

    /** Resource and issuer identity do not permit fragments or query variations. */
    #[DataProvider('ambiguous_urls')]
    public function testAmbiguousIdentitiesAreRejected(string $resource, string $issuer): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ResourceIdentity($resource, $issuer);
    }

    /**
     * Provides identities that could vary token audience or metadata routing.
     *
     * @return array<string, array{string, string}>
     */
    public static function ambiguous_urls(): array
    {
        return [
            'resource query' => ['https://cms.example.test/mcp?a=1', 'https://cms.example.test/oauth'],
            'resource fragment' => ['https://cms.example.test/mcp#x', 'https://cms.example.test/oauth'],
            'issuer query' => ['https://cms.example.test/mcp', 'https://cms.example.test/oauth?a=1'],
            'issuer fragment' => ['https://cms.example.test/mcp', 'https://cms.example.test/oauth#x'],
            'resource credentials' => ['https://user:password@cms.example.test/mcp', 'https://cms.example.test/oauth'],
            'issuer credentials' => ['https://cms.example.test/mcp', 'https://user:password@cms.example.test/oauth'],
        ];
    }
}
