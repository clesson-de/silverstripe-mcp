<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\OAuth\TokenValidator;
use Clesson\MCP\OAuth\TokenRevocation;
use Clesson\MCP\OAuth\User;
use Clesson\MCP\Service\DatabaseLock;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Tests\Fixture\EphemeralKeys;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use Page;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;

/**
 * Exercises real code/PKCE exchange, rotation, revocation and current Member rights.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class OAuthFlowTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected static $extra_dataobjects = [Page::class, OAuthCredential::class, RuntimeState::class, AuditEvent::class];
    private EphemeralKeys $keys;

    /** Generates test-only key files and configures one exact registered public client. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new EphemeralKeys();
        $this->keys->create();
        Config::modify()->set(ServerConfiguration::class, 'resource', 'https://cms.example.test/mcp');
        Config::modify()->set(ServerConfiguration::class, 'issuer', 'https://cms.example.test/mcp-oauth');
        Config::modify()->set(ServerConfiguration::class, 'clients', ['inspector' => [
            'enabled' => true, 'name' => 'Contract Inspector',
            'redirect_uris' => ['http://localhost:6274/oauth/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
    }

    /** Removes only test-generated key files and restores the previous environment. */
    protected function tearDown(): void
    {
        $this->keys->restore();
        parent::tearDown();
    }

    /** A valid native Member grant produces a usable resource-bound token. */
    public function testCodeExchangeAndReplayProtection(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $code = $this->code($member->ID);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => str_repeat('v', 43)]);
        self::assertTrue((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
        $this->expectException(OAuthServerException::class);
        $this->exchange(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => str_repeat('v', 43)]);
    }

    /** A consumed refresh revokes the replacement family, including valid access JWTs. */
    public function testRefreshReplayRevokesDescendants(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $first = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        $second = $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']]);
        self::assertFalse((new TokenValidator())->validate($first['access_token'])->isAllowed());
        self::assertTrue((new TokenValidator())->validate($second['access_token'])->isAllowed());
        try {
            $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']]);
            self::fail('A consumed refresh token must not be accepted.');
        } catch (OAuthServerException $exception) {
            self::assertSame('invalid_grant', $exception->getErrorType());
        }
        self::assertFalse((new TokenValidator())->validate($second['access_token'])->isAllowed());
    }

    /** Refresh-token revocation invalidates the associated current access grant. */
    public function testStandardRevocationInvalidatesFamily(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        (new TokenRevocation())->revoke((new ServerRequest('POST', 'https://cms.example.test/mcp-oauth/revoke'))
            ->withParsedBody(['client_id' => 'inspector', 'token' => $tokens['refresh_token']]));
        self::assertFalse((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
    }

    /** Password changes invalidate outstanding access and refresh consent immediately. */
    public function testPasswordChangeInvalidatesOutstandingConsent(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        $member->changePassword('A-test-only-replacement-password-42!');
        self::assertFalse((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
        $this->expectException(OAuthServerException::class);
        $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
    }

    /** Unknown credentials are idempotent RFC 7009 successes, but remain audited. */
    public function testUnknownRevocationDoesNotDiscloseTokenExistence(): void
    {
        (new TokenRevocation())->revoke((new ServerRequest('POST', 'https://cms.example.test/mcp-oauth/revoke'))
            ->withParsedBody(['client_id' => 'inspector', 'token' => 'not-a-real-token']));
        self::assertSame(1, AuditEvent::get()->count());
    }

    /** A wrong PKCE verifier cannot issue an access token. */
    public function testWrongVerifierCannotExchangeCode(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $this->expectException(OAuthServerException::class);
        $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('w', 43)]);
    }

    /** Disabling a client invalidates existing access without waiting for JWT expiry. */
    public function testClientDisableInvalidatesAccess(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        Config::modify()->set(ServerConfiguration::class, 'clients', []);
        self::assertFalse((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
    }

    /** Signing-key replacement alone does not silently revoke still-valid refresh grant families. */
    public function testSigningRotationPreservesRefreshUnlessExplicitlyRevoked(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        $encryption = Environment::getEnv('MCP_ENCRYPTION_KEY');
        $rotated = new EphemeralKeys();
        try {
            $rotated->create();
            Environment::setEnv('MCP_SIGNING_KEY_ID', 'rotated-contract-key');
            Environment::setEnv('MCP_ENCRYPTION_KEY', $encryption);
            self::assertFalse((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
            $replacement = $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
            self::assertTrue((new TokenValidator())->validate($replacement['access_token'])->isAllowed());
        } finally {
            $rotated->restore();
        }
    }

    /** Rotating signing and refresh-encryption keys together requires fresh user consent. */
    public function testCombinedKeyRotationRejectsOldAccessAndRefresh(): void
    {
        $member = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]);
        $tokens = $this->exchange(['grant_type' => 'authorization_code', 'code' => $this->code($member->ID),
            'code_verifier' => str_repeat('v', 43)]);
        $rotated = new EphemeralKeys();
        try {
            $rotated->create();
            Environment::setEnv('MCP_SIGNING_KEY_ID', 'rotated-contract-key');
            self::assertFalse((new TokenValidator())->validate($tokens['access_token'])->isAllowed());
            $this->expectException(OAuthServerException::class);
            $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
        } finally {
            $rotated->restore();
        }
    }

    /** Issues a code through League after an explicitly authenticated user consent. */
    private function code(int $memberId): string
    {
        $server = new OAuthServer();
        $request = (new ServerRequest('GET', 'https://cms.example.test/mcp-oauth/authorize'))->withQueryParams([
            'client_id' => 'inspector', 'response_type' => 'code', 'redirect_uri' => 'http://localhost:6274/oauth/callback',
            'scope' => Access::READ, 'resource' => 'https://cms.example.test/mcp',
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
        ]);
        $server->policy()->authorization($request);
        $league = $server->build($server->repositories());
        $authorization = $league->validateAuthorizationRequest($request);
        $authorization->setUser(new User($memberId));
        $authorization->setAuthorizationApproved(true);
        $response = $league->completeAuthorizationRequest($authorization, new Response());
        parse_str(parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $parameters);
        return $parameters['code'];
    }

    /** Uses the same lock and replay-failure persistence as the controller. */
    private function exchange(array $parameters): array
    {
        return (new DatabaseLock())->synchronized('oauth', function () use ($parameters): array {
            $server = new OAuthServer();
            $repository = $server->repositories();
            $request = (new ServerRequest('POST', 'https://cms.example.test/mcp-oauth/token'))->withParsedBody(
                $parameters + ['client_id' => 'inspector', 'resource' => 'https://cms.example.test/mcp',
                    'redirect_uri' => 'http://localhost:6274/oauth/callback'],
            );
            $server->policy()->token($request);
            try {
                $response = $server->build($repository)->respondToAccessTokenRequest($request, new Response());
                return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            } finally {
                $repository->persistReplayRevocations();
            }
        });
    }

}
