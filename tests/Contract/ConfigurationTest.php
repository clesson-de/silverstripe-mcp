<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Contract;

use Clesson\MCP\Service\ServerConfiguration;
use PHPUnit\Framework\TestCase;
use SilverStripe\Config\Collections\MemoryConfigCollection;
use SilverStripe\Config\Transformer\YamlTransformer;
use Symfony\Component\Finder\Finder;

/**
 * Checks configuration through Silverstripe's multi-document YAML parser.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class ConfigurationTest extends TestCase
{
    /** Installation cannot expose content or clients through default configuration. */
    public function testModuleConfigurationStartsClosed(): void
    {
        $directory = dirname(__DIR__, 2) . '/_config';
        $finder = (new Finder())->files()->name('*.yml')->in($directory);
        $collection = new MemoryConfigCollection();
        (new YamlTransformer($directory, $finder))->transform($collection);
        self::assertFalse($collection->get(ServerConfiguration::class, 'enabled'));
        self::assertSame('', $collection->get(ServerConfiguration::class, 'resource'));
        self::assertSame('', $collection->get(ServerConfiguration::class, 'issuer'));
        self::assertSame([], $collection->get(ServerConfiguration::class, 'types'));
        self::assertSame([], $collection->get(ServerConfiguration::class, 'clients'));
    }
}
