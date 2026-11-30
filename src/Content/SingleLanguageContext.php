<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Exception\ContentException;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Rejects locale inputs when no explicit localisation integration is configured.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class SingleLanguageContext implements LocaleContext
{
    /** Never silently ignores a locale when Fluent is absent or disabled. */
    public function run(?string $locale, callable $callback): mixed
    {
        if ($locale !== null) {
            throw new ContentException('Locale arguments require a configured localisation adapter.');
        }
        return $callback();
    }

    /** Single-language records have no fallback provenance. */
    public function describe(DataObject $record, ?string $locale, ?array $fields = null): array
    {
        return ['locale' => null, 'translation_exists' => null, 'fallback' => null];
    }

    /** No additional localisation rule applies after the locale was rejected. */
    public function validate(DataObject $record, ?string $locale, bool $write): void
    {
        if ($locale !== null) {
            throw new ContentException('Localisation is not enabled.');
        }
        if ($record->hasExtension('TractorCow\\Fluent\\Extension\\FluentExtension')) {
            throw new ContentException('Localised models require the Fluent adapter even without a locale argument.');
        }
    }

    /** All field constraints are handled by the common policy in single-language mode. */
    public function validateFields(DataObject $record, array $fields, ?string $locale): void
    {
        $this->validate($record, $locale, true);
    }

    /** No locale is active without a configured language adapter. */
    public function current(): ?string
    {
        return null;
    }

    /** Shared-language ownership is validated by the relevant model adapter. */
    public function validateOwnership(DataObject $owner, string $relation, int $relatedId, bool $write): void
    {
    }

    /** The base persisted record already contains single-language revision state. */
    public function revisionState(DataObject $record, ?string $locale): array
    {
        return [];
    }

    /** Single-language installations never advertise unsupported locale arguments. */
    public function locales(Member $member): array
    {
        return [];
    }
}
