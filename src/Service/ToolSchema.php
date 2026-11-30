<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Tool;
use InvalidArgumentException;

/**
 * Defines strict MCP wire schemas independently of PHP's ambiguous array parameter type.
 *
 * @package Clesson\MCP
 * @subpackage Service
 */
final class ToolSchema
{
    /** Rejects undeclared transport parameters and preserves JSON object-shaped inputs. */
    public function get(string $name): array
    {
        [$required, $optional] = $this->parameters($name);
        $properties = [];
        foreach (array_merge($required, $optional) as $parameter) {
            $properties[$parameter] = $this->property($parameter);
        }
        return ['type' => 'object', 'required' => $required,
            'properties' => $properties === [] ? (object) [] : $properties, 'additionalProperties' => false];
    }

    /** Public tools have no identity, security context, publishing or deletion arguments. */
    private function parameters(string $name): array
    {
        return match ($name) {
            Tool::TYPES, Tool::CAPABILITIES => [[], []],
            Tool::GET => [['type', 'id'], ['locale']],
            Tool::LIST => [['type'], ['limit', 'cursor', 'filter', 'locale']],
            Tool::CREATE => [['type', 'values', 'idempotencyKey'], ['placement', 'locale']],
            Tool::UPDATE => [['type', 'id', 'values', 'expectedRevision'], ['locale']],
            default => throw new InvalidArgumentException('Unknown built-in MCP tool.'),
        };
    }

    /** All dynamic maps contain bounded scalars, never nested PHP object graphs. */
    private function property(string $name): array
    {
        return match ($name) {
            'id' => ['type' => 'integer', 'minimum' => 1],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            'locale', 'cursor' => ['type' => ['string', 'null'], 'maxLength' => $name === 'locale' ? 10 : 100],
            'type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
            'expectedRevision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'idempotencyKey' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{16,100}$'],
            'values', 'filter', 'placement' => ['type' => 'object', 'maxProperties' => 100,
                'additionalProperties' => ['type' => ['string', 'integer', 'number', 'boolean']]],
            default => throw new InvalidArgumentException('Unknown MCP tool parameter.'),
        };
    }
}
