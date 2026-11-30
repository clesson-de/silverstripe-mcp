<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\ClientOption;
use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Constant\Tool;
use Clesson\MCP\Exception\RateLimitException;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\OAuth\ScopeRepository;
use Clesson\MCP\Service\RetentionService;
use Clesson\MCP\Service\RuntimeStore;
use Clesson\MCP\Service\Transaction;
use Error;
use RuntimeException;
use Page;
use ReflectionClass;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * Verifies exact shared budgets, Throwable-safe rollback and bounded retention.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class RuntimeContractsTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected $usesTransactions = false;
    protected static $extra_dataobjects = [Page::class, RuntimeState::class, AuditEvent::class, OAuthCredential::class];

    /** Every public constant has an explicit label while unknown extension identifiers stay intact. */
    public function testConstantOptionsCoverAllIdentifiers(): void
    {
        $classes = [
            Access::class, ClientOption::class, Configuration::class, Exposure::class,
            Limit::class, Storage::class, Tool::class,
        ];
        foreach ($classes as $class) {
            $constants = array_values((new ReflectionClass($class))->getConstants());
            $options = $class::options();
            $keys = array_keys($options);
            sort($constants);
            sort($keys);
            self::assertSame($constants, $keys, $class);
            foreach ($options as $value => $label) {
                self::assertNotSame('', $label, $class);
                self::assertSame($label, $class::label($value), $class);
            }
            self::assertSame('unknown-extension-key', $class::label('unknown-extension-key'));
        }
    }

    /** Translated native permission identifiers never become OAuth authorization scopes. */
    public function testPermissionLabelsNeverBecomeScopes(): void
    {
        $repository = new ScopeRepository();
        foreach (Access::permissions() as $scope => $permission) {
            self::assertNotNull($repository->getScopeEntityByIdentifier($scope));
            self::assertNull($repository->getScopeEntityByIdentifier($permission));
        }
    }

    /** Complete translated identifier options cannot expand the accepted credential categories. */
    public function testStorageFieldsAreNotCredentialKinds(): void
    {
        $member = $this->createMemberWithPermission(['ADMIN']);
        $credential = OAuthCredential::create([
            Storage::DIGEST => str_repeat('a', 64), Storage::FAMILY => str_repeat('b', 64),
            Storage::CLIENT => 'category-validation', Storage::MEMBER => $member->ID,
            Storage::EXPIRES => time() + 60, Storage::FAMILY_EXPIRES => time() + 120,
        ]);
        foreach (array_keys(Storage::fields()) as $field) {
            self::assertArrayHasKey($field, Storage::options());
            $credential->Kind = $field;
            self::assertFalse($credential->validate()->isValid(), $field);
        }
        foreach (array_keys(Storage::categories()) as $kind) {
            $credential->Kind = $kind;
            self::assertTrue($credential->validate()->isValid(), $kind);
        }
    }

    /** The permitted count succeeds and only the next request is denied. */
    public function testRateLimitAtExactThreshold(): void
    {
        $store = new RuntimeStore();
        $store->limit('threshold', 2);
        $store->limit('threshold', 2);
        self::assertSame(1, RuntimeState::get()->count());
        $this->expectException(RateLimitException::class);
        $store->limit('threshold', 2);
    }

    /** PHP Errors, not only Exceptions, roll back the native write. */
    public function testTransactionRollsBackOnPhpError(): void
    {
        try {
            (new Transaction())->run(function (): void {
                Page::create(['Title' => 'Error rollback'])->write();
                throw new Error('Fixture PHP error.');
            });
            self::fail('The callback error must propagate.');
        } catch (Error $exception) {
            self::assertSame('Fixture PHP error.', $exception->getMessage());
        }
        self::assertSame(0, Page::get()->filter('Title', 'Error rollback')->count());
    }

    /** An outer transaction cannot silently weaken isolation or retain the MCP commit. */
    public function testExistingTransactionIsRejectedWithoutTouchingIt(): void
    {
        $connection = DB::get_conn();
        $connection->transactionStart();
        try {
            try {
                (new Transaction())->run(fn (): int => Page::create(['Title' => 'Nested'])->write());
                self::fail('An inherited transaction must be refused.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('independent transaction', $exception->getMessage());
            }
            self::assertSame(1, $connection->transactionDepth());
            self::assertSame(0, Page::get()->filter('Title', 'Nested')->count());
        } finally {
            $connection->transactionRollback();
        }
    }

    /** Retention batches leave active entries and excess expired entries intact. */
    public function testRetentionIsBounded(): void
    {
        $store = new RuntimeStore();
        $store->set('expired-one', ['state' => 'old'], time() - 10);
        $store->set('expired-two', ['state' => 'old'], time() - 10);
        $store->set('active', ['state' => 'current'], time() + 3600);
        $counts = (new RetentionService())->run(1);
        self::assertSame(1, $counts[RuntimeState::class]);
        self::assertSame(2, RuntimeState::get()->count());
        self::assertSame(['state' => 'current'], $store->get('active'));
    }

    /** Expired access credentials remain until their full replay-detection family window ends. */
    public function testRetentionPreservesActiveFamilyTombstones(): void
    {
        $member = $this->createMemberWithPermission(['ADMIN']);
        OAuthCredential::create([
            Storage::DIGEST => str_repeat('a', 64), Storage::KIND => Storage::ACCESS,
            Storage::FAMILY => str_repeat('b', 64), Storage::CLIENT => 'retention', Storage::MEMBER => $member->ID,
            Storage::EXPIRES => time() - 10, Storage::FAMILY_EXPIRES => time() + 3600, Storage::REVOKED => true,
        ])->write();
        $counts = (new RetentionService())->run();
        self::assertSame(0, $counts[OAuthCredential::class]);
        self::assertSame(1, OAuthCredential::get()->count());
    }
}
