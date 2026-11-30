<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\OAuth\ClientRepository;
use Clesson\MCP\OAuth\CredentialStore;
use Clesson\MCP\OAuth\RequestPolicy;
use Clesson\MCP\OAuth\ScopeRepository;
use Clesson\MCP\OAuth\TokenRepository;
use DateInterval;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use RuntimeException;
use SilverStripe\Core\Environment;

/**
 * Constructs a per-request League server from protected deployment key material.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class OAuthServer
{
    /** Returns one identity used for discovery, issuance and validation. */
    public function identity(): ResourceIdentity
    {
        return new ResourceIdentity(
            ServerConfiguration::config()->get(Configuration::RESOURCE),
            ServerConfiguration::config()->get(Configuration::ISSUER),
        );
    }

    /** Loads a key from an explicitly configured file outside the public directory. */
    public function key(string $variable): CryptKey
    {
        $path = Environment::getEnv($variable);
        $resolved = is_string($path) ? realpath($path) : false;
        $public = realpath(PUBLIC_PATH);
        if (
            $resolved === false || !is_file($resolved) || !is_readable($resolved)
            || ($public !== false && str_starts_with($resolved, $public . DIRECTORY_SEPARATOR))
        ) {
            throw new RuntimeException('A readable protected OAuth key file is required: ' . $variable);
        }
        $permissions = fileperms($resolved);
        if ($permissions === false || ($permissions & 0077) !== 0) {
            throw new RuntimeException('OAuth key files require owner-only permissions.');
        }
        return new CryptKey('file://' . $resolved);
    }

    /** Creates fresh repository context for a single issuance/exchange operation. */
    public function repositories(): TokenRepository
    {
        return new TokenRepository($this->identity(), $this->keyId(), new CredentialStore());
    }

    /** The configured key ID supports resource-server signature lookup and rotation. */
    public function keyId(): string
    {
        $identifier = Environment::getEnv('MCP_SIGNING_KEY_ID');
        if (!is_string($identifier) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $identifier) !== 1) {
            throw new RuntimeException('MCP_SIGNING_KEY_ID is required.');
        }
        return $identifier;
    }

    /** Builds only authorization-code and refresh grants; no password shortcuts. */
    public function build(TokenRepository $repository): AuthorizationServer
    {
        $server = new AuthorizationServer(
            new ClientRepository(),
            $repository,
            new ScopeRepository(),
            $this->key('MCP_PRIVATE_KEY_PATH'),
            $this->encryptionKey()
        );
        $code = new AuthCodeGrant($repository, $repository, new DateInterval('PT2M'));
        $code->setRefreshTokenTTL(new DateInterval('P7D'));
        $refresh = new RefreshTokenGrant($repository);
        $refresh->setRefreshTokenTTL(new DateInterval('P7D'));
        $server->enableGrantType($code, new DateInterval('PT10M'));
        $server->enableGrantType($refresh, new DateInterval('PT10M'));
        return $server;
    }

    /** Returns MCP-specific pre-grant restrictions for the configured resource. */
    public function policy(): RequestPolicy
    {
        return new RequestPolicy($this->identity());
    }

    /** Loads the library's encryption key without persistence or diagnostic disclosure. */
    public function encryptionKey(): string
    {
        $encoded = Environment::getEnv('MCP_ENCRYPTION_KEY');
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($key === false || strlen($key) < 32) {
            throw new RuntimeException('MCP_ENCRYPTION_KEY must contain at least 32 base64-encoded random bytes.');
        }
        return $key;
    }
}
