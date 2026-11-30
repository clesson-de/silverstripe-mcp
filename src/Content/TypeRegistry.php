<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\Service\ServerConfiguration;
use InvalidArgumentException;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;

/**
 * Resolves explicit content aliases, never arbitrary client-supplied PHP classes.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final class TypeRegistry
{
    /** Returns a registered content descriptor with validated safe model identity. */
    public function get(string $alias): array
    {
        $descriptor = ServerConfiguration::config()->get(Configuration::TYPES)[$alias] ?? null;
        if (!is_array($descriptor)) {
            throw new ContentException('The requested content type is not available.');
        }
        $class = $descriptor[Exposure::MODEL] ?? null;
        if (!is_string($class) || !is_subclass_of($class, DataObject::class) || $this->forbidden($class)) {
            throw new InvalidArgumentException('MCP content registration refers to a forbidden or invalid model.');
        }
        if (!is_array($descriptor[Exposure::FIELDS] ?? null) || $descriptor[Exposure::FIELDS] === []) {
            throw new InvalidArgumentException('MCP types require explicit field descriptors.');
        }
        return $descriptor + [Exposure::ALIAS => $alias, Exposure::IMMEDIATE_WRITES => false];
    }

    /** Exposes configured aliases only after resolving each descriptor's policy. */
    public function aliases(): array
    {
        return array_keys(ServerConfiguration::config()->get(Configuration::TYPES));
    }

    /** Returns the sole explicit locale adapter, or the strict single-language default. */
    public function locale(): LocaleContext
    {
        $class = ServerConfiguration::config()->get(Configuration::LOCALE_PROVIDER);
        if ($class === null) {
            return new SingleLanguageContext();
        }
        $provider = Injector::inst()->get($class);
        if (!$provider instanceof LocaleContext) {
            throw new InvalidArgumentException('The MCP locale provider must implement LocaleContext.');
        }
        return $provider;
    }

    /** Core/system and security models are never generic editorial content. */
    private function forbidden(string $class): bool
    {
        $forbidden = [Member::class, Group::class, OAuthCredential::class, RuntimeState::class, AuditEvent::class];
        foreach ($forbidden as $base) {
            if (is_a($class, $base, true)) {
                return true;
            }
        }
        return str_starts_with($class, 'SilverStripe\\Security\\')
            || str_starts_with($class, 'SilverStripe\\SiteConfig\\');
    }
}
