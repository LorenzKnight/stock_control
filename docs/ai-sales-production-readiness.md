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

## Componentes

| Componente | Proceso | Notas |
|---|---|---|
| Web PHP | Apache (producción) / nginx+php-fpm (compose) | Lee `.env` en la raíz del repo |
| Scheduler | `php bin/process-sales-inbox.php` cada 60 s | Sync IMAP + jobs de borrador + recuperación; flock propio, exit code 0/1 |
| Agente Python | `uvicorn app.main:app` (FastAPI) | Solo localhost/red interna; token Bearer obligatorio |
| WebSocket | `node public/ws-server.js` | WS 3001 + bridge HTTP 3002, ambos en 127.0.0.1 tras el proxy |
| PostgreSQL | 14 en CI/compose | Migraciones versionadas, ver abajo |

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
- `bin/migrate-database.sh`: runner. Cada migración corre en su
  propia transacción junto a su fila en `schema_migrations`
  (versión + checksum SHA-256); un fallo revierte esa migración
  completa y detiene el proceso. Un advisory lock de sesión
  serializa runners concurrentes. Si el checksum de una
  migración ya aplicada cambió, el runner aborta. Reejecutar
  sin pendientes es un no-op. No hay down migrations.

```bash
# Estado sin escribir nada
bash bin/migrate-database.sh native --status
bash bin/migrate-database.sh docker --status

# Aplicar (producción: modo native contra la BD real)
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
  `WS_HOST`/`BRIDGE_HOST` en `127.0.0.1` tras Apache/Nginx
  (proxy `wss://` hacia 3001); el bridge 3002 solo debe ser
  alcanzable desde PHP (`AI_SALES_WS_BRIDGE_URL=
  http://127.0.0.1:3002/notify`), nunca desde internet.
- Buzón: `IMAP_*`, `SMTP_*`, `AI_SALES_FROM_EMAIL/NAME`.
  `IMAP_VALIDATE_CERT=1` en producción.

## Scheduler: instalación y monitoreo

En compose ya existe el servicio `ai-sales-scheduler` (loop de
60 s, `restart: unless-stopped`, logs con rotación, depende de
PostgreSQL healthy). En el host de producción (Apache), usar
systemd o cron; el script ya se protege con flock y devuelve
exit code distinto de cero si alguna parte del ciclo falló
(mailbox y jobs fallan de forma independiente).

```ini
# /etc/systemd/system/ai-sales-scheduler.service
[Unit]
Description=AllStockControl AI Sales scheduler
After=network-online.target postgresql.service

[Service]
Type=oneshot
User=www-data
WorkingDirectory=/var/www/allstockcontrol
Environment=APP_ENV=production
ExecStart=/usr/bin/php bin/process-sales-inbox.php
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

Alternativa cron: `* * * * * cd /var/www/allstockcontrol &&
APP_ENV=production php bin/process-sales-inbox.php >>
var/log/ai-sales-scheduler.log 2>&1` con logrotate semanal.

Comportamiento ante estados límite (ya implementado y probado):

- Job `PROCESSING` abandonado (>15 min): `recoverAbandoned()`
  lo devuelve a `PENDING` consumiendo un intento, lo completa
  si ya existe borrador válido, o lo deja `FAILED` al agotar
  3 intentos. El worker antiguo no puede sobrescribir el
  resultado (claim token).
- Borrador descartado por el usuario: el job termina
  `FAILED` con `last_error='draft_discarded'`, nunca se
  regenera y el reintento manual queda bloqueado. Es un estado
  esperado, no una alarma.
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

Además: `curl -fsS http://127.0.0.1:8010/health` (agente),
`curl -fsS http://127.0.0.1:3002/health` (bridge WS; ojo: el
health del bridge vive en el puerto bridge, no en el WS),
`systemctl status ai-sales-scheduler.timer` o el log del
servicio compose, y espacio en disco de logs/backups.

## Secuencia de despliegue propuesta

1. Backup verificado (arriba) + preflight en verde.
2. Detener scheduler (timer/servicio) para que no procese jobs
   durante la migración. La web puede seguir si la ventana es
   corta; si no, modo mantenimiento.
3. Actualizar código al commit aprobado, `composer install
   --no-dev`, `npm ci --ignore-scripts` en `public/` si cambió
   el WS, reconstruir/reiniciar el agente Python.
4. `bash bin/migrate-database.sh native --status` y después
   sin `--status`. Verificar `schema_migrations`.
5. Reiniciar WS con `NODE_ENV=production` y el mismo
   `NOTIFY_TOKEN`; comprobar `/health` de agente y bridge.
6. Smoke sin correo real: `php bin/process-sales-inbox.php
   --dry-run` (conecta IMAP en lectura, no registra mensajes
   ni genera jobs), login web, token WS (`get_ws_token.php`),
   y una notificación operativa de prueba solo si Lorenz lo
   aprueba. Nada de envíos SMTP de prueba sin aprobación.
7. Arrancar el scheduler y vigilar el primer ciclo completo y
   las consultas de monitoreo durante al menos 15 min.

## `deploy-allstock.sh`: supuestos y bloqueo

El script `/home/lorenz/deploy-allstock.sh` vive en el servidor
de Lorenz y **no es accesible desde este entorno**, así que PR G
no lo modifica ni puede verificar su contenido. Supuestos que
debe cumplir para ser compatible con este despliegue; Lorenz
debe confirmarlos o pegar el script para revisarlo:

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
