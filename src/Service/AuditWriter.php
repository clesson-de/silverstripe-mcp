<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\AuditEvent;

/**
 * Writes a restricted metadata projection; payload values never enter audit history.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class AuditWriter
{
    /** Database errors propagate so mandatory auditing cannot silently fail. */
    public function write(string $operation, string $outcome, array $context = []): string
    {
        $allowed = array_flip(['member', 'client', 'type', 'record', 'locale', 'stage', 'fields']);
        $metadata = array_intersect_key($context, $allowed);
        $metadata['operation'] = $operation;
        $metadata['outcome'] = $outcome;
        $correlation = bin2hex(random_bytes(16));
        AuditEvent::create([
            Storage::CORRELATION => $correlation, Storage::METADATA => json_encode($metadata, JSON_THROW_ON_ERROR),
            Storage::EXPIRES => time() + (int) ServerConfiguration::config()->get(Limit::AUDIT_RETENTION_DAYS) * 86400,
        ])->write();
        return $correlation;
    }
}
