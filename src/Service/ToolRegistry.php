<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Content\RequestContext as ContentContext;
use InvalidArgumentException;
use Mcp\Server\Builder;
use Mcp\Server\RequestContext;
use RuntimeException;

/**
 * Registers provider operations behind compulsory identity, limits, context and audit gates.
 *
 * @package Clesson\MCP
 * @subpackage Service
 */
final class ToolRegistry
{
    /** Tracks declared scopes per name so providers cannot replace an existing tool. */
    private array $names = [];

    /** Does not expose the raw SDK builder to providers. */
    public function __construct(private readonly Builder $builder)
    {
    }

    /** Provider arguments remain a strict object with a documented schema. */
    public function add(string $name, string $scope, callable $handler, array $schema): void
    {
        if (
            preg_match('/^ext_[a-z0-9_]{1,80}$/D', $name) !== 1 || isset($this->names[$name])
            || !in_array($scope, [Access::READ, Access::CREATE, Access::UPDATE], true)
        ) {
            throw new InvalidArgumentException('Provider tool names must be unique and declare one supported scope.');
        }
        $this->names[$name] = $scope;
        $this->builder->addTool(
            fn (array $arguments, RequestContext $context, ?string $locale = null): array
                => $this->invoke($name, $scope, $handler, $arguments, $context, $locale),
            name: $name,
            inputSchema: $this->schema($schema),
        );
    }

    /** Supplies the same provider requirements to HTTP step-up and operation authorization. */
    public function scopes(): array
    {
        return array_map(static fn (string $scope): array => [$scope], $this->names);
    }

    /** Every provider mutation is atomic and serialized alongside native MCP writes. */
    private function invoke(
        string $name,
        string $scope,
        callable $handler,
        array $arguments,
        RequestContext $sdk,
        ?string $locale
    ): array {
        $token = $sdk->getAccessToken() ?? throw new RuntimeException('Authenticated request context is required.');
        $context = new ContentContext($token);
        $operation = fn (): array => $this->execute($name, $handler, $arguments, $context, $locale);
        return (new ToolResult())->run(fn (): array =>
            $context->run($scope, $locale, fn (): array => $this->runOperation($scope, $operation)));
    }

    /** Provider callbacks share the core transaction and mutation lock only when they may write. */
    private function runOperation(string $scope, callable $operation): array
    {
        return $scope === Access::READ ? $operation() : (new DatabaseLock())->synchronized(
            'mutations',
            fn (): array => (new Transaction())->run($operation),
        );
    }

    /** Audit metadata is controlled centrally rather than supplied by extension arguments. */
    private function execute(
        string $name,
        callable $handler,
        array $arguments,
        ContentContext $context,
        ?string $locale
    ): array {
        $result = (new ResultBudget())->check(
            (new WireResult())->project($handler($arguments, $context, $locale))
        );
        (new AuditWriter())->write($name, 'completed', [
            'member' => (int) $context->token->getSubject(),
            'client' => $context->token->getClientId(), 'locale' => $locale,
        ]);
        return $result;
    }

    /** Extensions cannot expose transport context parameters in their public input. */
    private function schema(array $schema): array
    {
        if (($schema['type'] ?? null) !== 'object' || ($schema['additionalProperties'] ?? null) !== false) {
            throw new InvalidArgumentException('Provider arguments require a strict object schema.');
        }
        if (($schema['properties'] ?? null) === []) {
            $schema['properties'] = (object) [];
        }
        return ['type' => 'object', 'required' => ['arguments'], 'additionalProperties' => false, 'properties' => [
            'arguments' => $schema, 'locale' => ['type' => ['string', 'null'], 'maxLength' => 10],
        ]];
    }
}
