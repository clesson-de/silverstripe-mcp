<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Integration;

use Page;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * Establishes native Draft and transaction behaviour in a temporary database.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class NativeContentTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [Page::class];

    /** A normal native Draft write leaves the published stage unchanged. */
    public function testDraftWriteDoesNotChangeLive(): void
    {
        $mode = Versioned::get_reading_mode();
        try {
            Versioned::set_stage(Versioned::DRAFT);
            $page = SiteTree::create(['Title' => 'Published baseline', 'URLSegment' => 'mcp-contract-page']);
            $page->write();
            $page->publishSingle();
            $page->Title = 'Edited draft';
            $page->write();
            self::assertSame('Edited draft', Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->byID($page->ID)->Title);
            self::assertSame('Published baseline', Versioned::get_by_stage(SiteTree::class, Versioned::LIVE)->byID($page->ID)->Title);
        } finally {
            Versioned::set_reading_mode($mode);
        }
    }

    /** ORM writes made inside a rolled-back transaction do not persist. */
    public function testNativeWriteRollsBackWithTransaction(): void
    {
        Versioned::withVersionedMode(function (): void {
            Versioned::set_stage(Versioned::DRAFT);
            $connection = DB::get_conn();
            $connection->transactionStart();
            $page = SiteTree::create(['Title' => 'Rolled back', 'URLSegment' => 'mcp-rollback']);
            $page->write();
            $id = $page->ID;
            $connection->transactionRollback();
            self::assertNull(Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->byID($id));
        });
    }
}
