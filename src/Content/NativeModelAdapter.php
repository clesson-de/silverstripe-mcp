<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Exception\ContentException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Preserves native page parent/type eligibility and rejects unknown context inputs.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class NativeModelAdapter implements ModelAdapter
{
    /** Only page parent placement is supported by the default adapter. */
    public function create(DataObject $record, array $context, Member $member): void
    {
        $this->check($record, $member, true);
        if (!$record instanceof SiteTree) {
            if ($context !== []) {
                throw new ContentException('This content type does not accept placement context.');
            }
            return;
        }
        if (array_diff(array_keys($context), ['parent_id']) !== []) {
            throw new ContentException('Unknown page placement input.');
        }
        $parentId = $context['parent_id'] ?? 0;
        if (!is_int($parentId) || $parentId < 0) {
            throw new ContentException('A valid parent ID is required.');
        }
        $this->parent($record, $parentId, $member);
    }

    /** Rejects Elemental records from the generic writer without an explicit adapter. */
    public function check(DataObject $record, Member $member, bool $write): void
    {
        if ($write && is_a($record, 'SilverStripe\\Assets\\File')) {
            throw new ContentException('Asset mutations require a dedicated reviewed adapter.');
        }
        if (
            is_a($record, 'DNADesign\\Elemental\\Models\\BaseElement')
            || is_a($record, 'DNADesign\\Elemental\\Models\\ElementalArea')
        ) {
            throw new ContentException('Elemental content requires its dedicated ownership adapter.');
        }
    }

    /** Existing parent permissions and allowed child classes constrain creation. */
    private function parent(SiteTree $record, int $parentId, Member $member): void
    {
        if ($parentId !== 0) {
            $this->validateParent($record, $parentId, $member);
        }
        $record->ParentID = $parentId;
        if (!$record->canCreate($member, ['ParentID' => $parentId])) {
            throw new ContentException('Content creation is not permitted at this location.');
        }
    }

    /** A non-root destination must be visible, editable as a parent and valid in the active locale. */
    private function validateParent(SiteTree $record, int $parentId, Member $member): void
    {
        $parent = SiteTree::get()->byID($parentId);
        if (
            $parent === null || !$parent->canView($member) || !$parent->canAddChildren($member)
            || !$parent->canViewStage(Versioned::DRAFT, $member)
            || !in_array(get_class($record), $parent->allowedChildren(), true)
        ) {
            throw new ContentException('The requested parent cannot accept this content.');
        }
        $locale = (new TypeRegistry())->locale();
        $locale->validate($parent, $locale->current(), false);
    }
}
