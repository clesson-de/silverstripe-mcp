# Nederlandse handleiding: Silverstripe CMS MCP

Met deze module kunnen MCP-clients vrijgegeven Silverstripe-content lezen,
aanmaken en bewerken zonder de CMS-editor te openen. Inloggen gebeurt nog
steeds via de normale inlogpagina van Silverstripe. Voer CMS-wachtwoorden
nooit in een chat of in de configuratie van een MCP-client in.

**Status:** niet-gepubliceerde voorlopige versie. Controleer vóór gebruik in
productie de projectspecifieke schrijfhooks, de proxy-/TLS-configuratie, de
rechten en het gedrag onder belasting in de daadwerkelijke doelomgeving.

De [Engelstalige README](../../README.md) blijft de technische referentie.
Andere talen: [English](../en/userguide.md) · [Deutsch](../de/userguide.md) ·
[Français](../fr/userguide.md) · [Italiano](../it/userguide.md) · [Español](../es/userguide.md).

## Inhoud

- [Modules en vereisten](#modules-en-vereisten)
- [Installatie](#installatie)
- [Sleutels en beheer](#sleutels-en-beheer)
- [Content en clients vrijgeven](#content-en-clients-vrijgeven)
- [Rechten toewijzen](#rechten-toewijzen)
- [Een MCP-client verbinden](#een-mcp-client-verbinden)
- [Redactionele werkwijze](#redactionele-werkwijze)
- [Fluent gebruiken (optioneel)](#fluent-gebruiken-optioneel)
- [Elemental gebruiken (optioneel)](#elemental-gebruiken-optioneel)
- [Toegang intrekken en logboeken beheren](#toegang-intrekken-en-logboeken-beheren)
- [Andere modules koppelen](#andere-modules-koppelen)
- [Fouten en grenzen](#fouten-en-grenzen)

## Modules en vereisten

| Pakket | Functie |
|---|---|
| `clesson-de/silverstripe-mcp` | MCP-server, OAuth en algemene contentbewerkingen |
| `clesson-de/silverstripe-mcp-fluent` | Optionele taal- en vertaalregels voor Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Optionele gebieden, blokken en sortering voor Elemental 6 |

De core heeft Fluent noch Elemental nodig. Een geïnstalleerde adapter geeft nog
geen content vrij: modellen, velden, clients en eventueel talen en
Elemental-gebieden moeten uitdrukkelijk worden geconfigureerd.

Vereist zijn PHP 8.5, Silverstripe 6.1+ en MySQL/MariaDB met transacties en
advisory locks. De server gebruikt Streamable HTTP.

## Installatie

De pakketten zijn nog niet gepubliceerd. Gebruik voor lokale ontwikkeling
Composer-repositories van het type `path` met een expliciete versie. Voorbeeld
voor de core, als de map naast het applicatieproject staat:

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

Voeg dit toe aan de bestaande `composer.json` zonder de overige inhoud te
vervangen. Pas het pad aan uw eigen mappenstructuur aan en voer daarna uit:

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

Tijdens de ontwikkeling heeft ook elke optionele adapter een eigen
`path`-repository met een expliciete versie nodig.

Gewone installaties zijn **pas na publicatie** bedoeld:

```sh
composer require clesson-de/silverstripe-mcp
```

Indien nodig ook:

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Voer daarna `/dev/build?flush=all` uit in de betreffende ontwikkelomgeving.
De server is aanvankelijk uitgeschakeld en de lijsten met clients en content
zijn leeg. Voer schemawijzigingen in productie door via het gebruikelijke
deploymentproces van het project.

## Sleutels en beheer

Stel vóór het inschakelen deze omgevingsvariabelen in:

| Variabele | Betekenis |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Absoluut pad naar de privé-RSA-sleutel voor ondertekening |
| `MCP_PUBLIC_KEY_PATH` | Absoluut pad naar de bijbehorende openbare RSA-sleutel |
| `MCP_SIGNING_KEY_ID` | Identificatie van de gebruikte ondertekeningssleutel |
| `MCP_ENCRYPTION_KEY` | Base64-gecodeerde willekeurige sleutel van minstens 32 gedecodeerde bytes |

Bewaar beide sleutelbestanden buiten de openbare webmap en maak ze alleen
leesbaar voor de gebruiker die de applicatie uitvoert, bijvoorbeeld met
bestandsrechten `0600`. Neem sleutels en clientgeheimen nooit op in de
repository. Lever de versleutelingssleutel via het geheimenbeheer van de
deployment aan.

HTTPS is verplicht, behalve voor uitdrukkelijk bedoelde lokale ontwikkeling via
loopback. Configureer vertrouwde reverse proxy’s, HTTPS-detectie, veilige
sessiecookies en hostregels op applicatieniveau. Willekeurige
forwarded-headers worden niet vertrouwd. De IP-limiet vóór de authenticatie
gebruikt het adres van de directe verbinding; achter een proxy kan het gedeelde
IP-adres daarom het gezamenlijke budget opgebruiken.

Als u alleen de ondertekeningssleutel wijzigt, worden oude toegangstokens
ongeldig, maar worden opgeslagen toestemmingen (‘grants’) niet ingetrokken:
vernieuwingstokens kunnen nog steeds nieuwe toegangstokens verkrijgen zolang de
versleutelingssleutel gelijk blijft. Trek bestaande grants in vóór een rotatie.
Als u beide sleutels tegelijk wijzigt, is een nieuwe autorisatie nodig.
Overlappende rotatie van meerdere ondertekeningssleutels is niet
geïmplementeerd.

## Content en clients vrijgeven

Voorbeeld voor `app/_config/mcp.yml`; pas domeinen, klassen en clients aan:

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

`page` is een vrij gekozen typealias. Clients gebruiken deze alias, niet de
naam van de PHP-klasse. Alleen uitdrukkelijk vermelde velden worden aangeboden.
Sta alleen origins toe van browserclients die daadwerkelijk worden gebruikt.

**`reviewed_writes: true` is een veiligheidstoezegging van het project**, geen
automatische controle: validatie en schrijfhooks moeten vooraf worden
gecontroleerd op publicaties, onbedoelde wijzigingen van andere records en
externe neveneffecten. Een databasetransactie kan e-mails, webhooks en
wijzigingen in het bestandssysteem niet terugdraaien. Laat de vlag voor
alleen-lezen toegang weg en geef geen schrijfbare velden vrij.

DataObjects zonder versiebeheer hebben daarnaast `immediate_writes: true` nodig.
Wijzigingen daarin zijn direct van kracht; het antwoord markeert ze met
`immediate` in plaats van `draft`.

Native externe sleutels hebben een `reference_type` nodig met de alias van een
vrijgegeven doeltype en de bijbehorende weergaverechten. Passende
niet-polymorfe `has_one`-relaties worden ondersteund, willekeurige integer-ID’s
niet. Systeemvelden zijn niet schrijfbaar. HTMLText-/HTMLVarchar-content wordt
ook zonder uitdrukkelijke `html`-vlag opgeschoond.

De geconfigureerde URL’s moeten overeenkomen met de routes. Standaard zijn dat
`/mcp`, `/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke` en
`/mcp-grants`, plus de bijbehorende routes voor OAuth-metadata. Andere paden
voor de resource of uitgever vereisen ook aangepaste Director- en
well-known-routes; alleen een URL configureren maakt geen nieuwe routes aan.

## Rechten toewijzen

De gebruikersgroep heeft de normale CMS-toegang, de native rechten voor de
betreffende content en de aanvullende MCP-rechten nodig:

| OAuth-scope | Silverstripe-recht |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

Een bewerking is alleen toegestaan als de clientconfiguratie, de goedgekeurde
OAuth-scope, de actuele gebruikersrechten, de native rechten voor het record en
de vrijgave van model en veld met elkaar overeenstemmen. Een eerder goedgekeurd
token behoudt geen rechten die inmiddels zijn ingetrokken. Een bestaande
CMS-sessie vervangt geen bearer-token.

## Een MCP-client verbinden

### OAuth en callbackadressen

Clients worden vooraf door een beheerder geregistreerd; dynamische
clientregistratie is er niet. Openbare clients hebben geen clientgeheim nodig.
Vertrouwelijke clients krijgen een `secret_hash` die met `password_hash()` is
gegenereerd; sla nooit een geheim als platte tekst op in YAML.

Registreer de callback-URI die daadwerkelijk wordt opgevraagd, inclusief het pad
en de afsluitende schuine streep. Jokertekens zijn niet toegestaan. Voor HTTP
met het letterlijke loopback-IP-adres `127.0.0.1` of `[::1]` staat RFC 8252
alleen een afwijkende lokale poort toe. Schema, IP-adres, pad, query en fragment
moeten nog steeds overeenkomen. Deze uitzondering geldt niet voor de hostnaam
`localhost`. Een uitgegeven code blijft bij de tokenuitwisseling gebonden aan de
daadwerkelijk opgevraagde redirect-URI en de PKCE-verifier.

### MCP Inspector

Maak voor de Inspector bijvoorbeeld `mcp-inspector.json` aan:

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

Met een Node-versie die door Inspector 2.16.0 wordt ondersteund:

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Log in de browser normaal in bij Silverstripe en controleer de client en de
rechten. Bij de eerste verbinding wordt alleen leestoegang gevraagd. Een
schrijfbewerking zonder de vereiste scope geeft `403 insufficient_scope` terug.
Als de client het uitbreiden van rechten ondersteunt, vraagt deze na bevestiging
opnieuw toestemming in de browser en herhaalt daarna de bewerking. Bestaande
tokens worden nooit stilzwijgend uitgebreid. Clients zonder deze functie moeten
de vereiste scopes uitdrukkelijk in hun configuratie aanvragen.

### VS Code

Voorbeeld voor `.vscode/mcp.json`:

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

Voer in VS Code 1.111.0 de vooraf geregistreerde client-ID in via
**Add Client Registration Details**. Deze versie ondersteunt geen vermelding
`oauth.clientId` in dit bestand. Laat het optionele geheim leeg voor een
openbare client.

Voeg voor zo’n client bijvoorbeeld het volgende toe onder `clients`:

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

Sta alleen de callbackadressen toe die daadwerkelijk worden gebruikt. Het native
loopbackverzoek bevat de afsluitende `/`, ook als het registratievenster die
niet toont. Als de rechten direct daarna worden uitgebreid, kan VS Code een
andere lokale poort gebruiken; daarvoor geldt de hierboven beschreven
uitzondering.

Inloggen via de browser, uitdrukkelijke toestemming en Draft-bewerkingen zijn
uitgevoerd met de native MCP-client van VS Code via de openbare tool-API.
Een door een model gegenereerde werkwijze in Copilot Chat is daarmee niet
afzonderlijk goedgekeurd.

## Redactionele werkwijze

1. Maak verbinding met het geconfigureerde MCP-adres en de client-ID en rond het
   inloggen in de browser af.
2. Vraag met `cms_capabilities` en `cms_types` de toegestane bewerkingen, typen,
   velden en eventuele talen op.
3. Zoek content met `cms_records_list` en lees die met `cms_record_get`.
4. Lees vóór een wijziging de actuele `revision` en geef die als
   `expectedRevision` door aan `cms_record_update`.
5. Controleer en publiceer wijzigingen met versiebeheer daarna via het normale
   CMS-proces. MCP zelf biedt geen publicatie aan.

De volgende JSON-voorbeelden zijn **toolargumenten**, geen volledige
JSON-RPC-verzoeken. Voorbeeld voor `cms_record_get`:

```json
{
  "type": "page",
  "id": 123
}
```

Voor `cms_record_update`:

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Herziene titel"
  },
  "expectedRevision": "<revision uit het laatste leesantwoord>"
}
```

Vervang de tijdelijke aanduiding door de volledige ontvangen revisiewaarde. Lees
bij een conflict het record opnieuw en stem de wijzigingen op elkaar af; probeer
het niet blindelings opnieuw met een nieuwe revisie.

Voor `cms_record_create`:

```json
{
  "type": "page",
  "values": {
    "Title": "Nieuwe pagina",
    "Content": "<p>Een nieuw concept.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` moet naar een toegestane doelcontext verwijzen. Gebruik voor elke
gewenste aanmaak een nieuwe idempotentiesleutel; behoud bij het herhalen van
hetzelfde verzoek dezelfde sleutel en dezelfde argumenten. Toegestaan zijn
16–100 tekens: ASCII-letters, cijfers, `_` of `-`.

Lijsten leveren maximaal 100 records per aanroep. Ook een lege resultaatpagina
kan een vervolgcursor bevatten, omdat ontoegankelijke kandidaten worden
weggefilterd. Geef bij gelokaliseerde bewerkingen ook `locale` door.

## Fluent gebruiken (optioneel)

Leg na installatie van de Fluent-adapter een uitdrukkelijke lijst met talen
vast:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Pas de codes aan de talen van het project aan. De modellen worden afzonderlijk
in Fluent geconfigureerd. Gebruikers hebben ook de native Fluent-rechten voor de
gekozen taal nodig. Gelokaliseerde contentbewerkingen vereisen een
uitdrukkelijke `locale`, bijvoorbeeld `"locale": "de_DE"`. De toegestane
taalcodes staan in `cms_capabilities.locales`.

Leesantwoorden maken met `translation_exists`, `field_locales` en
fallbackgegevens onderscheid tussen een opgeslagen vertaling en vervangende
waarden. Een bron `null` duidt op een niet-gelokaliseerde oorspronkelijke
waarde.

Nieuwe records kunnen in een uitdrukkelijk gekozen taal worden aangemaakt.
**Als een bestaand record geen opgeslagen vertaling in de doeltaal heeft, blijft
het via MCP in die taal alleen-lezen.** Maak de vertaling eerst aan in het CMS.
Gedeelde velden zijn met de standaardadapter niet schrijfbaar; zo wijzigt een
ogenschijnlijk taalgebonden patch geen andere talen.

## Elemental gebruiken (optioneel)

Geef na installatie van de Elemental-adapter elk concreet bloktype vrij,
bijvoorbeeld door het toe te voegen onder `ServerConfiguration.types`:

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

Geef ook de pagina vrij waartoe de blokken behoren en vul het bestaande type aan
met de toegestane relatienamen:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Breid de bestaande vermelding `page` met haar velden en gecontroleerde
schrijfafspraak uit; vervang die niet door dit fragment. De relatienaam moet
overeenkomen met het daadwerkelijke paginamodel. Zonder `elemental_areas` zijn
er geen gebieden vrijgegeven.

`ext_elemental_areas` krijgt een `arguments`-object met `page_type` en
`page_id`. De tool levert de benoemde gebieden, hun blokken en een
gebiedsrevisie. Een nieuw blok wordt achteraan toegevoegd via
`cms_record_create` met de vrijgegeven blokalias en
`placement: {"page_id": 123, "area_id": 456}`.

`ext_elemental_reorder` heeft binnen `arguments` de waarden `page_type`,
`page_id`, `area_id`, `expected_revision` en `ids` nodig. `ids` moet de
volledige set van alle blok-ID’s van het gebied bevatten, zonder duplicaten en
in de gewenste volgorde. Een optionele `locale` staat buiten `arguments`.
Niet-vrijgegeven of ontoegankelijke blokken verhinderen het sorteren; er wordt
nooit blindelings een deel van de blokken verplaatst.

Verweesde gebieden en gebieden met tegenstrijdige eigenaren worden geweigerd;
gedeelde gebieden zijn alleen-lezen. Met Fluent moeten de relaties tussen pagina
en gebied gelokaliseerd zijn en heeft elke opgeslagen vertaling een eigen gebied
nodig, ook ten opzichte van talen buiten de MCP-lijst.

## Toegang intrekken en logboeken beheren

Gebruikers kunnen onder `/mcp-grants` hun eigen toestemmingen bekijken en
intrekken. Clients kunnen ook het OAuth-eindpunt voor intrekking gebruiken.
Beheerders zien onveranderlijke toegangs- en auditmetadata in het betreffende
MCP-beheergedeelte.

Onder meer de bewerking, het resultaat, de gebruiker/client, het record, de
taal, de stage en de namen van gewijzigde velden worden vastgelegd, maar niet de
contentwaarden, tokens of Authorization-headers. Ook metadata vereisen een
beleid voor privacy, toegang en bewaring. Als de verplichte auditregistratie
niet beschikbaar is, worden de betreffende bewerkingen geweigerd.

Voer de opschoning regelmatig in beperkte batches uit. Configureer daarvoor
uitdrukkelijk een bestaande beheerder:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

Auditgegevens worden standaard 90 dagen bewaard. Per categorie worden maximaal
1000 items per uitvoering verwijderd; plan bij een achterstand meerdere batches.
Verlopen items verdwijnen niet vanzelf door hun vervaldatum.

## Andere modules koppelen

Gewone DataObjects kunnen met een uitdrukkelijke vrijgave van typen en velden
worden gekoppeld, mits hun native rechten en schrijfhooks geschikt zijn. Gebruik
`ModelAdapter` voor bijzondere regels rond plaatsing of eigendom en
`LocaleContext` voor taalcontexten.

Aanvullende tools implementeren `ToolProvider` en worden onder
`ServerConfiguration.providers` geregistreerd. Toolnamen moeten uniek zijn en
met `ext_` beginnen. Voor de registratie zijn een ondersteunde scope, een
handler en een strikt objectschema nodig. De centrale controles op identiteit,
scopes, gebruikersrechten, limieten, context, transacties en audit blijven
actief.

Providers zijn vertrouwde PHP-applicatiecode, **geen sandbox**. Ze moeten voor
alle betrokken records de native rechten en de gemeenschappelijke policy’s
toepassen. Meer informatie staat in het gedeelte
[Extensions van de Engelstalige README](../../README.md#extensions).

## Fouten en grenzen

| Situatie | Oplossing |
|---|---|
| Geen typen of velden zichtbaar | Controleer de vrijgave van modellen/velden, de gebruikersrechten en scopes. |
| `invalid_client` bij het inloggen | Controleer de client-ID, of de client is ingeschakeld en de daadwerkelijke callback-URI inclusief `/`. |
| HTTP 401 | Log opnieuw in; controleer vervaldatum, intrekking, account- en clientstatus. Alleen een CMS-sessie is niet voldoende. |
| `403 insufficient_scope` | Autoriseer de vereiste vrijgegeven scope uitdrukkelijk opnieuw. |
| Schrijftoegang geweigerd ondanks scope | Controleer native rechten, `reviewed_writes`, veldregels, taal en eigendom. |
| Revisieconflict | Lees het record opnieuw en stem gelijktijdige wijzigingen op elkaar af. |
| HTTP 429 | Wacht tot de limiet is verstreken; houd achter proxy’s ook rekening met het gedeelde IP-budget. |
| HTTP 503 | Controleer de audit-/database-infrastructuur; verwacht geen automatische uitbreiding van rechten. |
| Resultaat te groot | Vraag kortere lijsten op of beperk de vrijgegeven velden. Te grote mutaties worden teruggedraaid. |

De standaardlimieten zijn 1 MiB per verzoek, 4 MiB voor een door de SDK
gecodeerd toolresultaat, 120 verzoeken per minuut per IP-adres van de directe
verbinding, 60 per gebruiker en per client en 20 mutaties per minuut per
gebruiker en per client. Toegangstokens zijn tien minuten geldig,
autorisatiecodes twee minuten en grantfamilies in totaal maximaal zeven dagen.

Niet aangeboden worden publicatie, verwijdering, uploads, het ophalen van
externe content, het verplaatsen van pagina’s, klassewijzigingen, het
overdragen van blokken, generieke many-many-bewerking en bulkwijzigingen. Een
MCP-client kan geautoriseerde content doorgeven aan zijn AI-aanbieder; de keuze
en privacybeoordeling van de client horen daarom bij de goedkeuring van het
project.
