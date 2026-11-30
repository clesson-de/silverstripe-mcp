<?php

declare(strict_types=1);

namespace Clesson\MCP\Security;

use Clesson\MCP\Constant\Access;
use SilverStripe\Security\PermissionProvider as NativePermissionProvider;

/**
 * Adds separately assignable MCP rights to Silverstripe's normal group permissions.
 *
 * @package Clesson\MCP
 * @subpackage Security
 */
final class PermissionProvider implements NativePermissionProvider
{
    /** Adds no automatic grants; administrators opt editors in explicitly. */
    public function providePermissions(): array
    {
        $permissions = [];
        foreach (Access::permissions() as $scope => $code) {
            $permissions[$code] = [
                'name' => Access::label($scope),
                'category' => _t(__CLASS__ . '.CATEGORY', 'MCP content access'),
            ];
        }
        return $permissions;
    }
}
