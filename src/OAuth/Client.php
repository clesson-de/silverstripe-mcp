<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;

/**
 * Immutable representation of an administrator-registered OAuth client.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final readonly class Client implements ClientEntityInterface
{
    /** Receives only configuration validated by the client repository. */
    public function __construct(
        private string $identifier,
        private string $name,
        private array $redirects,
        private bool $confidential,
        public array $scopes,
    ) {
    }

    /** Returns the stable configured client identifier. */
    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /** Returns the name shown on the consent screen. */
    public function getName(): string
    {
        return $this->name;
    }

    /** Returns exact registered redirect URIs. */
    public function getRedirectUri(): array
    {
        return $this->redirects;
    }

    /** Public clients cannot authenticate with a shared administrator secret. */
    public function isConfidential(): bool
    {
        return $this->confidential;
    }

    /** No grants other than user authorization and rotating refresh are supported. */
    public function supportsGrantType(string $grantType): bool
    {
        return in_array($grantType, ['authorization_code', 'refresh_token'], true);
    }
}
