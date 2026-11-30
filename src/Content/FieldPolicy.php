<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Exception\ContentException;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\ORM\FieldType\DBHTMLVarchar;
use SilverStripe\Security\Member;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Validates explicitly registered scalar/reference fields without mass assignment.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class FieldPolicy
{
    /** Rejects unknown/system inputs before applying any fields to the record. */
    public function apply(
        DataObject $record,
        array $descriptor,
        array $values,
        Member $member,
        bool $create,
        ?string $locale = null
    ): void {
        if ($values === [] || array_diff(array_keys($values), array_keys($descriptor[Exposure::FIELDS])) !== []) {
            throw new ContentException('Only explicitly registered content fields may be supplied.');
        }
        $validated = [];
        foreach ($values as $field => $value) {
            $schema = $descriptor[Exposure::FIELDS][$field];
            $validated[$field] = $this->value($record, $field, $value, $schema, $member, $locale);
        }
        $this->required($descriptor, $values, $create);
        foreach ($validated as $field => $value) {
            $record->setField($field, $value);
        }
    }

    /** Performs schema checks without accepting administrative fields or PHP methods. */
    private function value(
        DataObject $record,
        string $field,
        mixed $value,
        array $schema,
        Member $member,
        ?string $locale
    ): mixed {
        if (
            !$record->hasDatabaseField($field) || ($schema[Exposure::WRITABLE] ?? false) !== true
            || in_array($field, ['ID', 'ClassName', 'Version', 'Created', 'LastEdited', 'ParentID', 'Sort'], true)
        ) {
            throw new ContentException('This field is not writable.');
        }
        if (
            str_ends_with($field, 'Class')
            && DataObject::getSchema()->hasOneComponent(get_class($record), substr($field, 0, -5)) !== null
        ) {
            throw new ContentException('Polymorphic relation class changes are not supported.');
        }
        $this->validateScalar($value, $schema);
        return $this->typedValue($record, $field, $value, $schema, $member, $locale);
    }

    /** Values must retain their declared JSON types and configured string length bounds. */
    private function validateScalar(mixed $value, array $schema): void
    {
        $valid = match ($schema[Exposure::TYPE] ?? null) {
            'string' => is_string($value), 'integer' => is_int($value),
            'number' => is_int($value) || is_float($value), 'boolean' => is_bool($value), default => false,
        };
        if (!$valid || (is_string($value) && mb_strlen($value) > ($schema[Exposure::MAX_LENGTH] ?? 65535))) {
            throw new ContentException('A field value violates its registered schema.');
        }
    }

    /** Foreign keys are only allowed through a registered target type with native checks. */
    private function typedValue(
        DataObject $record,
        string $field,
        mixed $value,
        array $schema,
        Member $member,
        ?string $locale
    ): mixed {
        $references = new ReferencePolicy();
        if ($references->applies($record, $field, $schema)) {
            $references->check($record, $field, $schema, $value, $member, $locale);
        }
        $databaseField = $record->dbObject($field);
        if (
            is_string($value) && (($schema[Exposure::HTML] ?? false) === true
            || $databaseField instanceof DBHTMLText || $databaseField instanceof DBHTMLVarchar)
        ) {
            return (new HtmlSanitizer((new HtmlSanitizerConfig())->allowSafeElements()))->sanitize($value);
        }
        return $value;
    }

    /** Required creation inputs are explicit rather than inferred from CMS form scaffolding. */
    private function required(array $descriptor, array $values, bool $create): void
    {
        if (!$create) {
            return;
        }
        foreach ($descriptor[Exposure::FIELDS] as $field => $schema) {
            if (
                ($schema[Exposure::REQUIRED] ?? false) === true
                && (!array_key_exists($field, $values) || $values[$field] === '')
            ) {
                throw new ContentException('A required content field is missing.');
            }
        }
    }
}
