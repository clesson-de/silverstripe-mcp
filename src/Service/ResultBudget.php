<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Exception\ContentException;
use InvalidArgumentException;
use Mcp\Schema\Content\Content;
use Mcp\Schema\Enum\StructuredContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Formatter\ToolResultFormatter;

/**
 * Bounds complete SDK tool results before a mutation can commit.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class ResultBudget
{
    /** Returns unchanged internal values only after validating their actual wire representation. */
    public function check(array $result): array
    {
        $limit = ServerConfiguration::config()->get(Limit::RESULT_BYTES);
        if (!is_int($limit) || $limit < 1024) {
            throw new InvalidArgumentException('MCP tool result limits must be at least 1024 bytes.');
        }
        if (strlen($this->encode($result)) > $limit) {
            throw new ContentException(
                _t(
                    __CLASS__ . '.RESULT_TOO_LARGE',
                    'The tool result exceeds the configured output budget. '
                        . 'Request fewer records or reduce exposed fields.'
                )
            );
        }
        return $result;
    }

    /** Uses the SDK formatter, including JSON escaping and duplicate structured/text content. */
    private function encode(array $result): string
    {
        $wire = (new WireResult())->project($result);
        $structured = $wire;
        foreach ($wire as $item) {
            if ($item instanceof Content) {
                $structured = StructuredContent::Absent;
                break;
            }
        }
        $tool = new CallToolResult((new ToolResultFormatter())->format($wire), structuredContent: $structured);
        return json_encode($tool, JSON_THROW_ON_ERROR);
    }
}
