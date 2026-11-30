<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use RuntimeException;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Connect\Database;

/**
 * Coordinates native writes and audit records, including failures that are PHP errors.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class Transaction
{
    /** Rolls back on every incomplete callback without swallowing its failure. */
    public function run(callable $callback): mixed
    {
        $connection = $this->connection();
        $complete = false;
        $connection->transactionStart('ISOLATION LEVEL SERIALIZABLE');
        try {
            $result = $callback();
            $connection->transactionEnd();
            $complete = true;
            return $result;
        } finally {
            if (!$complete) {
                $connection->transactionRollback();
            }
        }
    }

    /** Serializability and rollback guarantees require ownership of a supported transaction boundary. */
    private function connection(): Database
    {
        $connection = DB::get_conn();
        if ($connection === null || !$connection->supportsTransactions()) {
            throw new RuntimeException('MCP writes require transactional database support.');
        }
        if ($connection->transactionDepth() !== 0) {
            throw new RuntimeException('MCP operations require an independent transaction boundary.');
        }
        return $connection;
    }
}
