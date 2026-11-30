<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Content\RecordService;
use Clesson\MCP\Content\RequestContext;
use Clesson\MCP\Content\NativeModelAdapter;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Tests\Fixture\Note;
use Clesson\MCP\Tests\Fixture\RevisionKey;
use Clesson\MCP\Tests\Fixture\CompetingWriter;
use Mcp\Server\Authorization\AccessToken;
use Page;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Connect\DatabaseException;
use SilverStripe\Assets\File;
use RuntimeException;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

/**
 * Verifies exact MCP Draft write behaviour, policy denials and retry/conflict semantics.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class RecordServiceTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected $usesTransactions = false;
    protected static $extra_dataobjects = [Page::class, Note::class, OAuthCredential::class, RuntimeState::class, AuditEvent::class];
    private RevisionKey $revisionKey;

    /** Explicitly enables a reviewed fixture type and one registered client. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->revisionKey = new RevisionKey();
        $this->revisionKey->create();
        Config::modify()->set(ServerConfiguration::class, 'types', ['page' => [
            'class' => Page::class, 'reviewed_writes' => true, 'fields' => [
                'Title' => ['type' => 'string', 'maxLength' => 255, 'required' => true, 'readable' => true, 'writable' => true],
                'Content' => ['type' => 'string', 'html' => true, 'readable' => true, 'writable' => true],
            ],
        ]]);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['test-client' => [
            'enabled' => true, 'name' => 'Test Client', 'redirect_uris' => ['https://client.example.test/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
    }

    /** Restores the revision secret between native scenarios. */
    protected function tearDown(): void
    {
        $this->revisionKey->restore();
        parent::tearDown();
    }

    /** Creating and updating content never changes the published record. */
    public function testUpdateLeavesPublishedContentUnchanged(): void
    {
        $service = $this->service(['ADMIN']);
        $created = $service->create('page', ['Title' => 'Original'], str_repeat('a', 16));
        $page = Page::get()->byID($created['id']);
        $page->publishSingle();
        $current = $service->get('page', $page->ID);
        $updated = $service->update('page', $page->ID, ['Title' => 'Draft only'], $current['revision']);
        self::assertSame('draft', $updated['stage']);
        self::assertSame('Draft only', $updated['values']['Title']);
        self::assertSame('Original', Versioned::get_by_stage(Page::class, Versioned::LIVE)->byID($page->ID)->Title);
    }

    /** Identical creation retries return the original record rather than inserting again. */
    public function testCreationIsIdempotentAndPayloadBound(): void
    {
        $service = $this->service(['ADMIN']);
        $first = $service->create('page', ['Title' => 'Retry'], str_repeat('b', 16));
        $second = $service->create('page', ['Title' => 'Retry'], str_repeat('b', 16));
        self::assertSame($first, $second);
        self::assertSame(1, Page::get()->filter('Title', 'Retry')->count());
        $this->expectException(ContentException::class);
        $service->create('page', ['Title' => 'Different'], str_repeat('b', 16));
    }

    /** Stale revisions cannot overwrite a later edit. */
    public function testStaleRevisionIsRejected(): void
    {
        $service = $this->service(['ADMIN']);
        $first = $service->create('page', ['Title' => 'First'], str_repeat('c', 16));
        $service->update('page', $first['id'], ['Title' => 'Second'], $first['revision']);
        $this->expectException(ContentException::class);
        $service->update('page', $first['id'], ['Title' => 'Stale'], $first['revision']);
    }

    /** Administrative properties are rejected even if a caller knows their names. */
    public function testMassAssignmentIsRejected(): void
    {
        $service = $this->service(['ADMIN']);
        $this->expectException(ContentException::class);
        $service->create('page', ['Title' => 'Unsafe', 'ClassName' => 'Page'], str_repeat('d', 16));
    }

    /** Script payloads are removed before the native ORM write. */
    public function testRichHtmlIsSanitized(): void
    {
        $result = $this->service(['ADMIN'])->create('page', [
            'Title' => 'HTML', 'Content' => '<p>Safe</p><script>alert(1)</script><a href="javascript:alert(1)">bad</a>',
        ], str_repeat('e', 16));
        self::assertStringContainsString('<p>Safe</p>', $result['values']['Content']);
        self::assertStringNotContainsString('<script', $result['values']['Content']);
        self::assertStringNotContainsString('javascript:', $result['values']['Content']);
    }

    /** Current Member state is restored after both successful and denied operations. */
    public function testAmbientMemberIsRestored(): void
    {
        $previous = Security::getCurrentUser();
        $this->service(['ADMIN'])->create('page', ['Title' => 'Context'], str_repeat('f', 16));
        self::assertSame($previous, Security::getCurrentUser());
    }

    /** MCP read scopes do not silently allow mutations. */
    public function testReadTokenCannotCreate(): void
    {
        $service = $this->service(['ADMIN'], [Access::READ]);
        $this->expectException(ContentException::class);
        $service->create('page', ['Title' => 'Denied'], str_repeat('g', 16));
    }

    /** A model registration alone never implies permission to invoke its write hooks. */
    public function testUnreviewedModelRemainsReadOnly(): void
    {
        $types = ServerConfiguration::config()->get('types');
        $types['page']['reviewed_writes'] = false;
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $this->expectException(ContentException::class);
        $this->service(['ADMIN'])->create('page', ['Title' => 'Unreviewed'], str_repeat('r', 16));
    }

    /** Removing a field from readable policy cannot leak it from an old idempotency response. */
    public function testRetryReprojectsCurrentFieldPolicy(): void
    {
        $service = $this->service(['ADMIN']);
        $service->create('page', ['Title' => 'Retry projection'], str_repeat('s', 16));
        $types = ServerConfiguration::config()->get('types');
        $types['page']['fields']['Title']['readable'] = false;
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $retry = $service->create('page', ['Title' => 'Retry projection'], str_repeat('s', 16));
        self::assertArrayNotHasKey('Title', $retry['values']);
    }

    /** Explicit immediate-write opt-in is independent of the reviewed model contract. */
    public function testImmediateWriteRequiresAdditionalOptIn(): void
    {
        $this->notes(false);
        $service = $this->service(['ADMIN']);
        try {
            $service->create('note', ['Title' => 'Immediate'], str_repeat('n', 16));
            self::fail('Non-versioned content needs explicit immediate-write permission.');
        } catch (ContentException $exception) {
            self::assertSame(0, Note::get()->count());
        }
        $this->notes(true);
        $result = $service->create('note', ['Title' => 'Immediate'], str_repeat('n', 16));
        self::assertSame('immediate', $result['stage']);
    }

    /** Source content visibility cannot disclose a hidden destination's identifier. */
    public function testHiddenReferenceIsOmittedFromRead(): void
    {
        $this->notes(true);
        $target = Note::create(['Title' => 'Hidden target', 'Hidden' => true]);
        $target->write();
        $source = Note::create(['Title' => 'Visible source', 'RelatedID' => $target->ID]);
        $source->write();
        $result = $this->service(['ADMIN'])->get('note', $source->ID);
        self::assertArrayNotHasKey('RelatedID', $result['values']);
    }

    /** Registered references still require the target's native and adapter policies. */
    public function testHiddenReferenceCannotBeWritten(): void
    {
        $this->notes(true);
        $target = Note::create(['Title' => 'Hidden', 'Hidden' => true]);
        $target->write();
        $this->expectException(ContentException::class);
        $this->service(['ADMIN'])->create('note', ['Title' => 'Source', 'RelatedID' => $target->ID], str_repeat('h', 16));
    }

    /** Scalar identifiers remain readable and writable without a foreign-reference contract. */
    public function testScalarIdentifierIsNotTreatedAsReference(): void
    {
        $this->notes(true);
        $service = $this->service(['ADMIN']);
        $created = $service->create('note', ['Title' => 'Imported', 'ExternalID' => 'crm-001'], str_repeat('x', 16));
        self::assertSame('crm-001', $created['values']['ExternalID']);
        $read = $service->get('note', $created['id']);
        self::assertSame('crm-001', $read['values']['ExternalID']);
        $updated = $service->update('note', $created['id'], ['ExternalID' => 'crm-002'], $read['revision']);
        self::assertSame('crm-002', $updated['values']['ExternalID']);
        self::assertSame('crm-002', Note::get()->byID($created['id'])->ExternalID);
    }

    /** A native foreign key cannot become a writable scalar by omitting its reference alias. */
    public function testNativeReferenceStillRequiresExplicitTarget(): void
    {
        $this->notes(true);
        $types = ServerConfiguration::config()->get('types');
        unset($types['note']['fields']['RelatedID']['reference_type']);
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $target = Note::create(['Title' => 'Target']);
        $target->write();
        $source = Note::create(['Title' => 'Source', 'RelatedID' => $target->ID]);
        $source->write();
        $service = $this->service(['ADMIN']);
        self::assertArrayNotHasKey('RelatedID', $service->get('note', $source->ID)['values']);
        $this->expectException(ContentException::class);
        $service->create('note', ['Title' => 'No alias', 'RelatedID' => $target->ID], str_repeat('y', 16));
    }

    /** An explicit reference contract cannot assign arbitrary IDs to a non-relational scalar. */
    public function testScalarCannotClaimNativeReferenceContract(): void
    {
        $this->notes(true);
        $types = ServerConfiguration::config()->get('types');
        $types['note']['fields']['ExternalID'] = [
            'type' => 'integer', 'readable' => true, 'writable' => true, 'reference_type' => 'note',
        ];
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $target = Note::create(['Title' => 'Target']);
        $target->write();
        $this->expectException(ContentException::class);
        $this->expectExceptionMessage('reference type does not match');
        $this->service(['ADMIN'])->create('note', ['Title' => 'Unsafe', 'ExternalID' => $target->ID], str_repeat('z', 16));
    }

    /** An exposed but incompatible target table must never authorize another relation's ID. */
    public function testReferenceMustMatchNativeRelation(): void
    {
        $this->notes(true);
        $types = ServerConfiguration::config()->get('types');
        $types['page'] = ['class' => Page::class, 'fields' => ['Title' => ['type' => 'string', 'readable' => true]]];
        $types['note']['fields']['RelatedID']['reference_type'] = 'page';
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $page = Page::create(['Title' => 'Visible but incompatible']);
        $page->write();
        $this->expectException(ContentException::class);
        $this->expectExceptionMessage('reference type does not match');
        $this->service(['ADMIN'])->create('note', ['Title' => 'Unsafe', 'RelatedID' => $page->ID], str_repeat('i', 16));
    }

    /** Asset creation is rejected before any filesystem-related native write hook. */
    public function testGenericAssetCreationIsRejected(): void
    {
        $this->expectException(ContentException::class);
        $this->expectExceptionMessage('Asset mutations');
        (new NativeModelAdapter())->create(File::create(), [], $this->createMemberWithPermission(['ADMIN']));
    }

    /** Identical persisted content produces a different revision when its deployment secret changes. */
    public function testRevisionIsBoundToDeploymentSecret(): void
    {
        $service = $this->service(['ADMIN']);
        $created = $service->create('page', ['Title' => 'Secret revision'], str_repeat('j', 16));
        Environment::setEnv('MCP_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
        self::assertNotSame($created['revision'], $service->get('page', $created['id'])['revision']);
    }

    /** A competing real CMS process commits first; MCP must re-read its revision under the row lock. */
    public function testConcurrentCmsWriteIsNotOverwritten(): void
    {
        $service = $this->service(['ADMIN']);
        $created = $service->create('page', ['Title' => 'Before concurrency'], str_repeat('l', 16));
        Page::get()->byID($created['id'])->publishSingle();
        $current = $service->get('page', $created['id']);
        $writer = new CompetingWriter();
        try {
            $writer->start($created['id'], $this->createMemberWithPermission(['ADMIN'])->ID);
            $this->rejectConcurrentUpdate($service, $current);
            $writer->finish();
        } finally {
            $writer->stop();
        }
        self::assertSame('Competing CMS edit', $service->get('page', $created['id'])['values']['Title']);
        self::assertSame('Before concurrency', Versioned::get_by_stage(Page::class, Versioned::LIVE)->byID($created['id'])->Title);
    }

    /** A separate MCP actor holds the real mutation lock until commit; stale followers are rejected. */
    public function testConcurrentMcpWriteIsNotOverwritten(): void
    {
        $service = $this->service(['ADMIN']);
        $created = $service->create('page', ['Title' => 'Before MCP concurrency'], str_repeat('m', 16));
        Page::get()->byID($created['id'])->publishSingle();
        $current = $service->get('page', $created['id']);
        $writer = new CompetingWriter();
        try {
            $writer->start($created['id'], $this->createMemberWithPermission(['ADMIN'])->ID, $current['revision']);
            $this->rejectConcurrentUpdate($service, $current);
            $writer->finish();
        } finally {
            $writer->stop();
        }
        self::assertSame('Competing MCP edit', $service->get('page', $created['id'])['values']['Title']);
        self::assertSame('Before MCP concurrency',
            Versioned::get_by_stage(Page::class, Versioned::LIVE)->byID($created['id'])->Title);
    }

    /** Verifies the stale write is explicitly rejected after the database wait, not silently accepted. */
    private function rejectConcurrentUpdate(RecordService $service, array $current): void
    {
        try {
            $service->update('page', $current['id'], ['Title' => 'Lost CMS edit'], $current['revision']);
            self::fail('MCP must not overwrite the competing CMS writer.');
        } catch (ContentException $exception) {
            self::assertStringContainsString('Revision conflict', $exception->getMessage());
        }
    }

    /** A real audit-storage insertion failure cannot leave successful content or retry state. */
    public function testAuditStorageFailureRollsBackCreation(): void
    {
        $table = DataObject::getSchema()->tableName(AuditEvent::class);
        DB::query('CREATE TRIGGER "MCPTest_RejectAudit" BEFORE INSERT ON "' . $table
            . '" FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'MCP fixture audit rejection\'');
        try {
            $this->rejectUnauditedCreation();
            self::assertSame(0, Page::get()->filter('Title', 'Unaudited')->count());
            self::assertSame(0, RuntimeState::get()->filter('Payload:PartialMatch', '"digest":')->count());
        } finally {
            DB::query('DROP TRIGGER "MCPTest_RejectAudit"');
        }
    }

    /** Asserts the driver error propagates rather than accepting a success-shaped fallback. */
    private function rejectUnauditedCreation(): void
    {
        try {
            $this->service(['ADMIN'])->create('page', ['Title' => 'Unaudited'], str_repeat('k', 16));
            self::fail('Content must not succeed when mandatory auditing fails.');
        } catch (RuntimeException $exception) {
            self::assertSame('MCP audit storage is unavailable.', $exception->getMessage());
            self::assertInstanceOf(DatabaseException::class, $exception->getPrevious());
            self::assertStringContainsString('MCP fixture audit rejection', $exception->getPrevious()->getMessage());
        }
    }

    /** Registers only scalar content and a reviewed same-type reference for fixture checks. */
    private function notes(bool $immediate): void
    {
        Config::modify()->set(ServerConfiguration::class, 'types', ['note' => [
            'class' => Note::class, 'reviewed_writes' => true, 'immediate_writes' => $immediate,
            'fields' => [
                'Title' => ['type' => 'string', 'readable' => true, 'writable' => true],
                'ExternalID' => ['type' => 'string', 'maxLength' => 100, 'readable' => true, 'writable' => true],
                'RelatedID' => ['type' => 'integer', 'readable' => true, 'writable' => true, 'reference_type' => 'note'],
            ],
        ]]);
    }

    /** Creates request identities from eligible fixture Members and token scope sets. */
    private function service(array $permissions, array $scopes = [Access::READ, Access::CREATE, Access::UPDATE]): RecordService
    {
        $member = $this->createMemberWithPermission($permissions);
        return new RecordService(new RequestContext(new AccessToken($scopes, [
            'sub' => (string) $member->ID, 'client_id' => 'test-client', 'iss' => 'https://cms.example.test/mcp-oauth',
        ])));
    }
}
