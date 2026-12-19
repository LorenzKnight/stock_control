# PR S — Plan de remediación de dependencias (solo auditoría y plan)

Fecha: 2026-12-20. Base exacta: `feature/ai-sales-p1-completion` @
`dedf6d542a7ecee6f1389b759b74676a7d3e6dba` (verificado por API: es el HEAD de
la rama). Rama de este PR: `security/dependency-remediation-plan`.

**Este PR es solo documentación. No actualiza, instala ni elimina ninguna
dependencia, no toca código, workflows ni configuración, y no autoriza merge
ni despliegue.** Toda actualización propuesta abajo requiere la aprobación
explícita de Lorenz (lista consolidada en §9), bloque a bloque.

## 1. Fuentes y límites de esta auditoría

| Fuente | Estado |
|---|---|
| Dependabot en `main`: 1 crítica, 7 altas, 23 moderadas, 3 bajas (34) | Dato aportado por Lorenz. **No verificado por API**: `GET /dependabot/alerts` devuelve 403 con el token de solo lectura disponible. El desglose por paquete es **desconocido** hasta exportarlo (§9-A). |
| `composer audit --locked` ejecutado por Lorenz: 95 advisories / 8 paquetes | Dato aportado por Lorenz, ya registrado en `docs/pr-f-dependency-inventory.md`. No re-ejecutado aquí (sin PHP/Composer en este entorno). |
| Versiones instaladas | Leídas de `composer.lock`, `package-lock.json`, `public/package-lock.json`, `ai-sales-agent/requirements.txt` y `constraints.txt` en el SHA base, vía API. |
| Versiones parcheadas propuestas | Contrastadas el 2026-12-20 contra advisories públicos (fuentes en §10). Son **mínimos que cierran los advisories conocidos a esa fecha**; deben re-verificarse con `composer audit` / `npm audit` / `pip-audit` en el momento de ejecutar cada bloque. Donde no se pudo verificar, se marca **desconocido**. |
| `npm audit` (raíz y `public/`) | Intentado con `--package-lock-only` (sin instalar): el registro respondió 403 `policy_denied` desde este entorno. **Sin resultado**; no se reintentó ni se buscó evasión. Pendiente de ejecutar en el host de Lorenz (§9-A). |
| `pip-audit` | No disponible y no se instaló nada (fuera de alcance). Pendiente (§9-A). |

Advertencia de conteos: los agregadores públicos consultados ya cuentan más
advisories que el audit de Lorenz (p. ej. spomky 39 frente a 38, web-token 20
frente a 18), porque Packagist importó advisories en bloque desde el
2026-12-10 y los conteos se mueven. Por eso el criterio de cierre de cada
bloque no es «95 → 0 según la foto de hoy», sino **audit limpio (o residual
aceptado por escrito) en el momento de la ejecución**.

Nota de ramas: las alertas de Dependabot son de `main`
(`6a45dc83475018454038daf0656452dc706e8429` al auditar), pero este plan se
apoya en `feature/ai-sales-p1-completion` por instrucción expresa. Decidir si
la remediación va solo a la rama de desarrollo o también como hotfix a `main`
es una decisión de Lorenz (§9-H). `main` y la rama de desarrollo no tienen
necesariamente las mismas versiones bloqueadas.

## 2. Composer — 95 advisories / 8 paquetes

Directas en `composer.json`: `stripe/stripe-php ^17.4`,
`phpmailer/phpmailer ^7.0`, `firebase/php-jwt ^6.11`,
`minishlink/web-push ^9.0`, `webklex/php-imap ^6.2`; dev:
`phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.2`. Lock: 40 paquetes de
producción + 28 dev. Ningún paquete dev aparece en el audit aportado.

| Paquete | Advisories (audit) | Instalada (lock) | Origen | Parcheada propuesta (mínimo verificado) | ¿Cabe en la restricción actual? |
|---|---|---|---|---|---|
| `spomky-labs/pki-framework` | 38 | 1.4.0 | Transitiva: `web-token/jwt-library` (`^1.2.1`) | **1.6.4** | Sí en `^1.2.1`; falta verificar qué exige `web-token` 4.2.x |
| `web-token/jwt-library` | 18 | 4.1.2 | Transitiva: `minishlink/web-push` (`^3.3.0\|^4.0.0`) | **4.2.10** (4.3.1 también cierra) | Sí en `^4.0.0` |
| `guzzlehttp/guzzle` | 15 | 7.10.0 | Transitiva: `minishlink/web-push` (`^7.4.5`) | **7.19.1** | Sí |
| `phpmailer/phpmailer` | 8 | v7.0.1 | **Directa** `^7.0` | **7.4.1** (7.4.0 es el fix; 7.4.1 solo corrige constantes) | Sí; se propone subir la restricción a `^7.4` para impedir retroceso |
| `symfony/http-foundation` | 8 | v7.4.23 | Transitiva: `webklex/php-imap` (`>=2.8.0`) | **v7.4.27** | Sí |
| `guzzlehttp/psr7` | 5 | 2.8.0 | Transitiva: `guzzlehttp/guzzle` (`^2.8` en 7.10.0) | **2.13.4** | A verificar contra el `require` de guzzle 7.19.1 |
| `nesbot/carbon` | 2 | 3.15.1 | Transitiva: `illuminate/support` (`^3.8.4`), `webklex/php-imap` | **3.15.2** | Sí |
| `firebase/php-jwt` | 1 | v6.11.1 | **Directa** `^6.11` | **7.0.0** mínimo; última conocida 7.3.1 (2026-12-16) | **No**: exige cambiar a `^7.0` (salto mayor) |

Detalle por paquete (solo lo verificado en §10):

- **spomky-labs/pki-framework 1.4.0 → 1.6.4.** Los advisories de diciembre
  (2026-12-05) afectan a `<1.6.4`: validación de cadenas X.509 con coste
  cuadrático / DoS de CPU y memoria, comparación de nombres distinguidos
  derrotada (alta), name constraints evadidos (alta), etc. Incluye una
  crítica de septiembre corregida en 1.6.2 (name constraints no aplicados).
  Exposición real aquí: entra solo vía web-push/VAPID; la app no valida
  cadenas de certificados de terceros según el código revisado, así que la
  explotabilidad directa es probablemente baja, pero el volumen (38) y el
  bloqueo de `composer update` por advisories lo hacen obligatorio.
- **web-token/jwt-library 4.1.2 → 4.2.10.** Incluye GHSA-47cp-rxmj-fwr5 /
  CVE-2026-151534 (alta, DoS RSA en PHP puro sin GMP, corregida en 4.2.9) y
  dos advisories del 2026-12-04 corregidos en 4.2.10 (DoS JWE y forja de
  tokens vía ECDH-SS leyendo una clave RSA como escalar EC). Nota: la imagen
  PHP del proyecto (`.conf/php/Dockerfile`, `php:8.4-fpm`) no instala GMP,
  condición del DoS; aun así el uso es firmar VAPID, no verificar tokens
  ajenos. La rama 4.0/4.1 ya no recibe fixes: hay que salir de 4.1.x.
- **guzzlehttp/guzzle 7.10.0 → 7.19.1.** Quince advisories acumulados
  (host confusion, cookie scope, proxy, CRLF…); el más reciente
  GHSA-jxpx-53gf-mvvw (alta, 2026-12-17) solo afecta a servidores CLI-SAPI
  tipo RoadRunner/Octane, que no es este despliegue (PHP-FPM). El resto sí
  aplica al cliente HTTP que usa web-push contra endpoints de suscripción
  controlados por el navegador del usuario.
- **guzzlehttp/psr7 2.8.0 → 2.13.4.** Cinco advisories moderados de
  confusión de host / CRLF en URI, corregidos entre 2.10.2 y 2.13.4.
- **phpmailer/phpmailer v7.0.1 → 7.4.1.** Ocho advisories del 2026-12-04
  (7 moderados, 1 bajo): inyección de cabeceras CRLF vía `Priority`, DKIM y
  MIME de adjuntos, inyección de direcciones SMTPUTF8/IDN, ReDoS en
  `html2text()` e inyección STARTTLS. **Exposición alta**: es el envío SMTP
  de AI Sales (`SalesEmailSender`) y del correo del sistema
  (`public/inc/functions.php`), con datos de terceros en nombres/direcciones.
  Dentro de `^7.0`, sin salto mayor.
- **symfony/http-foundation v7.4.23 → v7.4.27.** Advisories del 2026-12-16,
  incluido CVE-2026-149603 / GHSA-6gx6-v73q-47p5 (alta, FileBag crea
  `UploadedFile` apuntando a ficheros del servidor). Exposición real baja
  aquí: entra vía `webklex/php-imap` y no se usa FileBag/PSR-7 bridge según
  el código revisado; aun así el parche es patch-level y barato.
- **nesbot/carbon 3.15.1 → 3.15.2.** Dos DoS moderados
  (CVE-2026-140253, CVE-2026-141398) que exigen pasar texto del usuario a
  `CarbonInterval::fromString()` o formatos `isoFormat()`. Sin uso directo
  encontrado en el código de la app (solo transitiva). Parche trivial.
- **firebase/php-jwt v6.11.1 → ^7.0 (objetivo exacto desconocido, ≥7.0.0).**
  Un advisory bajo, CVE-2025-45769 (weak encryption, `<7.0.0`), pero es la
  librería de **autenticación** (login, refresh token, verificación de
  email) expuesta a internet, y Composer ya bloquea resolver `^6.11` desde
  cero por ese advisory. El salto a 7.x es mayor: cambios de API/longitud
  mínima de clave y posible invalidación de tokens existentes son
  **desconocidos** hasta leer el changelog de 7.0 y probar login/refresh/
  verify. Bloque separado, nunca mezclado con los parches transitivos.

Sin advisories en el audit aportado: `stripe/stripe-php v17.4.0`,
`minishlink/web-push v9.0.3`, `webklex/php-imap 6.2.0` y el resto de
transitivas. Que `web-push`/`php-imap` no tengan advisory propio no elimina
el riesgo de sus transitivas (arriba). Si al actualizar transitivas Composer
exige subir también `minishlink/web-push` o `webklex/php-imap`, eso es un
cambio de alcance que requiere aprobación nueva.

Composer (herramienta) desactualizado según el inventario de PR F: actualizar
la imagen `composer` de `docker-compose.yml` (sin tag fijo hoy) es parte del
bloque B, con versión exacta a fijar por Lorenz. No desactivar nunca la
verificación de advisories (`audit.ignore`, `--no-audit` en update) como
«solución».

## 3. Node — dos manifiestos, un `node_modules` versionado

### 3.1 `public/` (bridge WebSocket, runtime real)

Directas exactas: `express 5.1.0`, `ws 8.18.3`, `cors 2.8.5`;
engines Node 24.3.0 / npm 11.7.0. `public/ws-server.js` usa `express`,
`ws` y `cors`; no se encontró `trust proxy` configurado. Lock: 70 paquetes.

| Paquete | Instalada | Parcheada propuesta | Nota |
|---|---|---|---|
| `proxy-addr` (transitiva de express) | 2.0.7 | **≥2.0.8** | CVE-2026-90711 / GHSA-jqcg-44mw-7w3h, **crítica** (CVSS 9.1): spoofing de IP solo si se configura una subred de confianza IPv4-mapped IPv6. Sin `trust proxy` en el bridge, la explotabilidad actual es condicional/baja, pero es la crítica de Dependabot casi con seguridad y el parche cabe en el rango `^2.0.7` de express. |
| `body-parser` (transitiva) | 2.2.0 | **≥2.4.0** | GHSA-27r3-jxmh-p828, alta: DoS con bytes tras cuerpo comprimido vía `express.json()`/`urlencoded`. El bridge expone HTTP `/notify` y WS tras nginx. Cabe en `^2.2.0`. |
| `qs` (transitiva) | 6.14.0 | **≥6.16.3** (objetivo a confirmar con `npm audit`; 6.17.2 es la última conocida) | Varios DoS (isBuffer, arrayLimit). Los backports 6.14.4 no cierran todos los rangos del advisory DB según la fuente consultada; por eso no se propone 6.14.4. |
| `ws` (directa) | 8.18.3 | **≥8.23.0** | GHSA-37g9-w4hg-h9qr, alta: agotamiento de memoria por pong automáticos ante flood de ping. **Exposición directa**: es el servidor WS expuesto vía nginx `/ws`. Exige cambiar el pin exacto en `public/package.json`. |
| `express` (directa) | 5.1.0 | **Desconocido** | No verificado si 5.1.0 tiene advisories propios ni cuál es la última 5.x parcheada. Preferencia: primero solo transitivas + `ws`; subir express solo si `npm audit` lo exige, con aprobación. |
| `cors` (directa) | 2.8.5 | **Desconocido** | Sin advisory verificado en esta auditoría; confirmar con `npm audit`. |

El resto de transitivas de `public/package-lock.json` (accepts, send,
serve-static, path-to-regexp 8.2.0, cookie 0.7.2, etc.): estado
**desconocido** hasta ejecutar `npm audit` (§1). No se afirma que estén
limpias.

### 3.2 Raíz (`package.json`: `cors ^2.8.5`, `pg ^8.16.3`)

Lock raíz: `pg 8.16.3` y transitivas, `cors 2.8.5`. No se encontró en esta
auditoría qué proceso de producción lo ejecuta (el bridge vive en
`public/`). Estado de advisories **desconocido** (sin `npm audit`).
Decisión necesaria: si es manifiesto muerto, retirarlo (con su lock) reduce
superficie y alertas; si se usa, entra en el mismo bloque Node. No se retira
nada sin aprobación.

### 3.3 `public/node_modules` versionado (624 ficheros en el árbol base)

Dependabot escanea también ese árbol, lo que infla/duplica alertas y hace que
«actualizar el lock» no baste si producción ejecuta el `node_modules`
versionado. Ya registrado en PR F: no retirarlo hasta verificar el paso de
instalación en producción (`npm ci` en `public/`) y el rollback. Cualquier
bloque Node debe declarar explícitamente si actualiza también el
`node_modules` versionado o si producción hace `npm ci`; dejarlos divergentes
es un riesgo en sí mismo.

## 4. Python — `ai-sales-agent/`

Directas fijadas en `requirements.txt`: `fastapi==0.162.0`,
`uvicorn[standard]==0.54.0`, `openai==3.37.0`, `pydantic==2.14.1`,
`httpx==0.28.1`, con `-c constraints.txt` (29 paquetes, baseline
`pip freeze` aportado por Lorenz el 2026-12-19). Servicio interno:
`127.0.0.1:8010` en compose, con token; no expuesto a internet según
`docker-compose.yml`.

| Paquete | Instalada | Parcheada propuesta | Nota |
|---|---|---|---|
| `fastapi` | 0.162.0 | **≥0.163.2** (objetivo exacto desconocido) | GHSA-f56c-v883-vx8r corregido en 0.163.2 según la fuente consultada; la última conocida es posterior. Re-fijar tras `pip-audit`. |
| `starlette` (transitiva) | 1.9.0 | **1.11.0** | CVE-2026-155725 / GHSA-g2cf-gvmv-xqv6, alta (DoS multipart por charset, 2026-12-18). Exposición condicionada a `request.form()`/multipart; el agente usa JSON según el código, y `python-multipart` ni siquiera está en constraints. Aun así debe subir con FastAPI. |
| Resto (uvicorn, openai, pydantic, httpx y transitivas) | ver constraints | **Desconocido** | Sin `pip-audit` no se afirma nada. `httpx 0.28.1` aparece sin advisory en una fuente, pero eso no es un audit. |

### Procedencia e integridad (riesgo propio, aparte de CVE)

- `constraints.txt` **no es un lockfile con hashes**: es un `pip freeze`
  aportado manualmente, sin `--require-hashes`, sin marcadores de plataforma
  (`uvloop`/`httptools`/`watchfiles` de `uvicorn[standard]` son
  específicos de plataforma) y con paquetes llamativos por duplicidad
  (`httpcore`+`httpcore2`, `httpx`+`httpx2`, `opentelemetry-api`,
  `truststore`) cuya necesidad no consta. Si el freeze vino de un entorno
  con paquetes ajenos al servicio, la imagen arrastra superficie innecesaria.
- `ai-sales-agent/Dockerfile`: `python:3.12-slim` sin digest, `pip install`
  sin hashes, copia también `tests/` a la imagen y no declara usuario no
  root. Nada de esto se cambia en PR S; se propone como bloque E.
- CI (`.github/workflows/php.yml`) instala `requirements.txt` y corre los
  tests Python, pero no ejecuta `pip-audit` ni `npm audit` ni
  `composer audit`: los advisories no rompen CI hoy. Añadir gates exige
  editar workflows, que esta integración no puede escribir (ver
  `docs/pr-f-ci-workflow-patch.md`); lo aplica Lorenz o se aprueba la vía.

## 5. Prioridad por exposición en producción

1. **P0 — `firebase/php-jwt` (auth a internet) + `phpmailer` (SMTP con datos
   de terceros).** Severidad de advisory menor que otros, exposición mayor.
   PHPMailer es parche dentro de rango; php-jwt es salto mayor y va aparte.
2. **P1 — Node bridge: `ws` (WS expuesto), `body-parser`/`qs` (HTTP del
   bridge), `proxy-addr` (crítica condicional, parche trivial).**
3. **P1 — Cadena web-push: `web-token` + `spomky` + `guzzle` + `psr7`.**
   Endpoints/claves de suscripción son datos del navegador del usuario;
   volumen de advisories alto y bloquea updates de Composer.
4. **P2 — `symfony/http-foundation` y `nesbot/carbon`.** Parche patch-level,
   exposición directa probablemente nula; se hacen en el mismo bloque
   Composer por coste marginal cero, no como hotfix.
5. **P2 — Python (interno, tras token, solo loopback).** Subir
   fastapi/starlette y cerrar procedencia/hashes antes de producción, sin
   urgencia de hotfix mientras no se exponga.

## 6. Bloques de ejecución propuestos (cada uno, PR draft separado)

- **Bloque A — Datos.** Lorenz exporta: alertas Dependabot de `main`
  (paquete, severidad, manifiesto), `composer audit --locked --format=json`,
  `npm audit --json` en raíz y `public/`, `pip-audit -r
  ai-sales-agent/requirements.txt` (o sobre constraints). Sin esto, los
  «desconocido» de arriba no se cierran.
- **Bloque B — Composer transitivas + herramienta.** Actualizar solo
  `spomky-labs/pki-framework`, `web-token/jwt-library`, `guzzlehttp/guzzle`,
  `guzzlehttp/psr7`, `symfony/http-foundation`, `nesbot/carbon` a ≥ los
  mínimos de §2 (con `--with-dependencies` acotado), fijar tag de la imagen
  `composer`. Sin tocar `composer.json` salvo que Composer lo exija (y
  entonces se para y se pide aprobación).
- **Bloque C1 — PHPMailer.** `^7.0` → `^7.4`, lock a ≥7.4.1, pruebas de
  envío (sistema + AI Sales) sin enviar correo real.
- **Bloque C2 — firebase/php-jwt 7.x.** Leer changelog, `^6.11` → `^7.0`,
  probar login/refresh/verify y compatibilidad de tokens ya emitidos;
  declarar si invalida sesiones.
- **Bloque D — Node.** `ws` ≥8.23.0 y transitivas `proxy-addr`/`body-parser`/
  `qs` a los mínimos de §3.1 en `public/`; decisión sobre manifiesto raíz y
  sobre `node_modules` versionado antes de tocar nada.
- **Bloque E — Python.** `pip-audit`, subir fastapi/starlette, regenerar
  constraints desde un entorno limpio, lock con hashes y marcadores,
  digest de imagen base. Sin mezclar con cambios funcionales del agente.
- **Bloque F — Prevención.** `.github/dependabot.yml` (no existe hoy),
  gates de audit en CI, política de residuales aceptados. Toca workflows:
  lo aplica Lorenz.
- **Bloque G — `node_modules` versionado.** Retirada solo tras verificar
  instalación en producción y rollback (ya condicionado en PR F).

Cada bloque: rama desde la base que Lorenz indique, PR draft, quality gate
completo de `AGENTS.md` (sintaxis PHP, PHPUnit, integración PostgreSQL,
PHPStan, `git diff --check`, más tests JS/Python cuando aplique), audit
antes/después adjunto al PR, y **sin merge ni despliegue sin aprobación**.
Rollback de cada bloque = revertir el commit de lock/manifiesto; por eso no
se mezclan bloques entre sí ni con funcionalidad.

## 7. Cambios PostgreSQL

Ninguno. Este PR no toca esquema ni datos; no hay SQL incremental.

## 8. Lo que este PR no hace

No actualiza dependencias, no instala herramientas de audit, no edita
workflows, no retira `node_modules`, no cambia restricciones, no mergea y no
despliega. Las versiones «propuestas» son objetivos mínimos a re-verificar,
no cambios aplicados.

## 9. Solicitud de aprobación consolidada (Lorenz)

Marcar por bloque; aprobar un bloque no aprueba los demás:

- [ ] **A.** Aportar los exports/audits de §6-A (o autorizar la vía para
  obtenerlos) para cerrar los «desconocido» (Dependabot por paquete,
  `express`/`cors`/`pg`, resto de transitivas Node y Python).
- [ ] **B.** Composer transitivas a los mínimos de §2 + fijar imagen
  `composer`, en PR draft separado con quality gate y audit antes/después.
- [ ] **C1.** PHPMailer `^7.4` (≥7.4.1).
- [ ] **C2.** firebase/php-jwt `^7.0` (salto mayor; objetivo exacto tras leer
  changelog), aceptando el riesgo de invalidación de tokens si se confirma.
- [ ] **D.** Node `public/`: `ws` ≥8.23.0, `proxy-addr` ≥2.0.8,
  `body-parser` ≥2.4.0, `qs` ≥6.16.3; y decidir: manifiesto raíz
  (mantener/retirar) y `node_modules` versionado (actualizar en el mismo PR
  o confirmar `npm ci` en producción).
- [ ] **E.** Python: fastapi ≥0.163.2, starlette 1.11.0, constraints
  regenerado con hashes/marcadores y digest de imagen.
- [ ] **F.** Prevención: `dependabot.yml` + gates de audit en CI (aplicados
  por Lorenz en workflows).
- [ ] **G.** Retirada de `public/node_modules` versionado tras verificar
  producción/rollback.
- [ ] **H.** Estrategia de ramas: remediación solo sobre
  `feature/ai-sales-p1-completion`, o también hotfix a `main` (donde están
  las alertas), y en qué orden respecto al merge de AI Sales P1.

## 10. Fuentes de versiones parcheadas (consultadas 2026-12-20)

- proxy-addr 2.0.8 / CVE-2026-90711:
  https://expressjs.com/es/blog/2026-09-30-security-releases/
- web-token 4.2.10 / 4.3.1, GHSA-47cp-rxmj-fwr5:
  https://whattopatch.com/package/composer/web-token-jwt-library y
  https://nvd.nist.gov/vuln/detail/CVE-2026-151534
- spomky-labs/pki-framework 1.6.4:
  https://whattopatch.com/package/composer/spomky-labs-pki-framework y
  https://docs.spomky-labs.com/security/pki/
- guzzle 7.19.1 / GHSA-jxpx-53gf-mvvw:
  https://rescuephp.com/news/guzzle-7-19-1-8-8-1-ghsa-jxpx-53gf-mvvw-proxy-header-httpoxy-roadrunner-octane
- guzzlehttp/psr7 2.13.4: https://cve.now/packages/packagist/guzzlehttp/psr7
- phpmailer 7.4.0/7.4.1 (8 advisories):
  https://rescuephp.com/news/phpmailer-7-4-0-security-release-eight-advisories-header-injection-starttls
- symfony/http-foundation 7.4.27 / CVE-2026-149603:
  https://rescuephp.com/news/symfony-filebag-ghsa-6gx6-v73q-47p5-crafted-multipart-uploadedfile-server-file-p
- nesbot/carbon 3.15.2: https://www.tenable.com/plugins/cloud-security/402506
  y https://www.tenable.com/plugins/cloud-security/402493
- firebase/php-jwt 7.0.0 / CVE-2025-45769:
  https://laskyr.com/php-packages/firebase/php-jwt
- body-parser 2.4.0 / GHSA-27r3-jxmh-p828 y ws 8.23.0 /
  GHSA-37g9-w4hg-h9qr: https://charlotte.mintlify.site/changelog y
  https://docs.questarr.app/DEPENDENCIES
- qs rangos y 6.17.2:
  https://gleamhub.net/en/media/1267-qs-backports-npm-audit-express-4-overrides/
- fastapi 0.163.2 / GHSA-f56c-v883-vx8r:
  https://github.com/Abaniumbay/placescout/issues/15
- starlette 1.11.0 / CVE-2026-155725: https://cveinfo.dev/cve/CVE-2026-155725

Las fuentes secundarias se usan solo para el mínimo parcheado; la
confirmación autoritativa es el audit de cada ecosistema al ejecutar el
bloque correspondiente.
