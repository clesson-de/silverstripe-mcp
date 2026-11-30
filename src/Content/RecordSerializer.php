<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Exposure;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBBoolean;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Service\OAuthServer;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

/**
 * Produces allowlisted field snapshots and opaque persisted-state revision hashes.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class RecordSerializer
{
    /** Revision covers all persisted fields and translation metadata, not only edited inputs. */
    public function revision(DataObject $record, ?string $locale): string
    {
        $state = [];
        foreach (DataObject::getSchema()->databaseFields(get_class($record)) as $field => $definition) {
            $state[$field] = $record->getField($field);
        }
        ksort($state);
        return hash_hmac('sha256', json_encode(
            [$state, $locale, (new TypeRegistry())->locale()->revisionState($record, $locale)],
            JSON_THROW_ON_ERROR
        ), (new OAuthServer())->encryptionKey());
    }

    /** No relations, computed getters or unregistered database fields are serialized. */
    public function snapshot(DataObject $record, array $descriptor, ?string $locale): array
    {
        $values = $this->values($record, $descriptor, $locale);
        return [
            'type' => $descriptor[Exposure::ALIAS], 'id' => $record->ID, 'values' => $values,
            'stage' => $record->hasExtension(Versioned::class) ? 'draft' : 'immediate',
            'revision' => $this->revision($record, $locale),
        ] + (new TypeRegistry())->locale()->describe($record, $locale, array_keys($values));
    }

    /** Projects readable scalar fields only after independent reference visibility checks. */
    private function values(DataObject $record, array $descriptor, ?string $locale): array
    {
        $values = [];
        $references = new ReferencePolicy();
        foreach ($descriptor[Exposure::FIELDS] as $field => $schema) {
            if (($schema[Exposure::READABLE] ?? false) === true && $record->hasDatabaseField($field)) {
                if (
                    $references->applies($record, $field, $schema)
                    && !$this->referenceVisible($record, $field, $schema, $locale)
                ) {
                    continue;
                }
                $values[$field] = $this->value($record, $field);
            }
        }
        return $values;
    }

    /** Database Boolean columns are native integers but must remain JSON booleans on the wire. */
    private function value(DataObject $record, string $field): mixed
    {
        $value = $record->getField($field);
        return $value !== null && $record->dbObject($field) instanceof DBBoolean ? (bool) $value : $value;
    }

    /** Omitted references do not disclose IDs of content outside current access. */
    private function referenceVisible(DataObject $record, string $field, array $schema, ?string $locale): bool
    {
        try {
            (new ReferencePolicy())->check(
                $record,
                $field,
                $schema,
                $record->getField($field),
                Security::getCurrentUser(),
                $locale
            );
            return true;
        } catch (ContentException $exception) {
            return false;
        }
    }
}
