<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Supplies a validated scope identifier to League's grant implementation.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final readonly class Scope implements ScopeEntityInterface
{
    /** Receives a scope from the fixed module allowlist. */
    public function __construct(private string $identifier)
    {
    }

    /** Returns the OAuth scope name. */
    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /** League serializes scopes inside encrypted code and refresh payloads. */
    public function jsonSerialize(): string
    {
        return $this->identifier;
    }
}
