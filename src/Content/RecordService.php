<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Constant\Tool;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Service\DatabaseLock;
use Clesson\MCP\Service\RuntimeStore;
use Clesson\MCP\Service\ResultBudget;
use Clesson\MCP\Service\Transaction;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\DataList;
use SilverStripe\Versioned\Versioned;

/**
 * Implements allowlisted native reads and atomic Draft mutations behind one policy.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class RecordService
{
    /** Binds all operations to one transport-validated request identity. */
    public function __construct(private readonly RequestContext $context)
    {
    }

    /** Reads a registered record with current Member and Draft permissions. */
    public function get(string $type, int $id, ?string $locale = null): array
    {
        return $this->context->run(Access::READ, $locale, function () use ($type, $id, $locale): array {
            $descriptor = (new TypeRegistry())->get($type);
            $record = $this->load($descriptor, $id, $locale, false);
            $result = (new ResultBudget())->check((new RecordSerializer())->snapshot($record, $descriptor, $locale));
            $this->audit(Tool::GET, $descriptor, $record, $locale, []);
            return $result;
        });
    }

    /** Searches bounded candidates without exposing unauthorized totals or IDs. */
    public function list(
        string $type,
        int $limit = 50,
        ?string $cursor = null,
        array $filter = [],
        ?string $locale = null
    ): array {
        return $this->context->run(
            Access::READ,
            $locale,
            fn (): array => $this->listResult($type, $limit, $cursor, $filter, $locale),
        );
    }

    /** Candidate scanning and aggregate output checks share the authenticated locale context. */
    private function listResult(string $type, int $limit, ?string $cursor, array $filter, ?string $locale): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new ContentException('List limit must be between 1 and 100.');
        }
        $descriptor = (new TypeRegistry())->get($type);
        $query = $this->query($descriptor, $filter);
        $position = $this->position($type, $cursor, $filter, $locale);
        $records = $query->filter('ID:GreaterThan', $position)->sort('ID')->limit(500);
        $result = $this->scan($records, $descriptor, $limit, $locale, $position);
        $payload = (new ResultBudget())->check(['records' => $result['records'], 'cursor' => $result['more']
            ? $this->cursor($type, $position, $filter, $locale) : null]);
        $this->audit(Tool::LIST, $descriptor, null, $locale, []);
        return $payload;
    }

    /** Creates one record with payload-bound retry protection and mandatory audit. */
    public function create(
        string $type,
        array $values,
        string $idempotencyKey,
        array $placement = [],
        ?string $locale = null
    ): array {
        $operation = function () use ($type, $values, $idempotencyKey, $placement, $locale): array {
            if (preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $idempotencyKey) !== 1) {
                throw new ContentException('A 16-100 character idempotency key is required.');
            }
            return (new DatabaseLock())->synchronized('mutations', fn (): array => (new Transaction())->run(
                fn (): array => (new ResultBudget())->check(
                    $this->createOnce($type, $values, $idempotencyKey, $placement, $locale)
                ),
            ));
        };
        return $this->context->run(Access::CREATE, $locale, $operation);
    }

    /** Updates require a persisted-state revision checked under a native row lock. */
    public function update(
        string $type,
        int $id,
        array $values,
        string $expectedRevision,
        ?string $locale = null
    ): array {
        return $this->context->run(Access::UPDATE, $locale, function () use (
            $type,
            $id,
            $values,
            $expectedRevision,
            $locale
        ): array {
            return (new DatabaseLock())->synchronized('mutations', fn (): array => (new Transaction())->run(
                fn (): array => (new ResultBudget())->check(
                    $this->updateLocked($type, $id, $values, $expectedRevision, $locale)
                ),
            ));
        });
    }

    /** Returns schemas only for classes creatable by or visible to the Member. */
    public function types(): array
    {
        return $this->context->run(Access::READ, null, function (): array {
            $types = [];
            foreach ((new TypeRegistry())->aliases() as $alias) {
                $descriptor = (new TypeRegistry())->get($alias);
                $record = $descriptor[Exposure::MODEL]::create();
                if ($record->canCreate($this->context->member()) || $record->canView($this->context->member())) {
                    $types[] = $this->typeProjection($descriptor, $record);
                }
            }
            $result = (new ResultBudget())->check(['types' => $types]);
            (new AuditWriter())->write(Tool::TYPES, 'completed', $this->auditContext());
            return $result;
        });
    }

    /** Field write flags never advertise a capability the current token cannot use. */
    private function typeProjection(array $descriptor, DataObject $record): array
    {
        $reviewed = ($descriptor[Exposure::REVIEWED_WRITES] ?? false) === true
            && ($record->hasExtension(Versioned::class) || $descriptor[Exposure::IMMEDIATE_WRITES]);
        $create = $reviewed && $this->context->allows(Access::CREATE) && $record->canCreate($this->context->member());
        $update = $reviewed && $this->context->allows(Access::UPDATE);
        return [
            'type' => $descriptor[Exposure::ALIAS],
            Exposure::FIELDS => $this->typeFields($descriptor, $record, $create || $update),
            'create' => $create, 'update' => $update,
        ];
    }

    /** Read/write flags include current token, model and locale policy rather than configuration alone. */
    private function typeFields(array $descriptor, DataObject $record, bool $writable): array
    {
        $fields = [];
        foreach ($descriptor[Exposure::FIELDS] as $field => $schema) {
            $schema[Exposure::WRITABLE] = ($schema[Exposure::WRITABLE] ?? false) === true
                && $writable && $this->localeFieldWritable($record, $field);
            if (($schema[Exposure::READABLE] ?? false) === true || $schema[Exposure::WRITABLE]) {
                $fields[$field] = $schema;
            }
        }
        return $fields;
    }

    /** Shared-language fields never advertise a write capability the locale policy always rejects. */
    private function localeFieldWritable(DataObject $record, string $field): bool
    {
        try {
            (new TypeRegistry())->locale()->validateFields($record, [$field], null);
            return true;
        } catch (ContentException $exception) {
            return false;
        }
    }

    /** Loads exact registered classes only, then checks record and locale policy. */
    private function load(array $descriptor, int $id, ?string $locale, bool $write): DataObject
    {
        $class = $descriptor[Exposure::MODEL];
        $record = $class::get()->filter('ClassName', $class)->byID($id);
        if ($record === null) {
            throw new ContentException('The requested record is not available for this operation.');
        }
        (new RecordPolicy())->check($record, $descriptor, $this->context->member(), $write);
        (new TypeRegistry())->locale()->validate($record, $locale, $write);
        return $record;
    }

    /** Repeated create keys cannot be used to replay a different payload. */
    private function createOnce(string $type, array $values, string $key, array $placement, ?string $locale): array
    {
        $descriptor = (new TypeRegistry())->get($type);
        $stateKey = 'create:' . $this->context->principal() . ':' . $type . ':' . $locale . ':' . $key;
        $digest = $this->payloadDigest($values, $placement);
        $saved = (new RuntimeStore())->get($stateKey);
        if ($saved !== null) {
            if ($saved['digest'] !== $digest) {
                throw new ContentException('The idempotency key belongs to a different payload.');
            }
            return $this->repeatCreate($descriptor, $saved, $locale);
        }
        $result = $this->insert($descriptor, $values, $placement, $locale);
        (new RuntimeStore())->set($stateKey, ['digest' => $digest, 'id' => $result['id']], time() + 86400);
        return $result;
    }

    /** Rechecks access before returning a previously saved creation result. */
    private function repeatCreate(array $descriptor, array $saved, ?string $locale): array
    {
        $record = $this->load($descriptor, $saved['id'], $locale, false);
        $this->audit('cms_record_create_retry', $descriptor, $record, $locale, []);
        return (new RecordSerializer())->snapshot($record, $descriptor, $locale);
    }

    /** JSON property ordering is not a distinct content mutation. */
    private function payloadDigest(array $values, array $placement): string
    {
        ksort($values);
        ksort($placement);
        return hash('sha256', json_encode([$values, $placement], JSON_THROW_ON_ERROR));
    }

    /** Native creation hooks receive verified placement before permission checks. */
    private function insert(array $descriptor, array $values, array $placement, ?string $locale): array
    {
        $record = $descriptor[Exposure::MODEL]::create();
        $policy = new RecordPolicy();
        $policy->adapter($descriptor)->create($record, $placement, $this->context->member());
        if (!$record->canCreate($this->context->member(), $placement)) {
            throw new ContentException('Creation of this content is not permitted.');
        }
        $policy->writeMode($record, $descriptor, true);
        (new TypeRegistry())->locale()->validate($record, $locale, true);
        (new TypeRegistry())->locale()->validateFields($record, array_keys($values), $locale);
        (new FieldPolicy())->apply($record, $descriptor, $values, $this->context->member(), true, $locale);
        return $this->save($record, $descriptor, $locale, array_keys($values), Tool::CREATE);
    }

    /** Locks the base database row before reading and comparing the current revision. */
    private function updateLocked(string $type, int $id, array $values, string $revision, ?string $locale): array
    {
        $descriptor = (new TypeRegistry())->get($type);
        $schema = DataObject::getSchema();
        $table = $schema->tableName($schema->baseDataClass($descriptor[Exposure::MODEL]));
        DB::prepared_query('SELECT "ID" FROM "' . $table . '" WHERE "ID" = ? FOR UPDATE', [$id]);
        $record = $this->load($descriptor, $id, $locale, true);
        if (!hash_equals((new RecordSerializer())->revision($record, $locale), $revision)) {
            throw new ContentException('Revision conflict: read the current record before retrying.');
        }
        (new TypeRegistry())->locale()->validateFields($record, array_keys($values), $locale);
        (new FieldPolicy())->apply($record, $descriptor, $values, $this->context->member(), false, $locale);
        return $this->save($record, $descriptor, $locale, array_keys($values), Tool::UPDATE);
    }

    /** Native hooks, persisted-policy checks and auditing precede the reloaded response projection. */
    private function save(
        DataObject $record,
        array $descriptor,
        ?string $locale,
        array $fields,
        string $operation
    ): array {
        $record->write();
        (new RecordPolicy())->check($record, $descriptor, $this->context->member(), true);
        $this->audit($operation, $descriptor, $record, $locale, $fields);
        return (new RecordSerializer())->snapshot(
            $this->load($descriptor, $record->ID, $locale, false),
            $descriptor,
            $locale
        );
    }

    /** Filters can reference explicitly approved database fields only. */
    private function query(array $descriptor, array $filter): DataList
    {
        $class = $descriptor[Exposure::MODEL];
        $query = $class::get()->filter('ClassName', $class);
        foreach ($filter as $field => $value) {
            if (($descriptor[Exposure::FIELDS][$field][Exposure::FILTERABLE] ?? false) !== true || !is_scalar($value)) {
                throw new ContentException('Only approved scalar filters are supported.');
            }
            $query = $query->filter($field, $value);
        }
        return $query;
    }

    /** Permission-denied candidates are omitted without leaking their IDs or counts. */
    private function scan(iterable $records, array $descriptor, int $limit, ?string $locale, int &$position): array
    {
        $result = [];
        $scanned = 0;
        foreach ($records as $record) {
            $scanned++;
            $position = $record->ID;
            if (!$this->readable($record, $descriptor, $locale)) {
                continue;
            }
            $result[] = (new RecordSerializer())->snapshot($record, $descriptor, $locale);
            if (count($result) === $limit) {
                break;
            }
        }
        return ['records' => $result, 'more' => $scanned === 500 || count($result) === $limit];
    }

    /** Normal list filtering omits content denied by record or locale permissions. */
    private function readable(DataObject $record, array $descriptor, ?string $locale): bool
    {
        try {
            (new RecordPolicy())->check($record, $descriptor, $this->context->member(), false);
            (new TypeRegistry())->locale()->validate($record, $locale, false);
            return true;
        } catch (ContentException $exception) {
            return false;
        }
    }

    /** Cursor contents stay server-side and are bound to the exact query and principal. */
    private function position(string $type, ?string $cursor, array $filter, ?string $locale): int
    {
        if ($cursor === null) {
            return 0;
        }
        $saved = (new RuntimeStore())->get('cursor:' . $cursor);
        if ($saved === null || $saved['query'] !== $this->queryIdentity($type, $filter, $locale)) {
            throw new ContentException('The list cursor is invalid or expired.');
        }
        return $saved['position'];
    }

    /** Opaque continuation avoids exposing IDs of filtered-out records. */
    private function cursor(string $type, int $position, array $filter, ?string $locale): string
    {
        $cursor = bin2hex(random_bytes(24));
        (new RuntimeStore())->set('cursor:' . $cursor, [
            'position' => $position, 'query' => $this->queryIdentity($type, $filter, $locale),
        ], time() + 600);
        return $cursor;
    }

    /** Prevents reuse of a cursor for another user, type, locale or filter. */
    private function queryIdentity(string $type, array $filter, ?string $locale): string
    {
        return hash('sha256', json_encode([$this->context->principal(), $type, $filter, $locale], JSON_THROW_ON_ERROR));
    }

    /** Writes mutation/read metadata without full content or OAuth credentials. */
    private function audit(
        string $operation,
        array $descriptor,
        ?DataObject $record,
        ?string $locale,
        array $fields
    ): void {
        (new AuditWriter())->write($operation, 'completed', [
            'type' => $descriptor[Exposure::ALIAS], 'record' => $record?->ID, 'locale' => $locale,
            'stage' => $record?->hasExtension(Versioned::class) ? 'draft' : 'immediate',
            'fields' => $fields,
        ] + $this->auditContext());
    }

    /** Identifies the request principal rather than any ambient CMS session user. */
    private function auditContext(): array
    {
        return [
            'member' => (int) $this->context->token->getSubject(),
            'client' => $this->context->token->getClientId(),
        ];
    }
}
