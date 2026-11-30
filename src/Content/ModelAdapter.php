<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Defines model-specific placement and ownership checks for trusted adapters.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
interface ModelAdapter
{
    /** Validates native model placement before creation without writing anything. */
    public function create(DataObject $record, array $context, Member $member): void;

    /** Validates owning context for reads and updates. */
    public function check(DataObject $record, Member $member, bool $write): void;
}
