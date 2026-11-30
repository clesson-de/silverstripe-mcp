<?php

declare(strict_types=1);

namespace Clesson\MCP\Controller;

use Clesson\MCP\Helper\HttpBridge;
use Clesson\MCP\OAuth\ScopeRepository;
use Clesson\MCP\OAuth\TokenRevocation;
use Clesson\MCP\OAuth\User;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Service\DatabaseLock;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\Transaction;
use Clesson\MCP\Service\TransportException;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;

/**
 * Authenticates through native Silverstripe login and requests explicit user consent.
 *
 * @package Clesson\MCP
 * @subpackage Controllers
 */
class OAuthController extends EndpointController
{
    private static array $allowed_actions = ['authorize', 'token', 'revoke', 'ConsentForm'];

    /** Native login and form actions use the configured issuer path rather than an undefined handler link. */
    public function Link($action = null): string
    {
        return self::join_links(parse_url((new OAuthServer())->identity()->issuer, PHP_URL_PATH), $action);
    }

    /** Starts or resumes browser authorization. URL example: /mcp-oauth/authorize */
    public function authorize(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            if ($request->httpMethod() !== 'GET') {
                throw new TransportException('Authorization requires GET.', 405);
            }
            $authorization = $this->authorizationRequest($request);
            if (Security::getCurrentUser() === null) {
                return $this->redirect(Security::login_url() . '?BackURL=' . rawurlencode($this->Link('authorize')));
            }
            $this->authorizeMember($authorization);
            return new HTTPResponse($this->ConsentForm()->forTemplate());
        });
    }

    /** Exchanges user codes or rotates refresh tokens. URL example: /mcp-oauth/token */
    public function token(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            $this->requireFormPost($request);
            $server = new OAuthServer();
            $psr = $this->psrRequest($request, $server->identity()->issuer . '/token');
            $server->policy()->token($psr);
            return (new DatabaseLock())->synchronized('oauth', fn (): HTTPResponse => $this->exchange($psr));
        });
    }

    /** Revokes an authenticated client's access or refresh token family. URL example: /mcp-oauth/revoke */
    public function revoke(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            $this->requireFormPost($request);
            $psr = $this->psrRequest($request, (new OAuthServer())->identity()->issuer . '/revoke');
            (new DatabaseLock())->synchronized('oauth', fn () => (new Transaction())->run(
                fn () => (new TokenRevocation())->revoke($psr),
            ));
            return (new HttpBridge())->response((new Response(200))->withHeader('Cache-Control', 'no-store'));
        });
    }

    /** Token exchange and revocation accept only the standard form-encoded POST transport. */
    private function requireFormPost(HTTPRequest $request): void
    {
        if (
            $request->httpMethod() !== 'POST'
            || !str_starts_with(
                strtolower($request->getHeader('Content-Type') ?? ''),
                'application/x-www-form-urlencoded'
            )
        ) {
            throw new TransportException('A form-encoded POST is required.', 415);
        }
    }

    /** Renders only validated request metadata; Silverstripe supplies the CSRF token. */
    public function ConsentForm(): Form
    {
        return $this->formBoundary(fn (): Form => $this->buildConsentForm());
    }

    /** Only a current validated authorization request may construct the native form. */
    private function buildConsentForm(): Form
    {
        $authorization = $this->authorizationRequest($this->getRequest());
        $this->checkFormSubmission('oauth_consent_csrf');
        $this->authorizeMember($authorization);
        return Form::create(
            $this,
            'ConsentForm',
            $this->consentFields($authorization),
            FieldList::create(
                FormAction::create('approve', _t(__CLASS__ . '.APPROVE', 'Allow access')),
                FormAction::create('deny', _t(__CLASS__ . '.DENY', 'Deny access'))
            )
        )->enableSecurityToken();
    }

    /** Escapes the registered client name and validated scope descriptions before rendering. */
    private function consentFields(AuthorizationRequestInterface $authorization): FieldList
    {
        $text = _t(__CLASS__ . '.CONSENT', 'Allow {client} to access CMS content with the following scopes?', [
            'client' => $authorization->getClient()->getName(),
        ]);
        $descriptionField = LiteralField::create('Description', '<p>' . htmlspecialchars($text, ENT_QUOTES) . '</p>');
        $scopes = implode(', ', array_map(
            static fn ($scope): string => $scope->getIdentifier(),
            $authorization->getScopes()
        ));
        $scopesField = LiteralField::create('Scopes', '<p>' . htmlspecialchars($scopes, ENT_QUOTES) . '</p>');
        return FieldList::create($descriptionField, $scopesField);
    }

    /** Completes approved consent after fresh Member, client, scope and CSRF checks. */
    public function approve(array $data, Form $form): HTTPResponse
    {
        return $this->boundary(fn (): HTTPResponse => $this->completeConsent(true));
    }

    /** Denial never issues credentials. */
    public function deny(array $data, Form $form): HTTPResponse
    {
        return $this->boundary(fn (): HTTPResponse => $this->completeConsent(false));
    }

    /** Stores validated query parameters server-side, not a serialized PHP object. */
    private function authorizationRequest(HTTPRequest $request): AuthorizationRequestInterface
    {
        $server = new OAuthServer();
        $psr = $this->psrRequest($request, $server->identity()->issuer . '/authorize');
        $parameters = $request->getVars();
        if ($parameters !== []) {
            $server->policy()->authorization($psr);
            $authorization = $server->build($server->repositories())->validateAuthorizationRequest($psr);
            $request->getSession()->set('MCPPendingAuthorization', [
                'params' => $parameters, 'expires' => time() + 600,
            ]);
            return $authorization;
        }
        return $this->resumeAuthorization($psr);
    }

    /** Pending consent expires and is revalidated against current client configuration. */
    private function resumeAuthorization(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        $pending = $this->getRequest()->getSession()->get('MCPPendingAuthorization');
        if (!is_array($pending) || ($pending['expires'] ?? 0) <= time()) {
            throw new TransportException('Authorization consent has expired.', 400);
        }
        $server = new OAuthServer();
        $request = $request->withQueryParams($pending['params']);
        $server->policy()->authorization($request);
        return $server->build($server->repositories())->validateAuthorizationRequest($request);
    }

    /** Restricts requested consent to the logged-in Member's current MCP permissions. */
    private function authorizeMember(AuthorizationRequestInterface $authorization): void
    {
        $member = Security::getCurrentUser();
        if ($member === null || $authorization->getScopes() === []) {
            throw new TransportException('Eligible Member and explicit scopes are required.', 403);
        }
        foreach ($authorization->getScopes() as $scope) {
            (new ScopeRepository())->authorize($scope->getIdentifier(), $authorization->getClient(), $member);
        }
        $authorization->setUser(new User($member->ID));
    }

    /** Consent issuance and its audit event commit together. */
    private function completeConsent(bool $approved): HTTPResponse
    {
        if ($this->getRequest()->httpMethod() !== 'POST' || !(new SecurityToken())->checkRequest($this->getRequest())) {
            throw new TransportException('Valid POST consent and CSRF token are required.', 403);
        }
        $authorization = $this->authorizationRequest($this->getRequest());
        $this->authorizeMember($authorization);
        $authorization->setAuthorizationApproved($approved);
        $this->getRequest()->getSession()->clear('MCPPendingAuthorization');
        if (!$approved) {
            return $this->denyConsent($authorization);
        }
        return (new DatabaseLock())->synchronized('oauth', function () use ($authorization): HTTPResponse {
            return (new Transaction())->run(fn (): HTTPResponse => $this->issueConsent($authorization));
        });
    }

    /** Returns the library's validated redirect with issuer identification. */
    private function issueConsent(AuthorizationRequestInterface $authorization): HTTPResponse
    {
        $server = new OAuthServer();
        $response = $server->build($server->repositories())
            ->completeAuthorizationRequest($authorization, new Response());
        (new AuditWriter())->write('oauth_consent', 'approved', [
            'member' => Security::getCurrentUser()->ID, 'client' => $authorization->getClient()->getIdentifier(),
        ]);
        return $this->issuerResponse($response);
    }

    /** Denied consent auditing persists even though the library reports access_denied. */
    private function denyConsent(AuthorizationRequestInterface $authorization): HTTPResponse
    {
        (new AuditWriter())->write('oauth_consent', 'denied', [
            'member' => Security::getCurrentUser()->ID, 'client' => $authorization->getClient()->getIdentifier(),
        ]);
        $server = new OAuthServer();
        try {
            $server->build($server->repositories())->completeAuthorizationRequest($authorization, new Response());
        } catch (OAuthServerException $exception) {
            return $this->issuerResponse($exception->generateHttpResponse(new Response()));
        }
        throw new TransportException('Consent denial did not produce a protocol response.', 503);
    }

    /** Replay family revocation persists even if issuance itself rolls back. */
    private function exchange(ServerRequestInterface $request): HTTPResponse
    {
        $server = new OAuthServer();
        $repository = $server->repositories();
        try {
            return (new Transaction())->run(function () use ($request, $server, $repository): HTTPResponse {
                $response = $server->build($repository)->respondToAccessTokenRequest($request, new Response());
                (new AuditWriter())->write('oauth_exchange', 'completed');
                return (new HttpBridge())->response($response->withHeader('Cache-Control', 'no-store'));
            });
        } finally {
            $repository->persistReplayRevocations();
        }
    }
}
