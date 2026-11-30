<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use RuntimeException;

/**
 * Carries a validated HTTP error at the outer transport boundary.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class TransportException extends RuntimeException
{
}
