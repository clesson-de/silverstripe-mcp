# Silverstripe CMS MCP

User guides: [English](docs/en/userguide.md) · [Deutsch](docs/de/userguide.md) · [Français](docs/fr/userguide.md) ·
[Italiano](docs/it/userguide.md) · [Nederlands](docs/nl/userguide.md) · [Español](docs/es/userguide.md)

## Overview

Pre-release MCP server for creating and editing explicitly exposed Silverstripe
CMS content without opening the CMS editor. **Do not enable on a production site
before project-specific write-hook review and real-client acceptance.**

The core provides Streamable HTTP, native Member login and OAuth consent,
authorization-code/PKCE S256 and rotating refresh tokens. Content operations
intersect current CMS permissions, separate MCP permissions, token/client scopes
and administrator-controlled model/field allowlists. Versioned mutations are
Draft-only; non-versioned writes need an additional opt-in. Publishing, deletion,
uploads, page moves and arbitrary relationship mutations are not offered.

Optional packages provide Fluent locale isolation and Elemental owner/area
checks. Neither dependency is required by the core.

## Installation

Once released:

```sh
composer require clesson-de/silverstripe-mcp
```

Run `/dev/build?flush=all`. PHP 8.5, Silverstripe 6.1+ and MySQL/MariaDB with
transactions and advisory locks are required. The official PHP MCP SDK remains
pre-1.0; upgrade it only after rerunning protocol contracts.

The server starts **disabled**, with no exposed models or clients. The packages
are not published yet; a development install needs local Composer path
repositories with an explicit version, not a production workaround
in these manifests.

## Developer Documentation

### Configuration

Example application YAML:

```yaml
---
Name: application-mcp
After:
  - '#mcp-config'
---
Clesson\MCP\Service\ServerConfiguration:
  enabled: true
  resource: 'https://cms.example.test/mcp'
  issuer: 'https://cms.example.test/mcp-oauth'
  allowed_origins:
    - 'https://cms.example.test'
    - 'http://localhost:6274'
  clients:
    inspector:
      enabled: true
      name: 'Local MCP Inspector'
      redirect_uris:
        - 'http://localhost:6274/oauth/callback'
        - 'http://127.0.0.1:6276/oauth/callback'
      scopes:
        - 'cms:read'
        - 'cms:create'
        - 'cms:update'
  types:
    page:
      class: Page
      reviewed_writes: true
      fields:
        Title:
          type: string
          maxLength: 255
          required: true
          readable: true
          writable: true
          filterable: true
        Content:
          type: string
          maxLength: 65535
          readable: true
          writable: true
          html: true
```

Use the actual callback URL displayed by your client; redirects are exact, never
wildcards. Confidential clients additionally declare `secret_hash`, generated
with `password_hash()`; never put a plaintext client secret in YAML.

Loopback HTTP callbacks using literal `127.0.0.1` or `[::1]` follow the OAuth
library's RFC 8252 port-only exception: a native client may choose another local
port, but the registered scheme, IP address, path, query and fragment must still
match. This does not allow hostname aliases, path wildcards or arbitrary remote
redirects. Authorization codes remain bound to the actual requested redirect
and PKCE verifier. Use a numeric loopback address, not `localhost`, for clients
that require dynamic callback ports.

### Reference clients

MCP Inspector 2.16.0 has been exercised against an isolated HTTP installation
using actual browser login/consent, authenticated tools and native grant
revocation. Use a Node version supported by that Inspector release.
For its CLI, save a client-side configuration such as:

```json
{
  "mcpServers": {
    "cms": {
      "type": "streamable-http",
      "url": "https://cms.example.test/mcp",
      "oauth": {
        "clientId": "inspector",
        "scopes": "cms:read"
      }
    }
  }
}
```

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Initial discovery requests read access only. A core or provider write without
its required scope returns HTTP 403 with `insufficient_scope` and the exact
required scopes in `WWW-Authenticate`. Inspector asks before starting fresh
browser consent, then retries the operation. Existing tokens are not silently
upgraded. Registered client scopes and current Member permissions still bound
the new consent. Scope denials are audited; audit outages return a sanitized
503 rather than an authorization prompt. Clients without step-up support must
explicitly request the required approved scopes in their client configuration.

VS Code 1.111.0 is the selected IDE reference target. Its configuration uses
`servers` with `type: "http"` and the resource `url`; this version does not
support an `oauth.clientId` configuration property. Enter the pre-registered
client ID in its **Add Client Registration Details** prompt and leave the
optional secret empty for a public client. Register its exact displayed redirect
URIs, including `http://127.0.0.1:33418/` and `https://vscode.dev/redirect` when
used. The native loopback request includes a trailing slash even if the
registration prompt omits it; register the actual URI exactly.
Immediate scope escalation can use a different local port while VS Code's
previous callback listener shuts down; the RFC 8252 exception handles this.
Native browser login, consent, six-tool discovery and immediate create/update
scope escalation have been exercised with this version. The native MCP client
was called through the public `vscode.lm.invokeTool` API in an isolated test
extension, with explicit per-tool confirmations. Draft create/read/update,
stale revision rejection and actual persisted Draft/Live isolation passed.
No Copilot prompt or model request was sent; model-generated editing workflows
are not claimed as independently verified.

### Write contracts

`reviewed_writes: true` asserts that the model's validation/write hooks have been
reviewed: no publishing, unintended related writes or external side effects.
Database rollback cannot undo emails, webhooks or filesystem operations. Leave
this flag absent for read-only exposure. Non-versioned types also require
`immediate_writes: true`; their returned stage is `immediate`, never `draft`.

Only registered database scalar fields are supported. HTMLText/HTMLVarchar
values are sanitized even when `html` is omitted. Native foreign IDs require an
explicit `reference_type` alias and destination visibility; inaccessible
reference IDs are omitted from read results. System fields cannot be written.
Scalar identifiers such as `ExternalID` are ordinary fields: the `ID` suffix
alone does not require a reference contract.

References must match a native non-polymorphic `has_one` target; arbitrary
integer-ID fields and relation-class changes need a separate reviewed adapter.
The generic adapter refuses asset mutations, which can have filesystem effects.

The default routes are `/mcp`, `/mcp-oauth/authorize`, `/mcp-oauth/token`,
`/mcp-oauth/revoke`, `/mcp-grants`, and the corresponding path-aware OAuth
well-known documents. If changing the resource/issuer paths, **also override
Director rules and both well-known routes**. Configuring URLs does not install
new routes automatically.

### Deployment and keys

Provide these environment variables:

| Variable | Value |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Absolute RSA private-key file path |
| `MCP_PUBLIC_KEY_PATH` | Matching RSA public-key file path |
| `MCP_SIGNING_KEY_ID` | Stable signing-key identifier |
| `MCP_ENCRYPTION_KEY` | Base64-encoded random key, at least 32 decoded bytes |

Both key files must be outside the public directory and have owner-only
permissions, for example `0600`. Store encryption keys in deployment secret
management, not source control. Changing the encryption key invalidates existing
authorization/refresh credentials. The initial implementation accepts one
signing key; revoke outstanding grants before rotating it, then require new
consent. Overlapping multi-key rotation is not implemented.
Replacing only the signing key rejects old access JWTs but does **not** revoke
persisted grant families: refresh credentials can renew under the new key if the
encryption key is unchanged. Rotating signing and encryption keys together
invalidates both old access and refresh credentials and forces fresh consent.

Use HTTPS except for explicit loopback development. Configure Silverstripe's
trusted reverse proxies, HTTPS detection, secure session cookies and Host policy
at deployment level; the module does not trust arbitrary forwarded headers.
Pre-authentication limits use the direct peer IP, so a reverse proxy shares that
budget unless the deployment provides a trustworthy peer-address strategy.

Defaults are 1 MiB requests, 120 peer-IP requests/minute, 60 requests/minute per
Member and per client, and 20 mutations/minute per Member and client. Limits use
shared fixed-minute database buckets. Access tokens last ten minutes; codes last
two minutes; grant families expire absolutely after seven days. Refresh replay,
password changes, account lockout, password expiry, disabled clients and current
permission restrictions invalidate access.
Host checks include the configured port, and rejected Host requests still consume
the pre-authentication budget. Consent and grant responses are non-cacheable and
cannot be embedded in frames.
Tool results additionally have a 4 MiB `max_result_bytes` budget (minimum
1024 bytes), measured using the SDK encoding, including text and structured
representations and JSON escaping. Aggregate lists share this budget; lower
their `limit` if necessary. Oversized mutation results roll back content, success
audit events and creation retry state before returning a tool error.

### Tools

| Tool | Purpose |
|---|---|
| `cms_types` | Current-principal type/field capabilities |
| `cms_capabilities` | Granted scopes, permitted locales and non-destructive operation policy |
| `cms_record_get` | Permission-checked Draft/immediate record |
| `cms_records_list` | Bounded permission-filtered listing |
| `cms_record_create` | Reviewed creation with an idempotency key |
| `cms_record_update` | Reviewed update requiring `expectedRevision` |

Supply aliases, never PHP class names. Creation accepts `values`,
`idempotencyKey` and optional `placement`; pages accept `parent_id`. Idempotency
keys contain 16-100 letters, digits, `_` or `-`; retries with a different payload
are refused. Retry storage retains only a digest and record ID; responses are
projected using the current field policy.

Read before updating, then send the returned `revision` as `expectedRevision`.
Revisions use a keyed HMAC to protect unexposed low-entropy fields from guessing.
Fluent revisions include physical target rows, not just rendered fallback text.
Conflicts require another read, not a blind retry. Lists accept at most 100
results and scan at most 500 candidates per call; opaque cursors are bound to
the principal, type, filter and locale and expire after ten minutes. Empty pages
can still contain a continuation cursor.

### Extensions

Register reviewed provider classes in `ServerConfiguration.providers`.
Implement `ToolProvider::register(ToolRegistry $registry)` and call
`$registry->add()` with a unique `ext_` name, one supported scope, a handler and
a strict object argument schema. Provider tools accept an `arguments` object
and optional `locale`. The registry enforces identity, current scopes/Member
permissions, limits, temporary Member/Draft/locale context, mutation
serialization, transaction rollback and mandatory auditing.
The declared provider scope also participates in the HTTP OAuth step-up policy;
it cannot be omitted from that policy by registering through the provider API.
Use `Access::permissions()` as the supported scope-to-permission map.
`options()`/`label()` provide translated identifiers, including native permission
labels; they are not authorization allowlists.

Owned mutation transactions use serializable isolation without changing the
connection's default isolation. An existing outer transaction is rejected rather
than silently inheriting weaker isolation or losing the module's commit boundary.

Provider PHP code is trusted application code, not a sandbox: use `RecordPolicy`,
`FieldPolicy`, `TypeRegistry` and native permissions for every affected record,
and review external hooks. Providers cannot obtain the raw SDK builder through
this contract or replace built-in tool names.

`ModelAdapter` supplies native placement/ownership checks; `LocaleContext`
isolates language state, validates shared relationships and describes actual
translation provenance. Installing an adapter does not expose any models.
Discovery marks fields rejected by the locale policy, including shared Fluent
fields, as non-writable; record-specific permissions and translation existence
are still rechecked when executing a mutation.

### Audit, revocation and retention

Administrators can inspect immutable metadata in **MCP access and audit**.
Members manage their own current grants at `/mcp-grants` using native login and
CSRF-protected revocation. Bounded keyset pagination keeps older active grants
available for revocation without exposing other Members' grants or totals.
Rejected CSRF submissions are audited before native form dispatch; unavailable
audit storage returns a service error without changing credentials.
OAuth clients can use the advertised RFC 7009
revocation endpoint. No dynamic registration or password/client-credentials
grant exists.

Audit events contain operation/outcome, correlation, principal, type/record,
locale/stage and changed field names, not content values, bearer credentials or
headers. Mandatory audit failures reject mutations. Configure privacy access,
backups and retention for this metadata; administrators can still inspect
Member/client identifiers.

Schedule bounded retention batches:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'your-existing-administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

The task requires a current administrator (explicitly configured for CLI),
removes at most 1000 entries per category, and preserves credential tombstones
until the whole grant family expires. The default audit retention is 90 days.
Repeat batches to drain a backlog; expiry fields alone do not perform cleanup.

### Validation

```sh
vendor/bin/phpunit -c phpunit.xml.dist
vendor/bin/phpcs
vendor/bin/silverstripe-codeguard check
```

Native HTTP/OAuth/content contracts use a separate database:

```sh
SS_IGNORE_DOT_ENV=1 SS_PHPUNIT_FLUSH=1 MCP_ALLOW_TEST_DATABASE=1 \
SS_DATABASE_NAME=mcp_contracts_example \
vendor/bin/phpunit -c phpunit.integration.xml.dist
```

Supply test-only database server/credentials and create the named database first.
The harness rejects names without the `mcp_contracts_` prefix; Silverstripe
creates/removes its own temporary databases. Never point it at existing CMS
content. Optional packages contain their own native adapter tests and need the
corresponding dependencies installed.

Inspector acceptance covers native browser login/consent, read-only initial
access, separate create/update consent, Draft creation/editing, stale revision
rejection and browser grant revocation. Native HTTP contracts additionally cover
provider scope challenges and denial-audit outages. Separate native CMS and MCP
writer processes verify that overlapping edits are not overwritten by a stale
MCP update and Live is unchanged.
VS Code's native client independently completes read-only initial consent,
fresh create/update consent, six-tool discovery, Draft content operations and
stale revision rejection through its public tool API. A direct database check
confirms the final Draft and absence of a Live record.

Six independent native PHP workers released through a readiness barrier also
share one exact rate budget: three permits, three denials and a persisted count
of three. This is a bounded concurrency check, not a broad load certification.
Production-specific proxy/TLS behaviour, operational load and any actual
model-generated editing workflow still need deployment acceptance.

## Usage

An administrator exposes the required content and assigns **CMS access** plus
the separate MCP read/create/update permissions. Connect using the configured
remote URL and registered client ID, sign in on the native Silverstripe page,
review the client/scopes and explicitly approve consent. Do not paste CMS
passwords into an MCP client. Versioned changes remain unpublished until an
editor reviews and publishes them through the normal CMS workflow.

## License

Licensed under the BSD 3-Clause License; see [LICENSE](LICENSE).
