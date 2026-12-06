# El proyecto

Qué es SyncTaller, la regla de oro del diseño, cómo está construido y con qué tecnologías.

## Qué es SyncTaller

SyncTaller es un sistema de gestión para talleres mecánicos. Cubre la atención de un vehículo de punta a punta, con foco en la
trazabilidad de lo presupuestado, lo ejecutado, lo facturado y lo cobrado. Se llamaba **Presupuestador** hasta el 2026-10-21.

```text
Cliente → Vehículo → Recepción → Diagnóstico → Presupuesto → Aprobación → Orden de trabajo
       → Ejecución (servicios, mano de obra, repuestos) → Cierre económico → Factura → Pago → Entrega → Historial
```

Alrededor de ese flujo están el inventario y las compras, los proveedores, el mantenimiento preventivo, los reportes, los avisos a
clientes y la auditoría. La línea en curso agrega las reparaciones por siniestro, con aseguradoras, y prepara la operación como
SaaS, con varios talleres.

### Repositorio

Un monorepo ([`rubenminarro/synctaller`](https://github.com/rubenminarro/synctaller)) desde el 2026-11-24. Reemplaza a
`synctaller-backend` y `synctaller-frontend`, que quedan archivados.

| Carpeta | Contenido |
|---|---|
| `backend/` | API REST en Laravel. `resources/views` solo tiene las vistas de email y de PDF |
| `frontend/` | SPA en React que consume la API |
| `docs/` | Documentación del producto |

### Usuarios del sistema

Seis roles: `administrador`, `mechanic`, `recepcionista`, `jefe-taller`, `cajero` y `deposito`. Sus accesos están en `backend/CLAUDE.md`
(roles).

### Contexto de negocio

* País: Paraguay. Moneda: guaraníes, sin decimales en lo facturado.
* IVA del 10 %, 5 % o exento, con factura con timbrado. SIFEN no es obligatorio todavía (según la respuesta a G5, sin confirmar por
  un contador).
* Las reglas fiscales no se inventan: se validan con un contador. Las validaciones pendientes están en §10 de la
  [especificación](especificacion-aseguradoras.html).

## Regla de oro

> **No diseñar cada módulo como una funcionalidad aislada.**

Cada nueva entidad debe analizarse considerando:

```text
¿Quién la crea?
¿Quién la modifica?
¿Quién la utiliza?
¿En qué estado puede estar?
¿Qué entidades dependen de ella?
¿Qué impacto económico tiene?
¿Qué pasa si se cancela?
¿Qué pasa si se elimina?
¿Qué permisos requiere?
¿Qué error_code necesita?
¿Cómo afecta al flujo de la WorkOrder?
¿Cómo afectará a facturación e inventario?
```

El objetivo final no es simplemente tener muchos CRUDs.

El objetivo es construir un **sistema coherente de gestión de taller**, donde:

```text
Recepción
    ↓
Diagnóstico
    ↓
Presupuesto
    ↓
Aprobación
    ↓
Orden de trabajo
    ↓
Ejecución
    ↓
Repuestos + Mano de obra
    ↓
Cierre
    ↓
Facturación
    ↓
Pago
    ↓
Entrega
    ↓
Historial
```

mantenga integridad de datos, reglas de negocio claras y una API consistente durante toda la evolución del sistema.

## Arquitectura

Las convenciones obligatorias, el contrato de respuesta y las reglas de concurrencia están en `backend/CLAUDE.md`. Este
documento da la visión de conjunto.

### Capas

```text
Controller (HasMiddleware) → Form Request → Service → Model/Eloquent → API Resource → ApiResponse
```

| Capa | Responsabilidad |
|---|---|
| Controller | Recibe, autoriza por permiso, llama al Service y devuelve un Resource |
| Form Request | Valida, con mensajes en español |
| Service | Reglas de negocio, transacciones y bloqueos |
| Model | Datos y relaciones. Los documentos emitidos son inmutables a nivel de modelo |
| Resource | Contrato JSON: `XResource` para listados, `ShowXResource` para detalle |
| Excepción de dominio | Error de negocio con `error_code` y código HTTP |

### Inventario del código

Contado el 2026-11-01 en `main`.

| Elemento | Cantidad |
|---|---|
| Controllers de la API | 58 |
| Services | 47 |
| Modelos | 60 |
| Enums | 57 |
| Form Requests | 117 |
| API Resources | 81 |
| Excepciones | 26 |
| Migraciones | 73 |
| Seeders | 43 |
| Rutas API | 284 |
| Tests | 488 |

### Decisiones estructurales

| Tema | Cómo funciona |
|---|---|
| Autenticación | Sanctum con tokens Bearer. `POST /api/login` y `GET /api/branding` son públicos |
| Autorización | `permission:<recurso>.<acción>` por método. `administrador` pasa todo por `Gate::before` |
| Estados | Siempre con Enum |
| Dinero | BCMath sobre strings (`App\Support\Decimal`), nunca `float` |
| Códigos internos | `DocumentSequenceService`, con bloqueo, nunca `max(id) + 1` |
| Auditoría | Trait `Auditable` y `AuditLogger`, en `audit_logs` inmutable |
| Avisos | Registro en la transacción del evento, envío por cola con `afterCommit` |
| Archivos | Disco `public` (solo branding) y disco privado `tenant_private`, sin URL (documentos de siniestros, firmas y fotos, que sirve la API; P8, 2.106). Los dos con la raíz del taller activo (`TenantStorage`, T4) |
| Configuración del taller | `system_settings`, aplicada sobre `config()`; el `.env` es el valor por defecto |
| Zona horaria | `America/Asuncion` en la aplicación; la API envía las fechas con hora en UTC |

### Arquitectura objetivo: SaaS

El estado de cada entrega está en el [roadmap](roadmap.md#línea-t-infraestructura-saas). Desde el paso 1 de T2 (historial 2.90) existen la base central con la tabla `tenants`, el
paquete y las tareas que cambian de taller. Desde el paso 2 (2.93) cada request a `api/*` identifica su taller por el host
(`IdentifyTenant`, reglas de negocio 6.34) y usa su base como conexión por defecto. Desde el paso 4 (T3, 2.96) la cola y
la cache están en la central y cada job corre en el taller que lo despachó. Desde el paso 5 (2.97) el scheduler despacha
un job de recordatorios por taller, a la hora de cada uno, y nada consulta la conexión por defecto sin taller activo
(fallo cerrado, TD10). El diseño aprobado es una base central con el
registro de talleres, una base por taller y una única cola central, con la multitenencia aislada en infraestructura. Ver §3 de la
[especificación](especificacion-aseguradoras.html) y las decisiones TD1–TD11 en el [historial](historial.md), 2.80.

## Tecnologías

Versiones leídas de `composer.lock` y de la instalación del frontend el 2026-11-01. Ante una duda, mandan los lockfiles.

### Backend

| Componente | Versión | Uso |
|---|---|---|
| PHP | `^8.5` | Requisito del proyecto. El lock se resuelve para 8.5.13 (`config.platform.php`), la versión de producción; la CI y el entorno local también corren 8.5 (historial 2.116) |
| `laravel/framework` | 13.44.1 | Framework. Los componentes de Symfony que usa, en 7.4 (`http-foundation`, `http-kernel`, `routing` y `mailer` en 7.4.24 y `yaml` en 7.4.23; historial 2.92 y 2.127) |
| `laravel/sanctum` | 4.3.3 | Tokens Bearer |
| `spatie/laravel-permission` | 8.3.2 | Roles y permisos |
| `barryvdh/laravel-dompdf` | 3.1.2 | PDF, con `dompdf/dompdf` 3.1.6 |
| `spatie/laravel-multitenancy` | 4.2.3 | Base central y una base por taller (línea T; ver "Multitenancy") |
| `phpunit/phpunit` | 12.5.42 | Tests |
| MySQL | 8.4 en desarrollo, 9.7 LTS en producción | Los tests usan SQLite en archivo; la CI corre también la suite `Feature` sobre MySQL 9.7 (job `backend-tests-mysql`) y migra y da de alta un taller (job `backend-mysql`) |
| `resend/resend-php` | 1.18.0 | Transporte de correo `resend` (producción) |
| `league/flysystem-aws-s3-v3` | 3.35.3 | Disco `s3`, apuntado a Cloudflare R2 para los respaldos; con `aws/aws-sdk-php` 3.404.0 |

### Frontend

| Componente | Versión |
|---|---|
| React | 19.3.1 |
| TypeScript | 6.0.3 |
| Vite | 8.3.5 |
| React Router | 7.18.5 |
| TanStack Query | 5.105.1 |
| Tabler | 1.7.3 |
| Chart.js | 4.6.1 |
| Vitest | 5.0.5 |

El detalle del frontend está en `frontend/CLAUDE.md`.

### Dependencias retenidas a propósito

| Paquete | Sigue en | Motivo |
|---|---|---|
| `typescript` | 6.0.x | `typescript-eslint` no admite TypeScript 7 todavía |
| `@types/node` | 24 | Se retuvo porque el runtime era Node 22. Desde el 2026-11-30 es Node 26 (`frontend/.nvmrc`): subirlo queda para una tarea propia |
| `jsdom` | 29.1.1 | La 30 pedía Node 22.22 o más. Con Node 26 (2026-11-30) ese motivo ya no aplica: subirla queda para una tarea propia |

### Licencia de los gráficos

`apexcharts` 8 y `react-apexcharts` 2 dejaron de ser MIT: licencia dual, y la OEM paga puede aplicar a un SaaS con gráficos
interactivos (historial 2.77). Desde el 2026-12-02 los gráficos usan Chart.js 4.6.1, MIT, sin dependencias con licencia
restrictiva (entrega C4 de la [Fase C](roadmap.md#fase-c-requisitos-antes-del-primer-taller-comercial), historial 2.121).

### Multitenancy

`spatie/laravel-multitenancy` **4.2.3**, fija (TD2), instalada el 2026-11-25 en el paso 1 de T2 (historial 2.90). Desde
el paso 2 (historial 2.93) cada request a `api/*` activa el taller de su host, y desde T3, paso 4 (2.96), cada job lleva
su taller con las colas del paquete encendidas. La corrección de la 4.3.2 para el prefijo de cache está adelantada en
`PrefixTenantCacheTask` (deuda técnica #21, historial 2.131); la actualización del paquete se revisa desde el 2026-12-10.
