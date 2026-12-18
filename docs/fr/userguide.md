# Guide en français : Silverstripe CMS MCP

Ce module permet aux clients MCP de lire, créer et modifier les contenus
Silverstripe explicitement exposés, sans ouvrir l'éditeur du CMS.
L'authentification passe toujours par la page de connexion habituelle de
Silverstripe. Ne saisissez jamais le mot de passe du CMS dans une conversation
ou dans la configuration d'un client MCP.

**Statut :** préversion non publiée. Avant toute mise en production, vérifiez
les hooks d'écriture propres au projet, la configuration proxy/TLS, les droits
d'accès et le comportement sous charge dans l'environnement cible réel.

Le [README en anglais](../../README.md) reste la référence technique.
Autres langues : [English](../en/userguide.md) · [Deutsch](../de/userguide.md) ·
[Italiano](../it/userguide.md) · [Nederlands](../nl/userguide.md) · [Español](../es/userguide.md).

## Sommaire

- [Modules et prérequis](#modules-et-prérequis)
- [Installation](#installation)
- [Clés et exploitation](#clés-et-exploitation)
- [Exposer les contenus et autoriser les clients](#exposer-les-contenus-et-autoriser-les-clients)
- [Attribuer les droits](#attribuer-les-droits)
- [Connecter un client MCP](#connecter-un-client-mcp)
- [Flux de travail éditorial](#flux-de-travail-éditorial)
- [Utiliser Fluent en option](#utiliser-fluent-en-option)
- [Utiliser Elemental en option](#utiliser-elemental-en-option)
- [Révoquer les accès et gérer les journaux](#révoquer-les-accès-et-gérer-les-journaux)
- [Intégrer des modules supplémentaires](#intégrer-des-modules-supplémentaires)
- [Erreurs et limites](#erreurs-et-limites)

## Modules et prérequis

| Paquet | Fonction |
|---|---|
| `clesson-de/silverstripe-mcp` | Serveur MCP, OAuth et opérations générales sur les contenus |
| `clesson-de/silverstripe-mcp-fluent` | Règles facultatives de langue et de traduction pour Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Zones, blocs et réorganisation facultatifs pour Elemental 6 |

Le cœur ne nécessite ni Fluent ni Elemental. Installer un adaptateur n'expose
aucun contenu : les modèles, champs, clients et, le cas échéant, les langues
et zones Elemental doivent être configurés explicitement.

Prérequis : PHP 8.5, Silverstripe 6.1+ et MySQL/MariaDB avec transactions et
verrous consultatifs (« advisory locks »). Le serveur utilise Streamable HTTP.

## Installation

Les paquets ne sont pas encore publiés. Pour le développement local, utilisez
des dépôts Composer de type `path` avec une version explicite.
Exemple pour le cœur, si son répertoire se trouve à côté du projet applicatif :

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

Intégrez cette entrée au `composer.json` existant sans remplacer son contenu.
Adaptez le chemin à votre arborescence, puis exécutez :

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

Pendant le développement, chaque adaptateur facultatif nécessite également
son propre dépôt `path` et une version explicite.

Les installations standard sont prévues **uniquement après publication** :

```sh
composer require clesson-de/silverstripe-mcp
```

Si nécessaire, ajoutez :

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Exécutez ensuite `/dev/build?flush=all` dans l'environnement de développement
concerné. Le serveur est initialement désactivé ; les listes de clients et de
contenus sont vides. En production, appliquez les changements de schéma via le
processus de déploiement habituel du projet.

## Clés et exploitation

Avant l'activation, définissez ces variables d'environnement :

| Variable | Signification |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Chemin absolu de la clé privée RSA de signature |
| `MCP_PUBLIC_KEY_PATH` | Chemin absolu de la clé publique RSA correspondante |
| `MCP_SIGNING_KEY_ID` | Identifiant de la clé de signature utilisée |
| `MCP_ENCRYPTION_KEY` | Clé aléatoire encodée en Base64, d'au moins 32 octets après décodage |

Placez les deux fichiers de clés hors du répertoire web public et limitez
leur lecture au compte d'exécution, par exemple avec les permissions `0600`.
Ne versionnez jamais les clés ni les secrets clients. Fournissez la clé de
chiffrement via le gestionnaire de secrets du déploiement.

HTTPS est obligatoire, sauf pour le développement local sur interface de
bouclage explicitement prévu. Configurez les reverse proxies de confiance,
la détection HTTPS, les cookies de session sécurisés et les règles Host au
niveau de l'application. Les en-têtes de transfert arbitraires ne sont pas
considérés comme fiables. La limite IP préalable à l'authentification utilise
l'adresse du pair direct : derrière un proxy, son IP partagée peut donc
atteindre le budget commun.

Changer uniquement la clé de signature invalide les anciens jetons d'accès,
mais ne révoque pas les autorisations OAuth enregistrées (« grants ») :
les jetons de renouvellement peuvent encore obtenir de nouveaux jetons
d'accès si la clé de chiffrement reste inchangée. Révoquez les grants avant
une rotation. Changer les deux clés force une nouvelle autorisation.
La rotation avec chevauchement de plusieurs clés de signature n'est pas
implémentée.

## Exposer les contenus et autoriser les clients

Exemple pour `app/_config/mcp.yml` ; adaptez domaines, classes et clients :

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

`page` est un alias de type librement choisi. Les clients utilisent cet alias,
jamais le nom de classe PHP. Seuls les champs explicitement déclarés sont
proposés. N'autorisez que les origines des clients web réellement utilisés.

**`reviewed_writes: true` est un engagement de sécurité du projet**, pas une
vérification automatique. Il faut d'abord examiner la validation et les hooks
d'écriture : publication, modifications involontaires d'autres enregistrements,
effets externes. Une transaction ne peut annuler ni e-mails, ni webhooks,
ni opérations sur le système de fichiers. Pour un accès en lecture seule,
omettez cet indicateur et n'exposez aucun champ modifiable.

Les DataObjects non versionnés nécessitent aussi `immediate_writes: true`.
Leurs modifications prennent effet immédiatement ; la réponse indique
`immediate` au lieu de `draft`.

Les clés étrangères natives nécessitent un `reference_type` contenant l'alias
d'un type cible exposé, ainsi que les droits de visibilité correspondants.
Seules les relations natives `has_one` non polymorphes compatibles sont
acceptées, pas des identifiants entiers arbitraires. Les champs système ne
sont pas modifiables. Les contenus HTMLText/HTMLVarchar sont assainis même
sans indicateur `html` explicite.

Les URL configurées doivent correspondre aux routes. Par défaut : `/mcp`,
`/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke`, `/mcp-grants`
et les routes de métadonnées OAuth associées. D'autres chemins de ressource
ou d'émetteur nécessitent aussi des routes Director et Well-known adaptées ;
configurer une URL ne crée pas de route.

## Attribuer les droits

Le groupe d'utilisateurs doit disposer de l'accès habituel au CMS, des droits
natifs sur les contenus concernés et des droits MCP supplémentaires :

| Scope OAuth | Permission Silverstripe |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

Une opération exige la concordance entre client autorisé, scope approuvé,
droits actuels de l'utilisateur, droits natifs sur l'enregistrement et
exposition des modèles/champs. Un ancien jeton ne conserve pas des droits
retirés depuis. Une session CMS ne remplace pas un jeton Bearer.

## Connecter un client MCP

### OAuth et adresses de retour

Les clients sont préenregistrés par un administrateur ; aucun enregistrement
dynamique n'est proposé. Les clients publics n'ont pas besoin de secret.
Les clients confidentiels déclarent `secret_hash`, généré avec
`password_hash()` ; ne stockez aucun secret en clair dans YAML.

Enregistrez l'URI de retour réellement demandée, y compris le chemin et la barre
oblique finale. Aucun joker n'est autorisé. Pour HTTP avec l'IP littérale de
bouclage `127.0.0.1` ou `[::1]`, RFC 8252 autorise uniquement un port local
différent. Schéma, IP, chemin, requête et fragment doivent rester identiques.
Cette exception ne s'applique pas au nom `localhost`. Lors de l'échange de
jeton, un code émis reste lié à l'URI de redirection réellement demandée et
au vérificateur PKCE.

### MCP Inspector

Créez par exemple `mcp-inspector.json` :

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

Avec une version de Node prise en charge par Inspector 2.16.0 :

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Connectez-vous normalement à Silverstripe dans le navigateur et vérifiez le
client et les droits. L'accès initial demande seulement la lecture. Une
écriture sans le scope requis renvoie `403 insufficient_scope`. Si le client
gère l'extension des droits, il sollicite après confirmation un nouveau
consentement dans le navigateur, puis réessaie l'opération. Les jetons existants
ne sont jamais élargis silencieusement. Sinon, configurez explicitement les
scopes nécessaires dans le client.

### VS Code

Exemple pour `.vscode/mcp.json` :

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

Dans VS Code 1.111.0, saisissez l'identifiant client préenregistré via
**Add Client Registration Details**. Cette version ne prend pas en charge
`oauth.clientId` dans ce fichier. Laissez le secret facultatif vide pour un
client public. Ajoutez par exemple ce client à la configuration existante :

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

N'autorisez que les adresses de retour utilisées. La requête native de bouclage
contient le `/` final, même si le dialogue d'enregistrement ne l'affiche pas.
Une extension immédiate des droits peut utiliser un autre port local ;
l'exception décrite ci-dessus s'applique.

La connexion, le consentement explicite et les opérations Draft ont été
exécutés avec le client MCP natif de VS Code via son API publique d'outils.
Cela ne constitue pas une validation séparée d'un flux Copilot Chat généré
par un modèle.

## Flux de travail éditorial

1. Connectez le client avec l'adresse MCP et l'identifiant configurés, puis
   terminez l'authentification dans le navigateur.
2. Consultez `cms_capabilities` et `cms_types` pour connaître les opérations,
   types, champs et langues autorisés.
3. Recherchez les contenus avec `cms_records_list`, puis lisez-les avec
   `cms_record_get`.
4. Avant toute modification, lisez la `revision` actuelle et transmettez-la
   comme `expectedRevision` à `cms_record_update`.
5. Vérifiez et publiez les modifications versionnées via le processus CMS
   habituel. MCP ne propose pas de publication.

Les exemples JSON suivants sont des **arguments d'outils**, pas des requêtes
JSON-RPC complètes. Pour `cms_record_get` :

```json
{
  "type": "page",
  "id": 123
}
```

Pour `cms_record_update` :

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Titre révisé"
  },
  "expectedRevision": "<revision de la dernière réponse de lecture>"
}
```

Remplacez le texte indicatif par la valeur de révision complète reçue.
En cas de conflit, relisez et rapprochez les modifications ; ne réessayez pas
aveuglément avec une nouvelle révision.

Pour `cms_record_create` :

```json
{
  "type": "page",
  "values": {
    "Title": "Nouvelle page",
    "Content": "<p>Un nouveau brouillon.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` doit désigner un contexte de destination autorisé. Utilisez une
nouvelle clé d'idempotence pour chaque création souhaitée ; pour répéter la
même requête, conservez la même clé et les mêmes arguments. Les clés acceptent
16 à 100 caractères : lettres ASCII, chiffres, `_` ou `-`.

Les listes retournent au plus 100 enregistrements par appel. Même une page vide
peut contenir un curseur de continuation, car les candidats inaccessibles sont
filtrés. Ajoutez `locale` aux opérations localisées.

## Utiliser Fluent en option

Après installation de l'adaptateur Fluent, déclarez les langues autorisées :

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Adaptez ces codes aux langues du projet. Configurez séparément les modèles
dans Fluent. Les utilisateurs ont aussi besoin des droits Fluent natifs pour
la langue choisie. Les opérations localisées exigent un `locale` explicite,
par exemple `"locale": "de_DE"`. Les codes autorisés figurent dans
`cms_capabilities.locales`.

Les réponses de lecture distinguent traduction persistée et valeurs de repli
avec `translation_exists`, `field_locales` et les informations de fallback.
Une source `null` désigne la valeur d'origine non localisée.

Les nouveaux enregistrements peuvent être créés dans une langue explicite.
**Sans traduction cible persistée, un enregistrement existant reste en lecture
seule via MCP dans cette langue.** Créez d'abord cette traduction dans le CMS.
L'adaptateur standard interdit la modification des champs partagés afin qu'un
patch supposé localisé ne modifie pas d'autres langues.

## Utiliser Elemental en option

Après installation de l'adaptateur Elemental, exposez chaque type concret de
bloc, par exemple en complétant `ServerConfiguration.types` :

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

Exposez aussi la page propriétaire et ajoutez les relations autorisées à son
entrée de type existante :

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Complétez l'entrée `page` existante sans remplacer ses champs ni son contrat
d'écriture vérifié par cet extrait. Le nom de relation doit correspondre au
modèle réel. Sans `elemental_areas`, aucune zone n'est exposée.

`ext_elemental_areas` reçoit un objet `arguments` contenant `page_type` et
`page_id`. Il retourne les zones nommées, leurs blocs et une révision de zone.
Ajoutez un bloc avec `cms_record_create`, l'alias du bloc exposé et
`placement: {"page_id": 123, "area_id": 456}` ; le bloc est ajouté à la fin.

`ext_elemental_reorder` exige dans `arguments` : `page_type`, `page_id`,
`area_id`, `expected_revision` et `ids`. `ids` doit contenir l'ensemble complet
et sans doublon des identifiants de blocs, dans l'ordre souhaité.
Un éventuel `locale` se place hors de `arguments`. Un bloc non exposé ou
inaccessible empêche la réorganisation ; aucun tri partiel à l'aveugle
n'est autorisé.

Les zones orphelines ou aux propriétaires incohérents sont refusées ; les
zones partagées sont en lecture seule. Avec Fluent, localisez les relations
page/zone et séparez les zones de chaque traduction persistée, y compris pour
les langues hors de la liste MCP.

## Révoquer les accès et gérer les journaux

Les utilisateurs consultent et révoquent leurs propres autorisations sous
`/mcp-grants`. Les clients peuvent aussi utiliser le point de terminaison OAuth
de révocation. Les administrateurs consultent les métadonnées immuables d'accès
et d'audit dans la section d'administration MCP.

Les événements enregistrent notamment opération, résultat, utilisateur/client,
enregistrement, langue, stage et noms des champs modifiés ; pas les valeurs
de contenu, jetons ou en-têtes Authorization. Les métadonnées nécessitent aussi
une politique de confidentialité, d'accès et de conservation. Une indisponibilité
de l'audit obligatoire entraîne le refus des opérations concernées.

Planifiez régulièrement le nettoyage par lots limités. Configurez explicitement
un administrateur existant :

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

La conservation de l'audit est de 90 jours par défaut. Chaque exécution supprime
au plus 1000 entrées par catégorie ; prévoyez plusieurs lots en cas de retard.
Une date d'expiration ne supprime pas automatiquement les données.

## Intégrer des modules supplémentaires

Les DataObjects ordinaires peuvent être intégrés via une exposition explicite
des types et champs, sous réserve de droits natifs et de hooks appropriés.
Utilisez `ModelAdapter` pour des règles particulières de placement/propriété
et `LocaleContext` pour les contextes linguistiques.

Les outils supplémentaires implémentent `ToolProvider` et sont enregistrés
dans `ServerConfiguration.providers`. Leurs noms uniques commencent par
`ext_`. L'enregistrement exige un scope pris en charge, un gestionnaire et un
schéma d'objet strict. Les contrôles centraux d'identité, scopes, droits, limites,
contexte, transactions et audit restent actifs.

Les providers sont du code PHP applicatif de confiance, **pas une sandbox**.
Ils doivent appliquer les droits natifs et les politiques communes à tous les
enregistrements concernés. Voir
[Extensions dans le README anglais](../../README.md#extensions).

## Erreurs et limites

| Situation | Action |
|---|---|
| Aucun type ou champ visible | Vérifiez l'exposition des modèles/champs, les droits et les scopes. |
| `invalid_client` à la connexion | Vérifiez identifiant client, activation et URI de retour réelle, y compris `/`. |
| HTTP 401 | Reconnectez-vous ; vérifiez expiration, révocation, compte et client. Une session CMS ne suffit pas. |
| `403 insufficient_scope` | Autorisez explicitement le scope requis et permis. |
| Écriture refusée malgré le scope | Vérifiez droits natifs, `reviewed_writes`, règles des champs, langue et propriété. |
| Conflit de révision | Relisez et rapprochez les modifications concurrentes. |
| HTTP 429 | Attendez la fin de la limitation ; derrière un proxy, vérifiez aussi le budget IP partagé. |
| HTTP 503 | Vérifiez l'audit et la base de données ; aucune extension automatique des droits n'est attendue. |
| Résultat trop volumineux | Réduisez les listes ou l'exposition des champs. Les mutations trop volumineuses sont annulées. |

Limites par défaut : requêtes de 1 MiB, résultats d'outils encodés par le SDK
de 4 MiB, 120 requêtes/minute par IP du pair, 60 par utilisateur et par client,
20 mutations/minute par utilisateur et par client. Les jetons d'accès durent
dix minutes, les codes deux minutes et les familles de grants sept jours
au maximum, sans prolongation de cette durée absolue.

Ne sont pas proposés : publication, suppression, téléversements, récupération
distante, déplacement de pages, changement de classe, transfert de blocs,
édition générique many-many ou modifications en masse. Un client MCP peut
transmettre les contenus autorisés à son fournisseur d'IA : le choix du client
et l'évaluation de sa confidentialité font partie de la validation du projet.
