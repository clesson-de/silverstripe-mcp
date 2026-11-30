<?php

declare(strict_types=1);

namespace Clesson\MCP\Service;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Constant\Tool;
use Clesson\MCP\Content\RecordService;
use Clesson\MCP\Content\TypeRegistry;
use Clesson\MCP\Content\RequestContext as ContentContext;
use Mcp\Server\Builder;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use RuntimeException;
use SilverStripe\Core\Injector\Injector;

/**
 * Registers explicit typed handlers instead of exposing discovered PHP methods.
 *
 * @package Clesson\MCP
 * @subpackage Services
 */
final class ToolServer
{
    /** Provider requirements captured while constructing this server's actual tool registry. */
    private array $providerScopes = [];

    /** Constructs a fresh stateless tool registry for the authenticated request. */
    public function build(): Server
    {
        $builder = Server::builder()->setServerInfo('Silverstripe CMS MCP', '0.1.0');
        $this->reads($builder);
        $this->writes($builder);
        $registry = new ToolRegistry($builder);
        foreach (ServerConfiguration::config()->get(Configuration::PROVIDERS) as $class) {
            $provider = Injector::inst()->get($class);
            if (!$provider instanceof ToolProvider) {
                throw new RuntimeException('MCP providers must implement ToolProvider.');
            }
            $provider->register($registry);
        }
        $this->providerScopes = $registry->scopes();
        return $builder->build();
    }

    /** Keeps initial access read-only and challenges each core/provider write for its own scope. */
    public function scopePolicy(): ScopePolicy
    {
        return new ScopePolicy(default: [Access::READ], tools: [
            Tool::CREATE => [Access::CREATE], Tool::UPDATE => [Access::UPDATE],
        ] + $this->providerScopes);
    }

    /** Registers read operations with native identity resolved from SDK request context. */
    private function reads(Builder $builder): void
    {
        $this->discovery($builder);
        $this->recordReads($builder);
    }

    /** Discovery reports current-principal schemas without granting execution capabilities. */
    private function discovery(Builder $builder): void
    {
        $builder->addTool(
            fn (RequestContext $context): array => $this->output(fn (): array => $this->records($context)->types()),
            name: Tool::TYPES,
            inputSchema: (new ToolSchema())->get(Tool::TYPES)
        );
        $builder->addTool(
            fn (RequestContext $context): array => $this->output(
                fn (): array => $this->records($context)->types() + $this->capabilities($context)
            ),
            name: Tool::CAPABILITIES,
            inputSchema: (new ToolSchema())->get(Tool::CAPABILITIES)
        );
    }

    /** Record reads never accept ambient or client-selected Member identities. */
    private function recordReads(Builder $builder): void
    {
        $builder->addTool(
            fn (string $type, int $id, RequestContext $context, ?string $locale = null): array
            => $this->output(fn (): array => $this->records($context)->get($type, $id, $locale)),
            name: Tool::GET,
            inputSchema: (new ToolSchema())->get(Tool::GET)
        );
        $builder->addTool(
            fn (string $type, RequestContext $context, int $limit = 50, ?string $cursor = null,
            array $filter = [], ?string $locale = null): array
            => $this->output(fn (): array => $this->records($context)->list($type, $limit, $cursor, $filter, $locale)),
            name: Tool::LIST,
            inputSchema: (new ToolSchema())->get(Tool::LIST)
        );
    }

    /** Creates and updates remain separate capabilities; no destructive tools exist. */
    private function writes(Builder $builder): void
    {
        $this->creation($builder);
        $this->updates($builder);
    }

    /** Creation is separately scoped and always requires a payload-bound retry key. */
    private function creation(Builder $builder): void
    {
        $builder->addTool(
            fn (string $type, array $values, string $idempotencyKey, RequestContext $context,
            array $placement = [], ?string $locale = null): array
            => $this->output(fn (): array =>
                $this->records($context)->create($type, $values, $idempotencyKey, $placement, $locale)),
            name: Tool::CREATE,
            inputSchema: (new ToolSchema())->get(Tool::CREATE)
        );
    }

    /** Existing records require revision-checked patches, never replacement or destructive operations. */
    private function updates(Builder $builder): void
    {
        $builder->addTool(
            fn (string $type, int $id, array $values, string $expectedRevision, RequestContext $context,
            ?string $locale = null): array
            => $this->output(fn (): array =>
                $this->records($context)->update($type, $id, $values, $expectedRevision, $locale)),
            name: Tool::UPDATE,
            inputSchema: (new ToolSchema())->get(Tool::UPDATE)
        );
    }

    /** Empty content/field maps still encode as JSON objects on the MCP wire. */
    private function output(callable $operation): array
    {
        return (new WireResult())->project((new ToolResult())->run(
            fn (): array => (new ResultBudget())->check($operation())
        ));
    }

    /** Handlers cannot accept a user-supplied Member or rely on an ambient CMS login. */
    private function records(RequestContext $context): RecordService
    {
        $token = $context->getAccessToken();
        if ($token === null) {
            throw new RuntimeException('Authenticated MCP request context is required.');
        }
        return new RecordService(new ContentContext($token));
    }

    /** Capability discovery reflects currently granted scopes and live Member/client permissions. */
    private function capabilities(RequestContext $context): array
    {
        $token = $context->getAccessToken() ?? throw new RuntimeException('Authenticated context is required.');
        $principal = new ContentContext($token);
        $operations = [];
        foreach ([Access::READ, Access::CREATE, Access::UPDATE] as $scope) {
            if ($principal->allows($scope)) {
                $operations[] = $scope;
            }
        }
        return ['scopes' => $operations, 'publishing' => false, 'deletion' => false,
            'locales' => (new TypeRegistry())->locale()->locales($principal->member())];
    }
}
