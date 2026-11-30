<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Keeps OAuth scopes distinct from Silverstripe permission codes.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Access
{
    /** OAuth scope for permission-filtered content reads. */
    public const READ = 'cms:read';

    /** OAuth scope for content creation. */
    public const CREATE = 'cms:create';

    /** OAuth scope for content updates. */
    public const UPDATE = 'cms:update';

    /** Additional Silverstripe permission for MCP reads. */
    public const PERMISSION_READ = 'MCP_CONTENT_READ';

    /** Additional Silverstripe permission for MCP creation. */
    public const PERMISSION_CREATE = 'MCP_CONTENT_CREATE';

    /** Additional Silverstripe permission for MCP updates. */
    public const PERMISSION_UPDATE = 'MCP_CONTENT_UPDATE';

    /**
     * Returns translated descriptions for scopes and distinct native permissions.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::READ => _t(__CLASS__ . '.READ', 'Read CMS content through MCP'),
            self::CREATE => _t(__CLASS__ . '.CREATE', 'Create CMS content through MCP'),
            self::UPDATE => _t(__CLASS__ . '.UPDATE', 'Update CMS content through MCP'),
            self::PERMISSION_READ => _t(__CLASS__ . '.PERMISSION_READ', 'Allow MCP content reads'),
            self::PERMISSION_CREATE => _t(__CLASS__ . '.PERMISSION_CREATE', 'Allow MCP content creation'),
            self::PERMISSION_UPDATE => _t(__CLASS__ . '.PERMISSION_UPDATE', 'Allow MCP content updates'),
        ];
    }

    /** Returns a scope or permission description without hiding unknown values. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }

    /**
     * Maps scopes to additional permissions, not native record permissions.
     *
     * @return array<string, string>
     */
    public static function permissions(): array
    {
        return [
            self::READ => self::PERMISSION_READ,
            self::CREATE => self::PERMISSION_CREATE,
            self::UPDATE => self::PERMISSION_UPDATE,
        ];
    }
}
