# English guide: Silverstripe CMS MCP

The module lets MCP clients read, create and edit explicitly exposed
Silverstripe content without opening the CMS editor. Authentication still
takes place on the normal Silverstripe login page. Never enter CMS passwords
in a chat or in the configuration of an MCP client.

**Status:** unpublished pre-release version. Before using it in production,
review the project-specific write hooks, the proxy/TLS setup, the permissions
and the behaviour under load in the actual target environment.

The [README](../../README.md) remains the technical reference.
Other languages: [Deutsch](../de/userguide.md) · [Français](../fr/userguide.md) ·
[Italiano](../it/userguide.md) · [Nederlands](../nl/userguide.md) · [Español](../es/userguide.md).

## Contents

- [Modules and requirements](#modules-and-requirements)
- [Installation](#installation)
- [Keys and operation](#keys-and-operation)
- [Exposing content and authorising clients](#exposing-content-and-authorising-clients)
- [Assigning permissions](#assigning-permissions)
- [Connecting an MCP client](#connecting-an-mcp-client)
- [Editorial workflow](#editorial-workflow)
- [Using Fluent (optional)](#using-fluent-optional)
- [Using Elemental (optional)](#using-elemental-optional)
- [Revoking access and managing logs](#revoking-access-and-managing-logs)
- [Integrating other modules](#integrating-other-modules)
- [Errors and limits](#errors-and-limits)

## Modules and requirements

| Package | Purpose |
|---|---|
| `clesson-de/silverstripe-mcp` | MCP server, OAuth and general content operations |
| `clesson-de/silverstripe-mcp-fluent` | Optional language and translation rules for Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Optional areas, blocks and sorting for Elemental 6 |

The core needs neither Fluent nor Elemental. Installing an adapter does not
expose any content: models, fields, clients and, where applicable, languages
and Elemental areas must be configured explicitly.

PHP 8.5, Silverstripe 6.1+ and MySQL/MariaDB with transactions and advisory
locks are required. The server uses Streamable HTTP.

## Installation

The packages are not published yet. For local development, include them through
Composer path repositories with an explicit version. Example for the core if
its directory is next to the application project:

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "../silverstripe-mcp",
      "options": {
        "versions": {
          "clesson-de/silverstripe-mcp": "0.1.0"
        }
      }
    }
  ]
}
```

Add the entry to the existing `composer.json` without replacing the rest of
it. Adjust the path to your own directory structure, then run:

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

During development, each optional adapter also needs its own path repository
with an explicit version.

Regular installations are intended **only after publication**:

```sh
composer require clesson-de/silverstripe-mcp
```

If needed, also:

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Then run `/dev/build?flush=all` in the respective development environment.
The server is initially disabled and the lists of clients and content are
empty. In production, apply schema changes through the project's regular
deployment process.

## Keys and operation

Provide these environment variables before enabling the server:

| Variable | Meaning |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Absolute path to the private RSA signing key |
| `MCP_PUBLIC_KEY_PATH` | Absolute path to the matching public RSA key |
| `MCP_SIGNING_KEY_ID` | Identifier of the signing key in use |
| `MCP_ENCRYPTION_KEY` | Base64-encoded random key with at least 32 decoded bytes |

Store both key files outside the public web directory and make them readable
only by the user running the application, for example with file mode `0600`.
Never commit keys or client secrets to the repository. Provide the encryption
key through the secret management of your deployment.

HTTPS is required, except for explicitly intended local loopback development.
Configure trusted reverse proxies, HTTPS detection, secure session cookies and
host rules at application level. Arbitrary forwarded headers are not trusted.
The IP limit applied before authentication uses the direct peer address; behind
a proxy, its shared IP address can therefore exhaust the common budget.

Changing only the signing key invalidates old access tokens but does not revoke
stored grants: refresh tokens can still obtain new access tokens as long as the
encryption key stays the same. Revoke existing grants before a rotation.
Changing the signing and encryption keys together forces a new authorisation.
Overlapping rotation of several signing keys is not implemented.

## Exposing content and authorising clients

Example for `app/_config/mcp.yml`; adjust domains, classes and clients:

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

`page` is a freely chosen type alias. Clients use this alias, not the PHP class
name. Only explicitly listed fields are offered. Allow only the origins of
browser clients that are actually used.

**`reviewed_writes: true` is a safety commitment made by the project**, not an
automatic check: validation and write hooks must first be reviewed for
publishing, unintended changes to other records and external side effects.
A database transaction cannot undo e-mails, webhooks or file system changes.
For read-only access, omit the flag and do not expose any writable fields.

Non-versioned DataObjects additionally need `immediate_writes: true`.
Their changes take effect immediately; the response marks them as `immediate`
instead of `draft`.

Native foreign keys need a `reference_type` with the alias of an exposed target
type and the corresponding view permissions. Matching non-polymorphic `has_one`
relations are supported, arbitrary integer IDs are not. System fields are not
writable. HTMLText/HTMLVarchar content is sanitised even without an explicit
`html` flag.

The configured URLs must match the routes. The defaults are `/mcp`,
`/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke` and
`/mcp-grants` plus the corresponding OAuth metadata routes. Other resource or
issuer paths also require adjusted Director and well-known routes; configuring
a URL alone does not create new routes.

## Assigning permissions

The user group needs normal CMS access, the native permissions for the content
concerned and the additional MCP permissions:

| OAuth scope | Silverstripe permission |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

An operation is allowed only if the client configuration, the approved OAuth
scope, the user's current permissions, the native record permissions and the
model/field exposure all agree. A token approved earlier does not preserve
permissions that have since been withdrawn. An existing CMS session does not
replace a bearer token.

## Connecting an MCP client

### OAuth and callback addresses

Clients are pre-registered by an administrator; there is no dynamic client
registration. Public clients do not need a client secret. Confidential clients
get a `secret_hash` generated with `password_hash()`; never store a plain-text
secret in YAML.

Register the callback URI that is actually requested, including the path and
the trailing slash. Wildcards are not allowed. For HTTP with the literal
loopback IP address `127.0.0.1` or `[::1]`, RFC 8252 only permits a different
local port. Scheme, IP address, path, query and fragment must still match. This
exception does not apply to the host name `localhost`. During the token
exchange, an issued code stays bound to the redirect URI actually requested and
to the PKCE verifier.

### MCP Inspector

For the Inspector, create a file such as `mcp-inspector.json`:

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

With a Node version supported by Inspector 2.16.0:

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Log in to Silverstripe in the browser as usual and check the client and the
permissions. The initial connection requests read access only. A write
operation without the required scope returns `403 insufficient_scope`. If the
client supports extending permissions, it starts a new browser consent after
confirmation and then repeats the operation. Existing tokens are never extended
silently. Clients without this feature must explicitly request the required
scopes in their configuration.

### VS Code

Example for `.vscode/mcp.json`:

```json
{
  "servers": {
    "silverstripe": {
      "type": "http",
      "url": "https://cms.example.test/mcp"
    }
  }
}
```

In VS Code 1.111.0, enter the pre-registered client ID through
**Add Client Registration Details**. This version does not support an
`oauth.clientId` entry in this file. Leave the optional secret empty for a
public client.

For such a client, add the following under `clients`, for example:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  clients:
    vscode:
      enabled: true
      name: 'VS Code'
      redirect_uris:
        - 'http://127.0.0.1:33418/'
        - 'https://vscode.dev/redirect'
      scopes:
        - 'cms:read'
        - 'cms:create'
        - 'cms:update'
```

Allow only the callback addresses that are actually used. The native loopback
request contains the trailing `/` even if the registration dialog does not show
it. If permissions are extended immediately afterwards, VS Code may use a
different local port; the exception described above applies.

Browser login, explicit consent and Draft operations have been carried out with
the native VS Code MCP client through its public tool API. This is not a
separate acceptance of a model-generated Copilot Chat workflow.

## Editorial workflow

1. Connect with the configured MCP address and client ID and complete the
   browser login.
2. Use `cms_capabilities` and `cms_types` to find out the permitted operations,
   types, fields and, where applicable, languages.
3. Search for content with `cms_records_list` and read it with
   `cms_record_get`.
4. Before making a change, read the current `revision` and pass it to
   `cms_record_update` as `expectedRevision`.
5. Then review and publish versioned changes through the normal CMS process.
   MCP itself does not offer publishing.

The following JSON examples are **tool arguments**, not complete JSON-RPC
requests. Example for `cms_record_get`:

```json
{
  "type": "page",
  "id": 123
}
```

For `cms_record_update`:

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Revised title"
  },
  "expectedRevision": "<revision from the last read response>"
}
```

Replace the revision placeholder with the complete value returned. In case of a
conflict, read the record again and reconcile the changes; do not blindly retry
with a new revision.

For `cms_record_create`:

```json
{
  "type": "page",
  "values": {
    "Title": "New page",
    "Content": "<p>A new draft.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` must point to a permitted target context. Use a new idempotency key
for each intended creation; when repeating the same request, keep the same key
and the same arguments. Keys consist of 16–100 ASCII letters, digits, `_` or
`-`.

Lists return at most 100 records per call. Even an empty result page can contain
a continuation cursor because inaccessible candidates are filtered out. Also
pass `locale` for localised operations.

## Using Fluent (optional)

After installing the Fluent adapter, define an explicit list of languages:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Adjust the codes to the languages of the project. The models are configured in
Fluent separately. Users also need the native Fluent permissions for the chosen
language. Localised content operations require an explicit `locale`, for example
`"locale": "de_DE"`. The permitted language codes are listed in
`cms_capabilities.locales`.

Read responses use `translation_exists`, `field_locales` and fallback details to
distinguish between a stored translation and fallback values. A source of `null`
denotes an unlocalised original value.

New records can be created in an explicitly chosen language. **If an existing
record has no stored translation in the target language, it remains read-only
through MCP in that language.** Create the translation in the CMS first. Shared
fields are not writable with the standard adapter, so a patch that appears to
affect one language never changes other languages.

## Using Elemental (optional)

After installing the Elemental adapter, expose each concrete block type, for
example by adding it under `ServerConfiguration.types`:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    text_block:
      class: DNADesign\Elemental\Models\ElementContent
      adapter: Clesson\MCPElemental\Content\ElementAdapter
      reviewed_writes: true
      fields:
        Title:
          type: string
          readable: true
          writable: true
        HTML:
          type: string
          html: true
          readable: true
          writable: true
```

Expose the owner page as well and add the permitted relation names to its
existing type entry:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Extend the existing `page` entry including its fields and reviewed write
contract; do not replace it with this excerpt. The relation name must match the
actual page model. Without `elemental_areas`, no areas are exposed.

`ext_elemental_areas` takes an `arguments` object with `page_type` and
`page_id`. The tool returns the named areas, their blocks and an area revision.
A new block is appended through `cms_record_create` with the exposed block alias
and `placement: {"page_id": 123, "area_id": 456}`.

`ext_elemental_reorder` requires the values `page_type`, `page_id`, `area_id`,
`expected_revision` and `ids` inside `arguments`. `ids` must contain the
complete set of all block IDs of the area, without duplicates, in the desired
order. An optional `locale` is placed outside `arguments`. Blocks that are not
exposed or not accessible prevent sorting; there is no blind partial reordering.

Orphaned areas and areas with inconsistent owners are rejected; shared areas are
read-only. With Fluent, page/area relations must be localised and each stored
translation needs its own area, including translations in languages outside the
MCP list.

## Revoking access and managing logs

Users can view and revoke their own grants at `/mcp-grants`. Clients can also
use the OAuth revocation endpoint. Administrators see immutable access and audit
metadata in the corresponding MCP section of the CMS.

Among other things, the operation, result, user/client reference, record,
language, stage and the names of changed fields are logged, but not the content
values, tokens or Authorization headers. Metadata also needs a privacy, access
and retention policy. If the mandatory audit logging is unavailable, the
operations concerned are rejected.

Run the cleanup regularly in limited batches. To do so, explicitly configure an
existing administrator:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

By default, audit data is kept for 90 days. At most 1000 entries per category
are removed in each run; schedule several batches if there is a backlog. Expired
entries do not disappear merely because their expiry date has passed.

## Integrating other modules

Ordinary DataObjects can be integrated by explicitly exposing types and fields,
provided that their native permissions and write hooks are suitable. Use
`ModelAdapter` for special placement or ownership rules and `LocaleContext` for
language contexts.

Additional tools implement `ToolProvider` and are registered under
`ServerConfiguration.providers`. Tool names must be unique and start with
`ext_`. Registration requires a supported scope, a handler and a strict object
schema. The central checks for identity, scopes, user permissions, limits,
context, transactions and auditing remain active.

Providers are trusted PHP application code, **not a sandbox**. They must apply
native permissions and the shared policies to all records concerned. For
details, see [Extensions in the README](../../README.md#extensions).

## Errors and limits

| Situation | What to do |
|---|---|
| No types or fields visible | Check the model/field exposure, user permissions and scopes. |
| `invalid_client` during login | Check the client ID, whether the client is enabled and the actual callback URI including `/`. |
| HTTP 401 | Log in again; check expiry, revocation, account and client status. A CMS session alone is not enough. |
| `403 insufficient_scope` | Explicitly authorise the required permitted scope again. |
| Write access denied despite the scope | Check native permissions, `reviewed_writes`, field rules, language and ownership. |
| Revision conflict | Read the record again and reconcile concurrent changes. |
| HTTP 429 | Wait for the rate limit to expire; behind proxies, also consider the shared IP budget. |
| HTTP 503 | Check the audit/database infrastructure; do not expect an automatic extension of permissions. |
| Result too large | Request shorter lists or sensibly limit the exposed fields. Oversized mutations are rolled back. |

The default limits are a request size of 1 MiB, an SDK-encoded tool result of
4 MiB, 120 requests per minute and peer IP address, 60 per user and per client,
and 20 mutations per minute per user and per client. Access tokens are valid for
ten minutes, authorisation codes for two minutes and grant families for seven
days in absolute terms.

Publishing, deletion, uploads, remote fetches, page moves, class changes, block
transfers, generic many-many editing and bulk changes are not offered. An MCP
client can pass authorised content on to its AI provider; choosing the client
and assessing its data protection are therefore part of the project approval.
