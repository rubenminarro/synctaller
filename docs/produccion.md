# Producción

Todo lo de producción: la arquitectura, los requisitos, cómo se publica, los procedimientos de operación (runbook) y
el inventario del servidor. El plan de producción (Fases A a D, completas) está en el [roadmap](roadmap.md#producción-fases-a-a-d).

**Estado: PUBLICADO, CON EL TALLER PILOTO EN FUNCIONAMIENTO.** Desde el 2026-12-01 el sistema está en `https://synctaller.com`
(historial 2.114). La arquitectura está decidida (V9a, historial 2.109) y la infraestructura contratada (V9b, historial
2.111) y montada (abajo, "Infraestructura"). Desde el 2026-12-02 existe el taller de demostración `prueba` (Fase D,
historial 2.123). El primer taller comercial es el piloto `autopora` (Fase D, historial 2.126), dado de alta el
2026-12-04; no hubo migración de una instalación existente.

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
| Un `queue:work` permanente y `schedule:run` cada minuto | [Desarrollo](desarrollo.md#procesos-para-los-avisos) |
| Zona horaria de MySQL fijada en `-03:00`, también al restaurar un respaldo | Handoff 2.79 |
| `DB_DATABASE` vacío en producción, cuando exista la multitenancy | TD10 |
| Base central creada y migrada (`DB_CENTRAL_DATABASE`, con `php artisan migrate --database=central --path=database/migrations/central`) antes de publicar el código | Historial 2.90 |
| Orden de cada despliegue: migrar la central, después las bases de taller con `php artisan tenants:migrate` y recién entonces publicar el código. Las migraciones son compatibles hacia atrás (primero agregar, quitar en un despliegue posterior), porque los talleres siguen atendiendo mientras se migran | Especificación §3.8, historial 2.101 |
| Usuario de MySQL de la aplicación con permiso `CREATE` (y `DROP` para `tenants:discard`) sobre las bases de taller: `tenants:create` crea la base por la conexión central. Si el hosting no lo da, el alta necesita un cambio (la base creada a mano y vacía ya se acepta). En producción, los permisos alcanzan solo a las bases `synctaller_*`, más `FLUSH_TABLES` para `mysqldump` ([base de datos](#base-de-datos)); `tenants:create` y `tenants:restore` rechazan otro nombre | Historial 2.103, 2.114 y 2.115 |
| `max_connections` de MySQL con margen para la conexión persistente a la central: ocupa una conexión por proceso de PHP (cada worker de PHP-FPM en el VPS, más los de `queue:work`; el spike lo midió con `php-cgi` en Laragon). Calcular `max_connections` con el `pm.max_children` de PHP-FPM | Spike T0, historial 2.80 y 2.90 |
| `.env` sin datos de un taller: serían el valor por defecto de todos | Revisión del spike, historial 2.80 |
| `APP_DEBUG=false` y `MAIL_MAILER` real | Práctica de Laravel |
| Remitente autorizado en el servidor de correo | Handoff 2.78 |
| `INSURER_DEDUCTIBLE_NET_MODE` encendido (por defecto desde V16) salvo decisión contraria | `reglas-de-negocio.md` 6.31 |
| Sin `config:cache` en desarrollo | `backend/CLAUDE.md` |
| El enlace `public/storage` expone los archivos públicos de todos los talleres en cualquier host: aceptado, porque solo queda el branding (arriba). Ningún tipo nuevo de archivo va a `public` salvo branding (P8) | Historial 2.98, 2.106 y 2.109 |
| Frontend compilado con `VITE_API_URL=/api` y servido en el mismo host que la API | Historial 2.109 (deuda #22) |
| Antes de publicar T3, paso 4: vaciar la cola vieja con el código anterior (`queue:work --stop-when-empty`) y migrar la central, que suma la cola y la cache. Un job viejo, sin taller, el paquete lo borraría | Historial 2.96 |

## Publicación

Decidida el 2026-12-01 (historial 2.113): el usuario `deploy` corre [`deploy/deploy.sh`](../deploy/deploy.sh) en el
servidor, sin despliegue desde la CI. Cada despliegue arma una release nueva desde `main`, migra la central y las bases
de taller con ese código mientras la anterior sigue atendiendo, y recién entonces la publica (`current`). La instalación
de los archivos del servidor está en el [montaje](#montaje), paso 6. La CI solo valida (tests, lint y build): no despliega.

## Runbook (procedimientos operativos)

| Situación | Qué hacer | Origen |
|---|---|---|
| Un taller no recibió hoy sus recordatorios | El scheduler los despacha en cuanto el taller está activo, sin mantenimiento y con su base disponible, después de su hora (`reminders_at`). Si sigue sin recibirlos, buscar en el log `La base del taller no responde.` o `No se pudieron despachar los recordatorios del taller.` con su `tenant_id`. Para forzarlos: `php artisan notifications:send-reminders --tenant={id}`, con `queue:work` corriendo. Correrlo de nuevo no repite avisos | Historial 2.97 |
| `tenants:migrate` terminó con código 1 | Cada taller que falló quedó en mantenimiento (`503 TENANT_MAINTENANCE`); los demás se migraron. El error está en `tenant_migration_runs` de la central (la última fila del taller, `status = failed`) y en el log (`Falló la migración del taller.` con su `tenant_id`). Corregida la causa, `php artisan tenants:migrate --failed` repite solo esos talleres y les quita el mantenimiento. Si un taller figura "ya se está migrando en otra corrida", esperar a que termine (el lock vence en una hora si el proceso se cortó). Un mantenimiento puesto a mano no lo quita el comando | Historial 2.101 |
| `tenants:create` terminó con código 1 | El taller quedó en `provisioning` (responde `404 TENANT_NOT_FOUND`) con el error en `tenants.provisioning_error` de la central y en el log (`Falló el alta del taller.` con su `tenant_id`). Corregida la causa, repetir el mismo `tenants:create` con el mismo dominio y la misma base: retoma desde donde quedó y el administrador ya creado conserva su contraseña (la mostrada en la primera corrida). Para abandonarlo, `php artisan tenants:discard {id}` borra la base y la fila. Si el comando informa que el alta "ya se está dando" en otra corrida, esperar (el lock vence en una hora) | Historial 2.103 |
| Alta de un taller comercial | `php artisan tenants:create "<Nombre>" <subdominio>.synctaller.com synctaller_<subdominio> --admin-email=… --admin-username=… --admin-first-name=… --admin-last-name=… --company-name=… --company-legal-name=… --company-tax-id=…`. Crea la base, la migra y siembra roles, el catálogo inicial (398 ítems desde el historial 2.132), el administrador y su configuración. Anotar la contraseña del administrador: se muestra una sola vez, tal como se guardó (antes del arreglo del historial 2.155, a veces se mostraba alterada). Sin datos de ejemplo | Historial 2.103 y 2.116 |
| Alta de un taller de demostración | El mismo comando con `--demo`, y un subdominio no reservado (`demo` lo está; por ejemplo `prueba`). Además del catálogo, siembra la demo completa (tarda un par de minutos) y muestra una vez la contraseña de los usuarios de ejemplo (`admin@mail.com.py`, `recepcion1@mail.com.py`…). Sus avisos no salen por correo. Un taller demo no pasa nunca a comercial | Historial 2.116 |
| Llevar a los talleres lo nuevo del catálogo | Después de un despliegue que agregó ítems a `database/data/catalog`, y desde la release nueva (ver la fila "Desplegar"): `php artisan tenants:seed --catalog` (o `--tenant={id}`). Si informa 0 ítems nuevos cuando se esperaban, comprobar con `readlink /proc/$$/cwd` en qué release está la terminal. Solo agrega lo que falta: no toca lo que cada taller cambió ni vuelve a crear lo que borró. Si terminó con código 1, el log dice qué taller falló (`Falló la siembra del taller.`); repetirlo es seguro | Historial 2.116 y 2.133 |
| Un usuario quedó bloqueado por intentos fallidos del login | El bloqueo dura un minuto (`LOGIN_DECAY_SECONDS`) y se levanta solo: lo más simple es esperar. El log dice cuándo se bloqueó (`Login bloqueado por intentos.`, con `tenant_id`, `email`, `ip` y `limit`). Para levantarlo antes, en la base central: ``DELETE FROM cache WHERE `key` LIKE '%login:{tenant_id}:user:{email}|%'`` (el contador y su `:timer`; con `limit = ip`, `...:ip:{ip}%`). Si el 429 viene de Nginx (mensaje «…en un minuto.», sin pasar por Laravel), es el límite de 10 pedidos por minuto por IP sobre `/api/login`: también se levanta solo | Historial 2.117 |
| Suspender, reactivar o dar de baja un taller | `php artisan tenants:suspend {id}` bloquea todo el taller (`403 TENANT_SUSPENDED`, también el login) sin tocar datos ni sesiones; `php artisan tenants:reactivate {id}` lo vuelve a abrir con las mismas sesiones, y los avisos que quedaron `failed` con `Taller suspendido.` se reenvían desde la app. `php artisan tenants:cancel {id}` (pide confirmación; `--force` sin preguntar) da de baja un taller activo o suspendido: es final, responde `404 TENANT_NOT_FOUND`, guarda la fecha en `tenants.cancelled_at` y conserva la base 5 años desde ahí (ver el borrado a los 5 años y la exportación asistida, abajo). Un comando que responde "solo se … y este está …" no cambió nada | Historial 2.94 y 2.104 |
| Pasar a privado las firmas y fotos anteriores a P8 | `php artisan tenants:privatize-files --tenant={id}` mueve cada firma y foto registrada en la base del taller de `storage/app/public/tenants/{id}` a `storage/app/tenants/{id}/private`, con la misma ruta; el branding queda en público. Se puede repetir: saltea lo que ya está en privado. Informa sin fallar los archivos que no están en ningún disco y, si uno ya estaba en privado, deja su copia pública (borrarla a mano cuando se haya comprobado). Termina con código 1 si un archivo no se pudo mover (conserva su copia pública; el motivo está en el log, `No se pudo pasar el archivo al disco privado.`): corregida la causa, repetir | Historial 2.106 |
| Revisar que ninguna porción de un reparto esté facturada dos veces | `php artisan claims:check-allocations` (o `--tenant={id}`) revisa en cada taller con base las invariantes del reparto (I-1 a I-5) y muestra los hallazgos con su siniestro, OT y versión. Solo lee: no corrige nada. Código 0 sin hallazgos; código 1 con alguno, con un taller que no existe o con una base que no se pudo revisar. Correrlo una vez sobre el piloto, que estuvo sin la corrección de INT-01 del 2026-12-07 al 2026-12-11; qué hacer con un hallazgo lo decide el usuario (D-01b) | Historial 2.186 |
| Revisar la integridad de un taller | Sobre una copia, para no cargar la base en uso (VAL-05, reglas 6.57). 1. Crear `synctaller_{taller}_val` (`utf8mb4_unicode_ci`) e importar el dump de la noche (`tenant-{id}/database.sql.gz` de R2), como en el paso 1 de "Restaurar un taller", sin el paso 2: el taller sigue en su base. El dump tiene que ser posterior al último despliegue con migraciones. 2. `php artisan integrity:check --tenant={id} --database=synctaller_{taller}_val`: revisa saldos, reparto, efectivo sin sesión de caja y copia del emisor, en solo lectura. Código 0 sin hallazgos; código 1 con alguno o si no pudo revisar. La salida no trae nombres de personas (ids, números, fechas e importes) y se puede compartir. 3. Borrar la base: ``DROP DATABASE `synctaller_{taller}_val` ``. Qué hacer con un hallazgo lo decide el usuario: no se corrige en la base sin decisión | Historial 2.210 |
| Desplegar | Como `deploy`: `/var/www/synctaller/current/deploy/deploy.sh`. Código 0: publicado. Código 1: falló antes de publicar y no cambió nada (el motivo está en la salida). Código 2: publicado, pero `tenants:migrate` falló en algún taller, que quedó en mantenimiento: seguir la fila "`tenants:migrate` terminó con código 1". Un despliegue a la vez (lo impide un lock). **Después de publicar, volver a entrar con `cd /var/www/synctaller/current/backend` antes de cualquier `php artisan`**: una terminal que ya estaba en `current` sigue en la release anterior aunque el prompt diga `current` (`pwd -P` tampoco lo muestra; `readlink /proc/$$/cwd`, sí) | Historial 2.113 y 2.133 |
| Volver a la versión anterior | `/var/www/synctaller/current/deploy/deploy.sh rollback` publica la release anterior a la actual, sin tocar las bases: las migraciones son compatibles hacia atrás. Se conservan las últimas 5 releases | Historial 2.113 |
| Backup | Por taller, `mysqldump --single-transaction --routines --set-gtid-purged=OFF` de cada base de `tenants.database` (activos, suspendidos y dados de baja sin `database_deleted_at`) y sus carpetas `storage/app/public/tenants/{id}` y `storage/app/tenants/{id}/private`; además, la base central. Diario y conservado 30 días fuera del servidor (V9a, historial 2.109), en Cloudflare R2 (V9b, 2.111). Lo hace `php artisan tenants:backup` a las 03:00 (scheduler): sube `{fecha}-{hora}/central.sql.gz` y, por taller, `tenant-{id}/database.sql.gz`, `public.tar.gz` y `private.tar.gz` (una carpeta vacía no se sube). Si terminó con código 1, el log dice qué taller falló (`Falló el respaldo del taller.` con su `tenant_id`); los demás se respaldaron. Para repetir uno: `php artisan tenants:backup --tenant={id}`. Probar la restauración periódicamente con un taller de prueba | Especificación §3.9, historial 2.105, 2.113 y 2.124 |
| Restaurar un taller | 1. Crear una base vacía con otro nombre (`[a-z0-9_]` y con el prefijo `synctaller_`, como `synctaller_taller1_r`; `utf8mb4_unicode_ci`) e importar el dump, con la zona horaria de MySQL en `-03:00`. Un dump hecho antes del despliegue de la 2.124 trae las líneas de GTID (`SET @@SESSION.SQL_LOG_BIN`, `SET @@GLOBAL.GTID_PURGED`), que el usuario de la aplicación no puede ejecutar (`ERROR 1227`): importarlo sin ellas, `gunzip -c database.sql.gz \| sed -e '/^SET @@SESSION.SQL_LOG_BIN/d' -e '/^SET @@GLOBAL.GTID_PURGED/,/;$/d' \| mysql …`. 2. `php artisan tenants:restore {id} {base_nueva}`: verifica la base (también que tenga el RUC del taller, si la actual responde), muestra lo que cambia, le aplica las migraciones que falten y cambia `tenants.database`. Con el taller activo, lo guardado en la base actual después del backup se pierde: para evitar escrituras, suspenderlo antes y reactivarlo después. 3. Si se restauran los archivos, copiar las carpetas del taller del backup a las de su id. 4. Comprobar el login por el host del taller. 5. Borrar la base anterior cuando ya no haga falta: el comando no la toca. Si terminó con código 1, no cambió nada; el motivo está en la salida y, si falló al preparar la base, en el log (`Falló la restauración del taller.` con su `tenant_id`) | Historial 2.105 y 2.124 |
| Exportación asistida | A pedido de un taller suspendido, o dado de baja durante los 5 años desde `cancelled_at` (no si ya tiene `database_deleted_at`). Un CSV por tabla de su base y el dump SQL, más sus dos carpetas de storage, en un archivo comprimido que se entrega por un canal seguro. Sin `personal_access_tokens`, `password_reset_tokens`, `sessions`, `migrations` ni la columna `password` de `users` | Historial 2.94 y 2.105 |
| Borrado a los 5 años | En la central, los talleres con `status = 'cancelled'`, `cancelled_at` de hace más de 5 años y `database_deleted_at` vacío. Por cada uno, comprobar que no hay una exportación pendiente ni un litigio o reclamo pendiente que obligue a conservarla (V14), borrar su base (`DROP DATABASE`) y sus dos carpetas de storage, y completar `tenants.database_deleted_at`. La fila no se borra: queda `cancelled`, con su dominio y su base reservados, y `tenants:restore` la rechaza. Las copias en los backups se borran solas a los 30 días (retención de R2): hasta entonces no se restauran | Historial 2.94, 2.105 y 2.142 |
| Pedido de un titular de datos (acceso, rectificación o supresión) | Un taller activo lo resuelve desde la app. Uno suspendido o dado de baja (sin `database_deleted_at`) no puede entrar: lo pide el taller por escrito, como responsable de los datos, y la plataforma lo ejecuta como encargada. Si el pedido llega directo del cliente, se reenvía al taller el mismo día. **Plazo: 30 días corridos** desde que se recibió; anotar esa fecha. Antes de tocar nada, `php artisan tenants:backup --tenant={id}`. **Acceso:** los datos de ese cliente (`clients`, sus vehículos, recepciones, presupuestos, OT, facturas, pagos, entregas, siniestros y avisos), con sus fotos y firmas, como en la exportación asistida pero solo de él, por un canal seguro. **Rectificación:** `UPDATE` en la base del taller con lo que indique; las facturas emitidas no se tocan, porque guardan su propia copia de los datos (`customer_*`). **Supresión:** se conserva lo vinculado a obligaciones fiscales o contractuales o a un reclamo: nombre y documento del cliente, facturas con su copia `customer_*`, recibos, entregas con su firma y fotos de daños o siniestros. Del resto: en `clients`, `address` y `notes` en `NULL`, `email` (obligatorio y único) en `suprimido-{id}@invalid`, `phone` (obligatorio) en `suprimido` y `notifications_enabled` en falso; `client_notifications.recipient` en `NULL`; y se borran las fotos que el taller indique, de la tabla y del storage privado. La respuesta al taller dice qué se conservó y con qué motivo legal. Los cambios por SQL no quedan en `audit_logs`: dejar constancia escrita del pedido, la fecha de recepción, lo hecho y la fecha de respuesta. Las copias anteriores en los backups se borran solas a los 30 días | Historial 2.142 |
| Brecha de seguridad con datos personales | Acceso no autorizado, filtración o pérdida de datos de uno o más talleres. 1. **Contener:** según el caso, rotar credenciales (`.env`, MySQL, R2, correo), revocar tokens (`personal_access_tokens` de la base afectada), cerrar el acceso SSH comprometido o suspender el taller con `tenants:suspend`. 2. **Medir el alcance:** talleres, tablas y archivos afectados, desde cuándo y cómo, con los logs de Laravel y de Nginx, `audit_logs` y el journal. 3. **Registrar** fecha y hora de detección, hechos, alcance y medidas, en un registro escrito fuera del servidor. 4. **Avisar sin demora a cada taller afectado**, con lo necesario para que notifique como responsable: desde noviembre de 2027 (Ley 7593/2025), la notificación de una brecha vence a las **72 horas**. 5. Corregir la causa y, si hizo falta, restaurar desde un backup (fila "Restaurar un taller") | Historial 2.142 |
| Corregir una baja hecha por error | Ningún comando revierte una baja. En la central: `UPDATE tenants SET status = 'active', cancelled_at = NULL WHERE id = {id} AND status = 'cancelled' AND database_deleted_at IS NULL`. Después, `php artisan tenants:migrate --tenant={id}`, porque mientras estuvo dado de baja no se migró. Los avisos que quedaron `failed` con `Taller dado de baja.` se reenvían desde la app | Historial 2.104 y 2.105 |
| Un aviso a cliente lleva más de 6 horas `pending` | La base de su taller no respondió durante todo el plazo de reintentos y el job quedó en `failed_jobs` de la central. Con la base otra vez disponible: `php artisan queue:failed` para ubicarlo y `php artisan queue:retry {uuid}` (o `all`). Mientras siga `pending`, el taller no lo puede reenviar (`CLIENT_NOTIFICATION_PENDING`) | Historial 2.96 |
| «No se encontró el taller» desde el navegador, con el taller activo | Revisar que la dirección no tenga `www.` delante (`www.<subdominio>.synctaller.com`): el navegador suele completarla así y en la barra no se nota. El DNS comodín y Nginx aceptan ese host, pero el certificado comodín cubre un solo nivel (el navegador avisa «no seguro») y ningún taller tiene ese dominio, así que la API responde `404 TENANT_NOT_FOUND`. Desde C3 ese 404 no queda en el log de Laravel: se ve en el de Nginx (`sudo grep "api/login" /var/log/nginx/access.log \| tail`), con el referer `https://www.<subdominio>…`. Entrar escribiendo la dirección completa sin `www` y borrar la sugerencia del navegador | Primer login del taller piloto (2026-12-04) |
| Alerta `SQLSTATE[HY000] [2002] Connection refused` en `127.0.0.1:3306` | MySQL no aceptaba conexiones. Casi siempre la manda el worker de la cola (`Origen: consola: … queue:work`), que consulta la central cada 3 segundos. Mirar: `systemctl status mysql --no-pager` (desde cuándo está `active (running)`), `sudo journalctl -u mysql --since "<fecha> <hora>" --no-pager` y `grep -h "ERROR" storage/logs/laravel-*.log \| tail` desde `current/backend`. Si el journal muestra una parada ordenada (`Deactivated successfully`, `Stopped`, `Started`) y los errores del log caen solo en esos segundos, no hay nada que hacer: el worker sigue solo (`sudo supervisorctl status`) y los jobs quedan en la cola. Para saber quién lo reinició: `grep "<fecha>" /var/log/dpkg.log \| grep " upgrade "` y `sudo grep "<fecha>" /var/log/unattended-upgrades/unattended-upgrades.log` (las actualizaciones automáticas corren de madrugada). Lo habitual: una actualización de una biblioteca compartida, como OpenSSL, reinicia en bloque los servicios que la usan (MySQL, Nginx, PHP-FPM, Supervisor, ClamAV), y la aplicación queda unos segundos sin responder. Si el journal dice `failed`, `killed` u `oom-kill`, sí hay que actuar: es una caída, no un reinicio | Historial 2.126 |

## Requisitos antes del primer taller comercial

Son la Fase C (C1 a C5: imágenes, antivirus, monitoreo, gráficos y límite del login) y la Fase D (taller piloto) del
[roadmap](roadmap.md#producción-fases-a-a-d), con su estado. Lo que ya se cumplió (P8, la validación del subdominio
y la Fase C del lado del repositorio) está en el mismo lugar.

## Infraestructura

**Estado al 2026-12-02:** el sistema está publicado en `https://synctaller.com`. Los pasos 1 a 7 del montaje están
hechos (abajo, "Montaje"); la release publicada es `20261202210858-3d5ba06`, con la Fase C completa. Todavía no hay
ningún taller dado de alta. Esta parte es el inventario de lo contratado y de lo montado (V9b, historial 2.111; montaje, 2.114).

> Ningún secreto va en este documento ni en el repositorio: tokens, claves, contraseñas y la Secret Access Key de R2
> viven solo en el `.env` del servidor y en el panel de cada proveedor. Acá van los nombres de las variables, no sus
> valores.

### Componentes y versiones

| Componente | Versión u opción | Estado |
|---|---|---|
| VPS | Hostinger KVM 2: 2 vCPU, 8 GB de RAM, 100 GB NVMe; datacenter Campinas (Brasil) | Activo |
| Sistema operativo | Ubuntu 24.04 LTS | Instalado |
| PHP (FPM y CLI) | 8.5.13, del PPA `ondrej/php`. Laravel 13 admite PHP 8.3 a 8.5 | Activo |
| Servidor web | Nginx 1.30.8 (estable), del repositorio de nginx.org; corre como el usuario `nginx` | Activo |
| Base de datos | MySQL 9.7.4 LTS, del repositorio oficial de MySQL | Activo |
| Composer | 2.11.3 | Instalado |
| Node | 26.14.0 (solo para compilar la SPA) | Instalado |
| Worker de colas | Supervisor con `php artisan queue:work` | Activo |
| Certificado | Let's Encrypt comodín ECDSA (`synctaller.com` y `*.synctaller.com`), desafío DNS-01 | Activo, con renovación automática |
| Dominio y DNS | `synctaller.com` en Cloudflare Registrar, DNS en Cloudflare | Activo |
| Respaldos | Cloudflare R2, bucket `synctaller-backups` | Activo y probado |
| Correo saliente | Resend, dominio `mail.synctaller.com` | Activo y probado |
| Antivirus | ClamAV 1.5.4 (`clamav-daemon` y `clamav-freshclam`) de Ubuntu, para los PDF subidos (C2, historial 2.119) | Activo |
| Monitoreo | Alertas de errores por correo (Resend), chequeos de `/up` y latidos a Better Stack, plan gratuito (C3, historial 2.120) | Activo |

Drivers de Laravel en producción: `DB_CONNECTION=mysql`; `SESSION_DRIVER`, `QUEUE_CONNECTION` y `CACHE_STORE` en
`database` (sin Redis). La cola y la cache van en la base central (historial 2.96).

#### Versiones en el repositorio

| Dónde | Qué fija |
|---|---|
| `.github/workflows/ci.yml` | PHP 8.5 en los jobs del backend; MySQL 9.7 (`mysql:9.7`) en los jobs `backend-tests-mysql` y `backend-mysql` (humo); Node desde `frontend/.nvmrc` |
| `frontend/.nvmrc` y `frontend/package.json` (`engines`) | Node 26 (`>=26`) |
| `backend/composer.json` | `"php": "^8.5"` y `config.platform.php` en `8.5.13`, la del servidor: el entorno de desarrollo ya está en 8.5 (historial 2.116) |

La suite del backend corre sobre SQLite en local y en el job `backend`. El job `backend-tests-mysql` corre sobre MySQL 9.7
la suite `Feature` de `phpunit.xml`, que es todo menos los tests de varios talleres (suite `SQLite`; deuda técnica #29,
historial 2.129), y el job `backend-mysql` migra la base central y da de alta un taller con `tenants:create` sobre
MySQL 9.7, para validar el esquema y el alta en el motor de producción.

### Servidor

| Dato | Valor |
|---|---|
| Proveedor y plan | Hostinger, KVM 2 |
| Hostname | `srv2222680.hstgr.cloud` |
| IP pública | `189.24.35.57` |
| Ubicación | Campinas (Brasil); Hostinger no ofrece São Paulo |
| Vencimiento | 2027-11-30, con renovación automática activa (pendiente decidir si se mantiene) |
| Zona horaria | `America/Asuncion` (-03:00), la misma de la aplicación (`APP_TIMEZONE`, historial 2.79) |
| Huella del host SSH | `ED25519 SHA256:IZLZDLXYPyRicZBrJv3YkJPOnyKiXNNJLMOWe6MWqYQ` |
| Otros paquetes | `rclone` 1.60.1 (de las pruebas de R2), sin configuración guardada |

### Acceso

* Solo SSH con clave ed25519, como el usuario `deploy` (con `sudo`): `ssh deploy@189.24.35.57`.
* Una clave por PC, cada una con frase y en `~/.ssh/id_ed25519` de su PC:

  | Comentario | PC | Huella |
  |---|---|---|
  | `synctaller-vps` | La primera | `SHA256:4VOkm4yycYpZrGKaFK8UTT7WAcMdxSoHnqIUoz103/o` |
  | `synctaller-vps-pc2` | La segunda | `SHA256:Nd54X35L6UXPLRALqg2wILrcy8ykRtoMOQ46573Dxlw` |
* `root` y la autenticación por contraseña están deshabilitados por SSH, en
  `/etc/ssh/sshd_config.d/00-synctaller.conf`.
* Emergencia (sin SSH): la consola web de hPanel.
* Sin phpMyAdmin: la base se consulta con un túnel SSH (`ssh -L 3307:127.0.0.1:3306 deploy@189.24.35.57`).

#### Desde otra PC

Las claves privadas no se copian entre PC ni van al repositorio o a GitHub. En la PC nueva se genera una clave propia
(`ssh-keygen -t ed25519 -C synctaller-vps-pcN`, con frase) y se agrega su clave **pública** a
`~/.ssh/authorized_keys` de `deploy` desde la consola web (Web console) de hPanel; después, se suma a la tabla de arriba.
En la primera conexión, comparar la huella que muestra SSH con la "Huella del host SSH" de arriba antes de aceptarla. Si
una PC se pierde, se borra su línea de `authorized_keys` (se identifica por el comentario).

### Seguridad

| Pieza | Configuración |
|---|---|
| Firewall | UFW: solo 22 (SSH), 80 (HTTP) y 443 (HTTPS) entrantes |
| fail2ban | Jail `sshd` en `/etc/fail2ban/jail.local`: `backend = systemd`, modo `aggressive`, `journalmatch` sobre `ssh.service` (en Ubuntu 24.04 la unidad no es `sshd.service`), 5 intentos en 10 minutos, bloqueo de 1 hora, `ignoreip` local y la IP del VPS |
| Actualizaciones | `unattended-upgrades` activo |

MySQL escucha solo en `127.0.0.1` (paso 4.3), con el protocolo X (`mysqlx`) apagado: el puerto 3306 no se abre.

### Base de datos

| Dato | Valor |
|---|---|
| Versión | MySQL 9.7.4 LTS |
| Red | `bind-address = 127.0.0.1`; `mysqlx = OFF` |
| Zona horaria | `default-time-zone = '-03:00'` (arriba, "Requisitos conocidos") |
| Base central | `synctaller_central` |
| Bases de taller | `synctaller_<subdominio>`, una por taller |
| Usuario de la aplicación | `synctaller`, solo desde `localhost`; la contraseña, solo en `shared/.env` |

Convención: **todas las bases se llaman `synctaller_*`**. El usuario de la aplicación tiene:

* ``GRANT ALL ON `synctaller\_%`.*``: la central y todas las de taller, incluido `CREATE` y `DROP`, que `tenants:create`
  y `tenants:discard` usan por la conexión central (historial 2.103). Una base con otro nombre queda fuera de su alcance:
  por eso `tenants:create` y `tenants:restore` rechazan, antes de tocar nada, una base que no empiece con `synctaller_`
  (`multitenancy.database_prefix`, historial 2.115). `tenants:discard` no lo exige.
* `GRANT FLUSH_TABLES ON *.*`: `mysqldump --single-transaction` lo exige en MySQL 9.7. Sin ese permiso, `tenants:backup`
  falla con el error 1227.

MySQL 9.7 marca como obsoletos los comodines (`%`, `_`) en los nombres de base de un `GRANT`: siguen funcionando, pero
pueden dejar de hacerlo en una versión futura. Revisarlo antes de cada actualización de MySQL.

### DNS

Zona `synctaller.com` en Cloudflare. Todos los registros en **"DNS only"** (sin el proxy de Cloudflare): la aplicación lee
el `Host` del request sin proxies de confianza (historial 2.109).

| Tipo | Nombre | Destino | Uso |
|---|---|---|---|
| A | `@` | `189.24.35.57` | Dominio base |
| A | `*` | `189.24.35.57` | Un subdominio por taller (`{taller}.synctaller.com`) |
| CNAME | `rsend.mail` | `rsend-sae1.forge.rmta.net` | Resend |
| CNAME | `send.mail` | `send.forge.rmta.net` | Resend |
| TXT | `resend._domainkey.mail` | Clave pública DKIM del panel de Resend | DKIM |
| TXT | `_dmarc` | `v=DMARC1; p=none;` | DMARC. Pasar a `p=quarantine` tras unas semanas de envíos correctos |

En el `.env` del servidor, `TENANT_BASE_DOMAIN=synctaller.com`: `tenants:create` solo acepta un subdominio de un nivel de
ese dominio, fuera de los reservados (historial 2.110). `mail` está reservado.

### Certificados

Let's Encrypt comodín para `synctaller.com` y `*.synctaller.com`, con el desafío DNS-01 por `certbot` y el plugin
`dns-cloudflare`. El plugin usa un token de API de Cloudflare con permiso **"Edit zone DNS"** limitado a la zona
`synctaller.com`. El token va en un archivo de credenciales en el servidor, legible solo por `root` (`chmod 600`), nunca en
el repositorio. El token se llama `synctaller-letsencrypt-dns01`. Opcional: restringirlo a la IP del VPS.

Instalado el 2026-12-01 (paso 5): certificado ECDSA para los dos nombres, con renovación automática por el timer de
`certbot` y un hook que recarga Nginx al renovar.

### Respaldos

| Dato | Valor |
|---|---|
| Destino | Cloudflare R2, bucket privado `synctaller-backups` (clase Standard, ubicación ENAM) |
| Retención | Regla de ciclo de vida: borra los objetos a los 30 días (los 30 días de V9a, historial 2.109) |
| Credenciales | Token S3 "Object Read & Write", limitado a ese bucket |
| Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`, región `auto` |
| Prueba | Subida y lectura comprobadas el 2026-11-30. El 2026-12-01, `php artisan tenants:backup` desde el servidor subió `2026-12-01-161637/central.sql.gz` |
| Restauración de prueba | Hecha el 2026-12-03 con el taller #1 (historial 2.125; punto 4 del [paso 8](#paso-8-fase-d-en-el-servidor-hecho)) |

Variables del `.env` del servidor (disco `s3` de `config/filesystems.php`, paquete `league/flysystem-aws-s3-v3`):
`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION=auto`, `AWS_BUCKET=synctaller-backups`,
`AWS_ENDPOINT` (el de arriba) y `AWS_USE_PATH_STYLE_ENDPOINT=false`.

Qué se respalda ([runbook](#runbook-procedimientos-operativos), "Backup"): cada base de taller, la central
y las carpetas de storage de cada taller, una vez por día. Lo hace `php artisan tenants:backup`, todos los días a las
03:00 por el scheduler (historial 2.113).

### Correo

| Dato | Valor |
|---|---|
| Proveedor | Resend, región `sa-east-1` |
| Dominio | `mail.synctaller.com`, verificado; DKIM, SPF y DMARC en PASS |
| Seguimiento | Sin tracking de aperturas ni de clics |
| Remitente | `no-responder@mail.synctaller.com` |
| Credencial | API key `synctaller-vps-produccion`, con permiso "Sending access", limitada a ese dominio |
| Plan | Gratis: 100 correos por día y 3.000 por mes |
| Prueba | Envío comprobado el 2026-11-30; el 2026-12-01, también desde Laravel en el servidor |

Variables del `.env` del servidor (paquete `resend/resend-php`): `MAIL_MAILER=resend`, `RESEND_API_KEY`,
`MAIL_FROM_ADDRESS=no-responder@mail.synctaller.com` y `MAIL_FROM_NAME="SyncTaller"`.

### Montaje

Los pasos 1 a 7 están hechos: los 1 a 3 (servidor, acceso, seguridad, dominio, DNS, respaldos y correo) el 2026-11-30,
los 4.1 a 6 el 2026-12-01, el 7 (Fase C) el 2026-12-02 y el 8 (Fase D) entre el 2026-12-02 y el 2026-12-04. Cada paso se hizo y se verificó
por separado.

Método acordado: un paso por vez y sin avanzar hasta verificarlo. Los secretos nunca se pegan en el chat ni en la
línea de comandos; en el servidor se cargan con `read -rsp`. Viven en el gestor de contraseñas del usuario.

#### Paso 4.1: PHP 8.5 (hecho)

* PHP 8.5.13 del PPA `ondrej/php`: `php8.5-fpm` y `php8.5-cli`, con `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `mysql`,
  `xml`, `zip` y `opcache`.
* `php.ini` de FPM y CLI: `date.timezone = America/Asuncion`, `expose_php = Off`, OPcache encendido y límites de subida.
* Pool propio [`deploy/php-fpm/synctaller.conf`](../deploy/php-fpm/synctaller.conf) en
  `/etc/php/8.5/fpm/pool.d/`. El pool `www` del paquete quedó desactivado (`www.conf` renombrado a `www.conf.disabled`).

#### Paso 4.2: Nginx (hecho)

* Nginx 1.30.8 del repositorio estable de nginx.org. Corre como el usuario `nginx` (el del paquete de nginx.org, no
  `www-data`): el socket del pool de PHP-FPM es para ese usuario.
* Sin sitio por defecto: `/etc/nginx/conf.d/default.conf` se quitó; el único sitio es el de la paso 6.

#### Paso 4.3: MySQL 9.7 (hecho)

* MySQL 9.7.4 LTS del repositorio oficial, con la configuración, las bases y los permisos de "Base de datos" (arriba).
* `max_connections` en su valor por defecto (151): alcanza para los 16 procesos del pool, el worker y el scheduler.
* El cliente de MySQL (`mysqldump`) está instalado: lo usa `tenants:backup`.

#### Paso 4.4: Composer, Node 26 y Supervisor (hecho)

* Composer 2.11.3, Node 26.14.0 y Supervisor.

#### Paso 5: certificado comodín (hecho)

* `certbot` con el plugin `dns-cloudflare` y el token "Edit zone DNS" en un archivo de credenciales `600` de `root`.
* Certificado ECDSA para `synctaller.com` y `*.synctaller.com`; renovación automática (timer de certbot) con recarga de
  Nginx.

#### Paso 6: despliegue (hecho)

Los archivos del servidor y el script de despliegue están en [`deploy/`](../deploy) (historial 2.113); el proceso,
en [Publicación](#publicación).

| Archivo del repositorio | Destino en el servidor |
|---|---|
| [`deploy/nginx/synctaller.conf`](../deploy/nginx/synctaller.conf) | `/etc/nginx/conf.d/synctaller.conf` |
| [`deploy/php-fpm/synctaller.conf`](../deploy/php-fpm/synctaller.conf) | `/etc/php/8.5/fpm/pool.d/synctaller.conf` (paso 4.1) |
| [`deploy/supervisor/synctaller-queue.conf`](../deploy/supervisor/synctaller-queue.conf) | `/etc/supervisor/conf.d/synctaller-queue.conf` |
| [`deploy/cron/synctaller`](../deploy/cron/synctaller) | `/etc/cron.d/synctaller` (dueño `root`, permisos 644) |
| [`deploy/deploy.sh`](../deploy/deploy.sh) | Se corre desde `current/deploy/deploy.sh` |

Lo que quedó en el servidor:

* `/var/www/synctaller`, del usuario `deploy`, con `shared/`, `releases/` y la copia bare del repositorio en `repo.git`
  (con una clave de despliegue de solo lectura en GitHub).
* `.env` de producción en `shared/.env` (permisos 600), solo ahí: `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`,
  `APP_URL=https://synctaller.com`, `TENANT_BASE_DOMAIN=synctaller.com`, `DB_DATABASE` vacío y
  `DB_CENTRAL_DATABASE=synctaller_central` con las credenciales de MySQL, Resend y R2, y los drivers `database`. Sin
  datos de un taller (arriba, "Requisitos conocidos").
* La regla de `sudoers` en `/etc/sudoers.d/synctaller-deploy`, para que `deploy` recargue PHP-FPM sin contraseña:
  `deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm`.
* Los archivos de Nginx, Supervisor y cron de la tabla, instalados.
* Primer despliegue el 2026-12-01: release `20261201160307-7e32d92` (el `main` de ese día). La release publicada está
  en "Infraestructura", arriba.
* Respaldo comprobado con `php artisan tenants:backup` (arriba, "Respaldos") y correo de Laravel por Resend.

#### Paso 7: Fase C en el servidor (hecho)

El 2026-12-02 (historial 2.122). El orden importa: con el código de C2 y C3 publicado y sin `clamd`, toda subida de PDF
responde `503 ANTIVIRUS_UNAVAILABLE` y `/up` responde 500.

1. **ClamAV (C2):** `apt install clamav-daemon clamav-freshclam`. `freshclam` baja las firmas, pero `clamav-daemon` no
   arranca si al instalarse todavía no estaban, y no lo reintenta: con las firmas en `/var/lib/clamav/`,
   `sudo systemctl enable --now clamav-daemon`. `clamav-freshclam` arranca, pero no queda habilitado al inicio:
   `sudo systemctl enable clamav-freshclam` (sin eso, después de un reinicio las firmas dejan de actualizarse). Los dos,
   `enabled` y `active`. `/etc/clamav/clamd.conf` del paquete ya trae lo necesario:
   `LocalSocket /var/run/clamav/clamd.ctl`, `LocalSocketMode 666` (el usuario `deploy` de PHP-FPM usa el socket) y
   `StreamMaxLength 25M` (se suben hasta 10 MB). `clamd` ocupa alrededor de 1 GB, y el doble por un momento al recargar
   las firmas.
2. **Variables en `shared/.env`** (`current/backend/.env` es un enlace a ese archivo): `ANTIVIRUS_DRIVER=clamd`,
   `CLAMAV_SOCKET=unix:///run/clamav/clamd.ctl`, `LOG_STACK=daily` (rota el log cada día y guarda 14; el canal `alerts`
   se suma solo), `ALERT_MAIL_TO` (la casilla del usuario), `HEALTH_DISK_MAX_USED_PERCENT=90`, `HEARTBEAT_SCHEDULER_URL`
   y `HEARTBEAT_BACKUP_URL`. Después de cambiarlas, como `deploy` en `current/backend`: `php8.5 artisan config:cache` y
   `sudo systemctl reload php8.5-fpm` (o un despliegue, que hace las dos cosas).
3. **Despliegue de `main`:** release `20261202210858-3d5ba06`.
4. **Nginx de C5:** `deploy/nginx/synctaller.conf` de la release copiado a `/etc/nginx/conf.d/synctaller.conf`,
   `nginx -t` y `systemctl reload nginx`.
5. **Better Stack** (cuenta del usuario, plan gratuito): el monitor "SyncTaller up" de `https://synctaller.com/up`
   cada 3 minutos, con aviso por correo; los heartbeats "scheduler" (cada minuto, 5 minutos de gracia) y "respaldo"
   (cada día, 2 horas de gracia), cuyas URLs son las de `HEARTBEAT_*`. Una falla del respaldo se avisa con la URL más
   `/fail`. El plan gratuito no avisa del vencimiento del certificado ni del dominio: el certificado se renueva solo
   (paso 5) y el dominio, en Cloudflare.

Comprobaciones:

| Qué | Resultado |
|---|---|
| `clamd` como `deploy`, desde `php8.5` por el socket | `PING` → `PONG`; `INSTREAM` con la cadena EICAR → `Eicar-Test-Signature FOUND` |
| `config:show antivirus` | `driver` `clamd` |
| `/up` | 200 |
| Límite del login de Nginx | 13 `POST /api/login` seguidos: 11 pasan a Laravel y 2 reciben `429` |
| Alerta por correo | `php8.5 artisan tinker --execute="Log::error('Prueba de alerta C3')"` llegó a `ALERT_MAIL_TO` |
| Better Stack | Monitor "Up"; heartbeat "scheduler" "Up" |

#### Paso 8: Fase D en el servidor (hecho)

Empezado el 2026-12-02 (historial 2.123). Todo como `deploy`, en `/var/www/synctaller/current/backend`.

1. **Taller de prueba (hecho el 2026-12-02):** taller **#1**, `prueba.synctaller.com`, base `synctaller_prueba`,
   de demostración. `demo` no se pudo usar: es un subdominio reservado (`multitenancy.reserved_subdomains`).

   ```bash
   php artisan tenants:create "Taller de prueba" prueba.synctaller.com synctaller_prueba --demo \
     --admin-email=… --admin-username=adminprueba --admin-first-name=Administrador --admin-last-name=Prueba \
     --company-name="Taller de Prueba" --company-legal-name="Taller de Prueba S.A." --company-tax-id=80000000-0
   ```

   Aunque sea `--demo`, el comando exige todas las opciones del administrador y de la empresa, y el email se valida con
   DNS: tiene que ser de un dominio real y distinto de `admin@mail.com.py`, que crea la demo. Las dos contraseñas que
   muestra una sola vez (la del administrador y la de los usuarios de ejemplo) van al gestor de contraseñas del
   usuario, como los demás secretos ("Montaje").
2. **Antivirus por la aplicación (hecho el 2026-12-02):** ver "Probar el antivirus por la aplicación", abajo.
3. **Primer latido del respaldo (hecho el 2026-12-03):** el heartbeat "respaldo" de Better Stack en "Up" y, en R2, la
   carpeta `2026-12-03-030002/` con `central.sql.gz` y `tenant-1/` (`database.sql.gz` y `private.tar.gz`; sin
   `public.tar.gz`, que solo se sube si la carpeta pública del taller tiene archivos). Si falta algo, el log:
   `grep -h "respaldo\|backup" storage/logs/laravel-*.log`.
4. **Restauración de prueba del taller #1 desde R2 (hecha el 2026-12-03):** según el
   [runbook](#runbook-procedimientos-operativos), "Restaurar un taller". El primer intento, con el dump de las 03:00,
   falló al importar: `ERROR 1227 (42000) at line 18` en `SET @@SESSION.SQL_LOG_BIN= 0;` (historial 2.124). Después
   de desplegar la corrección (release `20261203145731-678f05a`), con un respaldo nuevo del taller (`2026-12-03-145756`).
   Para comprobar que se restauró de verdad, después de ese respaldo se cargó un cliente en `prueba`, que desapareció
   (historial 2.125). El taller #1 usa desde entonces la base `synctaller_prueba_r`; `synctaller_prueba` se borró.

   ```bash
   cd /var/www/synctaller/current/backend
   php artisan tenants:backup --tenant=1      # Respaldo 2026-12-03-145756 terminado.

   # Bajar el respaldo con el disco de la aplicación, sin configurar rclone.
   php artisan tinker --execute='print_r(Storage::disk(config("backup.disk"))->directories());'
   mkdir -p /home/deploy/restore
   php artisan tinker --execute='$d=Storage::disk(config("backup.disk")); foreach(["database.sql.gz","private.tar.gz"] as $f){ $p="2026-12-03-145756/tenant-1/$f"; if($d->exists($p)){ file_put_contents("/home/deploy/restore/$f", $d->readStream($p)); echo "$f OK\n"; } else { echo "$f no está\n"; } }'
   gunzip -t /home/deploy/restore/database.sql.gz
   gunzip -c /home/deploy/restore/database.sql.gz | grep -c '^SET @@SESSION.SQL_LOG_BIN\|^SET @@GLOBAL.GTID_PURGED'   # 0

   # Importar con el usuario de la aplicación (pide DB_PASSWORD).
   DBU=$(grep '^DB_USERNAME=' .env | cut -d= -f2- | tr -d '"')
   mysql -u "$DBU" -p -e "CREATE DATABASE synctaller_prueba_r CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   gunzip -c /home/deploy/restore/database.sql.gz | mysql -u "$DBU" -p --init-command="SET time_zone='-03:00'" synctaller_prueba_r

   php artisan tenants:suspend 1
   php artisan tenants:restore 1 synctaller_prueba_r
   php artisan tenants:reactivate 1

   # Con el login comprobado:
   rm -rf /home/deploy/restore
   mysql -u "$DBU" -p -e "DROP DATABASE synctaller_prueba"
   ```

   Los archivos privados no se restauraron (el paso 3 del runbook es opcional): el `.tar.gz` se bajó y se comprobó
   que se lee.
5. **Alta del taller piloto (hecha el 2026-12-04):** taller **#2**, `autopora.synctaller.com`, base
   `synctaller_autopora`, comercial (sin `--demo`), con el comando de "Alta de un taller comercial" del runbook
   (historial 2.126):

   ```bash
   php artisan tenants:create "Auto Pora" autopora.synctaller.com synctaller_autopora \
     --admin-email=… --admin-username=autopora --admin-first-name=Albert --admin-last-name=Camus \
     --company-name="AUTO PORA S.A." --company-legal-name="AUTO PORA S.A." --company-tax-id=80045773-0
   ```

   El RUC va sin el prefijo "RUC": el sistema lo agrega al mostrarlo. El alta no manda correos (la contraseña del
   administrador solo se muestra en la consola) y la aplicación no tiene recuperación de contraseña: el email del
   administrador puede ser uno que controle el usuario y se cambia después desde la pantalla de usuarios.
6. **Primer login en el piloto (hecho el 2026-12-04):** en `https://autopora.synctaller.com` con `autopora`. La
   contraseña del alta quedó expuesta al copiarla: se cambió ese mismo día desde la pantalla de usuarios.

Comprobaciones:

| Qué | Resultado |
|---|---|
| Alta del taller de prueba | `Taller #1 (Taller de prueba): alta completa, el taller está activo.` |
| Login en `https://prueba.synctaller.com` | `admin@mail.com.py` entra |
| PDF limpio subido desde la pantalla al siniestro 3 | Guardado (tipo Denuncia, 564 KB) |
| PDF con la cadena EICAR, por la API al siniestro 3 | `422 VALIDATION_ERROR`: «El archivo no se aceptó: el antivirus detectó contenido malicioso.» en `file`. En el log, `WARNING Archivo rechazado por el antivirus.` con `tenant_id` 1, `original_name` `eicar.pdf` y `signature` `Eicar-Signature` |
| Respaldo nocturno del 2026-12-03 | Heartbeat "respaldo" en "Up"; en R2, `2026-12-03-030002/` con `central.sql.gz` y `tenant-1/` (`database.sql.gz`, `private.tar.gz`) |
| Importación del dump del taller #1 con el usuario de la aplicación | `ERROR 1227 (42000) at line 18: Access denied; you need (at least one of) the SUPER, SYSTEM_VARIABLES_ADMIN or SESSION_VARIABLES_ADMIN privilege(s)`: la base quedó con 0 tablas. `tenants:restore` la rechazó sin cambiar nada (código 1) y el taller se reactivó (historial 2.124) |
| Despliegue de la corrección | `Publicado 20261203145731-678f05a.`, sin migraciones pendientes |
| Respaldo nuevo del taller #1 | `Taller #1 (Taller de prueba): respaldado (base, archivos privados).` y `Respaldo 2026-12-03-145756 terminado.` La carpeta pública del taller tiene 0 archivos: por eso no hay `public.tar.gz` |
| Dump nuevo | Íntegro (`gunzip -t`) y sin líneas de GTID (0) |
| Importación con el usuario de la aplicación | Sin errores: 73 tablas en `synctaller_prueba_r` |
| `tenants:restore 1 synctaller_prueba_r` | `Base restaurada: Taller de Prueba, RUC 80000000-0.` y, confirmado, `Taller #1 (prueba.synctaller.com): restaurado, ahora usa la base synctaller_prueba_r.` |
| Login y datos después de restaurar | `admin@mail.com.py` entra. El cliente cargado después del respaldo no está y el cargado antes, sí |
| Limpieza | `synctaller_prueba` borrada; `tenants.database` del taller #1: `synctaller_prueba_r` |
| Alta del taller piloto | Base lista, migraciones aplicadas, roles y permisos, `catálogo inicial (369 ítems nuevos)`, administrador (usuario `autopora`), configuración del taller y `Taller #2 (Auto Pora): alta completa, el taller está activo.` |
| Login en `https://autopora.synctaller.com` | `autopora` entra |

##### Probar el antivirus por la aplicación

Desde el servidor, no desde una PC con Windows: Defender borra el archivo EICAR apenas se crea. La subida acepta solo un
contenido que sea PDF o imagen (`mimetypes`), y ClamAV reconoce la cadena EICAR solo al principio de un archivo: suelta
después de `%PDF-1.4` da `OK`. Va dentro de un `stream` del PDF, que ClamAV revisa por separado:

```bash
cd ~
EICAR='X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*'
printf '%%PDF-1.4\n1 0 obj\n<< /Length 68 >>\nstream\n%s\nendstream\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%%%EOF\n' "$EICAR" > eicar.pdf
file --mime-type eicar.pdf     # application/pdf
clamdscan --stream eicar.pdf   # Eicar-Signature FOUND

read -s -p "Contraseña: " PASS; echo
TOKEN=$(curl -s https://prueba.synctaller.com/api/login -H 'Accept: application/json' \
  --data-urlencode 'email=admin@mail.com.py' --data-urlencode "password=$PASS" \
  | python3 -c 'import sys,json;print(json.load(sys.stdin)["data"]["token"])')
curl -s -w '\nHTTP %{http_code}\n' https://prueba.synctaller.com/api/claims/3/documents \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -F 'type=other' -F 'file=@eicar.pdf;type=application/pdf'                  # HTTP 422
grep -h "rechazado por el antivirus" /var/www/synctaller/current/backend/storage/logs/laravel-*.log | tail -2

curl -s -X POST https://prueba.synctaller.com/api/logout -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
rm ~/eicar.pdf; unset PASS TOKEN
```

### Reconstrucción

Para montar el servidor de nuevo (otro VPS o una reinstalación), seguir los pasos de "Montaje" con la configuración de
"Base de datos" y estos comandos.

PHP 8.5 (paso 4.1):

```bash
sudo apt install -y software-properties-common
sudo LC_ALL=C.UTF-8 add-apt-repository -y ppa:ondrej/php
sudo apt update
sudo apt install -y php8.5-fpm php8.5-cli php8.5-mysql php8.5-mbstring php8.5-xml \
  php8.5-curl php8.5-zip php8.5-bcmath php8.5-intl php8.5-gd
sudo mv /etc/php/8.5/fpm/pool.d/www.conf /etc/php/8.5/fpm/pool.d/www.conf.disabled
```

Los límites de subida de `php.ini` van acordes a los 2 MB del logo y a los documentos de siniestros, y `pm.max_children`
del pool, acorde a los 8 GB y a `max_connections` de MySQL (arriba, "Requisitos conocidos").

Comprobar la paso 4.1:

```bash
php -v                              # PHP 8.5.x
systemctl is-active php8.5-fpm      # active
php -m | grep -Ei 'bcmath|curl|gd|intl|mbstring|mysql|xml|zip|opcache'
```

Despliegue (paso 6), una sola vez:

* La copia bare con `git clone --bare` en `/var/www/synctaller/repo.git`, con la clave de despliegue de solo lectura.
* `APP_KEY` generada con `php artisan key:generate --show` y cargada en `shared/.env`.
* La primera vez no hay `current`: correr el script desde una copia del repositorio (`git --git-dir=repo.git archive main
  deploy/deploy.sh | tar -x -C /tmp`) y después instalar Nginx, Supervisor y cron, que apuntan a `current`.

### Pendiente en el servidor

Nada: el [paso 8](#paso-8-fase-d-en-el-servidor-hecho) terminó el 2026-12-04 con el primer login en el taller piloto.
