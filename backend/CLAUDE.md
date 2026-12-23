# CLAUDE.md — Backend (API Laravel)

Reglas para trabajar en `backend/`. Las generales del monorepo (metodología, Git, documentación) están en el
[`CLAUDE.md`](../CLAUDE.md) de la raíz.

| Documento | Para qué |
|---|---|
| [`docs/reglas-de-negocio.md`](../docs/reglas-de-negocio.md) | **Reglas de negocio vigentes** con sus `error_code` (numeración 6.N) |
| [`docs/deuda-tecnica.md`](../docs/deuda-tecnica.md) | Deuda técnica conocida y discrepancias |
| [`docs/historial.md`](../docs/historial.md) | Por qué se decidió cada cosa |

Si una regla contradice al código, **el código manda**: registrar la discrepancia en la deuda técnica y avisar, en lugar de
"corregir" por cuenta propia. La deuda técnica no se corrige sin decisión previa del usuario.

---

## 1. Convenciones obligatorias

* La lógica de negocio va en **Services**; los Controllers solo reciben, autorizan, llaman al Service y devuelven
  un Resource con `ApiResponse`.
* Reutilizar Requests, Resources, Enums y excepciones existentes antes de crear nuevos.
* Mantener el **contrato público de la API** (formato de respuesta, nombres de campos, `error_code`, códigos HTTP).
* Estados y tipos formales siempre con **Enum** (`BudgetStatus::APPROVED`, nunca `'approved'`). Ojo: comparar enums
  con enums (`in_array($x, [Enum::A], true)`), nunca contra strings.
* Errores de negocio: excepción de dominio con `error_code` y `422` (o `409` en conflictos). Nunca `500` ni trazas.
* No cambiar rutas, permisos ni contratos sin justificación funcional.
* No refactorizar código estable por estilo. No modificar módulos terminados sin necesidad demostrable.
* No agregar dependencias sin evaluar necesidad y compatibilidad.
* No cambiar el esquema ni crear migraciones por iniciativa propia: proponerlas.
* **Las migraciones no llaman a código de la aplicación** (Services/Models): solo estructura.
* **Nombres de índices y claves foráneas: hasta 64 caracteres** (límite de MySQL). Los tests locales usan SQLite, que no
  tiene ese límite (la CI corre también sobre MySQL 9.7: job `backend-tests-mysql`, historial 2.129): si el nombre automático (`tabla_columna_foreign`) es largo, darle uno propio (`indexName:`). Probar la
  migración nueva en MySQL antes de darla por terminada.
* Dinero y cantidades con **BCMath** sobre strings (`App\Support\Decimal::round`), nunca `float`.
* Operaciones sobre varios registros en `DB::transaction`; concurrencia con `lockForUpdate`.
  Orden de bloqueo: OT → línea → `part_stocks`; OT → recepción (recálculo de estado); factura → pago;
  recepción → entregas; compra → `part_stocks`; compra → pago a proveedor; recepción → siniestro; presupuesto → autorización de la
  aseguradora → documentos del siniestro; presupuesto u OT → excepción interna; siniestro → OT → reparto → excepción; siniestro → OT → reparto → factura; factura → nota de crédito; factura → retención;
  facturas del lote de pago (por id) → serie de lotes → cobros (CON-03, la serie antes porque el cobro nace con su lote);
  cuenta bancaria → conciliación → movimiento conciliado (CON-04; anular un movimiento lee sus marcas con `sharedLock`);
  factura → saldo a favor al aplicar, y factura → aplicación → saldo a favor al anularla; saldo a favor → sesión de caja
  al devolver; factura → nota de crédito → saldo a favor; cobros del lote → lote → saldo a favor (COB-07, reglas 6.53);
  OT → facturas de anticipo de la OT (por id) → factura final, y OT → factura al emitir o anular una factura de anticipo
  (COB-08, reglas 6.54);
  documento → serie de códigos (siempre última).
* **Códigos internos** (`BUD-`, `OT-`, `COM-`, `REP-`, `SRV-`, `DIA-`, `ASE-`, `SIN-`): salen de `DocumentSequenceService::create()`
  (serie en `App\Enums\DocumentSeries`, contador en `document_sequences`), nunca de `max(id) + 1`. El contador de la
  serie se bloquea dentro de la transacción del alta (un alta fallida no consume el número), se saltan los códigos ya
  usados y un repetido igual responde `409 DOCUMENT_CODE_CONFLICT`. Puede haber huecos: no son documentos fiscales.
  La fila de cada serie se crea en el primer uso con el máximo id + 1. Una serie nueva se agrega al enum.
* Documentos emitidos (cierre económico, factura emitida, pago, entrega, movimiento de inventario, compra recibida,
  pago a proveedor) son
  **inmutables a nivel de modelo**: solo se anulan o se corrigen con otro registro.
* **Patrón de anulación (SEG-03, historial 2.154):** toda entidad que se anula guarda `cancelled_at`, `cancelled_by`,
  `cancellation_reason` (obligatorio, 3 a 1000 caracteres) y `cancellation_reason_code` (opcional, enum
  `CancellationReasonCode`). Usa `CancelInvoiceRequest` (`reason`, `reason_code`, `reasonCode()`), un permiso
  `<recurso>.cancel` aparte del de registro (por defecto del administrador, SEG-02) y su Resource devuelve las cuatro
  claves (`CancellationReasonCode::present()`). Una tabla nueva se agrega a `CancellationTraceTest`, que lo exige.
* Rutas anidadas con `scopeBindings()` (grupo global en `routes/api.php`); si el parámetro hijo **no** es una relación
  del padre, usar `->withoutScopedBindings()` en esa ruta.
* Actualizaciones parciales con `PATCH`.
* Resources: `XResource` para listados, `ShowXResource` para detalle. `$this->when()` no se resuelve dentro de
  colecciones anidadas (`->map()`): agregar claves condicionales a mano.
* Mensajes al usuario en español; código, clases, campos y `error_code` en inglés.

### Permisos

* Cada Controller implementa `HasMiddleware` con `permission:<recurso>.<acción>` por método.
* El nombre del permiso del middleware debe existir **exactamente** en `RolesAndPermissionsSeeder`. El rol
  `administrador` pasa todo por `Gate::before` (`AppServiceProvider`), así que un nombre mal escrito no se nota con el
  admin: probar con un rol propio (ver `tests/Feature/Access`).
* Roles del taller en `RolesAndPermissionsSeeder::workshopRoles()`; `WorkshopRolesTest` verifica que todos sus
  permisos existan.
* `EndpointPermissionTest` (VAL-03, historial 2.209) exige un `permission:` existente en toda ruta de `/api` (salvo su
  lista `WITHOUT_PERMISSION`, con el motivo de cada una) y que los permisos financieros y de siniestros de los roles
  coincidan con la [matriz](../docs/matriz-permisos.md), copiada en `tests/Fixtures/permission-matrix.php`: una ruta
  nueva o un cambio de la matriz actualiza esos dos lugares.

### Entorno (Windows / Laragon)

* Tests: `php artisan test` o `vendor/bin/phpunit` (SQLite en archivo, `database/testing.sqlite`: migra y siembra roles y
  permisos una vez por ejecución, cada test en una transacción; no sembrarlos en `setUp`). Todo test corre en un
  taller de prueba (`Tests\TestCase`, historial 2.93) registrado en la base central (otro archivo,
  `database/testing-central.sqlite`); los de varios talleres usan `Tests\Concerns\UsesTenantDatabases`. La suite `Feature` de `phpunit.xml` corre también
  sobre MySQL 9.7 en la CI (job `backend-tests-mysql`, deuda #29, historial 2.129); la suite `SQLite`
  (`tests/Feature/Tenancy` y `SeedingTenantTest`) solo sobre SQLite. Un test fuera de `Tenancy` no depende del motor:
  `sum()` de un decimal devuelve `1800000.00` en MySQL (normalizar con `Decimal::of`), MySQL reordena las claves de
  una columna JSON y compara textos sin distinguir mayúsculas (`utf8mb4_unicode_ci`). Si `pdo_sqlite` está deshabilitado:
  `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit`. Los tests no necesitan red:
  `phpunit.xml` fija `EMAIL_DNS_CHECK=false` (sin consulta DNS de emails) y `uncompromised()` se simula con `Http::fake`.
  También desactiva la sincronización a disco de SQLite (`DB_SQLITE_SYNCHRONOUS`, `DB_SQLITE_JOURNAL_MODE`, conexión
  `sqlite` de `config/database.php`).
* No editar archivos con `Get-Content`/`Set-Content` de PowerShell 5.1: corrompen UTF-8 y agregan BOM. Usar las
  herramientas de edición.
* Servidor local: `php artisan serve` en `127.0.0.1:8000` (lo levanta `npm run dev` desde la raíz). Si se usa un vhost,
  **Nginx**, no Apache: con Apache (PHP como módulo multihilo) algunos requests concurrentes corrían sin el `.env` y
  fallaban con `APP_ENV=production` (el frontend los veía como CORS; deuda técnica #12). No usar `config:cache` en
  desarrollo: los tests correrían contra MySQL.
* CORS y Sanctum solo admiten el origen de `FRONTEND_URL` y `SANCTUM_STATEFUL_DOMAINS` (por defecto `localhost:5173`).
* **Zona horaria:** la aplicación corre en hora de Paraguay (`APP_TIMEZONE`, por defecto `America/Asuncion`; historial 2.79) y
  la base guarda esa hora. La API sigue enviando las fechas con hora en UTC (`Z`). En un test de horario, simular un
  instante absoluto en UTC: en la zona de la aplicación, "las 22:00" pasaría también con la zona equivocada.
* No ejecutar `migrate:fresh`, `db:wipe` ni seeders de datos de ejemplo sobre la base de desarrollo sin pedido
  explícito (ver el `README.md` de la raíz, "Base de datos").
* **Catálogo inicial** (reglas 6.35, historial 2.116): los datos paramétricos (marcas y modelos, categorías de servicio,
  servicios, plantillas de diagnóstico, planes de mantenimiento, checklist, categorías de repuestos) viven en
  `database/data/catalog/*.php`, cada ítem con una **clave estable que no se cambia nunca**; `CatalogSeeder` los siembra
  y registra cada clave en `catalog_seeds`. Solo agrega: nunca modifica ni borra lo del taller. Un ítem nuevo del
  catálogo va a esos archivos con una clave nueva (no a un seeder) y llega a los talleres con `tenants:seed --catalog`.
* **Seeders de ejemplo:** un seeder por módulo, registrados en `DemoSeeder` (`DatabaseSeeder` = roles + catálogo +
  demo). La demo nunca entra en un taller comercial: en producción solo en uno con `tenants.is_demo`. El flujo del taller sale de
  `database/seeders/ExampleScenarios.php` (un escenario por recepción y su estado final); cada seeder recorre los
  escenarios y hace su parte **por los Services** (nunca `create()` directo de documentos), con el usuario del rol que
  corresponde y el reloj en la fecha del evento (`ExampleScenarios::travel`). `DatabaseSeeder` corre todo en un taller
  (`SeedingTenant`, reglas 6.34): un seeder no activa ni olvida talleres por su cuenta. Reglas:
  * Idempotentes: cada seeder omite lo que ya existe (`DatabaseSeederTest` siembra dos veces).
  * El kardex guarda el saldo acumulado y se lista por orden de carga: los movimientos de stock se siembran en orden
    cronológico (compras antes de los escenarios, ajustes al final).
  * Un estado nuevo en un enum necesita su escenario y su verificación en `DatabaseSeederTest`.
  * Los usuarios nuevos usan `TEST_PASSWORD`; el administrador principal, `ADMIN_PASSWORD`.
  * No envían emails reales: `NotificationSeeder` usa el mailer `array`.
* Notificaciones: los emails salen por cola (`QUEUE_CONNECTION=database`, en la base central desde T3, paso 4) y los
  recordatorios por el scheduler; sin `php artisan queue:work` y `php artisan schedule:run` (cada minuto) los avisos
  quedan `pending` o no se generan. En los tests la cola es `sync` y el mail `array` (`Mail::fake()` para verificar
  envíos); para probar el worker, la cola `database` de la central y `queue:work --once` (`TenantQueueTest`).

---

## 2. Arquitectura

```text
Controller (HasMiddleware) → Form Request → Service → Model/Eloquent → API Resource → ApiResponse
```

| Carpeta | Contenido |
|---|---|
| `app/Http/Controllers/Api` | 85 controllers |
| `app/Http/Requests` | Validación (mensajes en español) |
| `app/Services` | Reglas de negocio (81 services, incluido `AuditLogger`) |
| `app/Jobs`, `app/Mail`, `app/Notifications`, `app/Console/Commands` | Envío de avisos (FASE 23) |
| `app/Models` | Modelos Eloquent (muchos con `SoftDeletes`) |
| `app/Http/Resources` | Contrato JSON |
| `app/Enums` | Estados y tipos |
| `app/Exceptions` | `AppException` y una subclase por módulo |
| `app/Support/Decimal.php` | Redondeo BCMath |
| `app/Support/ImageSanitizer.php` | Re-codificación de toda imagen subida (C1, reglas 6.36): una subida de imagen nueva usa el trait `SanitizesImages` (`app/Http/Requests/Concerns`) en su Form Request y guarda el archivo de `validated()`, nunca el de `$request->file()` |
| `app/Support/Monitoring` | Monitoreo (C3, reglas 6.38): canal de log `alerts` (`AlertMailHandler`, siempre en el `stack`) que manda por correo, sin cola, cada error del log, agrupado por `AlertThrottle`; chequeos de `/up` (`HealthChecks`, evento `DiagnosingHealth`) y latidos (`Heartbeat`) |
| `app/Support/Antivirus` | Antivirus de los archivos subidos que no son imagen (C2, reglas 6.37): `clamd` por socket (`ClamdScanner`) o `none` fuera de producción (`DisabledScanner`), detrás de `VirusScanner` (`config/antivirus.php`). Una subida nueva de archivos que no son imagen usa el trait `ScansForViruses` en su Form Request, llamado al final de `after()`. Los tests usan `none` (`phpunit.xml`) o reemplazan `VirusScanner` en el contenedor |
| `app/Multitenancy/Tasks` | Tareas propias al activar un taller (línea T, historial 2.90, 2.93 y 2.96). La config está en `config/multitenancy.php` y la base central (talleres, cola y cache), en `database/migrations/central`. El taller se identifica por el host en `IdentifyTenant` (reglas 6.34) y se prepara (su base y su configuración) con `TenantRuntime::ensureReady()` (`app/Multitenancy`) (2.95); se registra con `tenants:register`, se da de alta completo con `tenants:create` (o se descarta un alta sin terminar con `tenants:discard`; T5, paso 3, 2.103), se suspende, se reactiva o se da de baja con `tenants:suspend`, `tenants:reactivate` y `tenants:cancel` (T5, paso 4, 2.104), se pasa a una base restaurada con `tenants:restore` (T5, paso 5, 2.105), su base se migra con `tenants:migrate` (T5, paso 1, 2.101), su catálogo inicial se resincroniza con `tenants:seed --catalog` (2.116) y sus firmas y fotos anteriores a P8 pasan al disco privado con `tenants:privatize-files` (P8, paso 3, 2.106); el respaldo diario es `tenants:backup` (2.113). Los discos `public` y `tenant_private` usan la raíz del taller activo (driver `tenant_local`, `TenantStorage`, T4, 2.98) y sin taller fallan: un archivo nuevo va a uno de ellos, nunca a `local` |
| `app/Multitenancy/Jobs` | Todo job es del taller (2.96): un job nuevo usa el trait `RunsInTenant` (middleware `PrepareTenant`, `retryUntil` de 6 horas, `maxExceptions = 1`) y, si deja registro en el taller al descartarse por suspensión o baja, `DiscardsForSuspendedTenant`. Despacharlo sin taller activo lanza una excepción (`RequireTenantForQueuedJobs`) |
| `app/Traits/ApiResponse.php` | `successResponse` / `errorResponse` |
| `app/Traits/FileResponse.php` | Descarga de archivos generados (PDF, CSV), de documentos subidos (`storedFileResponse`: adjunto y `nosniff`) y de imágenes privadas que la pantalla muestra (`privateImageResponse`: en línea, `nosniff` y `no-store`; firma y fotos, P8, 2.106) |
| `app/Traits/Auditable.php` | Registro automático de cambios en `audit_logs` |
| `bootstrap/app.php` | Mapeo de excepciones a JSON |
| `config/invoice.php`, `maintenance.php`, `notifications.php`, `company.php`, `insurer.php` | Parámetros de negocio (`invoice.default_tax_rate` es el IVA de presupuestos y facturas; `invoice.vat_withholding_percentage`, el porcentaje del IVA que se sugiere como retención, 6.33; `company` son los datos del taller para los PDF; `insurer.deductible_net_mode` habilita la modalidad neta del deducible, 6.31) |

### Contrato de respuesta

```json
{ "success": true, "status": 200, "message": "...", "data": {}, "errors": null, "meta": null, "timestamp": "..." }
{ "success": false, "status": 422, "message": "...", "data": null, "errors": null, "error_code": "..." }
```

* Listados: `meta.pagination` (`total`, `perPage`, `currentPage`, `lastPage`).
* `bootstrap/app.php` mapea: 400 `BAD_REQUEST`, 401 `UNAUTHENTICATED`, 403 `FORBIDDEN`, 404 `RESOURCE_NOT_FOUND`,
  405 `METHOD_NOT_ALLOWED`, 406 `NOT_ACCEPTABLE`, 415 `UNSUPPORTED_MEDIA_TYPE`, 422 `VALIDATION_ERROR`,
  429 `TOO_MANY_REQUESTS`, 500 `INTERNAL_SERVER_ERROR`, 503 `SERVICE_UNAVAILABLE`, y cualquier `AppException` con su
  propio `status` y `error_code`. Una `AppException` con estado menor a 500 no se informa (no va al log como error ni
  dispara alerta; C3, reglas 6.38). Entre ellas (`TenantException`: `TENANT_NOT_FOUND` 404, `TENANT_SUSPENDED` 403,
  `TENANT_MAINTENANCE` y `TENANT_UNAVAILABLE` 503, antes de autenticar; reglas 6.34, y `AntivirusException`:
  `ANTIVIRUS_UNAVAILABLE` 503, reglas 6.37). Solo si el request espera JSON: el middleware global `EnsureJsonResponse` fija
  `Accept: application/json` en toda ruta `api/*` (también 404/405), así que la API nunca responde HTML.
* Todo texto del query o del body que no sea UTF-8 responde `422 VALIDATION_ERROR` antes de llegar al controller
  (middleware `RejectInvalidUtf8` del grupo `api`, deuda #27, historial 2.108). La regla `string` no comprueba la codificación.
* Excepciones de dominio: `BudgetException`, `WorkOrderException`, `WorkOrderPartException`, `PartException`,
  `SupplierException`, `InventoryException`, `ServiceException`, `InvoiceException`, `PaymentException`,
  `VehicleDeliveryException`, `MaintenanceException`, `ReceptionException`, `PurchaseException`,
  `SupplierPaymentException`, `NotificationException`, `AuditException`, `VehicleCatalogException`, `ClientException`, `InsurerException`, `ClaimException`, `InsurerAuthorizationException`, `InternalExceptionException`, `AllocationException`, `TenantException`, `AntivirusException`, `CardProcessorException`, `BankReconciliationException`, `ClientCreditException` (todas extienden `AppException(message, status, errorCode, errors)`).

### Autenticación

Sanctum con tokens Bearer: `POST /api/login` (público) devuelve `data.token`; todo lo demás está bajo
`auth:sanctum`. `POST /api/logout` revoca el token actual. Los tokens no expiran (`sanctum.expiration = null`).
`GET /api/me` (sin permiso específico) devuelve `data.user` (`UserResource`, como el login) y `data.permissions` (nombres
de los permisos, ordenados; el administrador recibe todos los del guard `api` por el `Gate::before`), más
`data.mechanic` (`id`, `employee_code`, `full_name` de la ficha de mecánico vinculada, o `null`) y `data.preferences`
(preferencias visuales completas, reglas 6.21). Lo usa el frontend para hidratar la sesión y adaptar menús y botones.
`GET /api/branding` (logo del sistema) es público, como el login.

---

## 3. Roles

| Rol | Función | Accesos clave |
|---|---|---|
| `administrador` | Todo (`Gate::before`) | Exclusivo: usuarios/roles/permisos, auditoría (`audit-logs.*`), logo y datos del taller (`system-settings.update`), costos y margen (`work-orders.view-economics`), liquidar comisiones, anular entregas, timbrados, ABM de planes de mantenimiento, reportes de rentabilidad y de documentos sin copia del emisor (`reports.issuer-snapshots`, FAC-01), anular facturas, notas de crédito, retenciones, pagos, pagos a proveedores y compras (SEG-02, [matriz de permisos](../docs/matriz-permisos.md)), verificar notas de crédito y dar de baja sus adjuntos (`invoice-credit-notes.verify`, `credit-note-documents.destroy`; FAC-03), políticas de autorización y aprobación de anulaciones (`operation-policies.*`, `operation-approvals.*`, `*.approve-cancel`; SEG-04), configurar las cajas y sus usuarios autorizados (`cash-registers.store|update|destroy`, COB-01), anular movimientos de caja y aprobar el cierre con diferencia (`cash-movements.cancel`, `cash-sessions.approve-difference`; COB-03 y COB-04), anular acreditaciones y liquidaciones de tarjeta y aprobar una acreditación o liquidación con diferencia (`payment-settlements.cancel|approve-difference`, CON-02a y CON-02b), configurar las procesadoras de tarjeta (`card-processors.store|update|destroy`, CON-02b), anular lotes de pago y aprobar su anulación (`payment-batches.cancel|approve-cancel`, CON-03), anular conciliaciones (`bank-reconciliations.cancel`, CON-04), anular aplicaciones y devoluciones de saldos a favor, darlos de baja y aprobar la baja y la devolución (`client-credits.cancel|approve-cancel`, `client-refunds.approve`; COB-07) |
| `mechanic` | Ejecuta la OT | Diagnóstico (consulta y usa el catálogo de ítems), iniciar/pausar/completar OT e ítems, consumir/devolver repuestos, sus horas y comisiones, historial, estado de mantenimiento, dashboard (bloque taller) |
| `recepcionista` | Atiende al cliente | Clientes, vehículos, recepciones, checklist, presupuestos completos, registrar entregas, alertas de mantenimiento, reporte de presupuestos, avisos a clientes (consultar y reenviar), ver repuestos de la OT y registrar la respuesta del cliente a los extras, aseguradoras completas (alta, edición, estado, baja y contactos), siniestros (alta, edición y cancelación, con sus documentos: subir, listar y descargar), autorizaciones de la aseguradora (registrar y consultar) y re-aceptaciones del dueño y consulta del reparto de la OT |
| `jefe-taller` | Organiza el trabajo | OT completas, ítems, repuestos en OT (incluida la respuesta del cliente a los extras), asignación y horas de todos, diagnóstico y su catálogo de ítems, intervalos de mantenimiento por vehículo, reporte de productividad, consulta de compras, pagos a proveedores y cuentas por pagar, consulta de aseguradoras y siniestros (alta, edición y cancelación, con sus documentos: subir, listar y descargar), autorizaciones de la aseguradora (registrar y consultar) y excepciones internas (otorgar y consultar) y consulta del reparto de la OT |
| `cajero` | Cobra y paga | Facturas, pagos, resumen de caja, reportes de ventas, clientes, cuentas por cobrar y siniestros, consulta de compras, pagos a proveedores (registrar y resumen de egresos), cuentas por pagar, avisos a clientes (consultar y reenviar) y consulta de aseguradoras, siniestros (con la descarga de sus documentos), autorizaciones de la aseguradora y excepciones internas, y el reparto de la OT completo (generar, editar, confirmar y descartar el borrador), notas de crédito externas y retenciones de IVA y renta (registrar), los adjuntos de las notas de crédito (subir y descargar, FAC-03) el historial de la factura (`invoices.history`, FAC-06) la consulta de las cajas (`cash-registers.index|show`, COB-01) y sus sesiones: abrir, movimientos y cerrar con arqueo (`cash-sessions.index|show|open|close`, `cash-movements.store`; COB-02 a COB-04, siempre que figure entre los autorizados de la caja) el estado de cuenta del cliente (`clients.statement`, COB-05) y las gestiones de cobranza: registrar, editar el seguimiento y la agenda (`collection-actions.index|store|update`, COB-06) y la acreditación de los cobros: consultar, confirmar y rechazar (`payment-settlements.index|show|confirm|reject`, CON-02a), y las liquidaciones de tarjeta: registrar y adjuntar la factura-liquidación (con `payment-settlements.confirm`) y consultar las procesadoras (`card-processors.index|show`, CON-02b), y los lotes de pago: consultar y registrar, y acreditar o rechazar el lote (`payment-batches.index|show|store`, CON-03), y la conciliación contra el extracto: consultar, abrir, puntear, adjuntar y cerrar (`bank-reconciliations.index|store`, CON-04), y los reportes de pendientes, comisiones y diferencias de la acreditación (`reports.settlements`, CON-05), y los saldos a favor: consultar, aplicar a una factura y devolver dinero (`client-credits.index|show|apply|refund`, COB-07), y el estado de cuenta por aseguradora (`insurers.statement`, ASE-01) y el reporte de aseguradoras (`reports.insurers`, ASE-03). No anula: desde SEG-02 lo hace el administrador |
| `deposito` | Stock | Repuestos, proveedores, inventario, compras (registrar y recibir; anular es del administrador desde SEG-02), repuestos en OT, reporte de inventario, consulta de pagos a proveedores y cuentas por pagar |

El rol del mecánico se llama `mechanic` (no `mecanico`). El seeder crea usuarios de cada rol (`README.md` de la raíz, "Datos de prueba").
La bandeja interna (`me/notifications`) y las preferencias (`me/preferences`) no usan permisos: cada usuario ve solo
lo suyo.
