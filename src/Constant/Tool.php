<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Keeps core tool registration, auditing and OAuth scope policy names aligned.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Tool
{
    /** Current-principal content schema discovery. */
    public const TYPES = 'cms_types';
    /** Current-principal capabilities. */
    public const CAPABILITIES = 'cms_capabilities';
    /** Permission-filtered individual record reads. */
    public const GET = 'cms_record_get';
    /** Bounded permission-filtered list reads. */
    public const LIST = 'cms_records_list';
    /** Reviewed content creation. */
    public const CREATE = 'cms_record_create';
    /** Revision-checked content updates. */
    public const UPDATE = 'cms_record_update';

    /** Returns translated operation labels. */
    public static function options(): array
    {
        return [
            self::TYPES => _t(__CLASS__ . '.TYPES', 'Discover content types'),
            self::CAPABILITIES => _t(__CLASS__ . '.CAPABILITIES', 'Discover capabilities'),
            self::GET => _t(__CLASS__ . '.GET', 'Read content'),
            self::LIST => _t(__CLASS__ . '.LIST', 'List content'),
            self::CREATE => _t(__CLASS__ . '.CREATE', 'Create content'),
            self::UPDATE => _t(__CLASS__ . '.UPDATE', 'Update content'),
        ];
    }

    /** Preserves unknown extension tool identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
