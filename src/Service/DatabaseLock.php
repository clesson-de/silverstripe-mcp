<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use RuntimeException;
use SilverStripe\ORM\Connect\MySQLDatabase;
use SilverStripe\ORM\DB;

/**
 * Serializes security-state transitions across PHP workers on MySQL/MariaDB.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class DatabaseLock
{
    /** Holds a connection-scoped advisory lock and always releases it. */
    public function synchronized(string $purpose, callable $callback): mixed
    {
        $connection = DB::get_conn();
        if (!$connection instanceof MySQLDatabase) {
            throw new RuntimeException('MCP currently requires MySQL or MariaDB for shared atomic security state.');
        }
        $key = 'mcp:' . hash('sha256', $connection->getSelectedDatabase() . ':' . $purpose);
        $key = substr($key, 0, 64);
        if ((int) $connection->preparedQuery('SELECT GET_LOCK(?, 5)', [$key])->value() !== 1) {
            throw new RuntimeException('MCP security-state lock is unavailable.');
        }
        try {
            return $callback();
        } finally {
            $connection->preparedQuery('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }
}
