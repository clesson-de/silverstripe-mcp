<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Shares the explicit model and field exposure contract across policy services.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Exposure
{
    /** Exact registered DataObject class. */
    public const MODEL = 'class';
    /** Explicitly exposed database fields. */
    public const FIELDS = 'fields';
    /** Native placement and ownership policy. */
    public const ADAPTER = 'adapter';
    /** Administrator-reviewed native write hooks. */
    public const REVIEWED_WRITES = 'reviewed_writes';
    /** Explicit immediate persistence for non-versioned models. */
    public const IMMEDIATE_WRITES = 'immediate_writes';
    /** Public content alias, never a client-supplied PHP class. */
    public const ALIAS = 'alias';
    /** Accepted scalar JSON type. */
    public const TYPE = 'type';
    /** Explicit field read permission. */
    public const READABLE = 'readable';
    /** Explicit field write permission. */
    public const WRITABLE = 'writable';
    /** Mandatory creation input. */
    public const REQUIRED = 'required';
    /** Explicit scalar filter permission. */
    public const FILTERABLE = 'filterable';
    /** Maximum accepted string length. */
    public const MAX_LENGTH = 'maxLength';
    /** Registered target alias for native references. */
    public const REFERENCE_TYPE = 'reference_type';
    /** Additional HTML sanitization opt-in. */
    public const HTML = 'html';

    /** Returns labels for every model and field exposure identifier. */
    public static function options(): array
    {
        return self::models() + self::fields();
    }

    /** Describes administrator-controlled model exposure. */
    private static function models(): array
    {
        return [
            self::MODEL => _t(__CLASS__ . '.MODEL', 'Model class'),
            self::FIELDS => _t(__CLASS__ . '.FIELDS', 'Exposed fields'),
            self::ADAPTER => _t(__CLASS__ . '.ADAPTER', 'Model adapter'),
            self::REVIEWED_WRITES => _t(__CLASS__ . '.REVIEWED_WRITES', 'Reviewed write hooks'),
            self::IMMEDIATE_WRITES => _t(__CLASS__ . '.IMMEDIATE_WRITES', 'Immediate writes'),
            self::ALIAS => _t(__CLASS__ . '.ALIAS', 'Content alias'),
        ];
    }

    /** Describes the explicit scalar/reference field contract. */
    private static function fields(): array
    {
        return [
            self::TYPE => _t(__CLASS__ . '.TYPE', 'Field type'),
            self::READABLE => _t(__CLASS__ . '.READABLE', 'Readable'),
            self::WRITABLE => _t(__CLASS__ . '.WRITABLE', 'Writable'),
            self::REQUIRED => _t(__CLASS__ . '.REQUIRED', 'Required on creation'),
            self::FILTERABLE => _t(__CLASS__ . '.FILTERABLE', 'Filterable'),
            self::MAX_LENGTH => _t(__CLASS__ . '.MAX_LENGTH', 'Maximum string length'),
            self::REFERENCE_TYPE => _t(__CLASS__ . '.REFERENCE_TYPE', 'Reference target type'),
            self::HTML => _t(__CLASS__ . '.HTML', 'Sanitize HTML'),
        ];
    }

    /** Preserves unknown extension identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
