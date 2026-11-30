<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Tests\Fixture\EphemeralKeys;
use Clesson\MCP\Tests\Fixture\ScopeTools;
use Page;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Control\HTTPResponse;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Exercises native routes, login redirects, form CSRF, code exchange and bearer transport together.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class HttpAuthorizationTest extends FunctionalTest
{
    protected $usesDatabase = true;
    protected $usesTransactions = false;
    protected $autoFollowRedirection = false;
    protected static $extra_dataobjects = [Page::class, OAuthCredential::class, RuntimeState::class, AuditEvent::class];
    private EphemeralKeys $keys;
    private mixed $previousPeer;

    /** Uses loopback development URLs and a private native test database. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new EphemeralKeys();
        $this->keys->create();
        $this->previousPeer = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        Config::modify()->set(ServerConfiguration::class, 'enabled', true);
        Config::modify()->set(ServerConfiguration::class, 'resource', 'http://localhost/mcp');
        Config::modify()->set(ServerConfiguration::class, 'issuer', 'http://localhost/mcp-oauth');
        Config::modify()->set(ServerConfiguration::class, 'allowed_origins', ['http://localhost']);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['inspector' => [
            'enabled' => true, 'name' => 'Inspector', 'redirect_uris' => ['http://localhost:6274/oauth/callback'],
            'scopes' => [Access::READ],
        ]]);
    }

    /** Restores key and network fixture state after every HTTP scenario. */
    protected function tearDown(): void
    {
        $this->keys->restore();
        if ($this->previousPeer === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->previousPeer;
        }
        parent::tearDown();
    }

    /** The browser is sent through Silverstripe's native login, not a token/password substitute. */
    public function testAnonymousAuthorizationUsesNativeLogin(): void
    {
        $response = $this->get($this->authorizationUrl());
        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('Security/login', $response->getHeader('Location'));
        self::assertStringContainsString('BackURL=', $response->getHeader('Location'));
    }

    /** Native clients may vary only their numeric loopback port under RFC 8252. */
    public function testNativeLoopbackPortVariationRetainsResourceBinding(): void
    {
        $this->registerLoopbackClient();
        $tokens = $this->consent(redirect: 'http://127.0.0.1:55983/');
        $response = $this->mcpCall($tokens, 'cms_capabilities');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertArrayHasKey('result', json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Port flexibility never authorizes other schemes, hosts, paths, queries or user information. */
    public function testNativeLoopbackRejectsEveryNonPortVariation(): void
    {
        $this->registerLoopbackClient();
        foreach (
            [
            'https://127.0.0.1:55983/', 'http://127.0.0.2:55983/', 'http://localhost:55983/',
            'http://[::1]:55983/', 'http://127.0.0.1:55983/other', 'http://127.0.0.1:55983/?other=1',
            'http://127.0.0.1:55983/#other', 'http://user@127.0.0.1:55983/', 'http://127.0.0.1:55983',
            ] as $redirect
        ) {
            $response = $this->get($this->authorizationUrl(redirect: $redirect));
            self::assertSame(401, $response->getStatusCode(), $redirect);
            self::assertNull($response->getHeader('Location'), $redirect);
        }
        self::assertSame(0, OAuthCredential::get()->count());
    }

    /** Registration allows native ports, but an issued code stays bound to its actual requested URI. */
    public function testNativeLoopbackCodeRejectsChangedTokenRedirect(): void
    {
        $this->registerLoopbackClient();
        $code = $this->authorizationCode([Access::READ], 'http://127.0.0.1:55983/');
        $response = $this->post('/mcp-oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => 'inspector',
            'resource' => 'http://localhost/mcp', 'redirect_uri' => 'http://127.0.0.1:55984/',
            'code' => $code, 'code_verifier' => str_repeat('v', 43),
        ], ['Content-Type' => 'application/x-www-form-urlencoded']);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            'invalid_request',
            json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']
        );
        self::assertSame(0, OAuthCredential::get()->filter('Kind', 'access')->count());
    }

    /** Uses one explicit numeric loopback callback, not a redirect wildcard. */
    private function registerLoopbackClient(): void
    {
        $clients = ServerConfiguration::config()->get('clients');
        $clients['inspector']['redirect_uris'] = ['http://127.0.0.1:33418/'];
        Config::modify()->set(ServerConfiguration::class, 'clients', $clients);
    }

    /** Native consent creates a resource-bound token usable by the real MCP controller. */
    public function testConsentExchangeAndBearerTransport(): void
    {
        $tokens = $this->consent();
        $response = $this->post('/mcp', [], [
            'Authorization' => 'Bearer ' . $tokens['access_token'], 'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], body: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $reply = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('cms_record_get', array_column($reply['result']['tools'], 'name'));
    }

    /** A read-only grant receives the precise OAuth challenge before any core write dispatch. */
    public function testCoreWriteScopesRequireAuditedHttpStepUp(): void
    {
        $tokens = $this->consent();
        foreach (['cms_record_create' => Access::CREATE, 'cms_record_update' => Access::UPDATE] as $tool => $scope) {
            $response = $this->mcpCall($tokens, $tool);
            self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
            $challenge = $response->getHeader('WWW-Authenticate');
            self::assertStringContainsString('error="insufficient_scope"', $challenge);
            self::assertStringContainsString('scope="' . Access::READ . ' ' . $scope . '"', $challenge);
            self::assertStringContainsString('resource_metadata=', $challenge);
        }
        $events = AuditEvent::get()->filter('Metadata:PartialMatch', 'mcp_authorization');
        self::assertSame(2, $events->count());
        $metadata = json_decode($events->first()->Metadata, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('denied', $metadata['outcome']);
        self::assertSame('inspector', $metadata['client']);
        self::assertGreaterThan(0, $metadata['member']);
        self::assertSame(0, Page::get()->count());
    }

    /** Provider-declared requirements participate in transport step-up, not only tool errors. */
    public function testProviderScopeStepUpUsesFreshConsent(): void
    {
        Config::modify()->set(ServerConfiguration::class, 'providers', [ScopeTools::class]);
        ScopeTools::$calls = 0;
        $tokens = $this->consent();
        $arguments = ['arguments' => (object) []];
        $denied = $this->mcpCall($tokens, 'ext_scope_write', $arguments);
        self::assertSame(403, $denied->getStatusCode());
        self::assertStringContainsString('scope="cms:read cms:create"', $denied->getHeader('WWW-Authenticate'));
        self::assertSame(0, ScopeTools::$calls);
        $expanded = $this->consent([Access::READ, Access::CREATE]);
        $response = $this->mcpCall($expanded, 'ext_scope_write', $arguments);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $reply = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($reply['result']['structuredContent']['executed']);
        self::assertSame(1, ScopeTools::$calls);
        $stillDenied = $this->mcpCall($tokens, 'ext_scope_write', $arguments);
        self::assertSame(403, $stillDenied->getStatusCode());
        self::assertSame(1, ScopeTools::$calls);
    }

    /** A scope-denial audit outage is a sanitized infrastructure error, not a misleading auth prompt. */
    public function testScopeAuditFailureReturnsServiceUnavailable(): void
    {
        $tokens = $this->consent();
        $table = DataObject::getSchema()->tableName(AuditEvent::class);
        DB::query('CREATE TRIGGER "MCPTest_RejectScopeAudit" BEFORE INSERT ON "' . $table
            . '" FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'private scope diagnostics\'');
        try {
            $response = $this->mcpCall($tokens, 'cms_record_create');
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('10', $response->getHeader('Retry-After'));
            self::assertNull($response->getHeader('WWW-Authenticate'));
            self::assertStringNotContainsString('private scope diagnostics', (string) $response->getBody());
            self::assertSame(0, Page::get()->count());
        } finally {
            DB::query('DROP TRIGGER "MCPTest_RejectScopeAudit"');
        }
    }

    /** The native controller receives real SDK-shaped calls and an actual issued bearer token. */
    private function mcpCall(array $tokens, string $tool, array $arguments = []): HTTPResponse
    {
        return $this->post('/mcp', [], [
            'Authorization' => 'Bearer ' . $tokens['access_token'], 'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], body: json_encode(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments === [] ? (object) [] : $arguments]],
            JSON_THROW_ON_ERROR
        ));
    }

    /** Denial redirects with state/issuer and persists its audit without issuing credentials. */
    public function testDeniedConsentIsAudited(): void
    {
        $this->logInAs($this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]));
        self::assertSame(200, $this->get($this->authorizationUrl())->getStatusCode());
        $response = $this->submitForm('Form_ConsentForm', 'action_deny');
        self::assertSame(302, $response->getStatusCode(), $response->getBody());
        parse_str(parse_url($response->getHeader('Location'), PHP_URL_QUERY), $parameters);
        self::assertSame('access_denied', $parameters['error']);
        self::assertSame('http://localhost/mcp-oauth', $parameters['iss']);
        self::assertSame('http-contract', $parameters['state']);
        self::assertSame(0, OAuthCredential::get()->count());
        self::assertSame(1, AuditEvent::get()->count());
    }

    /** Omitting native CSRF protection never issues a code. */
    public function testConsentWithoutCsrfIsRejected(): void
    {
        $this->logInAs($this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]));
        $this->get($this->authorizationUrl());
        $response = $this->post('/mcp-oauth/ConsentForm', ['action_approve' => true]);
        self::assertStringNotContainsString('code=', $response->getHeader('Location') ?? '');
        self::assertStringNotContainsString('localhost:6274', $response->getHeader('Location') ?? '');
        self::assertSame(0, OAuthCredential::get()->count());
        $event = json_decode(AuditEvent::get()->first()->Metadata, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('oauth_consent_csrf', $event['operation']);
        self::assertSame('denied', $event['outcome']);
    }

    /** Missing revocation CSRF protection is audited without revoking a valid grant. */
    public function testGrantRevocationWithoutCsrfIsAudited(): void
    {
        $this->consent();
        $grant = OAuthCredential::get()->filter('Kind', 'refresh')->first();
        $response = $this->post('/mcp-grants/RevokeForm', ['action_revokeOwn' => true, 'Family' => $grant->Family]);
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse((bool) OAuthCredential::get()->byID($grant->ID)->Revoked);
        $events = AuditEvent::get()->filter('Metadata:PartialMatch', 'oauth_member_revocation_csrf');
        self::assertSame(1, $events->count());
        $metadata = json_decode($events->first()->Metadata, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('denied', $metadata['outcome']);
        self::assertArrayNotHasKey('Family', $metadata);
    }

    /** Mandatory denial-audit failures are explicit service errors, never native form fallbacks. */
    public function testCsrfAuditFailureReturnsServiceUnavailable(): void
    {
        $this->consent();
        $grant = OAuthCredential::get()->filter('Kind', 'refresh')->first();
        $table = DataObject::getSchema()->tableName(AuditEvent::class);
        DB::query('CREATE TRIGGER "MCPTest_RejectCsrfAudit" BEFORE INSERT ON "' . $table
            . '" FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'private fixture diagnostics\'');
        try {
            $response = $this->post('/mcp-grants/RevokeForm', ['action_revokeOwn' => true, 'Family' => $grant->Family]);
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('10', $response->getHeader('Retry-After'));
            self::assertStringNotContainsString('private fixture diagnostics', $response->getBody());
            self::assertFalse((bool) OAuthCredential::get()->byID($grant->ID)->Revoked);
        } finally {
            DB::query('DROP TRIGGER "MCPTest_RejectCsrfAudit"');
        }
    }

    /** Sessions alone do not authenticate the MCP content endpoint. */
    public function testCmsSessionCannotReplaceBearerToken(): void
    {
        $this->logInAs($this->createMemberWithPermission(['ADMIN']));
        $response = $this->post(
            '/mcp',
            [],
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
        );
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata=', $response->getHeader('WWW-Authenticate'));
    }

    /** The actual Member-owned management form revokes the complete authorized family. */
    public function testMemberCanRevokeOwnAccess(): void
    {
        $tokens = $this->consent();
        $grant = OAuthCredential::get()->filter('Kind', 'refresh')->first();
        $response = $this->get('/mcp-grants');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $response = $this->submitForm('Form_RevokeForm', 'action_revokeOwn', ['Family' => $grant->Family]);
        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $response = $this->post(
            '/mcp',
            [],
            ['Authorization' => 'Bearer ' . $tokens['access_token'],
            'Content-Type' => 'application/json', 'Accept' => 'application/json'],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
        );
        self::assertSame(401, $response->getStatusCode());
    }

    /** Older active grants remain visible and revocable beyond the bounded first page. */
    public function testOlderGrantPageCanRevokeOriginalToken(): void
    {
        $tokens = $this->consent();
        $original = OAuthCredential::get()->filter('Kind', 'refresh')->first();
        $this->addNewerGrants($original, 100);
        $first = new Crawler($this->get('/mcp-grants')->getBody());
        self::assertCount(100, $first->filterXPath('//select[@name="Family"]/option[@value!=""]'));
        self::assertCount(0, $first->filterXPath('//option[@value="' . $original->Family . '"]'));
        $olderUrl = $first->filterXPath('//a[contains(@href, "before=")]')->attr('href');
        $older = new Crawler($this->get($olderUrl)->getBody());
        self::assertCount(1, $older->filterXPath('//option[@value="' . $original->Family . '"]'));
        self::assertStringContainsString('before=', $older->filterXPath('//form')->attr('action'));
        $response = $this->submitForm('Form_RevokeForm', 'action_revokeOwn', ['Family' => $original->Family]);
        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        self::assertTrue((bool) OAuthCredential::get()->byID($original->ID)->Revoked);
        $response = $this->post(
            '/mcp',
            [],
            ['Authorization' => 'Bearer ' . $tokens['access_token'],
            'Content-Type' => 'application/json', 'Accept' => 'application/json'],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
        );
        self::assertSame(401, $response->getStatusCode());
    }

    /** Invalid keyset cursors return controlled HTTP errors without changing grant state. */
    public function testGrantPageRejectsInvalidCursor(): void
    {
        $this->consent();
        $revoked = OAuthCredential::get()->filter('Revoked', true)->count();
        foreach (['0', '-1', 'abc', '9223372036854775808', '1&before[]=2'] as $cursor) {
            self::assertSame(400, $this->get('/mcp-grants?before=' . $cursor)->getStatusCode());
        }
        self::assertSame($revoked, OAuthCredential::get()->filter('Revoked', true)->count());
    }

    /** Native fixture issuance adds metadata only; no bearer credentials are copied into storage. */
    private function addNewerGrants(OAuthCredential $original, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $grant = clone $original;
            $grant->ID = 0;
            $grant->Digest = hash('sha256', 'pagination-fixture-' . $index);
            $grant->Family = hash('sha256', 'pagination-family-' . $index);
            $grant->write();
        }
    }

    /** A different CMS Member cannot revoke a family they did not authorize. */
    public function testForeignGrantCannotBeRevoked(): void
    {
        $this->consent();
        $grant = OAuthCredential::get()->filter('Kind', 'refresh')->first();
        $other = $this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ, 'MCP_OTHER_TEST']);
        self::assertNotSame($grant->MemberID, $other->ID);
        $this->logInAs($other);
        $response = $this->get('/mcp-grants');
        $csrf = (new Crawler($response->getBody()))->filterXPath('//input[@name="SecurityID"]')->attr('value');
        $this->post(
            '/mcp-grants/RevokeForm',
            ['action_revokeOwn' => true, 'Family' => $grant->Family, 'SecurityID' => $csrf]
        );
        self::assertFalse((bool) OAuthCredential::get()->byID($grant->ID)->Revoked);
    }

    /** Foreign Hosts are rejected before an otherwise valid token reaches the MCP tool registry. */
    public function testForeignHostIsRejected(): void
    {
        $tokens = $this->consent();
        $response = $this->post('/mcp', [], ['Host' => 'attacker.example.test',
            'Authorization' => 'Bearer ' . $tokens['access_token'], 'Content-Type' => 'application/json',
            'Accept' => 'application/json'], body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(403, $response->getStatusCode());
    }

    /** Native form entry points remain closed after administrators disable the server. */
    public function testDisabledFormRouteReturnsNotFound(): void
    {
        Config::modify()->set(ServerConfiguration::class, 'enabled', false);
        self::assertSame(404, $this->get('/mcp-oauth/ConsentForm')->getStatusCode());
    }

    /** Direct form routes return controlled errors rather than uncaught native exceptions. */
    public function testDirectFormsFailClosed(): void
    {
        self::assertSame(400, $this->get('/mcp-oauth/ConsentForm')->getStatusCode());
        self::assertSame(403, $this->get('/mcp-grants/RevokeForm')->getStatusCode());
    }

    /** A validated client receives issuer identification on authorization validation errors too. */
    public function testAuthorizationErrorRedirectIncludesIssuer(): void
    {
        $response = $this->get($this->authorizationUrl() . '&scope=unsupported');
        self::assertSame(302, $response->getStatusCode(), $response->getBody());
        parse_str(parse_url($response->getHeader('Location'), PHP_URL_QUERY), $parameters);
        self::assertSame('invalid_scope', $parameters['error']);
        self::assertSame('http://localhost/mcp-oauth', $parameters['iss']);
    }

    /** Pages containing native consent nonces cannot be cached or framed. */
    public function testConsentResponsePreventsCachingAndFraming(): void
    {
        $this->logInAs($this->createMemberWithPermission(['CMS_ACCESS', Access::PERMISSION_READ]));
        $response = $this->get($this->authorizationUrl());
        self::assertSame('no-store', $response->getHeader('Cache-Control'));
        self::assertSame('DENY', $response->getHeader('X-Frame-Options'));
        self::assertStringContainsString("frame-ancestors 'none'", $response->getHeader('Content-Security-Policy'));
    }

    /** A valid bearer cannot bypass the configured resource authority by changing only its port. */
    public function testForeignPortIsRejected(): void
    {
        $tokens = $this->consent();
        $response = $this->post('/mcp', [], [
            'Host' => 'localhost:9999', 'Authorization' => 'Bearer ' . $tokens['access_token'],
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ], body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(403, $response->getStatusCode());
    }

    /** Rejected Host requests still consume the shared preauthentication budget. */
    public function testRejectedRequestsReceiveExactHttpBackpressure(): void
    {
        Config::modify()->set(ServerConfiguration::class, 'ip_requests_per_minute', 1);
        $response = $this->post('/mcp', [], [
            'Host' => 'attacker.example.test', 'Content-Type' => 'application/json',
        ], body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(403, $response->getStatusCode());
        $response = $this->get('/.well-known/oauth-protected-resource/mcp');
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('60', $response->getHeader('Retry-After'));
    }

    /** Issuer discovery is checked against its own configured origin, not another resource's origin. */
    public function testIssuerMetadataUsesIssuerAuthority(): void
    {
        Config::modify()->set(ServerConfiguration::class, 'resource', 'https://resource.example.test/mcp');
        $response = $this->get('/.well-known/oauth-authorization-server/mcp-oauth');
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(
            'http://localhost/mcp-oauth',
            json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR)['issuer']
        );
    }

    /** Native form submission includes the actual session-bound SecurityID. */
    private function consent(
        array $scopes = [Access::READ],
        string $redirect = 'http://localhost:6274/oauth/callback'
    ): array {
        $code = $this->authorizationCode($scopes, $redirect);
        $response = $this->post(
            '/mcp-oauth/token',
            ['grant_type' => 'authorization_code', 'client_id' => 'inspector',
            'resource' => 'http://localhost/mcp', 'redirect_uri' => $redirect,
            'code' => $code, 'code_verifier' => str_repeat('v', 43)],
            ['Content-Type' => 'application/x-www-form-urlencoded']
        );
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Issues a code through real native consent before any token exchange assertions. */
    private function authorizationCode(array $scopes, string $redirect): string
    {
        $clients = ServerConfiguration::config()->get('clients');
        $clients['inspector']['scopes'] = $scopes;
        Config::modify()->set(ServerConfiguration::class, 'clients', $clients);
        $permissions = ['CMS_ACCESS'];
        foreach ($scopes as $scope) {
            $permissions[] = Access::permissions()[$scope];
        }
        $this->logInAs($this->createMemberWithPermission($permissions));
        self::assertSame(200, $this->get($this->authorizationUrl($scopes, $redirect))->getStatusCode());
        $response = $this->submitForm('Form_ConsentForm', 'action_approve');
        self::assertSame(302, $response->getStatusCode(), $response->getBody());
        parse_str(parse_url($response->getHeader('Location'), PHP_URL_QUERY), $parameters);
        self::assertSame('http://localhost/mcp-oauth', $parameters['iss']);
        return $parameters['code'];
    }

    /** Uses the exact client redirect, resource binding and S256 challenge expected by Inspector. */
    private function authorizationUrl(
        array $scopes = [Access::READ],
        string $redirect = 'http://localhost:6274/oauth/callback'
    ): string {
        return '/mcp-oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => 'inspector', 'scope' => implode(' ', $scopes),
            'resource' => 'http://localhost/mcp', 'redirect_uri' => $redirect,
            'state' => 'http-contract', 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
        ]);
    }
}
