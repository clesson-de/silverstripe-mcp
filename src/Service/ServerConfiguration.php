<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use SilverStripe\Core\Config\Configurable;

/**
 * Defines administrator-controlled exposure and operational limits.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class ServerConfiguration
{
    use Configurable;

    /** Explicit transport activation after deployment prerequisites are met. */
    private static bool $enabled = false;

    /** Canonical MCP resource URL, configured by the deployment administrator. */
    private static string $resource = '';

    /** Canonical OAuth issuer URL, configured by the deployment administrator. */
    private static string $issuer = '';

    /** @var array<string, mixed> Explicit content exposure contracts. */
    private static array $types = [];

    /** @var array<string, mixed> Explicitly registered OAuth clients. */
    private static array $clients = [];

    /** Explicit browser Origin allowlist; native clients may omit Origin. */
    private static array $allowed_origins = [];

    /** Maximum accepted JSON request size. */
    private static int $max_body_bytes = 1048576;

    /** Maximum encoded SDK tool result, including text and structured content. */
    private static int $max_result_bytes = 4194304;

    /** Per-IP preauthentication requests per minute. */
    private static int $ip_requests_per_minute = 120;

    /** Per Member and client requests per minute. */
    private static int $requests_per_minute = 60;

    /** Per Member and client mutations per minute. */
    private static int $mutations_per_minute = 20;

    /** Security audit retention in days. */
    private static int $audit_retention_days = 90;

    /** Explicit trusted content and locale providers. */
    private static array $providers = [];

    /** Optional locale adapter class; null rejects all locale arguments. */
    private static ?string $locale_provider = null;
}
