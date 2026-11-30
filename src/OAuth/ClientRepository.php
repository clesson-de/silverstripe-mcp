<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\ClientOption;
use Clesson\MCP\Service\ServerConfiguration;
use InvalidArgumentException;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;

/**
 * Resolves only administrator-configured clients; dynamic registration is absent.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class ClientRepository implements ClientRepositoryInterface
{
    /** Returns a validated, enabled configured client or denies discovery. */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $definition = ServerConfiguration::config()->get(Configuration::CLIENTS)[$clientIdentifier] ?? null;
        if (!is_array($definition) || ($definition[ClientOption::ENABLED] ?? false) !== true) {
            return null;
        }
        $this->validate($clientIdentifier, $definition);
        return new Client(
            $clientIdentifier,
            $definition[ClientOption::NAME],
            $definition[ClientOption::REDIRECTS],
            isset($definition[ClientOption::SECRET]),
            $definition[ClientOption::SCOPES]
        );
    }

    /** Requires confidential-client secret verification and a supported grant. */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->getClientEntity($clientIdentifier);
        if ($client === null || !$client->supportsGrantType($grantType ?? '')) {
            return false;
        }
        if (!$client->isConfidential()) {
            return $clientSecret === null || $clientSecret === '';
        }
        $hash = ServerConfiguration::config()->get(Configuration::CLIENTS)[$clientIdentifier][ClientOption::SECRET];
        return $clientSecret !== null && password_verify($clientSecret, $hash);
    }

    /** Rejects incomplete or overly permissive client registrations at configuration time. */
    private function validate(string $identifier, array $definition): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $identifier) !== 1 || empty($definition[ClientOption::NAME])) {
            throw new InvalidArgumentException('OAuth clients require a stable identifier and display name.');
        }
        if (!is_array($definition[ClientOption::REDIRECTS] ?? null) || $definition[ClientOption::REDIRECTS] === []) {
            throw new InvalidArgumentException('OAuth clients require exact registered redirect URIs.');
        }
        foreach ($definition[ClientOption::REDIRECTS] as $uri) {
            $this->validateRedirect($uri);
        }
        if (
            !is_array($definition[ClientOption::SCOPES] ?? null)
            || array_diff($definition[ClientOption::SCOPES], array_keys(Access::permissions()))
        ) {
            throw new InvalidArgumentException('OAuth clients require an explicit supported scope allowlist.');
        }
    }

    /** Allows HTTPS and loopback development URLs, never wildcards or embedded secrets. */
    private function validateRedirect(mixed $uri): void
    {
        if (!is_string($uri) || str_contains($uri, '*') || parse_url($uri, PHP_URL_USER) !== null) {
            throw new InvalidArgumentException('Redirect URIs must be exact URLs without credentials or wildcards.');
        }
        new ProtectedResourceMetadata($uri, ['https://validation.example.test']);
    }
}
