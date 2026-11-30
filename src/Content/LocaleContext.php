<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Defines the optional localisation adapter boundary without depending on Fluent.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
interface LocaleContext
{
    /** Executes inside an isolated explicitly selected locale and restores state. */
    public function run(?string $locale, callable $callback): mixed;

    /** Reports persisted translation existence and fallback provenance. */
    public function describe(DataObject $record, ?string $locale, ?array $fields = null): array;

    /** Validates whether a localised record may be read or written in this context. */
    public function validate(DataObject $record, ?string $locale, bool $write): void;

    /** Prevents accidental shared-field mutations while editing one language. */
    public function validateFields(DataObject $record, array $fields, ?string $locale): void;

    /** Returns the locale explicitly active inside a request context. */
    public function current(): ?string;

    /** Prevents a localized owner's relationship from mutating shared content in other languages. */
    public function validateOwnership(DataObject $owner, string $relation, int $relatedId, bool $write): void;

    /** Supplies persisted target-language state exclusively for keyed optimistic-concurrency revisions. */
    public function revisionState(DataObject $record, ?string $locale): array;

    /** Discovers only configured locales accessible to the explicit authenticated Member. */
    public function locales(Member $member): array;
}
