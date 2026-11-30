<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Defines output-budget configuration identifiers shared by native and provider tools.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Limit
{
    /** Maximum accepted request body bytes. */
    public const BODY_BYTES = 'max_body_bytes';
    /** Maximum encoded tool-result bytes, including text and structured representations. */
    public const RESULT_BYTES = 'max_result_bytes';
    /** Direct-peer preauthentication request budget per minute. */
    public const IP_REQUESTS = 'ip_requests_per_minute';
    /** Independent authenticated Member and client request budgets per minute. */
    public const REQUESTS = 'requests_per_minute';
    /** Independent authenticated Member and client mutation budgets per minute. */
    public const MUTATIONS = 'mutations_per_minute';
    /** Expiration applied to security audit metadata. */
    public const AUDIT_RETENTION_DAYS = 'audit_retention_days';

    /** Returns translated operational-limit labels. */
    public static function options(): array
    {
        return [
            self::BODY_BYTES => _t(__CLASS__ . '.BODY_BYTES', 'Maximum request size'),
            self::RESULT_BYTES => _t(__CLASS__ . '.RESULT_BYTES', 'Maximum tool result size'),
            self::IP_REQUESTS => _t(__CLASS__ . '.IP_REQUESTS', 'IP requests per minute'),
            self::REQUESTS => _t(__CLASS__ . '.REQUESTS', 'Requests per minute'),
            self::MUTATIONS => _t(__CLASS__ . '.MUTATIONS', 'Mutations per minute'),
            self::AUDIT_RETENTION_DAYS => _t(__CLASS__ . '.AUDIT_RETENTION_DAYS', 'Audit retention in days'),
        ];
    }

    /** Preserves unknown configuration identifiers rather than silently inventing a label. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
