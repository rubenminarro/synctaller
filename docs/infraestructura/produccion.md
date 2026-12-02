# Infraestructura de producción

**Estado al 2026-12-01:** el sistema está publicado en `https://synctaller.com`. Las fases 1 a 6 están hechas (abajo,
"Montaje"); el primer despliegue es la release `20261201160307-7e32d92`. Todavía no hay ningún taller dado de alta. La
arquitectura (un subdominio por taller, SPA y API en el mismo host) está en
[`development/deployment.md`](../development/deployment.md); este documento es el inventario de lo contratado y de lo
montado (V9b, historial [2.111](../decisions/historial.md); montaje, [2.114](../decisions/historial.md)).

> Ningún secreto va en este documento ni en el repositorio: tokens, claves, contraseñas y la Secret Access Key de R2
> viven solo en el `.env` del servidor y en el panel de cada proveedor. Acá van los nombres de las variables, no sus
> valores.

## Componentes y versiones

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

Drivers de Laravel en producción: `DB_CONNECTION=mysql`; `SESSION_DRIVER`, `QUEUE_CONNECTION` y `CACHE_STORE` en
`database` (sin Redis). La cola y la cache van en la base central (historial 2.96).

### Versiones en el repositorio

| Dónde | Qué fija |
|---|---|
| `.github/workflows/ci.yml` | PHP 8.5 en los jobs del backend; MySQL 9.7 (`mysql:9.7`) en el job de humo `backend-mysql`; Node desde `frontend/.nvmrc` |
| `frontend/.nvmrc` y `frontend/package.json` (`engines`) | Node 26 (`>=26`) |
| `backend/composer.json` | `"php": "^8.5"` y `config.platform.php` en `8.5.13`, la del servidor: el entorno de desarrollo ya está en 8.5 (historial 2.116) |

La suite del backend corre sobre SQLite. El job `backend-mysql` de la CI migra la base central y da de alta un taller con
`tenants:create` sobre MySQL 9.7, para validar el esquema en el motor de producción. Correr la suite completa sobre MySQL
es la deuda técnica #29.

## Servidor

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

## Acceso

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

### Desde otra PC

Las claves privadas no se copian entre PC ni van al repositorio o a GitHub. En la PC nueva se genera una clave propia
(`ssh-keygen -t ed25519 -C synctaller-vps-pcN`, con frase) y se agrega su clave **pública** a
`~/.ssh/authorized_keys` de `deploy` desde la consola web (Web console) de hPanel; después, se suma a la tabla de arriba.
En la primera conexión, comparar la huella que muestra SSH con la "Huella del host SSH" de arriba antes de aceptarla. Si
una PC se pierde, se borra su línea de `authorized_keys` (se identifica por el comentario).

## Seguridad

| Pieza | Configuración |
|---|---|
| Firewall | UFW: solo 22 (SSH), 80 (HTTP) y 443 (HTTPS) entrantes |
| fail2ban | Jail `sshd` en `/etc/fail2ban/jail.local`: `backend = systemd`, modo `aggressive`, `journalmatch` sobre `ssh.service` (en Ubuntu 24.04 la unidad no es `sshd.service`), 5 intentos en 10 minutos, bloqueo de 1 hora, `ignoreip` local y la IP del VPS |
| Actualizaciones | `unattended-upgrades` activo |

MySQL escucha solo en `127.0.0.1` (fase 4.3), con el protocolo X (`mysqlx`) apagado: el puerto 3306 no se abre.

## Base de datos

| Dato | Valor |
|---|---|
| Versión | MySQL 9.7.4 LTS |
| Red | `bind-address = 127.0.0.1`; `mysqlx = OFF` |
| Zona horaria | `default-time-zone = '-03:00'` (requisito de `deployment.md`) |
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

## DNS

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

## Certificados

Let's Encrypt comodín para `synctaller.com` y `*.synctaller.com`, con el desafío DNS-01 por `certbot` y el plugin
`dns-cloudflare`. El plugin usa un token de API de Cloudflare con permiso **"Edit zone DNS"** limitado a la zona
`synctaller.com`. El token va en un archivo de credenciales en el servidor, legible solo por `root` (`chmod 600`), nunca en
el repositorio. El token se llama `synctaller-letsencrypt-dns01`. Opcional: restringirlo a la IP del VPS.

Instalado el 2026-12-01 (fase 5): certificado ECDSA para los dos nombres, con renovación automática por el timer de
`certbot` y un hook que recarga Nginx al renovar.

## Respaldos

| Dato | Valor |
|---|---|
| Destino | Cloudflare R2, bucket privado `synctaller-backups` (clase Standard, ubicación ENAM) |
| Retención | Regla de ciclo de vida: borra los objetos a los 30 días (los 30 días de V9a, historial 2.109) |
| Credenciales | Token S3 "Object Read & Write", limitado a ese bucket |
| Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`, región `auto` |
| Prueba | Subida y lectura comprobadas el 2026-11-30. El 2026-12-01, `php artisan tenants:backup` desde el servidor subió `2026-12-01-161637/central.sql.gz` |
| Restauración de prueba | Pendiente (fase D, en la conversación de producción) |

Variables del `.env` del servidor (disco `s3` de `config/filesystems.php`, paquete `league/flysystem-aws-s3-v3`):
`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION=auto`, `AWS_BUCKET=synctaller-backups`,
`AWS_ENDPOINT` (el de arriba) y `AWS_USE_PATH_STYLE_ENDPOINT=false`.

Qué se respalda (runbook de [`deployment.md`](../development/deployment.md), "Backup"): cada base de taller, la central
y las carpetas de storage de cada taller, una vez por día. Lo hace `php artisan tenants:backup`, todos los días a las
03:00 por el scheduler (historial 2.113).

## Correo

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

## Montaje

Las fases 1 a 6 están hechas: las 1 a 3 (servidor, acceso, seguridad, dominio, DNS, respaldos y correo) el 2026-11-30 y
las 4.1 a 6 el 2026-12-01. Cada fase se hizo y se verificó por separado.

Método acordado: una fase por vez y sin avanzar hasta verificarla. Los secretos nunca se pegan en el chat ni en la
línea de comandos; en el servidor se cargan con `read -rsp`. Viven en el gestor de contraseñas del usuario.

### 4.1 PHP 8.5 (hecha)

* PHP 8.5.13 del PPA `ondrej/php`: `php8.5-fpm` y `php8.5-cli`, con `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `mysql`,
  `xml`, `zip` y `opcache`.
* `php.ini` de FPM y CLI: `date.timezone = America/Asuncion`, `expose_php = Off`, OPcache encendido y límites de subida.
* Pool propio [`deploy/php-fpm/synctaller.conf`](../../deploy/php-fpm/synctaller.conf) en
  `/etc/php/8.5/fpm/pool.d/`. El pool `www` del paquete quedó desactivado (`www.conf` renombrado a `www.conf.disabled`).

### 4.2 Nginx (hecha)

* Nginx 1.30.8 del repositorio estable de nginx.org. Corre como el usuario `nginx` (el del paquete de nginx.org, no
  `www-data`): el socket del pool de PHP-FPM es para ese usuario.
* Sin sitio por defecto: `/etc/nginx/conf.d/default.conf` se quitó; el único sitio es el de la fase 6.

### 4.3 MySQL 9.7 (hecha)

* MySQL 9.7.4 LTS del repositorio oficial, con la configuración, las bases y los permisos de "Base de datos" (arriba).
* `max_connections` en su valor por defecto (151): alcanza para los 16 procesos del pool, el worker y el scheduler.
* El cliente de MySQL (`mysqldump`) está instalado: lo usa `tenants:backup`.

### 4.4 Composer, Node 26 y Supervisor (hecha)

* Composer 2.11.3, Node 26.14.0 y Supervisor.

### 5. Certificado comodín (hecha)

* `certbot` con el plugin `dns-cloudflare` y el token "Edit zone DNS" en un archivo de credenciales `600` de `root`.
* Certificado ECDSA para `synctaller.com` y `*.synctaller.com`; renovación automática (timer de certbot) con recarga de
  Nginx.

### 6. Despliegue (hecha)

Los archivos del servidor y el script de despliegue están en [`deploy/`](../../deploy/) (historial 2.113); el proceso,
en [`deployment.md`](../development/deployment.md), "Publicación".

| Archivo del repositorio | Destino en el servidor |
|---|---|
| [`deploy/nginx/synctaller.conf`](../../deploy/nginx/synctaller.conf) | `/etc/nginx/conf.d/synctaller.conf` |
| [`deploy/php-fpm/synctaller.conf`](../../deploy/php-fpm/synctaller.conf) | `/etc/php/8.5/fpm/pool.d/synctaller.conf` (fase 4.1) |
| [`deploy/supervisor/synctaller-queue.conf`](../../deploy/supervisor/synctaller-queue.conf) | `/etc/supervisor/conf.d/synctaller-queue.conf` |
| [`deploy/cron/synctaller`](../../deploy/cron/synctaller) | `/etc/cron.d/synctaller` (dueño `root`, permisos 644) |
| [`deploy/deploy.sh`](../../deploy/deploy.sh) | Se corre desde `current/deploy/deploy.sh` |

Lo que quedó en el servidor:

* `/var/www/synctaller`, del usuario `deploy`, con `shared/`, `releases/` y la copia bare del repositorio en `repo.git`
  (con una clave de despliegue de solo lectura en GitHub).
* `.env` de producción en `shared/.env` (permisos 600), solo ahí: `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`,
  `APP_URL=https://synctaller.com`, `TENANT_BASE_DOMAIN=synctaller.com`, `DB_DATABASE` vacío y
  `DB_CENTRAL_DATABASE=synctaller_central` con las credenciales de MySQL, Resend y R2, y los drivers `database`. Sin
  datos de un taller (requisito de `deployment.md`).
* La regla de `sudoers` en `/etc/sudoers.d/synctaller-deploy`, para que `deploy` recargue PHP-FPM sin contraseña:
  `deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm`.
* Los archivos de Nginx, Supervisor y cron de la tabla, instalados.
* Primer despliegue el 2026-12-01: release `20261201160307-7e32d92` (el `main` de ese día).
* Respaldo comprobado con `php artisan tenants:backup` (arriba, "Respaldos") y correo de Laravel por Resend.

## Reconstrucción

Para montar el servidor de nuevo (otro VPS o una reinstalación), seguir las fases de "Montaje" con la configuración de
"Base de datos" y estos comandos.

PHP 8.5 (fase 4.1):

```bash
sudo apt install -y software-properties-common
sudo LC_ALL=C.UTF-8 add-apt-repository -y ppa:ondrej/php
sudo apt update
sudo apt install -y php8.5-fpm php8.5-cli php8.5-mysql php8.5-mbstring php8.5-xml \
  php8.5-curl php8.5-zip php8.5-bcmath php8.5-intl php8.5-gd
sudo mv /etc/php/8.5/fpm/pool.d/www.conf /etc/php/8.5/fpm/pool.d/www.conf.disabled
```

Los límites de subida de `php.ini` van acordes a los 2 MB del logo y a los documentos de siniestros, y `pm.max_children`
del pool, acorde a los 8 GB y a `max_connections` de MySQL (requisito de `deployment.md`).

Comprobar la fase 4.1:

```bash
php -v                              # PHP 8.5.x
systemctl is-active php8.5-fpm      # active
php -m | grep -Ei 'bcmath|curl|gd|intl|mbstring|mysql|xml|zip|opcache'
```

Despliegue (fase 6), una sola vez:

* La copia bare con `git clone --bare` en `/var/www/synctaller/repo.git`, con la clave de despliegue de solo lectura.
* `APP_KEY` generada con `php artisan key:generate --show` y cargada en `shared/.env`.
* La primera vez no hay `current`: correr el script desde una copia del repositorio (`git --git-dir=repo.git archive main
  deploy/deploy.sh | tar -x -C /tmp`) y después instalar Nginx, Supervisor y cron, que apuntan a `current`.

## Pendiente

* Instalar el `deploy/nginx/synctaller.conf` de la entrega C5 (límite del login, historial 2.117): copiarlo a
  `/etc/nginx/conf.d/synctaller.conf`, `nginx -t` y `systemctl reload nginx`. Hasta entonces solo rige el límite de Laravel.
* Restauración de prueba desde R2 (runbook de [`deployment.md`](../development/deployment.md), "Restaurar un taller").
* Primera alta (T6): `php artisan tenants:create` con un subdominio de `synctaller.com` y una base `synctaller_<subdominio>`.
  Siembra el catálogo inicial; un taller de prueba con datos de ejemplo se crea con `--demo` (runbook de
  [`deployment.md`](../development/deployment.md); historial 2.116).
* Antes del primer taller comercial, los requisitos de [`deployment.md`](../development/deployment.md).
