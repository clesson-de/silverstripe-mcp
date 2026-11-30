<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Exposure;

/**
 * Preserves JSON object-shaped CMS maps without changing the internal PHP array API.
 *
 * @package Clesson\MCP
 * @subpackage Service
 */
final class WireResult
{
    /** Only standard CMS records/type descriptors are normalized; provider-specific lists stay lists. */
    public function project(array $value): array
    {
        if (isset($value['type'], $value['id'], $value['revision']) && isset($value['values'])) {
            $value['values'] = (object) $value['values'];
            if (isset($value['field_locales'])) {
                $value['field_locales'] = (object) $value['field_locales'];
            }
        }
        if (isset($value['type'], $value[Exposure::FIELDS], $value['create'], $value['update'])) {
            $value[Exposure::FIELDS] = (object) $value[Exposure::FIELDS];
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = $this->project($child);
            }
        }
        return $value;
    }
}
