<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Fixture;

use RuntimeException;
use SilverStripe\Core\Environment;

/**
 * Owns test-only key material and restores the surrounding deployment environment.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class EphemeralKeys
{
    private array $paths = [];
    private array $environment = [];

    /** Generates protected temporary keys without emitting their contents. */
    public function create(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Test RSA key generation failed.');
        }
        $public = openssl_pkey_get_details($key);
        if (!is_array($public)) {
            throw new RuntimeException('Test public-key extraction failed.');
        }
        $this->file('MCP_PRIVATE_KEY_PATH', $private);
        $this->file('MCP_PUBLIC_KEY_PATH', $public['key']);
        $this->set('MCP_SIGNING_KEY_ID', 'contract-key');
        $this->set('MCP_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
    }

    /** Removes only paths created by this fixture and restores prior variables. */
    public function restore(): void
    {
        foreach ($this->paths as $path) {
            unlink($path);
        }
        foreach ($this->environment as $name => $value) {
            Environment::setEnv($name, $value);
        }
        $this->paths = [];
        $this->environment = [];
    }

    /** Private and public fixture key files both use restrictive permissions. */
    private function file(string $name, string $contents): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp-test-key-');
        if ($path === false || file_put_contents($path, $contents) === false || !chmod($path, 0600)) {
            throw new RuntimeException('Cannot create a protected test key file.');
        }
        $this->paths[] = $path;
        $this->set($name, $path);
    }

    /** Environment overrides are limited to the fixture's lifetime. */
    private function set(string $name, string $value): void
    {
        $this->environment[$name] = Environment::getEnv($name);
        Environment::setEnv($name, $value);
    }
}
