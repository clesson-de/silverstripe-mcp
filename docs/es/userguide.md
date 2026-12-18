# Guía en español: Silverstripe CMS MCP

El módulo permite a los clientes MCP leer, crear y editar contenido de
Silverstripe expuesto expresamente, sin abrir el editor del CMS.
La autenticación sigue realizándose en la página habitual de Silverstripe.
Nunca introduzca contraseñas del CMS en un chat ni en la configuración de
un cliente MCP.

**Estado:** versión preliminar sin publicar. Antes de usarla en producción,
revise los hooks de escritura del proyecto, la configuración de proxy/TLS,
los permisos y el comportamiento bajo carga en el entorno de destino real.

El [README en inglés](../../README.md) sigue siendo la referencia técnica.
Otros idiomas: [English](../en/userguide.md) · [Deutsch](../de/userguide.md) ·
[Français](../fr/userguide.md) · [Italiano](../it/userguide.md) · [Nederlands](../nl/userguide.md).

## Índice

- [Módulos y requisitos](#módulos-y-requisitos)
- [Instalación](#instalación)
- [Claves y operación](#claves-y-operación)
- [Exponer contenido y autorizar clientes](#exponer-contenido-y-autorizar-clientes)
- [Asignar permisos](#asignar-permisos)
- [Conectar un cliente MCP](#conectar-un-cliente-mcp)
- [Flujo de trabajo editorial](#flujo-de-trabajo-editorial)
- [Usar Fluent opcionalmente](#usar-fluent-opcionalmente)
- [Usar Elemental opcionalmente](#usar-elemental-opcionalmente)
- [Revocar accesos y gestionar registros](#revocar-accesos-y-gestionar-registros)
- [Integrar otros módulos](#integrar-otros-módulos)
- [Errores y límites](#errores-y-límites)

## Módulos y requisitos

| Paquete | Función |
|---|---|
| `clesson-de/silverstripe-mcp` | Servidor MCP, OAuth y operaciones generales de contenido |
| `clesson-de/silverstripe-mcp-fluent` | Reglas opcionales de idioma y traducción para Fluent 8 |
| `clesson-de/silverstripe-mcp-elemental` | Áreas, bloques y ordenación opcionales para Elemental 6 |

El núcleo no requiere Fluent ni Elemental. Instalar un adaptador no expone
contenido: hay que configurar expresamente modelos, campos, clientes y,
cuando corresponda, idiomas y áreas de Elemental.

Se requieren PHP 8.5, Silverstripe 6.1+ y MySQL/MariaDB con transacciones y
bloqueos consultivos («advisory locks»). El servidor utiliza Streamable HTTP.

## Instalación

Los paquetes todavía no están publicados. Para desarrollo local, utilice
repositorios Composer de tipo `path` con una versión explícita.
Ejemplo para el núcleo, si su directorio está junto al proyecto de aplicación:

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

Integre la entrada en el `composer.json` existente sin reemplazar el resto.
Adapte la ruta a su estructura de directorios y ejecute:

```sh
composer require "clesson-de/silverstripe-mcp:^0.1"
```

Durante el desarrollo, cada adaptador opcional también necesita su propio
repositorio `path` y una versión explícita.

Las instalaciones normales están previstas **solo después de la publicación**:

```sh
composer require clesson-de/silverstripe-mcp
```

Si es necesario, añada:

```sh
composer require clesson-de/silverstripe-mcp-fluent
composer require clesson-de/silverstripe-mcp-elemental
```

Después ejecute `/dev/build?flush=all` en el entorno de desarrollo
correspondiente. Inicialmente el servidor está desactivado y las listas de
clientes y contenido están vacías. Aplique los cambios de esquema en producción
mediante el proceso de despliegue habitual del proyecto.

## Claves y operación

Antes de activar el servidor, configure estas variables de entorno:

| Variable | Significado |
|---|---|
| `MCP_PRIVATE_KEY_PATH` | Ruta absoluta de la clave privada RSA de firma |
| `MCP_PUBLIC_KEY_PATH` | Ruta absoluta de la clave pública RSA correspondiente |
| `MCP_SIGNING_KEY_ID` | Identificador de la clave de firma utilizada |
| `MCP_ENCRYPTION_KEY` | Clave aleatoria codificada en Base64, con al menos 32 bytes decodificados |

Guarde ambos archivos de claves fuera del directorio web público y permita
su lectura únicamente al usuario que ejecuta la aplicación, por ejemplo con
permisos `0600`. Nunca incluya claves ni secretos de clientes en el repositorio.
Proporcione la clave de cifrado mediante el gestor de secretos del despliegue.

HTTPS es obligatorio, salvo para el desarrollo local por loopback previsto
expresamente. Configure los proxies inversos de confianza, la detección de
HTTPS, las cookies de sesión seguras y las reglas Host en la aplicación.
No se confía en cabeceras de reenvío arbitrarias. El límite IP previo a la
autenticación utiliza la dirección del par directo; detrás de un proxy, su IP
compartida puede agotar el presupuesto común.

Cambiar solo la clave de firma invalida los tokens de acceso anteriores,
pero no revoca las autorizaciones OAuth almacenadas («grants»): los tokens de
renovación aún pueden obtener tokens de acceso nuevos si la clave de cifrado
no cambia. Revoque los grants antes de una rotación. Cambiar ambas claves
obliga a autorizar de nuevo. No se ha implementado la rotación con varias
claves de firma simultáneamente válidas.

## Exponer contenido y autorizar clientes

Ejemplo para `app/_config/mcp.yml`; adapte dominios, clases y clientes:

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

`page` es un alias de tipo elegido libremente. Los clientes usan el alias,
no el nombre de clase PHP. Solo se ofrecen los campos enumerados expresamente.
Autorice únicamente los orígenes de los clientes web realmente utilizados.

**`reviewed_writes: true` es un compromiso de seguridad del proyecto**,
no una comprobación automática. Revise previamente la validación y los hooks
de escritura para detectar publicaciones, cambios involuntarios en otros
registros y efectos externos. Una transacción no puede deshacer correos,
webhooks ni operaciones del sistema de archivos. Para acceso de solo lectura,
omita el indicador y no exponga campos modificables.

Los DataObjects sin versionado también requieren `immediate_writes: true`.
Sus cambios tienen efecto inmediato; la respuesta indica `immediate`,
no `draft`.

Las claves foráneas nativas requieren `reference_type` con el alias de un tipo
de destino expuesto y los permisos de visibilidad correspondientes. Se admiten
relaciones nativas `has_one` compatibles y no polimórficas, no identificadores
enteros arbitrarios. Los campos del sistema no se pueden modificar.
El contenido HTMLText/HTMLVarchar se sanea incluso sin el indicador `html`.

Las URL configuradas deben coincidir con las rutas. Por defecto: `/mcp`,
`/mcp-oauth/authorize`, `/mcp-oauth/token`, `/mcp-oauth/revoke`, `/mcp-grants`
y las rutas de metadatos OAuth asociadas. Otros paths de recurso o emisor
requieren también adaptar las rutas Director y Well-known; configurar una URL
no crea rutas nuevas.

## Asignar permisos

El grupo de usuarios necesita acceso normal al CMS, permisos nativos sobre
el contenido afectado y los permisos MCP adicionales:

| Scope OAuth | Permiso Silverstripe |
|---|---|
| `cms:read` | `MCP_CONTENT_READ` |
| `cms:create` | `MCP_CONTENT_CREATE` |
| `cms:update` | `MCP_CONTENT_UPDATE` |

Una operación solo se permite si coinciden cliente autorizado, scope aprobado,
permisos actuales del usuario, permisos nativos del registro y exposición del
modelo/campo. Un token anterior no conserva derechos revocados después.
Una sesión del CMS no sustituye un token Bearer.

## Conectar un cliente MCP

### OAuth y direcciones de retorno

Un administrador debe registrar previamente los clientes; no hay registro
dinámico. Los clientes públicos no necesitan secreto. Los confidenciales
declaran `secret_hash`, generado con `password_hash()`; nunca almacene el
secreto en texto plano en YAML.

Registre la URI de retorno realmente solicitada, incluidos el path y la barra
final. No se admiten comodines. Para HTTP con la IP literal de loopback
`127.0.0.1` o `[::1]`, RFC 8252 permite únicamente un puerto local diferente.
Esquema, IP, path, consulta y fragmento deben seguir coincidiendo.
La excepción no se aplica al nombre `localhost`. Al intercambiar el código
por tokens, este permanece vinculado a la URI de redirección realmente
solicitada y al verificador PKCE.

### MCP Inspector

Cree, por ejemplo, `mcp-inspector.json`:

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

Con una versión de Node compatible con Inspector 2.16.0:

```sh
npx @modelcontextprotocol/inspector@2.16.0 --cli \
  --config ./mcp-inspector.json --server cms \
  --callback-url http://127.0.0.1:6276/oauth/callback --method tools/list
```

Inicie sesión normalmente en Silverstripe en el navegador y revise el cliente
y los permisos. El acceso inicial solo solicita lectura. Una escritura sin
el scope necesario devuelve `403 insufficient_scope`. Si el cliente admite
ampliación de permisos, tras la confirmación solicita un nuevo consentimiento
en el navegador y repite la operación. Los tokens existentes no se amplían
silenciosamente. Los clientes sin esta función deben solicitar expresamente
los scopes necesarios en su configuración.

### VS Code

Ejemplo para `.vscode/mcp.json`:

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

En VS Code 1.111.0 introduzca el identificador previamente registrado mediante
**Add Client Registration Details**. Esta versión no admite `oauth.clientId`
en el archivo. Para un cliente público, deje vacío el secreto opcional.
Añada, por ejemplo, este cliente a la configuración existente:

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

Autorice solo las direcciones de retorno utilizadas. La solicitud nativa de
loopback incluye `/` al final aunque el diálogo de registro no lo muestre.
Una ampliación inmediata de permisos puede utilizar otro puerto local;
se aplica la excepción descrita anteriormente.

Se han ejecutado inicio de sesión, consentimiento explícito y operaciones
Draft con el cliente MCP nativo de VS Code mediante su API pública de
herramientas. Esto no valida por separado un flujo de Copilot Chat generado
por un modelo.

## Flujo de trabajo editorial

1. Conecte el cliente con la dirección MCP y el identificador configurados,
   y complete el inicio de sesión en el navegador.
2. Consulte `cms_capabilities` y `cms_types` para conocer operaciones, tipos,
   campos e idiomas permitidos.
3. Busque contenido con `cms_records_list` y léalo con `cms_record_get`.
4. Antes de modificar, lea la `revision` actual y pásela como
   `expectedRevision` a `cms_record_update`.
5. Revise y publique los cambios versionados mediante el proceso habitual
   del CMS. MCP no ofrece publicación.

Los ejemplos JSON siguientes son **argumentos de herramientas**, no peticiones
JSON-RPC completas. Para `cms_record_get`:

```json
{
  "type": "page",
  "id": 123
}
```

Para `cms_record_update`:

```json
{
  "type": "page",
  "id": 123,
  "values": {
    "Title": "Título revisado"
  },
  "expectedRevision": "<revision de la última respuesta de lectura>"
}
```

Sustituya el marcador por el valor completo de revisión recibido.
Si hay conflicto, vuelva a leer y concilie los cambios; no repita a ciegas
con una revisión nueva.

Para `cms_record_create`:

```json
{
  "type": "page",
  "values": {
    "Title": "Página nueva",
    "Content": "<p>Un borrador nuevo.</p>"
  },
  "idempotencyKey": "create-page-2026-0001",
  "placement": {
    "parent_id": 123
  }
}
```

`parent_id` debe apuntar a un contexto de destino permitido. Use una clave de
idempotencia nueva para cada creación deseada; al repetir la misma petición,
mantenga la clave y todos los argumentos. Se admiten entre 16 y 100 caracteres:
letras ASCII, dígitos, `_` o `-`.

Las listas devuelven como máximo 100 registros por llamada. Una página vacía
también puede incluir cursor de continuación porque se filtran candidatos
inaccesibles. Añada `locale` a las operaciones localizadas.

## Usar Fluent opcionalmente

Tras instalar el adaptador Fluent, declare los idiomas permitidos:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'de_DE'
    - 'en_US'
  # Optional: domain: 'cms.example.test'
```

Adapte los códigos a los idiomas del proyecto. Configure los modelos en
Fluent por separado. Los usuarios también necesitan los permisos nativos de
Fluent para el idioma elegido. Las operaciones localizadas exigen un `locale`
explícito, por ejemplo `"locale": "de_DE"`. Los códigos permitidos aparecen
en `cms_capabilities.locales`.

Las respuestas de lectura distinguen traducción persistida y valores de
respaldo mediante `translation_exists`, `field_locales` e información de
fallback. Una fuente `null` identifica un valor original no localizado.

Se pueden crear registros nuevos en un idioma explícito.
**Si un registro existente no tiene traducción de destino persistida, será
de solo lectura por MCP en ese idioma.** Cree primero la traducción en el CMS.
El adaptador estándar no permite modificar campos compartidos, evitando que
un parche supuestamente localizado cambie otros idiomas.

## Usar Elemental opcionalmente

Tras instalar el adaptador Elemental, exponga cada tipo concreto de bloque,
por ejemplo añadiéndolo a `ServerConfiguration.types`:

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

Exponga también la página propietaria y añada los nombres de las relaciones
permitidas a su entrada de tipo existente:

```yaml
Clesson\MCP\Service\ServerConfiguration:
  types:
    page:
      class: Page
      elemental_areas:
        - ElementalArea
```

Amplíe la entrada `page` existente sin reemplazar sus campos ni su contrato
de escritura revisado con este fragmento. El nombre de relación debe coincidir
con el modelo real. Sin `elemental_areas` no se expone ninguna área.

`ext_elemental_areas` recibe un objeto `arguments` con `page_type` y `page_id`.
Devuelve las áreas con nombre, sus bloques y una revisión del área.
Para añadir un bloque al final, use `cms_record_create`, el alias de bloque
expuesto y `placement: {"page_id": 123, "area_id": 456}`.

`ext_elemental_reorder` requiere en `arguments`: `page_type`, `page_id`,
`area_id`, `expected_revision` e `ids`. `ids` debe contener el conjunto completo,
sin duplicados, de identificadores de bloques en el orden deseado.
El `locale` opcional va fuera de `arguments`. Un bloque no expuesto o
inaccesible impide la ordenación; no hay reordenación parcial a ciegas.

Se rechazan áreas huérfanas o con asignación de propietario incoherente;
las áreas compartidas son de solo lectura. Con Fluent, localice las relaciones
página/área y mantenga áreas separadas por cada traducción persistida, también
para los idiomas que no figuren en la lista MCP.

## Revocar accesos y gestionar registros

Los usuarios pueden consultar y revocar sus propias autorizaciones en
`/mcp-grants`. Los clientes también pueden usar el endpoint OAuth de revocación.
Los administradores consultan metadatos inmutables de acceso y auditoría en
la sección de administración MCP.

Se registran operación, resultado, usuario/cliente, registro, idioma, stage
y nombres de campos modificados, pero no valores de contenido, tokens ni
cabeceras Authorization. Los metadatos también necesitan una política de
privacidad, acceso y conservación. Si la auditoría obligatoria no está
disponible, se rechazan las operaciones afectadas.

Programe la limpieza periódica en lotes limitados. Configure expresamente
un administrador existente:

```yaml
Clesson\MCP\Task\RetentionTask:
  cli_user_email: 'administrator@example.test'
```

```sh
vendor/bin/sake tasks:mcp-retention
```

La conservación de auditoría es de 90 días por defecto. Se eliminan como
máximo 1000 entradas por categoría y ejecución; programe varios lotes si hay
acumulación. La fecha de caducidad no elimina las entradas automáticamente.

## Integrar otros módulos

Los DataObjects normales pueden integrarse mediante exposición expresa de
tipos y campos si sus permisos nativos y hooks de escritura son adecuados.
Use `ModelAdapter` para reglas especiales de ubicación/propiedad y
`LocaleContext` para contextos de idioma.

Las herramientas adicionales implementan `ToolProvider` y se registran en
`ServerConfiguration.providers`. Sus nombres únicos deben empezar por `ext_`.
El registro exige un scope compatible, un manejador y un esquema de objeto
estricto. Siguen activos los controles centrales de identidad, scopes,
permisos, límites, contexto, transacciones y auditoría.

Los providers son código PHP de confianza de la aplicación, **no una sandbox**.
Deben aplicar permisos nativos y políticas comunes a todos los registros
afectados. Consulte
[Extensions en el README inglés](../../README.md#extensions).

## Errores y límites

| Situación | Acción |
|---|---|
| No aparecen tipos o campos | Revise exposición de modelos/campos, permisos y scopes. |
| `invalid_client` al iniciar sesión | Revise identificador, activación y URI de retorno real, incluida `/`. |
| HTTP 401 | Inicie sesión de nuevo; revise caducidad, revocación, cuenta y cliente. Una sesión del CMS no basta. |
| `403 insufficient_scope` | Autorice explícitamente el scope requerido y permitido. |
| Escritura denegada pese al scope | Revise permisos nativos, `reviewed_writes`, reglas de campos, idioma y propiedad. |
| Conflicto de revisión | Vuelva a leer y concilie los cambios simultáneos. |
| HTTP 429 | Espere a que termine el límite; detrás de proxies revise también el presupuesto IP compartido. |
| HTTP 503 | Revise auditoría y base de datos; no espere una ampliación automática de permisos. |
| Resultado demasiado grande | Reduzca listas o campos expuestos. Las mutaciones demasiado grandes se revierten. |

Límites predeterminados: petición de 1 MiB, resultado de herramienta codificado
por el SDK de 4 MiB, 120 peticiones/minuto por IP del par, 60 por usuario y por
cliente, 20 mutaciones/minuto por usuario y por cliente. Los tokens de acceso
duran diez minutos, los códigos dos minutos y las familias de grants tienen
una duración absoluta de siete días.

No se ofrecen publicación, eliminación, subidas, descargas remotas, movimientos
de páginas, cambios de clase, transferencias de bloques, edición genérica
many-many ni cambios masivos. Un cliente MCP puede enviar contenido autorizado
a su proveedor de IA: la elección y evaluación de privacidad del cliente
forman parte de la aprobación del proyecto.
