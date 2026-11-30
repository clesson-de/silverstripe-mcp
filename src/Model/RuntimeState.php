<?php

declare(strict_types=1);

namespace Clesson\MCP\Model;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Helper\ModelLabels;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;

/**
 * Stores expiring shared counters and idempotency results, not client instructions.
 *
 * @property string $Digest
 * @property string $Payload
 * @property int $ExpiresAt
 * @package Clesson\MCP
 * @subpackage Models
 */
class RuntimeState extends DataObject
{
    private static string $table_name = 'MCP_RuntimeState';
    private static string $default_sort = 'Created DESC';
    private static string $general_search_field = Storage::DIGEST;
    private static array $db = [
        Storage::DIGEST => 'Varchar(64)',
        Storage::PAYLOAD => 'Text',
        Storage::EXPIRES => 'Int',
    ];
    private static array $indexes = ['DigestUnique' => ['type' => 'unique', 'columns' => [Storage::DIGEST]]];

    /** Prevents unusable state entries and non-expiring cache records. */
    public function validate(): ValidationResult
    {
        $result = parent::validate();
        if (preg_match('/^[a-f0-9]{64}$/D', $this->Digest) !== 1 || $this->ExpiresAt <= 0) {
            $result->addError(_t(__CLASS__ . '.INVALID_STATE', 'A valid state digest and expiration are required.'));
        }
        return $result;
    }

    /** Labels are translated even though internal state is not an editorial model. */
    public function fieldLabels($includerelations = true): array
    {
        return (new ModelLabels())->apply(parent::fieldLabels($includerelations));
    }

    /** No implicit persistent lifetime is assigned. */
    public function populateDefaults(): void
    {
        parent::populateDefaults();
    }

    /** Internal payloads cannot be edited through CMS scaffolding. */
    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        return $fields->makeReadonly();
    }

    /** Only administrators may inspect internal runtime metadata. */
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /** Runtime state is generated only by the service layer. */
    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }

    /** Counter and idempotency integrity forbid direct editing. */
    public function canEdit($member = null): bool
    {
        return false;
    }

    /** Only the bounded cleanup service removes expired records. */
    public function canDelete($member = null): bool
    {
        return false;
    }
}
