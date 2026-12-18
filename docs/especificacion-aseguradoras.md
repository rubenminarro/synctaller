# Especificación del módulo de aseguradoras

> **Documento cerrado el 2026-12-18 (historial 2.190).** Es la versión 4, la última, convertida de HTML a Markdown sin
> cambiar el contenido. Es un registro: lo que dice era cierto cuando se escribió y ya no se actualiza. Todas las
> entregas (líneas E, T y M) están implementadas y las validaciones externas (G1–G10, V1–V22 y C1–C4), respondidas o
> cerradas. Lo vigente está en las [reglas de negocio](reglas-de-negocio.md) (reglas y `error_code`), en
> [`modulos.md`](modulos.md) (estado de cada módulo), en el [roadmap](roadmap.md) (fases y pendientes) y en el
> [historial](historial.md) (decisiones). Lo que esta especificación dejó fuera del alcance sigue en el
> [plan FCS](plan-facturacion-cobros-siniestros.md): los anticipos pasaron a la Fase 2B y el resto está en su §6.5.

*SyncTaller Backend · Especificación técnica · Versión 4 (incorpora las respuestas de la contadora)*

Especificación incremental del módulo de aseguradoras y siniestros y de la infraestructura SaaS (base central más una base por taller), construida sobre las decisiones conceptuales aprobadas. La versión 2 incorporó las correcciones de la [revisión de la especificación](https://claude.ai/artifact/T1j1B68eKpFZLrub5Jw3vx) (hallazgos H1–H15) y las decisiones A–G y P1–P9 aprobadas el 2026-10-27 (§10.2). **La versión 3** registra las primeras respuestas a G1–G5 (2026-10-28, §10.1) y sus efectos: la modalidad de facturación neta del deducible para M10 (§6.6), la modalidad por siniestro (§4.3), la entrega nueva de retenciones de IVA (M12, §9) y la revisión de P6 por las notas de crédito. **La versión 4** registra las respuestas de una contadora (2026-11-24, §10.1) y las decisiones del usuario que siguieron: el deducible mayor que lo cubierto, la anulación de facturas, los datos del cliente en la factura, el recibo y el rediseño de M12 (§9). Los nombres de tablas, clases, rutas, permisos y `error_code` nuevos son **propuestas provisorias**: lo que ya existe se cita con su archivo y línea.

* **Fecha:** 2026-11-24 (versión 3: 2026-10-28; versión 2: 2026-10-27)
* **Backend:** main (716010f), Laravel 13.38.0
* **Frontend revisado:** main (cbbb559)
* **Estado:** decisiones A–G, P1–P9 y P10 (2026-10-29) aprobadas; M10 implementada y encendida el 2026-11-25, con el ajuste de V16 (V21 cumplida el 2026-11-24); M12 (versión 4) implementada el 2026-11-24 (reglas 6.33); la parte fiscal respondida por una contadora; V3, V5 y V13 cerradas por el usuario el 2026-12-07 (§10.1). Módulo completo y en el servidor desde el 2026-12-07 (historial 2.137); la parte legal de V14, la última validación externa abierta, la respondió un asesor legal el 2026-12-11 (§10.1, historial 2.142)

Leyenda: **[Hecho]** comprobado en el código o el entorno; **[Propuesta]** diseño técnico sugerido; **[Incógnita]** sin verificar o requiere validación externa.

## Contenido

* [1. Resumen ejecutivo](#1-resumen-ejecutivo)
* [2. Hechos comprobados y referencias al código](#2-hechos-comprobados-y-referencias-al-código)
* [3. Arquitectura multi-tenant](#3-arquitectura-multi-tenant-propuesta)
* [4. Modelo de entidades y relaciones](#4-modelo-de-entidades-y-relaciones-propuesta)
* [5. Flujos y estados](#5-flujos-y-estados-propuesta)
* [6. Reglas de negocio e invariantes](#6-reglas-de-negocio-e-invariantes-propuesta)
* [7. Contratos de API y compatibilidad](#7-contratos-de-api-y-compatibilidad)
* [8. Seguridad, permisos y auditoría](#8-seguridad-permisos-y-auditoría-propuesta)
* [9. Plan incremental con criterios de aceptación](#9-plan-incremental-con-criterios-de-aceptación-propuesta)
* [10. Validaciones pendientes, decisiones aprobadas y riesgos](#10-validaciones-pendientes-decisiones-aprobadas-y-riesgos)
* [11. Orden recomendado para comenzar](#11-orden-recomendado-para-comenzar)

## 1. Resumen ejecutivo

* **Infraestructura SaaS y módulo funcional son dos líneas de trabajo separadas.** Con una base por taller, las tablas del taller no llevan `tenant_id`: el módulo de aseguradoras se puede desarrollar sobre la instalación actual y la infraestructura se suma en paralelo. Lo único del módulo que depende de la central es el directorio compartido de aseguradoras, que no entra en el MVP.
* **Paquete de tenancy (P2):** la metadata de Packagist declara compatibilidad con Laravel 13 para `stancl/tenancy` 3.10.1 y `spatie/laravel-multitenancy` 4.2.x. **No está verificado** en este proyecto. Se evalúa primero `spatie/laravel-multitenancy` en un spike descartable (T0) con los criterios S1–S13 y los umbrales de G (§3.13). Aprobar el spike no aprueba la dependencia.
* **Clientes (P3):** se agrega `kind` (persona o empresa), `business_name` y `display_name` calculado, sin quitar campos; `first_name`/`last_name` son nulos solo en empresas. Hoy las validaciones de nombre impiden registrar empresas (no admiten puntos ni números).
* **Aseguradora** como entidad propia, vinculada 1:1 a un `Client` de tipo empresa. **Siniestro** 1:1 con la recepción y con documentos en un disco privado dedicado (E).
* **Tres registros independientes:** aceptación del cliente (con historial e importe aceptado), autorización de la aseguradora (por presupuesto, versionada, por línea) y excepción interna (con permiso y motivo). Ninguna excepción amplía lo que se cobra a un tercero (B, C).
* **Reparto económico** por OT, versionado, que nunca toca `WorkOrderClosing`. Tiene dos capas: porciones en base sin IVA (quién soporta cada importe) y una obligación de deducible sin tratamiento fiscal (§4.5). Las facturas se generan por responsable desde el reparto. El flujo particular no cambia.
* **Restricción comercial del MVP (A):** solo los siniestros con deducible informado e igual a 0 se facturan y entregan de punta a punta. Con deducible mayor a 0 el reparto se confirma, pero no se emite ninguna factura de esa OT y **la OT no se entrega por el flujo habitual** (control explícito en la entrega, §7.1) hasta M10 y la respuesta de G1. Con deducible desconocido (nulo) el reparto no se confirma y la OT tampoco se entrega (mismo control).
* **Puede avanzar ya, sin supuestos fiscales:** aseguradoras, siniestros, documentos, autorizaciones, excepciones, reparto y facturación de las porciones con deducible 0. **Espera validación:** cómo se factura el deducible (G1), retenciones, anticipos y notas de crédito (G5, del que depende también la corrección de repartos facturados, P6).
* **Primeras respuestas (2026-10-28, §10.1):**
   * **G1:** con deducible se emiten dos facturas desde la OT del siniestro: a la aseguradora, por su parte **neta del deducible**; al dueño, por el deducible con un concepto propio. La modalidad puede variar por aseguradora y por póliza. Con eso M10 tiene una modalidad concreta que diseñar (§6.6), sujeta a precisiones (V15–V16) y a la confirmación escrita del contador (V21).
   * **G2:** se factura a quien paga; en siniestros de tercero, a la aseguradora del responsable.
   * **G3:** las aseguradoras retienen el 30 % del IVA y la factura a crédito se cancela con un recibo que descuenta la retención. Hoy no hay forma de registrarlo: entrega nueva **M12**.
   * **G5:** la corrección de una factura emitida es una nota de crédito. **P10 aprobada (2026-10-29):** se registra la nota de crédito emitida fuera del sistema; P6 se corrige en consecuencia (§5.7).
* **Primeros pasos recomendados:** la línea E (E0–E5) está completa (2026-10-28). Pedir las precisiones V15–V22 y las validaciones todavía abiertas (§10.1). Seguir con el spike de tenancy (T0) y M1. Después, el módulo desde M1 (tipo de cliente).

## 2. Hechos comprobados y referencias al código

### 2.1 Entorno, dependencias y documentos de referencia (Hecho)

| Tema | Hecho | Evidencia |
|---|---|---|
| Versiones | Laravel 13.38.0, Sanctum 4.3.3, spatie/laravel-permission 8.3.2, PHP `^8.3`, dompdf `^3.1`. | `php artisan --version`, `vendor/composer/installed.json`, `composer.json:9-14` |
| `composer.lock` | **Resuelto (P1, 2026-10-27):** se descartaron los cambios locales de parche. El lock vigente es el de `9ca9faf` (2026-10-24) y `composer install --dry-run` no tiene nada que instalar: `vendor/` coincide con el lock. | `git status`, `composer install --dry-run` |
| Suite de tests (línea base) | 374 tests y 5985 aserciones en verde, en 406 s, en la notebook de desarrollo. Es la línea base del criterio S13 (G). | `php artisan test` (2026-10-27) |
| Informes de referencia | Los archivos `Aseguradoras y siniestros en SyncTaller.md` y `Decisiones del módulo de aseguradoras.md` **no están en el repositorio**. Usé los dos informes publicados en esta sesión, que tienen el mismo contenido. | Búsqueda en el repositorio |
| Paquetes de tenancy (metadata) | `stancl/tenancy` v3.10.1 (2026-08-05) declara `illuminate/support ^10\|^11\|^12\|^13`; no hay v4 publicada. `spatie/laravel-multitenancy`: 4.2.1 (2026-09-22, `^11\|^12\|^13`), 4.2.2 (2026-10-19), 4.2.3 y 4.3.0 (2026-10-26); desde 4.2.2 exige PHP `^8.3` y `illuminate/support ^12\|^13`. La versión del spike se elige al iniciarlo (§3.13, P2). **[Pendiente]** no se revisó qué cambió en 4.2.2 y 4.2.3. | `repo.packagist.org/p2/*.json`, `composer show -a` (2026-10-27) |

> **[Incógnita]** Que un paquete declare compatibilidad con Laravel 13 en Packagist no lo hace compatible con este proyecto (Sanctum, Spatie Permission, el harness de tests con SQLite y Nginx con php-cgi). Hay que probarlo.

### 2.2 Código relevante para el diseño (Hecho)

| Componente | Hecho | Evidencia |
|---|---|---|
| Client (esquema vs validación) | En la tabla, `document_number` y `email` son `nullable`; `first_name`, `last_name` y `phone` son obligatorios. `StoreClientRequest` exige documento (5–20, único) y email (único **solo por validación**: no hay índice en la base). El nombre y el apellido aceptan solo letras y espacios (`/^[a-zA-Z\sñÑáéíóúÁÉÍÓÚ]+$/u`), así que "Seguros S.A." o "Mapfre 2" se rechazan. | Migración `000005:16-20`; `StoreClientRequest.php:18-46` |
| Baja de cliente | `ClientController::destroy` hace soft delete con sufijo y **no verifica si el cliente está en uso**. La lógica vive en el controller, no en un Service. | `ClientController.php:127-142` |
| Cierre económico | Guarda solo totales (venta, costo, margen). **No guarda el detalle por origen.** El detalle se recalcula desde los ítems y repuestos de la OT, que no se modifican después de completarla. | `WorkOrderClosingService.php:68-143`; `InvoiceService.php:241-285` |
| Líneas de factura | `invoice_items` tiene `morphs('source')` (no nulo) y `base_total` sin IVA. | Migración `000040:21-25` |
| `currentInvoice` | `HasOne` con `ofMany(max id)` sobre facturas vigentes. Lo usan `VehicleDeliveryService:168,191`, `VehicleHistoryService:77`, `WorkOrderController:172`, `ShowWorkOrderResource:68-79` (clave `invoice`) y `VehicleHistoryReceptionResource:79-84`. | `WorkOrder.php:89` |
| Decisión registrada (patrón reutilizable) | Los extras guardan `client_decision`, `decided_at`, `decided_by`, `decision_channel` (`ClientDecisionChannel`), `decision_contact` y `decision_notes`; ver `WorkOrderPartService::approve/reject`. | Migración `000051`; `WorkOrderPartService.php:90,113` |
| Autorización de permisos | No existe `app/Policies`. Los permisos se aplican con middleware `permission:*` por método; los roles se definen en `RolesAndPermissionsSeeder::workshopRoles()`. | `RolesAndPermissionsSeeder.php:413-523` |
| Auditoría | El trait `Auditable` registra eventos de modelo. `AuditEvent` tiene `created`, `updated`, `deleted`, `restored`, `login`, `login_failed`, `logout`, `permissions_synced` y `roles_synced`; no hay evento de descarga. | `Auditable.php`; `AuditEvent.php:7-15` |
| Almacenamiento | Disco `local` privado en `storage/app/private` con `'serve' => true`: Laravel registra `GET` y `PUT storage/{path}` con URL firmada (firma con la `APP_KEY`, sin permiso, taller ni auditoría). Ninguna parte de `app/` usa ese disco y la carpeta solo contiene `.gitignore`. Disco `public` con URL pública permanente (nombre aleatorio) para fotos de recepción, fotos de ítems de diagnóstico, firmas de entrega y branding. | `config/filesystems.php:33-45`; `php artisan route:list --path=storage`; `ReceptionPhotoController.php:56`; `DiagnosticItemPhotoController.php:65`; `VehicleDeliveryService.php:73` |
| Avisos al cliente | Los recordatorios de factura van a `$invoice->client` (el destinatario de la factura). Con `notifications_enabled = false` el aviso se registra `skipped`. El reenvío rechaza un aviso en `pending` (`CLIENT_NOTIFICATION_PENDING`, 409) y uno con avisos desactivados (`CLIENT_NOTIFICATIONS_DISABLED`). El saludo usa `first_name`: con una empresa queda vacío. | `NotificationReminderService.php:54-67`; `ClientNotificationService.php:69-94,161,176-189` |
| Búsquedas de cliente | Once puntos, en seis controllers, buscan al cliente por `first_name` o por `CONCAT(first_name,' ',last_name)`: búsquedas libres y los filtros `first_name` (clientes) y `client_first_name` (vehículos). Con `first_name` nulo, `CONCAT` devuelve `NULL`: una empresa no aparecería en ninguna búsqueda. La búsqueda del mecánico en `DiagnosticController` (`:96-107`) es otra entidad y no se cuenta. | `ClientController.php:40,49-50`; `VehicleController.php:59,95-97`; `BudgetController.php:77,82`; `WorkOrderController.php:80,85`; `ReceptionController.php:76`; `DiagnosticController.php:64,69` |
| Nombre del cliente armado a mano | Concatenan nombre y apellido: `InvoiceService:69` (`customer_name`), `DocumentPdfService:172`, `ReportService::clientName` (`:477-479`), `MaintenanceService:245`, `ReceptionResource:30` y el saludo de `ClientNotificationService:161`. Además, `VehicleHistoryController:53` arma `vehicle.client.full_name` en la respuesta del historial del vehículo; es una presentación del nombre, no una búsqueda, y no se cuenta entre los once puntos de búsqueda. | Archivos citados |
| Generadores de códigos | Seis generadores calculan `withTrashed()->max('id') + 1` sin bloqueo (`BUD-`, `OT-`, `COM-`, `REP-`, `SRV-`, `DIA-`). Los códigos tienen índice único: una colisión concurrente terminaría en 500. Ya pueden existir huecos, porque un alta fallida consume el autoincremental de MySQL. `REC-`, `ENT-` y `PAG-` ya usan `lockForUpdate`. | `BudgetService.php:375`, `WorkOrderService.php:476`, `PurchaseService.php:413`, `PartService.php:232`, `ServiceCatalogService.php:111`, `DiagnosticItemTemplateService.php:124`; migraciones `000017`, `000022`, `000026`, `000033`, `000054` |
| Consumo de repuestos | Solo los extras tienen tope en lo aprobado (`WORK_ORDER_PART_EXCEEDS_APPROVED`); una línea presupuestada puede consumir más de lo presupuestado (6.7 vigente). | `WorkOrderPartService.php:199-204` |
| Línea de factura y concepto ejecutado | `unit_price = round(base_unit_price × (100 + tasa) / 100, 0)` y `total = round(cantidad × unit_price) − descuento`; `base_total` se guarda aparte. El concepto ejecutado de un repuesto de catálogo es la `WorkOrderPart` (cantidad neta × precio), no el `WorkOrderItem`; los extras tienen `work_order_item_id = null`. | `InvoiceItem.php:51-64`; `InvoiceService.php:253,267-282`; `WorkOrderPart.php:108-125` |
| Entrega, historial y facturas | La ruta de entrega es `POST receptions/{reception}/delivery` (singular). El historial suma todas las facturas emitidas de las OT del vehículo y el timeline usa `currentInvoice`. El PDF de entrega ya lista todos los números de factura emitidos por OT. El listado de facturas filtra por `client_id` en el controller. | `routes/api.php:196`; `VehicleHistoryService.php:32-46,77`; `DocumentPdfService.php:139-147`; `InvoiceController.php:49-64` |
| Cola y scheduler | Cola `database` con `after_commit=false` global. El aviso se despacha con `->afterCommit()` y lleva solo el id (`SendClientNotification`, `$tries = 1`). Hay una sola tarea programada. | `config/queue.php:16,44`; `ClientNotificationService.php:195`; `SendClientNotification.php`; `routes/console.php:12` |
| Cache de permisos | Clave `spatie.permission.cache`, store `default`, 24 h. | `config/permission.php:179-200` |
| Sanctum | Tokens Bearer sin expiración; `stateful` = `localhost:5173`. | `config/sanctum.php:25,52` |
| Tests | `TestCase` siembra `RolesAndPermissionsSeeder` una vez por corrida; SQLite en archivo, cola `sync`, mail `array`, cache `array`. | `tests/TestCase.php`; `phpunit.xml:25-38` |
| Rutas | Grupo único `auth:sanctum` con `scopeBindings()`. | `routes/api.php:59` |

### 2.3 Contrato que consume el frontend (Hecho)

| Área | Lo que espera el frontend | Evidencia |
|---|---|---|
| Clientes | `ClientSummary` con `document_number`, `first_name`, `last_name`, `phone` y `email` como `string` (no nulos). `clientName()` concatena nombre y apellido; hay 33 usos de `first_name`/`clientName` en 18 archivos. | `synctaller-frontend/src/features/clients/api.ts:6-37` |
| Facturas | `InvoiceSummary` y `Invoice` con `work_order_id`, `client_id`, `customer_name` y `items[].source {type, id}`. Se crean con `POST /work-orders/{id}/invoice` (en singular). | `src/features/invoices/api.ts:12-133` |
| OT | `invoice?: {id, number, status, total} \| null` en singular, solo con `invoices.show`. Si es `null` y la OT está completada, la pantalla muestra el botón "Facturar". El historial del vehículo también muestra `workOrder.invoice`. | `src/features/work-orders/api.ts:123-124`; `src/features/invoices/WorkOrderInvoice.tsx:20-46`; `src/features/vehicle-history/VehicleDetailPage.tsx:241-246` |
| Imágenes | Fotos y firma se muestran con la URL pública que devuelve la API (`<img src>`), que no puede enviar la cabecera `Authorization`. | `src/components/ui/PhotoGallery.tsx`; `src/features/deliveries/DeliveryDetailPage.tsx` |
| Conexión | Una sola URL base (`VITE_API_URL`) y token Bearer. | `src/services/api.ts:34,48` |

### 2.4 Discrepancias nuevas (no resueltas, solo informadas)

| # | Discrepancia | Evidencia |
|---|---|---|
| D7 | `CLAUDE.md` 6.1 dice "email único"; la unicidad existe solo en la validación, no en la base. | Migración `000005:20` |
| D8 | Documento y email son opcionales en la base pero obligatorios en la API. | Migración `000005:16,20` vs `StoreClientRequest` |
| D9 | "Datos maestros en uso no se eliminan" (6.1) no incluye a los clientes, y la baja de cliente vive en el controller, no en un Service. | `ClientController.php:127` |
| D10 | El pedido cita dos informes `.md` que no están en el repositorio. | — |

## 3. Arquitectura multi-tenant (Propuesta)

```mermaid
flowchart LR
  FE["Frontend SPA<br/>taller1.synctaller.app"] -->|Host + Bearer| MW["EnsureJsonResponse<br/>IdentifyTenant<br/>auth:sanctum"]
  MW -->|busca dominio| C[("Base central<br/>tenants · registro de migraciones<br/>jobs · failed_jobs · cache")]
  MW -->|conecta| T1[("Base taller 1<br/>esquema actual completo")]
  MW -.-> T2[("Base taller 2")]
  W["Worker de cola"] -->|lee jobs con tenant_id| C
  W -->|restaura contexto| T1
  S["Scheduler"] -->|un job por taller activo| C
  ST["storage/app/tenants/{id}/…"] --- T1
```

Hay una base central (*landlord*) con el registro de talleres y la infraestructura compartida, y una base por taller con el esquema actual completo, sin cambios de columnas. El taller se identifica por el host antes de autenticar. Desde ese punto, la conexión por defecto, la cache, el almacenamiento y la configuración apuntan a ese taller.

### 3.1 Registro de talleres (base central)

| Tabla (propuesta) | Campos principales | Notas |
|---|---|---|
| `tenants` | `id` entero, `name` (etiqueta operativa), `domain` único, `database` único, `status` (`active\|suspended` en T2; `provisioning\|cancelled` se agregan en T5), `maintenance`, timestamps (TD3–TD5) | Solo datos técnicos: el nombre comercial, el branding y el IVA van en `system_settings` de cada taller. Las credenciales de base van en el `.env` o un gestor de secretos, nunca en la tabla. La fila no se borra: un job de un taller inexistente se perdería en silencio. |
| Registro de migraciones | `tenant_id`, `status`, `error`, fechas | Una fila por ejecución y taller: permite repetir solo los que fallaron. |
| `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks` | Como hoy. El taller viaja en el `Context` de Laravel | Una sola cola central: un pool de workers atiende a todos los talleres. |
| `platform_users`, `platform_audit_logs` | Operadores de la plataforma, con su propio guard | Separados de los usuarios de cada taller. |
| `insurer_directory` (posterior) | Razón social y RUC de referencia | Fuera del MVP. Cada taller tendría una referencia opcional, sin clave foránea entre bases. |

### 3.2 Resolución del taller antes de autenticar

* **Producción y local:** por `Host`, en `tenants.domain` (TD3).
* **Sin cabecera `X-Tenant`** (TD8): los tests y el entorno local usan hosts reales, para que exista un solo camino de identificación.
* **Orden:** buscar el taller, revisar su estado sin tocar su base, revisar mantenimiento, activar y comprobar que su base responde.
* Middleware nuevo `IdentifyTenant`: va **después** de `EnsureJsonResponse` y **antes** de `auth:sanctum`, en todas las rutas `api/*`. Eso incluye las públicas `POST login` y `GET branding`.
* Respuestas propuestas, con el contrato JSON actual:
   * `404 TENANT_NOT_FOUND`: dominio desconocido o taller cancelado (TD11);
   * `403 TENANT_SUSPENDED`: taller suspendido;
   * `503 TENANT_UNAVAILABLE`: la base no responde (sin detalles técnicos);
   * `503 TENANT_MAINTENANCE`: migración en curso.
* Frontend: `VITE_API_URL` se arma desde el host del SPA (por ejemplo `https://{slug}.api…`) o se usa la misma URL con proxy. Implica un cambio de configuración en el frontend, no de código de negocio.

### 3.3 Conexión dinámica y aislamiento

* Dos conexiones: `central` (fija) y `tenant` (plantilla). Al identificar el taller se fija `database.connections.tenant.database`, se hace `DB::purge('tenant')` y la conexión por defecto pasa a ser `tenant`.
* Los modelos actuales usan la conexión por defecto, así que **no cambian**. Los modelos de plataforma declaran `$connection = 'central'`.
* Las reglas `exists:`/`unique:`, el SQL crudo y los bindings resuelven contra la base del taller sin tocar las ~100 reglas.
* **Fallo cerrado (TD10):** en producción `DB_DATABASE` va vacío. Sin taller activo, una consulta falla en vez de leer datos de un taller. Desde T3, paso 5 (historial 2.97), ni el scheduler ni el worker consultan la conexión por defecto sin taller, y `TenantRuntime::ensureReady()` sin taller activo lanza una excepción. El `.env` de desarrollo conserva su base.
* **Conexión persistente solo en la central (TD9):** `PDO::ATTR_PERSISTENT` elimina la sobrecarga medida (historial 2.80). Nunca en las bases de taller.
* **Dos fases:** cambiar de taller, sin entrada ni salida, y preparar el taller, que comprueba la conexión y aplica `system_settings`. Solo lo segundo puede fallar. Una tarea de cambio que consulte la base haría fallar el job antes de su middleware.
* Nginx con php-cgi atiende un proceso por request, sin estado compartido. El riesgo de que el contexto de un taller quede pegado aparece solo en los **workers de cola** (proceso largo): ver 3.5.

### 3.4 Autenticación Sanctum

* Los tokens siguen en `personal_access_tokens` de **cada base de taller** (no cambia el esquema).
* Un token del taller A presentado en el host del taller B no existe en B y responde `401 UNAUTHENTICATED`. Aunque coincida el id, el hash no.
* `users.email` sigue siendo único dentro de cada taller. La misma persona en dos talleres tiene dos cuentas en el MVP. Una identidad central (SSO) queda para después.
* `stateful` (cookies) no se usa en el flujo Bearer actual. Se mantiene, pero no se amplía a dominios de taller.

### 3.5 Colas, jobs y scheduler

* **Despacho:** todo job lleva `tenant_id` en su payload, que se agrega automáticamente al despachar en contexto de taller.
* **Ejecución:** un middleware de job restaura el taller antes de `handle` y lo **limpia después**: conexión, cache, configuración del taller, registrador de permisos y mailer.
* **`SendClientNotification`:** recibe un id entero, no un modelo serializado, así que es compatible. Si la base del taller no está disponible, un middleware de job lo libera con espera antes de `handle`, para que el aviso no quede `failed` por un problema de infraestructura. Reemplaza `$tries = 1` por `retryUntil` de 6 horas (TD7) con `maxExceptions = 1`: un error dentro de `handle` sigue sin reintentarse, porque reintentarlo podría duplicar el email.
* **`afterCommit()`:** sigue funcionando porque la transacción ocurre en la conexión `tenant`, que en ese momento es la conexión por defecto.
* **Scheduler:** `notifications:send-reminders` pasa a despachar **un job por taller activo**, para que la falla de un taller no detenga a los demás. La hora es por taller, como en T1: cada minuto se recorren los talleres activos (TD6). La hora no es global, y la falla de un taller se registra y no frena al resto. Si a su hora no se pudo, porque el taller estaba en mantenimiento, suspendido o con la base caída, o el servidor estaba apagado, los recordatorios se despachan en cuanto se puede ese día (decisión del usuario, historial 2.97).
* **Taller suspendido (P9):** el scheduler no despacha sus jobs. Un job de aviso al cliente descartado por la suspensión deja el aviso en `failed` con el motivo `Taller suspendido`, **nunca en `pending`**: el reenvío rechaza los avisos `pending` (`CLIENT_NOTIFICATION_PENDING`) y el aviso quedaría sin reenvío posible. Después de reactivar el taller se puede reenviar con las reglas vigentes. No cambia ninguna otra regla de avisos.
* **Estado (T3, paso 4, 2026-11-26; historial 2.96):** implementado el despacho (el id viaja en el Context de Laravel y despachar un job del taller sin taller activo falla en ese momento), la ejecución (middleware `PrepareTenant`: libera con espera si el taller está en mantenimiento o su base no responde, y descarta si está suspendido), `SendClientNotification` y la cola, sus fallidos y la cache en la central. La limpieza cubre conexión, cache, permisos (también los cargados en memoria) y configuración; el mailer no necesita limpieza porque el remitente va en el `Envelope` de cada mail (6.32). **T3, paso 5 (2026-11-26; historial 2.97):** `notifications:send-reminders` despacha un job por taller (`SendTenantReminders`), y el scheduler lo corre cada minuto con `--due`, que compara la hora de cada taller y despacha una vez por día. T3 queda completo.

### 3.6 Cache, permisos Spatie y configuración

* **Prefijo de cache por taller** (`tenant:{id}:`). La clave `spatie.permission.cache` queda aislada por el prefijo **solo si el registro de Spatie vuelve a tomar la cache**: se instancia al arrancar, antes de identificar el taller. Una tarea de cambio llama a `initializeCache()` en todo contexto. **No usar `forgetCachedPermissions()`**: borra la cache y suma unos 140 ms por request. Las claves de infraestructura (`illuminate:queue:restart`, `job-exceptions:*`, mutex del scheduler) van sin prefijo.
* **Spatie:** `teams` sigue en `false`, porque cada base tiene sus propios roles. `RolesAndPermissionsSeeder` ya es idempotente y corre al crear el taller y en cada despliegue.
* **Configuración por taller:** `company.*` (razón social, RUC, dirección…), `invoice.default_tax_rate`, el remitente de email y `notifications.*` pasan del `.env` a `system_settings` y se aplican con `config()->set` al identificar el taller. El `.env` queda como valor por defecto. Es la entrega T1.

### 3.7 Almacenamiento por taller

* **Privado (E):** un disco **dedicado** (propuesto `tenant_private`) con `'serve' => false` y raíz por taller (`storage/app/tenants/{tenant_id}/private/…`), para documentos de siniestros y adjuntos futuros. Nunca `temporaryUrl` ni URL firmada: la firma no conoce el permiso, el taller ni la auditoría. Solo se descarga a través de un controller con permiso (requisitos en §8).
* **Disco `local` actual:** no se modifica ni se usa para el módulo. Mantiene `'serve' => true` sin uso en la aplicación; su revisión queda como deuda técnica para el handoff, sin desactivarlo en esta etapa.
* **Público:** `storage/app/public/tenants/{tenant_id}/…`, para logo y favicon, y para las fotos y firmas actuales hasta su migración (P8). **No se agregan nuevos tipos de archivo al disco `public`**, salvo los recursos de branding que deben ser públicos.
* El módulo no arma rutas a mano: usa un helper de rutas por taller desde la primera entrega (M4). Así la infraestructura (T4) cambia solo la raíz.
* **[Riesgo]** **Deuda de seguridad (P8):** las fotos de recepción, las fotos de ítems de diagnóstico y las firmas de entrega tienen URL pública permanente (nombre aleatorio, sin permiso ni auditoría; una URL filtrada no se puede revocar). Se migran a almacenamiento privado en una **tarea independiente después de T4**, coordinando archivos, contrato de la API y frontend (`<img>` no envía el token, así que el frontend necesitaría descargar con `fetch` y mostrar un `blob:`), para no mover los archivos dos veces. Prioridad: primero la firma, después las fotos. **Debe estar resuelta antes del primer taller comercial:** mientras siga abierta, el requisito de seguridad del lanzamiento no se considera cumplido. Hasta entonces, fotos, firmas y branding funcionan como hoy.

### 3.8 Migraciones y versiones

* **Ubicación:** las migraciones de taller siguen en `database/migrations` (sin mover archivos). Las centrales van en `database/migrations/central`.
* **Comando de taller** (propuesto `tenants:migrate`): es propio aunque el paquete ofrezca `--continue-on-error`. Recorre los talleres con un lock por taller, registra cada ejecución y permite repetir solo los fallidos (`--failed`). Si un taller falla, queda en mantenimiento (`503 TENANT_MAINTENANCE`), los demás continúan y el comando termina con código 1.
* **Regla de despliegue:** migraciones compatibles hacia atrás (agregar primero, quitar en un despliegue posterior). Se migra y después se publica el código.
* La regla vigente "las migraciones no llaman a código de la aplicación" se mantiene.

### 3.9 Ciclo de vida, backups y restauración

| Operación | Pasos |
|---|---|
| Alta | `provisioning` → crear base → migraciones → `RolesAndPermissionsSeeder` → administrador inicial → `system_settings` → `active`. Cada paso es idempotente; si falla sigue en `provisioning`, con el error registrado, y se puede limpiar. |
| Suspensión (P9) | `suspended`: **bloqueo total y reversible**. Todas las rutas del dominio del taller, incluidas las públicas (`POST login`, `GET branding`), responden `403 TENANT_SUSPENDED`. El scheduler lo salta y los jobs pendientes se descartan con registro (avisos en `failed`, §3.5). No se borran datos ni se revocan tokens: al reactivar, las sesiones existentes vuelven a funcionar. Mientras está suspendido, el taller puede **pedir una exportación** de sus datos y documentos, que hace la plataforma con un **procedimiento operativo** (no es una funcionalidad de la app). Decisión comercial del 2026-11-26 (historial 2.94, revisión de V14): se mantiene el bloqueo total, sin etapas de aviso, gracia ni solo lectura y sin modos según el motivo; el taller suspendido no ingresa. La parte legal sobre datos personales la respondió un asesor legal el 2026-12-11 (§10.1, historial 2.142): el bloqueo y la conservación de 5 años se mantienen, y el runbook suma los pedidos de los titulares de datos y las brechas de seguridad. |
| Baja | `cancelled` (estado final, con la fecha en `tenants.cancelled_at`; T5, paso 4, historial 2.104): se entrega la exportación completa (JSON/CSV y archivos) y la plataforma **conserva la base 5 años** (G10); después se borra la base y la fila queda `cancelled`. El taller dado de baja no ingresa; durante esos 5 años puede pedir una exportación asistida (historial 2.94). |
| Backup | Por taller (`mysqldump` de su base y su directorio en `storage`) más la central. Hay que fijar retención y probar la restauración periódicamente. |
| Restauración | Se restaura en una base con otro nombre, se verifica y se cambia `tenants.database` (cambio atómico de puntero). No afecta a los demás talleres. |

### 3.10 Migración de la instalación actual como primer taller

1. Vaciar la cola (`queue:work --stop-when-empty`) y hacer backup completo.
2. Crear la base central y migrarla.
3. Registrar el taller #1 con `database = synctaller`: **la base actual no se toca ni se renombra**.
4. Pasar los archivos a `tenants/{id}/`, o configurar para el taller #1 la raíz anterior para no mover nada en el primer paso.
5. Copiar `company.*` del `.env` a `system_settings` del taller #1 (T1).
6. Vuelta atrás: como la base del taller no cambia, alcanza con volver a la versión anterior del código.

### 3.11 Errores y recuperación

* Si falla la conexión a la base del taller, la API responde `503 TENANT_UNAVAILABLE`. Se registra el detalle en el log central, nunca en la respuesta. No hay fallback a otra base.
* Un worker que no logra conectar libera el job con espera (30 s, 2, 5 y 15 min) hasta `retryUntil`. Al vencer, queda en `failed_jobs` y se recupera con `queue:retry`.
* Healthcheck por taller (conexión y versión de esquema) para el monitoreo.

### 3.12 Pruebas de aislamiento

* **Suite actual sin cambios:** `TestCase` arranca en contexto de un taller de prueba (SQLite en archivo, como hoy). Los 374 tests no deberían notar el cambio.
* **Suite nueva `tests/Feature/Tenancy`** con dos talleres (dos archivos SQLite), que verifica:
   * token de A en el host de B → 401;
   * un id que existe en A responde 404 en B;
   * las reglas `exists` no ven datos de otro taller;
   * un job despachado en A corre en A y deja el contexto limpio;
   * la cache y los permisos no se cruzan;
   * el almacenamiento escribe bajo la raíz del taller;
   * taller suspendido → 403 `TENANT_SUSPENDED`, también en login y branding; dominio desconocido → 404; base caída → 503 sin detalles;
   * un aviso en cola al suspender queda `failed` con motivo `Taller suspendido` y se puede reenviar después de reactivar;
   * el scheduler despacha un job por taller activo.

### 3.13 Paquete o solución propia

| Opción | A favor | En contra y riesgos |
|---|---|---|
| **`spatie/laravel-multitenancy` 4.2.x** (primer candidato del spike, P2) | Pequeño y explícito: según su documentación, identifica por dominio, cambia de base, pone prefijo a la cache, tiene colas que conocen el taller y comandos por taller. Es del mismo autor que la librería de permisos que ya usamos. | Lo que no cubra (storage, configuración, scheduler) se escribe a mano. La 4.3.0 es demasiado reciente. Compatibilidad real sin probar. |
| `stancl/tenancy` 3.10.1 | Muy completo: bootstrappers de base, cache, filesystem y colas; comandos `tenants:*`. | Más "magia": el bootstrapper de filesystem cambia `storage_path` y afecta al disco `public` y a los enlaces simbólicos; más superficie que verificar. Sin v4 estable. |
| Solución propia | Sin dependencia; control total (middleware, job middleware, comando de migración, helper de storage). | Más código propio que mantener, y es justo el código donde un error causa fugas entre talleres. |

#### Condiciones del spike T0 (P2, aprobadas)

1. **Rama descartable** que no se mergea; `main` no se modifica. Primer candidato: `spatie/laravel-multitenancy`.
2. **Selección de versión:** no se fija 4.2.1 de antemano. Al empezar se revisan el changelog y las notas de las versiones disponibles, en especial lo relativo a Laravel 13, PHP 8.3, conexiones, cache, colas y migraciones. Se elige preferentemente el último parche de la rama 4.2 con **al menos dos semanas publicado**; uno más reciente solo si el changelog muestra una corrección relevante de seguridad o compatibilidad. La versión exacta y su justificación se registran **antes** de instalarla.
3. **Versión fija** durante toda la evaluación. Cambiarla exige documentar el motivo y consultar antes.
4. **Evaluación:** todos los criterios S1–S13 y los umbrales de G; suite completa y pruebas de aislamiento entre talleres; informe con resultados, limitaciones y desviaciones.
5. **Criterios críticos:** si falla S1, S2, S4, S5 o S7, se detiene la evaluación y se presentan los resultados. **No se pasa automáticamente** a `stancl/tenancy` ni a una solución propia: la siguiente alternativa requiere una decisión explícita.
6. **La dependencia no queda aprobada** por el spike. Adoptarla en el producto o en `main` es una decisión aparte, tomada con el informe.
7. **Acoplamiento:** si se adopta, su uso se concentra en pocos puntos (middleware, tareas de cambio de taller, helper de storage), sin dispersar sus APIs por modelos, controllers ni services de negocio. El almacenamiento respeta E.

#### Criterios S1–S13

| # | Debe demostrar |
|---|---|
| S1 | Composer lo resuelve sin cambiar `laravel/framework`, `laravel/sanctum` ni `spatie/laravel-permission`. Se informa el diff del lock y las dependencias transitivas |
| S2 | La suite actual (374 tests) pasa con el paquete instalado y un taller activo en `TestCase` |
| S3 | Identificación por host: A usa la base A. Host desconocido → `404 TENANT_NOT_FOUND` con el contrato JSON (con `EnsureJsonResponse` primero) |
| S4 | Token de A en el host de B → 401. Login en B con credenciales de A → rechazado |
| S5 | `exists:`/`unique:`, el binding con `scopeBindings` y el SQL crudo de `ReportService` ven solo la base actual |
| S6 | Si los modelos actuales funcionan con la conexión por defecto o necesitan el trait del paquete. Se informa la lista de archivos a tocar |
| S7 | Colas: un job despachado con `afterCommit` en A corre en A. Un worker alterna A/B/A sin cruces de base, configuración, cache ni permisos |
| S8 | Base del taller caída: el job se libera sin consumir el intento de `SendClientNotification` (`$tries = 1`), y la API responde `503` sin detalles |
| S9 | Cache y Spatie: cambiar permisos en A no afecta a B |
| S10 | Migraciones por taller: una falla en un taller no detiene a los demás. Las migraciones centrales van separadas |
| S11 | Scheduler: `notifications:send-reminders` corre por taller |
| S12 | Qué no cubre el paquete (storage, configuración del taller) y cuánto código propio hace falta |
| S13 | Sobrecarga por request en Nginx con php-cgi y aumento del tiempo de la suite, medidos con los umbrales de G (abajo) |

#### Umbrales de rendimiento para S13 (G, aprobados)

| Medida | Umbral | Cómo se mide |
|---|---|---|
| Línea base | — | **Antes** de instalar el paquete, en la notebook de desarrollo, con la configuración existente de Nginx y php-cgi |
| Sobrecarga por request | p95 de la sobrecarga ≤ el mayor entre **15 ms** y el **10 %** de la latencia de la línea base | `GET /api/me`, el listado de OT, el detalle de una OT y un reporte, con requests autenticados |
| Endpoints públicos | p95 de la sobrecarga ≤ **15 ms** | Endpoints públicos representativos (`POST /api/login`, `GET /api/branding`) |
| Tiempo de la suite | ≤ **+20 %** sobre la línea base de 406 s (límite inicial: **487,2 s**) | `php artisan test` completo, repetido en condiciones comparables |

* **Método:** las mismas solicitudes antes y después, en condiciones equivalentes y con suficientes muestras. Se informan p50 y p95 cuando la herramienta lo permita, los resultados de cada endpoint y un resumen. La cantidad de solicitudes y la herramienta se definen dentro del spike, **sin agregar dependencias al proyecto**.
* **Superar un umbral no descarta el paquete:** obliga a investigar la causa y evaluar una mitigación. Si se propone una, se vuelve a medir y se documenta su impacto en rendimiento, complejidad y mantenimiento antes de recomendar.
* **El rendimiento no sustituye a la seguridad:** un fallo crítico de aislamiento (S1, S2, S4, S5 o S7) sigue siendo motivo para no recomendar el paquete, sea cual sea su rendimiento.
* El informe aclara que la medición local compara el antes y el después, pero **no garantiza el rendimiento en producción**.

> **Entregable del spike:** un informe con la tabla S1–S13 completa (cumple / no cumple, con evidencia), la versión elegida y su justificación, y las mediciones de S13. Si falla S1, S2, S4, S5 o S7, no se recomienda el paquete. `stancl/tenancy` 3.10.1 y la solución propia quedan como alternativas, sin autorización para evaluarlas ni implementarlas automáticamente. Instalar cualquier paquete en `main` requiere tu aprobación previa.

## 4. Modelo de entidades y relaciones (Propuesta)

Todo lo de esta sección vive en la base de cada taller. Las entidades existentes conservan sus columnas; las nuevas son propuestas.

```mermaid
erDiagram
  CLIENT ||--o{ VEHICLE : "es dueño (existente)"
  CLIENT ||--o{ RECEPTION : "cliente (existente)"
  CLIENT ||--o| INSURER : "contraparte de facturación"
  INSURER ||--o{ INSURER_CONTACT : tiene
  INSURER ||--o{ CLAIM : gestiona
  RECEPTION ||--o| CLAIM : "1:1 en el MVP"
  CLAIM ||--o{ CLAIM_DOCUMENT : adjunta
  RECEPTION ||--o{ BUDGET : "existente"
  BUDGET ||--o{ BUDGET_ITEM : "existente (+responsibility)"
  BUDGET ||--o{ BUDGET_CLIENT_ACCEPTANCE : "historial"
  BUDGET ||--o{ INSURER_AUTHORIZATION : "versiones"
  INSURER_AUTHORIZATION ||--o{ INSURER_AUTHORIZATION_ITEM : "por línea"
  BUDGET_ITEM ||--o{ INSURER_AUTHORIZATION_ITEM : "autoriza"
  BUDGET ||--o| WORK_ORDER : "existente"
  WORK_ORDER ||--o| WORK_ORDER_CLOSING : "existente, inmutable"
  WORK_ORDER ||--o{ ALLOCATION : "versiones"
  CLAIM ||--o{ ALLOCATION : "deducible compartido"
  ALLOCATION ||--o{ ALLOCATION_LINE : "porciones"
  ALLOCATION_LINE }o--o| CLIENT : "responsable (nulo = taller)"
  WORK_ORDER ||--o{ INVOICE : "existente"
  INVOICE ||--o{ INVOICE_ITEM : "existente"
  ALLOCATION_LINE ||--o{ INVOICE_ITEM : "factura"
  INVOICE ||--o{ PAYMENT : "existente"
  INTERNAL_EXCEPTION }o--|| WORK_ORDER : "habilita (polimórfico)"
```

**Cómo se lee:**

* El **cliente** sigue siendo el dueño del vehículo y de la recepción.
* Una **aseguradora** es un cliente de tipo empresa con datos propios y sus siniestros.
* El **siniestro** cuelga de la recepción.
* Las **autorizaciones** cuelgan de cada presupuesto, línea por línea.
* El **reparto** cuelga de la OT y divide cada importe ejecutado en porciones: aseguradora, dueño o taller (absorción). Además registra la parte del deducible del siniestro que le toca, fuera de esas porciones.
* Cada **línea de factura** apunta a la porción del reparto que factura.

Cierre, factura y pago conservan su modelo.

### 4.1 Clientes

| Cambio en `clients` | Detalle | Compatibilidad |
|---|---|---|
| `kind` (nuevo, enum `ClientKind`: `person\|company`) | Default `person`. Los registros existentes quedan `person` sin migrar datos. | Aditivo |
| `business_name` (nuevo, nulo) | Obligatorio si es `company`; prohibido si es `person`. | Aditivo |
| `first_name`, `last_name` → `nullable` | Obligatorios si es `person` (con la regex actual); prohibidos si es `company`. | Cambio de columna no destructivo. Las personas siguen igual. **El frontend debe aceptar `null` solo para empresas.** |
| `display_name` (calculado, no columna) | Persona: `trim(first_name + ' ' + last_name)` (igual que hoy). Empresa: `business_name`. | Para personas el texto es idéntico al actual |
| `document_number` | Se mantiene único: CI para personas, RUC para empresas. Desde el 2026-12-07 se valida el dígito verificador de todo documento con forma de RUC (V10, reglas 6.1, historial 2.140). | Sin cambios |
| `address` (nuevo, nulo) | Hoy el cliente no tiene dirección; la factura la toma como texto editable. **[Incógnita]** ¿Es obligatoria en la factura a una empresa? Se propone como opcional. | Aditivo |

* **Cambio de tipo:** solo si el cliente no tiene recepciones ni facturas (propuesto `CLIENT_KIND_NOT_EDITABLE`, 422). Las facturas ya emitidas copian `customer_name`, así que tampoco se alterarían.
* **Validación de empresa:** `business_name` con la misma regex que `customer_name` de la factura (`/^[\pL\pN\s.,\-&()']+$/u`, `UpdateInvoiceRequest.php:25`). Email y teléfono, como hoy.
* **Baja:** un cliente vinculado a una aseguradora no se elimina (propuesto `CLIENT_LINKED_TO_INSURER`, 409). Propongo pasar esa regla a un Service, sin cambiar el resto de la baja actual (D9).
* **Uso de `display_name` (P3):** reemplaza las concatenaciones manuales del nombre **del cliente** identificadas en §2.2: factura (`InvoiceService::generate`, `:69`), PDF, reportes (`ReportService::clientName`), mantenimiento, recepciones, el saludo de los avisos y el historial del vehículo (`VehicleHistoryController` usa `Client.display_name` para `vehicle.client.full_name`; la clave no cambia). No se tocan los nombres de usuarios ni de mecánicos. Para personas la salida no cambia; para empresas se muestra `business_name`.
* **Búsquedas (P3):** las búsquedas de cliente de `ClientController`, `VehicleController`, `BudgetController`, `WorkOrderController`, `ReceptionController` y `DiagnosticController` (los once puntos de §2.2) se amplían a `business_name`. Se mantienen los parámetros existentes, con sus nombres y contratos, y la estructura de las respuestas; la búsqueda actual por nombre y apellido sigue funcionando igual. La búsqueda del mecánico en `DiagnosticController` no cambia.
* **Habilitación (P3):** no se crean clientes empresa en producción hasta que el frontend admita `null` en `first_name`/`last_name` y presente el nombre con `display_name`. Los cambios se coordinan entre los dos repositorios.
* **Compatibilidad (P3):** los datos existentes y el contrato de los clientes particulares no cambian. La aprobación de P3 no aprueba el resto de M1: la validación del RUC y los requisitos fiscales de la factura a empresas siguen pendientes (§10.1).

### 4.2 Aseguradoras

| Tabla (propuesta) | Campos | Reglas |
|---|---|---|
| `insurers` | `client_id` (único, FK a un cliente `company`), `code` `ASE-000001`, `status` (`active\|inactive`), `payment_term_days` (nulo), `deductible_billing_mode` (nulo; modalidad **por defecto** de sus siniestros, ver §6.6), `notes`, `created_by`, timestamps, soft delete | Razón social, RUC, email y teléfono se leen del `Client`: **no se duplican**. Con siniestros no se elimina (`INSURER_IN_USE`, 409): se desactiva. Inactiva: no admite siniestros nuevos (`INSURER_INACTIVE`, 422). `Auditable`. |
| `insurer_contacts` | `insurer_id`, `name`, `role` (`claims\|billing\|adjuster_coordination\|other`), `phone`, `email`, `is_primary`, `notes` | Contactos operativos. Un solo principal por aseguradora. `Auditable`. |

* **Alta:** se envía `client_id` de un cliente `company` existente, **o** los datos del cliente para crear los dos registros en una transacción. Se exige uno de los dos, no ambos.
* **Errores:** cliente persona → `INSURER_CLIENT_NOT_COMPANY` (422); cliente ya vinculado → `INSURER_CLIENT_ALREADY_LINKED` (409).
* **Activar y desactivar:** mismo patrón que el catálogo de ítems de diagnóstico (6.3). Repetir la transición → `INSURER_INVALID_STATUS_TRANSITION` (422).
* **Avisos automáticos (D):** el cliente vinculado a una aseguradora queda con `notifications_enabled = false`, tanto si se crea en el alta como si se vincula un cliente existente (el cambio queda auditado por `Client`). El taller puede activarlos manualmente desde la ficha del cliente. Es una medida prudencial, no una prohibición. Los avisos del dueño no cambian, y una factura a nombre de la aseguradora nunca genera un recordatorio al dueño. Plantillas para aseguradoras, contacto de facturación y preferencias por tipo de aviso quedan para M11. **[Pendiente]** antes de implementar, verificar el impacto de desactivar la preferencia global cuando el cliente vinculado ya se usa en otros flujos (recepciones o vehículos propios, sus facturas, mantenimiento).

### 4.3 Siniestros y documentos

| Tabla (propuesta) | Campos |
|---|---|
| `claims` | • **Identificación:** `code` `SIN-000001`, `reception_id` (único), `insurer_id`, `claim_number` (nulo al abrir), `policy_number` (nulo).<br>• **Hecho:** `claim_type` (`own\|third_party`), `loss_date`, `loss_description`.<br>• **Asegurado:** `insured_client_id` (nulo; si el asegurado ya es cliente), `insured_name`, `insured_document`, `insured_phone`, `insured_email`.<br>• **Perito:** `adjuster_name`, `adjuster_phone`, `adjuster_email`, `inspection_scheduled_at`, `inspected_at`.<br>• **Deducible:** `deductible_amount` decimal(14,2) (nulo = desconocido; 0 = sin deducible) y `deductible_billing_mode` (nulo; se copia de la aseguradora al abrir el siniestro y se puede cambiar según la póliza, versión 3, §6.6).<br>• **Estado:** `coverage_notes`, `status`, `closed_at`, `cancelled_at`, `cancelled_by`, `cancellation_reason`, `created_by`, timestamps. |
| `claim_documents` | • **Vínculo:** `claim_id`, `insurer_authorization_id` (nulo).<br>• **Clasificación:** `type` (`loss_report\|policy\|adjuster_report\|authorization\|photo\|other`).<br>• **Archivo:** `original_name`, `path` (privado), `mime`, `size`, `sha256`.<br>• **Registro:** `notes`, `uploaded_by`, timestamps; soft delete con `deleted_by` y `deletion_reason`. |

* **Un siniestro por recepción (MVP).** Ampliarlo después: si un siniestro pasa a abarcar varias recepciones (por ejemplo, el vehículo vuelve por un complementario), se crea un pivote `claim_receptions` copiando `claims.reception_id`. Es una migración aditiva, sin borrar la columna en el mismo despliegue.
* **Número de siniestro:** único por aseguradora entre siniestros no cancelados, cuando está informado (`CLAIM_NUMBER_DUPLICATE`, 409).
* **Siniestro de tercero:** la aseguradora es la del otro conductor y el asegurado son datos de esa persona. El cliente de la recepción sigue siendo el dueño.
* **Documentos:**
   * En el disco privado dedicado de §3.7 (E), en `tenants/{id}/private/claims/{claim}/{uuid}.{ext}`: el nombre interno lo genera el servidor; el nombre original va solo en los metadatos.
   * Se validan la extensión, el tipo MIME real y el tamaño. Se admiten PDF, JPG, PNG y WEBP; **SVG y HTML quedan excluidos**. Límite **provisorio de 10 MB** por archivo, a validar con talleres. Se guarda el `sha256`.
   * Descarga solo por `GET …/download` con permiso, usando el trait `FileResponse` existente. Sin URL pública, `temporaryUrl` ni descarga directa. Requisitos completos en §8.
   * Un documento vinculado a una autorización registrada no se elimina (`CLAIM_DOCUMENT_IN_USE`, 409).
   * **[Riesgo]** El análisis antivirus queda fuera del alcance actual y se documenta como riesgo técnico pendiente. La validación de tipo y tamaño **no sustituye** un antivirus.
* **Auditoría de acceso:** cada descarga se registra con `AuditLogger::record` y un evento nuevo (propuesto `AuditEvent::DOWNLOADED`), porque son datos personales y pólizas.
* **Relaciones entre talleres:** con una base por taller, las claves foráneas y las reglas `exists` ya impiden relaciones cruzadas. No hace falta validación adicional; la suite de aislamiento (3.12) lo comprueba.

### 4.4 Aceptación del cliente, autorización y excepción

| Tabla (propuesta) | Campos | Notas |
|---|---|---|
| `budget_client_acceptances` | `budget_id`, `kind` (`approval\|rejection\|re_acceptance`), `decided_by` (usuario que registra), `decided_at`, `channel` (`ClientDecisionChannel`, reutilizado), `contact`, `notes`, `insurer_authorization_id` (nulo; versión de la autorización vigente al aceptar), `owner_amount` (base sin IVA a cargo del dueño, **calculada por el sistema**, ver §6.2), `deductible_amount` (deducible del siniestro vigente al aceptar) | Evidencia de cada aceptación (B): importe, usuario, fecha y hora, canal, presupuesto aceptado y versión de la autorización. Sin autorización todavía, `insurer_authorization_id` queda nulo y `owner_amount` cubre solo los ítems del dueño. La re-aceptación es una fila nueva (`re_acceptance`); las anteriores no se modifican. Historial: `reopen` borra `budgets.approved_at` (regla vigente) pero estas filas quedan. `budgets.approved_at` se mantiene por compatibilidad. |
| `budget_items.responsibility` (nuevo, enum `owner\|insurer`, default `owner`) | Qué se le pide a la aseguradora. Editable solo en borrador (regla vigente). `insurer` se permite solo si la recepción tiene siniestro abierto. | Aditivo. Sin siniestro, siempre `owner`. |
| `insurer_authorizations` | `budget_id`, `claim_id`, `version` (por presupuesto), `status` (`current\|superseded\|invalidated`), `result` (`full\|partial\|rejected`, **calculado** a partir de las líneas), `authorization_number`, `decided_at` (fecha de la aseguradora), `channel`, `adjuster_name`, `authorized_total` (base sin IVA), `notes`, `registered_by`, `superseded_by_id`, `superseded_at`, `invalidated_at`, `invalidation_reason` | Inmutable salvo los campos de sustitución o invalidación (patrón de `Invoice::booted`; `INSURER_AUTHORIZATION_IMMUTABLE`, 409). `Auditable`. |
| `insurer_authorization_items` | `insurer_authorization_id`, `budget_item_id` (del **mismo** presupuesto), `decision` (`authorized\|partial\|not_covered`), `authorized_quantity`, `authorized_unit_price`, `authorized_total`, `notes` | Totales con BCMath (`Decimal::round`). Tope por línea (P7): `authorized_total` ≤ `budget_items.total` y `authorized_quantity` ≤ `budget_items.quantity` (§5.3). |
| `internal_exceptions` | `type` (`start_without_authorization\|workshop_absorption`), `subject_type`/`subject_id` (presupuesto, OT o reparto), `amount` (nulo; obligatorio en absorción), `reason` (obligatorio, mínimo 10 caracteres), `granted_by`, `granted_at`, `consumed_at`, `consumed_by_type`/`consumed_by_id` (la operación que habilitó) | Inmutable. Permiso específico (§8). Una excepción habilita una operación concreta. **Ninguna excepción aumenta lo asignado o facturado a la aseguradora por encima de su autorización (C), ni el importe cobrable al dueño (B).** `start_without_authorization` solo habilita crear la OT sin autorización previa: no sustituye la autorización ni habilita importes. `workshop_absorption` solo reemplaza porciones del dueño por porciones del taller, con permiso, motivo y trazabilidad. |

### 4.5 Reparto económico

| Tabla (propuesta) | Campos |
|---|---|
| `work_order_allocations` | `work_order_id`, `work_order_closing_id`, `claim_id`, `version`, `status` (`draft\|confirmed\|superseded`), `sale_total` (copia de control del cierre), `deductible_amount` (capa B: parte del deducible del siniestro asignada a esta OT, en guaraníes, tal como se informa. En un reparto confirmado tiene valor y es ≥ 0, porque con el deducible del siniestro desconocido el reparto no se confirma (`CLAIM_DEDUCTIBLE_UNKNOWN`) y R7 suma este campo. **No es un importe en base ni facturable:** no genera líneas de factura ni habilita la facturación, y su tratamiento fiscal queda pendiente hasta M10 (§6.6). El mecanismo de la marca "tratamiento fiscal pendiente" se define en M8.), `notes`, `created_by`, `confirmed_by`, `confirmed_at`, `superseded_by_id`, `superseded_at` |
| `work_order_allocation_lines` (porciones) | `allocation_id`, `portion_type` (`insurer_covered\|owner_responsibility\|owner_uncovered\|workshop_absorbed`), `source_type`/`source_id` (el concepto ejecutado: el mismo morph que `invoice_items.source`, `WorkOrderItem` o `WorkOrderPart`), `budget_item_id` (nulo en extras), `client_id` (responsable; nulo = taller, solo en `workshop_absorbed`), `insurer_authorization_item_id` (en `insurer_covered`), `internal_exception_id` (obligatorio en `workshop_absorbed`), `amount` (base sin IVA, siempre > 0), `description`. Índice único por (`allocation_id`, concepto, `portion_type`): como máximo una porción por tipo y concepto |

El reparto tiene **dos capas** separadas (revisión H1–H3, H15):

* **Capa A, porciones:** en base sin IVA y conciliables con el cierre. Cada concepto ejecutado se divide en porciones positivas por tipo: No hay ajustes con signo ni `adjustment_group`: el exceso y la absorción son porciones del concepto, no transferencias.
   * `insurer_covered`: la paga la aseguradora, hasta lo autorizado;
   * `owner_responsibility`: la línea ya era del dueño, o es un extra;
   * `owner_uncovered`: lo no autorizado o el exceso sobre lo autorizado, a cargo del dueño;
   * `workshop_absorbed`: la absorbe el taller con una excepción.
* **Capa B, deducible:** una obligación del dueño por el importe informado, ligada al siniestro y consumida por los repartos confirmados (R7). Se guarda tal como se informa, marcada como **tratamiento fiscal pendiente**; no participa de las sumas en base, no se convierte a base sin IVA y no se factura en el MVP (M10). Tres campos comparten el nombre `deductible_amount` con significados distintos: en `claims`, el deducible del siniestro; en `budget_client_acceptances`, el deducible vigente al aceptar; en `work_order_allocations`, la parte del deducible asignada a una OT.

> **Refactor necesario y justificado:** el detalle por origen hoy se calcula dentro de `InvoiceService::linesFromWorkOrder` (privado). Reparto y factura deben salir del mismo cálculo para no divergir. Propongo moverlo a un componente compartido (por ejemplo `WorkOrderSaleBreakdown`) **sin cambiar el resultado**, con un test de igualdad contra el comportamiento actual antes de usarlo en otro lado.

### 4.6 Facturas

* `invoices.allocation_id` (nuevo, nulo): versión del reparto que factura. Nulo en el flujo particular.
* `invoice_items.allocation_line_id` (nuevo, nulo): porción del reparto que factura.
* `source` sigue siendo el concepto ejecutado. El deducible **no** genera líneas de factura en el MVP; su tratamiento en la factura (y cualquier `source` propio) se define en M10. La modalidad neta propuesta en la versión 3 (§6.6) lo factura al dueño en una línea propia, «Deducible de siniestro N.º …».
* **Redondeo al facturar una porción** (revisión H10): si el importe de la porción no es igual a `cantidad × precio unitario base`, la línea va con cantidad 1 y base igual al importe, y la cantidad real se indica en la descripción (Ejemplo 5, §6.2). R8 compara `base_total`, que así siempre es exacto.
* `invoices.client_id` pasa a significar **destinatario**. En las facturas existentes el valor no cambia; la regla 6.10 se documenta.

## 5. Flujos y estados (Propuesta)

### 5.1 Reparación asegurada de punta a punta

```mermaid
sequenceDiagram
  participant R as Recepción
  participant S as Siniestro
  participant B as Presupuesto
  participant A as Autorización
  participant C as Aceptación cliente
  participant W as OT
  participant D as Reparto
  participant F as Facturas
  R->>S: abrir siniestro (aseguradora, deducible, documentos)
  R->>B: crear presupuesto, marcar líneas "aseguradora"
  B->>B: send (exige diagnósticos cerrados, regla vigente)
  B->>A: registrar autorización v1 (por línea)
  A-->>B: total, parcial o rechazada
  B->>C: approve (registra canal, monto a cargo del dueño y versión de autorización)
  B->>W: createFromBudget (verifica autorización y aceptación, o excepción)
  W->>W: ejecutar y completar (cierre inmutable, sin cambios)
  W->>D: generar reparto en borrador desde cierre, autorización y deducible
  D->>D: confirmar (verifica R1 a R7, con resumen previo)
  D->>F: una factura por responsable (solo con deducible 0 en el MVP)
  F->>F: emitir, cobrar y entregar (reglas vigentes por factura)
```

El flujo particular es el mismo sin los pasos de siniestro, autorización y reparto. El presupuesto se aprueba como hoy, la OT se crea como hoy y la factura se genera con `POST work-orders/{id}/invoice` como hoy.

> **Restricción del MVP (A):** los pasos de facturación y entrega del diagrama solo se completan con el deducible del siniestro informado e igual a 0. Con deducible mayor a 0, el reparto se confirma pero no se emite ninguna factura de esa OT, y **la OT no se entrega por el flujo habitual** hasta M10: la entrega lo rechaza explícitamente (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, §7.1). No hay excepción para entregar sin cumplir ese control. Con deducible nulo, el reparto no se confirma (§6.6) y la entrega también se rechaza con el mismo control.

### 5.2 Siniestro

```mermaid
stateDiagram-v2
  [*] --> open: alta (recepción abierta, aseguradora activa)
  open --> closed: recepción entregada (sync)
  open --> cancelled: cancelación manual con motivo / recepción cancelada
  closed --> open: entrega anulada (sync)
  closed --> [*]
  cancelled --> [*]
```

* Solo tres estados explícitos. El avance (esperando autorización, autorizado, facturado…) se **calcula** a partir de las autorizaciones, el reparto y las facturas. No se mezcla en un único estado.
* La sincronización usa el mismo criterio que `ReceptionStatusService::sync()`: el siniestro se cierra o se reabre cuando la recepción se entrega o se anula la entrega.
* **Cancelación manual** (por ejemplo, la aseguradora niega la cobertura y el dueño paga como particular):
   * no se permite con porciones `insurer_covered` en un reparto confirmado o con facturas vigentes a la aseguradora (`CLAIM_HAS_INSURER_ALLOCATIONS`, 422);
   * las líneas `insurer` de presupuestos en borrador vuelven a `owner`.
* **Edición:** solo `open` y con la recepción editable (`RECEPTION_CLOSED` vigente). Con una factura vigente a la aseguradora, el deducible no se puede cambiar (`CLAIM_DEDUCTIBLE_LOCKED`, 422). Para cambiarlo, esa factura se resuelve antes con el procedimiento vigente: se elimina el borrador, o se anula la factura emitida (previa anulación de sus pagos, si los tiene). **[Pendiente G5]** la validez fiscal de anular una factura emitida depende de G5. Si el deducible pasa a ser mayor a 0, no se puede generar ni emitir ninguna factura del siniestro (§6.6): la emisión revalida el deducible del siniestro (A; `issue`, §7.1). Una factura ya emitida al dueño no se modifica por el cambio de deducible; su adecuación fiscal depende de G1 y esta especificación no la da por válida ni por inválida. Aunque esa factura exista, la OT no se entrega mientras el deducible sea mayor a 0 o nulo (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, §7.1). Editar el deducible bloquea el siniestro (orden de §6.3).
* **Deducible y aceptación:** si el deducible sube, hace falta una re-aceptación del dueño antes de confirmar un reparto (`CLAIM_DEDUCTIBLE_NOT_ACCEPTED`, 422; §5.4).

### 5.3 Autorización de la aseguradora

```mermaid
stateDiagram-v2
  [*] --> current: registrar v(n) (presupuesto sent o approved)
  current --> superseded: se registra v(n+1)
  current --> invalidated: presupuesto reabierto o cancelado
  superseded --> [*]
  invalidated --> [*]
```

* **Cuándo se registra:** con el presupuesto `sent` o `approved` (la aseguradora puede responder tarde) y la recepción con siniestro `open`. En `draft`, `rejected` o `cancelled` → `INSURER_AUTHORIZATION_BUDGET_NOT_AUTHORIZABLE` (422). Sin siniestro → `BUDGET_WITHOUT_CLAIM` (422).
* **Líneas:** se requiere una por cada ítem `responsibility = insurer`. Las líneas a cargo del dueño no llevan autorización. Una línea de otro presupuesto → `INSURER_AUTHORIZATION_ITEM_MISMATCH` (422).
* **Rechazo total:** se registra sin líneas y todas quedan `not_covered`.
* **Tope por línea (P7):** `authorized_total` ≤ `budget_items.total` y `authorized_quantity` ≤ `budget_items.quantity`, validados juntos (`INSURER_AUTHORIZATION_EXCEEDS_BUDGET`, 422). Sin excepciones ni parámetros configurables. Lo que exceda lo presupuestado se cubre con un **presupuesto complementario**, con su propia aceptación y autorización. Así `owner_amount` nunca es negativo. **[Pendiente]** el tope es una decisión interna aprobada; su adecuación a la práctica de las aseguradoras se valida con la pregunta V1 de §10.1 (no con G6).
* **Unidades (P7, para M6):** `authorized_total` se guarda en base sin IVA, como el presupuesto. La pantalla y la API identifican explícitamente si el importe ingresado incluye IVA. **[Pendiente]** en qué unidad comunican sus importes las aseguradoras (aseguradoras y contador) antes de cerrar esa parte de M6.
* **Aumento de la autorización (C):** si la aseguradora acepta un importe mayor (dentro del tope), se registra una nueva versión de la autorización con su evidencia (documento vinculado). Ninguna excepción interna lo reemplaza.
* **Una sola vigente** por presupuesto. Registrar una nueva versión sustituye la anterior en la misma transacción, con bloqueo del presupuesto.
* **Invalidación automática:** al reabrir el presupuesto (`BudgetService::reopen`) o cancelarlo.

### 5.4 Aceptación del cliente

* `POST budgets/{budget}/approve` sigue igual y **sin body obligatorio**. Acepta opcionalmente `channel`, `contact` y `notes`. Además crea una fila `approval` con el usuario, el monto a cargo del dueño y la autorización vigente. `reject` crea una fila `rejection`.
* **Re-aceptación** (propuesta `POST budgets/{budget}/client-acceptances`): cuando el presupuesto ya está `approved` y la parte del dueño **aumenta** (autorización que baja, deducible que sube o consumo mayor al presupuestado), hay que registrar que el dueño acepta el nuevo monto. Es una fila nueva con la misma evidencia que la aceptación. El estado del presupuesto no cambia.

#### Control estricto de la aceptación del dueño (B, aprobado)

* **Tope aceptado de una OT** = `owner_amount` de la última aceptación de su presupuesto + Σ extras aprobados por el cliente (cantidad × precio aprobados). Los extras no pueden consumir más de lo aprobado (`WORK_ORDER_PART_EXCEEDS_APPROVED`, vigente).
* **`owner_amount` lo calcula el sistema:** Σ ítems a cargo del dueño + Σ (total − autorizado) de los ítems a cargo de la aseguradora, según la versión de autorización vigente.
* **Al confirmar el reparto**, la suma de las porciones del dueño no puede superar el tope aceptado (R5, `ALLOCATION_OWNER_AMOUNT_NOT_ACCEPTED`). **Sin tolerancia automática.**
* **Formas de resolver la diferencia:** una re-aceptación del dueño, una excepción `workshop_absorption` autorizada y justificada, o un presupuesto complementario con su propia aceptación, según corresponda.
* **Una excepción interna nunca aumenta el tope** ni evita R5. Solo puede bajar lo que paga el dueño (absorción) o permitir empezar sin autorización.
* **La ejecución no se detiene:** el control se aplica al confirmar el reparto. Lo que queda bloqueado es la facturación y, por lo tanto, la entrega.
* **Advertencia en la OT (B):** cuando el importe potencial a cargo del dueño, calculado con la ejecución actual, supera lo aceptado, el detalle de la OT con siniestro muestra una advertencia visible para que el taller lo resuelva durante la reparación. Es informativa: no bloquea ni cambia ninguna regla. **[Hecho]** En la API es `owner_amount_warning` (M7, handoff 2.65).
* No se modifica la regla actual de consumo de repuestos (6.7) y el flujo particular no tiene este control.

| Cambio | Efecto |
|---|---|
| La autorización baja | Antes de la OT: bloquea la creación (`WORK_ORDER_CLIENT_ACCEPTANCE_OUTDATED`). Después: R5 al confirmar el reparto |
| La autorización sube | Nada (la parte del dueño baja) |
| El deducible del siniestro sube | Re-aceptación antes de confirmar un reparto (`CLAIM_DEDUCTIBLE_NOT_ACCEPTED`) |
| Consumo mayor al presupuestado | El exceso va al dueño como `owner_uncovered` y se aplica R5 (Ejemplo 2) |
| Extra de repuesto | Su decisión del cliente (vigente) suma al tope |
| Mano de obra adicional | Presupuesto complementario con su propia aceptación y autorización |
| Complementario | Tope propio: el reparto de la OT2 usa solo las aceptaciones de P2 |
| Nueva versión del reparto | Se vuelve a controlar R5 contra el mismo tope |
| Excepción interna | **Nunca** aumenta el tope ni evita R5 |

### 5.5 Interacción con la OT

| Momento | Condición (solo con siniestro) | Error propuesto | Excepción |
|---|---|---|---|
| Crear la OT (`WorkOrderService::createFromBudget`) | Hay una autorización vigente del siniestro abierto. **[Hecho]** Decisión del 2026-10-29 (M7): no se exige `authorized` o `partial` en cada ítem; M6 ya obliga a decidir todas las líneas y lo `not_covered` pasa al dueño, que lo controla la aceptación | `WORK_ORDER_INSURER_AUTHORIZATION_REQUIRED` (422) | `start_without_authorization` sobre el presupuesto |
| Crear la OT | La última aceptación del dueño cubre su parte bajo la autorización vigente (`owner_amount` aceptado ≥ parte actual del dueño) | `WORK_ORDER_CLIENT_ACCEPTANCE_OUTDATED` (422) | No: se registra una re-aceptación. `start_without_authorization` no la reemplaza |
| Iniciar, pausar, completar | Sin cambios. Si la autorización baja o se consume más de lo presupuestado durante la ejecución, no se bloquea: la OT muestra la advertencia de B (§5.4) y la diferencia se resuelve al confirmar el reparto (R5) | — | — |
| Extras (`WorkOrderPart` sin `budget_item`, P5) | Flujo vigente (`awaiting_approval` con decisión del cliente), sin cambios. En el reparto quedan **a cargo del dueño**, salvo absorción autorizada del taller; no pueden asignarse a la aseguradora en el MVP. **Antes de confirmar el alta** de un extra en una OT con siniestro, se muestra: «Este repuesto quedará a cargo del dueño. Si debe cubrirlo la aseguradora, cargalo en un presupuesto complementario». La advertencia informa el criterio: no autoriza excepciones ni cambia las reglas de aprobación del extra | `ALLOCATION_EXTRA_NOT_COVERABLE` (422) | No: para cubrirlos se hace un complementario |

### 5.6 Presupuestos complementarios

* **[Hecho]** Una recepción admite N presupuestos (`BudgetService::create` solo exige la recepción abierta) y cada presupuesto aprobado genera su propia OT (`work_orders.budget_id` único). Hasta SIN-01 no existía un tipo "complementario" ni un vínculo al original: desde el 2026-12-17 existen (último punto de esta sección).
* **Propuesta:** no se crea un tipo nuevo. El complementario es otro presupuesto de la misma recepción, con **su propia** autorización (FK `budget_id`) y su propia OT.
* **Por qué la cobertura no se arrastra:**
   * la autorización solo puede referenciar ítems de su presupuesto;
   * el reparto de una OT solo lee la autorización del presupuesto de esa OT;
   * los extras nunca se cubren automáticamente.
* **Criterio operativo (P5):** un daño oculto, un repuesto o un trabajo adicional que deba cubrir la aseguradora se tramita con un complementario, **no como extra**. Un complementario no corrige retroactivamente un extra ya consumido: ese extra sigue a cargo del dueño o se absorbe con excepción. **[Pendiente]** validar con talleres y aseguradoras si exigen complementario para daños ocultos y si es operativo con un solo repuesto.
* **Deducible compartido:** el deducible es uno por siniestro aunque haya varias OT. Se controla a nivel de siniestro (R7 y concurrencia en §6.3; Ejemplo 4).
* Más adelante se podría agregar `budgets.supplements_budget_id` (nulo) para reportes. No hace falta en el MVP.
* **[Hecho]** **SIN-01 (2026-12-17, historial 2.177):** el vínculo ya existe como `budgets.kind` (`initial|supplement`) y `budgets.parent_budget_id`, con la fecha de envío a la aseguradora y los ítems de diagnóstico que motivan el presupuesto. Sigue siendo informativo: la cobertura no se arrastra. Reglas en `reglas-de-negocio.md` 6.44; diseño en `diseno-sin-01.md`.

### 5.7 Reparto económico

```mermaid
stateDiagram-v2
  [*] --> draft: generar (OT completada con siniestro)
  draft --> draft: reasignar / dividir / agregar absorción
  draft --> confirmed: confirmar (R1 a R7)
  draft --> [*]: descartar borrador
  confirmed --> superseded: nueva versión confirmada (sin facturas vigentes en la anterior)
  superseded --> [*]
```

* **Generación en borrador** (propuesta `POST work-orders/{id}/allocations`). Por cada concepto ejecutado, desde el componente compartido de 4.5:
   * si su ítem es `insurer`, la aseguradora recibe porciones `insurer_covered` hasta lo autorizado. El tope se aplica **por `budget_item`, sumando todos sus conceptos** (por ejemplo, el `WorkOrderItem` y su `WorkOrderPart`), y el resto va al dueño como `owner_uncovered` (revisión H9);
   * los extras y las líneas `owner`, al dueño como `owner_responsibility`;
   * el deducible (capa B) se propone con el deducible restante del siniestro. Es solo una **sugerencia**: los borradores no reservan deducible y se revalida al confirmar (R7, §6.3).
* **Edición del borrador:** reasignar, dividir importes o agregar una absorción del taller (requiere excepción). No hay más de un borrador por OT (`ALLOCATION_DRAFT_EXISTS`, 409).
* **Confirmación:** antes de confirmar se muestra un **resumen de responsables e importes** (P6), para reducir errores. Al confirmar se validan R1–R7 con el bloqueo de §6.3.
* **Corrección (P6):** se genera una nueva versión desde la confirmada. Para confirmarla, la versión anterior **no puede tener facturas vigentes** (`ALLOCATION_HAS_INVOICES`, 409). El error incluye en `errors` el detalle de cada factura a resolver: número, destinatario, estado y si tiene pagos. El orden es: Lo que cuenta es el **facturado neto** de cada porción (base de las líneas de facturas vigentes menos lo acreditado por notas de crédito): la versión anterior se puede sustituir cuando su facturado neto es 0. El detalle de `ALLOCATION_HAS_INVOICES` incluye además lo acreditado de cada factura. Las versiones sustituidas, las facturas anuladas y los pagos anulados quedan vinculados: no se pierde historial. Los números de factura anulados no se reutilizan. No cambia ninguna otra regla de facturación o pagos.
   1. los borradores de factura se eliminan;
   2. las facturas emitidas se acreditan con una **nota de crédito registrada** (P10) por lo que corresponda corregir; una emitida sin pagos también puede anularse con motivo, solo dentro del mes de su emisión (V19, 6.10);
   3. la nota de crédito no supera el saldo pendiente: si hay que acreditar lo ya cobrado, primero se anulan esos pagos con el procedimiento vigente;
   4. se confirma la nueva versión, se factura lo que falte y se registran nuevamente los pagos que correspondan.
* **[Aprobada (P10, 2026-10-29)]** La primera respuesta a G5 (2026-10-28) indica que una factura emitida y cuestionada se corrige con una **nota de crédito**, no anulándola, y que mientras SyncTaller no las emita se acepta otro procedimiento autorizado. Decisión: **se registra en SyncTaller la nota de crédito emitida fuera del sistema**:
   * **Alcance:** cualquier factura emitida, también la del flujo particular (la regla es fiscal, no propia de las aseguradoras). Es aditivo: las validaciones y errores actuales no cambian.
   * **Datos:** número y fecha de la nota de crédito externa, motivo y líneas.
   * **Por línea y parcial:** cada línea de la nota referencia una línea de la factura y no supera lo que esa línea tiene sin acreditar. Así libera exactamente la porción del reparto que factura (R8 es por porción) y admite correcciones parciales.
   * **Hasta el saldo:** el total de la nota no supera el saldo pendiente de la factura. Para acreditar lo cobrado, primero se anulan los pagos (procedimiento vigente). En el MVP no hay saldos a favor ni devoluciones.
   * **Efectos:** el saldo y el estado de cobro de la factura descuentan lo acreditado, y el facturado de una porción es su base facturada menos la acreditada (R8, P6). Los efectos en la entrega, los recordatorios y los reportes se detallan al implementarla.
   * **Anulación:** desde V19 (2026-11-25, historial 2.88) una factura emitida se anula solo en el mes de su emisión; después se corrige con la nota de crédito registrada (6.10). Emitir notas de crédito desde SyncTaller queda para cuando SIFEN sea obligatorio o se decida.
   * **Implementación:** entrega propia, después de M8 y antes de cerrar M9 (la corrección de repartos facturados la necesita). Tablas, códigos de error, anulación de un registro mal cargado y efectos en reportes se diseñan al iniciarla.
   * **[Resueltas]** V18 (2026-11-25, historial 2.87): el timbrado de la nota registrada es obligatorio y el plazo «antes del cierre del ejercicio» es una recomendación que no se valida. V19 (2026-11-25, historial 2.88): se anula solo una factura emitida en el mes en curso; después corresponde una nota de crédito.
* **Sin siniestro, o sin líneas a cargo de la aseguradora:** no se genera reparto. Se usa el flujo actual.

## 6. Reglas de negocio e invariantes (Propuesta)

### 6.1 Definición de importes (en base sin IVA, como el cierre, salvo el deducible)

| Importe | Fuente |
|---|---|
| Presupuestado | Σ `budget_items.total` de los presupuestos de la recepción |
| Autorizado | Σ `insurer_authorization_items.authorized_total` de las versiones vigentes |
| Tope aceptado por el dueño | `owner_amount` de la última aceptación del presupuesto de la OT + Σ extras aprobados por el cliente (§5.4) |
| Ejecutado | `work_order_closings.sale_total` (inmutable) y su detalle por concepto (componente compartido, §4.5) |
| Cubierto | Σ porciones `insurer_covered` del reparto confirmado |
| A cargo del dueño | Σ porciones `owner_responsibility` + `owner_uncovered` |
| Absorbido por el taller | Σ porciones `workshop_absorbed` (sin cliente) |
| Deducible (capa B) | `deductible_amount` de los repartos confirmados del siniestro, **como importe informado**: no se suma a los importes en base |
| Facturado | Σ `invoice_items.base_total` de facturas vigentes, por `allocation_line_id` |
| Cobrado y saldo | Como hoy, por factura (`Invoice::paidTotal()`, `balance()`), con IVA |
| Pendiente de facturar | Porción − facturado vigente, por porción |

> **[Pendiente G1]** Se desconoce si el importe del deducible incluye IVA y cómo se factura (G1–G2). Por eso `deductible_amount` se guarda tal cual se informa, no se convierte a base sin IVA, no se compara con lo cubierto y no se factura (§6.6). Comparar el deducible con lo cubierto queda para M10; en el MVP solo se controla R7, que compara importes en las mismas unidades.

### 6.2 Invariantes verificables (R1–R10, reemplazan a I1–I8)

| # | Regla | Error propuesto |
|---|---|---|
| R1 | **Una sola asignación por concepto:** por cada concepto ejecutado `c`, Σ porciones = `b(c)`. Ningún concepto queda fuera del desglose ni tiene porciones en cero o negativas | `ALLOCATION_INCOMPLETE` (422) |
| R2 | **Conciliación con el cierre:** Σ porciones = Σ `b(c)` = `closing.sale_total`, y la copia de control `allocation.sale_total` coincide (mismo criterio que `INVOICE_TOTAL_MISMATCH`) | `ALLOCATION_TOTAL_MISMATCH` (409) |
| R3 | **Tope de autorización:** por cada `budget_item` a cargo de la aseguradora, Σ `insurer_covered` de sus conceptos ≤ `authorized_total` de la autorización referenciada. **Ninguna excepción lo habilita** (C) | `ALLOCATION_EXCEEDS_AUTHORIZATION` (422) |
| R4 | Los conceptos a cargo del dueño y los extras solo admiten porciones del dueño o del taller (P5) | `ALLOCATION_EXTRA_NOT_COVERABLE` (422) |
| R5 | Σ porciones del dueño ≤ tope aceptado de la OT (§5.4, B), sin tolerancia | `ALLOCATION_OWNER_AMOUNT_NOT_ACCEPTED` (422) |
| R6 | `workshop_absorbed` reemplaza solo porciones del dueño. Exige una excepción `workshop_absorption` de esta OT con importe ≥ lo absorbido, que se consume al confirmar | `ALLOCATION_ABSORPTION_NOT_AUTHORIZED` (422) |
| R7 | Σ `deductible_amount` de los repartos confirmados del siniestro (excluidas las versiones sustituidas) ≤ `claims.deductible_amount`, en las mismas unidades (importe informado). Así no se cobra dos veces con varias OT | `ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM` (422) |
| R8 | **Facturación acotada:** por porción, Σ `base_total` en facturas vigentes ≤ importe; el destinatario es el cliente de la porción; las porciones del taller y el deducible nunca se facturan en el MVP | `INVOICE_EXCEEDS_ALLOCATION` (409) |
| R9 | **Reconciliación final:** con todo facturado, Σ base de facturas vigentes + Σ absorbido = `sale_total` | Control al consultar el reparto (no bloquea) |
| R10 | **Particular intacto:** sin siniestro vigente o sin ítems a cargo de la aseguradora, no se guarda reparto. `POST work-orders/{id}/invoice` sigue con sus validaciones y `error_code` actuales (`WORK_ORDER_ALREADY_INVOICED`, `INVOICE_TOTAL_MISMATCH`, `WORK_ORDER_NOT_INVOICEABLE`) | — |

Además, al confirmar: deducible nulo → `CLAIM_DEDUCTIBLE_UNKNOWN`; deducible mayor que el aceptado → `CLAIM_DEDUCTIBLE_NOT_ACCEPTED` (§6.6, §5.4).

#### Ejemplos numéricos

Importes en guaraníes, en base sin IVA salvo que se indique. Tasa 10 % y redondeo según `InvoiceItem::recalculate`.

#### Ejemplo 1: autorización parcial, extra aprobado y deducible 0

**Presupuesto P1**

| Ítem | Responsable pedido | Cantidad × precio | Total |
|---|---|---|---:|
| i1 Chapería puerta (mano de obra) | aseguradora | 1 × 1.000.000 | 1.000.000 |
| i2 Paragolpe (repuesto de catálogo) | aseguradora | 2 × 500.000 | 1.000.000 |
| i3 Pintura (servicio) | aseguradora | 1 × 600.000 | 600.000 |
| i4 Alineación (mano de obra) | dueño | 1 × 150.000 | 150.000 |

* **Autorización v1:** i1 800.000 (parcial), i2 1.000.000 (total), i3 no cubierto. Autorizado: 1.800.000.
* **Aceptación del dueño A1** (calculada por el sistema): i4 150.000 + diferencia de i1 200.000 + i3 600.000 = **950.000**. Deducible del siniestro: 0 (informado).
* **Ejecución:** como se presupuestó, más un extra E (4 clips × 5.000 = 20.000) aprobado por el cliente. `sale_total` = 2.770.000.

| Concepto | Base | insurer\_covered | owner\_uncovered | owner\_responsibility |
|---|---:|---:|---:|---:|
| c1 `WorkOrderItem` i1 | 1.000.000 | 800.000 | 200.000 |  |
| c2 `WorkOrderPart` i2 (neto 2) | 1.000.000 | 1.000.000 |  |  |
| c3 `WorkOrderItem` i3 | 600.000 |  | 600.000 |  |
| c4 `WorkOrderItem` i4 | 150.000 |  |  | 150.000 |
| c5 `WorkOrderPart` extra E | 20.000 |  |  | 20.000 |
| **Total** | **2.770.000** | **1.800.000** | **800.000** | **170.000** |

**Validaciones:** R1 cada fila suma su base. R2 2.770.000 = `sale_total`. R3 i1 800.000 ≤ 800.000; i2 1.000.000 ≤ 1.000.000; i3 0 ≤ 0. R5 parte del dueño 970.000; tope 950.000 (A1) + 20.000 (extra aprobado) = 970.000.

**Facturas** (permitidas porque el deducible es 0):

| Factura | Líneas con IVA | Total | IVA 10 | Base |
|---|---|---:|---:|---:|
| Aseguradora (crédito) | c1 1 × 880.000; c2 2 × 550.000 | 1.980.000 | 180.000 | 1.800.000 |
| Dueño | c1 1 × 220.000; c3 660.000; c4 165.000; c5 4 × 5.500 | 1.067.000 | 97.000 | 970.000 |

R9 1.800.000 + 970.000 + 0 = 2.770.000.

#### Ejemplo 2: consumo mayor al presupuestado

Se consumen 3 paragolpes en lugar de 2: c2 = 1.500.000 y `sale_total` = 3.270.000. El borrador asigna a la aseguradora 1.000.000 (su tope por R3) y al dueño 500.000 como `owner_uncovered`. Durante la ejecución, la OT ya mostraba la advertencia de B.

* R5 falla: la parte del dueño es 1.470.000, mayor que el tope de 970.000 → `ALLOCATION_OWNER_AMOUNT_NOT_ACCEPTED`.
* **Salida (a):** el dueño acepta 1.470.000 (re-aceptación registrada) y se confirma.
* **Salida (b):** el taller absorbe 500.000 con una excepción. c2 queda en 1.000.000 aseguradora + 500.000 taller y el dueño sigue en 970.000. R9: 2.770.000 facturado + 500.000 absorbido = 3.270.000.
* **No es salida:** una autorización nueva de 1.500.000 para i2 supera lo presupuestado (1.000.000) y la rechaza el tope de P7. El tercer paragolpe se cubre con un complementario.
* **Flujo particular:** este control no se aplica; consumir más de lo presupuestado sigue siendo válido sin aceptación (6.7 vigente).

#### Ejemplo 3: la autorización baja después de la aceptación

Una autorización v2 baja i2 a 700.000. La parte del dueño pasa a 1.250.000.

* **Antes de crear la OT:** se bloquea con `WORK_ORDER_CLIENT_ACCEPTANCE_OUTDATED`. La excepción `start_without_authorization` no lo resuelve: solo cubre la falta de autorización y no reemplaza la aceptación. Hace falta una re-aceptación A2 por 1.250.000.
* **Con la OT en curso:** la ejecución no se detiene y la OT muestra la advertencia. Al confirmar el reparto, R5 exige A2 o una absorción.
* **Si la autorización sube** (la parte del dueño baja): no hace falta re-aceptar.

#### Ejemplo 4: deducible compartido entre dos OT

El siniestro tiene un deducible informado de 500.000, con dos OT: OT1 (P1) y OT2 (complementario P2). Los dos borradores se generan con el deducible restante: 500.000 cada uno.

1. Se confirma OT1 con el siniestro bloqueado: Σ confirmado = 500.000, cumple R7.
2. Se confirma OT2: espera el bloqueo, recalcula y obtiene 500.000 + 500.000 > 500.000 → `ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM`. Hay que regenerar el borrador con deducible 0.

La facturación de las dos OT sigue bloqueada (`ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED`) hasta M10, porque el deducible del siniestro es mayor a 0 (A). Por la misma razón, la recepción no se entrega por el flujo habitual.

#### Ejemplo 5: redondeo al repartir por importe

La aseguradora cubre 1.000.000 de 3 unidades. Facturado como 3 × 333.333,33, el precio con IVA es 366.667 y el total 1.100.001: un guaraní más que base × 1,1.

**Regla:** si `importe ≠ cantidad × precio unitario base`, la línea va con cantidad 1 y base igual al importe (1 × 1.100.000), con la cantidad real en la descripción. R8 compara `base_total`, que siempre es exacto.

#### Ejemplo 6: flujo particular

OT sin siniestro con venta de 1.000.000: no hay reparto. `POST work-orders/{id}/invoice` genera una factura de 1.100.000 con las mismas validaciones y `error_code` de hoy.

> **Consecuencia sobre el margen:** el cierre sigue mostrando la venta ejecutada. Si el taller absorbe una parte, el margen congelado **sobrestima** lo cobrable. Propongo mostrar "venta facturable" (venta − absorbido) en el reparto y en los reportes, sin tocar el cierre.

### 6.3 Concurrencia y orden de bloqueo

* **Orden de bloqueo nuevo:** **siniestro → OT → reparto → factura → pago**. Es compatible con los vigentes (OT → línea → `part_stocks`; factura → pago). Lo siguen: confirmar un reparto, editar el deducible, cancelar el siniestro, y generar o emitir facturas del reparto. Así se evita el deadlock entre confirmar (OT → reparto → siniestro) y editar el deducible (siniestro → repartos) (revisión H8).
* **Al confirmar:** se bloquea el siniestro con `lockForUpdate`, se recalcula Σ deducible confirmado excluyendo las versiones sustituidas y se valida R7 en la misma transacción.
* **Los borradores no reservan deducible.** El valor del borrador es una sugerencia que se revalida al confirmar. Si se sustituye una versión, su deducible queda libre porque se excluye del cálculo.
* **Facturas del reparto:** generar o emitir revalida R8 con la OT y el reparto bloqueados. Emitir con el reparto sustituido → 409.
* Registrar una autorización bloquea el presupuesto (no hay un orden vigente que lo contradiga).
* **Pruebas:** secuencial en SQLite (la segunda confirmación falla por R7); concurrente real solo en MySQL. **[Pendiente]** la suite actual no tiene tests contra MySQL: queda como prueba manual o de integración aparte.

### 6.4 Correlativos (P4)

* **Política:** SyncTaller **no garantiza continuidad absoluta** en los códigos internos no fiscales, y ninguna funcionalidad debe depender de que no haya huecos.
* **Alcance:** las ocho series internas `BUD-`, `OT-`, `COM-`, `REP-`, `SRV-`, `DIA-`, `ASE-` y `SIN-`, con su formato actual y continuidad con los datos existentes. No se modifican la numeración fiscal de facturas ni los mecanismos de `REC-`, `ENT-` y `PAG-`, ni se establece ninguna garantía de continuidad fiscal.
* **Generador (E3):** los códigos nuevos (`ASE-`, `SIN-`) y los seis existentes usan `document_sequences` con clave única por serie. El contador se lee y actualiza con bloqueo **de la fila de esa serie** dentro de la **misma transacción** que crea el documento: si el alta falla, el incremento se revierte. No se bloquea la tabla ni se serializan las demás series.
* **Duplicado imprevisto:** se responde con el contrato de error controlado existente, HTTP 409, nunca 500. No sustituye la prevención del generador.
* La versión de autorización y de reparto se calcula con el presupuesto o la OT bloqueados.

### 6.5 Qué puede implementarse de forma neutral

| Parte | ¿Neutral? | Motivo |
|---|---|---|
| Aseguradoras, siniestros, documentos, autorizaciones, excepciones | Sí | No generan documentos fiscales |
| Reparto (porciones y deducible como asignación económica) | Sí | Solo dice quién soporta qué importe; no genera documentos fiscales |
| Facturar las porciones a cada responsable, **con deducible 0 informado** | Sí, con matiz | Es facturar trabajo ejecutado a quien lo paga. **[Incógnita]** G2 (¿se factura a la aseguradora o al asegurado?) puede cambiar el destinatario, pero no el mecanismo |
| Facturar cualquier porción con deducible mayor a 0 | No | La factura de la aseguradora depende de la modalidad (total o neta del deducible), así que tampoco es neutral (G1) |
| Facturar el deducible | No | Concepto, tasa, unidad y destinatario dependen de G1 |
| Retenciones, anticipos, notas de crédito | No | Fuera del MVP |

### 6.6 Deducible: asignación económica y facturación fiscal separadas (A, aprobada)

* **Asignación (MVP):** obligación del dueño por el importe informado, ligada al siniestro y consumida por los repartos confirmados (R7). Es solo un dato económico y no genera ningún documento fiscal.
* `insurers.deductible_billing_mode` nace **nulo** y su enum se define vacío o con valores no habilitados. No se supone ninguna modalidad fiscal. Mientras no exista M10:
   * **deducible nulo (desconocido):** no se puede confirmar el reparto (`CLAIM_DEDUCTIBLE_UNKNOWN`, 422). **Nulo no equivale a 0**: facturar así podría cobrarle de más a la aseguradora;
   * **deducible mayor a 0:** se puede registrar y confirmar el reparto, pero **no se puede generar ni emitir ninguna factura de esa OT**, tampoco la de la aseguradora (`ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED`, 422);
   * **deducible informado explícitamente como 0:** se factura según el Ejemplo 1.
* **Consecuencia sobre la entrega:** la entrega exige que cada OT completada esté facturada (6.12 vigente, generalizado en §7.1). Además, una OT de siniestro con deducible mayor a 0 (hasta implementar M10) o nulo (mientras siga desconocido) **no se puede entregar por el flujo habitual**: la entrega lo rechaza con un control explícito (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, 422; §7.1), independientemente de las facturas existentes. Con deducible informado e igual a 0, este control no bloquea. **No se introduce ninguna excepción** para entregar sin cumplir estos controles.
* **Restricción comercial:** el MVP solo factura y entrega de punta a punta los siniestros con deducible 0. La respuesta de G1 (contador y talleres, consultados desde ya) es **requisito** para habilitar comercialmente la facturación de siniestros con deducible mayor a 0.
* Agregar modalidades validadas es la entrega M10. Hasta entonces quedan fuera: líneas de deducible en `invoice_items`, toda conversión del deducible a base sin IVA y la comparación del deducible con lo cubierto.
* El flujo particular no cambia.

#### Modalidad neta: «factura neta a la aseguradora + factura del deducible al dueño» (Propuesta, versión 3)

Surge de la primera respuesta a G1 (2026-10-28): dos facturas desde la OT del siniestro, una a la aseguradora por su parte y otra al dueño por el deducible, con un concepto propio. La modalidad puede variar según la aseguradora y la póliza. Es la primera modalidad candidata de M10. Solo se habilita con las precisiones V15–V16 y la confirmación escrita del contador (V21).

* **Dónde se elige:** en el siniestro (`claims.deductible_billing_mode`), con la de la aseguradora como valor por defecto (§4.2, §4.3). Valor propuesto: `net_of_deductible`. Mientras el siniestro tenga la modalidad nula, rige la regla A de arriba: no se factura con deducible mayor a 0. La evidencia de la modalidad (póliza o convenio) se guarda como documento del siniestro; si alcanza, se confirma con V20.
* **Conversión a base:** el deducible pasa a base sin IVA para poder repartirlo. Si el importe informado incluye IVA al 10 %, base = deducible × 100 / 110 (BCMath, 2 decimales). **[Pendiente V15]** si el importe incluye IVA y si la tasa es siempre 10 %.
* **Reparto (capa A):** al confirmar, la base del deducible **se descuenta de las porciones `insurer_covered`** y pasa al dueño como porciones de un tipo nuevo, `owner_deductible`, sobre los mismos conceptos. Así R1 y R2 se siguen cumpliendo sin ajustes con signo. Se propone llenar por orden de concepto, que es determinista y no genera centavos sueltos; la factura muestra una sola línea de todos modos. R3 se cumple con holgura: lo cubierto solo baja.
* **Facturas:**
   * aseguradora: sus porciones `insurer_covered` ya netas;
   * dueño: sus porciones de siempre, más **una línea de cantidad 1** con el concepto «Deducible de siniestro N.º {claim\_number}» (o el código `SIN-` si no hay número), al 10 %, por la base del deducible. Puede ir en la misma factura del dueño o en una aparte; se decide en M10.
* **Invariantes:** R5 suma el deducible aceptado al tope del dueño (la aceptación ya guarda `deductible_amount`). R7 sigue en importe informado. R8 y R9 no cambian, porque el deducible ahora es una porción en base.
* **Deducible mayor que lo cubierto:** no puede haber una factura negativa a la aseguradora. V16 (respondida el 2026-11-24, implementada el 2026-11-25): el dueño paga como máximo lo cubierto por la aseguradora en la OT; lo que sobra no se cobra y, si a la aseguradora no le queda nada, no recibe factura. El resumen del reparto informa `deductible_uncollected`. El rechazo provisorio `ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED` se retiró.
* **Entrega:** con la modalidad neta, el control `DELIVERY_CLAIM_DEDUCTIBLE_PENDING` deja de bloquear un deducible mayor a 0. Pasan a regir las reglas de entrega de §7.1 sobre las facturas vigentes, también la del deducible. Con deducible nulo sigue bloqueando.

#### Ejemplo 7: el Ejemplo 1 con deducible de 220.000 y modalidad neta

Supuesto pendiente de V15: el deducible de 220.000 incluye IVA al 10 %. Su base es 200.000.

| Concepto | insurer\_covered | owner\_deductible | Resto del dueño |
|---|---:|---:|---:|
| c1 `WorkOrderItem` i1 | 600.000 | 200.000 | 200.000 |
| c2 `WorkOrderPart` i2 | 1.000.000 |  |  |
| c3, c4, c5 |  |  | 770.000 |
| **Total (base 2.770.000)** | **1.600.000** | **200.000** | **970.000** |

* **Factura a la aseguradora:** base 1.600.000, total 1.760.000.
* **Factura al dueño:** base 970.000 + deducible 200.000 = 1.170.000; total 1.287.000. La línea «Deducible de siniestro N.º 123» queda en 1 × 220.000.
* R9 1.600.000 + 1.170.000 = 2.770.000 = `sale_total`.
* R5 el tope del dueño es 970.000 aceptados + 200.000 de deducible aceptado.
* **Si el deducible fuera 2.000.000** (mayor que lo cubierto, 1.800.000): se aplica V16. Los 1.800.000 cubiertos pasan al deducible del dueño, los 200.000 restantes no se cobran y la aseguradora no recibe factura.

## 7. Contratos de API y compatibilidad

### 7.1 Endpoints existentes que cambian

| Endpoint existente | Cambio propuesto | ¿Rompe el contrato? |
|---|---|---|
| `GET/POST/PATCH clients` | Agrega `kind` `{value,label}`, `business_name`, `display_name` y `address`. `first_name`/`last_name` pueden ser `null` **solo en empresas** (P3). Sin `kind`, el alta asume `person` (el body actual sigue siendo válido). | No para los datos existentes. No se crean empresas en producción hasta adaptar el frontend |
| Búsquedas de cliente en `clients`, `vehicles`, `budgets`, `work-orders`, `receptions` y `diagnostics` | Además de nombre y apellido, buscan por `business_name` (P3, §2.2). En `diagnostics` solo cambia la búsqueda del cliente de la recepción; la del mecánico queda igual. | No: mismos parámetros y respuestas |
| `POST budgets/{id}/approve`, `/reject` | Body opcional `channel`, `contact`, `notes`. La respuesta agrega `client_acceptances` en el detalle. | No |
| `budgets/{id}/items` | Campo `responsibility` (default `owner`). `insurer` sin siniestro → 422. | No |
| `POST work-orders` | Con siniestro: nuevas validaciones (`WORK_ORDER_INSURER_AUTHORIZATION_REQUIRED`, `WORK_ORDER_CLIENT_ACCEPTANCE_OUTDATED`) y `internal_exception_id` opcional. | No (solo aplica a recepciones con siniestro, que hoy no existen) |
| `POST work-orders/{id}/invoice` (`InvoiceService::generate`) | Sin cambios para particulares (R10). Rechaza **toda OT que requiere reparto** (siniestro no cancelado e ítems a cargo de la aseguradora), haya o no reparto confirmado → `WORK_ORDER_REQUIRES_ALLOCATION_INVOICING` (422); esas OT se facturan con el endpoint nuevo (§7.2). Así una OT con siniestro nunca se factura completa al dueño (revisión H7). | No. Criterio: OT con siniestro → 422 antes y después de confirmar; particular con respuesta idéntica a la actual (test de snapshot del JSON) |
| `InvoiceService::issue` | Revalida R8 con el bloqueo de §6.3 y el deducible del siniestro (A): con deducible mayor a 0 → `ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED` (422), como en §6.6. | No. Emitir con el reparto sustituido → 409 |
| `InvoiceService::cancel` y `delete` | Sin cambio de reglas; liberan el saldo de sus porciones. | No. Anular sin pagos y volver a facturar el mismo importe funciona; con pagos, `INVOICE_HAS_PAYMENTS` (vigente) |
| `GET work-orders/{id}` (`ShowWorkOrderResource`, F) | • Se mantienen `WorkOrder::currentInvoice()` y la clave heredada `invoice`, que sigue siendo la última factura vigente, con el cálculo actual.<br>• Se agrega la relación `currentInvoices()` (`HasMany`) y las claves `invoices[]` (vigentes, con destinatario) e `invoices_count`. Ambas consideran solo facturas vigentes: excluyen las anuladas.<br>• Las tres claves aparecen solo con `invoices.show`; sin el permiso no aparece ninguna.<br>• Se agrega `allocation` (resumen de la versión confirmada) y la advertencia de B en OT con siniestro. Con `null` en lugar de la última factura, el frontend actual mostraría "Facturar" en una OT ya facturada (§2.3). | No. En el particular, los campos existentes no cambian; solo se agregan claves. `invoice` queda como heredada y el frontend nuevo usa `invoices[]` |
| Historial del vehículo (`VehicleHistoryService`, `VehicleHistoryReceptionResource`) | Mismo criterio que la OT (F): se mantiene `invoice` y se agrega `invoices[]` en el timeline. El resumen conserva los totales actuales y agrega el desglose `by_recipient` (dueño / otros). `VehicleHistoryController` muestra el cliente con `display_name` en `vehicle.client.full_name` (P3), sin cambiar la clave. | No. Particular: mismos números |
| Recursos de factura | Agregan `allocation_id` y `items[].allocation_line_id`. El PDF de la factura muestra los datos del destinatario (razón social y RUC de la aseguradora). | No |
| `GET invoices` (`InvoiceController::index`) | Se mantiene el filtro `client_id` y se agrega `work_order_id`. | No |
| `POST receptions/{reception}/delivery` (entrega, `VehicleDeliveryService::ensureWorkOrdersResolved`) | Recorre **todas** las facturas vigentes por OT. Con reparto: toda parte con porciones debe estar facturada (`DELIVERY_WORK_ORDER_NOT_FULLY_INVOICED`, 422). Las reglas de contado y crédito se aplican por factura vigente: dueño al contado impago → `DELIVERY_INVOICE_NOT_PAID` (vigente); aseguradora a crédito impaga → se entrega. **Control explícito por deducible (A):** si la recepción tiene un siniestro cuyo deducible actual es mayor a 0 o desconocido (nulo), la entrega se rechaza con `DELIVERY_CLAIM_DEDUCTIBLE_PENDING` (422): con deducible mayor a 0, hasta implementar M10; con deducible nulo, mientras siga desconocido. El control es **independiente de las facturas existentes** y se aplica aunque todas las porciones del reparto estén facturadas (por ejemplo, una factura del dueño emitida con deducible 0 y el deducible cambiado después a un valor mayor a 0 o a nulo; §5.2). No hay excepción. Con deducible informado e igual a 0, este control no bloquea y rigen los demás requisitos de entrega. Nulo no equivale a 0 (§6.6). | No para particulares (una factura, mismo resultado) |
| PDF de entrega (`DocumentPdfService`) | Sin cambio: ya lista todos los números de factura emitidos por OT. | No |
| `GET reports/*` (`ReportService`) | `clientName()` pasa a `display_name`. Ya agrupan por `invoices.client_id`, que pasa a ser el destinatario: cada factura se cuenta una vez y la deuda de la aseguradora queda en la aseguradora. El total no cambia. | No |
| Recordatorios y avisos (`NotificationReminderService`, `ClientNotificationService`) | El recordatorio va al destinatario de la factura (ya es así). El cliente de una aseguradora tiene los avisos desactivados por defecto (D, §4.2), así que queda `skipped`; nunca se avisa al dueño por una factura de la aseguradora. El saludo usa `display_name`. La corrección E2 protege el caso actual de edición manual. | No |
| `PaymentService` y recursos de pagos | Sin cambios: los pagos son por factura. Pagar la factura de la aseguradora no cambia el saldo del dueño; recibo `REC-` en crédito como hoy. | No |
| Seeders de ejemplo | Sembrados por los Services, de forma idempotente: <br>• **Escenario obligatorio** (pedido por la revisión): siniestro con reparto confirmado y dos facturas (aseguradora y dueño), sujeto a las reglas aprobadas.<br>• **Escenario adicional opcional**, que representa un caso comercialmente bloqueado: deducible informado y mayor a 0; reparto confirmado que respeta las invariantes económicas; sin facturas emitidas ni borradores; recepción completada sin entrega. La OT no puede facturarse ni entregarse por el flujo normal (A).<br>• No se siembra un reparto confirmado con deducible nulo: esa combinación es inválida.<br>• Los errores y bloqueos de las operaciones se verifican con pruebas específicas (M8–M9); el seeder no las sustituye.<br>• Los escenarios de los estados nuevos de enums siguen la regla de `CLAUDE.md` §3. | No. `DatabaseSeederTest` en dos corridas |

> **Regresión obligatoria:** los tests existentes de facturas, pagos, entregas, historial, reportes y avisos pasan sin modificarse. Al implementar M9, `invoice` se documenta como clave heredada en `CLAUDE.md`.

### 7.2 Endpoints nuevos (propuestos)

| Ruta | Permiso | Notas |
|---|---|---|
| **Aseguradoras** |  |  |
| `GET\|POST insurers`, `GET\|PATCH\|DELETE insurers/{insurer}` | `insurers.index\|store\|show\|update\|destroy` | `InsurerResource` / `ShowInsurerResource` (con los datos del cliente embebidos) |
| `POST insurers/{insurer}/activate\|deactivate` | `insurers.change-status` | — |
| `insurers/{insurer}/contacts` (anidado, `scopeBindings`) | `insurers.update` (alta, edición y baja); `insurers.show` (lectura) | — |
| **Siniestros y documentos** |  |  |
| `GET\|POST claims`, `GET\|PATCH claims/{claim}`, `POST claims/{claim}/cancel` | `claims.index\|store\|show\|update\|cancel` | También `GET receptions/{reception}/claim` |
| `GET\|POST claims/{claim}/documents`, `GET …/{document}/download`, `DELETE …/{document}` | `claim-documents.index\|store\|download\|destroy` | Descarga auditada; baja con motivo |
| **Autorizaciones y excepciones** |  |  |
| `GET\|POST budgets/{budget}/insurer-authorizations`, `GET …/{authorization}` | `insurer-authorizations.index\|store\|show` | Sin `PATCH` ni `DELETE`: es inmutable |
| `GET\|POST budgets/{budget}/client-acceptances` | `budgets.show` (lectura); `budgets.approve` (re-aceptación) | Reutiliza el permiso existente |
| `GET\|POST internal-exceptions`, `GET internal-exceptions/{exception}` | `internal-exceptions.index\|grant\|show` | Inmutable |
| **Reparto y facturación** |  |  |
| `GET\|POST work-orders/{workOrder}/allocations`, `GET\|PATCH …/{allocation}`, `POST …/{allocation}/confirm`, `DELETE …/{allocation}` (solo borrador) | `work-order-allocations.index\|store\|show\|update\|confirm\|destroy` | `PATCH` reemplaza las porciones del borrador. `confirm` valida R1–R7; con facturas vigentes en la versión anterior → `ALLOCATION_HAS_INVOICES` (409) con el detalle de las facturas (P6) |
| `POST work-orders/{workOrder}/allocations/{allocation}/invoices` con body `{client_id}` | `invoices.store` (existente) | Borrador de factura para un responsable, desde las porciones de ese cliente en el reparto confirmado. El nombre evita la confusión con el `/invoice` existente (revisión H14). Errores: segunda factura vigente del mismo cliente → `409 WORK_ORDER_ALREADY_INVOICED`; cliente sin porciones → `422 ALLOCATION_CLIENT_NOT_RESPONSIBLE`; deducible mayor a 0 → `422 ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED` (A) |

### 7.3 Impacto en el frontend (`../synctaller-frontend`)

* **Clientes:** Se puede hacer **antes** de que exista la primera empresa, sin romper nada. **Es condición para crear empresas en producción** (P3).
   * los tipos `first_name`/`last_name` pasan a `string | null`;
   * `clientName()` pasa a usar `display_name` (33 usos en 18 archivos; el cambio se concentra en la función);
   * el formulario de cliente necesita el selector persona/empresa.
* **OT:** usar `invoices[]`, `invoices_count` y `allocation`. `invoice` sigue funcionando como clave heredada (F); el frontend nuevo no construye funciones sobre ella. Mismo criterio en el historial del vehículo.
* **Advertencias:** la de B en el detalle de la OT con siniestro (importe potencial del dueño mayor que lo aceptado) y la de P5 antes de confirmar el alta de un extra en una OT con siniestro.
* **Reparto:** resumen de responsables e importes antes de confirmar, y presentación del detalle de `ALLOCATION_HAS_INVOICES` (P6).
* **Autorizaciones (M6):** el formulario identifica explícitamente si el importe ingresado incluye IVA (P7).
* **Pantallas nuevas:** aseguradoras, siniestro (en la recepción), autorizaciones (en el presupuesto), reparto (en la OT), excepciones.
* **Multi-tenant:** URL base por host del taller (configuración, no lógica). Distinguir `403 TENANT_SUSPENDED` de un `FORBIDDEN` común y mostrar una pantalla específica, también cuando ocurre en el login (P9).
* **Fotos y firmas (P8):** sin cambios hasta la tarea independiente posterior a T4, que requerirá descargar las imágenes con el token (`fetch` + `blob:`).

## 8. Seguridad, permisos y auditoría (Propuesta)

No propongo roles nuevos: los permisos se reparten entre los roles existentes. El administrador tiene todo por `Gate::before`. Cada permiso nuevo debe existir exactamente en `RolesAndPermissionsSeeder`, y `WorkshopRolesTest` lo verifica.

| Permiso | recepcionista | jefe-taller | cajero | deposito | mechanic |
|---|---|---|---|---|---|
| `insurers.index`, `insurers.show` | sí | sí | sí | — | — |
| `insurers.store\|update\|destroy\|change-status` | sí | — | — | — | — |
| `claims.index`, `claims.show` | sí | sí | sí | — | — |
| `claims.store\|update\|cancel` | sí | sí | — | — | — |
| `claim-documents.index\|download` | sí | sí | sí | — | — |
| `claim-documents.store` | sí | sí | — | — | — |
| `claim-documents.destroy` | — | — | — | — | — |
| `insurer-authorizations.index\|show` | sí | sí | sí | — | — |
| `insurer-authorizations.store` | sí | sí | — | — | — |
| `internal-exceptions.index\|show` | — | sí | sí | — | — |
| `internal-exceptions.grant` (solo `start_without_authorization` y `workshop_absorption`) | — | sí | — | — | — |
| `work-order-allocations.index\|show` | sí | sí | sí | — | — |
| `work-order-allocations.store\|update\|confirm\|destroy` | — | — | sí | — | — |
| Facturar por responsable (`invoices.store`, existente) | — | — | sí | — | — |
| Costos y margen (`work-orders.view-economics`, existente) | — | — | — | — | — |

* **Sin acceso:** el mecánico y el depósito no ven siniestros ni documentos (datos personales y pólizas). `claim-documents.destroy` queda solo para el administrador.
* **Reparto y costos:** el reparto muestra importes de venta, no costos. No requiere `view-economics`, y el resumen económico de la OT sigue protegido como hoy.
* **Auditoría:**
   * usan `Auditable`: `Insurer`, `InsurerContact`, `Claim`, `ClaimDocument` (metadatos), `InsurerAuthorization` y sus ítems, `BudgetClientAcceptance`, `InternalException`, `WorkOrderAllocation` y sus líneas, y también `Budget` (hoy no auditado);
   * las descargas de documentos se registran con `AuditLogger::record` (evento nuevo `downloaded`);
   * la lista de modelos auditados de `CLAUDE.md` 6.19 se actualiza en la misma rama.

### Documentos privados de siniestros (E, aprobada)

1. **Disco dedicado** (propuesto `tenant_private`) con `'serve' => false` y raíz preparada para el aislamiento por taller (§3.7). Sin URL pública, `temporaryUrl` ni mecanismos de descarga directa: toda descarga pasa por la API y sus controles de autorización.
2. **Ruta interna** generada por el servidor (UUID), nunca con el nombre original. El nombre original va solo en los metadatos.
3. **Validación:** extensión, tipo MIME real y tamaño. PDF, JPG, PNG y WEBP; sin SVG ni HTML. Límite provisorio de 10 MB por archivo, a validar con talleres. Se registra el `sha256`.
4. **Descarga solo por controller:** permiso `claim-documents.download`; `scopeBindings`; el archivo se resuelve **por su registro en la base**, nunca por una ruta enviada por el cliente; `Content-Disposition: attachment` con nombre saneado y `X-Content-Type-Options: nosniff` (reutilizar `FileResponse`). Un documento dado de baja no se descarga (404).
5. **Auditoría:** subida y baja con `Auditable`; cada descarga con `AuditLogger::record` y el evento nuevo `downloaded` (usuario, IP, agente, documento, siniestro). **Ningún Resource devuelve `path`** ni otra ruta interna de almacenamiento.
6. **Aislamiento entre talleres:** la base y la raíz de archivos son del taller. Un id de documento de A responde 404 en B, y el archivo de A no se puede leer con la raíz de B.
7. **Fuera de alcance:** **[Riesgo]** el antivirus queda como riesgo técnico pendiente documentado (la validación no lo sustituye) y **[Pendiente]** la retención legal depende de G10.
8. **Lo existente no cambia:** el disco `local` y su configuración, y el funcionamiento de fotos, firmas, logo y favicon (ver P8 en §3.7).

### Pruebas de acceso y fuga

* **Por endpoint:** 403 con un rol sin el permiso. Se prueba con un rol propio, no con el administrador (patrón de `tests/Feature/Access`).
* **Documentos:** un documento de otro siniestro por URL anidada → 404 (`scopeBindings`). Descarga sin permiso → 403. Documento dado de baja → 404. La descarga deja un registro `downloaded` en `audit_logs`. La respuesta nunca trae `path` ni URL pública. Un SVG, un HTML o un archivo con extensión que no coincide con su MIME real → 422.
* **Mecánico:** los listados de recepción y OT no exponen datos del asegurado.
* **Entre talleres:** suite de aislamiento de 3.12, con los nuevos modelos incluidos (un siniestro, una autorización y un documento de A son invisibles e inutilizables desde B).

## 9. Plan incremental con criterios de aceptación (Propuesta)

Tres líneas: **E**, correcciones técnicas independientes; **T**, infraestructura SaaS; **M**, módulo funcional. Cada entrega va en su propia rama desde `origin/main` y termina con tu revisión. No se encadenan automáticamente.

```mermaid
flowchart LR
  E0[E0 composer.lock resuelto] --> E1[E1 docs]
  E0 --> E2[E2 recordatorios]
  E0 --> E3[E3 correlativos]
  E0 --> E4[E4 decimales]
  E0 --> E5[E5 aceptación cliente]
  E0 --> T0[T0 spike tenancy]
  T0 --> T1[T1 config en BD]
  T1 --> T2[T2 central + identificación]
  T2 --> T3[T3 colas/cache/scheduler]
  T3 --> T4[T4 storage]
  T4 --> T5[T5 ciclo de vida]
  T5 --> T6[T6 migrar instalación]
  E0 --> M1[M1 tipo de cliente]
  M1 --> M2[M2 aseguradoras]
  M2 --> M3[M3 siniestros]
  M3 --> M4[M4 documentos]
  E3 --> M2
  M3 --> M5[M5 responsabilidad por línea]
  M4 --> M6[M6 autorizaciones]
  M5 --> M6
  E5 --> M7[M7 bloqueo de OT + excepciones]
  M6 --> M7
  M7 --> M8[M8 reparto]
  M8 --> M9[M9 facturas por responsable]
  G1{{Validación G1}} -.-> M10[M10 deducible facturado]
  M9 --> M10
  M9 --> M11[M11 reportes y avisos]
  T4 --> P8T[Fotos y firmas a privado P8]
  P8T --> T6
  G3{{Validación G3 y V17}} -.-> M12[M12 retenciones de IVA]
```

**Versión 3:** M12 (retenciones) no depende de las otras entregas del módulo. Sirve también para las facturas a aseguradoras que ya se emiten editando el borrador, y solo espera las precisiones de V17. M10 tiene ahora una modalidad candidata (neta, §6.6); la respuesta escrita del contador (V21) sigue siendo requisito. La línea E (E0–E5) quedó completa el 2026-10-28.

E1, E2, E4 y E5 no dependen entre sí. La línea T no bloquea a la M. Producción SaaS requiere T6, y T6 requiere la migración de fotos y firmas a privado (P8). M10 se implementó el 2026-10-30 con un interruptor apagado y se encendió el 2026-11-25, después de V21 y del ajuste de V16 (handoff 2.89). M6 necesita la respuesta de V2 para cerrar la carga de importes (P7). Además: la habilitación comercial de siniestros con deducible mayor a 0 depende de G1 (A), y el circuito de corrección de repartos facturados (M8–M9) depende de G5 (P6): si G5 exige nota de crédito, se revisa antes de implementarlo.

### Línea E: correcciones independientes

#### E0 · `composer.lock` — resuelto el 2026-10-27 (P1)

* **Resultado:** Se descartaron los cambios locales de parche. El lock commiteado (`9ca9faf`) coincide con `vendor/`; 374 tests en verde (406 s). Actualizar dependencias queda para una tarea `chore/` aparte, con la suite completa.

#### E1 · Discrepancias documentales — hecha el 2026-10-28 (`docs/discrepancias-e1`)

* **Resultado:** Handoff §14: deudas #14 (disco `local` con `serve`), #15 (fotos y firmas públicas, P8) y #16 (antivirus), y tabla 14.1 con D1–D10 reverificadas. D1, D5 y D10 quedan sin acción o resueltas, D2 se resuelve aquí, y D3, D4, D6, D7, D8 y D9 esperan decisión. `CLAUDE.md` §7 lista las deudas abiertas
* **Objetivo:** Registrar D1–D10 en el handoff §14 y alinear `CLAUDE.md` §7 (deuda #13 abierta), sin cambiar código. Registrar también las deudas aprobadas: disco `local` con `serve` activo sin uso (E), fotos y firmas con URL pública (P8, prioridad la firma) y antivirus fuera de alcance (E)
* **Afecta:** `CLAUDE.md`, `docs/handoff.md`
* **Aceptación:** Cada discrepancia con su evidencia y "a decidir"
* **Revisión:** Lectura del diff

#### E2 · Recordatorios al destinatario correcto — hecha y mergeada el 2026-10-28

* **Resultado:** El recordatorio queda `skipped` con el motivo "La factura está a nombre de otro destinatario." Se compara sin el dígito verificador, así CI y RUC de la misma persona coinciden; sin documento del cliente se avisa como antes. El reenvío manual sigue permitido. Handoff 2.54
* **Objetivo:** Que una factura con `customer_tax_id` distinto del documento del cliente no genere recordatorios al dueño
* **Decisión previa:** Propongo registrar el aviso como `skipped` con el motivo "destinatario distinto del cliente". Es el mecanismo existente, sin email nuevo
* **Afecta:** `NotificationReminderService::invoiceReminders`, tests de notificaciones
* **Pruebas:** Factura a crédito editada → `skipped`; factura sin editar → aviso como hoy
* **Aceptación:** Suite en verde; ningún cambio de contrato

#### E3 · Correlativos con bloqueo — hecha y mergeada el 2026-10-28

* **Resultado:** `DocumentSequenceService` y migración `000056`. Diferencia con lo previsto: el valor inicial se crea en el **primer uso** de cada serie (máximo id + 1), no en la migración, que queda solo con la estructura; se saltan los códigos ya usados y un repetido responde `409 DOCUMENT_CODE_CONFLICT`. Concurrencia probada en MySQL (8 × 25 códigos, sin repetidos). Handoff 2.55
* **Objetivo:** Reemplazar los 6 generadores `max(id)+1` sin bloqueo por un generador por serie, sin cambiar el formato de los códigos (política de §6.4, P4)
* **Afecta:** `BudgetService`, `WorkOrderService`, `PurchaseService`, `PartService`, `ServiceCatalogService`, `DiagnosticItemTemplateService`. No afecta facturas, `REC-`, `ENT-` ni `PAG-`
* **Migraciones:** Tabla `document_sequences` (`key` único, `next_value`). El valor inicial se calcula en la migración con SQL (máximo id + 1, incluidas las eliminadas), sin llamar a la aplicación
* **Diseño:** Contador leído y actualizado con bloqueo de la fila de la serie dentro de la misma transacción del alta: un alta fallida revierte el incremento. Solo se serializan las altas de la misma serie. Un duplicado imprevisto responde 409 controlado, nunca 500
* **Riesgo:** Bajo. Se aceptan huecos excepcionales (no se garantiza continuidad en códigos no fiscales)
* **Pruebas:** Formato idéntico; continuidad con los códigos existentes; altas concurrentes de la misma serie y de series distintas (concurrencia real en MySQL; SQLite no la reproduce); rollback del contador ante un alta fallida; respuesta 409 ante un duplicado imprevisto
* **Aceptación:** Mismos códigos para los mismos escenarios; `DatabaseSeederTest` en verde

#### E4 · Decimales del presupuesto — hecha y mergeada el 2026-10-28

* **Resultado:** Migración `000057` con `down()` protegido. Además: topes de validación y `BUDGET_AMOUNT_OUT_OF_RANGE` (422) para que ningún importe dé 500, y el alta y la edición del ítem en una transacción. Verificada en MySQL. Handoff 2.56
* **Objetivo:** Pasar `budgets.subtotal|tax|total` y `budget_items.unit_price|total` de `decimal(10,2)` a `decimal(14,2)`
* **Migraciones:** `ALTER` que amplía columnas (sin pérdida)
* **Riesgo:** Bajo. Hay que verificar el `down` (podría truncar si hay importes grandes)
* **Pruebas:** Presupuesto de 150.000.000 Gs se guarda y recalcula igual con BCMath
* **Aceptación:** Suite en verde; contrato sin cambios

#### E5 · Trazabilidad de la aceptación del cliente — hecha y mergeada el 2026-10-28

* **Resultado:** Tabla `budget_client_acceptances` (migración `000058`), inmutable, con `owner_amount` (subtotal sin IVA) desde E5. Body opcional y sin histórico para los presupuestos anteriores. `Budget` auditado. Handoff 2.57
* **Objetivo:** `budget_client_acceptances` (sin campos de aseguradora todavía), body opcional en `approve`/`reject` y `Auditable` en `Budget`
* **Afecta:** `BudgetService::approve|reject`, `BudgetController`, Request nuevo, `ShowBudgetResource`
* **Migraciones:** Tabla nueva
* **Pruebas:** `approve` sin body igual que hoy, más una fila; con canal inválido → 422; reabrir conserva el historial
* **Aceptación:** Tests de presupuestos existentes en verde sin modificarlos

### Línea T: infraestructura SaaS

| Entrega | Alcance | Migraciones | Riesgos | Aceptación / revisión |
|---|---|---|---|---|
| **T0** Spike (no se mergea) | Instalar `spatie/laravel-multitenancy` en una rama descartable, con la versión elegida según P2 (§3.13); medir antes la línea base de S13; identificación, conexión y un job | Central mínima | Incompatibilidad con Sanctum o Spatie Permission, o con el harness de tests | Informe con S1–S13, versión y justificación, y mediciones con los umbrales de G; suite completa + pruebas de aislamiento. Si falla un criterio crítico, se detiene y se consulta. **La dependencia se aprueba aparte**. **Hecho el 2026-10-28/29** con la versión 4.2.1 (historial 2.58 y 2.80): los críticos se cumplen; no se cumplen S8 (jobs), S10 y S13 (unos 30–45 ms por request, con mitigaciones a probar). La dependencia sigue sin aprobar |
| **T1** Configuración del taller en la base — hecha el 2026-11-01 (handoff 2.78) | `company.*`, tasa de IVA, remitente y horarios de avisos a `system_settings`, con el `.env` como valor por defecto | Ninguna (la tabla existe) | Los PDF y emails deben leer la configuración nueva | Mismos PDF y totales con los valores por defecto; tests de PDF en verde. Sirve también sin SaaS |
| **T2** Central e identificación | Base central, `tenants`, `IdentifyTenant`, conexión dinámica, errores `TENANT_*` | Centrales | Orden de middleware y rutas públicas | Suite actual en verde en contexto de un taller; suite de aislamiento (tokens, ids, `exists`) |
| **T3** Colas, cache, permisos, scheduler | Jobs con taller, limpieza de contexto, prefijo de cache, recordatorios por taller | `jobs` en la central | Contexto que queda pegado en el worker | Tests de job y de cache entre talleres; un worker procesa jobs de A y B alternados sin cruces |
| **T4** Storage por taller | Raíces `tenants/{id}`, disco privado dedicado (E), helper de rutas y adaptación de las raíces de branding, fotos y firmas (siguen públicas en esta entrega) | Ninguna | URLs públicas existentes | Archivos de A no accesibles por rutas de B |
| **Tarea P8** Fotos y firmas a privado | Tarea independiente después de T4: migrar primero las firmas de entrega y después las fotos de recepción y de diagnóstico; contrato de la API y frontend (descarga con token) | Según el diseño de esa tarea | Cambio de contrato con el frontend; URLs ya compartidas dejan de funcionar | Se aprueba e implementa por separado. **Requisito antes del primer taller comercial** |
| **T5** Ciclo de vida | Comandos de alta, suspensión (bloqueo total y reversible, P9), baja, `tenants:migrate`, backup y restauración, y procedimiento operativo de exportación asistida (runbook) | Centrales | Fallas a mitad de una migración | Alta desde cero y restauración probadas en un entorno de prueba. Suspensión: 403 `TENANT_SUSPENDED` en todas las rutas, avisos en cola → `failed` con motivo `Taller suspendido` y reenviables tras reactivar, tokens conservados |
| **T6** Migrar la instalación actual | Taller #1 apuntando a la base `synctaller`, plan de vuelta atrás | Ninguna en la base del taller | Pérdida de jobs pendientes si no se vacía la cola | Ensayo en una copia; checklist firmado por vos antes de producción, que incluye la tarea P8 resuelta |

### Línea M: módulo funcional

| Entrega | Alcance y archivos | Migraciones | Depende de | Pruebas | Aceptación / revisión |
|---|---|---|---|---|---|
| **M1** Tipo de cliente — hecha el 2026-10-29 (handoff 2.59) | `Client` (`kind`, `business_name`, `address`, `display_name`), Store/Update Request por tipo, `ClientResource`/`ShowClientResource`, `display_name` en lugar de las concatenaciones de nombre del cliente (§2.2: factura, PDF, reportes, mantenimiento, recepciones, avisos e historial del vehículo en `VehicleHistoryController`); búsquedas por `business_name` en los seis controllers de §4.1 (incluido `DiagnosticController`, solo para el cliente); baja de cliente vinculado | `clients`: columnas nuevas y nombre/apellido nulos | E0 (resuelto) | Alta de persona sin `kind` igual que hoy; empresa con "Seguros S.A."; validaciones condicionadas por `kind`; cambio de tipo bloqueado; `display_name` de persona idéntico al texto actual en cada punto reemplazado; en el historial del vehículo, `vehicle.client.full_name` idéntico al actual para una persona y igual a `business_name` (vía `display_name`) para una empresa; búsqueda por razón social en cada listado, incluida la de un cliente empresa desde diagnósticos; la búsqueda por nombre y apellido y los filtros existentes responden igual que hoy; la búsqueda del mecánico en diagnósticos sin cambios | Tests de clientes y facturas sin modificar, en verde. **No se crean empresas en producción hasta adaptar el frontend** (P3). La validación del RUC y los requisitos fiscales de la factura a empresas siguen pendientes |
| **M2** Aseguradoras — hecha el 2026-10-29 (handoff 2.60) | Modelos `Insurer` e `InsurerContact`, `InsurerService`, Requests, Resources, controllers, rutas, permisos, `InsurerException`, seeder de ejemplo; `notifications_enabled = false` en el cliente vinculado (D) | `insurers`, `insurer_contacts` | M1, E3 | Alta con `client_id` o con datos; errores `INSURER_*`; avisos desactivados en ambos caminos de alta y reactivables desde la ficha; 403 por rol; auditoría | `WorkshopRolesTest` y `DatabaseSeederTest` (dos corridas) en verde. **Antes:** verificar el impacto de desactivar los avisos de un cliente existente que se usa en otros flujos (D) |
| **M3** Siniestros — hecha el 2026-10-29 (handoff 2.61) | `Claim`, `ClaimService` (sincronizado con la recepción), rutas, permisos, `ClaimException`; recepción con `claim` en el detalle | `claims` | M2 | 1:1 con recepción; recepción cerrada → `RECEPTION_CLOSED`; sincronización con entrega y anulación; número duplicado | Tests de recepciones y entregas existentes en verde |
| **M4** Documentos privados — hecha el 2026-10-29 (handoff 2.62) | Disco privado dedicado sin `serve` (E), `ClaimDocument`, subida, descarga con `FileResponse`, helper de rutas por taller, `AuditEvent::DOWNLOADED` | `claim_documents` | M3 | MIME real, extensión y tamaño (10 MB provisorio; SVG y HTML rechazados); nombre interno UUID y `sha256`; descarga con y sin permiso; documento dado de baja → 404; registro `downloaded`; ningún Resource con `path`; sin URL pública | Archivos solo bajo la raíz privada. Disco `local`, fotos, firmas y branding sin cambios |
| **M5** Responsabilidad por línea — hecha el 2026-10-29 (handoff 2.63) | `budget_items.responsibility`, validación con o sin siniestro, Resource del ítem | Columna nueva con default | M3 | Sin siniestro, `insurer` → 422; ítems existentes quedan `owner` | Tests de presupuestos sin cambios |
| **M6** Autorizaciones — hecha el 2026-10-29 (handoff 2.64) | `InsurerAuthorization` e ítems, `InsurerAuthorizationService` (versiones, sustitución, invalidación en `reopen`/`cancel`), vínculo con documentos | Dos tablas | M4, M5 | Total, parcial, rechazo; ítem de otro presupuesto; tope por importe y por cantidad (`INSURER_AUTHORIZATION_EXCEEDS_BUDGET`, P7); inmutabilidad; reabrir invalida; nueva versión con documento cuando la aseguradora acepta más | Escenarios sembrados por estado (regla de seeders). **Antes de cerrar la carga:** unidad de los importes (con o sin IVA) validada externamente (P7) |
| **M7** Bloqueo de OT y excepciones | `InternalException` (solo `start_without_authorization` y `workshop_absorption`, C), verificación en `createFromBudget`, re-aceptación con evidencia, campos de aseguradora en las aceptaciones (`owner_amount` calculado, autorización y deducible), advertencias de B y P5 | `internal_exceptions`; columnas en las aceptaciones | M6, E5 | OT bloqueada sin autorización; con excepción permitida y consumida; la excepción no reemplaza la aceptación (Ejemplo 3); aceptación desactualizada; re-aceptación por deducible mayor; advertencia de la OT y del extra; particular sin cambios | **Revisión del flujo completo hasta la OT** |
| **M8** Reparto | Refactor `WorkOrderSaleBreakdown` (test de igualdad primero), `WorkOrderAllocation` y porciones (capa A) con deducible separado (capa B), generación con tope por `budget_item`, edición, confirmación con R1–R7 y resumen previo, bloqueo siniestro → OT → reparto, versiones y corrección con `ALLOCATION_HAS_INVOICES` detallado (P6) | Dos tablas | M7 | Cada regla R1–R7 con su caso de falla; ejemplos 1–4 como tests; deducible nulo → `CLAIM_DEDUCTIBLE_UNKNOWN`; deducible repartido entre varias OT (secuencial en SQLite; concurrencia en MySQL como prueba aparte); absorción con excepción; extra no asignable a la aseguradora | El particular no persiste reparto (R10); los tests del cierre no cambian. **Circuito de corrección sujeto a G5** (P6) |
| **M9** Facturas por responsable | `POST work-orders/{wo}/allocations/{allocation}/invoices`, `allocation_id`/`allocation_line_id`, R8–R9 en generación y emisión, rechazo de toda OT que requiere reparto en `/invoice`, regla de cantidad 1 (Ejemplo 5), bloqueo de facturación por deducible mayor a 0 y bloqueo de entrega por deducible mayor a 0 o nulo (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, A), `currentInvoices`, `invoices[]`/`invoices_count` (F), entrega, historial del vehículo y demás componentes de §7.1 | Columnas nulas en `invoices` e `invoice_items` | M8 | Criterios de §7.1: OT con siniestro → `WORK_ORDER_REQUIRES_ALLOCATION_INVOICING` antes y después de confirmar; particular con JSON idéntico (snapshot); dos facturas sin duplicar (`WORK_ORDER_ALREADY_INVOICED`); cliente sin porciones → `ALLOCATION_CLIENT_NOT_RESPONSIBLE`; deducible mayor a 0 → `ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED` y entrega rechazada con `DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, incluido el caso de una factura del dueño emitida con deducible 0, el deducible cambiado después a un valor mayor a 0 y ninguna factura vigente a la aseguradora; el mismo caso con el deducible cambiado a nulo → entrega rechazada con `DELIVERY_CLAIM_DEDUCTIBLE_PENDING`; deducible informado igual a 0 → este control no bloquea; emitir con reparto sustituido → 409; anular y volver a facturar; entrega con contado y crédito mezclados; `invoice` heredada igual; claves sin `invoices.show` ausentes; anuladas excluidas; recordatorio a la aseguradora `skipped` y nunca al dueño | Tests de facturas, pagos, entregas, historial, reportes y avisos existentes en verde sin modificarlos. `invoice` documentada como heredada en `CLAUDE.md`. **Revisión económica** |
| **M10** Deducible facturado — hecha el 2026-10-30 (handoff 2.75); encendida el 2026-11-25 con V16 (handoff 2.89) | Modalidades validadas de `deductible_billing_mode`; habilita facturar y entregar siniestros con deducible mayor a 0. **Versión 3:** primera modalidad `net_of_deductible` (§6.6), con la modalidad en el siniestro (valor por defecto de la aseguradora), conversión del deducible a base, porciones `owner_deductible`, línea «Deducible de siniestro N.º …» y entrega sin el bloqueo de A para esa modalidad | `claims.deductible_billing_mode`; valor nuevo en el enum de porciones | M9, **G1** (respondida en parte), V15, V16, V21 | Ejemplo 7 como test; deducible con y sin IVA según V15; deducible mayor que lo cubierto según V16; siniestro con modalidad nula sigue bloqueado (A); deducible repartido entre dos OT (R7) | Respuesta del contador por escrito (V21). Requisito para habilitar comercialmente el deducible mayor a 0 (A) |
| **M11** Reportes y avisos — reportes hechos el 2026-10-30 (handoff 2.71); los avisos a la aseguradora esperan V7 | Cuentas por cobrar por tipo de destinatario, resumen del siniestro (presupuestado → cobrado), avisos a la aseguradora (plantillas, contacto de facturación y preferencias por tipo de aviso, D) | Ninguna prevista | M9 | Etiquetas nuevas en `ReportExportService::LABELS` | CSV y PDF de reportes en verde. Las comunicaciones a aseguradoras dependen de la decisión comercial (D) |
| **M12** Retenciones de IVA y renta **[Versión 4]** | Registrar las retenciones que el cliente practica sobre una factura emitida **a crédito**, como cancelación sin movimiento de caja (V17, respuestas del 2026-11-24). **Cualquier cliente** puede retener, no solo las aseguradoras. Propuesta: tabla `invoice_withholdings` con `invoice_id`, `tax` (`vat\|income`: IVA o renta), `amount` (guaraníes enteros, **el importe del comprobante, cargado por el cajero**), `certificate_number` y `certificate_stamp_number` (número y timbrado del comprobante, emitido por la DNIT), `withheld_at`, `status` (`registered\|cancelled`), `registered_by` y anulación con motivo, como el pago. **Un comprobante puede cubrir varias facturas** (se paga más de una en el mismo acto): una fila por factura con el mismo número de comprobante. Para el IVA, la API sugiere el 30 % del IVA de la factura (IVA 10 = total ÷ 11), que el cajero puede cambiar; para la renta no hay sugerencia. El monto mínimo a partir del cual se retiene no se valida: se registra lo que dice el comprobante. El saldo de la factura pasa a ser total − pagos − notas de crédito − retenciones vigentes (`Invoice::balance()`). El recibo `REC-` muestra la retención descontada. Fuera de la caja: no suma en `payments/summary`. Reportes de cobros con la retención aparte. `Auditable`. Tratamiento contable (crédito fiscal): fuera de SyncTaller | `invoice_withholdings` | Ninguna del módulo. Aprobar el diseño | Solo facturas emitidas a crédito (contado → 422); retención mayor al saldo → 422; retención + pago cancelan la factura; un mismo comprobante en dos facturas; el mismo comprobante, impuesto y factura dos veces → 409; anular la retención reabre el saldo; resumen de caja sin cambios | Tests de pagos, caja, notas de crédito y reportes existentes en verde sin modificarlos. Error codes propuestos `INVOICE_NOT_WITHHOLDABLE`, `INVOICE_WITHHOLDING_EXCEEDS_BALANCE` y `INVOICE_WITHHOLDING_DUPLICATE`. Permisos propuestos `invoice-withholdings.store\|cancel` (cajero); la consulta, con `invoices.show` |

> **Regresión en cada entrega:** suite completa, `DatabaseSeederTest` (sembrar dos veces) y `WorkshopRolesTest`. Cada fase actualiza `CLAUDE.md`, `docs/handoff.md` y `README.md` en la misma rama, como pide `CLAUDE.md` §2.

## 10. Validaciones pendientes, decisiones aprobadas y riesgos

**Cierres internos del 2026-10-29** al final de esta sección: V21 (respondió un dueño de taller que también lleva la contabilidad), V9, G6–G9, V1, V2, V4, V6–V8 y V12. El 2026-10-28 llegaron las primeras respuestas a G1–G5 (tabla «Respuestas recibidas», abajo); G6–G10 y V1–V14 siguieron sin respuesta hasta el 2026-11-24. Ninguna validación se considera completada por la aprobación de las decisiones internas de §10.2. **Al 2026-12-07:** la contadora respondió el 2026-11-24 y cumplió V21 (abajo), el usuario cerró V3, V5 y V13 («Cierres del usuario», abajo). **El 2026-12-11** un asesor legal respondió la parte legal de V14 («Respuesta del asesor legal», abajo): no queda ninguna validación externa abierta.

### 10.1 Validaciones externas (Respondidas en parte)

#### Preguntas G1–G10

| # | Asunto (contador, talleres o aseguradoras) | Qué parte depende | Qué puede avanzar sin la respuesta |
|---|---|---|---|
| G1 | Tratamiento fiscal del deducible: ¿una factura o dos, qué concepto, qué tasa, si el importe incluye IVA? (contador y talleres; complementa si la aseguradora acepta una factura neta del deducible) | M10; conversión del deducible a base sin IVA. **Camino crítico:** requisito para habilitar comercialmente la facturación y la entrega de siniestros con deducible mayor a 0 (A) | Todo M1–M9; el deducible se reparte pero no se factura; solo se facturan siniestros con deducible 0 |
| G2 | Destinatario de la factura: ¿aseguradora o asegurado? ¿Y en siniestros de tercero? | A quién se asignan por defecto las líneas cubiertas en M8 | El mecanismo (factura por responsable); el destinatario es un dato de la línea |
| G3 | Retenciones de IVA o renta por parte de las aseguradoras | Pagos parciales con comprobante de retención (posterior) | Todo: el saldo queda visible como pendiente |
| G4 | Anticipos: ¿exigen factura o recibo? ¿Cómo se imputan? | Módulo de anticipos (posterior) | Todo |
| G5 | Notas de crédito y obligación de SIFEN. ¿Es válido anular una factura emitida y entregada, o corresponde una nota de crédito? | Validez fiscal del circuito de corrección de repartos facturados (P6): si exige nota de crédito, el circuito se revisa antes de implementarlo. También afecta a la anulación vigente (6.10) | Todo; la corrección sigue siendo anular (sin pagos, o después de anular los pagos) |
| G6 | ¿Autorizan por línea o por importe total? | Interfaz de carga (M6); el modelo por línea cubre los dos casos (total = una línea por ítem). **No** responde si se puede autorizar más de lo presupuestado (ver V1) | M6 completo |
| G7 | Tarifas acordadas, descuentos y repuestos provistos por la aseguradora | Convenios (posterior); repuestos sin costo para el taller | Todo; el descuento por línea de la factura ya existe |
| G8 | Forma y plazo de liquidación (por OT o periódica) | Facturas consolidadas de varias OT (posterior) | M9 por OT; `payment_term_days` en la aseguradora |
| G9 | Coaseguro | Más de una aseguradora por siniestro (posterior) | Todo: el reparto ya admite N responsables; el MVP limita a uno |
| G10 | Plazo legal de conservación de documentos fiscales | Baja de talleres (T5), retención de documentos de siniestros (E) y acceso durante la suspensión (P9) | Todo lo demás |

#### Respuestas recibidas (2026-10-28) (Registro)

Transcripción de las respuestas del cuestionario. **Las dio un dueño de taller que también lleva la contabilidad** (V21, 2026-10-29): valen como base; se busca igual la confirmación completa de un contador. Ese cuestionario numera distinto: su G2 (retenciones) es la G3 de esta especificación, su G3 (anticipos) es la G4 y su G4 (notas de crédito y SIFEN) es la G5. No se indicó quién respondió (V21).

| # | Respuesta | Efecto en la especificación | Queda abierto |
|---|---|---|---|
| G1 | • Con deducible se emiten **dos facturas**: una a la aseguradora por la parte que le corresponde y otra al dueño por el deducible. «Todo esto ocurre con la OT de la aseguradora».<br>• En la factura del dueño, el deducible va con un concepto específico, como «Deducible de siniestro N.º 123».<br>• Sobre el IVA del deducible: «siempre es el mismo IVA», aunque en otros países puede ser distinto.<br>• La modalidad puede variar según la aseguradora y la póliza. | Modalidad neta candidata para M10 (§6.6, Ejemplo 7). Modalidad en el siniestro con la de la aseguradora por defecto (§4.3) | V15 (IVA incluido o no y tasa), V16 (deducible mayor que lo cubierto), V20 (documentación de la modalidad), V21 |
| G2 | • Se factura a nombre de **quien paga**.<br>• El pago queda a nombre de quien figura en la factura.<br>• En un siniestro de responsabilidad civil de un tercero, se factura a **la aseguradora del responsable**. | Confirma el diseño: en M8, las porciones cubiertas van por defecto a la aseguradora del siniestro, y en siniestros de tercero esa es la aseguradora del responsable. Sin cambios | — |
| G3 | • Las aseguradoras retienen el **30 % del IVA (10 %)**, como retención virtual que se registra.<br>• El taller la registra como crédito fiscal.<br>• La factura es a crédito. Cuando se paga, se cancela con un recibo que **resta la retención**. | Entrega nueva M12 (§9). El tratamiento contable queda fuera de SyncTaller | V17 |
| G4 | Por un anticipo se emite una **factura de anticipo** y después el resto contra el trabajo. Sin respuesta sobre cómo se descuenta el anticipo en la factura final | Sigue fuera del MVP | V22 |
| G5 | • Una factura rechazada o cuestionada, aunque esté pagada en parte, se corrige con una **nota de crédito** a favor de la aseguradora. El plazo es de «un año».<br>• SIFEN todavía no es obligatorio.<br>• Que SyncTaller no emita notas de crédito al principio no tiene consecuencias por ahora, y se acepta otro procedimiento autorizado mientras tanto. | P6 (corregir anulando) en revisión (§5.7); propuesta P10 (§10.3) | V18, V19 |
| G6–G10 | Sin respuesta al 2026-10-28. G10 se respondió el 2026-11-24 (ver «Respuestas de la contadora», abajo) | — | Todas |

#### Precisiones surgidas de las respuestas (V15–V22) (Respondidas el 2026-11-24)

| # | Pregunta | A quién | Qué parte depende |
|---|---|---|---|
| V15 | ¿El importe del deducible de la póliza ya incluye el IVA? ¿La tasa es siempre 10 %? | Contador y aseguradoras | Conversión del deducible a base (M10) |
| V16 | Si el deducible supera lo que cubre la aseguradora (por ejemplo, cubre 300.000 y el deducible es 500.000), ¿el dueño paga solo hasta lo cubierto o el deducible completo? ¿La aseguradora recibe factura? | Contador y talleres | M10 |
| V17 | • ¿Retienen solo las aseguradoras o también otras empresas?<br>• ¿Hay retención de renta además de la de IVA?<br>• ¿El comprobante de retención virtual tiene un número que haya que registrar?<br>• ¿Se retiene una vez por factura o en cada pago parcial?<br>• ¿Puede haber retención en una factura al contado? | Contador | M12 |
| V18 | Mientras SyncTaller no emita notas de crédito, ¿cuál es el «otro procedimiento autorizado» (nota de crédito en talonario, en otro sistema)? ¿El plazo de un año es para emitir la nota de crédito? | Contador | P6, P10 |
| V19 | ¿Se puede anular una factura emitida que la aseguradora todavía no recibió, o siempre corresponde una nota de crédito? | Contador | P6 y la anulación vigente (6.10) |
| V20 | ¿Qué documento justifica la modalidad del deducible de un siniestro? ¿Alcanza con la póliza o el convenio? | Contador y aseguradoras | M4 (tipo de documento), M10 |
| V21 | ¿Quién dio estas respuestas? M10 exige la confirmación escrita del contador antes de habilitar el deducible mayor a 0 | Usuario | M10, M12 |
| V22 | ¿Cómo se descuenta la factura de anticipo en la factura final, sin duplicar importes ni IVA? | Contador | Anticipos (posterior) |

#### Otras validaciones surgidas de las decisiones

| # | Pregunta | A quién | Decisión relacionada |
|---|---|---|---|
| V1 | «¿Una aseguradora puede autorizar un importe o una cantidad superiores a lo presupuestado por el taller? ¿En qué circunstancias y cómo se documenta?» Independiente de G6 | Talleres y aseguradoras | P7 (tope) |
| V2 | ¿En qué unidad (con o sin IVA) comunican las aseguradoras los importes autorizados? | Aseguradoras y contador | P7 (carga en M6) |
| V3 | ¿Qué proporción de los siniestros tiene deducible mayor a 0? ¿Les sirve el MVP sin M10? **Cerrada el 2026-12-07** (abajo) | Talleres | A |
| V4 | ¿Hace falta una tolerancia para diferencias chicas a cargo del dueño? ¿Es aceptable volver a consultarlo? | Talleres | B |
| V5 | ¿La normativa de defensa del consumidor (Ley 1334/98) exige consentimiento previo para cobrar más de lo presupuestado? No se da por confirmado. **Cerrada el 2026-12-07** (abajo) | Asesor legal | B |
| V6 | ¿Las autorizaciones suelen ser verbales antes del documento? ¿Cuánto tarda el documento? | Talleres y aseguradoras | C (tiempos de facturación) |
| V7 | ¿Conviene enviar recordatorios a las aseguradoras, con qué texto y a qué contacto? | Decisión comercial, con talleres y aseguradoras (relacionado con G8) | D, M11 |
| V8 | Tamaño real de los documentos (para confirmar o ajustar el límite provisorio de 10 MB). ¿Las aseguradoras exigen algún formato o canal? | Talleres y aseguradoras | E |
| V9 | Infraestructura de producción (hosting, servidor de base, red) y volumen esperado de talleres y usuarios | Decisión comercial y técnica, no definida | G, P2 |
| V10 | Algoritmo del dígito verificador del RUC; ¿la factura a una empresa exige dirección? **Cerrada:** la dirección, el 2026-11-24 (abajo); el dígito verificador, módulo 11 de la SET, se valida desde el 2026-12-07 (historial 2.140) | Contador o documentación oficial de la SET | P3, M1 |
| V11 | ¿Algún código interno (por ejemplo `COM-` o `REC-`) tiene exigencia legal de numeración continua? No se da por confirmado que no | Contador | P4 |
| V12 | ¿Exigen complementario para daños ocultos? ¿Es operativo cuando se trata de un solo repuesto? | Talleres y aseguradoras | P5 |
| V13 | ¿Se comparten hoy las URLs de fotos y firmas con clientes o peritos? Requisitos de protección de imágenes y firmas de clientes en Paraguay. **Cerrada el 2026-12-07** (abajo) | Talleres; asesor legal | P8 |
| V14 | Obligaciones de conservación y acceso a documentos fiscales y datos personales durante una suspensión, y plazos. Términos comerciales de la suspensión (aviso, gracia, solo lectura). La parte fiscal se respondió el 2026-11-24 y la comercial se decidió el 2026-11-26 (bloqueo total, sin etapas; historial 2.94); la legal, sobre datos personales, la respondió un asesor legal el 2026-12-11 (historial 2.142) | Contador o asesor legal; decisión comercial | P9 |

#### Cierres internos (2026-10-29) (Aprobado)

Preguntas que no necesitan un contador ni un asesor legal: el usuario las cerró como decisiones de producto. Se revisan con el uso real; no cambian ninguna decisión de §10.2.

| # | Cierre |
|---|---|
| V21 | Las respuestas del 2026-10-28 (G1–G5) las dio **un dueño de taller que también lleva la contabilidad** del taller: valen como base. Por recomendación, igual se busca la respuesta correcta y completa de un contador; su parte fiscal (IVA del deducible, retención del 30 %, nota de crédito y su plazo) sigue sin validar y M10 y M12 siguen exigiendo la confirmación escrita del contador |
| V9 | Muchos talleres a futuro, pocos al principio. Estándar de desarrollo y pruebas: **10 talleres** para las pruebas de carga, migraciones y aislamiento de la línea T (al menos 3 dentro de la suite), con el volumen de datos de ejemplo por taller. Hosting, servidor de base y red se deciden antes de T6 |
| G6 | El modelo por línea de M6 cubre los dos casos (una autorización total es una línea por ítem) |
| G7 | Tarifas, convenios y repuestos provistos por la aseguradora, fuera del MVP; el descuento por línea de la factura ya existe |
| G8 | MVP: una factura por OT, con `payment_term_days` de la aseguradora; la factura consolidada de varias OT queda para después |
| G9 | MVP: una aseguradora por siniestro (sin coaseguro); el reparto ya admite N responsables |
| V1, V12 | Siguen las reglas conservadoras aprobadas: tope de lo autorizado en lo presupuestado (P7) y presupuesto complementario para lo que deba cubrir la aseguradora (P5). La práctica de los talleres podrá relajarlas |
| V2 | Quien carga la autorización declara si el importe incluye IVA (`amounts_include_tax`, M6) |
| V4 | Sin tolerancia automática, como decidió B |
| V6 | Cubierto por la excepción `start_without_authorization` (M7) |
| V7 | Sin recordatorios a las aseguradoras por ahora (decisión D); se revisa en M11 |
| V8 | Se mantiene el límite de 10 MB; se ajusta con el uso |

**Al 2026-10-29 seguían pendientes con un profesional** (ver las respuestas del 2026-11-24, abajo): contador, G1, V15, V16 y V20 (deducible), G3 y V17 (retenciones), G4 y V22 (anticipos), V18 y V19 (notas de crédito), V11 (numeración legal) y la parte de V10 sobre la dirección en la factura; asesor legal, V5, G10, V14 y la parte legal de V13. **Siguen pendientes con talleres** (no bloquean): V3 y la práctica de V13. El dígito verificador del RUC (V10) se toma de la documentación oficial de la SET al implementarlo. Ninguna bloquea M8, P10 ni M9 con deducible 0.

#### Respuestas de la contadora (2026-11-24) (Registro)

Transcripción del cuestionario del 2026-10-29 respondido por **una contadora** (confirmado por el usuario el 2026-11-24; los datos de quien responde quedaron en blanco en el documento). **Cumple V21:** es la confirmación escrita de un contador que pedían M10 y M12. No hubo comentarios sobre las preguntas cerradas internamente, que se mantienen. Quedaron sin respuesta V3 (talleres), V5 (asesor legal) y V13 (talleres y asesor legal), que el usuario cerró el 2026-12-07 (abajo). Las decisiones que siguieron son del usuario (historial, sección 2.83).

| # | Respuesta | Decisión o efecto |
|---|---|---|
| V15 | El deducible de la póliza generalmente **no incluye el IVA**, salvo que las condiciones particulares digan lo contrario (por ejemplo, «IVA incluido»). La tasa es 10 % | Confirma 6.31: el IVA del deducible se indica en cada siniestro. Mejora propuesta: «no incluye» como valor inicial |
| V16 | El dueño paga únicamente el valor real del daño o de la reparación, nunca el deducible completo. La aseguradora recibe factura. La factura del taller está gravada por el IVA (10 %) | Decisión del usuario («lo más conveniente»): el deducible que se factura en una OT es **como máximo lo cubierto** por la aseguradora en ella. Lo que sobra del deducible no se cobra. La aseguradora recibe factura por lo que le quede; si no le queda nada, no hay factura en cero. Reemplaza el rechazo `ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED` |
| V17 | • Otras empresas también pueden retener. Hay retenciones de **IVA y de renta**.<br>• El comprobante de retención tiene numeración con **timbrado emitido por la DNIT**.<br>• La retención de IVA se aplica a las operaciones **a crédito**, también cuando se pagan una o más facturas a crédito en el mismo acto, y solo si el total de las facturas pagadas en ese acto supera un monto establecido.<br>• Las aseguradoras retienen IVA o renta a sus proveedores de servicios, como los talleres. | M12 rediseñada (§9): cualquier cliente, IVA o renta, número y timbrado del comprobante, un comprobante para varias facturas, solo a crédito, importe cargado por el cajero (decisión del usuario) y sin validar el monto mínimo |
| V18 | Las notas de crédito se timbran junto con las facturas; hoy son documentos electrónicos o virtuales. Lo recomendable es emitir la nota de crédito antes del cierre del ejercicio | El timbrado de la nota registrada (6.28) pasa a ser obligatorio. El plazo es una recomendación: a lo sumo un aviso, sin bloqueo |
| V19 | Se puede anular una factura que la aseguradora no recibió si emisor y receptor están de acuerdo, o si no fue declarada en los impuestos del mes. Lo más conveniente es emitir siempre nota de crédito | Decisión del usuario (la práctica general con cualquier empresa): la anulación queda solo para las facturas **emitidas en el mes en curso** (todavía no declaradas), con el motivo de siempre; después corresponde una nota de crédito (6.28) |
| V20 | Respaldan la modalidad el **contrato y la póliza**. Se presentan el formulario de denuncia firmado, la cédula de identidad del declarante y los documentos respaldatorios de los daños | Tipos de documento nuevos en el siniestro: contrato y cédula del declarante (los demás ya existen) |
| V22 | Se factura primero el anticipo y después otra factura solo por el saldo, o se emite una factura a crédito por el total y los pagos se documentan con recibos | Anticipos sigue fuera del MVP. La segunda forma ya funciona hoy (factura a crédito y recibos `REC-`) |
| V10 | Todas las facturas deben consignar todos los datos del cliente: dirección, teléfono y correo electrónico | Decisión del usuario: **no bloquea** la emisión. La factura guarda y muestra teléfono y correo además de la dirección, y la API informa los datos que faltan para que el frontend avise. El dígito verificador del RUC sigue pendiente de la documentación de la SET |
| V11 | Los recibos no son timbrados pero tienen numeración correlativa. Declaran la factura que cancelan, la forma de pago (contado o crédito), la fecha y los detalles del siniestro | `REC-` ya es correlativo y sin huecos (los pagos se anulan, no se borran). El recibo agrega la condición de la factura y el siniestro con su póliza |
| V14 y G10 | Los documentos fiscales se conservan **5 años**. El proveedor tecnológico debe garantizar el acceso, la exportación y la integridad de la información antes de eliminarla. La suspensión se estructura en etapas: aviso, gracia y solo lectura | Plazo de retención de la baja de un taller (T5): 5 años. La exportación antes de borrar y la suspensión por etapas revisan P9 (bloqueo total) en la línea T. Decisión comercial del 2026-11-26 (historial 2.94): se mantiene el bloqueo total; la plataforma conserva la base 5 años después de la baja y el taller puede pedir una exportación asistida mientras está suspendido y durante esos 5 años. No cambia este módulo |

#### Cierres del usuario (2026-12-07) (Aprobado)

Decisiones del usuario sobre las preguntas que seguían sin respuesta (historial 2.139). Ninguna cambia una regla ni el código. La parte legal de V14, que quedó abierta ese día, se respondió el 2026-12-11 (abajo).

| # | Cierre |
|---|---|
| V3 | Sin efecto: la pregunta medía si el MVP servía sin facturar ni entregar los siniestros con deducible (decisión A). M10 está encendida por defecto desde el 2026-11-25 (historial 2.89): se facturan y se entregan con o sin deducible |
| V5 | Sin consulta legal: el sistema se respalda en la regla vigente de B (aceptación del dueño sin tolerancia automática, R5 de las reglas 6.27). Si una norma exigiera otra forma de consentimiento, se abre una tarea nueva |
| V13 | Sin traba legal, según el usuario: se sigue como está. Las fotos y las firmas son privadas desde P8 (historial 2.106) y la pantalla las muestra por la API, sin URL pública |

#### Respuesta del asesor legal: V14, datos personales (2026-12-11) (Aprobado)

Marco citado: Ley N.º 7593/2025 de Protección de Datos Personales (exigible desde noviembre de 2027, tras 24 meses de adecuación), Ley N.º 125/91 y Código Civil. Confirma P9 y la conservación de 5 años; los ajustes son del procedimiento operativo, no del código (historial 2.142).

| Tema | Respuesta | Efecto en el sistema |
|---|---|---|
| Consentimiento y aviso | No hace falta pedir consentimiento para conservar: hay bases legales propias (ejecución del contrato, obligación legal de conservar 5 años, defensa ante reclamos). Tampoco hace falta avisar a los clientes por la suspensión, si los datos no se usan para otros fines | Ninguno. La app no usa los datos para fines comerciales y la suspensión descarta los avisos |
| Datos por tipo | Nombre y documento: se conservan (facturación). Contacto: solo como archivo pasivo, sin marketing. Firmas: se conservan como prueba. Fotos de vehículos: se conservan si documentan daños o siniestros; si muestran personas identificables o datos irrelevantes, conviene borrarlas o recortarlas | Las fotos con personas quedan como responsabilidad del taller que las carga: no hay control en la app |
| Durante la suspensión | Resguardo pasivo: sin uso operativo, disponibles solo para auditorías, requerimientos o reclamos. Se mantienen la seguridad y la confidencialidad | Lo cumple el bloqueo total de P9. Fotos y firmas son privadas desde P8 |
| Derechos del titular | Acceso, rectificación o supresión: respuesta en 30 días corridos como máximo. Se puede denegar la supresión de lo vinculado a obligaciones fiscales o contractuales, explicando el motivo, y suprimir el resto | Procedimiento nuevo en el runbook de producción, para el taller suspendido o dado de baja, que no puede entrar a la app |
| Brechas de seguridad | Desde noviembre de 2027, una brecha se notifica en 72 horas | Procedimiento nuevo en el runbook de producción |
| Plataforma | El proveedor SaaS actúa como encargado del tratamiento, bajo instrucciones del taller, y debe mantener el aislamiento de los datos | Una base y un storage por taller (línea T). Los pedidos sobre datos de un taller los hace el taller |
| Al cumplirse los 5 años | Si no hay litigios pendientes, los datos se borran de forma segura, también las copias de respaldo, o se anonimizan de forma irreversible | El borrado a los 5 años del runbook, más la retención de 30 días de los backups |

#### Confirmaciones de la contadora: C1–C4 (2026-12-11) (Aprobado)

Respuestas a las confirmaciones opcionales del cuestionario sobre las decisiones tomadas con sus respuestas del 2026-11-24. Las cuatro decisiones se mantienen: no cambia ninguna regla ni el código (historial 2.143).

| # | Respuesta | Decisión |
|---|---|---|
| C1 (V16) | Si el deducible absorbe todo lo cubierto, a la aseguradora no le queda nada a cargo y **no recibe factura**. «La aseguradora recibe factura» vale solo cuando le queda un remanente (presupuesto 1.000.000 y deducible 500.000: 500.000 a cada uno) | Confirmada la regla de M10 (6.31) |
| C2 (V19) | Mantener el criterio: anular solo dentro del período, antes de declarar; fuera de él, nota de crédito. No se extiende hasta el vencimiento de la declaración del mes siguiente. Con factura electrónica (SIFEN) la cancelación tiene además una ventana de 48 horas (o 120 horas, según el medio de emisión) desde la aprobación | Confirmado el límite del mes de emisión. SIFEN está fuera de alcance (6.10): la ventana se considera si algún día se integra |
| C3 (V10) | El RUC (con el nombre o la razón social) es indispensable si el cliente pide factura con RUC. Teléfono y correo no son requisitos fiscales. La dirección conviene exigirla en la ficha de una empresa con RUC, pero no debe bloquear una venta | Confirmado: el RUC/CI bloquea la emisión y dirección, teléfono y correo solo avisan. Decisión del usuario: la dirección del cliente sigue opcional, también en las empresas |
| C4 (V17) | IVA: el agente retiene el 30 % del IVA de la factura. Renta: no hay una tasa única (depende de la resolución y del régimen); se registra el importe de la constancia. Para conciliar conviene registrar también el RUC del agente, la fecha de la constancia, su tipo (física o electrónica) y el monto base, con el desglose por factura | Confirmado: sin sugerencia para la renta. Decisión del usuario: no se agregan campos. El RUC del agente es el de la factura (`customer_tax_id`), la fecha es `withholding_date` y el desglose es una retención por factura; el tipo y el monto base quedan en el comprobante, porque el tratamiento contable está fuera de SyncTaller (6.33) |

### 10.2 Decisiones aprobadas (2026-10-27) (Aprobada)

Decisiones internas, aprobadas una por una. Su aprobación no resuelve las validaciones externas de §10.1.

| # | Decisión | Resumen de lo aprobado | Dónde se aplica |
|---|---|---|---|
| **Revisión de la especificación** |  |  |  |
| A | Facturación de siniestros con deducible | Solo se factura con deducible informado e igual a 0. Con deducible mayor a 0 el reparto se confirma, pero no se emite ninguna factura de la OT ni se entrega por el flujo habitual hasta M10 (control explícito `DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, 422, independiente de las facturas existentes); sin excepción de entrega. Deducible nulo: el reparto no se confirma y la entrega se rechaza con el mismo control. G1 se consulta ya y es requisito comercial. No se supone ninguna modalidad fiscal | §1, §5.1, §5.2, §6.6, §7.1, M9, M10 |
| B | Aceptación del dueño | Control estricto (R5) sin tolerancia automática; tope = conceptos del dueño + su parte de lo no autorizado + extras aprobados; re-aceptación con evidencia; resolución por re-aceptación, absorción o complementario; la absorción nunca sube el tope; advertencia visible en la OT; regla de consumo 6.7 sin cambios | §4.4, §5.4, §5.5, R5, M7, M8 |
| C | Excepción `exceed_authorization` | Eliminada. Ninguna excepción sube lo asignado o facturado a la aseguradora por encima de su autorización; si acepta más, nueva versión de la autorización con evidencia | §4.4, §5.3, R3, §8 |
| D | Avisos a aseguradoras | Cliente vinculado con `notifications_enabled = false` al crear o vincular; reactivable; no es una prohibición; el dueño nunca recibe recordatorios por facturas de la aseguradora; comunicaciones específicas en M11 | §4.2, §7.1, M2, M11 |
| E | Documentos privados | Disco dedicado sin `serve`, sin URLs ni `temporaryUrl`; resolución por registro; validación MIME, extensión y tamaño (10 MB provisorio); UUID y `sha256`; auditoría con `downloaded`; 404 entre talleres y en bajas; disco `local` sin cambios (deuda registrada); antivirus como riesgo pendiente | §3.7, §4.3, §8, M4 |
| F | Facturas de la OT | `invoice` heredada = última vigente; `currentInvoices()`, `invoices[]` e `invoices_count` (solo vigentes, solo con `invoices.show`); mismo criterio en el historial; documentar `invoice` como heredada en M9 | §7.1, §7.3, M9 |
| G | Umbral de rendimiento del spike | Combinado: p95 ≤ máx(15 ms, 10 % de la base); públicos ≤ 15 ms; suite ≤ +20 % (487,2 s); superar obliga a investigar y mitigar, no descarta; la seguridad prevalece | §3.13, T0 |
| **Especificación** |  |  |  |
| P1 | `composer.lock` | Resuelta: se descartaron los cambios locales (no se commiteó el lock modificado) | §2.1, E0 |
| P2 | Paquete de tenancy | Spike con `spatie/laravel-multitenancy` en rama descartable; versión elegida al iniciar (último parche 4.2.x con ≥ 2 semanas); versión fija; S1–S13 y G; detenerse ante un fallo crítico; no aprueba la dependencia; acoplamiento acotado | §3.13, T0 |
| P3 | Nombre y apellido de empresas | Nulos solo para empresas; `business_name` y `display_name` (también en el historial del vehículo); búsquedas por razón social; ninguna empresa en producción antes de adaptar el frontend; tests de igualdad para personas | §4.1, §7.1, M1 |
| P4 | Correlativos no fiscales | Se aceptan huecos (sin garantía de continuidad); contador en la misma transacción con bloqueo de fila por serie; ocho series internas; 409 ante un duplicado imprevisto | §6.4, E3 |
| P5 | Extras en siniestros | A cargo del dueño, salvo absorción autorizada; lo que deba cubrir la aseguradora va a un complementario; advertencia antes de confirmar el extra; un complementario no corrige un extra ya consumido | §5.5, §5.6, R4, M7 |
| P6 | Corrección de un reparto | Exige resolver todas las facturas vigentes de la versión anterior; 409 `ALLOCATION_HAS_INVOICES` con detalle; resumen previo a confirmar; trazabilidad; **sujeta a G5**. Corregida por P10 (2026-10-29): las emitidas se acreditan con nota de crédito registrada; cuenta el facturado neto | §5.7, M8 |
| P7 | Tope de la autorización | Por línea, en importe y en cantidad; el exceso va a un complementario; pregunta externa V1 (no G6); unidades explícitas en M6 | §4.4, §5.3, M6 |
| P8 | Fotos y firmas públicas | Deuda de seguridad; tarea independiente después de T4, primero la firma; resuelta antes del primer taller comercial; ningún tipo nuevo de archivo en `public` salvo branding | §3.7, §9 (tarea P8), T6 |
| P9 | Taller suspendido | Bloqueo total y reversible, también en rutas públicas; avisos en cola → `failed` con `Taller suspendido`; pantalla específica en el frontend; exportación asistida a pedido como procedimiento operativo, también después de la baja, con la base conservada 5 años. Confirmado el 2026-11-26 tras V14: sin etapas ni solo lectura (historial 2.94) | §3.5, §3.9, §3.12, §7.3, T5 |
| **Revisión del spike T0 (aprobadas el 2026-11-01; handoff 2.80)** |  |  |  |
| TD1 | Paso 0 | Medición en una rama descartable, antes de T2. Hecha | Historial 2.80 |
| TD2 | Versión del paquete | `spatie/laravel-multitenancy` 4.2.3 desde el 2026-11-09, cuando cumple dos semanas; se repite el paso 0 con esa versión | §3.13, T2 |
| TD3 | Dominio | `tenants.domain`, sin tabla de dominios | §3.1, §3.2 |
| TD4 | Id del taller | Entero | §3.1 |
| TD5 | Estados | `active` y `suspended` en T2; `provisioning` y `cancelled` en T5; el mantenimiento es un dato aparte | §3.1, §3.9 |
| TD6 | Hora de recordatorios | Por taller, recorriendo los activos cada minuto | §3.5 |
| TD7 | Reintentos de jobs | Hasta 6 horas | §3.5, §3.11 |
| TD8 | `X-Tenant` | Eliminada; hosts reales también en local y tests | §3.2 |
| TD9 | Rendimiento | Los umbrales de G no cambian; conexión persistente solo en la central | §3.3 |
| TD10 | Fallo cerrado | `DB_DATABASE` vacío en producción | §3.3 |
| TD11 | Taller cancelado | `404 TENANT_NOT_FOUND` | §3.2 |
| **Versión 3 (aprobadas el 2026-10-29)** |  |  |  |
| P10 | Corrección de facturas emitidas | Se registra la nota de crédito emitida fuera del sistema, en cualquier factura emitida; por línea y parcial, sin superar lo no acreditado de la línea ni el saldo pendiente (para acreditar lo cobrado se anulan antes los pagos); baja el saldo y el facturado neto de la porción; la anulación vigente no cambia hasta V19; emitir notas de crédito desde SyncTaller queda para SIFEN. Pendientes V18 y V19 | §5.7, P6, M8, M9 (entrega propia) |

### 10.3 Tareas internas pendientes

* **Antes de M2:** verificar el impacto de desactivar los avisos de un cliente existente que ya se usa en otros flujos (D).
* **Al iniciar T0:** revisar el changelog de `spatie/laravel-multitenancy` (4.2.2 y 4.2.3 incluidas), elegir y registrar la versión (P2) y medir la línea base de S13 (G).
* **E1 (handoff):** registrar la deuda del disco `local` con `serve` activo (E), la deuda de seguridad de fotos y firmas públicas (P8), el antivirus como riesgo pendiente (E) y la discrepancia entre `CLAUDE.md` §7 y la deuda #13.
* ~~**M7–M8:** definir el nombre del campo de la advertencia de B en la API.~~ Hecho en M7: `owner_amount_warning`.
* **M8:** la concurrencia real del deducible compartido se prueba en MySQL, fuera de la suite SQLite.

#### Propuestas de la versión 3

| # | Propuesta | Recomendación | Depende de |
|---|---|---|---|
| M10 | Modalidad neta del deducible (§6.6): modalidad en el siniestro, porciones `owner_deductible` descontadas de lo cubierto y línea propia en la factura del dueño | Implementada el 2026-10-30 detrás del interruptor `insurer.deductible_net_mode` (handoff 2.75): V15 se indica en cada siniestro y el deducible va en la misma factura del dueño. V21 se cumplió el 2026-11-24 y V16 se implementó el 2026-11-25 (el deducible facturado, como máximo lo cubierto): desde entonces el interruptor está encendido por defecto (handoff 2.89) | G1, V15, V16 (respondidas) |
| M12 | Retenciones de IVA y renta como cancelación sin caja (§9, rediseñada en la versión 4) | Implementada el 2026-11-24 (historial 2.84, reglas 6.33) | G3, V17 (respondidas) |

### 10.4 Riesgos

* **Regresión económica:** el refactor del detalle de venta (M8) y la generalización de la entrega (M9) tocan código estable. Mitigación: test de igualdad antes del refactor y tests existentes sin modificar.
* **Frontend fuera de sincronía:** M1 y M9 cambian tipos. Mitigación: campos aditivos, `invoice` heredada y coordinación antes de crear la primera empresa.
* **Contexto de taller pegado en los workers (T3):** mitigación con tests de jobs alternados y limpieza explícita.
* **Datos personales en documentos:** almacenamiento privado, permisos restringidos y descargas auditadas. Sin antivirus (riesgo técnico pendiente).
* **Fotos y firmas con URL pública permanente (P8):** una URL filtrada no se puede revocar hasta migrar el archivo. Mitigación: tarea P8 antes del primer taller comercial, con la firma primero.
* **Utilidad comercial del MVP (A):** **cerrado.** M10 está encendida desde el 2026-11-25, con V21 y V16 respondidas (historial 2.89), y V3 se cerró sin efecto el 2026-12-07.
* **Validez fiscal de la corrección (P6, P10):** la corrección usa notas de crédito emitidas fuera del sistema y registradas (P10). Falta confirmar con el contador el procedimiento autorizado y el plazo (V18) y si la anulación de una factura no recibida sigue siendo válida (V19).
* **Saldos de aseguradoras sin retenciones (M12):** hasta registrar la retención, las facturas a aseguradoras quedan con un saldo pendiente que nunca se cobra. Esto afecta los recordatorios, los reportes de cobros y la entrega con facturas a crédito.
* **Desvío de alcance:** convenios, coaseguro y liquidaciones quedan fuera de forma explícita.

## 11. Orden recomendado para comenzar

1. **E0:** resuelto (P1).
2. **En paralelo y sin código:** enviar G1–G10 y V1–V14 (§10.1) a un contador, a un asesor legal y a dos o tres talleres que trabajen con aseguradoras. Es lo que más tarda. **G1 es el camino crítico** (A) y G5 condiciona la corrección de repartos (P6).
3. **Versión 3:** pedir las precisiones V15–V22, que surgieron de las primeras respuestas (§10.1), y la confirmación escrita del contador (V21).
4. **E1–E5:** hechas el 2026-10-28, en el orden E2, E3, E4, E5, E1, cada una en su rama y con tu revisión.
5. **M12** (retenciones), si se aprueba el diseño de la versión 4: no depende del resto del módulo.
6. **T0:** spike de tenancy (descartable) con las condiciones de P2 y los umbrales de G, e informe de resultados. La dependencia se aprueba aparte; ante un fallo crítico, me detengo y te consulto.
7. **M1**, coordinado con el frontend; después M2 → M3 → M4 → M5 → M6 → M7, con revisión en M7 (flujo hasta la OT).
8. **T1–T5** en paralelo a M, según la capacidad disponible; después de T4, la **tarea P8** (fotos y firmas a privado, primero la firma).
9. **M8 → P10 → M9** (revisión económica): la corrección de repartos facturados usa las notas de crédito registradas (P10). **M10** solo con G1 respondida. **M11** al final.
10. **T6** (primer taller comercial) cuando T1–T5, la tarea P8 y el MVP estén aprobados. Los siniestros con deducible mayor a 0 no se habilitan comercialmente sin M10.

---

Punto de control: la especificación termina aquí. Las decisiones técnicas de §10.2 están aprobadas. P10 se aprobó el 2026-10-29; M10 (neta) está implementada y encendida desde el 2026-11-25, y M12 (versión 4) está implementada. La parte fiscal de §10.1 la respondió una contadora el 2026-11-24, V3, V5 y V13 se cerraron el 2026-12-07 y el módulo está completo y en el servidor desde el 2026-12-07 (historial 2.137). Ningún paso de implementación empieza sin tu autorización.
