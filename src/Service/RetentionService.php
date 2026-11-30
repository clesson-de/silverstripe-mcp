<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use InvalidArgumentException;
use SilverStripe\ORM\DB;

/**
 * Deletes bounded expired metadata without removing active replay-detection tombstones.
 *
 * @package Clesson\MCP
 * @subpackage Service
 */
final class RetentionService
{
    /** Removes at most the requested number from each category under the relevant shared locks. */
    public function run(int $limit = 1000): array
    {
        if ($limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Retention batch size must be between 1 and 10000.');
        }
        $result = [];
        foreach (
            [OAuthCredential::class => Storage::FAMILY_EXPIRES,
            RuntimeState::class => Storage::EXPIRES, AuditEvent::class => Storage::EXPIRES] as $class => $field
        ) {
            $result[$class] = (new DatabaseLock())->synchronized(
                $class === OAuthCredential::class ? 'oauth' : 'retention',
                fn (): int => $this->remove($class, $field, $limit),
            );
        }
        return $result;
    }

    /** Family deadlines, not short access expiry, bound credential retention. */
    private function remove(string $class, string $field, int $limit): int
    {
        $count = 0;
        foreach ($class::get()->filter($field . ':LessThanOrEqual', time())->sort('ID')->limit($limit) as $record) {
            $key = $record instanceof RuntimeState ? 'state:' . $record->Digest
                : 'retention-record:' . $class . ':' . $record->ID;
            $count += (new DatabaseLock())->synchronized($key, fn (): int => (new Transaction())->run(
                fn (): int => $this->deleteCurrent($record->baseTable(), $class, $field, $record->ID),
            ));
        }
        return $count;
    }

    /** Reloading under a row lock avoids deleting a record whose expiry was concurrently renewed. */
    private function deleteCurrent(string $table, string $class, string $field, int $id): int
    {
        DB::prepared_query('SELECT "ID" FROM "' . $table . '" WHERE "ID" = ? FOR UPDATE', [$id]);
        $record = $class::get()->byID($id);
        if ($record === null || $record->getField($field) > time()) {
            return 0;
        }
        $record->delete();
        return 1;
    }
}
