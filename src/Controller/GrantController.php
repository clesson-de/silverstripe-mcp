<?php

declare(strict_types=1);

namespace Clesson\MCP\Controller;

use Clesson\MCP\Constant\Storage;
use Clesson\MCP\Model\OAuthCredential;
use Clesson\MCP\OAuth\CredentialStore;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Service\DatabaseLock;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\Transaction;
use Clesson\MCP\Service\TransportException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;

/**
 * Allows logged-in Members to inspect and revoke only their own OAuth grant families.
 *
 * @package Clesson\MCP
 * @subpackage Controller
 */
class GrantController extends EndpointController
{
    /** Maximum number of active grant families shown in one native form. */
    private const PAGE_SIZE = 100;
    /** Keyset cursor retained in native form actions without an unbounded offset query. */
    private const BEFORE = 'before';

    private static string $url_segment = 'mcp-grants';
    private static array $allowed_actions = ['RevokeForm'];

    /** Lists current Member grants without exposing credential digests. URL example: /mcp-grants */
    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->boundary(function () use ($request): HTTPResponse {
            $this->psrRequest($request, (new OAuthServer())->identity()->issuer . '/grants');
            if (Security::getCurrentUser() === null) {
                return $this->redirect(Security::login_url() . '?BackURL=' . rawurlencode($this->Link()));
            }
            return (new HTTPResponse($this->RevokeForm()->forTemplate()))->addHeader('Cache-Control', 'no-store');
        });
    }

    /** Server-selected families appear with an escaped client label and native CSRF protection. */
    public function RevokeForm(): Form
    {
        return $this->formBoundary(fn (): Form => $this->buildRevokeForm());
    }

    /** Direct native form URLs cannot bypass the configured transport boundary. */
    private function buildRevokeForm(): Form
    {
        $this->psrRequest($this->getRequest(), (new OAuthServer())->identity()->issuer . '/grants');
        $this->checkFormSubmission('oauth_member_revocation_csrf');
        $member = Security::getCurrentUser() ?? throw new TransportException('A logged-in Member is required.', 403);
        $before = $this->pageCursor();
        $records = $this->grants($member->ID, $before);
        $fields = FieldList::create();
        $this->navigation($fields, $records, $before);
        $families = $this->familyFields($fields, $records);
        $action = FormAction::create('revokeOwn', _t(__CLASS__ . '.REVOKE', 'Revoke access'));
        $fields->push($this->selector($families));
        $form = Form::create($this, 'RevokeForm', $fields, FieldList::create($action))->enableSecurityToken();
        $actionUrl = $this->Link('RevokeForm') . ($before === null ? '' : '?' . self::BEFORE . '=' . $before);
        return $form->setFormAction($actionUrl);
    }

    /** Builds the bounded server-selected dropdown and independently escaped client descriptions. */
    private function familyFields(FieldList $fields, array $records): array
    {
        $families = [];
        foreach ($records as $record) {
            $families[$record->Family] = $record->ClientIdentifier;
            $fields->push(LiteralField::create(
                'Grant_' . $record->Family,
                '<p>' . htmlspecialchars($record->ClientIdentifier, ENT_QUOTES) . '</p>'
            ));
        }
        return $families;
    }

    /** Cursor values are integer IDs, never SQL fragments or client-selected Member identifiers. */
    private function pageCursor(): ?int
    {
        $value = $this->getRequest()->getVar(self::BEFORE);
        if ($value === null) {
            return null;
        }
        $cursor = is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($cursor === false) {
            throw new TransportException('The grant page cursor must be a positive integer.', 400);
        }
        return $cursor;
    }

    /** Fetches one bounded keyset page and one lookahead record, always scoped to the current Member. */
    private function grants(int $memberId, ?int $before): array
    {
        $records = OAuthCredential::get()->filter([
            Storage::MEMBER => $memberId, Storage::REVOKED => false, Storage::KIND => Storage::REFRESH,
            Storage::EXPIRES . ':GreaterThan' => time(), Storage::FAMILY_EXPIRES . ':GreaterThan' => time(),
        ]);
        if ($before !== null) {
            $records = $records->filter('ID:LessThan', $before);
        }
        return $records->sort('ID DESC')->limit(self::PAGE_SIZE + 1)->toArray();
    }

    /** Navigation exposes no totals and older pages remain available for native revocation. */
    private function navigation(FieldList $fields, array &$records, ?int $before): void
    {
        if ($before !== null) {
            $label = _t(__CLASS__ . '.CURRENT_ACCESS', 'Latest access');
            $fields->push($this->pageLink('CurrentGrants', $this->Link(), $label));
        }
        if (count($records) > self::PAGE_SIZE) {
            array_pop($records);
            $cursor = $records[array_key_last($records)]->ID;
            $url = $this->Link() . '?' . self::BEFORE . '=' . $cursor;
            $label = _t(__CLASS__ . '.OLDER_ACCESS', 'Older access');
            $fields->push($this->pageLink('OlderGrants', $url, $label));
        }
    }

    /** Both link text and target are escaped independently before native template rendering. */
    private function pageLink(string $name, string $url, string $label): LiteralField
    {
        return LiteralField::create($name, '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">'
            . htmlspecialchars($label, ENT_QUOTES) . '</a></p>');
    }

    /** Native form validation is rechecked before the Member-bound family lookup. */
    public function revokeOwn(array $data, Form $form): HTTPResponse
    {
        return $this->boundary(function () use ($data): HTTPResponse {
            $this->psrRequest($this->getRequest(), (new OAuthServer())->identity()->issuer . '/grants');
            $member = Security::getCurrentUser();
            if (
                $member === null || $this->getRequest()->httpMethod() !== 'POST'
                || !(new SecurityToken())->checkRequest($this->getRequest()) || !is_string($data['Family'] ?? null)
            ) {
                throw new TransportException('Valid Member consent and CSRF token are required.', 403);
            }
            (new DatabaseLock())->synchronized('oauth', fn () => (new Transaction())->run(
                fn () => $this->revokeFamily($data['Family'], $member->ID),
            ));
            return $this->redirect($this->Link());
        });
    }

    /** Foreign family identifiers never authorize another Member's grant revocation. */
    private function revokeFamily(string $family, int $memberId): void
    {
        $grant = OAuthCredential::get()->filter([Storage::FAMILY => $family, Storage::MEMBER => $memberId])->first();
        if ($grant === null) {
            throw new TransportException('The requested grant is not available.', 403);
        }
        (new CredentialStore())->revokeFamily($family);
        (new AuditWriter())->write(
            'oauth_member_revocation',
            'completed',
            ['member' => $memberId, 'client' => $grant->ClientIdentifier]
        );
    }

    /** Labels use client identifiers, not persisted token payloads. */
    private function selector(array $families): DropdownField
    {
        return DropdownField::create('Family', _t(__CLASS__ . '.GRANT', 'Client access'), $families)
            ->setEmptyString(_t(__CLASS__ . '.SELECT_GRANT', 'Select access to revoke'));
    }
}
