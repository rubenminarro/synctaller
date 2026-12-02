# Despliegue

**Estado: PUBLICADO, SIN TALLERES.** Desde el 2026-12-01 el sistema está en `https://synctaller.com` (historial 2.114).
La arquitectura está decidida (V9a, historial 2.109) y la infraestructura contratada (V9b, historial 2.111) y montada: el
inventario está en [`infraestructura/produccion.md`](../infraestructura/produccion.md). No hay ningún taller en uso: T6
es la primera alta en producción, no la migración de una instalación existente.

## Arquitectura (V9a)

| Tema | Decisión |
|---|---|
| Servidor | Un VPS Linux con acceso root: Nginx, PHP-FPM 8.5, MySQL 9.7 (zona horaria `-03:00`), Supervisor para `queue:work` y cron para `schedule:run`. Un hosting compartido no cumple los requisitos de abajo. Versiones fijadas en V9b (historial 2.111) |
| Dominios | Un subdominio por taller, `{taller}.<dominio>`, guardado en `tenants.domain`. DNS comodín `*.<dominio>` y certificado comodín de Let's Encrypt, que exige el desafío DNS-01: el DNS debe tener API. `TENANT_BASE_DOMAIN=<dominio>` en el `.env`: `tenants:create` solo acepta un subdominio de un nivel de ese dominio y rechaza los reservados (`multitenancy.reserved_subdomains`; deuda #28, historial 2.110) |
| SPA y API | En el mismo host. Nginx sirve la build de la SPA en `/` (con vuelta a `index.html` para las rutas del cliente) pasa `/api` a Laravel por PHP-FPM y sirve `/storage` desde `backend/public/storage` (el enlace de `storage:link`). Una sola build para todos los talleres, compilada con `VITE_API_URL=/api` |
| CORS | No interviene en producción: la SPA y la API comparten origen. `FRONTEND_URL` y `SANCTUM_STATEFUL_DOMAINS` quedan solo para desarrollo (la autenticación es por token Bearer) |
| Proxies de confianza | No hay: Nginx y PHP-FPM están en el mismo servidor y Laravel lee el `Host` directo. Si se agrega un CDN o un balanceador, configurar los proxies de confianza en ese momento |
| `APP_URL` | `https://<dominio>`: las URL públicas de archivos usan el host del taller con el esquema y el puerto de `APP_URL` (`TenantStorage`, historial 2.98) |
| Archivos públicos | Desde P8 solo el branding (logo y favicon) está en `public`. Se acepta que el de un taller se pueda pedir desde otro subdominio: no es un dato sensible y evita mantener en Nginx una tabla de host a id |
| Respaldos | Diario, de cada base de taller y de la central, con las carpetas de storage; se conservan 30 días, fuera del servidor, en Cloudflare R2 (V9b, historial 2.111) |

## Requisitos conocidos

| Requisito | Origen |
|---|---|
| Un `queue:work` permanente y `schedule:run` cada minuto | [`setup.md`](setup.md) |
| Zona horaria de MySQL fijada en `-03:00`, también al restaurar un respaldo | Handoff 2.79 |
| `DB_DATABASE` vacío en producción, cuando exista la multitenancy | TD10 |
| Base central creada y migrada (`DB_CENTRAL_DATABASE`, con `php artisan migrate --database=central --path=database/migrations/central`) antes de publicar el código | Historial 2.90 |
| Orden de cada despliegue: migrar la central, después las bases de taller con `php artisan tenants:migrate` y recién entonces publicar el código. Las migraciones son compatibles hacia atrás (primero agregar, quitar en un despliegue posterior), porque los talleres siguen atendiendo mientras se migran | Especificación §3.8, historial 2.101 |
| Usuario de MySQL de la aplicación con permiso `CREATE` (y `DROP` para `tenants:discard`) sobre las bases de taller: `tenants:create` crea la base por la conexión central. Si el hosting no lo da, el alta necesita un cambio (la base creada a mano y vacía ya se acepta). En producción, los permisos alcanzan solo a las bases `synctaller_*`, más `FLUSH_TABLES` para `mysqldump` ([infraestructura](../infraestructura/produccion.md), "Base de datos"); `tenants:create` y `tenants:restore` rechazan otro nombre | Historial 2.103, 2.114 y 2.115 |
| `max_connections` de MySQL con margen para la conexión persistente a la central: ocupa una conexión por proceso de PHP (cada worker de PHP-FPM en el VPS, más los de `queue:work`; el spike lo midió con `php-cgi` en Laragon). Calcular `max_connections` con el `pm.max_children` de PHP-FPM | [Informe del spike](../spike-t0/informe.md), secciones 8 y 9 |
| `.env` sin datos de un taller: serían el valor por defecto de todos | Revisión del spike, historial 2.80 |
| `APP_DEBUG=false` y `MAIL_MAILER` real | Práctica de Laravel |
| Remitente autorizado en el servidor de correo | Handoff 2.78 |
| `INSURER_DEDUCTIBLE_NET_MODE` encendido (por defecto desde V16) salvo decisión contraria | `reglas-de-negocio.md` 6.31 |
| Sin `config:cache` en desarrollo | `backend/CLAUDE.md` |
| El enlace `public/storage` expone los archivos públicos de todos los talleres en cualquier host: aceptado, porque solo queda el branding (arriba). Ningún tipo nuevo de archivo va a `public` salvo branding (P8) | Historial 2.98, 2.106 y 2.109 |
| Frontend compilado con `VITE_API_URL=/api` y servido en el mismo host que la API | Historial 2.109 (deuda #22) |
| Antes de publicar T3, paso 4: vaciar la cola vieja con el código anterior (`queue:work --stop-when-empty`) y migrar la central, que suma la cola y la cache. Un job viejo, sin taller, el paquete lo borraría | Historial 2.96 |

## Publicación

Decidida el 2026-12-01 (historial 2.113): el usuario `deploy` corre [`deploy/deploy.sh`](../../deploy/deploy.sh) en el
servidor, sin despliegue desde la CI. Cada despliegue arma una release nueva desde `main`, migra la central y las bases
de taller con ese código mientras la anterior sigue atendiendo, y recién entonces la publica (`current`). La instalación
de los archivos del servidor está en la [infraestructura](../infraestructura/produccion.md), fase 6.

## Runbook (procedimientos operativos)

| Situación | Qué hacer | Origen |
|---|---|---|
| Un taller no recibió hoy sus recordatorios | El scheduler los despacha en cuanto el taller está activo, sin mantenimiento y con su base disponible, después de su hora (`reminders_at`). Si sigue sin recibirlos, buscar en el log `La base del taller no responde.` o `No se pudieron despachar los recordatorios del taller.` con su `tenant_id`. Para forzarlos: `php artisan notifications:send-reminders --tenant={id}`, con `queue:work` corriendo. Correrlo de nuevo no repite avisos | Historial 2.97 |
| `tenants:migrate` terminó con código 1 | Cada taller que falló quedó en mantenimiento (`503 TENANT_MAINTENANCE`); los demás se migraron. El error está en `tenant_migration_runs` de la central (la última fila del taller, `status = failed`) y en el log (`Falló la migración del taller.` con su `tenant_id`). Corregida la causa, `php artisan tenants:migrate --failed` repite solo esos talleres y les quita el mantenimiento. Si un taller figura "ya se está migrando en otra corrida", esperar a que termine (el lock vence en una hora si el proceso se cortó). Un mantenimiento puesto a mano no lo quita el comando | Historial 2.101 |
| `tenants:create` terminó con código 1 | El taller quedó en `provisioning` (responde `404 TENANT_NOT_FOUND`) con el error en `tenants.provisioning_error` de la central y en el log (`Falló el alta del taller.` con su `tenant_id`). Corregida la causa, repetir el mismo `tenants:create` con el mismo dominio y la misma base: retoma desde donde quedó y el administrador ya creado conserva su contraseña (la mostrada en la primera corrida). Para abandonarlo, `php artisan tenants:discard {id}` borra la base y la fila. Si el comando informa que el alta "ya se está dando" en otra corrida, esperar (el lock vence en una hora) | Historial 2.103 |
| Alta de un taller comercial | `php artisan tenants:create "<Nombre>" <subdominio>.synctaller.com synctaller_<subdominio> --admin-email=… --admin-username=… --admin-first-name=… --admin-last-name=… --company-name=… --company-legal-name=… --company-tax-id=…`. Crea la base, la migra y siembra roles, el catálogo inicial (369 ítems), el administrador y su configuración. Anotar la contraseña del administrador: se muestra una sola vez. Sin datos de ejemplo | Historial 2.103 y 2.116 |
| Alta de un taller de demostración | El mismo comando con `--demo`, y un subdominio no reservado (`demo` lo está; por ejemplo `prueba`). Además del catálogo, siembra la demo completa (tarda un par de minutos) y muestra una vez la contraseña de los usuarios de ejemplo (`admin@mail.com.py`, `recepcion1@mail.com.py`…). Sus avisos no salen por correo. Un taller demo no pasa nunca a comercial | Historial 2.116 |
| Llevar a los talleres lo nuevo del catálogo | Después de un despliegue que agregó ítems a `database/data/catalog`: `php artisan tenants:seed --catalog` (o `--tenant={id}`). Solo agrega lo que falta: no toca lo que cada taller cambió ni vuelve a crear lo que borró. Si terminó con código 1, el log dice qué taller falló (`Falló la siembra del taller.`); repetirlo es seguro | Historial 2.116 |
| Un usuario quedó bloqueado por intentos fallidos del login | El bloqueo dura un minuto (`LOGIN_DECAY_SECONDS`) y se levanta solo: lo más simple es esperar. El log dice cuándo se bloqueó (`Login bloqueado por intentos.`, con `tenant_id`, `email`, `ip` y `limit`). Para levantarlo antes, en la base central: ``DELETE FROM cache WHERE `key` LIKE '%login:{tenant_id}:user:{email}|%'`` (el contador y su `:timer`; con `limit = ip`, `...:ip:{ip}%`). Si el 429 viene de Nginx (mensaje «…en un minuto.», sin pasar por Laravel), es el límite de 10 pedidos por minuto por IP sobre `/api/login`: también se levanta solo | Historial 2.117 |
| Suspender, reactivar o dar de baja un taller | `php artisan tenants:suspend {id}` bloquea todo el taller (`403 TENANT_SUSPENDED`, también el login) sin tocar datos ni sesiones; `php artisan tenants:reactivate {id}` lo vuelve a abrir con las mismas sesiones, y los avisos que quedaron `failed` con `Taller suspendido.` se reenvían desde la app. `php artisan tenants:cancel {id}` (pide confirmación; `--force` sin preguntar) da de baja un taller activo o suspendido: es final, responde `404 TENANT_NOT_FOUND`, guarda la fecha en `tenants.cancelled_at` y conserva la base 5 años desde ahí (ver el borrado a los 5 años y la exportación asistida, abajo). Un comando que responde "solo se … y este está …" no cambió nada | Historial 2.94 y 2.104 |
| Pasar a privado las firmas y fotos anteriores a P8 | `php artisan tenants:privatize-files --tenant={id}` mueve cada firma y foto registrada en la base del taller de `storage/app/public/tenants/{id}` a `storage/app/tenants/{id}/private`, con la misma ruta; el branding queda en público. Se puede repetir: saltea lo que ya está en privado. Informa sin fallar los archivos que no están en ningún disco y, si uno ya estaba en privado, deja su copia pública (borrarla a mano cuando se haya comprobado). Termina con código 1 si un archivo no se pudo mover (conserva su copia pública; el motivo está en el log, `No se pudo pasar el archivo al disco privado.`): corregida la causa, repetir | Historial 2.106 |
| Desplegar | Como `deploy`: `/var/www/synctaller/current/deploy/deploy.sh`. Código 0: publicado. Código 1: falló antes de publicar y no cambió nada (el motivo está en la salida). Código 2: publicado, pero `tenants:migrate` falló en algún taller, que quedó en mantenimiento: seguir la fila "`tenants:migrate` terminó con código 1". Un despliegue a la vez (lo impide un lock) | Historial 2.113 |
| Volver a la versión anterior | `/var/www/synctaller/current/deploy/deploy.sh rollback` publica la release anterior a la actual, sin tocar las bases: las migraciones son compatibles hacia atrás. Se conservan las últimas 5 releases | Historial 2.113 |
| Backup | Por taller, `mysqldump --single-transaction --routines` de cada base de `tenants.database` (activos, suspendidos y dados de baja sin `database_deleted_at`) y sus carpetas `storage/app/public/tenants/{id}` y `storage/app/tenants/{id}/private`; además, la base central. Diario y conservado 30 días fuera del servidor (V9a, historial 2.109), en Cloudflare R2 (V9b, 2.111). Lo hace `php artisan tenants:backup` a las 03:00 (scheduler): sube `{fecha}-{hora}/central.sql.gz` y, por taller, `tenant-{id}/database.sql.gz`, `public.tar.gz` y `private.tar.gz`. Si terminó con código 1, el log dice qué taller falló (`Falló el respaldo del taller.` con su `tenant_id`); los demás se respaldaron. Para repetir uno: `php artisan tenants:backup --tenant={id}`. Probar la restauración periódicamente con un taller de prueba | Especificación §3.9, historial 2.105 y 2.113 |
| Restaurar un taller | 1. Crear una base vacía con otro nombre (`[a-z0-9_]` y con el prefijo `synctaller_`, como `synctaller_taller1_r`; `utf8mb4_unicode_ci`) e importar el dump, con la zona horaria de MySQL en `-03:00`. 2. `php artisan tenants:restore {id} {base_nueva}`: verifica la base (también que tenga el RUC del taller, si la actual responde), muestra lo que cambia, le aplica las migraciones que falten y cambia `tenants.database`. Con el taller activo, lo guardado en la base actual después del backup se pierde: para evitar escrituras, suspenderlo antes y reactivarlo después. 3. Si se restauran los archivos, copiar las carpetas del taller del backup a las de su id. 4. Comprobar el login por el host del taller. 5. Borrar la base anterior cuando ya no haga falta: el comando no la toca. Si terminó con código 1, no cambió nada; el motivo está en la salida y, si falló al preparar la base, en el log (`Falló la restauración del taller.` con su `tenant_id`) | Historial 2.105 |
| Exportación asistida | A pedido de un taller suspendido, o dado de baja durante los 5 años desde `cancelled_at` (no si ya tiene `database_deleted_at`). Un CSV por tabla de su base y el dump SQL, más sus dos carpetas de storage, en un archivo comprimido que se entrega por un canal seguro. Sin `personal_access_tokens`, `password_reset_tokens`, `sessions`, `migrations` ni la columna `password` de `users` | Historial 2.94 y 2.105 |
| Borrado a los 5 años | En la central, los talleres con `status = 'cancelled'`, `cancelled_at` de hace más de 5 años y `database_deleted_at` vacío. Por cada uno, comprobar que no hay una exportación pendiente ni un motivo legal para conservarla (V14), borrar su base (`DROP DATABASE`) y sus dos carpetas de storage, y completar `tenants.database_deleted_at`. La fila no se borra: queda `cancelled`, con su dominio y su base reservados, y `tenants:restore` la rechaza. Las copias en los backups siguen su propia retención | Historial 2.94 y 2.105 |
| Corregir una baja hecha por error | Ningún comando revierte una baja. En la central: `UPDATE tenants SET status = 'active', cancelled_at = NULL WHERE id = {id} AND status = 'cancelled' AND database_deleted_at IS NULL`. Después, `php artisan tenants:migrate --tenant={id}`, porque mientras estuvo dado de baja no se migró. Los avisos que quedaron `failed` con `Taller dado de baja.` se reenvían desde la app | Historial 2.104 y 2.105 |
| Un aviso a cliente lleva más de 6 horas `pending` | La base de su taller no respondió durante todo el plazo de reintentos y el job quedó en `failed_jobs` de la central. Con la base otra vez disponible: `php artisan queue:failed` para ubicarlo y `php artisan queue:retry {uuid}` (o `all`). Mientras siga `pending`, el taller no lo puede reenviar (`CLIENT_NOTIFICATION_PENDING`) | Historial 2.96 |

## Requisitos antes del primer taller comercial

* Tarea P8: fotos y firmas en almacenamiento privado (deuda #15). Hecha el 2026-11-27 (2.106). Como no hay ningún taller
  en uso, T6 no tiene archivos que pasar; `tenants:privatize-files` queda para una instalación anterior a P8.
* Validar el subdominio en `tenants:create` (deuda #28). Hecho el 2026-11-30 (2.110): en producción, `TENANT_BASE_DOMAIN`
  es `synctaller.com` (V9b); sin él, `tenants:create` rechaza el alta.
* Decidir sobre el antivirus de archivos subidos (deuda #16). Decidido el 2026-12-02 (Fase C): las imágenes se
  re-codifican desde C1 (2.118); falta ClamAV para los PDF (C2).
* Límite de intentos en el login (historial 2.80). Hecho el 2026-12-02 (2.117): Laravel por taller y `limit_req` de Nginx
  sobre `/api/login`.
* Revisar la licencia de ApexCharts (historial 2.77).
* T1 a T6 de la [línea SaaS](../roadmap/README.md).

## Sin definir

Monitoreo. Proveedor, DNS y respaldos quedaron definidos en V9b ([infraestructura](../infraestructura/produccion.md)) y la
publicación el 2026-12-01 (arriba, "Publicación"). La CI solo valida (tests, lint y build): no despliega.
