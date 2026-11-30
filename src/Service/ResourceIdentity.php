<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Access;
use InvalidArgumentException;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;

/**
 * Binds discovery and token audiences to explicitly configured server URLs.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final readonly class ResourceIdentity
{
    /** Validates canonical URLs using the SDK's secure URL contract. */
    public function __construct(public string $resource, public string $issuer)
    {
        foreach ([$resource, $issuer] as $url) {
            $parts = parse_url($url);
            if ($parts === false || array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment']) !== []) {
                throw new InvalidArgumentException('MCP identities must not contain credentials, a query or fragment.');
            }
        }
        $this->metadata();
    }

    /** Produces discovery metadata without reflecting request headers. */
    public function metadata(): ProtectedResourceMetadata
    {
        return new ProtectedResourceMetadata(
            resource: $this->resource,
            authorizationServers: [$this->issuer],
            scopesSupported: [Access::READ],
            resourceName: 'Silverstripe CMS MCP',
        );
    }
}
