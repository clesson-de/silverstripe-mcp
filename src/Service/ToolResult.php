<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Exception\RateLimitException;
use Mcp\Server\Exception\ToolCallException;

/**
 * Translates audited policy denials into protocol-standard tool execution errors.
 *
 * @package Clesson\MCP
 * @subpackage Service
 */
final class ToolResult
{
    /** Unexpected infrastructure failures remain internal errors, never raw model diagnostics. */
    public function run(callable $operation): array
    {
        try {
            return $operation();
        } catch (ContentException | RateLimitException $exception) {
            throw new ToolCallException($exception->getMessage(), 0, $exception);
        }
    }
}
