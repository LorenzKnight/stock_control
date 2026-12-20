# AI Sales P1 — preparación para producción (PR G)

Guía operativa para desplegar AI Sales P1 sin enviar correo real
durante la verificación y sin tocar producción hasta la
aprobación explícita de Lorenz. Nada de esta guía autoriza por
sí solo un despliegue, un merge ni cambios en el servidor.

Base: `feature/ai-sales-p1-completion`
(`dedf6d542a7ecee6f1389b759b74676a7d3e6dba`). La implementación
de migraciones procede de `feature/database-migrations`
(`232e3247d3be081b0ec2e11bf5b3cce2e971184e`), completada contra
el esquema final de P1.

## Componentes: verificado vs no verificado

Verificado en este repositorio (código y `docker-compose.yml`):

| Componente | Proceso (repo/compose) | Notas |
|---|---|---|
| Web PHP | nginx + php-fpm en compose (`nginx`, `php`) | Lee `.env` en la raíz del repo |
| Scheduler | servicio compose `ai-sales-scheduler`: loop de 60 s con `php bin/process-sales-inbox.php` | Sync IMAP + jobs de borrador + recuperación; flock propio, exit code 0/1 |
| Agente Python | servicio compose `ai-sales-agent` (FastAPI), publicado solo en `127.0.0.1:8010` → 8000 | Token Bearer obligatorio |
| WebSocket | `node public/ws-server.js`; defaults del código: WS `127.0.0.1:3001`, bridge HTTP `127.0.0.1:3002` | En compose, PHP alcanza el bridge vía `host.docker.internal:3002` |
| PostgreSQL | servicio compose `postgres-db` (`postgres:14.1-alpine`, host `5435` → 5432); CI usa PostgreSQL 14 | Migraciones versionadas, ver abajo |

**No verificado** (no consta en este repositorio y no debe
asumirse): el servidor web de producción (¿Apache, nginx u
otro?), cómo se ejecutan en producción el scheduler, el
agente Python y el WebSocket (¿systemd, cron, compose, otro
supervisor?), sus rutas/usuarios/puertos reales, si hay un
proxy inverso delante del WebSocket y con qué configuración,
la versión y ubicación de PostgreSQL en producción, y el
contenido de `deploy-allstock.sh` (ver su sección). Antes de
desplegar, Lorenz debe confirmar esa topología real; los
ejemplos de systemd/cron y las URLs de healthcheck de esta
guía son plantillas basadas en compose/defaults del código,
no una descripción del servidor.

La aprobación humana antes de enviar correo comercial sigue
siendo obligatoria; el scheduler nunca envía correo, solo
registra entrantes, genera borradores `PENDING_APPROVAL` y
recupera envíos inciertos a `SEND_UNCERTAIN`.

## Esquema y migraciones

- `.conf/postgresql/postgresql-dump.sql`: esquema completo para
  bases **nuevas**. Nunca reaplicarlo sobre una base existente.
- `.conf/postgresql/migrations/001_ai_sales_p1.sql`: migración
  aditiva e idempotente. Funciona desde (a) producción sin
  tablas AI Sales, (b) tablas P0 sin columnas P1, (c) base ya
  inicializada desde el dump y (d) base parcialmente migrada.
  Crea las 8 tablas AI Sales si faltan, añade todas las
  columnas del esquema final que falten, verifica duplicados/
  huérfanos/estados inválidos en un preflight que aborta con
  conteos (sin contenido de mensajes) y crea índices únicos y
  constraints con los mismos nombres que el dump.
- `bin/migrate-database.sh`: runner, compatible con Bash 3.2
  (el `/bin/bash` de macOS; sin arrays asociativos ni otros
  constructos de Bash 4+). Cada migración corre en su
  propia transacción junto a su fila en `schema_migrations`
  (versión + checksum SHA-256); un fallo revierte esa migración
  completa y detiene el proceso. Un advisory lock de sesión
  serializa runners concurrentes. Si el checksum de una
  migración ya aplicada cambió, el runner aborta. Reejecutar
  sin pendientes es un no-op. No hay down migrations.
  `--status` es de solo lectura y distingue: fallo de
  conexión/consulta → error visible y exit code distinto de
  cero (nunca se reporta como pendiente); tabla
  `schema_migrations` ausente → todas `PENDING` con nota
  explicativa y exit 0, sin crear la tabla.
- Validación del runner contra PostgreSQL real: el test de
  integración `testMigrationRunnerStatusApplyChecksumAndRollback`
  (suite `phpunit.integration.xml`, la que ejecuta CI) invoca
  el runner de verdad — status sin tabla, status con fallo de
  conexión, aplicación en base sin tablas AI Sales,
  idempotencia, aborto por checksum y rollback de una
  migración que falla — y
  `tests/Shell/migrate-database-test.sh` repite esos escenarios
  como script independiente para host/CI (mismas guardas:
  `AI_SALES_PG_TESTS=1`, base exacta `allstockcontrol_test`,
  host local; restaura el esquema del dump al terminar).
  Invocarlo con `bash tests/Shell/migrate-database-test.sh`
  y las variables `AI_SALES_PG_*` del encabezado del script.

```bash
# Estado sin escribir nada
bash bin/migrate-database.sh native --status
bash bin/migrate-database.sh docker --status

# Aplicar en modo native (host con psql y acceso a la BD;
# si eso describe el servidor de producción está sin verificar)
DB_HOST=127.0.0.1 DB_PORT=5432 DB_USER=<usuario> DB_NAME=<bd> \
  bash bin/migrate-database.sh native

# Local con docker compose
make migrate          # init desde dump solo si falta users + migraciones
make migrate-status
```

Credenciales: `PGPASSWORD`/`PGSSLMODE` los consume libpq; el
script nunca los imprime. Preferir `~/.pgpass` (0600) o el
gestor de secretos del servidor antes que exportar la contraseña
en el historial del shell. `lock_timeout=30s` y
`statement_timeout=10min` están fijados en el runner; aun así,
migrar en ventana de bajo tráfico porque los índices únicos se
crean dentro de la transacción (bloqueo de escritura breve).

### Preflight de duplicados (solo lectura)

Antes de migrar producción:

```bash
psql -h <host> -U <usuario> -d <bd> -v ON_ERROR_STOP=1 \
  -f bin/ai-sales-preflight.sql
```

Informa presencia de tablas, migraciones aplicadas,
`duplicated_provider_message_id` (normalizado sin `<>`),
`duplicated_source_inbound_message_id`, huérfanos, jobs
inválidos, jobs `PROCESSING` de más de 15 min, jobs `FAILED` y
mensajes `SEND_UNCERTAIN`. Cualquier conteo de duplicados,
huérfanos o inválidos mayor que cero debe resolverse
**manualmente** (decidir qué fila sobrevive; la migración nunca
fusiona ni borra datos) y repetir el preflight. La propia
migración repite estas comprobaciones y aborta con rollback si
algo cambió entre el preflight y la aplicación.

### Backup y restore (validación obligatoria)

```bash
# Backup en formato custom, con checksum
pg_dump -h <host> -U <usuario> -d <bd> -Fc \
  -f backup-$(date +%F-%H%M).dump
sha256sum backup-*.dump > backup-*.dump.sha256

# Verificar que el backup es legible
pg_restore --list backup-<fecha>.dump > /dev/null

# Restore de prueba en una BD desechable (nunca sobre producción)
createdb -h <host> -U <usuario> allstockcontrol_restore_check
pg_restore -h <host> -U <usuario> \
  -d allstockcontrol_restore_check backup-<fecha>.dump
psql -h <host> -U <usuario> -d allstockcontrol_restore_check \
  -v ON_ERROR_STOP=1 -f bin/ai-sales-preflight.sql
dropdb -h <host> -U <usuario> allstockcontrol_restore_check
```

Un backup no verificado con restore de prueba no cuenta como
backup. Guardar copia fuera del servidor y registrar fecha,
checksum y resultado del restore de prueba.

### Rollback

1. **Código**: volver al commit anterior. El esquema de la
   migración 001 es aditivo y compatible hacia atrás (columnas
   e índices nuevos que el código anterior ignora), así que el
   rollback de código no requiere tocar la BD.
2. **Datos**: solo si hubo corrupción, restaurar el backup
   verificado con `pg_restore` en ventana de mantenimiento,
   asumiendo la pérdida de escrituras posteriores al backup.
   Nunca improvisar un down migration manual en producción.
3. Detener scheduler y agente antes de cualquier restore y
   rearrancarlos solo tras el preflight en verde.

### Base nueva (fresh install)

```bash
docker compose up -d postgres-db
make migrate   # dump inicial + migración 001 (no-op sobre el dump)
```

Sin docker: crear la BD, aplicar `postgresql-dump.sql` una sola
vez y después `bash bin/migrate-database.sh native`.

## Configuración por entorno

Plantilla completa en `.env.example` (sin secretos; `.env` nunca
se versiona). Puntos críticos:

- `APP_ENV`: solo `local`/`dev`/`development` seleccionan
  `DB_*_LOCAL`; cualquier otro valor (incluido ausente) usa
  `DB_*_PROD`. El scheduler CLI en producción debe llevar
  `APP_ENV=production` explícito; en compose se fija
  `APP_ENV=${APP_ENV:-local}`.
- `AI_SALES_AGENT_URL` / `AI_SALES_AGENT_TOKEN`: el token debe
  ser idéntico en PHP (web y scheduler) y en el agente Python.
  Sin token, el agente responde 503 (fail closed). URL interna:
  `http://ai-sales-agent:8000` en compose,
  `http://127.0.0.1:8010` si el agente escucha en el host.
- Agente Python: `AI_PROVIDER` (`openrouter` por defecto u
  `openai`), `OPENROUTER_API_KEY`/`OPENROUTER_MODEL` u
  `OPENAI_API_KEY`/`OPENAI_MODEL`, y opcionalmente
  `COMPANY_SEARCH_PROVIDER` + `BRAVE_SEARCH_API_KEY`. Imagen:
  usuario no root, sin tests, healthcheck en `/health`,
  1 worker. No exponer el puerto a internet; si hace falta
  proxy, que sea interno y con el token intacto.
- WebSocket: `NOTIFY_TOKEN` idéntico en PHP y en
  `public/ws-server.js`; sin token, bridge e identificación WS
  fallan cerrados. `NODE_ENV=production` desactiva CORS abierto.
  Defaults del código: `WS_HOST`/`BRIDGE_HOST` en `127.0.0.1`,
  puertos 3001/3002. Si en producción hay un proxy inverso
  (p. ej. `wss://` hacia 3001) está sin verificar: confirmarlo
  antes de asumirlo. El bridge solo debe ser alcanzable desde
  PHP (`AI_SALES_WS_BRIDGE_URL` según la topología real;
  en compose es `http://host.docker.internal:3002/notify`),
  nunca desde internet.
- Buzón: `IMAP_*`, `SMTP_*`, `AI_SALES_FROM_EMAIL/NAME`.
  `IMAP_VALIDATE_CERT=1` en producción.

## Scheduler: instalación y monitoreo

En compose ya existe el servicio `ai-sales-scheduler` (loop de
60 s, `restart: unless-stopped`, logs con rotación, depende de
PostgreSQL healthy). Cómo corre el scheduler en producción
está **sin verificar**; si el host real usa systemd o cron,
las plantillas siguientes sirven de punto de partida
sustituyendo usuario, ruta del repo y ruta de PHP por los
reales (comprobar con `command -v php` en el servidor). El
script ya se protege con flock y devuelve exit code distinto
de cero si alguna parte del ciclo falló (mailbox y jobs
fallan de forma independiente).

```ini
# /etc/systemd/system/ai-sales-scheduler.service
[Unit]
Description=AllStockControl AI Sales scheduler
# Solo si PostgreSQL corre como servicio systemd local
# (sin verificar); si no, dejar network-online.target.
After=network-online.target

[Service]
Type=oneshot
User=<usuario-del-servicio>
WorkingDirectory=<ruta-del-repo>
Environment=APP_ENV=production
ExecStart=<ruta-de-php> bin/process-sales-inbox.php
```

```ini
# /etc/systemd/system/ai-sales-scheduler.timer
[Unit]
Description=Run AI Sales scheduler every minute

[Timer]
OnBootSec=1min
OnUnitActiveSec=60s
Unit=ai-sales-scheduler.service

[Install]
WantedBy=timers.target
```

Alternativa cron (plantilla, rutas sin verificar):
`* * * * * cd <ruta-del-repo> && APP_ENV=production php
bin/process-sales-inbox.php >> var/log/ai-sales-scheduler.log
2>&1` con logrotate semanal.

Comportamiento ante estados límite (ya implementado y probado):

- Job `PROCESSING` abandonado (>15 min): `recoverAbandoned()`
  lo devuelve a `PENDING` consumiendo un intento, lo completa
  si ya existe borrador válido, o lo deja `FAILED` al agotar
  3 intentos. El worker antiguo no puede sobrescribir el
  resultado (claim token).
- Borrador descartado por el usuario: el job termina
  `FAILED` con `last_error='draft_discarded'` también si ya
  estaba `PROCESSING` (descartar limpia el claim token y el
  worker antiguo ya no puede completarlo), nunca se regenera
  y el reintento manual queda bloqueado. Un job `PROCESSING`
  abandonado cuyo borrador ya estaba descartado se recupera
  directamente a `FAILED`/`draft_discarded`, sin volver a
  `PENDING` ni consumir intento. Es un estado esperado, no
  una alarma.
- `SEND_UNCERTAIN`: nunca se reintenta automáticamente;
  requiere resolución manual auditada en la UI.

Monitoreo mínimo (consultas de solo lectura, p. ej. cada
5 min con alerta si algo crece):

```sql
SELECT status, count(*) FROM sales_ai_draft_jobs GROUP BY status;
SELECT count(*) FROM sales_ai_draft_jobs
 WHERE status = 'PROCESSING'
   AND claimed_at < CURRENT_TIMESTAMP - INTERVAL '15 minutes';
SELECT count(*) FROM sales_messages WHERE status = 'SEND_UNCERTAIN';
SELECT count(*) FROM sales_ai_draft_jobs
 WHERE status = 'FAILED' AND COALESCE(last_error,'') <> 'draft_discarded';
```

Además, healthchecks según la topología real (URLs de
ejemplo basadas en compose/defaults, sin verificar en
producción): `curl -fsS http://127.0.0.1:8010/health`
(agente, mapeo compose) y `curl -fsS
http://127.0.0.1:3002/health` (bridge WS; ojo: el health del
bridge vive en el puerto bridge, no en el WS), el estado del
mecanismo real del scheduler (timer systemd, cron o log del
servicio compose) y espacio en disco de logs/backups.

## Secuencia de despliegue propuesta

Secuencia lógica; los comandos concretos de parada/arranque
dependen de la topología real de producción, que está sin
verificar (ver «Componentes» y `deploy-allstock.sh`).

1. Backup verificado (arriba) + preflight en verde.
2. Detener el scheduler (por su mecanismo real) para que no
   procese jobs durante la migración. Si la web puede seguir
   durante la ventana depende del servidor real; si no, modo
   mantenimiento.
3. Actualizar código al commit aprobado e instalar
   dependencias según cómo corra cada componente en el
   servidor (p. ej. `composer install --no-dev`,
   `npm ci --ignore-scripts` en `public/` si cambió el WS,
   reconstruir/reiniciar el agente Python).
4. `bash bin/migrate-database.sh native --status` y después
   sin `--status` (modo `docker` si la BD real corre en
   compose). Verificar `schema_migrations`.
5. Reiniciar el WS con `NODE_ENV=production` y el mismo
   `NOTIFY_TOKEN`; comprobar `/health` de agente y bridge en
   sus puertos reales.
6. Smoke sin correo real: `php bin/process-sales-inbox.php
   --dry-run` (conecta IMAP en lectura, no registra mensajes
   ni genera jobs), login web, token WS (`get_ws_token.php`),
   y una notificación operativa de prueba solo si Lorenz lo
   aprueba. Nada de envíos SMTP de prueba sin aprobación.
7. Arrancar el scheduler y vigilar el primer ciclo completo y
   las consultas de monitoreo durante al menos 15 min.

## `deploy-allstock.sh`: sin verificar (bloqueo)

El script `deploy-allstock.sh` del servidor de Lorenz **no es
accesible desde este entorno** y su contenido está **sin
verificar**: PR G no lo modifica, no afirma nada sobre lo que
hace hoy y ninguna parte de esta guía debe leerse como si el
script ya cumpliera lo siguiente. Son requisitos que debería
cumplir para ser compatible con este despliegue; Lorenz debe
confirmarlos uno a uno o compartir el script para revisarlo:

- `set -euo pipefail` y aborta ante cualquier paso fallido.
- Hace backup verificado **antes** de migrar y no reaplica
  `postgresql-dump.sql` sobre la BD existente.
- Ejecuta `bash bin/migrate-database.sh native` (con
  `DB_HOST/DB_PORT/DB_USER/DB_NAME` de producción) después de
  actualizar el código y antes de rearrancar el scheduler.
- Detiene el scheduler durante la migración y lo rearranca al
  final; reinicia agente Python y WS con el entorno nuevo.
- No sobrescribe `.env` ni imprime secretos en logs.
- Ejecuta los healthchecks de agente/bridge y el smoke
  `--dry-run`, y deja el sistema detenido (no a medias) si algo
  falla, indicando el paso exacto.

Bloqueo registrado: hasta ver el script, la compatibilidad del
despliegue real queda **sin verificar**; la secuencia manual de
arriba es la referencia.

## Cambios PostgreSQL de PR G

- Nueva tabla `schema_migrations` (version, checksum,
  executed_at), creada por el runner.
- Migración `001_ai_sales_p1.sql` según lo descrito; el dump
  no cambia porque ya contiene el esquema final convergente.
- SQL incremental para bases existentes = la propia migración
  001 aplicada con el runner; no ejecutar SQL suelto a mano.
