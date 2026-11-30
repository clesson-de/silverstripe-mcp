<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Fixture;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Service\ToolProvider;
use Clesson\MCP\Service\ToolRegistry;
use SilverStripe\Dev\TestOnly;

/**
 * Counts provider dispatches without side effects for native HTTP OAuth step-up contracts.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class ScopeTools implements ToolProvider, TestOnly
{
    public static int $calls = 0;

    /** Declares a write scope through the same provider API used by production adapters. */
    public function register(ToolRegistry $registry): void
    {
        $registry->add('ext_scope_write', Access::CREATE, static function (): array {
            self::$calls++;
            return ['executed' => true];
        }, ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false]);
    }
}
