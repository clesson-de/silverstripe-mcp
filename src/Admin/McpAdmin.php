<?php

declare(strict_types=1);

namespace Clesson\MCP\Admin;

use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Security\Permission;

/**
 * Exposes read-only operational metadata to native CMS administrators.
 *
 * @package Clesson\MCP
 * @subpackage Admin
 */
class McpAdmin extends ModelAdmin
{
    private static string $url_segment = 'mcp';
    private static string $menu_title = 'MCP access and audit';
    private static float $menu_priority = -0.5;
    private static string $menu_icon_class = 'font-icon-database';
    private static array $managed_models = [OAuthCredential::class, AuditEvent::class];

    /** Additional MCP content permissions never grant administration access. */
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }
}
