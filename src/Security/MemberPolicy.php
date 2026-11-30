<?php

declare(strict_types=1);

namespace Clesson\MCP\Security;

use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * Rechecks native account restrictions instead of treating old OAuth consent as permanent access.
 *
 * @package Clesson\MCP
 * @subpackage Security
 */
final class MemberPolicy
{
    /** Native lockout, password expiry and CMS access remain effective for OAuth credentials. */
    public function eligible(Member $member): bool
    {
        return !$member->isLockedOut() && !$member->isPasswordExpired()
            && Permission::check('CMS_ACCESS', 'any', $member);
    }

    /** Password or salt changes invalidate earlier consent without storing those values. */
    public function stamp(Member $member): string
    {
        return hash('sha256', json_encode([$member->Password, $member->Salt], JSON_THROW_ON_ERROR));
    }
}
