<?php

declare(strict_types=1);

namespace Clesson\MCP\OAuth;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Security\MemberPolicy;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * Intersects consent scopes with client exposure and current Member permissions.
 *
 * @package Clesson\MCP
 * @subpackage OAuth
 */
final class ScopeRepository implements ScopeRepositoryInterface
{
    /** Unknown scopes never become server capabilities. */
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return isset(Access::permissions()[$identifier]) ? new Scope($identifier) : null;
    }

    /** Current permissions are checked again at each issuance and refresh. */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        $member = Member::get()->byID((int) $userIdentifier);
        if ($member === null || !$clientEntity instanceof Client) {
            throw OAuthServerException::accessDenied('An eligible CMS Member is required.');
        }
        foreach ($scopes as $scope) {
            $this->authorize($scope->getIdentifier(), $clientEntity, $member);
        }
        return $scopes;
    }

    /** Denies rather than silently granting or stripping a requested permission. */
    public function authorize(string $scope, Client $client, Member $member): void
    {
        $permission = Access::permissions()[$scope] ?? null;
        if (
            $permission === null || !in_array($scope, $client->scopes, true)
            || !(new MemberPolicy())->eligible($member)
            || !Permission::check($permission, 'any', $member)
        ) {
            throw OAuthServerException::invalidScope($scope);
        }
    }
}
