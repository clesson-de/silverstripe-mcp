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
 * Persists minimal operation metadata without full content, tokens or headers.
 *
 * @property string $Correlation
 * @property string $Metadata
 * @property int $ExpiresAt
 * @package Clesson\MCP
 * @subpackage Models
 */
class AuditEvent extends DataObject
{
    private static string $table_name = 'MCP_AuditEvent';
    private static string $default_sort = 'Created DESC';
    private static string $general_search_field = Storage::CORRELATION;
    private static array $db = [
        Storage::CORRELATION => 'Varchar(32)',
        Storage::METADATA => 'Text',
        Storage::EXPIRES => 'Int',
    ];

    /** Requires correlation and a finite retention window. */
    public function validate(): ValidationResult
    {
        $result = parent::validate();
        if (preg_match('/^[a-f0-9]{32}$/D', $this->Correlation) !== 1 || !$this->Metadata || $this->ExpiresAt <= 0) {
            $result->addError(_t(__CLASS__ . '.INVALID_AUDIT', 'Correlation, metadata and retention are required.'));
        }
        return $result;
    }

    /** Audit labels use shared module translations. */
    public function fieldLabels($includerelations = true): array
    {
        return (new ModelLabels())->apply(parent::fieldLabels($includerelations));
    }

    /** The writer chooses retention explicitly. */
    public function populateDefaults(): void
    {
        parent::populateDefaults();
    }

    /** Audit records are immutable in the CMS. */
    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        return $fields->makeReadonly();
    }

    /** Site-wide audit metadata is visible only to administrators. */
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /** Only the mandatory service writer may create audit records. */
    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }

    /** Audit history cannot be changed editorially. */
    public function canEdit($member = null): bool
    {
        return false;
    }

    /** Retention cleanup is the only deletion path. */
    public function canDelete($member = null): bool
    {
        return false;
    }
}
