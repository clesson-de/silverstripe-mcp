<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

/**
 * Explicit trusted extension contract; handlers must use the central request policies.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
interface ToolProvider
{
    /** Registers deliberate typed tools, not automatically discovered model methods. */
    public function register(ToolRegistry $registry): void;
}
