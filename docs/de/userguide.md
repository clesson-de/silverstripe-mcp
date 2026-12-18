# Deutsche Anleitung: Silverstripe CMS MCP

Mit dem Modul können MCP-Clients freigegebene Silverstripe-Inhalte lesen,
anlegen und bearbeiten, ohne den CMS-Editor zu öffnen. Die Anmeldung erfolgt
weiterhin über die normale Silverstripe-Anmeldeseite. CMS-Passwörter gehören
nicht in den Chat oder in die Konfiguration eines MCP-Clients.

**Status:** unveröffentlichte Vorabversion. Vor einem Produktionseinsatz sind
die projektspezifischen Schreib-Hooks sowie Proxy/TLS, Berechtigungen und
Lastverhalten in der tatsächlichen Zielumgebung zu prüfen.

Die [englische README](../../README.md) bleibt als technische Referenz erhalten.
Weitere Sprachen: [English](../en/userguide.md) · [Français](../fr/userguide.md) ·
[Italiano](../it/userguide.md) · [Nederlands](../nl/userguide.md) · [Español](../es/userguide.md).

## Inhalt

- [Module und Voraussetzungen](#module-und-voraussetzungen)
- [Installation](#installation)
- [Schlüssel und Betrieb](#schlüssel-und-betrieb)
- [Inhalte und Clients freigeben](#inhalte-und-clients-freigeben)
- [Berechtigungen zuweisen](#berechtigungen-zuweisen)
- [MCP-Client verbinden](#mcp-client-verbinden)
- [Redaktioneller Arbeitsablauf](#redaktioneller-arbeitsablauf)
- [Fluent optional verwenden](#fluent-optional-verwenden)
- [Elemental optional verwenden](#elemental-optional-verwenden)
- [Zugriffe widerrufen und Protokolle verwalten](#zugriffe-widerrufen-und-protokolle-verwalten)
- [Andere Module anbinden](#andere-module-anbinden)
- [Fehler und Grenzen](#fehler-und-grenzen)

## Module und Voraussetzungen

| Paket | Aufgabe |
|---|---|
| `clesson-de/silverstripe-mcp` | MCP-Server, OAuth und allgemeine Inhaltsoperationen |
| `clesson-de/silverstripe-mcp-fluent` | Optionale Sprach- und Übersetzungsregeln für Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Optionale Bereiche, Blöcke und Sortierung für Elemental 6 |

Der Core benötigt weder Fluent noch Elemental. Ein installierter Adapter gibt
noch keine Inhalte frei: Modelle, Felder, Clients und gegebenenfalls Sprachen
und Elemental-Bereiche müssen ausdrücklich konfiguriert werden.

Vorausgesetzt werden PHP 8.5, Silverstripe 6.1+ und MySQL/MariaDB mit
Transaktionen und Advisory Locks. Der Server verwendet Streamable HTTP.

## Installation

Die Pakete sind noch nicht veröffentlicht. Für die lokale Entwicklung müssen
sie über Composer-Path-Repositories mit einer expliziten Version
eingebunden werden. Beispiel für den Core, wenn sein Verzeichnis neben dem
Anwendungsprojekt liegt:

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

Den Eintrag in die bestehende `composer.json` integrieren, nicht deren übrigen
Inhalt ersetzen. Den Pfad an die eigene Verzeichnisstruktur anpassen, danach:

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

Optionale Adapter benötigen während der Entwicklung jeweils ebenfalls ein
Path-Repository und eine explizite Version.

**Erst nach Veröffentlichung** sind reguläre Installationen vorgesehen:

```sh
composer require clesson-de/silverstripe-mcp
```

Bei Bedarf zusätzlich:

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Anschließend `/dev/build?flush=all` in der jeweiligen Entwicklungsumgebung
ausführen. Der Server bleibt zunächst deaktiviert; Client- und Inhaltslisten
sind leer. Produktive Schemaänderungen erfolgen über den regulären
Deployment-Prozess des Projekts.

## Schlüssel und Betrieb

Vor der Aktivierung diese Umgebungsvariablen bereitstellen:

| Variable | Bedeutung |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Absoluter Pfad zum privaten RSA-Signaturschlüssel |
| `MCP_PUBLIC_KEY_PATH` | Absoluter Pfad zum passenden öffentlichen RSA-Schlüssel |
| `MCP_SIGNING_KEY_ID` | Kennung des verwendeten Signaturschlüssels |
| `MCP_ENCRYPTION_KEY` | Base64-kodierter Zufallsschlüssel mit mindestens 32 dekodierten Bytes |

Beide Schlüsseldateien außerhalb des öffentlichen Webverzeichnisses ablegen
und nur für den ausführenden Benutzer lesbar machen, beispielsweise mit
Dateirechten `0600`. Schlüssel und Client-Secrets niemals ins Repository
aufnehmen. Den Verschlüsselungsschlüssel über das Secret-Management des
Deployments bereitstellen.

HTTPS ist erforderlich, außer bei ausdrücklich vorgesehener lokaler
Loopback-Entwicklung. Vertrauenswürdige Reverse-Proxies, HTTPS-Erkennung,
sichere Session-Cookies und Host-Regeln auf Anwendungsebene konfigurieren.
Beliebige Forwarded-Header werden nicht als vertrauenswürdig behandelt.
Das vorgeschaltete IP-Limit verwendet die direkte Gegenstelle; hinter einem
Proxy kann dessen gemeinsame IP deshalb den gemeinsamen Grenzwert erreichen.

Ein Wechsel nur des Signaturschlüssels macht alte Access-Tokens ungültig,
widerruft aber keine gespeicherten Grants: Refresh-Tokens können weiterhin
neue Access-Tokens erhalten, wenn der Verschlüsselungsschlüssel gleich bleibt.
Vor einer Rotation bestehende Grants widerrufen. Der gemeinsame Wechsel von
Signatur- und Verschlüsselungsschlüssel erzwingt eine neue Autorisierung.
Eine überlappende Rotation mehrerer Signaturschlüssel ist nicht implementiert.

## Inhalte und Clients freigeben

Beispiel für `app/_config/mcp.yml`; Domains, Klassen und Clients anpassen:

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

`page` ist ein frei gewählter Typ-Alias. Clients verwenden diesen Alias, nicht
den PHP-Klassennamen. Nur ausdrücklich aufgeführte Felder werden angeboten.
Origins ausschließlich für tatsächlich verwendete Browser-Clients zulassen.

**`reviewed_writes: true` ist eine Sicherheitszusage des Projekts**, keine
automatische Prüfung: Validierung und Schreib-Hooks müssen zuvor auf
Veröffentlichungen, unbeabsichtigte Änderungen anderer Datensätze und externe
Nebenwirkungen geprüft werden. Eine Datenbanktransaktion kann weder E-Mails
noch Webhooks oder Dateisystemänderungen zurücknehmen. Für eine reine
Lesefreigabe das Flag weglassen und keine schreibbaren Felder freigeben.

Nicht versionierte DataObjects benötigen zusätzlich `immediate_writes: true`.
Ihre Änderungen wirken sofort; die Antwort kennzeichnet sie mit `immediate`
statt `draft`.

Native Fremdschlüssel benötigen einen `reference_type` mit dem Alias eines
freigegebenen Zieltyps und passende Sichtbarkeitsrechte. Unterstützt werden
passende nicht polymorphe `has_one`-Beziehungen, keine beliebigen Integer-IDs.
Systemfelder sind nicht schreibbar. HTMLText-/HTMLVarchar-Inhalte werden auch
ohne ausdrückliches `html`-Flag bereinigt.

Die konfigurierten URLs müssen zu den Routen passen. Standardmäßig gelten
`/mcp`, `/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke` und
`/mcp-grants` sowie die zugehörigen OAuth-Metadatenrouten. Andere Resource- oder
Issuer-Pfade erfordern zusätzlich angepasste Director- und Well-known-Routen;
eine URL-Konfiguration allein legt keine neuen Routen an.

## Berechtigungen zuweisen

Die Benutzergruppe benötigt den normalen CMS-Zugang, die nativen Rechte auf
die betroffenen Inhalte und die zusätzlichen MCP-Rechte:

| OAuth-Scope | Silverstripe-Berechtigung |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

Eine Operation ist nur erlaubt, wenn Client-Freigabe, genehmigter OAuth-Scope,
aktuelle Benutzerrechte, native Datensatzrechte und Modell-/Feldfreigabe
zusammenpassen. Ein früher genehmigter Token konserviert keine inzwischen
entzogenen Rechte. Eine vorhandene CMS-Session ersetzt keinen Bearer-Token.

## MCP-Client verbinden

### OAuth und Callback-Adressen

Clients werden administrativ vorregistriert; es gibt keine dynamische
Client-Registrierung. Öffentliche Clients benötigen kein Client-Secret.
Vertrauliche Clients erhalten `secret_hash`, erzeugt mit `password_hash()`;
kein Klartext-Secret in YAML speichern.

Die tatsächlich angeforderte Callback-URI registrieren, einschließlich Pfad
und abschließendem Schrägstrich. Wildcards sind nicht erlaubt. Für HTTP mit
der literalen Loopback-IP `127.0.0.1` oder `[::1]` erlaubt RFC 8252 lediglich
einen abweichenden lokalen Port. Schema, IP, Pfad, Query und Fragment müssen
weiterhin passen. Diese Ausnahme gilt nicht für den Hostnamen `localhost`.
Ein bereits ausgestellter Code bleibt beim Token-Austausch an die tatsächlich
angeforderte Redirect-URI und den PKCE-Verifier gebunden.

### MCP Inspector

Für den Inspector beispielsweise `mcp-inspector.json` anlegen:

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

Mit einer für Inspector 2.16.0 unterstützten Node-Version:

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Im Browser normal bei Silverstripe anmelden und Client sowie Rechte prüfen.
Der Einstieg fordert nur Lesezugriff an. Eine Schreiboperation ohne den
erforderlichen Scope liefert `403 insufficient_scope`. Unterstützt der Client
die Rechteerweiterung, startet er nach Bestätigung eine neue Browser-Freigabe
und wiederholt anschließend die Operation. Bestehende Tokens werden nicht
still erweitert. Clients ohne diese Funktion müssen die erforderlichen Scopes
ausdrücklich in ihrer Konfiguration anfordern.

### VS Code

Beispiel für `.vscode/mcp.json`:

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

In VS Code 1.111.0 die vorregistrierte Client-ID über
**Add Client Registration Details** eingeben. Ein `oauth.clientId`-Eintrag in
dieser Datei wird von dieser Version nicht unterstützt. Für einen öffentlichen
Client das optionale Secret leer lassen.

Für einen solchen Client beispielsweise unter `clients` ergänzen:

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

Nur die tatsächlich verwendeten Callback-Adressen freigeben. Die native
Loopback-Anfrage enthält den abschließenden `/`, auch wenn der
Registrierungsdialog ihn nicht anzeigt. Bei unmittelbar folgender
Rechteerweiterung kann VS Code einen anderen lokalen Port verwenden; dafür
gilt die oben beschriebene Ausnahme.

Browser-Anmeldung, explizite Rechtefreigabe und Draft-Operationen wurden mit
dem nativen VS-Code-MCP-Client über dessen öffentliche Tool-API ausgeführt.
Ein modellgenerierter Copilot-Chat-Ablauf ist damit nicht separat abgenommen.

## Redaktioneller Arbeitsablauf

1. Mit der konfigurierten MCP-Adresse und Client-ID verbinden und die
   Browser-Anmeldung abschließen.
2. Mit `cms_capabilities` und `cms_types` die erlaubten Operationen, Typen,
   Felder und gegebenenfalls Sprachen ermitteln.
3. Inhalte mit `cms_records_list` suchen und mit `cms_record_get` lesen.
4. Vor einer Änderung die aktuelle `revision` lesen und als
   `expectedRevision` an `cms_record_update` übergeben.
5. Versionierte Änderungen anschließend über den normalen CMS-Prozess prüfen
   und veröffentlichen. MCP selbst bietet keine Veröffentlichung an.

Die folgenden JSON-Beispiele sind **Tool-Argumente**, keine vollständigen
JSON-RPC-Anfragen. Beispiel für `cms_record_get`:

```json
{
  "type": "page",
  "id": 123
}
```

Für `cms_record_update`:

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Überarbeiteter Titel"
  },
  "expectedRevision": "<revision aus der letzten Leseantwort>"
}
```

Den Revisionsplatzhalter durch den vollständigen zurückgegebenen Wert ersetzen.
Bei einem Konflikt erneut lesen und die Änderung fachlich abgleichen; nicht
blind mit einer neuen Revision wiederholen.

Für `cms_record_create`:

```json
{
  "type": "page",
  "values": {
    "Title": "Neue Seite",
    "Content": "<p>Ein neuer Entwurf.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` muss auf einen erlaubten Zielkontext zeigen. Einen neuen
Idempotenzschlüssel pro beabsichtigtem Anlegen verwenden; beim Wiederholen
derselben Anfrage denselben Schlüssel und dieselben Argumente beibehalten.
Erlaubt sind 16–100 Buchstaben aus dem ASCII-Zeichensatz, Ziffern, `_` oder `-`.

Listen liefern höchstens 100 Datensätze pro Aufruf. Auch eine leere Ergebnisseite
kann einen Fortsetzungscursor enthalten, weil unzugängliche Kandidaten
ausgefiltert werden. Bei lokalisierten Operationen zusätzlich `locale`
übergeben.

## Fluent optional verwenden

Nach Installation des Fluent-Adapters eine ausdrückliche Sprachliste festlegen:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Die Codes an die Sprachen des Projekts anpassen. Die native
Fluent-Konfiguration der Modelle erfolgt unabhängig davon.
Benutzer benötigen zusätzlich die nativen Fluent-Rechte für die gewählte
Sprache. Lokalisierte Inhaltsoperationen verlangen eine ausdrückliche
`locale`, beispielsweise `"locale": "de_DE"`. Erlaubte Sprachcodes stehen in
`cms_capabilities.locales`.

Leseantworten unterscheiden mit `translation_exists`, `field_locales` und
Fallback-Angaben zwischen gespeicherter Übersetzung und Ersatzwerten.
Eine Quelle `null` bezeichnet einen unlokalisierten Ausgangswert.

Neue Datensätze können in einer ausdrücklich gewählten Sprache angelegt
werden. **Fehlt einem bestehenden Datensatz die Zielübersetzung, bleibt er
über MCP in dieser Sprache schreibgeschützt.** Die Übersetzung zuerst im CMS
anlegen. Gemeinsam genutzte Felder sind mit dem Standardadapter nicht
schreibbar; so verändert ein vermeintlich sprachbezogener Patch keine anderen
Sprachen.

## Elemental optional verwenden

Nach Installation des Elemental-Adapters jeden konkreten Blocktyp freigeben,
beispielsweise zusätzlich unter `ServerConfiguration.types`:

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

Die Eigentümerseite ebenfalls freigeben und deren vorhandenen Typeintrag um
die erlaubten Beziehungsnamen ergänzen:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Den bestehenden `page`-Eintrag samt Feldfreigaben und geprüftem Schreibvertrag
erweitern, nicht durch diesen Ausschnitt ersetzen. Der Beziehungsname muss zum
tatsächlichen Seitenmodell passen. Ohne `elemental_areas` sind keine Bereiche
freigegeben.

`ext_elemental_areas` erhält ein `arguments`-Objekt mit `page_type` und
`page_id`. Das Tool liefert die benannten Bereiche, ihre Blöcke und eine
Bereichsrevision. Ein neuer Block wird über `cms_record_create` mit dem
freigegebenen Block-Alias und
`placement: {"page_id": 123, "area_id": 456}` angehängt.

`ext_elemental_reorder` benötigt innerhalb von `arguments` die Werte
`page_type`, `page_id`, `area_id`, `expected_revision` und `ids`.
`ids` muss die vollständige, eindeutige Menge aller Block-IDs des Bereichs in
der gewünschten Reihenfolge enthalten. Ein optionales `locale` steht außerhalb
von `arguments`. Nicht freigegebene oder unzugängliche Blöcke verhindern eine
Sortierung; es gibt keine blinde Teilumsortierung.

Verwaiste oder widersprüchlich zugeordnete Bereiche werden abgelehnt,
gemeinsam genutzte Bereiche sind schreibgeschützt. Mit Fluent müssen
Seiten-/Bereichsbeziehungen lokalisiert und Bereiche pro gespeicherter
Übersetzung getrennt sein, auch gegenüber Sprachen außerhalb der MCP-Liste.

## Zugriffe widerrufen und Protokolle verwalten

Benutzer können unter `/mcp-grants` ihre eigenen Freigaben einsehen und
widerrufen. Clients können außerdem den OAuth-Widerrufsendpunkt verwenden.
Administratoren sehen unveränderliche Zugriffs- und Audit-Metadaten im
entsprechenden MCP-Verwaltungsbereich.

Protokolliert werden unter anderem Operation, Ergebnis, Benutzer-/Clientbezug,
Datensatz, Sprache, Stage und geänderte Feldnamen, nicht die Inhaltswerte,
Tokens oder Authorization-Header. Auch Metadaten benötigen ein
Datenschutz-, Zugriffs- und Aufbewahrungskonzept. Ist das verpflichtende
Audit-Logging nicht verfügbar, werden betroffene Operationen abgelehnt.

Die Bereinigung regelmäßig in begrenzten Durchläufen ausführen. Dafür einen
bestehenden Administrator ausdrücklich konfigurieren:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

Standardmäßig beträgt die Audit-Aufbewahrung 90 Tage. Pro Kategorie werden
höchstens 1000 Einträge je Durchlauf entfernt; bei Rückstand mehrere Batches
einplanen. Abgelaufene Einträge verschwinden nicht allein durch ihr Ablaufdatum.

## Andere Module anbinden

Gewöhnliche DataObjects können über ausdrückliche Typ- und Feldfreigaben
eingebunden werden, sofern ihre nativen Rechte und Schreib-Hooks geeignet sind.
Für besondere Platzierungs- oder Eigentumsregeln dient `ModelAdapter`, für
Sprachkontexte `LocaleContext`.

Zusätzliche Tools implementieren `ToolProvider` und werden unter
`ServerConfiguration.providers` registriert. Toolnamen müssen eindeutig sein
und mit `ext_` beginnen. Die Registrierung verlangt einen unterstützten Scope,
einen Handler und ein striktes Objektschema. Zentrale Prüfungen für Identität,
Scopes, Benutzerrechte, Limits, Kontext, Transaktionen und Audit bleiben aktiv.

Provider sind vertrauenswürdiger PHP-Anwendungscode, **keine Sandbox**.
Sie müssen für alle betroffenen Datensätze native Rechte und die gemeinsamen
Policies anwenden. Einzelheiten stehen im Abschnitt
[Extensions der englischen README](../../README.md#extensions).

## Fehler und Grenzen

| Situation | Vorgehen |
|---|---|
| Keine Typen oder Felder sichtbar | Modell-/Feldfreigaben, Benutzerrechte und Scopes prüfen. |
| `invalid_client` beim Anmelden | Client-ID, Aktivierung und tatsächliche Callback-URI einschließlich `/` prüfen. |
| HTTP 401 | Neu anmelden; Ablauf, Widerruf, Konto- und Clientstatus prüfen. Eine CMS-Session allein genügt nicht. |
| `403 insufficient_scope` | Den erforderlichen freigegebenen Scope ausdrücklich neu autorisieren. |
| Schreibzugriff trotz Scope verweigert | Native Rechte, `reviewed_writes`, Feldregeln, Sprache und Eigentum prüfen. |
| Revisionskonflikt | Erneut lesen und konkurrierende Änderungen abgleichen. |
| HTTP 429 | Rate-Limit abwarten; hinter Proxies auch das gemeinsame IP-Budget beachten. |
| HTTP 503 | Audit-/Datenbankinfrastruktur prüfen; keine automatische Rechteerweiterung erwarten. |
| Ergebnis zu groß | Kleinere Listen anfordern oder die Feldfreigabe sinnvoll begrenzen. Übergroße Mutationen werden zurückgerollt. |

Standardgrenzen sind 1 MiB Anfragegröße, 4 MiB SDK-kodiertes Tool-Ergebnis,
120 Anfragen pro Minute und Gegenstellen-IP, 60 pro Benutzer bzw. Client und
20 Mutationen pro Benutzer bzw. Client. Access-Tokens gelten zehn Minuten,
Autorisierungscodes zwei Minuten, Grant-Familien absolut sieben Tage.

Nicht angeboten werden Veröffentlichung, Löschung, Uploads, Remote-Fetches,
Seitenverschiebungen, Klassenwechsel, Blocktransfers, generische Many-many-
Bearbeitung oder Massenänderungen. Ein MCP-Client kann autorisierte Inhalte
an seinen KI-Anbieter weiterreichen; die Auswahl und Datenschutzbewertung des
Clients gehören deshalb zur Projektfreigabe.
