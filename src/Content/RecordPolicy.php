<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Exception\ContentException;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Centralizes native and adapter checks; ORM queries are never permission checks.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class RecordPolicy
{
    /** Requires native view/Draft visibility and optionally native edit permission. */
    public function check(DataObject $record, array $descriptor, Member $member, bool $write): void
    {
        $this->adapter($descriptor)->check($record, $member, $write);
        if (!$record->canView($member) || ($write && !$record->canEdit($member))) {
            throw new ContentException('The requested record is not available for this operation.');
        }
        if ($record->hasExtension(Versioned::class) && !$record->canViewStage(Versioned::DRAFT, $member)) {
            throw new ContentException('Draft content is not available.');
        }
        $this->writeMode($record, $descriptor, $write);
    }

    /** An explicitly registered adapter supplies placement and ownership behaviour. */
    public function adapter(array $descriptor): ModelAdapter
    {
        $adapter = isset($descriptor[Exposure::ADAPTER])
            ? Injector::inst()->get($descriptor[Exposure::ADAPTER]) : new NativeModelAdapter();
        if (!$adapter instanceof ModelAdapter) {
            throw new ContentException('An invalid model adapter is configured.');
        }
        return $adapter;
    }

    /** Non-versioned writes require explicit model-level opt-in. */
    public function writeMode(DataObject $record, array $descriptor, bool $write): void
    {
        if ($write && ($descriptor[Exposure::REVIEWED_WRITES] ?? false) !== true) {
            throw new ContentException('This model has no administrator-approved write contract.');
        }
        if ($write && !$record->hasExtension(Versioned::class) && $descriptor[Exposure::IMMEDIATE_WRITES] !== true) {
            throw new ContentException('Immediate writes are not enabled for this type.');
        }
    }
}
