<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use Clesson\MCP\OAuth\RequestPolicy;
use Clesson\MCP\Service\ResourceIdentity;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies MCP-specific restrictions not supplied by the OAuth library.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class RequestPolicyTest extends TestCase
{
    /** A valid resource and S256 challenge pass the pre-grant policy. */
    public function testS256AuthorizationPassesPolicy(): void
    {
        $this->policy()->authorization((new ServerRequest('GET', 'https://cms.example.test/oauth/authorize'))
            ->withQueryParams($this->authorizationParameters()));
        $this->addToAssertionCount(1);
    }

    /** PKCE downgrade, malformed challenges and resource substitution fail. */
    #[DataProvider('invalid_authorization_parameters')]
    public function testInvalidAuthorizationIsRejected(array $override): void
    {
        $this->expectException(OAuthServerException::class);
        $parameters = array_replace($this->authorizationParameters(), $override);
        $this->policy()->authorization((new ServerRequest('GET', 'https://cms.example.test/oauth/authorize'))
            ->withQueryParams($parameters));
    }

    /**
     * Covers public and confidential client requests before library validation.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalid_authorization_parameters(): array
    {
        return [
            'plain' => [['code_challenge_method' => 'plain']],
            'absent method' => [['code_challenge_method' => null]],
            'absent challenge' => [['code_challenge' => null]],
            'bad length' => [['code_challenge' => 'short']],
            'bad encoding' => [['code_challenge' => str_repeat('+', 43)]],
            'absent resource' => [['resource' => null]],
            'foreign resource' => [['resource' => 'https://other.example.test/mcp']],
            'multiple resources' => [['resource' => ['https://cms.example.test/mcp']]],
        ];
    }

    /** Valid authorization-code and refresh exchanges retain resource binding. */
    public function testSupportedTokenGrantsPassPolicy(): void
    {
        foreach (['authorization_code', 'refresh_token'] as $grant) {
            $this->policy()->token((new ServerRequest('POST', 'https://cms.example.test/oauth/token'))
                ->withParsedBody(['resource' => 'https://cms.example.test/mcp', 'grant_type' => $grant]));
            $this->addToAssertionCount(1);
        }
    }

    /** Other grants and malformed or foreign resources fail closed. */
    #[DataProvider('invalid_token_parameters')]
    public function testInvalidTokenExchangeIsRejected(array $parameters): void
    {
        $this->expectException(OAuthServerException::class);
        $this->policy()->token((new ServerRequest('POST', 'https://cms.example.test/oauth/token'))
            ->withParsedBody($parameters));
    }

    /**
     * Provides requests that must not be delegated to permissive grant defaults.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalid_token_parameters(): array
    {
        return [
            'missing resource' => [['grant_type' => 'authorization_code']],
            'wrong resource' => [['resource' => 'https://other.example.test/mcp', 'grant_type' => 'refresh_token']],
            'password grant' => [['resource' => 'https://cms.example.test/mcp', 'grant_type' => 'password']],
            'client credentials' => [['resource' => 'https://cms.example.test/mcp', 'grant_type' => 'client_credentials']],
        ];
    }

    /** Creates a fixed identity that cannot be supplied by a client. */
    private function policy(): RequestPolicy
    {
        return new RequestPolicy(new ResourceIdentity('https://cms.example.test/mcp', 'https://cms.example.test/oauth'));
    }

    /**
     * Uses the base64url encoding required for a SHA-256 PKCE challenge.
     *
     * @return array<string, string>
     */
    private function authorizationParameters(): array
    {
        return [
            'resource' => 'https://cms.example.test/mcp',
            'code_challenge_method' => 'S256',
            'code_challenge' => str_repeat('a', 43),
        ];
    }
}
