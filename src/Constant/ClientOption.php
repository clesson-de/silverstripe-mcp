<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Defines administrator-controlled static OAuth client registration identifiers.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class ClientOption
{
    /** Explicit client activation. */
    public const ENABLED = 'enabled';
    /** Display name shown during native consent. */
    public const NAME = 'name';
    /** Exact callback URL allowlist. */
    public const REDIRECTS = 'redirect_uris';
    /** Password hash for a confidential client, never its plaintext secret. */
    public const SECRET = 'secret_hash';
    /** Maximum scopes available to a client. */
    public const SCOPES = 'scopes';

    /** Returns translated registration labels. */
    public static function options(): array
    {
        return [
            self::ENABLED => _t(__CLASS__ . '.ENABLED', 'Client enabled'),
            self::NAME => _t(__CLASS__ . '.NAME', 'Client name'),
            self::REDIRECTS => _t(__CLASS__ . '.REDIRECTS', 'Allowed redirect URLs'),
            self::SECRET => _t(__CLASS__ . '.SECRET', 'Client secret hash'),
            self::SCOPES => _t(__CLASS__ . '.SCOPES', 'Allowed scopes'),
        ];
    }

    /** Preserves unknown registration identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
