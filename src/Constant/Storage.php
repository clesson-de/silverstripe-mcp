<?php

declare(strict_types=1);

namespace Clesson\MCP\Constant;

/**
 * Defines persistence identifiers shared by OAuth repositories and administration.
 *
 * @package Clesson\MCP
 * @subpackage Constants
 */
final class Storage
{
    /** Unique digest of a server-generated credential identifier. */
    public const DIGEST = 'Digest';
    /** OAuth credential category, not a client-supplied discriminator. */
    public const KIND = 'Kind';
    /** Grant-family identifier used for revocation and absolute expiration. */
    public const FAMILY = 'Family';
    /** Stable administrator-registered OAuth client identifier. */
    public const CLIENT = 'ClientIdentifier';
    /** Silverstripe Member subject. */
    public const MEMBER = 'MemberID';
    /** Unix expiration timestamp. */
    public const EXPIRES = 'ExpiresAt';
    /** Absolute grant-family expiration timestamp. */
    public const FAMILY_EXPIRES = 'FamilyExpiresAt';
    /** Revocation marker persisted independently of bearer secrets. */
    public const REVOKED = 'Revoked';
    /** Server-controlled metadata containing no bearer credentials. */
    public const METADATA = 'Metadata';
    /** Identifier correlating a response with its mandatory audit event. */
    public const CORRELATION = 'Correlation';
    /** Internal JSON state used by shared counters and idempotency records. */
    public const PAYLOAD = 'Payload';
    /** Authorization-code category. */
    public const CODE = 'code';
    /** Access-token category. */
    public const ACCESS = 'access';
    /** Refresh-token category. */
    public const REFRESH = 'refresh';

    /** Returns translated descriptions for every persistence identifier and category. */
    public static function options(): array
    {
        return self::fields() + self::categories();
    }

    /** Shares persistence labels without treating field names as credential categories. */
    public static function fields(): array
    {
        return [
            self::DIGEST => _t('Clesson\MCP\Common.DIGEST', 'Identifier digest'),
            self::KIND => _t('Clesson\MCP\Common.KIND', 'Credential type'),
            self::FAMILY => _t('Clesson\MCP\Common.FAMILY', 'Grant family'),
            self::CLIENT => _t('Clesson\MCP\Common.CLIENT_IDENTIFIER', 'Client'),
            self::MEMBER => _t('Clesson\MCP\Common.MEMBER_ID', 'Member'),
            self::EXPIRES => _t('Clesson\MCP\Common.EXPIRES_AT', 'Expires at'),
            self::FAMILY_EXPIRES => _t('Clesson\MCP\Common.FAMILY_EXPIRES_AT', 'Grant expires at'),
            self::REVOKED => _t('Clesson\MCP\Common.REVOKED', 'Revoked'),
            self::METADATA => _t('Clesson\MCP\Common.METADATA', 'Metadata'),
            self::CORRELATION => _t('Clesson\MCP\Common.CORRELATION', 'Correlation'),
            self::PAYLOAD => _t('Clesson\MCP\Common.PAYLOAD', 'Runtime state'),
        ];
    }

    /** Enumerates only the three accepted server-issued credential categories. */
    public static function categories(): array
    {
        return [
            self::CODE => _t(__CLASS__ . '.CODE', 'Authorization code'),
            self::ACCESS => _t(__CLASS__ . '.ACCESS', 'Access token'),
            self::REFRESH => _t(__CLASS__ . '.REFRESH', 'Refresh token'),
        ];
    }

    /** Returns an identifier or category label without hiding unknown values. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
