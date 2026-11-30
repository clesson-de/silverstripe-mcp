<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Fixture;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Holds one fixture MCP write after persistence but before its owned transaction commits.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class McpWriteBarrier extends Extension implements TestOnly
{
    private bool $signalled = false;

    /** Signals readiness while both the MCP advisory lock and native database locks remain held. */
    public function onAfterWrite(): void
    {
        if ($this->signalled || $this->getOwner()->Title !== 'Competing MCP edit') {
            return;
        }
        $this->signalled = true;
        echo "ready\n";
        flush();
        usleep(500000);
    }
}
