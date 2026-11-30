<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Exception\RateLimitException;
use Clesson\MCP\Model\RuntimeState;

/**
 * Maintains atomic expiring state across web workers through database locks.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class RuntimeStore
{
    /** Reads only unexpired state; absence is a cache miss, not an infrastructure fallback. */
    public function get(string $key): ?array
    {
        $record = RuntimeState::get()->filter(Storage::DIGEST, hash('sha256', $key))->first();
        if ($record === null || $record->ExpiresAt <= time()) {
            return null;
        }
        return json_decode($record->Payload, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Caller must hold the corresponding lock when implementing read-modify-write. */
    public function set(string $key, array $payload, int $expires): void
    {
        $digest = hash('sha256', $key);
        (new DatabaseLock())->synchronized('state:' . $digest, fn () => $this->persist($digest, $payload, $expires));
    }

    /** Shares its per-digest lock with retention so expired entries cannot resurrect stale IDs. */
    private function persist(string $digest, array $payload, int $expires): void
    {
        $record = RuntimeState::get()->filter(Storage::DIGEST, $digest)->first()
            ?? RuntimeState::create([Storage::DIGEST => $digest]);
        $record->Payload = json_encode($payload, JSON_THROW_ON_ERROR);
        $record->ExpiresAt = $expires;
        $record->write();
    }

    /** Counts requests in a fixed shared one-minute bucket. */
    public function limit(string $principal, int $maximum): void
    {
        $bucket = 'rate:' . $principal . ':' . intdiv(time(), 60);
        (new DatabaseLock())->synchronized($bucket, function () use ($bucket, $maximum): void {
            $count = ($this->get($bucket)['count'] ?? 0) + 1;
            if ($count > $maximum) {
                throw new RateLimitException('MCP request limit exceeded.');
            }
            $this->set($bucket, ['count' => $count], (intdiv(time(), 60) + 2) * 60);
        });
    }
}
