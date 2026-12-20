# PR S — Propuesta consolidada de remediación de dependencias (para aprobación)

Fecha: 2026-12-20. Base exacta auditada: `feature/ai-sales-p1-completion` @
`dedf6d542a7ecee6f1389b759b74676a7d3e6dba`. Rama de este PR (#13, draft):
`security/dependency-remediation-plan`.

**Este PR sigue siendo solo documentación. No actualiza, instala ni elimina
ninguna dependencia, no toca código, workflows ni configuración, y no autoriza
merge ni despliegue.**

Decisión de Lorenz (2026-12-20) que sustituye la versión anterior de este
documento: **nada de ocho PRs por bloques**. Las actualizaciones compatibles
se agrupan en **una única propuesta de implementación** (§6), con
`firebase/php-jwt` (salto mayor, autenticación) **aislado lógicamente** dentro
de ella (§6.5), y los cambios exactos se presentan aquí **antes** de aplicar
ninguna actualización, para una **única aprobación consolidada** (§9).

## 1. Fuentes y límites de esta auditoría

| Fuente | Estado |
|---|---|
| Dependabot en `main`: 1 crítica, 7 altas, 23 moderadas, 3 bajas (34) | Dato aportado por Lorenz. **No verificado por API**: `GET /dependabot/alerts` devuelve 403 con el token de solo lectura disponible. El desglose por paquete es **desconocido** hasta exportarlo. |
| `composer audit --locked` ejecutado por Lorenz: 95 advisories / 8 paquetes | Dato aportado por Lorenz, ya registrado en `docs/pr-f-dependency-inventory.md`. No re-ejecutado aquí (sin PHP/Composer en este entorno). |
| Versiones instaladas | Leídas de `composer.lock`, `package-lock.json`, `public/package-lock.json`, `ai-sales-agent/requirements.txt` y `constraints.txt` en el SHA base, vía API. |
| Versiones parcheadas propuestas | Contrastadas el 2026-12-20 contra advisories públicos (fuentes en §10). Son **mínimos que cierran los advisories conocidos a esa fecha**; deben re-verificarse con `composer audit` / `npm audit` / `pip-audit` en el momento de ejecutar. Donde no se pudo verificar, se marca **desconocido**. |
| `npm audit` (raíz y `public/`) | Intentado con `--package-lock-only` (sin instalar): el registro respondió 403 `policy_denied` desde este entorno. **Sin resultado**; no se reintentó ni se buscó evasión. Pendiente de ejecutar en el host de Lorenz o en CI. |
| `pip-audit` | No disponible y no se instaló nada (fuera de alcance). Pendiente. |

Advertencia de conteos: los agregadores públicos consultados ya cuentan más
advisories que el audit de Lorenz (p. ej. spomky 39 frente a 38, web-token 20
frente a 18), porque Packagist importó advisories en bloque desde el
2026-12-10 y los conteos se mueven. Por eso el criterio de cierre no es
«95 → 0 según la foto de hoy», sino **audit limpio (o residual aceptado por
escrito por Lorenz) en el momento de la ejecución**.

Nota de ramas: las alertas de Dependabot son de `main`
(`6a45dc83475018454038daf0656452dc706e8429` al auditar), pero esta propuesta
se apoya en `feature/ai-sales-p1-completion` por instrucción expresa. Un
eventual hotfix a `main` **no** forma parte de esta propuesta (§8): se decide
después, con el PR de implementación ya validado, y no se presupone aquí.
`main` y la rama de desarrollo no tienen necesariamente las mismas versiones
bloqueadas.

## 2. Composer — 95 advisories / 8 paquetes

Directas en `composer.json`: `stripe/stripe-php ^17.4`,
`phpmailer/phpmailer ^7.0`, `firebase/php-jwt ^6.11`,
`minishlink/web-push ^9.0`, `webklex/php-imap ^6.2`; dev:
`phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.2`. Lock: 40 paquetes de
producción + 28 dev. Ningún paquete dev aparece en el audit aportado.

| Paquete | Advisories (audit) | Instalada (lock) | Origen | Objetivo propuesto (mínimo verificado) | ¿Cabe en la restricción actual? |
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
  verify. Por eso va aislado lógicamente (§6.5), nunca mezclado en el mismo
  commit que los parches compatibles.

Sin advisories en el audit aportado: `stripe/stripe-php v17.4.0`,
`minishlink/web-push v9.0.3`, `webklex/php-imap 6.2.0` y el resto de
transitivas. Que `web-push`/`php-imap` no tengan advisory propio no elimina
el riesgo de sus transitivas (arriba). **Si al resolver Composer exige subir
también `minishlink/web-push`, `webklex/php-imap`, `stripe/stripe-php` o
cualquier paquete no listado en §6, se para y se pide aprobación nueva**
(condición de parada, §6.7): esta propuesta no autoriza actualizaciones no
relacionadas.

No desactivar nunca la verificación de advisories (`audit.ignore`,
`--no-audit` en update) como «solución». La imagen `composer` de
`docker-compose.yml` (sin tag fijo hoy, herramienta desactualizada según el
inventario de PR F) **no** se toca en esta propuesta: fijar su versión es
tooling, no un advisory, y su versión exacta está por fijar por Lorenz (§8).

## 3. Node — dos manifiestos, un `node_modules` versionado

### 3.1 `public/` (bridge WebSocket, runtime real)

Directas exactas: `express 5.1.0`, `ws 8.18.3`, `cors 2.8.5`;
engines Node 24.3.0 / npm 11.7.0. `public/ws-server.js` usa `express`,
`ws` y `cors`; no se encontró `trust proxy` configurado. Lock: 70 paquetes.

| Paquete | Instalada | Objetivo propuesto | Nota |
|---|---|---|---|
| `proxy-addr` (transitiva de express) | 2.0.7 | **≥2.0.8** | CVE-2026-90711 / GHSA-jqcg-44mw-7w3h, **crítica** (CVSS 9.1): spoofing de IP solo si se configura una subred de confianza IPv4-mapped IPv6. Sin `trust proxy` en el bridge, la explotabilidad actual es condicional/baja, pero es la crítica de Dependabot casi con seguridad y el parche cabe en el rango `^2.0.7` de express. |
| `body-parser` (transitiva) | 2.2.0 | **≥2.4.0** | GHSA-27r3-jxmh-p828, alta: DoS con bytes tras cuerpo comprimido vía `express.json()`/`urlencoded`. El bridge expone HTTP `/notify` y WS tras nginx. Cabe en `^2.2.0`. |
| `qs` (transitiva) | 6.14.0 | **≥6.16.3** (objetivo a confirmar con `npm audit`; 6.17.2 es la última conocida) | Varios DoS (isBuffer, arrayLimit). Los backports 6.14.4 no cierran todos los rangos del advisory DB según la fuente consultada; por eso no se propone 6.14.4. |
| `ws` (directa) | 8.18.3 | **≥8.23.0** | GHSA-37g9-w4hg-h9qr, alta: agotamiento de memoria por pong automáticos ante flood de ping. **Exposición directa**: es el servidor WS expuesto vía nginx `/ws`. Exige cambiar el pin exacto en `public/package.json`. |
| `express` (directa) | 5.1.0 | **Desconocido** | No verificado si 5.1.0 tiene advisories propios ni cuál es la última 5.x parcheada. No se actualiza en esta propuesta; si `npm audit` lo exige, condición de parada (§6.7). |
| `cors` (directa) | 2.8.5 | **Desconocido** | Sin advisory verificado en esta auditoría; confirmar con `npm audit`. No se actualiza en esta propuesta. |

El resto de transitivas de `public/package-lock.json` (accepts, send,
serve-static, path-to-regexp 8.2.0, cookie 0.7.2, etc.): estado
**desconocido** hasta ejecutar `npm audit` (§1). No se afirma que estén
limpias. Si el audit revela advisories fuera de los cuatro paquetes de la
tabla, condición de parada (§6.7), no ampliación silenciosa del alcance.

### 3.2 Raíz (`package.json`: `cors ^2.8.5`, `pg ^8.16.3`)

Lock raíz: `pg 8.16.3` y transitivas, `cors 2.8.5`. No se encontró en esta
auditoría qué proceso de producción lo ejecuta (el bridge vive en
`public/`). Estado de advisories **desconocido** (sin `npm audit`).
En esta propuesta el manifiesto raíz **solo se audita, no se modifica ni se
retira**: si el audit lo marca, se reporta y Lorenz decide aparte si es
manifiesto muerto (retirarlo) o runtime real (actualizarlo). No se retira
nada sin aprobación.

### 3.3 `public/node_modules` versionado (624 ficheros en el árbol base)

Dependabot escanea también ese árbol, lo que infla/duplica alertas y hace que
«actualizar el lock» no baste si producción ejecuta el `node_modules`
versionado. Ya registrado en PR F: no retirarlo hasta verificar el paso de
instalación en producción (`npm ci` en `public/`) y el rollback.
Propuesta exacta (§6.3): **actualizar también el `node_modules` versionado en
el mismo commit Node**, limitado a los paquetes actualizados, para que lock y
árbol ejecutable nunca diverjan; **no** retirarlo en este PR (§8).

## 4. Python — `ai-sales-agent/`

Directas fijadas en `requirements.txt`: `fastapi==0.162.0`,
`uvicorn[standard]==0.54.0`, `openai==3.37.0`, `pydantic==2.14.1`,
`httpx==0.28.1`, con `-c constraints.txt` (29 paquetes, baseline
`pip freeze` aportado por Lorenz el 2026-12-19). Servicio interno:
`127.0.0.1:8010` en compose, con token; no expuesto a internet según
`docker-compose.yml`.

| Paquete | Instalada | Objetivo propuesto | Nota |
|---|---|---|---|
| `fastapi` | 0.162.0 | **≥0.163.2** (objetivo exacto desconocido) | GHSA-f56c-v883-vx8r corregido en 0.163.2 según la fuente consultada; la última conocida es posterior. Re-fijar tras `pip-audit`. |
| `starlette` (transitiva) | 1.9.0 | **1.11.0** | CVE-2026-155725 / GHSA-g2cf-gvmv-xqv6, alta (DoS multipart por charset, 2026-12-18). Exposición condicionada a `request.form()`/multipart; el agente usa JSON según el código, y `python-multipart` ni siquiera está en constraints. Aun así debe subir con FastAPI. |
| Resto (uvicorn, openai, pydantic, httpx y transitivas) | ver constraints | **Desconocido** | Sin `pip-audit` no se afirma nada. `httpx 0.28.1` aparece sin advisory en una fuente, pero eso no es un audit. Si `pip-audit` marca algo más, condición de parada (§6.7). |

### Procedencia e integridad (riesgo propio, aparte de CVE)

- `constraints.txt` **no es un lockfile con hashes**: es un `pip freeze`
  aportado manualmente, sin `--require-hashes`, sin marcadores de plataforma
  (`uvloop`/`httptools`/`watchfiles` de `uvicorn[standard]` son
  específicos de plataforma) y con paquetes llamativos por duplicidad
  (`httpcore`+`httpcore2`, `httpx`+`httpx2`, `opentelemetry-api`,
  `truststore`) cuya necesidad no consta. Si el freeze vino de un entorno
  con paquetes ajenos al servicio, la imagen arrastra superficie innecesaria.
  Propuesta exacta (§6.4): regenerar `constraints.txt` desde un entorno
  limpio que instale solo `requirements.txt`, y verificar procedencia de cada
  paquete resuelto contra PyPI. Convertirlo en lock con hashes
  (`--require-hashes`) y reestructurar `requirements` es un cambio de
  infraestructura aparte: **no** entra en esta propuesta (§8), porque mezclarlo
  con los parches impediría atribuir un fallo a una causa u otra.
- `ai-sales-agent/Dockerfile`: `python:3.12-slim` sin digest, `pip install`
  sin hashes, copia también `tests/` a la imagen y no declara usuario no
  root. Nada de esto se cambia en esta propuesta (§8).
- CI (`.github/workflows/php.yml`) instala `requirements.txt` y corre los
  tests Python, pero no ejecuta `pip-audit` ni `npm audit` ni
  `composer audit`: los advisories no rompen CI hoy. Añadir gates exige
  editar workflows, que esta integración no puede escribir (ver
  `docs/pr-f-ci-workflow-patch.md`); queda fuera (§8) y lo aplica Lorenz.

## 5. Prioridad por exposición en producción

1. **P0 — `firebase/php-jwt` (auth a internet) + `phpmailer` (SMTP con datos
   de terceros).** Severidad de advisory menor que otros, exposición mayor.
   PHPMailer es parche dentro de rango y va en el commit Composer compatible;
   php-jwt es salto mayor y va aislado al final (§6.5).
2. **P1 — Node bridge: `ws` (WS expuesto), `body-parser`/`qs` (HTTP del
   bridge), `proxy-addr` (crítica condicional, parche trivial).**
3. **P1 — Cadena web-push: `web-token` + `spomky` + `guzzle` + `psr7`.**
   Endpoints/claves de suscripción son datos del navegador del usuario;
   volumen de advisories alto y bloquea updates de Composer.
4. **P2 — `symfony/http-foundation` y `nesbot/carbon`.** Parche patch-level,
   exposición directa probablemente nula; van en el mismo commit Composer
   compatible por coste marginal cero, no como hotfix.
5. **P2 — Python (interno, tras token, solo loopback).** Subir
   fastapi/starlette y regenerar constraints desde entorno limpio antes de
   producción, sin urgencia de hotfix mientras no se exponga.


## 6. Propuesta exacta de implementación (un solo PR)

### 6.0 Forma: un PR, cinco commits, jwt aislado

- **Un único PR draft de implementación**, rama propuesta
  `security/dependency-remediation`, base `feature/ai-sales-p1-completion`
  (HEAD re-verificado en el momento de crearla; si la base avanzó desde
  `dedf6d5…`, se re-auditan los locks contra el nuevo HEAD antes de tocar
  nada y cualquier diferencia de versiones se reporta, no se asume).
- **Cinco commits**, en este orden, cada uno reversible por separado:

  | # | Commit propuesto | Contenido exacto |
  |---|---|---|
  | 1 | `chore(security): composer compatible updates (phpmailer, web-push chain, symfony, carbon)` | §6.2 |
  | 2 | `chore(security): node bridge updates (ws, proxy-addr, body-parser, qs)` | §6.3 |
  | 3 | `chore(security): python fastapi/starlette + clean constraints` | §6.4 |
  | 4 | `test(auth): firebase/php-jwt regression coverage (login, refresh, email verification)` | §6.5, solo tests, sin tocar la dependencia |
  | 5 | `fix(security): firebase/php-jwt ^7.0 (isolated major upgrade)` | §6.5, solo jwt + adaptaciones de sus call sites si la API rompe |

- **Por qué jwt en commits separados dentro del mismo PR, y no en un PR
  aparte:** un solo PR da una sola revisión, una sola CI y una sola aprobación;
  el commit 5 es el último y solo toca `firebase/php-jwt` (y, si acaso, sus
  call sites), así que si la regresión de autenticación falla, se descarta o
  revierte ese commit y los commits 1–4 siguen siendo mergeables sin rehacer
  locks. Un PR aparte para jwt tocaría el mismo `composer.lock` que el commit
  1 y generaría conflictos de lock y doble CI sobre la misma base. El
  aislamiento lógico se logra por commit + cobertura dedicada previa
  (commit 4, verde sobre v6 antes de subir), no por multiplicar PRs.
- **Sin actualizaciones no relacionadas.** Solo cambian los paquetes listados
  en §6.2–§6.5. Todo lo demás que el resolver quiera mover es condición de
  parada (§6.7).
- **Regla de versiones:** el objetivo de cada paquete es el mínimo verificado
  de §2–§4. Se acepta sin nueva aprobación solo un parche superior dentro de
  la misma línea indicada (p. ej. `phpmailer 7.4.x`, `web-token 4.2.x`,
  `guzzle 7.19.x`) si el resolver lo exige por dependencias, y la versión
  resuelta exacta queda registrada en el PR. Un salto de línea menor/mayor no
  listado (p. ej. `web-token 4.3.x` en lugar de 4.2.10, `qs` por encima de lo
  que cierre el audit, `fastapi` por encima de la línea que cierre
  GHSA-f56c-v883-vx8r) **no** se acepta en silencio: se para y se consulta
  (§6.7). No se inventa ninguna versión objetivo que no esté en §2–§4.
- **Rollback:** revertir el commit del ecosistema afectado (lock + manifiesto
  vuelven juntos). Revertir el commit 5 devuelve auth a `^6.11` sin tocar el
  resto. Ningún commit mezcla ecosistemas, así que ningún rollback arrastra a
  otro.

### 6.1 Paso 0 obligatorio: audits de línea base (antes de tocar nada)

Sin estos resultados no se aplica ninguna actualización, porque cierran los
«desconocido» de §1/§3/§4 y fijan la foto antes/después. Se ejecutan en el
host de Lorenz o en un entorno con PHP/Composer/Node/Python y acceso a los
registros (este entorno no los tiene: §1), y su salida JSON se adjunta al PR
de implementación:

```bash
# Composer (raíz del repo)
composer audit --locked --format=json > /tmp/audit-composer-before.json

# Node: raíz (solo auditoría, no se modifica) y public/ (bridge)
npm audit --package-lock-only --json > /tmp/audit-npm-root-before.json
cd public && npm audit --package-lock-only --json > /tmp/audit-npm-public-before.json && cd ..

# Python
pip-audit -r ai-sales-agent/requirements.txt --format json > /tmp/audit-pip-before.json
```

Además, Lorenz exporta las alertas de Dependabot de `main` (paquete,
severidad, manifiesto) o confirma que el desglose sigue desconocido; sin ese
export, el cierre se declara contra los audits de cada ecosistema, **no**
contra el conteo 1/7/23/3 de Dependabot.

**Condición de parada del paso 0:** si algún audit marca paquetes con
advisory que no están listados en §6.2–§6.5 (p. ej. `express`, `cors`, `pg`,
transitivas Node/Python no listadas, paquetes dev), no se amplía el alcance:
se reporta la lista exacta y Lorenz decide si entran en este PR o quedan como
residual aceptado por escrito.

### 6.2 Commit 1 — Composer compatible (sin jwt)

Cambios exactos:

- `composer.json`: **único** cambio de restricción:
  `"phpmailer/phpmailer": "^7.0"` → `"^7.4"`. Ninguna otra restricción se toca
  en este commit (en particular, `firebase/php-jwt` sigue en `^6.11`).
- `composer.lock`: solo estos siete paquetes se mueven, a ≥ el objetivo:
  `phpmailer/phpmailer` 7.0.1 → **7.4.1**, `spomky-labs/pki-framework`
  1.4.0 → **1.6.4**, `web-token/jwt-library` 4.1.2 → **4.2.10**,
  `guzzlehttp/guzzle` 7.10.0 → **7.19.1**, `guzzlehttp/psr7` 2.8.0 →
  **2.13.4**, `symfony/http-foundation` v7.4.23 → **v7.4.27**,
  `nesbot/carbon` 3.15.1 → **3.15.2**. Dependencias transitivas de estos
  siete solo si el resolver las exige para alcanzar el objetivo, enumeradas
  una a una en el PR; cualquier otro movimiento en el lock es condición de
  parada (§6.7).

Comandos exactos propuestos:

```bash
# 1. Editar composer.json: phpmailer ^7.0 -> ^7.4 (único cambio manual)
# 2. Actualizar solo los siete paquetes y sus dependencias:
composer update phpmailer/phpmailer spomky-labs/pki-framework \
  web-token/jwt-library guzzlehttp/guzzle guzzlehttp/psr7 \
  symfony/http-foundation nesbot/carbon --with-dependencies

# 3. Verificar resolución y audit (debe quedar solo el advisory de
#    firebase/php-jwt, que cierra el commit 5; cualquier otro residual
#    se reporta, no se ignora):
composer validate --strict
composer audit --locked --format=json > /tmp/audit-composer-after-commit1.json
composer show phpmailer/phpmailer spomky-labs/pki-framework \
  web-token/jwt-library guzzlehttp/guzzle guzzlehttp/psr7 \
  symfony/http-foundation nesbot/carbon firebase/php-jwt
```

Procedencia: verificar en el diff de `composer.lock` que cada paquete movido
resuelve desde Packagist con su `dist`/`source` oficiales y referencia
fijada; ningún paquete nuevo entra desde una fuente no oficial. Si
`composer update` se niega a resolver por advisories de paquetes no listados,
condición de parada (§6.7), nunca `--no-audit`.

### 6.3 Commit 2 — Node bridge (`public/`)

Cambios exactos:

- `public/package.json`: **único** cambio de manifiesto:
  `"ws": "8.18.3"` → `"8.23.0"` (pin exacto, como hoy). `express 5.1.0` y
  `cors 2.8.5` no se tocan. No se añaden `overrides` ni dependencias directas
  nuevas: `proxy-addr`, `body-parser` y `qs` siguen siendo transitivas.
- `public/package-lock.json`: solo se mueven `ws` 8.18.3 → **8.23.0**,
  `proxy-addr` 2.0.7 → **≥2.0.8**, `body-parser` 2.2.0 → **≥2.4.0** y
  `qs` 6.14.0 → **≥6.16.3** (versión resuelta exacta registrada en el PR;
  si `npm audit` exige más que el mínimo, se aplica la regla de versiones de
  §6.0). Cualquier otro paquete que `npm update` mueva en el lock se revierte
  o es condición de parada (§6.7).
- `public/node_modules/**`: se actualiza en el mismo commit, limitado a los
  paquetes anteriores, para que el árbol versionado coincida con el lock
  (§3.3). No se retira el árbol.
- Manifiesto raíz (`package.json`/`package-lock.json`): **sin cambios**
  (solo auditado en §6.1).

Comandos exactos propuestos:

```bash
cd public
npm install ws@8.23.0 --save-exact
npm update proxy-addr body-parser qs
npm audit --json > /tmp/audit-npm-public-after.json
npm audit signatures
cd ..
```

Procedencia: `npm audit signatures` debe verificar firmas del registro (y
atestaciones de procedencia donde existan) de todo lo instalado; un fallo de
firma es condición de parada. El diff de `public/package-lock.json` se revisa
paquete a paquete contra la lista de arriba antes de commitear.

### 6.4 Commit 3 — Python (`ai-sales-agent/`)

Cambios exactos:

- `ai-sales-agent/requirements.txt`: **único** cambio de pin directo:
  `fastapi==0.162.0` → `fastapi==0.163.2` (mínimo verificado; si `pip-audit`
  del paso 0 exige una versión superior para cerrar GHSA-f56c-v883-vx8r, se
  para y se consulta antes de fijar otra, §6.0/§6.7). `uvicorn[standard]`,
  `openai`, `pydantic` y `httpx` no cambian de pin.
- `ai-sales-agent/constraints.txt`: regenerado desde un entorno limpio (ver
  comandos), con `starlette` 1.9.0 → **1.11.0** y `fastapi` en su nuevo pin.
  El resto de pins solo cambia si el resolver lo exige por compatibilidad con
  fastapi/starlette, enumerado paquete a paquete en el PR. Los paquetes
  duplicados/extraños señalados en §4 (`httpcore2`, `httpx2`,
  `opentelemetry-api`, `truststore`, …) **no** se retiran a mano: si el
  entorno limpio no los instala, desaparecen del freeze y eso se declara
  explícitamente en el PR como consecuencia de regenerar, con la lista exacta
  de altas/bajas; si el entorno limpio sí los instala, se quedan y se dice.
- Sin cambios en `ai-sales-agent/Dockerfile` ni en código del agente.

Comandos exactos propuestos:

```bash
# Entorno limpio, solo con los requirements del servicio:
python3 -m venv /tmp/ai-sales-clean-venv
/tmp/ai-sales-clean-venv/bin/pip install --upgrade pip
# (editar antes requirements.txt: fastapi==0.162.0 -> fastapi==0.163.2)
/tmp/ai-sales-clean-venv/bin/pip install -r ai-sales-agent/requirements.txt
/tmp/ai-sales-clean-venv/bin/pip freeze > ai-sales-agent/constraints.txt
/tmp/ai-sales-clean-venv/bin/pip check
pip-audit -r ai-sales-agent/requirements.txt --format json \
  > /tmp/audit-pip-after.json
```

Procedencia: para cada paquete del nuevo `constraints.txt`, verificar que
resuelve desde PyPI (índice oficial, sin índices extra) y registrar en el PR
la lista exacta de cambios de pin frente al constraints anterior. Si
`pip-audit` marca paquetes fuera de fastapi/starlette, condición de parada
(§6.7).

### 6.5 Commits 4 y 5 — `firebase/php-jwt` aislado, con regresión de auth

**Commit 4 (solo tests, dependencia intacta en `^6.11`/v6.11.1).** Cobertura
de regresión dedicada de autenticación, reutilizando la infraestructura de
tests existente, que debe pasar en verde sobre v6 **antes** de subir:

- Login: credenciales válidas emiten token; inválidas rechazan sin emitir.
- Refresh: token de refresh válido renueva; expirado, revocado o con firma
  alterada rechaza.
- Verificación de email: token válido verifica; expirado/alterado rechaza.
- Tokens malformados, algoritmo inesperado y clave incorrecta rechazan
  (ningún camino acepta por defecto).
- Fixture de compatibilidad: un token emitido con v6.11.1 (generado en este
  commit, con clave de test) queda fijado como fixture para verificar en el
  commit 5 si v7 lo sigue aceptando.

Ningún test aprobado existente se modifica ni se debilita para que esto pase;
si la cobertura exige tocar tests existentes, se enumeran en el PR.

**Commit 5 (solo jwt).** Cambios exactos:

- Antes de tocar nada: leer el changelog de `firebase/php-jwt` 7.0.0 y
  registrar en el PR los cambios de API, longitud mínima de clave y
  compatibilidad de tokens que declare. Hoy son **desconocidos** (§2).
- `composer.json`: `"firebase/php-jwt": "^6.11"` → `"^7.0"`. Ninguna otra
  restricción se toca en este commit.
- `composer.lock`: solo se mueve `firebase/php-jwt` v6.11.1 → la versión 7.x
  resuelta (mínimo 7.0.0; última conocida 7.3.1 a 2026-12-16; la resuelta
  exacta se registra en el PR y cualquier movimiento adicional en el lock es
  condición de parada).
- Código: solo se adaptan los call sites de jwt (login, refresh, verificación
  de email y cualquier otro que la búsqueda de usos encuentre, enumerados en
  el PR) si la API de 7.x rompe. Sin refactors ni cambios de comportamiento
  de auth más allá de lo que la librería exija. Si la adaptación resulta
  extensa o exige cambiar el formato de token/sesiones, condición de parada.
- Compatibilidad de tokens ya emitidos: ejecutar el fixture del commit 4
  sobre v7. Si los tokens v6 dejan de verificar, **no** se acepta en silencio:
  se declara que el despliegue invalidaría sesiones/tokens existentes y
  Lorenz decide antes de mergear (ventana, aviso, o asumir re-login).

Comandos exactos propuestos:

```bash
composer require firebase/php-jwt:^7.0 --minimal-changes
composer validate --strict
composer audit --locked --format=json > /tmp/audit-composer-after.json
composer show firebase/php-jwt
```

Criterio de cierre Composer: `composer audit --locked` limpio, o residual
exacto aceptado por escrito por Lorenz. Nunca `audit.ignore` ni `--no-audit`.

### 6.6 Matriz de validación (toda, antes de declarar el PR listo)

Quality gate completo del proyecto en cada commit que toque su ecosistema, y
matriz completa sobre el HEAD final del PR. **PHP 8.3 y 8.4** en todo lo PHP
(local donde el entorno lo permita y CI en ambas versiones):

| Área | Validación exacta |
|---|---|
| Resolución | `composer validate --strict`; instalación limpia desde lock (`composer install`) en PHP 8.3 y 8.4; `npm ci` en `public/`; instalación limpia Python desde `requirements.txt`+`constraints.txt` regenerado. |
| Audits antes/después | §6.1 contra: `composer audit --locked`, `npm audit` (raíz y `public/`), `pip-audit`. JSON adjuntos al PR; residuales enumerados, ninguno ignorado en silencio. |
| Procedencia | Composer: `dist`/`source` oficiales en el diff del lock. Node: `npm audit signatures` en verde. Python: resolución solo desde PyPI y lista exacta de cambios de pin. Ninguna fuente no oficial en ningún ecosistema. |
| PHP general | Sintaxis PHP (mismo alcance que el workflow oficial), suite PHPUnit completa, suite de integración PostgreSQL completa (base aislada `allstockcontrol_test`, con sus guardas), PHPStan, `git diff --check` staged y unstaged. Sin debilitar tests aprobados (en particular, las expectativas SMTP `never()` de AI Sales se conservan). |
| Auth / jwt (commits 4–5) | Regresión dedicada de §6.5: login, refresh, verificación de email, tokens expirados/alterados/algoritmo inesperado, y fixture de token v6 verificado sobre v7. Verde sobre v6 (commit 4) y sobre v7 (commit 5), en PHP 8.3 y 8.4. |
| SMTP / PHPMailer (commit 1) | Tests de envío del sistema (`public/inc/functions.php`) y de AI Sales (`SalesEmailSender`) contra stub/fake SMTP local, **sin enviar correo real**: cabeceras, adjuntos, direcciones IDN/SMTPUTF8 y rechazo de inyección CRLF en nombre/dirección. |
| Web-push (commit 1) | Firma VAPID con web-token/spomky y envío vía guzzle contra endpoint fake: suscripción válida firma y entrega; endpoint/clave inválidos fallan sin filtrar datos. |
| IMAP (commit 1) | Parseo de correo vía `webklex/php-imap` (symfony/http-foundation y carbon transitivos) con fixtures existentes o nuevos enumerados. |
| WebSocket / bridge (commit 2) | Tests JS existentes más: cliente autorizado recibe eventos, no autorizado no recibe ninguno, `/notify` HTTP autenticado responde y sin autenticar rechaza, reconexión y renovación de token, y comportamiento ante flood de ping (el advisory de `ws`) sin crecimiento de memoria descontrolado. |
| Python (commit 3) | Suite Python del agente completa, `pip check` limpio, arranque del servicio y endpoint de salud/generación con OpenAI mockeado (sin llamadas reales). |
| CI | Runs de GitHub Actions del PR en verde en PHP 8.3 y 8.4 (incluidos jobs JS/Python que ya existan), leídos directamente, con SHA y run IDs registrados en el informe. CI verde no sustituye la matriz anterior. |

Lo que no pueda ejecutarse en el entorno del agente (p. ej. audits bloqueados
por registro, §1) se declara como **no ejecutado** en el PR, con el bloqueo
exacto, y se ejecuta en el host de Lorenz o en CI antes de pedir merge. No se
declara superada ninguna validación no ejecutada.

### 6.7 Condiciones de parada (volver a Lorenz antes de seguir)

1. Un audit (paso 0 o posterior) marca paquetes fuera de §6.2–§6.5.
2. El resolver exige subir paquetes no listados (`minishlink/web-push`,
   `webklex/php-imap`, `stripe/stripe-php`, `express`, `cors`, `pg`,
   transitivas no listadas) o saltar de línea de versión no autorizada (§6.0).
3. `firebase/php-jwt` 7.x invalida tokens/sesiones existentes, exige claves
   nuevas o su adaptación de call sites deja de ser acotada.
4. Falla una firma/procedencia, o un paquete resuelve desde una fuente no
   oficial.
5. La regeneración de `constraints.txt` produce altas/bajas de paquetes que
   no se explican solo por fastapi/starlette y el entorno limpio.
6. Cualquier validación de §6.6 falla por causa de la actualización (se
   corrige la causa o se revierte el commit; nunca se debilita el test).

Ante una condición de parada se reporta el hecho exacto (comando, salida,
paquetes y versiones implicadas) y se espera decisión. No se amplía el
alcance por iniciativa propia.

## 7. Cambios PostgreSQL

Ninguno. Ni este PR ni el PR de implementación propuesto tocan esquema ni
datos; no hay SQL incremental. La suite de integración PostgreSQL se ejecuta
solo como validación (§6.6), sobre la base aislada de tests.

## 8. Lo que esta propuesta no hace

- No aplica ninguna actualización: todo lo anterior es propuesta pendiente de
  la aprobación de §9. Este PR (#13) solo actualiza este documento.
- No incluye hotfix a `main` (§1), ni merge ni despliegue de nada.
- No retira `public/node_modules` versionado ni el manifiesto Node raíz.
- No convierte `constraints.txt` en lock con hashes, no toca
  `ai-sales-agent/Dockerfile` (digest, usuario, `tests/` en imagen) y no fija
  la versión de la imagen `composer` de `docker-compose.yml`.
- No añade `dependabot.yml` ni gates de audit en CI (workflows: los aplica
  Lorenz; ver `docs/pr-f-ci-workflow-patch.md`).
- No actualiza ningún paquete fuera de la lista de §6.2–§6.5, aunque haya
  versiones nuevas disponibles.

Esos puntos quedan como trabajo posterior separado, a decidir por Lorenz con
este PR ya cerrado; no son ocho PRs encubiertos ni condición para ejecutar
§6, salvo que un audit los convierta en condición de parada (§6.7).

## 9. Solicitud de aprobación única consolidada (Lorenz)

Una sola decisión aprueba o rechaza el paquete completo. No hay aprobación
por bloques:

- [ ] **Apruebo la propuesta consolidada de §6**: crear el PR draft de
  implementación `security/dependency-remediation` sobre
  `feature/ai-sales-p1-completion`, con los cinco commits exactos de §6.0
  (Composer compatible con `phpmailer ^7.4`; Node bridge con `ws 8.23.0` y
  transitivas a los mínimos de §3.1, incluido el `node_modules` versionado;
  Python con `fastapi==0.163.2`, `starlette 1.11.0` y `constraints.txt`
  regenerado desde entorno limpio; tests de regresión de auth; y
  `firebase/php-jwt ^7.0` aislado en el último commit), ejecutando antes los
  audits del paso 0 (§6.1), validando con la matriz completa de §6.6 en
  PHP 8.3 y 8.4, y parando ante cualquiera de las condiciones de §6.7.
  Entiendo que aprobar esto **no** aprueba merge ni despliegue, que se
  pedirán aparte con el PR validado, y que los puntos de §8 quedan fuera.

Si Lorenz quiere cambiar algún objetivo, exclusión o la forma (p. ej. jwt en
PR aparte pese a §6.0), se enmienda este documento antes de crear el PR de
implementación, no durante su ejecución.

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
confirmación autoritativa es el audit de cada ecosistema al ejecutar §6.

## 11. Implementación ejecutada (2026-12-20, aprobación de Lorenz)

Lorenz aprobó la propuesta consolidada de §6. La implementación se aplicó
sobre esta misma rama/PR #13 (draft) en cinco commits, en el orden de §6.0,
con `firebase/php-jwt` aislado en el último. Sin merge ni despliegue.

### Audits de línea base (§6.1) y posteriores

- **Composer:** línea base re-ejecutada: **95 advisories / 8 paquetes**
  (idéntica a la aportada por Lorenz). Tras el commit 1: solo el advisory de
  `firebase/php-jwt`. Tras el commit 5: **`composer audit --locked` limpio**
  (`advisories: []`, `abandoned: []`).
- **npm (raíz y `public/`):** `npm audit` sigue bloqueado desde este entorno
  (403 `policy_denied` del registro), sin evasión. Lorenz lo ejecutó en su
  host: raíz **0 vulnerabilidades**; `public/` **1 alta** en
  `path-to-regexp 8.2.0` (GHSA-j3q9-mxjg-w52f, GHSA-27v5-c462-wpq7).
  Corrección final: `path-to-regexp` 8.2.0 → **8.4.2** (primera parcheada
  8.4.0; 8.4.2 es la última 8.x), compatible con `router 2.2.0`
  (`path-to-regexp: ^8.0.0`); solo se movió esa transitiva en
  `public/package-lock.json` y en el `public/node_modules` versionado,
  verificado con `npm ci` limpio y suite JS completa. Re-ejecutar
  `npm audit` en el host de Lorenz para confirmar 0 en `public/`.
  `npm audit signatures` en `public/`: firmas del registro verificadas.
- **Python:** `pip-audit` línea base: **1 vulnerabilidad**,
  `opentelemetry-api 1.45.1` (CVE-2026-126360, fix 1.45.2). No marcó
  fastapi/starlette. Tras el commit 3: **sin vulnerabilidades conocidas**.

### Versiones resueltas exactas

- **Commit 1 (Composer compatible):** `phpmailer/phpmailer` v7.0.1 → v7.4.1
  (restricción `^7.0` → `^7.4`), `spomky-labs/pki-framework` 1.4.0 → 1.6.4,
  `web-token/jwt-library` 4.1.2 → 4.2.10, `guzzlehttp/guzzle` 7.10.0 →
  7.19.1, `guzzlehttp/psr7` 2.8.0 → 2.13.8 (guzzle 7.19.1 exige `^2.13.8`;
  dentro de la línea 2.13.x aceptada en §6.0), `symfony/http-foundation`
  v7.4.23 → v7.4.27, `nesbot/carbon` 3.15.1 → 3.15.2. Transitivas exigidas
  por el resolver, enumeradas: `brick/math` 0.14.1 → 1.0.0,
  `guzzlehttp/promises` 2.3.0 → 2.6.2, `symfony/deprecation-contracts`
  v3.6.0 → v3.8.1, `symfony/polyfill-mbstring` v1.43.3 → v1.44.1,
  `symfony/polyfill-php80` (nueva) v1.43.0, `symfony/polyfill-php83`
  v1.43.0 → v1.44.1, `symfony/translation` v7.4.23 → v7.4.27. Un primer
  `composer update` sin fijar versiones resolvió fuera de las líneas
  aprobadas (phpmailer 7.5.0, web-token 4.3.1, carbon 3.16.0); se descartó
  y se re-resolvió con versiones exactas. Ningún otro paquete se movió.
- **Commit 2 (Node bridge):** `ws` 8.18.3 → 8.23.0 (pin exacto),
  `proxy-addr` 2.0.7 → 2.0.8, `body-parser` 2.2.0 → 2.4.0, `qs` 6.14.0 →
  6.16.3 (exacto aprobado; `npm update` resolvía 6.17.2 y se corrigió el
  lock a 6.16.3 con su integridad oficial, verificado con `npm ci` limpio).
  Transitivas exigidas por `body-parser` 2.4.0/`qs` 6.16.3, enumeradas:
  `content-type` 2.1.0 (anidada en body-parser y type-is), `debug`
  4.4.1 → 4.4.3, `es-object-atoms` 1.1.1 → 1.1.2, `hasown` 2.0.2 → 2.0.4,
  `http-errors` 2.0.0 → 2.0.1, `iconv-lite` 0.6.3 → 0.7.3,
  `object-inspect` 1.13.4 → 1.14.0, `raw-body` 3.0.0 → 3.0.2,
  `side-channel` 1.1.0 → 1.1.1, `side-channel-list` 1.0.0 → 1.0.1,
  `type-is` 2.0.1 → 2.1.0; desaparece `http-errors/node_modules/statuses`
  anidada (deduplicada). `public/node_modules` versionado actualizado en el
  mismo commit, limitado a los paquetes anteriores. Manifiesto raíz sin
  cambios. `express 5.1.0` y `cors 2.8.5` intactos.
- **Commit 3 (Python):** `fastapi` 0.162.0 → 0.163.2, `starlette` 1.9.0 →
  1.11.0 y, como cambio extra exigido por el audit de línea base,
  `opentelemetry-api` 1.45.1 → 1.45.2 (fix mínimo de CVE-2026-126360;
  paquete fuera de la lista de §6.4, se declara aquí para revisión).
  `constraints.txt` verificado desde un venv limpio instalando solo
  `requirements.txt`: resuelve con solo esos tres cambios, sin altas ni
  bajas de paquetes; los duplicados señalados en §4 (`httpx2`, `httpcore2`,
  `truststore`, …) sí los instala el entorno limpio y se quedan.
- **Commit 4 (tests auth):** `tests/Auth/JwtAuthRegressionTest.php` (7 tests),
  verde sobre php-jwt v6.11.1 antes del salto. Incluye fixture de token
  emitido con v6.11.1. Refresh y verificación de email son tokens opacos en
  BD, no JWT.
- **Commit 5 (jwt aislado):** `firebase/php-jwt` v6.11.1 → v7.3.1
  (restricción `^6.11` → `^7.0`), único paquete movido en el lock. Sin
  cambios de código: la API usada (`JWT::encode`, `JWT::decode` con `Key`
  HS256) es compatible. El changelog 7.0.0 añade validación de longitud de
  clave: HS256 exige ≥32 bytes; la clave actual del proyecto (35 bytes)
  cumple. El fixture v6 verifica sobre v7: **las sesiones/tokens existentes
  no se invalidan**.

### Validación ejecutada

- Quality gate completo local (PHP 8.3.6, PostgreSQL 16 aislado
  `allstockcontrol_test`): sintaxis PHP OK, **PHPUnit 376 tests / 2080
  assertions** (369 previos + 7 de auth), **integración PostgreSQL 100
  tests / 1366 assertions**, PHPStan sin errores. `composer validate
  --strict` sigue fallando por causa preexistente ajena (sin `name`/
  `description` en composer.json); no se tocó.
- Instalaciones limpias: `composer install` desde lock OK; `npm ci` en
  `public/` OK; venv Python limpio desde `requirements.txt` OK con
  `pip check` limpio.
- JS: suite completa OK (`WsBridgeValidationTest`, `WsRealIntegrationTest`
  real HTTP/WebSocket, `AiSalesRegenLifecycleTest`).
- Python: **63 tests OK** con el set actualizado.
- No ejecutado: `npm audit` (bloqueado, arriba), PHP 8.4 local (lo cubre CI),
  build Docker real, envío SMTP real (prohibido), firma VAPID contra
  endpoint real. Dependabot sigue sin verificarse por API (403).

### Cambios PostgreSQL

Ninguno. Sin SQL incremental.

Pendiente antes de merge: revisión de Friday, re-confirmación de
`npm audit` en `public/` en el host de Lorenz tras 8.4.2,
autorización explícita de Lorenz para merge y despliegue por separado.
