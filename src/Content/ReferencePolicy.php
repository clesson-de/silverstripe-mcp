<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Exception\ContentException;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Applies the same target-record policy to foreign-key reads and writes.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class ReferencePolicy
{
    /** A suffix alone does not turn a scalar identifier into a native relationship. */
    public function applies(DataObject $record, string $field, array $schema): bool
    {
        return array_key_exists(Exposure::REFERENCE_TYPE, $schema)
            || (str_ends_with($field, 'ID')
                && DataObject::getSchema()->hasOneComponent(get_class($record), substr($field, 0, -2)) !== null);
    }

    /** Neither an allowlisted source nor an integer ID bypasses destination permissions. */
    public function check(
        DataObject $source,
        string $field,
        array $schema,
        mixed $id,
        Member $member,
        ?string $locale
    ): DataObject {
        $descriptor = (new TypeRegistry())->get($schema[Exposure::REFERENCE_TYPE] ?? '');
        $class = $descriptor[Exposure::MODEL];
        $native = str_ends_with($field, 'ID')
            ? DataObject::getSchema()->hasOneComponent(get_class($source), substr($field, 0, -2)) : null;
        if ($native === null || $native === DataObject::class || !is_a($class, $native, true)) {
            throw new ContentException('The reference type does not match a supported native relation.');
        }
        $record = is_int($id) && $id > 0
            ? $class::get()->filter('ClassName', $class)->byID($id) : null;
        if ($record === null) {
            throw new ContentException('The referenced record is not available.');
        }
        (new RecordPolicy())->check($record, $descriptor, $member, false);
        (new TypeRegistry())->locale()->validate($record, $locale, false);
        return $record;
    }
}
