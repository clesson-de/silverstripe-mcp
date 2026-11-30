<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * Represents the Member authenticated through Silverstripe's native login.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final readonly class User implements UserEntityInterface
{
    /** Receives the server-side authenticated Member ID, never a tool argument. */
    public function __construct(private int $memberId)
    {
    }

    /** Supplies the library's subject claim. */
    public function getIdentifier(): string
    {
        return (string) $this->memberId;
    }
}
