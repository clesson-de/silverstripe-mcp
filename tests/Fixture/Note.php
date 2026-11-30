<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Fixture;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/**
 * Tests immediate writes and the visibility of registered foreign references.
 *
 * @property string $Title
 * @property string $ExternalID
 * @property bool $Hidden
 * @property int $RelatedID
 * @method Note Related()
 * @package Clesson\MCP
 * @subpackage Tests
 */
class Note extends DataObject implements TestOnly
{
    private static string $table_name = 'MCPTest_Note';
    private static array $db = ['Title' => 'Varchar(100)', 'ExternalID' => 'Varchar(100)', 'Hidden' => 'Boolean'];
    private static array $has_one = ['Related' => Note::class];

    /** Even an administrator fixture cannot observe the hidden target through this contract. */
    public function canView($member = null): bool
    {
        return !$this->Hidden;
    }
}
