# Tecnologías

Versiones leídas de `composer.lock` y de la instalación del frontend el 2026-11-01. Ante una duda, mandan los lockfiles.

## Backend

| Componente | Versión | Uso |
|---|---|---|
| PHP | `^8.5` | Requisito del proyecto. El lock se resuelve para 8.5.13 (`config.platform.php`), la versión de producción; la CI y el entorno local también corren 8.5 (historial 2.116) |
| `laravel/framework` | 13.42.0 | Framework. Los componentes de Symfony que usa, en 7.4 (`http-foundation`, `http-kernel`, `routing` y `yaml` en 7.4.23; historial 2.92) |
| `laravel/sanctum` | 4.3.3 | Tokens Bearer |
| `spatie/laravel-permission` | 8.3.2 | Roles y permisos |
| `barryvdh/laravel-dompdf` | 3.1.2 | PDF, con `dompdf/dompdf` 3.1.6 |
| `spatie/laravel-multitenancy` | 4.2.3 | Base central y una base por taller (línea T; ver "Multitenancy") |
| `phpunit/phpunit` | 12.5.42 | Tests |
| MySQL | 8.4 en desarrollo, 9.7 LTS en producción | Los tests usan SQLite en archivo; la CI migra y da de alta un taller sobre MySQL 9.7 (job `backend-mysql`) |
| `resend/resend-php` | 1.18.0 | Transporte de correo `resend` (producción) |
| `league/flysystem-aws-s3-v3` | 3.35.3 | Disco `s3`, apuntado a Cloudflare R2 para los respaldos; con `aws/aws-sdk-php` 3.404.0 |

## Frontend

| Componente | Versión |
|---|---|
| React | 19.3.1 |
| TypeScript | 6.0.3 |
| Vite | 8.3.5 |
| React Router | 7.18.5 |
| TanStack Query | 5.105.1 |
| Tabler | 1.7.3 |
| ApexCharts | 8.7.0 |
| Vitest | 5.0.5 |

El detalle del frontend está en `frontend/CLAUDE.md`.

## Dependencias retenidas a propósito

| Paquete | Sigue en | Motivo |
|---|---|---|
| `typescript` | 6.0.x | `typescript-eslint` no admite TypeScript 7 todavía |
| `@types/node` | 24 | Se retuvo porque el runtime era Node 22. Desde el 2026-11-30 es Node 26 (`frontend/.nvmrc`): subirlo queda para una tarea propia |
| `jsdom` | 29.1.1 | La 30 pedía Node 22.22 o más. Con Node 26 (2026-11-30) ese motivo ya no aplica: subirla queda para una tarea propia |

## Licencia a revisar

`apexcharts` 8 y `react-apexcharts` 2 ya no son MIT: tienen licencia dual, y la OEM paga puede aplicar a un SaaS con gráficos
interactivos. Hay que revisarla antes del primer taller comercial (historial 2.77).

## Multitenancy

`spatie/laravel-multitenancy` **4.2.3**, fija (TD2), instalada el 2026-11-25 en el paso 1 de T2 (historial 2.90). Desde
el paso 2 (historial 2.93) cada request a `api/*` activa el taller de su host, y desde T3, paso 4 (2.96), cada job lleva
su taller con las colas del paquete encendidas. La 4.3.2 se revisa desde el 2026-12-10 (deuda técnica #21).
