<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Service\ToolServer;
use Clesson\MCP\Service\ToolRegistry;
use Clesson\MCP\Tests\Fixture\RevisionKey;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Page;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * Exercises actual SDK schemas, transport dispatch and authenticated handler injection.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class ToolTransportTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected $usesTransactions = false;
    protected static $extra_dataobjects = [Page::class, OAuthCredential::class, RuntimeState::class, AuditEvent::class];
    private string $lastReply;
    private RevisionKey $revisionKey;

    /** Exposes one fixture page type and a registered client, never the shared application. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->revisionKey = new RevisionKey();
        $this->revisionKey->create();
        Config::modify()->set(ServerConfiguration::class, 'types', ['page' => ['class' => Page::class, 'reviewed_writes' => true,
            'fields' => ['Title' => ['type' => 'string', 'readable' => true, 'writable' => true]]]]);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['transport-test' => [
            'enabled' => true, 'name' => 'Transport Test', 'redirect_uris' => ['https://client.example.test/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
    }

    /** Restores the revision secret between native scenarios. */
    protected function tearDown(): void
    {
        $this->revisionKey->restore();
        parent::tearDown();
    }

    /** Array-valued PHP parameters must advertise JSON objects, not wire arrays. */
    public function testDiscoveryUsesStrictObjectSchemas(): void
    {
        $reply = $this->dispatch('tools/list', []);
        $tools = array_column($reply['result']['tools'], null, 'name');
        self::assertFalse($tools['cms_record_create']['inputSchema']['additionalProperties']);
        self::assertSame('object', $tools['cms_record_create']['inputSchema']['properties']['values']['type']);
        self::assertArrayNotHasKey('context', $tools['cms_record_create']['inputSchema']['properties']);
        $wire = json_decode($this->lastReply, flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($wire->result->tools[0]->inputSchema->properties);
    }

    /** A real tool call sees the token Member, writes Draft and returns persisted JSON content. */
    public function testCreationDispatchReceivesAuthenticatedContext(): void
    {
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Transport Draft'], 'idempotencyKey' => str_repeat('t', 16),
        ]]);
        self::assertArrayNotHasKey('error', $reply, json_encode($reply));
        self::assertFalse($reply['result']['isError'] ?? false, json_encode($reply));
        self::assertSame(1, Page::get()->filter('Title', 'Transport Draft')->count());
    }

    /** Empty readable value maps do not become JSON arrays in structured tool content. */
    public function testEmptyContentMapKeepsObjectShape(): void
    {
        $types = ServerConfiguration::config()->get('types');
        $types['page']['fields']['Title']['readable'] = false;
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Wire shape'], 'idempotencyKey' => str_repeat('w', 16),
        ]]);
        $wire = json_decode($this->lastReply, flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($wire->result->structuredContent->values);
    }

    /** Capabilities advertise no locale choices in a genuine single-language installation. */
    public function testCapabilitiesDiscoverSingleLanguageMode(): void
    {
        $reply = $this->dispatch('tools/call', ['name' => 'cms_capabilities', 'arguments' => (object) []]);
        self::assertArrayNotHasKey('error', $reply, json_encode($reply));
        self::assertSame([], $reply['result']['structuredContent']['locales']);
    }

    /** Native Boolean database integers cannot silently change the declared JSON scalar type. */
    public function testBooleanOutputRemainsBoolean(): void
    {
        $types = ServerConfiguration::config()->get('types');
        $types['page']['fields']['ShowInMenus'] = ['type' => 'boolean', 'readable' => true, 'writable' => true];
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Boolean wire', 'ShowInMenus' => false],
            'idempotencyKey' => str_repeat('z', 16),
        ]]);
        self::assertArrayNotHasKey('error', $reply, json_encode($reply));
        self::assertSame(false, $reply['result']['structuredContent']['values']['ShowInMenus']);
    }

    /** The exact SDK-encoded byte threshold includes escaping and both result representations. */
    public function testEncodedResultBudgetEnforcesExactWireThreshold(): void
    {
        $this->exposeContent();
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Budget', 'Content' => str_repeat('ä/"', 256)],
            'idempotencyKey' => str_repeat('q', 16),
        ]]);
        $record = $reply['result']['structuredContent'];
        $bytes = strlen(json_encode(json_decode($this->lastReply, flags: JSON_THROW_ON_ERROR)->result, JSON_THROW_ON_ERROR));
        self::assertGreaterThan(1024, $bytes);
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, $bytes);
        $read = $this->dispatch('tools/call', ['name' => 'cms_record_get',
            'arguments' => ['type' => 'page', 'id' => $record['id']]]);
        self::assertFalse($read['result']['isError']);
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, $bytes - 1);
        $denied = $this->dispatch('tools/call', ['name' => 'cms_record_get',
            'arguments' => ['type' => 'page', 'id' => $record['id']]]);
        self::assertTrue($denied['result']['isError']);
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, $bytes);
        $updated = $this->dispatch('tools/call', ['name' => 'cms_record_update', 'arguments' => [
            'type' => 'page', 'id' => $record['id'], 'expectedRevision' => $read['result']['structuredContent']['revision'],
            'values' => ['Content' => $record['values']['Content'] . 'x'],
        ]]);
        self::assertTrue($updated['result']['isError']);
        self::assertSame($record['values']['Content'], Page::get()->byID($record['id'])->Content);
    }

    /** Oversized creation responses roll back content, success auditing and idempotency state. */
    public function testOversizedCreationResultRollsBack(): void
    {
        $this->exposeContent();
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, 1024);
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Oversized creation', 'Content' => str_repeat('x', 1024)],
            'idempotencyKey' => str_repeat('b', 16),
        ]]);
        self::assertTrue($reply['result']['isError']);
        self::assertSame(0, Page::get()->filter('Title', 'Oversized creation')->count());
        self::assertSame(0, RuntimeState::get()->filter('Payload:PartialMatch', '"digest":')->count());
        self::assertSame(0, AuditEvent::get()->filter('Metadata:PartialMatch', 'completed')->count());
    }

    /** Listing enforces the aggregate result size, not just a per-record proxy threshold. */
    public function testListResultUsesAggregateBudget(): void
    {
        $this->exposeContent();
        for ($index = 0; $index < 2; $index++) {
            Page::create(['Title' => 'List budget ' . $index, 'Content' => str_repeat('x', 1200)])->write();
        }
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, 4096);
        $reply = $this->dispatch('tools/call', ['name' => 'cms_records_list',
            'arguments' => ['type' => 'page', 'limit' => 2]]);
        self::assertTrue($reply['result']['isError']);
        self::assertSame(2, Page::get()->filter('Title:StartsWith', 'List budget ')->count());
        self::assertSame(0, AuditEvent::get()->filter('Metadata:PartialMatch', 'completed')->count());
    }

    /** Provider mutations cannot commit native content before their result budget is checked. */
    public function testProviderResultBudgetRollsBackMutation(): void
    {
        Config::modify()->set(ServerConfiguration::class, Limit::RESULT_BYTES, 1024);
        $builder = Server::builder()->setServerInfo('Budget fixture', '0.1.0');
        (new ToolRegistry($builder))->add('ext_budget_create', Access::CREATE, static function (): array {
            Page::create(['Title' => 'Oversized provider'])->write();
            return ['payload' => str_repeat('x', 2048)];
        }, ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false]);
        $reply = $this->dispatch('tools/call', ['name' => 'ext_budget_create',
            'arguments' => ['arguments' => (object) []]], server: $builder->build());
        self::assertTrue($reply['result']['isError']);
        self::assertSame(0, Page::get()->filter('Title', 'Oversized provider')->count());
        self::assertSame(0, AuditEvent::get()->filter('Metadata:PartialMatch', 'completed')->count());
    }

    /** Registers native HTMLText for output-size tests without bypassing ordinary field policy. */
    private function exposeContent(): void
    {
        $types = ServerConfiguration::config()->get('types');
        $types['page']['fields']['Content'] = ['type' => 'string', 'readable' => true, 'writable' => true];
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
    }

    /** Unknown arguments cannot inject identity or framework-specific context. */
    public function testUnknownTransportArgumentIsRejected(): void
    {
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Injection'], 'idempotencyKey' => str_repeat('u', 16), 'member' => 1,
        ]]);
        self::assertTrue(isset($reply['error']) || ($reply['result']['isError'] ?? false));
        self::assertSame(0, Page::get()->filter('Title', 'Injection')->count());
    }

    /** A cryptographically validated but read-only token cannot use the create handler. */
    public function testReadOnlyTransportTokenIsDenied(): void
    {
        $reply = $this->dispatch('tools/call', ['name' => 'cms_record_create', 'arguments' => [
            'type' => 'page', 'values' => ['Title' => 'Scope Denial'], 'idempotencyKey' => str_repeat('v', 16),
        ]], [Access::READ]);
        self::assertTrue(isset($reply['error']) || ($reply['result']['isError'] ?? false));
        self::assertSame(0, Page::get()->filter('Title', 'Scope Denial')->count());
        self::assertGreaterThan(0, AuditEvent::get()->count());
    }

    /** Transport receives precisely the SDK attribute produced by AuthorizationMiddleware. */
    private function dispatch(
        string $method,
        array $params,
        array $scopes = [Access::READ, Access::CREATE, Access::UPDATE],
        ?Server $server = null
    ): array {
        $member = $this->createMemberWithPermission(['ADMIN']);
        $token = new AccessToken($scopes, ['sub' => (string) $member->ID, 'client_id' => 'transport-test']);
        $request = (new ServerRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR)))
            ->withAttribute(AccessToken::class, $token);
        $response = ($server ?? (new ToolServer())->build())->run(new StreamableHttpTransport($request, middleware: []));
        $this->lastReply = (string) $response->getBody();
        return json_decode($this->lastReply, true, flags: JSON_THROW_ON_ERROR);
    }
}
