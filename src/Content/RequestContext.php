<?php

declare(strict_types=1);

namespace Clesson\MCP\Content;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\Limit;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\OAuth\Client;
use Clesson\MCP\OAuth\ClientRepository;
use Clesson\MCP\OAuth\ScopeRepository;
use Clesson\MCP\Service\RuntimeStore;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Service\AuditWriter;
use Mcp\Server\Authorization\AccessToken;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use Throwable;
use League\OAuth2\Server\Exception\OAuthServerException;
use Clesson\MCP\Exception\RateLimitException;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use RuntimeException;

/**
 * Carries validated token identity and isolates current Member and Draft state.
 *
 * @package Clesson\MCP
 * @subpackage Content
 */
final readonly class RequestContext
{
    /** Receives only a token validated at the transport boundary. */
    public function __construct(public AccessToken $token)
    {
    }

    /** Resolves the current Member without retaining permissions across requests. */
    public function member(): Member
    {
        $member = Member::get()->byID((int) $this->token->getSubject());
        if ($member === null) {
            throw new ContentException('The authenticated Member is no longer available.');
        }
        return $member;
    }

    /** Checks token scopes, client scope policy and live Silverstripe permission codes. */
    public function authorize(string $scope): void
    {
        $client = (new ClientRepository())->getClientEntity($this->token->getClientId() ?? '');
        if (!$this->token->hasScope($scope) || !$client instanceof Client) {
            throw new ContentException('This operation is outside the granted access.');
        }
        try {
            (new ScopeRepository())->authorize($scope, $client, $this->member());
        } catch (OAuthServerException $exception) {
            throw new ContentException(
                'This operation is outside the current Member or client permissions.',
                0,
                $exception
            );
        }
    }

    /** Discovery can project permissions without treating a normal capability absence as an error. */
    public function allows(string $scope): bool
    {
        try {
            $this->authorize($scope);
            return true;
        } catch (ContentException $exception) {
            return false;
        }
    }

    /** Native permission hooks see the token Member, never an ambient administrator. */
    public function run(string $scope, ?string $locale, callable $callback): mixed
    {
        $previous = Security::getCurrentUser();
        $mode = Versioned::get_reading_mode();
        try {
            $this->authorize($scope);
            $this->limits($scope);
            Security::setCurrentUser($this->member());
            Versioned::set_stage(Versioned::DRAFT);
            return (new TypeRegistry())->locale()->run($locale, $callback);
        } catch (Throwable $exception) {
            $this->failure($exception, $scope, $locale);
        } finally {
            Security::setCurrentUser($previous);
            Versioned::set_reading_mode($mode);
        }
    }

    /** Infrastructure and model-hook diagnostics never become raw MCP tool error messages. */
    private function failure(Throwable $exception, string $scope, ?string $locale): never
    {
        $correlation = $this->auditFailure($exception, $scope, $locale);
        if ($exception instanceof ContentException || $exception instanceof RateLimitException) {
            throw $exception;
        }
        throw new RuntimeException('MCP operation failed. Audit correlation: ' . $correlation, 0, $exception);
    }

    /** Mandatory failure auditing reports its own outage without exposing operational diagnostics. */
    private function auditFailure(Throwable $exception, string $scope, ?string $locale): string
    {
        try {
            $outcome = $exception instanceof ContentException ? 'denied' : 'failed';
            return (new AuditWriter())->write($scope, $outcome, [
                'member' => (int) $this->token->getSubject(),
                'client' => $this->token->getClientId(), 'locale' => $locale,
            ]);
        } catch (Throwable $auditFailure) {
            Injector::inst()->get(LoggerInterface::class)->error(
                'MCP auditing failed; operation rejected.',
                ['exception_class' => get_class($exception), 'audit_exception_class' => get_class($auditFailure)]
            );
            throw new RuntimeException('MCP audit storage is unavailable.', 0, $auditFailure);
        }
    }

    /** Provides a stable rate/idempotency scope without bearer-token persistence. */
    public function principal(): string
    {
        return hash('sha256', $this->token->getPrincipal());
    }

    /** Applies independent Member and client budgets so multiple clients cannot bypass limits. */
    private function limits(string $scope): void
    {
        $store = new RuntimeStore();
        foreach (['member:' . $this->token->getSubject(), 'client:' . $this->token->getClientId()] as $key) {
            $store->limit($key, ServerConfiguration::config()->get(Limit::REQUESTS));
            if ($scope !== Access::READ) {
                $store->limit('mutation:' . $key, ServerConfiguration::config()->get(Limit::MUTATIONS));
            }
        }
    }
}
