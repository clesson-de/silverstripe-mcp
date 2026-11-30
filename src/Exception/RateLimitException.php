<?php

declare(strict_types=1);

namespace Clesson\MCP\Exception;

use RuntimeException;

/**
 * Reports explicit backpressure without disguising it as a successful tool result.
 *
 * @package Clesson\MCP
 * @subpackage Exceptions
 */
final class RateLimitException extends RuntimeException
{
}
