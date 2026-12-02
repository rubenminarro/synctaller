# Infraestructura SaaS

**Estado: EN DESARROLLO.** Operar varios talleres, con una base por taller. Lo hecho hasta ahora es la evaluación, la
configuración por taller, T2 completo (la base central, el paquete y el modelo `Tenant`, la identificación del taller por
el host y su preparación, `TenantRuntime::ensureReady()`) y T3 completo: **cada request a `api/*` y cada job usan la
base de su taller** (reglas de negocio 6.34), con la cola y la cache en la central, y el scheduler despacha un job de
recordatorios por taller, a la hora de cada uno. Sin taller activo, nada consulta la conexión por defecto (fallo cerrado,
TD10). T4 completo: los archivos de cada taller van a su propia carpeta y sin taller activo los discos no se resuelven.
T5 completo: `tenants:migrate` migra la base de cada taller, las bases de taller ya no tienen tablas de cola ni cache y
`tenants:create` da de alta un taller completo (con `tenants:discard` para un alta que no terminó), y `tenants:suspend`,
`tenants:reactivate` y `tenants:cancel` lo suspenden, lo reactivan o lo dan de baja, con la pantalla de taller suspendido
en el frontend, y `tenants:restore` pasa un taller a una base restaurada, con los runbooks de backup, exportación y
borrado en [`deployment.md`](../development/deployment.md). P8 está completa (2.106): la firma y las fotos son privadas y `tenants:privatize-files` pasa los archivos existentes. Falta T6, que desde V9a (2.109) es la primera alta en producción: no hay ningún taller
en uso que migrar.

| Dato | Referencia |
|---|---|
| Diseño | [`especificacion-aseguradoras.html`](../especificacion-aseguradoras.html), §3 y §9 |
| Evaluación y medición | [`spike-t0/informe.md`](../spike-t0/informe.md) |
| Decisiones TD1–TD11 y plan | [historial](../decisions/historial.md), sección 2.80 |
| Paso 1 de T2 | [historial](../decisions/historial.md), sección 2.90 |
| Paso 2 de T2 | [historial](../decisions/historial.md), sección 2.93; [reglas de negocio](../reglas-de-negocio.md), 6.34 |
| Paso 3 de T2 | [historial](../decisions/historial.md), sección 2.95; [reglas de negocio](../reglas-de-negocio.md), 6.32 y 6.34 |
| Suspensión y baja (P9) | [historial](../decisions/historial.md), secciones 2.94 y 2.104; [reglas de negocio](../reglas-de-negocio.md), 6.34 |
| Paso 4 de T3 | [historial](../decisions/historial.md), sección 2.96; [reglas de negocio](../reglas-de-negocio.md), 6.17, 6.32 y 6.34 |
| Paso 5 de T3 | [historial](../decisions/historial.md), sección 2.97; [reglas de negocio](../reglas-de-negocio.md), 6.17, 6.32 y 6.34 |
| Restauración y runbooks (T5, paso 5) | [historial](../decisions/historial.md), sección 2.105; [reglas de negocio](../reglas-de-negocio.md), 6.34 |
| T4 | [historial](../decisions/historial.md), sección 2.98; [reglas de negocio](../reglas-de-negocio.md), 6.24 y 6.34 |
| Arquitectura de producción (V9a) y T6 | [historial](../decisions/historial.md), sección 2.109; [despliegue](../development/deployment.md), "Arquitectura" |
| Validación del subdominio en el alta (deuda #28) | [historial](../decisions/historial.md), sección 2.110; [reglas de negocio](../reglas-de-negocio.md), 6.34 |
| Publicación y respaldo diario (fase 6 del lado del repositorio) | [historial](../decisions/historial.md), sección 2.113; [despliegue](../development/deployment.md), "Publicación" y runbook; [infraestructura](../infraestructura/produccion.md), fase 6 |
| Catálogo inicial por taller y taller demo (Fase B) | [historial](../decisions/historial.md), sección 2.116; [reglas de negocio](../reglas-de-negocio.md), 6.35; [despliegue](../development/deployment.md), runbook |

## Estado por entrega

| Entrega | Objetivo | Estado | Observaciones |
|---|---|---|---|
| T0 | Evaluar el paquete | COMPLETADO | Viable. Paso 0 medido el 2026-11-01 y repetido con 4.2.3 y diez talleres el 2026-11-25 (informe, sección 9) |
| T1 | Configuración del taller en la base | COMPLETADO | `reglas-de-negocio.md` 6.32. Tests: `WorkshopSettings` 16. Campos vacíos por grupos desde la deuda #24 (2026-11-30, historial 2.112) |
| T2 | Base central e identificación | COMPLETADO | Paso 1 hecho el 2026-11-25: paquete 4.2.3, conexiones `central` y `tenant`, tabla `tenants` y tareas al activar un taller. Paso 2 hecho el 2026-11-25: `IdentifyTenant`, errores `TENANT_*`, conexión por defecto `tenant` en HTTP y comando `tenants:register`. Paso 3 hecho el 2026-11-26: `TenantRuntime::ensureReady()` prepara el taller en el request, en cada job, en el scheduler y en el comando de recordatorios; se borró `ApplyWorkshopSettings`. Tests en `tests/Feature/Tenancy` (30) |
| T3 | Colas, cache, permisos y scheduler | COMPLETADO | Diseño aprobado el 2026-11-26, en dos pasos. Paso 4 hecho el 2026-11-26 (2.96): cola, fallidos y cache en la central; todo job con su taller (`PrepareTenant`: libera con espera, descarta si el taller está suspendido); permisos y configuración limpios al cambiar de taller; recordatorios por taller. Paso 5 hecho el 2026-11-26 (2.97): un job de recordatorios por taller (`SendTenantReminders`), el scheduler con la hora de cada taller una vez por día (se recupera la hora perdida) y el fallo cerrado de TD10 en el código (`ensureReady()` sin taller falla). Tests en `tests/Feature/Tenancy` (45) |
| T4 | Storage por taller | COMPLETADO | Hecho el 2026-11-26 (2.98): driver `tenant_local` (`TenantStorage`) con raíces `tenants/{id}` en el disco público y en el privado (`tenant_private`, antes `claim_documents`), `SwitchTenantStorageTask`, fallo cerrado sin taller y URL pública con el host del taller. No conserva los archivos actuales. Tests en `tests/Feature/Tenancy` (49; 51 corridas en PHPUnit) |
| Tarea P8 | Fotos y firmas a privado | COMPLETADO | Diseño en 3 pasos aprobado el 2026-11-26 (2.106). Paso 1 (firma privada, `GET vehicle-deliveries/{delivery}/signature` con auditoría, y `PrivateImage` en el frontend) y paso 2 (fotos de recepción y de diagnóstico por la API, sin auditoría, y `PhotoGallery` con `usePrivateImage`) hechos el 2026-11-26. Paso 3 hecho el 2026-11-27: `tenants:privatize-files --tenant={id}` mueve los archivos existentes de `public` a `tenant_private` (idempotente; deja la copia pública de lo que ya estaba en privado e informa los faltantes). Resuelve la deuda #15. Tests en `tests/Feature/Tenancy` (109 corridas en PHPUnit) |
| T5 | Ciclo de vida | COMPLETADO | Plan en 5 pasos (2.101). Paso 1 hecho el 2026-11-26 (2.101): `tenants:migrate`. Paso 2 hecho el 2026-11-26 (2.102): las bases de taller ya no tienen las tablas de cola y cache. Paso 3 hecho el 2026-11-26 (2.103): alta completa con `tenants:create` (estado `provisioning`, base, migraciones, roles, administrador inicial y datos de la empresa) y `tenants:discard`. Paso 4 hecho el 2026-11-26 (2.104): `tenants:suspend`, `tenants:reactivate` y `tenants:cancel` (estado `cancelled` final, con `cancelled_at`), descarte de los jobs de un taller dado de baja y pantalla "Taller suspendido" del frontend. Paso 5 hecho el 2026-11-26 (2.105): `tenants:restore` (cambio verificado de `tenants.database`, con las migraciones que falten), `tenants.database_deleted_at` y runbooks de backup, restauración, exportación asistida, borrado a los 5 años y corrección de una baja. Tests en `tests/Feature/Tenancy` al cerrar T5 (102; 104 corridas en PHPUnit; desde P8, paso 2, son 101) |
| T6 | Primera alta en producción (antes, migrar la instalación actual) | PENDIENTE | Requiere T1 a T5 y P8 (completas) y el hosting. V9a decidida el 2026-11-30 (2.109): VPS Linux, un subdominio por taller, SPA y API en el mismo host (deuda #22 resuelta). V9b contratada el 2026-11-30 (2.111). Lo del repositorio para la fase 6 está hecho el 2026-12-01 (2.113): `deploy/` (Nginx, PHP-FPM, Supervisor, cron y `deploy.sh`) y el respaldo diario `tenants:backup`. Fases 4.1 a 6 montadas en el servidor el 2026-12-01 (2.114): el sistema está publicado, sin talleres. Desde el 2026-12-02 (2.116) el alta siembra el catálogo inicial (`tenants:seed --catalog` lo resincroniza) y `--demo` crea un taller de prueba con los datos de ejemplo. Falta el alta. Sin datos ni archivos que migrar |

## Observaciones para continuar

* La línea T no bloquea a la línea de aseguradoras.
* La configuración de T1 se aplica en un solo punto, `TenantRuntime::ensureReady()` (historial 2.95): en el request, en el
  middleware de cada job y en el comando de recordatorios con `--due`, siempre con su taller. Sin taller activo lanza una
  excepción (fallo cerrado, TD10; historial 2.97): un proceso nuevo debe activar el taller antes de prepararlo.
* Todo job es del taller (2.96). Un job nuevo usa el trait `RunsInTenant`, para liberarse si el taller no está disponible y
  descartarse si está suspendido o dado de baja; si deja registro en el taller, implementa `DiscardsForSuspendedTenant`. Un job que no
  sea de ningún taller implementa `NotTenantAware`.
* Las tablas `jobs`, `failed_jobs`, `job_batches`, `cache` y `cache_locks` viven solo en la central: la migración de
  taller `000074` las quita de cada base de taller y no corre sobre la central (T5, paso 2; historial 2.102; deuda #20).
* Para repetir la medición, las herramientas están en [`spike-t0/`](../spike-t0/README.md).
