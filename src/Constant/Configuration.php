<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Shares administrator-controlled exposure and endpoint configuration identifiers.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Configuration
{
    /** Explicit server activation. */
    public const ENABLED = 'enabled';
    /** Canonical protected resource URL. */
    public const RESOURCE = 'resource';
    /** Canonical authorization server URL. */
    public const ISSUER = 'issuer';
    /** Explicit content type exposure contracts. */
    public const TYPES = 'types';
    /** Registered OAuth client contracts. */
    public const CLIENTS = 'clients';
    /** Allowed browser origins. */
    public const ORIGINS = 'allowed_origins';
    /** Trusted extension tool providers. */
    public const PROVIDERS = 'providers';
    /** Explicit locale policy implementation. */
    public const LOCALE_PROVIDER = 'locale_provider';
    /** Explicit administrator identity used by scheduled retention. */
    public const CLI_USER_EMAIL = 'cli_user_email';

    /** Returns translated deployment configuration labels. */
    public static function options(): array
    {
        return [
            self::ENABLED => _t(__CLASS__ . '.ENABLED', 'Server enabled'),
            self::RESOURCE => _t(__CLASS__ . '.RESOURCE', 'Resource URL'),
            self::ISSUER => _t(__CLASS__ . '.ISSUER', 'Issuer URL'),
            self::TYPES => _t(__CLASS__ . '.TYPES', 'Content exposure'),
            self::CLIENTS => _t(__CLASS__ . '.CLIENTS', 'OAuth clients'),
            self::ORIGINS => _t(__CLASS__ . '.ORIGINS', 'Allowed browser origins'),
            self::PROVIDERS => _t(__CLASS__ . '.PROVIDERS', 'Tool providers'),
            self::LOCALE_PROVIDER => _t(__CLASS__ . '.LOCALE_PROVIDER', 'Locale provider'),
            self::CLI_USER_EMAIL => _t(__CLASS__ . '.CLI_USER_EMAIL', 'Retention administrator email'),
        ];
    }

    /** Preserves unknown configuration identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
