<?php

declare(strict_types=1);

namespace Clesson\MCP\Helper;

use Clesson\MCP\Constant\Storage;

/**
 * Keeps shared internal metadata and timestamp labels consistent across models.
 *
 * @package Clesson\MCP
 * @subpackage Helper
 */
final class ModelLabels
{
    /** Uses stable uppercase snake-case keys, including acronym and timestamp fields. */
    public function apply(array $labels): array
    {
        $labels = array_replace($labels, Storage::fields());
        foreach ($this->fields() as $field => [$key, $fallback]) {
            $labels[$field] = _t('Clesson\MCP\Common.' . $key, $fallback);
        }
        return $labels;
    }

    /** Framework timestamps share one module-level translation namespace. */
    private function fields(): array
    {
        return [
            'ID' => ['ID', 'ID'], 'Created' => ['CREATED', 'Created'], 'LastEdited' => ['LAST_EDITED', 'Last edited'],
        ];
    }
}
