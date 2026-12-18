# Guida in italiano: Silverstripe CMS MCP

Il modulo consente ai client MCP di leggere, creare e modificare i contenuti
Silverstripe esplicitamente esposti, senza aprire l'editor del CMS.
L'autenticazione avviene sempre tramite la normale pagina di accesso di
Silverstripe. Non inserire mai le password del CMS in una chat o nella
configurazione di un client MCP.

**Stato:** versione preliminare non pubblicata. Prima dell'uso in produzione,
verificare gli hook di scrittura del progetto, la configurazione proxy/TLS,
i permessi e il comportamento sotto carico nell'ambiente di destinazione reale.

Il [README in inglese](../../README.md) rimane il riferimento tecnico.
Altre lingue: [English](../en/userguide.md) · [Deutsch](../de/userguide.md) ·
[Français](../fr/userguide.md) · [Nederlands](../nl/userguide.md) · [Español](../es/userguide.md).

## Indice

- [Moduli e requisiti](#moduli-e-requisiti)
- [Installazione](#installazione)
- [Chiavi e gestione operativa](#chiavi-e-gestione-operativa)
- [Esporre contenuti e autorizzare client](#esporre-contenuti-e-autorizzare-client)
- [Assegnare i permessi](#assegnare-i-permessi)
- [Collegare un client MCP](#collegare-un-client-mcp)
- [Flusso di lavoro editoriale](#flusso-di-lavoro-editoriale)
- [Usare Fluent opzionalmente](#usare-fluent-opzionalmente)
- [Usare Elemental opzionalmente](#usare-elemental-opzionalmente)
- [Revocare gli accessi e gestire i log](#revocare-gli-accessi-e-gestire-i-log)
- [Integrare altri moduli](#integrare-altri-moduli)
- [Errori e limiti](#errori-e-limiti)

## Moduli e requisiti

| Pacchetto | Funzione |
|---|---|
| `clesson-de/silverstripe-mcp` | Server MCP, OAuth e operazioni generali sui contenuti |
| `clesson-de/silverstripe-mcp-fluent` | Regole opzionali di lingua e traduzione per Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Aree, blocchi e ordinamento opzionali per Elemental 6 |

Il core non richiede né Fluent né Elemental. Installare un adattatore non espone
contenuti: modelli, campi, client e, dove necessario, lingue e aree Elemental
devono essere configurati esplicitamente.

Sono richiesti PHP 8.5, Silverstripe 6.1+ e MySQL/MariaDB con transazioni e
lock consultivi («advisory locks»). Il server utilizza Streamable HTTP.

## Installazione

I pacchetti non sono ancora pubblicati. Per lo sviluppo locale, utilizzare
repository Composer di tipo `path` con una versione esplicita.
Esempio per il core, se la sua directory si trova accanto al progetto applicativo:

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

Integrare la voce nel `composer.json` esistente senza sostituire il resto.
Adattare il percorso alla propria struttura di directory, quindi eseguire:

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

Durante lo sviluppo, anche ciascun adattatore opzionale richiede un proprio
repository `path` e una versione esplicita.

Le installazioni ordinarie sono previste **solo dopo la pubblicazione**:

```sh
composer require clesson-de/silverstripe-mcp
```

Se necessario, aggiungere:

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Eseguire poi `/dev/build?flush=all` nell'ambiente di sviluppo interessato.
Il server è inizialmente disabilitato e gli elenchi di client e contenuti sono
vuoti. In produzione, applicare le modifiche allo schema tramite il normale
processo di deployment del progetto.

## Chiavi e gestione operativa

Prima dell'attivazione, impostare queste variabili d'ambiente:

| Variabile | Significato |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Percorso assoluto della chiave privata RSA di firma |
| `MCP_PUBLIC_KEY_PATH` | Percorso assoluto della corrispondente chiave pubblica RSA |
| `MCP_SIGNING_KEY_ID` | Identificatore della chiave di firma utilizzata |
| `MCP_ENCRYPTION_KEY` | Chiave casuale codificata in Base64, con almeno 32 byte decodificati |

Conservare entrambi i file delle chiavi fuori dalla directory web pubblica,
leggibili solo dall'utente che esegue l'applicazione, ad esempio con permessi
`0600`. Non inserire mai chiavi o segreti dei client nel repository.
Fornire la chiave di cifratura tramite il gestore dei segreti del deployment.

HTTPS è obbligatorio, tranne per lo sviluppo locale su loopback esplicitamente
previsto. Configurare reverse proxy attendibili, rilevamento HTTPS, cookie di
sessione sicuri e regole Host a livello applicativo. Header di inoltro arbitrari
non sono considerati attendibili. Il limite IP prima dell'autenticazione usa
l'indirizzo del peer diretto: dietro un proxy, il suo IP condiviso può quindi
esaurire il budget comune.

Cambiare solo la chiave di firma invalida i vecchi token di accesso, ma non
revoca le autorizzazioni OAuth memorizzate («grant»): i token di rinnovo possono
ancora ottenere nuovi token di accesso se la chiave di cifratura non cambia.
Revocare i grant prima di una rotazione. Cambiare entrambe le chiavi impone
una nuova autorizzazione. La rotazione con sovrapposizione di più chiavi di
firma non è implementata.

## Esporre contenuti e autorizzare client

Esempio per `app/_config/mcp.yml`; adattare domini, classi e client:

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

`page` è un alias di tipo scelto liberamente. I client usano l'alias, non il
nome della classe PHP. Sono offerti solo i campi elencati esplicitamente.
Autorizzare soltanto le origini dei client web effettivamente utilizzati.

**`reviewed_writes: true` è un impegno di sicurezza del progetto**, non una
verifica automatica. Prima occorre esaminare validazione e hook di scrittura
per individuare pubblicazioni, modifiche involontarie ad altri record ed
effetti esterni. Una transazione non può annullare e-mail, webhook o operazioni
sul file system. Per l'accesso in sola lettura, omettere il flag e non esporre
campi modificabili.

I DataObject non versionati richiedono anche `immediate_writes: true`.
Le modifiche hanno effetto immediato; la risposta indica `immediate`
anziché `draft`.

Le chiavi esterne native richiedono un `reference_type` con l'alias di un tipo
di destinazione esposto e i relativi permessi di visibilità. Sono supportate
relazioni native `has_one` compatibili e non polimorfiche, non ID interi
arbitrari. I campi di sistema non sono modificabili. I contenuti
HTMLText/HTMLVarchar vengono sanificati anche senza il flag `html`.

Gli URL configurati devono corrispondere alle route. Valori predefiniti:
`/mcp`, `/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke`,
`/mcp-grants` e le relative route dei metadati OAuth. Percorsi diversi per
risorsa o issuer richiedono anche route Director e Well-known adattate;
configurare un URL non crea nuove route.

## Assegnare i permessi

Il gruppo utenti necessita del normale accesso al CMS, dei permessi nativi sui
contenuti interessati e dei permessi MCP aggiuntivi:

| Scope OAuth | Permesso Silverstripe |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

Un'operazione è consentita solo se coincidono client autorizzato, scope
approvato, permessi attuali dell'utente, diritti nativi sul record ed esposizione
di modelli/campi. Un vecchio token non conserva diritti revocati in seguito.
Una sessione CMS non sostituisce un token Bearer.

## Collegare un client MCP

### OAuth e indirizzi di callback

I client devono essere preregistrati da un amministratore; non è disponibile
la registrazione dinamica. I client pubblici non richiedono un segreto.
I client riservati dichiarano `secret_hash`, generato con `password_hash()`;
non memorizzare segreti in chiaro in YAML.

Registrare l'URI di callback effettivamente richiesta, inclusi percorso e
barra finale. Non sono ammessi caratteri jolly. Per HTTP con l'IP letterale
di loopback `127.0.0.1` o `[::1]`, RFC 8252 consente soltanto una porta locale
diversa. Schema, IP, percorso, query e frammento devono continuare a coincidere.
L'eccezione non vale per il nome `localhost`. Durante lo scambio del codice
con i token, il codice resta vincolato all'URI di redirect effettivamente
richiesta e al verificatore PKCE.

### MCP Inspector

Creare, ad esempio, `mcp-inspector.json`:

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

Con una versione di Node supportata da Inspector 2.16.0:

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Accedere normalmente a Silverstripe nel browser e verificare client e permessi.
L'accesso iniziale richiede solo lettura. Una scrittura senza lo scope richiesto
restituisce `403 insufficient_scope`. Se il client supporta l'ampliamento dei
permessi, dopo la conferma richiede un nuovo consenso nel browser e ripete
l'operazione. I token esistenti non vengono ampliati silenziosamente.
I client senza questa funzione devono richiedere esplicitamente gli scope
necessari nella propria configurazione.

### VS Code

Esempio per `.vscode/mcp.json`:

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

In VS Code 1.111.0 inserire l'ID client preregistrato tramite
**Add Client Registration Details**. Questa versione non supporta
`oauth.clientId` nel file. Per un client pubblico, lasciare vuoto il segreto
opzionale. Aggiungere, ad esempio, questo client alla configurazione esistente:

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

Autorizzare solo gli indirizzi di callback utilizzati. La richiesta loopback
nativa include il `/` finale anche se la finestra di registrazione non lo
mostra. Un ampliamento immediato dei permessi può usare un'altra porta locale;
si applica l'eccezione descritta sopra.

Accesso nel browser, consenso esplicito e operazioni Draft sono stati eseguiti
con il client MCP nativo di VS Code tramite l'API pubblica degli strumenti.
Questo non costituisce una convalida separata di un flusso Copilot Chat
generato da un modello.

## Flusso di lavoro editoriale

1. Collegare il client con indirizzo MCP e ID configurati e completare
   l'accesso nel browser.
2. Consultare `cms_capabilities` e `cms_types` per operazioni, tipi, campi
   e lingue consentiti.
3. Cercare i contenuti con `cms_records_list` e leggerli con `cms_record_get`.
4. Prima di modificare, leggere la `revision` attuale e passarla come
   `expectedRevision` a `cms_record_update`.
5. Verificare e pubblicare le modifiche versionate tramite il normale processo
   del CMS. MCP non offre la pubblicazione.

Gli esempi JSON seguenti sono **argomenti degli strumenti**, non richieste
JSON-RPC complete. Per `cms_record_get`:

```json
{
  "type": "page",
  "id": 123
}
```

Per `cms_record_update`:

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Titolo aggiornato"
  },
  "expectedRevision": "<revision dell'ultima risposta di lettura>"
}
```

Sostituire il segnaposto con il valore completo della revisione ricevuta.
In caso di conflitto, rileggere e riconciliare le modifiche; non ripetere
alla cieca con una nuova revisione.

Per `cms_record_create`:

```json
{
  "type": "page",
  "values": {
    "Title": "Nuova pagina",
    "Content": "<p>Una nuova bozza.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` deve indicare un contesto di destinazione consentito. Usare una
nuova chiave di idempotenza per ogni creazione desiderata; per ripetere la
stessa richiesta, conservare chiave e argomenti identici. Sono ammessi da
16 a 100 caratteri: lettere ASCII, cifre, `_` o `-`.

Gli elenchi restituiscono al massimo 100 record per chiamata. Anche una pagina
vuota può contenere un cursore di continuazione, perché i candidati
inaccessibili vengono filtrati. Aggiungere `locale` alle operazioni localizzate.

## Usare Fluent opzionalmente

Dopo aver installato l'adattatore Fluent, dichiarare le lingue consentite:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Adattare i codici alle lingue del progetto. Configurare separatamente i modelli
in Fluent. Gli utenti necessitano anche dei permessi nativi Fluent per la
lingua scelta. Le operazioni localizzate richiedono un `locale` esplicito,
ad esempio `"locale": "de_DE"`. I codici consentiti si trovano in
`cms_capabilities.locales`.

Le risposte di lettura distinguono traduzione persistita e valori di fallback
tramite `translation_exists`, `field_locales` e informazioni di fallback.
Una fonte `null` indica il valore originale non localizzato.

I nuovi record possono essere creati in una lingua esplicita.
**Se manca la traduzione di destinazione persistita, un record esistente resta
di sola lettura tramite MCP in quella lingua.** Creare prima la traduzione
nel CMS. L'adattatore standard non consente di modificare campi condivisi,
evitando che una patch apparentemente localizzata cambi altre lingue.

## Usare Elemental opzionalmente

Dopo aver installato l'adattatore Elemental, esporre ogni tipo concreto di
blocco, ad esempio aggiungendolo a `ServerConfiguration.types`:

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

Esporre anche la pagina proprietaria e aggiungere i nomi delle relazioni
consentite alla voce di tipo esistente:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Estendere la voce `page` esistente senza sostituire i campi e il contratto di
scrittura verificato con questo frammento. Il nome della relazione deve
corrispondere al modello reale. Senza `elemental_areas` non si espone alcuna area.

`ext_elemental_areas` riceve un oggetto `arguments` con `page_type` e `page_id`.
Restituisce le aree nominate, i loro blocchi e una revisione dell'area.
Aggiungere un blocco in coda con `cms_record_create`, l'alias del blocco esposto
e `placement: {"page_id": 123, "area_id": 456}`.

`ext_elemental_reorder` richiede in `arguments`: `page_type`, `page_id`,
`area_id`, `expected_revision` e `ids`. `ids` deve contenere l'insieme completo,
senza duplicati, degli ID dei blocchi nell'ordine desiderato.
L'eventuale `locale` è esterno ad `arguments`. Un blocco non esposto o
inaccessibile impedisce l'ordinamento; non è ammesso riordinare parzialmente
alla cieca.

Le aree orfane o con proprietari incoerenti vengono rifiutate; le aree condivise
sono di sola lettura. Con Fluent, localizzare le relazioni pagina/area e
mantenere aree separate per ogni traduzione persistita, anche per lingue fuori
dall'elenco MCP.

## Revocare gli accessi e gestire i log

Gli utenti possono visualizzare e revocare le proprie autorizzazioni in
`/mcp-grants`. I client possono anche usare l'endpoint OAuth di revoca.
Gli amministratori consultano metadati immutabili di accesso e audit nella
sezione di amministrazione MCP.

Vengono registrati operazione, esito, utente/client, record, lingua, stage e
nomi dei campi modificati, ma non valori dei contenuti, token o header
Authorization. Anche i metadati richiedono una politica di privacy, accesso
e conservazione. Se l'audit obbligatorio non è disponibile, le operazioni
interessate vengono rifiutate.

Pianificare periodicamente la pulizia in batch limitati. Configurare
esplicitamente un amministratore esistente:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

La conservazione dell'audit è di 90 giorni per impostazione predefinita.
Ogni esecuzione elimina al massimo 1000 voci per categoria; prevedere più
batch in caso di arretrati. La data di scadenza non elimina automaticamente
le voci.

## Integrare altri moduli

I normali DataObject possono essere integrati con esposizione esplicita di
tipi e campi, purché permessi nativi e hook di scrittura siano adatti.
Usare `ModelAdapter` per regole particolari di collocazione/proprietà e
`LocaleContext` per i contesti linguistici.

Gli strumenti aggiuntivi implementano `ToolProvider` e si registrano in
`ServerConfiguration.providers`. I nomi univoci devono iniziare con `ext_`.
La registrazione richiede uno scope supportato, un gestore e uno schema
oggetto rigoroso. Restano attivi i controlli centrali di identità, scope,
permessi, limiti, contesto, transazioni e audit.

I provider sono codice PHP applicativo attendibile, **non una sandbox**.
Devono applicare permessi nativi e politiche comuni a tutti i record coinvolti.
Dettagli in [Extensions nel README inglese](../../README.md#extensions).

## Errori e limiti

| Situazione | Azione |
|---|---|
| Nessun tipo o campo visibile | Verificare esposizione di modelli/campi, permessi e scope. |
| `invalid_client` durante l'accesso | Verificare ID client, attivazione e URI di callback reale, incluso `/`. |
| HTTP 401 | Accedere nuovamente; verificare scadenza, revoca, account e client. La sessione CMS non basta. |
| `403 insufficient_scope` | Autorizzare esplicitamente lo scope richiesto e consentito. |
| Scrittura negata nonostante lo scope | Verificare permessi nativi, `reviewed_writes`, regole dei campi, lingua e proprietà. |
| Conflitto di revisione | Rileggere e riconciliare le modifiche concorrenti. |
| HTTP 429 | Attendere la fine della limitazione; dietro proxy controllare anche il budget IP condiviso. |
| HTTP 503 | Verificare audit e database; non aspettarsi un ampliamento automatico dei permessi. |
| Risultato troppo grande | Ridurre elenchi o campi esposti. Le mutazioni troppo grandi vengono annullate. |

Limiti predefiniti: richiesta di 1 MiB, risultato dello strumento codificato
dal SDK di 4 MiB, 120 richieste/minuto per IP del peer, 60 per utente e per
client, 20 mutazioni/minuto per utente e per client. I token di accesso durano
dieci minuti, i codici due minuti e le famiglie di grant hanno una durata
assoluta di sette giorni.

Non sono disponibili pubblicazione, eliminazione, upload, recuperi remoti,
spostamenti di pagine, cambi di classe, trasferimenti di blocchi, modifica
generica many-many o modifiche massive. Un client MCP può inviare contenuti
autorizzati al proprio fornitore di IA: scelta del client e valutazione della
privacy fanno quindi parte dell'approvazione del progetto.
