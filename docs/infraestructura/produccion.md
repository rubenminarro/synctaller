# Infraestructura de producción

**Estado al 2026-12-01:** servidor, dominio, DNS, respaldos y correo contratados y probados. Faltan las fases 4.1 a 6
(abajo, "Pendiente"): el sistema todavía no está publicado. Los comandos de la 4.1 se entregaron, pero no hay
confirmación de que se hayan ejecutado: verificarla antes de seguir (ver "Retomar"). La arquitectura (un subdominio por taller, SPA y API en el
mismo host) está en [`development/deployment.md`](../development/deployment.md); este documento es el inventario de lo
contratado y de lo que falta montar (V9b, historial [2.111](../decisions/historial.md)).

> Ningún secreto va en este documento ni en el repositorio: tokens, claves, contraseñas y la Secret Access Key de R2
> viven solo en el `.env` del servidor y en el panel de cada proveedor. Acá van los nombres de las variables, no sus
> valores.

## Componentes y versiones

| Componente | Versión u opción | Estado |
|---|---|---|
| VPS | Hostinger KVM 2: 2 vCPU, 8 GB de RAM, 100 GB NVMe; datacenter Campinas (Brasil) | Activo |
| Sistema operativo | Ubuntu 24.04 LTS | Instalado |
| PHP (FPM y CLI) | 8.5, del PPA `ondrej/php`. Laravel 13 admite PHP 8.3 a 8.5 | Pendiente (4.1) |
| Servidor web | Nginx estable, del repositorio de nginx.org | Pendiente (4.2) |
| Base de datos | MySQL 9.7 LTS, del repositorio oficial de MySQL | Pendiente (4.3) |
| Composer | 2 | Pendiente (4.4) |
| Node | 26 LTS (solo para compilar la SPA) | Pendiente (4.4) |
| Worker de colas | Supervisor con `php artisan queue:work` | Pendiente (4.4 y 6) |
| Certificado | Let's Encrypt comodín (`synctaller.com` y `*.synctaller.com`), desafío DNS-01 | Pendiente (5) |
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
| `backend/composer.json` | `"php": "^8.3"` y `config.platform.php` en `8.3.30`: el lock se resuelve para la versión más baja en uso (el equipo de desarrollo), y esas dependencias admiten 8.5 (`composer why-not php 8.5` sin resultados). Cuando el entorno de desarrollo pase a 8.5, subir los dos a 8.5 en un cambio propio |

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
* Clave del cliente: `~/.ssh/id_ed25519` (con frase), huella `SHA256:4VOkm4yycYpZrGKaFK8UTT7WAcMdxSoHnqIUoz103/o`,
  comentario `synctaller-vps`.
* `root` y la autenticación por contraseña están deshabilitados por SSH, en
  `/etc/ssh/sshd_config.d/00-synctaller.conf`.
* Emergencia (sin SSH): la consola web de hPanel.
* Sin phpMyAdmin: la base se consulta con un túnel SSH (`ssh -L 3307:127.0.0.1:3306 deploy@189.24.35.57`).

### Desde otra PC

La clave privada no está en el repositorio ni en GitHub. Hay que copiar `id_ed25519` e `id_ed25519.pub` a `~/.ssh/` de la
PC nueva por un medio privado (el gestor de contraseñas o un pendrive), nunca por correo ni por chat. En la primera
conexión, comparar la huella que muestra SSH con la "Huella del host SSH" de arriba antes de aceptarla. Si la clave se
pierde, se agrega una nueva desde la consola web de hPanel.

## Seguridad

| Pieza | Configuración |
|---|---|
| Firewall | UFW: solo 22 (SSH), 80 (HTTP) y 443 (HTTPS) entrantes |
| fail2ban | Jail `sshd` en `/etc/fail2ban/jail.local`: `backend = systemd`, modo `aggressive`, `journalmatch` sobre `ssh.service` (en Ubuntu 24.04 la unidad no es `sshd.service`), 5 intentos en 10 minutos, bloqueo de 1 hora, `ignoreip` local y la IP del VPS |
| Actualizaciones | `unattended-upgrades` activo |

MySQL escucha solo en `localhost` (fase 4.3): el puerto 3306 no se abre.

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
el repositorio. El token creado se llama `synctaller-letsencrypt-dns01`; el vigente todavía no se probó (se prueba
en la fase 5). Opcional: restringirlo a la IP del VPS. Pendiente de instalar (fase 5).

## Respaldos

| Dato | Valor |
|---|---|
| Destino | Cloudflare R2, bucket privado `synctaller-backups` (clase Standard, ubicación ENAM) |
| Retención | Regla de ciclo de vida: borra los objetos a los 30 días (los 30 días de V9a, historial 2.109) |
| Credenciales | Token S3 "Object Read & Write", limitado a ese bucket |
| Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`, región `auto` |
| Prueba | Subida y lectura comprobadas el 2026-11-30 |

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
| Prueba | Envío comprobado el 2026-11-30 |

Variables del `.env` del servidor (paquete `resend/resend-php`): `MAIL_MAILER=resend`, `RESEND_API_KEY`,
`MAIL_FROM_ADDRESS=no-responder@mail.synctaller.com` y `MAIL_FROM_NAME="SyncTaller"`.

## Pendiente

Las fases 1 a 3 (servidor, acceso, seguridad, dominio, DNS, respaldos y correo) están hechas. Cada fase siguiente se
marca acá al terminarla.

Método acordado: una fase por vez y sin avanzar hasta verificarla. Los secretos nunca se pegan en el chat ni en la
línea de comandos; en el servidor se cargan con `read -rsp`. Viven en el gestor de contraseñas del usuario.

### Retomar

Antes de la 4.1, comprobar si ya se ejecutó:

```bash
php -v                              # PHP 8.5.x
systemctl is-active php8.5-fpm      # active
php -m | grep -Ei 'bcmath|curl|gd|intl|mbstring|mysql|xml|zip|opcache'
```

Si falta, sus comandos son los de abajo. Pendiente en el entorno de desarrollo: actualizar Laragon a PHP 8.5 (ver
"Versiones en el repositorio").

### 4.1 PHP 8.5

* PPA `ondrej/php`; paquetes `php8.5-fpm` y `php8.5-cli`, más las extensiones que usa la aplicación: `bcmath`, `curl`,
  `gd`, `intl`, `mbstring`, `mysql`, `xml` y `zip` (y `opcache`):

  ```bash
  sudo apt install -y software-properties-common
  sudo LC_ALL=C.UTF-8 add-apt-repository -y ppa:ondrej/php
  sudo apt update
  sudo apt install -y php8.5-fpm php8.5-cli php8.5-mysql php8.5-mbstring php8.5-xml \
    php8.5-curl php8.5-zip php8.5-bcmath php8.5-intl php8.5-gd
  ```
* `php.ini` de FPM y CLI: `date.timezone = America/Asuncion`, `expose_php = Off`, OPcache encendido y límites de subida
  acordes a los 2 MB del logo y a los documentos de siniestros.
* Pool de FPM propio con el usuario `deploy` y el socket que usa Nginx; `pm.max_children` acorde a los 8 GB y a
  `max_connections` de MySQL (requisito de `deployment.md`). El pool está en
  [`deploy/php-fpm/synctaller.conf`](../../deploy/php-fpm/synctaller.conf) (`/etc/php/8.5/fpm/pool.d/`), en lugar del pool
  `www` del paquete.

### 4.2 Nginx

* Repositorio estable de nginx.org.
* Sin sitios por defecto: el bloque del sistema se arma en la fase 6.

### 4.3 MySQL 9.7

* Repositorio oficial de MySQL, serie 9.7 LTS.
* Escucha solo en `localhost` (`bind-address = 127.0.0.1`).
* Zona horaria `-03:00` (`default-time-zone`), también al restaurar un respaldo (requisito de `deployment.md`).
* Base `synctaller_central` y un usuario propio de la aplicación, solo desde `localhost`. Necesita `CREATE` y `DROP` sobre
  las bases de taller, porque `tenants:create` las crea por la conexión central (historial 2.103). La contraseña, solo en
  el `.env` del servidor.
* `max_connections` con margen para la conexión persistente a la central (un proceso de PHP-FPM o de la cola, una
  conexión). Con los 16 procesos del pool, el valor por defecto (151) alcanza.
* El cliente de MySQL (`mysqldump`) en el servidor: lo usa el respaldo diario (`tenants:backup`).

### 4.4 Composer, Node 26 y Supervisor

* Composer 2.
* Node 26 LTS, para `npm ci` y `npm run build` de la SPA.
* Supervisor, para el worker de colas (su programa se configura en la fase 6).

### 5. Certificado comodín

* `certbot` con el plugin `dns-cloudflare` y el token "Edit zone DNS" en un archivo de credenciales `600`.
* Certificado para `synctaller.com` y `*.synctaller.com`; renovación automática (timer de certbot) con recarga de Nginx.

### 6. Despliegue

Los archivos del servidor y el script de despliegue están en [`deploy/`](../../deploy/) (historial 2.113); el proceso,
en [`deployment.md`](../development/deployment.md), "Publicación".

| Archivo del repositorio | Destino en el servidor |
|---|---|
| [`deploy/nginx/synctaller.conf`](../../deploy/nginx/synctaller.conf) | `/etc/nginx/conf.d/synctaller.conf` |
| [`deploy/php-fpm/synctaller.conf`](../../deploy/php-fpm/synctaller.conf) | `/etc/php/8.5/fpm/pool.d/synctaller.conf` (fase 4.1) |
| [`deploy/supervisor/synctaller-queue.conf`](../../deploy/supervisor/synctaller-queue.conf) | `/etc/supervisor/conf.d/synctaller-queue.conf` |
| [`deploy/cron/synctaller`](../../deploy/cron/synctaller) | `/etc/cron.d/synctaller` (dueño `root`, permisos 644) |
| [`deploy/deploy.sh`](../../deploy/deploy.sh) | Se corre desde `current/deploy/deploy.sh` |

Preparación, una sola vez:

* `/var/www/synctaller`, del usuario `deploy`, con `shared/` y una copia bare del repositorio en `repo.git`
  (`git clone --bare`, con una clave de despliegue de solo lectura en GitHub).
* `.env` de producción en `shared/.env` (permisos 600), solo ahí: `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`
  (`php artisan key:generate --show`), `APP_URL=https://synctaller.com`, `TENANT_BASE_DOMAIN=synctaller.com`,
  `DB_DATABASE` vacío y `DB_CENTRAL_DATABASE=synctaller_central` con las credenciales de MySQL, Resend y R2, y los
  drivers `database`. Sin datos de un taller (requisito de `deployment.md`).
* Una regla de `sudoers` para que `deploy` recargue PHP-FPM sin contraseña:
  `deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm`.
* La primera vez no hay `current`: correr el script desde una copia del repositorio (`git --git-dir=repo.git archive main
  deploy/deploy.sh | tar -x -C /tmp`) y después instalar Nginx, Supervisor y cron, que apuntan a `current`.

Después:

* Comprobar el respaldo con `php artisan tenants:backup` y una restauración de prueba (runbook, "Restaurar un taller").
* Primera alta (T6): `php artisan tenants:create` con un subdominio de `synctaller.com`.
* Antes del primer taller comercial, los requisitos de [`deployment.md`](../development/deployment.md).
