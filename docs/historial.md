# Historial de decisiones

Por qué el sistema es como es. Las reglas **vigentes** están en [`reglas-de-negocio.md`](reglas-de-negocio.md); este
documento guarda el motivo y el contexto de cada decisión. Si contradice al código o a las reglas vigentes, mandan ellos.

El repositorio arrancó como monorepo el 2026-11-24, sin el historial de Git de `synctaller-backend` y
`synctaller-frontend`. Las secciones conservan la numeración del antiguo `handoff.md` (`2.N`), porque el código y los demás
documentos la citan ("historial 2.79"). Los hashes de commit y los nombres de rama de los textos originales se quitaron:
ya no existen en este repositorio.

| Parte | Contenido |
|---|---|
| [1. Fundamentos](#1-fundamentos-secciones-1-a-253) | Visión, convenciones y módulos base (FASES 1 a 25), condensados |
| [2. Decisiones por entrega](#2-decisiones-por-entrega-secciones-254-en-adelante) | Desde el 2026-10-28: aseguradoras, T1, zona horaria, spike T0. Texto completo |
| [3. Frontend](#3-frontend) | Decisiones de la SPA |
| [Índice de decisiones](#índice-de-decisiones) | Series de siglas, decisiones por tema y decisiones técnicas que hay que tener presentes |

---

## Índice de decisiones

Índice de las decisiones técnicas y de negocio. No repite su contenido: cada fila apunta a donde está el detalle y el motivo.

### Series de decisiones

Las siglas se conservan tal como se usaron en el proyecto. Ojo: `D` (decisión de avisos) y `D1–D10` (discrepancias) son cosas distintas.

| Serie | Tema | Dónde está |
|---|---|---|
| A a G | Revisión de la especificación: deducible, aceptación del dueño, excepciones, avisos, documentos, facturas de la OT, umbrales | [Especificación](especificacion-aseguradoras.md), §10.2 |
| P1 a P9 | Propuestas de la especificación: tenancy, empresas, correlativos, extras, repartos, topes, archivos, suspensión | Especificación, §10.2 |
| P10 | Notas de crédito emitidas fuera del sistema | Especificación, §10.2; historial 2.66 |
| G1 a G10 | Preguntas externas | Especificación, §10.1 |
| V1 a V22 | Validaciones y precisiones externas, con sus cierres internos | Especificación, §10.1; historial 2.67 |
| R1 a R11 | Invariantes del reparto y la facturación | Especificación, §6.2; [Reglas de negocio](reglas-de-negocio.md), 6.27 y 6.31 |
| S1 a S13 | Criterios del spike | Especificación, §3.13; historial 2.58 y 2.80. El informe del spike (`docs/spike-t0/`) se borró el 2026-12-02, al unificar la documentación: sigue en el historial de Git |
| TD1 a TD11 | Decisiones para T2 | Especificación, §10.2; historial 2.80 |
| D1 a D10 | Discrepancias del estudio, no decisiones | [Deuda técnica](deuda-tecnica.md), 14.1 |
| #1 en adelante | Deudas técnicas | [Deuda técnica](deuda-tecnica.md) |

### Decisiones por tema

| Tema | Sección del historial |
|---|---|
| Convenciones de diseño | 1 (Fundamentos) |
| Repuestos extra con aprobación del cliente | 2.49 |
| Migración a Laravel 13 | 2.51 |
| Datos de ejemplo por escenarios | 2.52 |
| Códigos internos con bloqueo | 2.55 |
| Importes en `decimal(14,2)` | 2.56 |
| Spike T0 | 2.58, 2.80 |
| Modalidad neta del deducible | 2.75 |
| Discrepancias D3, D7 y D8 | 2.74 |
| Actualización de dependencias y licencia de ApexCharts | 2.77 |
| Configuración del taller | 2.78 |
| Hora de Paraguay | 2.79 |
| Monorepo, Pint y baseline de tests | 2.82 |

Desde la 2.83, el tema de cada decisión está en el título de su sección, en la parte 2.

### Decisiones técnicas que hay que tener presentes

| Tema | Decisión |
|---|---|
| Multitenancy | Base central más una base por taller, con `spatie/laravel-multitenancy` 4.2.3. Aislada en infraestructura: modelos, controllers y services no la conocen |
| Permisos por taller | La tarea de cambio usa `initializeCache()`, también en HTTP. **Nunca `forgetCachedPermissions()`** |
| Fallo cerrado | `DB_DATABASE` vacío en producción: sin taller activo, una consulta falla |
| Conexión a la central | Persistente solo en la central; elimina la sobrecarga medida |
| Zona horaria | `APP_TIMEZONE`, por defecto `America/Asuncion`. La base guarda hora local y la API envía UTC |
| Deducible mayor a 0 | Modalidad neta detrás de `INSURER_DEDUCTIBLE_NET_MODE`, encendida desde el 2026-11-25 (V21 y V16, historial 2.89). Facturado como máximo lo cubierto |
| Notas de crédito | SyncTaller las registra, no las emite (P10) |
| Documentos de siniestros | Disco privado sin URL; toda descarga pasa por la API y se audita |
| Monorepo | Desde el 2026-11-24, `backend/` y `frontend/` en un solo repositorio, sin el historial de Git anterior. Cada app conserva sus dependencias y su configuración; la raíz solo orquesta (historial 2.82) |

---

## 1. Fundamentos (secciones 1 a 2.53)

Condensado del handoff original. Lo que sigue vigente de estas secciones ya está en `backend/CLAUDE.md` (convenciones) y en
las [reglas de negocio](reglas-de-negocio.md).

### Visión y arquitectura (1 a 1.5)

* SyncTaller (antes **Presupuestador**, renombrado el 2026-10-21) es el sistema de gestión de un taller mecánico de
  Paraguay: de la recepción del vehículo a la entrega, con inventario, facturación, compras y reportes.
* API REST en Laravel con Sanctum (tokens Bearer) y una SPA separada en React. La API es la única fuente de reglas: el
  cliente no duplica cálculos.
* Flujo central: recepción → diagnóstico → presupuesto → orden de trabajo → cierre económico → factura → pago → entrega.

### Convenciones de diseño (3 y 4)

| Tema | Decisión |
|---|---|
| Capas | Controller (recibe, autoriza, responde) → Form Request → Service (reglas) → Model → Resource → `ApiResponse` |
| Transacciones | Toda operación sobre varios registros en `DB::transaction`, con `lockForUpdate` y un orden de bloqueo fijo |
| Estados | Siempre Enums, comparados contra Enums |
| Resources | `XResource` para listados y `ShowXResource` para el detalle |
| Rutas | Anidadas con `scopeBindings()`; actualizaciones parciales con `PATCH` |
| Permisos | Middleware `permission:<recurso>.<acción>` por método, con `HasMiddleware` |
| Errores | Contrato único (`success`, `status`, `message`, `data`, `errors`, `error_code`); los de negocio son excepciones de dominio con `error_code`, nunca 500 |
| Idioma | Mensajes al usuario en español; código, campos y `error_code` en inglés |
| Refactors | No refactorizar código estable por estilo ni al migrar |
| Secretos | `.env`, claves y respaldos nunca van al repositorio |

### Módulos base (2.1 a 2.23)

| Sección | Decisión |
|---|---|
| 2.2 Autenticación | Sanctum con tokens Bearer que no expiran; `POST /logout` revoca el actual |
| 2.3 Roles y permisos | `spatie/laravel-permission`; `administrador` pasa todo por `Gate::before`; roles del taller en `RolesAndPermissionsSeeder` |
| 2.4–2.5 Clientes y vehículos | El vehículo es una entidad propia (su dueño puede cambiar); placa obligatoria salvo `no_plate`, entonces chasis |
| 2.6–2.7 Recepción y checklist | El checklist se genera con los ítems de las categorías de servicio elegidas. Desde el 2026-10-19 el estado de la recepción se **deriva** del flujo y no se asigna a mano |
| 2.8–2.10 Diagnóstico, mecánicos y categorías | El diagnóstico referencia `mechanics`, no `users` |
| 2.11–2.12 Presupuestos | `draft → sent → approved`, solo el borrador es editable; ítems `labor`, `service` y `part`; precios sin IVA |
| 2.13–2.18 Orden de trabajo | Nace de un presupuesto aprobado, una por presupuesto; `WorkOrderItem` es ejecución, no inventario ni precios; una OT completada no vuelve atrás |
| 2.20–2.22 Respuestas y errores | Contrato JSON único y códigos HTTP estandarizados |
| 2.23 FASE 9 | Auditoría de excepciones y controllers: ningún error de negocio sale como 500 |

### FASES 11 a 25 (2.24 a 2.38, 2026-10-19/20)

| Sección | Decisión |
|---|---|
| 2.24 Inventario | Un depósito; `part_stocks` solo cambia por `InventoryService::applyMovement()`; movimientos inmutables; costo promedio ponderado; sin stock negativo |
| 2.25 Repuestos en la OT | `pending → reserved → consumed → returned`; costo del movimiento de consumo, precio del presupuesto |
| 2.26 Servicios y mano de obra | Catálogo de servicios; asignación de mecánicos por porcentaje; horas opcionales (sin horas el costo es desconocido, no cero) |
| 2.27 Cierre económico | Se congela al completar la OT (inmutable), sin IVA; margen con `is_cost_complete` |
| 2.28–2.29 Facturación y pagos | Guaraníes enteros con IVA incluido; numeración del timbrado con bloqueo; factura emitida inmutable; pagos parciales y recibo solo a crédito |
| 2.30 Entrega | Exige OT completadas y facturadas (pagadas si son al contado); comprobante `ENT-` |
| 2.31–2.32 Historial y mantenimiento | Historial sin tablas propias; planes por km y/o días con estado calculado |
| 2.33 Reportes | Solo lectura, un permiso por reporte; dashboard por bloques según permisos |
| 2.34–2.35 Compras y pagos a proveedores | Costos con IVA incluido, al inventario sin IVA; pagos parciales; cuentas por pagar |
| 2.36 Notificaciones | Emails al cliente por cola con `afterCommit`, deduplicados; avisos internos por rol |
| 2.37 Exportación | PDF con dompdf y marca de agua según estado; reportes en CSV (para Excel en español) y PDF |
| 2.38 Auditoría | Trait `Auditable`; `audit_logs` inmutable y sin depuración |

### Ajustes pedidos por el frontend (2.39 a 2.53, 2026-10-21/24)

| Sección | Decisión |
|---|---|
| 2.39 Datos maestros | Bajas del catálogo de vehículos en un Service con sus `error_code`; `GET /me` para hidratar la sesión de la SPA |
| 2.40 Repuestos | Los opcionales del catálogo se pueden vaciar con `null` al editar |
| 2.41–2.45 Contratos | Recepciones, diagnósticos, presupuestos, OT, cobros y entregas: campos que la SPA necesitaba, todos aditivos |
| 2.46 Recepción cerrada | Una recepción entregada o cancelada no admite cambios (`RECEPTION_CLOSED`); enviar un presupuesto exige los diagnósticos cerrados |
| 2.47 Mecánicos eliminados | Se cargan con `withTrashed()` en OT, historial y diagnóstico |
| 2.48 Datos maestros en uso | No se eliminan (los documentos viejos deben mostrarlos): se desactivan; todos `409` |
| 2.49 Repuestos extra | Nacen `awaiting_approval` y no se reservan sin la respuesta del cliente (resolvió la deuda #11) |
| 2.50 Preferencias y logo | Preferencias visuales por usuario en la base; logo con versión negra para PDF y emails |
| 2.51 Laravel 13 | Actualización de framework y dependencias |
| 2.52 Datos de prueba | Seeders por escenario (`ExampleScenarios`), idempotentes y siempre por los Services |
| 2.53 Catálogo de diagnóstico | El ítem del diagnóstico se elige siempre del catálogo (`DIA-`) y guarda su copia |

### Roadmap y cierre originales (5, 6, 8 a 12)

El roadmap original (FASES 10 a 25) se completó el 2026-10-20. Sus pendientes vigentes están en
[`roadmap/README.md`](roadmap.md) y la "regla de oro" en [`project/principios.md`](proyecto.md#regla-de-oro).

---

## 2. Decisiones por entrega (secciones 2.54 en adelante)

Texto completo. Las entregas `E`, `M`, `P` y `T` y las validaciones `G` y `V` son las de la
[especificación de aseguradoras](especificacion-aseguradoras.md).

### 2.54 Recordatorios de factura al destinatario correcto (2026-10-28)

Entrega E2 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §9). Los recordatorios de
vencimiento iban siempre a `invoice.client`, el dueño de la recepción, aunque en el borrador se hubiera cambiado el RUC o
CI para facturar a otro (por ejemplo, a una aseguradora): el dueño recibía el aviso de una deuda que no era suya.

| Tema | Decisión |
|---|---|
| Regla | Si el `customer_tax_id` de la factura no coincide con el `document_number` del cliente, el recordatorio (`invoice_due_soon` / `invoice_overdue`) se registra `skipped` con el motivo "La factura está a nombre de otro destinatario." Es el mecanismo existente: no se envía email ni se crea otro canal, y la clave de deduplicación evita repetirlo |
| Comparación | Mayúsculas y sin espacios, sin el dígito verificador final (`-N`): CI `1234567` y RUC `1234567-8` cuentan como la misma persona (decisión del usuario del 2026-10-28). Sin documento del cliente no hay con qué comparar y el aviso sale como antes |
| Reenvío | `POST client-notifications/{id}/resend` sigue permitido sobre el aviso omitido y va al cliente (decisión del usuario del 2026-10-28): es una acción manual registrada. Sin `error_code` nuevo |
| Código | `NotificationReminderService::invoiceReminders` (`isAddressedToClient`) y un parámetro opcional `$skipReason` en `ClientNotificationService::notify` |
| Sin cambiar | Contrato de la API, permisos, migraciones, los demás avisos y los recordatorios de facturas a nombre del dueño |

### 2.55 Códigos internos con bloqueo (2026-10-28)

Entrega E3 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §9; política P4, §6.4).
Seis altas calculaban el código como `withTrashed()->max('id') + 1` sin bloqueo (`BUD-`, `OT-`, `COM-`, `REP-`, `SRV-`,
`DIA-`): dos altas simultáneas de la misma serie obtenían el mismo código y la segunda fallaba con 500 por el índice
único de `code`.

| Tema | Decisión |
|---|---|
| Contador | Tabla `document_sequences` (migración `000056`: `key` único, `next_value`). `DocumentSequenceService::create(DocumentSeries, closure)` bloquea la fila de la serie con `lockForUpdate` dentro de la transacción del alta, arma el código (prefijo + 6 dígitos, formato sin cambios) y lo pasa al closure que crea el documento. Si el alta falla, el rollback revierte el incremento. Solo se serializan las altas de la misma serie |
| Valor inicial | En el **primer uso** (decisión del usuario del 2026-10-28, en lugar de cargarlo en la migración): el servicio inserta la fila con `insertOrIgnore` y el máximo id + 1 de la tabla, incluidos los eliminados, que es el mismo código que daba el cálculo anterior. La migración es solo estructura. Las series futuras (`ASE-`, `SIN-`) solo se agregan al enum `DocumentSeries` |
| Códigos usados | Con la fila bloqueada, si el código ya existe (también eliminado) se salta al siguiente. Cubre códigos cargados sin pasar por la serie (por ejemplo, la migración `000055` con `DIA-`) |
| Duplicado | Si igual se viola la unicidad del código, la API responde `409 DOCUMENT_CODE_CONFLICT` (`AppException`), nunca 500 (decisión del usuario del 2026-10-28: solo para los códigos, sin mapeo global). Otras violaciones de unicidad no cambian |
| Orden de bloqueo | Documento → serie: la serie siempre al final, y cada serie la usa un solo servicio (sin ciclos). La OT retiene la fila de su serie mientras reserva repuestos en la misma transacción |
| Huecos | Se aceptan (P4): no son documentos fiscales. Facturas, `REC-`, `ENT-` y `PAG-` no cambian (ya usaban `lockForUpdate`) |
| Pruebas | `tests/Feature/Documents/DocumentSequenceTest` (formato, continuidad, salto, rollback, series independientes, 409). La concurrencia real solo se reproduce en MySQL: `tests/Manual/document_sequence_concurrency.php` (N procesos piden códigos a la vez; verifica que no haya repetidos ni errores y restaura el contador) |
| Sin cambiar | Rutas, Resources, permisos y formato de los códigos |

### 2.56 Importes del presupuesto en decimal(14,2) (2026-10-28)

Entrega E4 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §9). `budgets.subtotal|tax|total`
y `budget_items.unit_price|total` eran `decimal(10,2)`: tope de 99.999.999,99 Gs. Como los Requests no limitaban precio
ni cantidad y MySQL corre en modo estricto, un presupuesto mayor (por ejemplo, una chapería de 120 millones) fallaba
con 500.

| Tema | Decisión |
|---|---|
| Columnas | Migración `000057`: las cinco columnas pasan a `decimal(14,2)` con `->change()`, conservando default y nulabilidad. Es la misma precisión que las facturas. `quantity` queda en `(10,2)`. El `down()` se detiene con un mensaje si algún importe no entra en `(10,2)`, en lugar de truncar |
| Topes | Decisión del usuario del 2026-10-28: `unit_price` ≤ 999.999.999.999,99 y `quantity` ≤ 99.999.999,99 en los Requests (422 `VALIDATION_ERROR`). Si el total del ítem o el del presupuesto con IVA no entra en `(14,2)`: `BUDGET_AMOUNT_OUT_OF_RANGE` (422, `BudgetService::ensureAmountInRange`). Ningún importe llega a la base fuera de rango |
| Transacción | `BudgetItemController::store\|update` creaba o editaba el ítem y recalculaba sin transacción: si el recálculo fallaba, el ítem quedaba guardado. Ahora las dos operaciones van en `DB::transaction`. La lógica de ítems sigue en el controller (no se movió al Service: fuera de alcance) |
| Alcance | Solo presupuestos (decisión del usuario del 2026-10-28). **Observación sin cambios:** `parts.cost_price\|sale_price`, `part_supplier.last_cost` y `mechanics.hour_cost` siguen en `(10,2)`, con un máximo de 99,9 millones por unidad; `work_order_closings` está en `(12,2)` y alcanza |
| Pruebas | `tests/Feature/Budgets/BudgetAmountRangeTest`: presupuesto de 150.000.000, topes, total del ítem y del presupuesto fuera de rango (sin guardar nada) y edición fuera de rango. SQLite no aplica la precisión de los decimales: la ampliación se verificó en la base MySQL de desarrollo el 2026-10-28. Las cinco columnas quedaron en `decimal(14,2)` con sus defaults, y un presupuesto de 150.000.000 se guardó con total 165.000.000,00 (dentro de una transacción revertida). El `down()` se detuvo con importes grandes, y sin ellos volvió a `(10,2)` y se reaplicó |

### 2.57 Registro de la respuesta del cliente al presupuesto (2026-10-28)

Entrega E5 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.4 y §9). `approve` y
`reject` solo cambiaban el estado: no quedaba quién lo registró, por qué medio respondió el cliente ni por qué importe.
`reopen` borraba `approved_at`, así que se perdía el historial, y `Budget` no estaba auditado. Es la base del control
de aceptación del dueño en siniestros (decisión B, M7).

| Tema | Decisión |
|---|---|
| Tabla | `budget_client_acceptances` (migración `000058`): `budget_id`, `kind` (`ClientAcceptanceKind`: `approval\|rejection`), `decided_by` (usuario que lo registra), `decided_at`, `channel` (`ClientDecisionChannel`, nulo), `contact` (nulo), `notes` (nulo) y `owner_amount` (`decimal(14,2)`). Claves foráneas `restrictOnDelete`. Las columnas de aseguradora (`insurer_authorization_id`, `deductible_amount`) y el tipo `re_acceptance` llegan con M7 |
| Importe | `owner_amount` = subtotal sin IVA al responder (decisión del usuario del 2026-10-28: desde E5). En M7, con aseguradora, pasa a ser la parte del dueño |
| Body | Opcional (decisión del usuario del 2026-10-28): `channel`, `contact` (≤ 150) y `notes` (3 a 500), con las reglas de la respuesta a un extra (`DecideBudgetRequest`). Sin body el contrato es el de siempre y la fila se crea igual; el motivo del rechazo también es opcional |
| Inmutable | `BudgetClientAcceptance` no se edita ni se elimina (`BUDGET_CLIENT_ACCEPTANCE_IMMUTABLE`, 409). Reabrir no toca las filas: una respuesta nueva es otra fila |
| Histórico | Sin filas para los presupuestos anteriores (decisión del usuario del 2026-10-28): no hay de dónde sacar quién lo registró ni por qué medio. Conservan `approved_at` |
| Contrato | El detalle del presupuesto (`show` y las respuestas de las transiciones) agrega `client_acceptances`, en orden, con `kind`, `decided_by` (`id`, `name`), `channel` y `owner_amount` (aditivo) |
| Auditoría | `Budget` y `BudgetClientAcceptance` usan `Auditable`. Como cada ítem recalcula los totales del presupuesto, esos cambios también quedan registrados (son precios) |
| Seeders | `BudgetItemSeeder` aprueba (por WhatsApp) y rechaza (por teléfono, con motivo) con el recepcionista del escenario. `DatabaseSeederTest` verifica una aprobación por presupuesto aprobado y los rechazos, incluido el del reabierto |
| Pruebas | `tests/Feature/Budgets/BudgetClientAcceptanceTest`: sin body, con datos, canal y notas inválidos, historial al reabrir (importe de cada respuesta), inmutabilidad y auditoría. Los tests de presupuestos existentes no cambiaron |

### 2.58 Spike T0 de tenancy (2026-10-28/29, descartado)

Prueba técnica de `spatie/laravel-multitenancy` **4.2.1** (P2) en una rama descartable. No se mergeó código ni se
aprobó la dependencia. El informe completo, con los criterios S1–S13, las mediciones y lo que se armó para retomarlo
en T2, está en `spike-t0/informe.md`.

| Tema | Resultado |
|---|---|
| Críticos (S1, S2, S4, S5, S7) | Cumplen. Los 393 tests en verde con el paquete y un taller activo; aislamiento de base, tokens, `exists`, bindings, SQL crudo, permisos y cache; un worker alternando talleres sin cruces |
| No cumplen | S8 (un job con la base del taller caída consume su único intento) y S10 (la falla de un taller corta las migraciones de los demás). Los dos se resuelven con código propio ya previsto (§3.5, §3.8) |
| Rendimiento (S13) | Con OPcache, unos 30–45 ms más por request, por encima de los umbrales de G. Hay mitigaciones para probar en T2 |
| Hallazgos de diseño | El paquete identifica el taller al arrancar, no en un middleware (se usó un middleware propio con errores JSON). La cache y `failed_jobs` tienen que ir en la base central. Spatie Permission necesita una tarea propia para olvidar los permisos al cambiar de taller |
| Entorno local | OPcache quedó activado para `php-cgi` (copia del `php.ini` original junto al archivo). Las bases del spike se eliminaron |

### 2.59 Cliente persona o empresa (2026-10-29)

Entrega M1 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.1 y §9; decisión P3). El
cliente era siempre una persona: nombre y apellido obligatorios y solo letras, así que una aseguradora o una flota no
se podían cargar. El nombre se armaba a mano en 15 lugares: los 7 que preveía la especificación y 8 Resources más.

| Tema | Decisión |
|---|---|
| Esquema | Migración `000059`: `clients.kind` (`person` por defecto, así los existentes quedan como personas), `business_name` (150) y `address` (255) nulos, e índice en `business_name`. `first_name`/`last_name` pasan a nulos |
| Validación | `StoreClientRequest`: sin `kind`, persona como siempre. Empresa: `business_name` obligatorio y nombre y apellido `prohibited`; persona, al revés. `UpdateClientRequest`: el tipo efectivo es el enviado o el actual. Al cambiar de tipo, los campos del nuevo son obligatorios y `ClientService` vacía los del anterior |
| Cambio de tipo | Bloqueado con recepciones o facturas: `CLIENT_KIND_NOT_EDITABLE` (422, `ClientException`). Ya muestran el nombre del cliente |
| Nombre | `Client::display_name` reemplazó las 15 concatenaciones (factura, PDF, reportes, mantenimiento, historial y los Resources de recepción, vehículo, entrega, diagnóstico y avisos), sin cambiar las claves. Para personas el texto es idéntico: los tests existentes de esas áreas pasaron sin tocarlos |
| Saludo | `greeting_name`: el nombre de pila de una persona, como antes ("Hola, Ana"; decisión del usuario del 2026-10-29), y la razón social de una empresa |
| Búsquedas | `search` en clientes, vehículos, presupuestos, OT, recepciones y diagnósticos (solo el bloque del cliente; el del mecánico no cambia) y los filtros `first_name` (clientes) y `client_first_name` (vehículos) también buscan por razón social (decisión del usuario del 2026-10-29) |
| Baja (D9) | Pasó de `ClientController` a `ClientService::delete`. Con vehículos vigentes, recepciones (incluidas las eliminadas) o facturas responde `409 CLIENT_IN_USE` (decisión del usuario del 2026-10-29). **Cambio de comportamiento:** antes esa baja funcionaba |
| Seeder | `ClientsSeeder` agrega una empresa (`ClientsSeeder::COMPANY`, "Transportes del Este S.A.") sin vehículos ni recepciones. `DatabaseSeederTest` verifica los dos tipos |
| Pruebas | `tests/Feature/Clients/ClientKindTest` (7): alta de persona como antes, alta de empresa, validaciones por tipo, cambio de tipo con y sin recepciones, baja en uso, empresa mostrada y encontrada por razón social, y saludo |
| Fuera de alcance | El dígito verificador del RUC (V10), la baja del cliente de una aseguradora (M2) y el email único en la base (D7, decisión del usuario del 2026-10-29: queda para después) |
| Frontend | **No crear empresas en producción hasta adaptar `frontend/`**: `first_name`/`last_name` como `string \| null`, `clientName()` con `display_name`, y el selector persona/empresa en el formulario. Para personas el contrato es el de antes, con campos agregados |

### 2.60 Aseguradoras (2026-10-29)

Entrega M2 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.2 y §9; decisión D). Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.22.

| Tema | Decisión |
|---|---|
| Modelo | Migración `000060`: `insurers` (`client_id`, `code` `ASE-`, `status`, `payment_term_days`, `notes`, `created_by`, baja lógica) e `insurer_contacts` (`name`, `role`, `phone`, `email`, `is_primary`, `notes`). Los datos fiscales y de contacto de la aseguradora son los de su cliente empresa: no se duplican |
| Unicidad | Una aseguradora vigente por cliente, controlada en `InsurerService` y no con un índice único, para que una aseguradora dada de baja no retenga a su cliente (se puede volver a vincular) |
| Avisos (D) | Decisión del usuario del 2026-10-29: solo el cliente creado junto con la aseguradora nace con `notifications_enabled = false`. Un cliente existente conserva su configuración y la respuesta lo advierte en `meta.warnings`. Motivo: `notifications_enabled` es un interruptor único para los 6 avisos al cliente; desactivarlo a una empresa con vehículos propios le cortaría también esos avisos. Verificado en el código (`ClientNotificationService`): no afecta a los avisos internos |
| Alta | `client_id` o `client`, uno de los dos (`required_without` y `prohibits`). Los datos de `client` se validan con las reglas de `StoreClientRequest` con `kind = company`, sin duplicarlas; sus errores vuelven como `client.<campo>` |
| Código | `ASE-` es una serie nueva de `DocumentSequenceService` (E3): un caso más en `DocumentSeries`, sin migración propia |
| Fuera de alcance | `deductible_billing_mode` (decisión del usuario del 2026-10-29: se agrega en M10, en `insurers` y `claims`) y el bloqueo de la baja con siniestros (`INSURER_IN_USE`, M3) |
| Permisos | Los de la especificación (decisión del usuario del 2026-10-29): `insurers.index\|show` para recepcionista, jefe de taller y cajero; `insurers.store\|update\|destroy\|change-status` para recepcionista. Sin permisos propios para contactos |
| Cliente | `ClientService` bloquea la baja del cliente vinculado (`CLIENT_LINKED_TO_INSURER`, 409) y su cambio a persona (`CLIENT_KIND_NOT_EDITABLE`) |
| Seeder | `InsurerSeeder` (después de `ClientsSeeder`), por `InsurerService` con el recepcionista: "Seguros del Sur S.A." activa, con dos contactos, y "Aseguradora Guaraní S.A." inactiva. `DatabaseSeederTest` verifica los dos estados, el cliente empresa sin avisos y el contacto principal |
| Pruebas | `tests/Feature/Insurers/InsurerTest` (7): alta con cliente nuevo y existente (advertencia), validaciones, estados, contactos con un solo principal y binding anidado, protección del cliente y nuevo vínculo tras la baja, y permisos por rol |

### 2.61 Siniestros (2026-10-29)

Entrega M3 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.3, §5.2 y §9). Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.23.

| Tema | Decisión |
|---|---|
| Modelo | Migración `000061`: `claims` con los campos de §4.3 (número y póliza, tipo, fecha y descripción, asegurado, perito, deducible, notas de cobertura, estado y datos de cierre y cancelación). `SIN-` es una serie más de `DocumentSequenceService` |
| Unicidad | Un siniestro vigente (no cancelado) por recepción, controlado en `ClaimService` (decisión del usuario del 2026-10-29): el cancelado queda en el historial y se puede abrir otro, por ejemplo con otra aseguradora. `Reception::currentClaim()` es el vigente |
| Asegurado | En uno propio, sin datos del asegurado se copian los del cliente de la recepción, con `insured_client_id` (decisión del usuario del 2026-10-29). En uno de tercero el nombre es obligatorio |
| Sincronización | `ClaimStatusService`, sin dependencias para evitar un ciclo (`ClaimService` usa `ReceptionStatusService`): `VehicleDeliveryService::deliver` lo cierra, `cancel` lo reabre y `ReceptionStatusService::cancel` lo cancela con el motivo de la recepción. Todo en la transacción del evento. Orden de bloqueo: recepción → siniestro |
| Edición | Solo `open` y con la recepción editable. Recepción, aseguradora y tipo son `prohibited`. El deducible se edita libremente hasta M9 (`CLAIM_DEDUCTIBLE_LOCKED` con facturas). La cancelación manual reutiliza `CancelReceptionRequest` (motivo obligatorio) |
| Aseguradora | La baja con siniestros, incluso cancelados, responde `INSURER_IN_USE` (409): completa lo que M2 dejó pendiente |
| Visibilidad | El detalle de la recepción agrega `claim` solo si el usuario tiene `claims.show` (decisión del usuario del 2026-10-29): el mecánico tiene `receptions.show`, pero no debe ver pólizas ni datos del asegurado (§8 de la especificación) |
| Permisos | `claims.index\|show` para recepcionista, jefe de taller y cajero; `claims.store\|update\|cancel` para recepcionista y jefe de taller. Mecánico y depósito sin acceso |
| Seeder | `ClaimSeeder` (después de `ReceptionSeeder`), con la aseguradora activa de `InsurerSeeder` y el recepcionista del escenario. Los tres nacen abiertos; el estado final sale de la sincronización: C07 abierto, H07 cerrado (se entrega) y X01 cancelado (se cancela la recepción) |
| Pruebas | `tests/Feature/Claims/ClaimTest` (8): asegurado copiado y visibilidad en la recepción, tercero, unicidades y nuevo siniestro tras cancelar, aseguradora inactiva y recepción cerrada, edición y cancelación, sincronización con entrega, anulación y cancelación de la recepción, aseguradora en uso y permisos |

### 2.62 Documentos privados de siniestros (2026-10-29)

Entrega M4 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.3, §8 y §9; decisión E).
Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.24.

| Tema | Decisión |
|---|---|
| Disco | `claim_documents` en `config/filesystems.php`: privado, `serve => false`, `throw => true`. `php artisan route:list --path=storage` sigue mostrando solo las 2 rutas del disco `local` (deuda #14): el disco nuevo no agrega ninguna |
| Tabla | Migración `000062`: `claim_documents` (`type`, `original_name`, `path` único, `mime`, `size`, `sha256`, `notes`, `uploaded_by`, `deleted_by`, `deletion_reason`, baja lógica). `insurer_authorization_id` se agrega en M6 (decisión del usuario del 2026-10-29) |
| Validación | `UploadClaimDocumentRequest`: `extensions` (nombre), `mimetypes` (contenido, por `finfo`) y una regla `after` que exige que la extensión coincida con el contenido (un PNG llamado `.pdf` se rechaza). 10 MB. Hallazgo: `UploadedFile::fake()` informa el tipo según la extensión del nombre, así que con fakes la validación por contenido pasa siempre; los tests usan archivos reales |
| Estado | Se suben documentos con el siniestro abierto o cerrado (decisión del usuario del 2026-10-29: el informe final del perito puede llegar después de la entrega); cancelado → `CLAIM_NOT_EDITABLE` |
| Descarga | `FileResponse::storedFileResponse` (nuevo): adjunto, tipo guardado y `nosniff`; el `fileResponse` de los PDF y CSV no cambió. Nombre saneado (sin comillas, barras ni caracteres de control). Evento de auditoría nuevo `AuditEvent::DOWNLOADED` (`downloaded`, "Descargado") con el siniestro, el tipo y el nombre. Archivo faltante en el disco → `CLAIM_DOCUMENT_FILE_MISSING` (404), sin registrar la descarga |
| Baja | Solo administrador (`claim-documents.destroy`), con motivo (`DestroyClaimDocumentRequest`). Lógica: el archivo queda en el disco hasta definir la retención (G10) |
| Auditoría | `ClaimDocument` es `Auditable` con `$auditExclude = ['path']`: la ruta interna no queda en `audit_logs` |
| Seeder | `ClaimDocumentSeeder` (después de `ClaimSeeder`): denuncia en PDF y foto PNG del siniestro abierto (C07), por el Service con el recepcionista. `DatabaseSeederTest` usa `Storage::fake('claim_documents')` y verifica los archivos |
| Pruebas | `tests/Feature/Claims/ClaimDocumentTest` (6): almacenamiento privado con UUID y sha256 (sin `path` en la API ni en la auditoría), rechazo de SVG, HTML, extensión que no coincide y más de 10 MB, descarga auditada como adjunto, baja (403 para el recepcionista, 404 después y archivo conservado), aislamiento por siniestro y estados, y permisos. Los helpers de los tests de siniestros pasaron a `ClaimTestCase` |

### 2.63 Responsable por línea del presupuesto (2026-10-29)

Entrega M5 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.4, §5.2 y §9). Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.4.

| Tema | Decisión |
|---|---|
| Columna | Migración `000063`: `budget_items.responsibility` (`string(20)`, `owner` por defecto). Las líneas existentes quedaron a cargo del dueño sin migrar datos (en la base local, las 73) |
| Por defecto | `owner` aunque la recepción tenga siniestro (decisión del usuario del 2026-10-29): lo que paga la aseguradora se marca a propósito, y el frontend actual, que no manda el campo, no cambia nada |
| Regla | `insurer` exige un siniestro abierto en la recepción del presupuesto (`BUDGET_ITEM_INSURER_WITHOUT_CLAIM`, 422). Lo valida `BudgetService::ensureResponsibilityAllowed`, desde `BudgetItemController` (alta y edición) y desde el seeder. Solo en borrador, como el resto del ítem |
| Siniestro cancelado | `ClaimService::cancel` devuelve a `owner` las líneas `insurer` de los presupuestos **en borrador** de la recepción, uno por uno (queda en la auditoría de `BudgetItem`). Los enviados y aprobados no se tocan (decisión del usuario del 2026-10-29). La cancelación de la recepción ya cancela sus borradores |
| API | `BudgetItemResource` agrega `responsibility` (`value`/`label`). Aditivo |
| Seeder | `BudgetItemSeeder` carga a la aseguradora la línea del presupuesto del siniestro abierto (C07). `DatabaseSeederTest` verifica los dos valores |
| Pruebas | `tests/Feature/Budgets/BudgetItemResponsibilityTest` (4): dueño por defecto aun con siniestro, aseguradora solo con siniestro abierto (y valor inválido), solo en borrador, y vuelta al dueño al cancelar el siniestro (el enviado no cambia) |

### 2.64 Autorizaciones de la aseguradora (2026-10-29)

Entrega M6 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.5, P7 y decisión C).
Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.25.

| Tema | Decisión |
|---|---|
| Tablas | Migración `000064`: `insurer_authorizations` (única por `budget_id` + `version`), `insurer_authorization_items` y `claim_documents.insurer_authorization_id` (nulable, `restrictOnDelete`) |
| Unidad (P7) | Se guarda sin IVA, como el presupuesto. `amounts_include_tax` es obligatorio en cada registro (decisión del usuario del 2026-10-29): mientras V2 no tenga respuesta, quien carga dice en qué unidad vino el importe. Con IVA se convierte con la tasa del presupuesto (`invoice.default_tax_rate`) |
| Cobertura | Una línea por cada ítem `insurer`, ni más ni menos. Tope por importe y por cantidad (`INSURER_AUTHORIZATION_EXCEEDS_BUDGET`): lo que exceda va en un complementario (V1 sigue abierta) |
| Versiones | La nueva sustituye a la vigente. Si sube el importe de alguna línea, exige un documento del siniestro (decisión del usuario del 2026-10-29: evidencia obligatoria al subir); el documento queda vinculado y no se da de baja (`CLAIM_DOCUMENT_IN_USE`, 409) |
| Copia del ítem | Durante la implementación: `BudgetItemController::destroy` borra el ítem físicamente, y con `restrictOnDelete` borrar un ítem de un presupuesto reabierto habría dado 500. La línea guarda descripción, cantidad y total presupuestados, y la clave foránea pasa a `null` |
| Invalidación | `BudgetService::reopen` y `cancel` (ahora en una transacción) y `ReceptionStatusService::cancel` (por cada presupuesto que cancela). Cancelar el siniestro no la toca, igual que M5 con los presupuestos enviados |
| Sin dependencias | `InsurerAuthorizationService` no depende de otros Services: lo usan `BudgetService` y `ReceptionStatusService` |
| Detalle del presupuesto | `insurer_authorization` (vigente, resumida) solo con `insurer-authorizations.show`, como `claim` en la recepción. Aditivo |
| Seeder | C05 suma un siniestro abierto y sus líneas a la aseguradora: versión 1 parcial y versión 2 (sube la instalación, con el documento `authorization` como evidencia). C07: autorización total, invalidada al reabrir. `DatabaseSeederTest` verifica `current`, `superseded` e `invalidated` |
| Pruebas | `tests/Feature/Claims/InsurerAuthorizationTest` (7): registro por línea con conversión de IVA, coincidencia y topes, precondiciones, versiones y evidencia, invalidación (y borrado del ítem después de reabrir), inmutabilidad y permisos |

### 2.65 Bloqueo de la OT y excepciones internas (2026-10-29)

Entrega M7 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.4, §5.4, §5.5 y §9;
decisiones B, C y P5). Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.5 y 6.26.

| Tema | Decisión |
|---|---|
| Esquema | Migración `000065`: `budget_client_acceptances.insurer_authorization_id` (nulo, `restrictOnDelete`) y `deductible_amount` (`decimal(14,2)`, nulo, tal como se informa). Migración `000066`: `internal_exceptions` (`type`, `subject` morph, `amount`, `reason`, `granted_by`, `granted_at`, `consumed_at`, `consumed_by` morph). Alias `work_order` en el morph map (WorkOrder no se usaba en ninguna relación polimórfica) |
| Autorización exigida | Decisión del usuario del 2026-10-29 (corrige §5.5, que pedía cada ítem `authorized\|partial`): basta una autorización vigente del siniestro abierto. M6 ya obliga a decidir todas las líneas; lo no cubierto pasa al dueño y lo controla la aceptación |
| Sin autorización | Decisión del usuario del 2026-10-29: mientras no hay autorización, las líneas `insurer` no se suman a la parte del dueño. Si se sumaran, la aceptación quedaría siempre desactualizada y `start_without_authorization` no serviría |
| Siniestro cancelado | Las líneas `insurer` de un presupuesto enviado o aprobado no cambian (M5), pero sin siniestro abierto son del dueño: la OT no exige autorización y sí la re-aceptación por el total. Así una cancelación no deja pasar una OT con la aceptación vieja |
| Excepción al crear la OT | Decisión del usuario del 2026-10-29: `internal_exception_id` opcional en `POST work-orders`; se valida (tipo, presupuesto, sin usar) y se consume en la transacción del alta. Pasarla cuando no hace falta también es un error (`INTERNAL_EXCEPTION_NOT_APPLICABLE`): una excepción habilita una operación concreta |
| Absorción | Decisión del usuario del 2026-10-29: M7 solo la otorga (sobre la OT, con importe); el reparto la consume en M8 (R6) |
| Una sin usar | Una excepción sin usar por sujeto y tipo (`INTERNAL_EXCEPTION_ALREADY_GRANTED`, 409). Decisión de implementación para que M8 no tenga que elegir entre varias; se puede revisar en M8 |
| Body de la excepción | `type` + `subject_id`: el tipo define si el sujeto es un presupuesto o una OT (la tabla guarda el morph) |
| Re-aceptación | Decisión del usuario del 2026-10-29: con el presupuesto aprobado y la OT sin cerrar, sin exigir que el importe haya subido. `channel` obligatorio (decisión de implementación: es la evidencia de B; en `approve` sigue opcional por compatibilidad). Con la OT, el importe sale de la ejecución actual sin los extras, porque el tope suma los extras aprobados aparte (§5.4) |
| Ejecución actual | `OwnerShareService::workOrderOwnerAmount`: como el cierre (mano de obra y servicio por lo presupuestado, repuesto de catálogo por lo usado), pero las líneas sin resolver por lo previsto (cantidad × precio): una OT recién creada no muestra una parte menor que la aceptada. El refactor compartido con la factura (`WorkOrderSaleBreakdown`) sigue en M8 |
| Advertencia de B | Nombre `owner_amount_warning` (decisión del usuario del 2026-10-29; tarea interna de §10.3), solo con `claims.show`. Incluye el deducible que subió desde la aceptación, que en M8 bloquea el reparto (`CLAIM_DEDUCTIBLE_NOT_ACCEPTED`) |
| Advertencia de P5 | Decisión del usuario del 2026-10-29: `has_claim` en el detalle de la OT (sin permiso: el depósito agrega extras y no tiene `claims.show`) y el texto de la especificación en `meta.warnings` del alta de un extra |
| Permisos | Los de §8 (confirmados el 2026-10-29): `internal-exceptions.grant` para el jefe de taller; `index\|show` para jefe de taller y cajero. La re-aceptación usa `budgets.approve` y el historial `budgets.show` |
| Bloqueo | Presupuesto → autorización → excepción en el alta de la OT (el presupuesto solo se bloquea si tiene líneas `insurer`: el particular no cambia); OT → excepción en la absorción |
| Particular | Sin líneas `insurer` no cambia nada: mismo `owner_amount` (subtotal), mismas validaciones y errores. Claves nuevas en el detalle de la OT (`has_claim`, `owner_amount_warning` en `null`) y en las aceptaciones; contrato aditivo |
| Seeder | C05 pasa de enviado a aprobado: el jefe de taller otorga la excepción antes de la versión 1 (queda sin usar), el dueño aprueba con la versión 1 (paga la mitad de la instalación) y re-acepta con la 2 (no paga nada). `DatabaseSeederTest` ajusta los conteos de presupuestos (25 aprobados, 2 enviados) y verifica la aprobación, la re-aceptación y la excepción. La absorción no se siembra: llega con su uso en M8 |
| Pruebas | `tests/Feature/Claims/WorkOrderInsurerFlowTest` (8): autorización exigida, Ejemplo 3 (la excepción no reemplaza la aceptación) y re-aceptación, excepción otorgada y consumida (inmutable y auditada), siniestro cancelado, advertencias de B (Ejemplo 2 y deducible) y P5, absorción, particular sin cambios y permisos. Los tests existentes de OT, presupuestos y repuestos no cambiaron |
| Fuera de alcance | Reparto, R5 y consumo de la absorción (M8); el bloqueo de entrega y facturación por deducible (M9). Una excepción `start_without_authorization` sin usar sigue valiendo si el presupuesto se reabre y se vuelve a aprobar: si molesta, se decide en M8 |

### 2.66 Decisión P10: notas de crédito emitidas fuera del sistema (2026-10-29)

Decisión de diseño, **sin código todavía**. La primera respuesta a G5 (2026-10-28) indica que una factura emitida y
cuestionada se corrige con una nota de crédito, no anulándola, y que mientras SyncTaller no las emita se acepta otro
procedimiento autorizado. El usuario cerró P10 antes de diseñar M8, sin esperar V18–V19. Texto aprobado en
[especificación](especificacion-aseguradoras.md) (§5.7 y §10.2).

| Tema | Decisión del usuario (2026-10-29) |
|---|---|
| Mecanismo | Se registra en SyncTaller la nota de crédito emitida fuera del sistema (número, fecha, motivo y líneas). Emitirlas desde SyncTaller queda para cuando SIFEN sea obligatorio o se decida |
| Alcance | Cualquier factura emitida, también la del flujo particular: la regla es fiscal. Aditivo: las validaciones y errores actuales no cambian |
| Importe | Por línea y parcial: cada línea de la nota referencia una línea de la factura y no supera lo que esa línea tiene sin acreditar. Libera exactamente la porción del reparto (R8 es por porción) |
| Con pagos | El total de la nota no supera el saldo pendiente. Para acreditar lo cobrado se anulan antes los pagos (procedimiento vigente). Sin saldos a favor ni devoluciones en el MVP |
| Efectos | El saldo y el estado de cobro descuentan lo acreditado. El facturado de una porción es el neto (base facturada menos acreditada): P6 permite sustituir una versión del reparto cuando su facturado neto es 0, y `ALLOCATION_HAS_INVOICES` informa también lo acreditado |
| Anulación | La vigente (6.10) no cambia mientras V19 no diga lo contrario: una emitida sin pagos todavía puede anularse |
| Implementación | Entrega propia, después de M8 y antes de cerrar M9. Tablas, errores, anulación de un registro mal cargado y efectos en la entrega, los recordatorios y los reportes se diseñan al iniciarla |
| Pendiente externo | V18 (procedimiento autorizado y plazo de un año) y V19 (anulación de una factura que la aseguradora todavía no recibió). Aprobar P10 no las resuelve |

### 2.67 Cierres internos de validaciones (2026-10-29)

Antes de diseñar M8, el usuario cerró como decisiones de producto las preguntas que no necesitan un profesional. Detalle
en [especificación](especificacion-aseguradoras.md), §10.1 ("Cierres internos").

| Tema | Decisión |
|---|---|
| V21 | Las respuestas a G1–G5 las dio **un dueño de taller que también lleva la contabilidad**: valen como base. Por recomendación (decisión del usuario), igual se busca la respuesta correcta y completa de un contador; su parte fiscal (IVA del deducible, retención del 30 %, nota de crédito y su plazo) sigue sin validar. M10 y M12 siguen exigiendo la confirmación escrita del contador. P10 se mantiene: no supone ninguna regla fiscal, solo registra lo emitido afuera |
| V9 | Muchos talleres a futuro, pocos al principio. Estándar de desarrollo y pruebas de la línea T: 10 talleres (al menos 3 dentro de la suite), con el volumen de los datos de ejemplo por taller. La infraestructura de producción se decide antes de T6 |
| Cerradas | G6, G7, G8, G9, V1, V2, V4, V6, V7, V8 y V12, con las reglas ya aprobadas o el alcance del MVP. Se revisan con el uso real |
| Pendientes con profesional | Contador: G1, V15, V16, V20, G3, V17, G4, V22, V18, V19, V11 y la dirección en la factura (V10). Asesor legal: V5, G10, V14 y la parte legal de V13. El dígito verificador del RUC se toma de la documentación oficial de la SET |
| Efecto | Ninguna pendiente bloquea M8, P10 ni M9 con deducible 0 |

### 2.68 Reparto económico (2026-10-29)

Entrega M8 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.5, §5.7, §6.2–6.3 y §9).
Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.27.

| Tema | Decisión |
|---|---|
| Refactor | `WorkOrderSaleBreakdown` sale de `InvoiceService::linesFromWorkOrder` (privado) sin cambiar el resultado. Primero el test de igualdad (`tests/Feature/Invoices/WorkOrderSaleBreakdownTest`, contra el código anterior); los tests de facturas, pagos y OT existentes pasaron sin tocarlos. Agrega a cada concepto su ítem del presupuesto y si es extra |
| Tablas | Migración `000067`: `work_order_allocations` (única por OT y versión) y `work_order_allocation_lines` (única por reparto, concepto y tipo). Alias `work_order_allocation` en el morph map (consume la excepción de absorción). En MySQL falló la primera vez: el nombre automático de la clave foránea a `insurer_authorization_items` tenía 66 caracteres (límite 64) y SQLite no lo detecta; se le dio un nombre propio y quedó la regla en `backend/CLAUDE.md` |
| Generación | Decisión del usuario del 2026-10-29: a mano (`POST`), la revisa el cajero. Con una confirmada, el borrador nuevo es su copia |
| Factura en M8 | Decisión del usuario del 2026-10-29: `WORK_ORDER_REQUIRES_ALLOCATION_INVOICING` ya en M8 (la especificación lo dejaba para M9), para que una OT de siniestro no se facture entera al dueño en el medio. Esas OT no se facturan hasta M9; no hay siniestros reales porque el frontend todavía no los usa |
| Deducible | Bajarlo por debajo de lo confirmado se rechaza (`CLAIM_DEDUCTIBLE_BELOW_ALLOCATED`, decisión del usuario del 2026-10-29, nueva). `deductible_fiscal_pending` es calculado (deducible > 0), no una columna (decisión del usuario) |
| Absorción en otra versión | La excepción consumida queda ligada a la versión que la usó: la versión nueva pide otra (decisión del usuario del 2026-10-29) |
| Sin autorización | El borrador se genera con todo al dueño y una advertencia (decisión del usuario del 2026-10-29); R5 exige su aceptación o la autorización |
| Autorización cambiada | Solo advertencia en el resumen (decisión del usuario del 2026-10-29); R3 se valida contra la vigente al confirmar |
| Vista previa | El borrador trae `checks` con cada regla (P6: resumen previo a confirmar) sin confirmar nada |
| Borrador descartado | Se elimina sin rastro y su número de versión se vuelve a usar (no es un documento) |
| Permisos | Los de §8, confirmados: gestiona el cajero; consultan recepcionista, jefe de taller y cajero; el administrador todo |
| Corrección de M7 | La re-aceptación (2.65) se bloqueaba con la OT completada, pero el reparto se arma con la OT completada y la salida (a) del Ejemplo 2 (decisión B) es que el dueño re-acepte. Ahora solo la bloquea la OT cancelada (o la recepción cerrada); con la OT completada toma lo ejecutado. El test de M7 se ajustó |
| Seeder | C05 suma una OT completada (`work_order.day`: corre la línea de tiempo de la OT dos días, para crearla después de la re-aceptación) y `AllocationSeeder` (después de `WorkOrderSeeder`, con el cajero) deja la versión 1 sustituida, la 2 confirmada y la 3 en borrador. `DatabaseSeederTest` ajusta los conteos de recepciones, OT y cierres y verifica las tres versiones |
| Pruebas | `tests/Feature/Claims/WorkOrderAllocationTest` (8): Ejemplo 1 propuesto y confirmado (con el bloqueo de la factura y del siniestro), Ejemplo 2 con absorción insuficiente (R6), absorción parcial y re-aceptación (R5), R1–R4 y R6 al confirmar e inmutabilidad, versiones y scope, deducible (desconocido, no aceptado, R7, no baja de lo asignado y Ejemplo 4 con dos OT, en secuencia), sin autorización, particular y OT sin completar, y permisos |
| Fuera de alcance | Facturas por responsable y `ALLOCATION_HAS_INVOICES` (M9, con el facturado neto de P10); la "venta facturable" en los reportes (§6.2); la concurrencia real del deducible compartido en MySQL (prueba aparte, §6.3) |

### 2.69 Notas de crédito emitidas fuera del sistema (2026-10-29)

Implementación de la decisión P10 (2.66). Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.28.

| Tema | Decisión |
|---|---|
| Tablas | Migración `000068`: `invoice_credit_notes` y `invoice_credit_note_items`. Probada en una base MySQL temporal (todas las migraciones y el rollback de esta), como pide la regla nueva de `backend/CLAUDE.md` |
| Base de la línea | Proporcional a la línea de la factura (`amount × base_total / total`), no por la tasa: así respeta el descuento de la línea. Si se acredita todo lo que le queda, es exactamente la base restante (sin diferencias de redondeo acumuladas) |
| Saldo | `Invoice::balance()` = total − pagos − notas vigentes. Todo lo que usa el saldo (pagos, entrega, recordatorios, reportes, historial, aviso) quedó correcto sin tocarlo; se agregó la precarga `credited_total` junto a `paid_total` (listado de facturas y recordatorios) y `creditNotes` en los reportes |
| Estado `credited` | Decisión del usuario del 2026-10-29: valor nuevo de `InvoicePaymentStatus` ("Acreditada") para la factura saldada solo con notas, sin pagos. **Cambio de contrato:** el frontend debe reconocerlo |
| Permisos | Decisión del usuario del 2026-10-29: registrar y anular con permisos nuevos `invoice-credit-notes.store` y `invoice-credit-notes.cancel` (cajero); consultar con `invoices.show` (recepcionista y cajero), sin permiso propio |
| Anulación | Un registro mal cargado se anula con motivo (reutiliza `CancelPaymentRequest`), como un pago. La factura con notas vigentes no se anula (`INVOICE_HAS_CREDIT_NOTES`) |
| Errores | En `InvoiceException` (módulo de facturación), sin una clase nueva |
| Número | Texto libre (≤ 30) y timbrado opcional, porque el formato del "otro procedimiento" (V18) no se conoce; único entre las vigentes |
| PDF y reportes | El PDF de la factura lista las notas y el saldo (decisión del usuario). El reporte de ventas agrega `credit_notes` y `net_total` (con sus etiquetas en `ReportExportService::LABELS`); `total` no cambió |
| Avisos | Sin aviso por email al cliente (decisión del usuario) |
| Seeder | `CreditNoteSeeder` (después de `PaymentSeeder`, con el cajero): H13 acreditada entera (estado `credited`) y H07 con una nota parcial y otra anulada. `DatabaseSeederTest` ajusta los estados de cobro y verifica las notas |
| Pruebas | `tests/Feature/Invoices/CreditNoteTest` (6): registro por línea con base proporcional y exacta, línea ajena y scope; tope del saldo, `paid` y `credited` (también en el listado); anulación de la nota y de la factura e inmutabilidad; validaciones y PDF; reporte de ventas y CSV; permisos. Los tests existentes de facturas, pagos, reportes, entregas y avisos pasaron sin cambios |
| Pendiente externo | V18 (procedimiento autorizado y plazo de un año) y V19 (anulación de una factura no recibida) |

### 2.70 Facturas por responsable (2026-10-29)

Entrega M9 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §4.6, §5.7, §7.1 y §9;
decisiones A y F). Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.29.

| Tema | Decisión |
|---|---|
| Tablas | Migración `000069`: `invoices.allocation_id` e `invoice_items.allocation_line_id`, nulos. Probada en una base MySQL temporal (todas las migraciones y el rollback de esta) |
| Facturado neto | `AllocationBillingService` (sin dependencias): base de las líneas en facturas vigentes menos la acreditada por notas (P10). Lo usan la generación, la emisión (R8), la corrección del reparto (P6) y la entrega |
| Condición | Decisión del usuario del 2026-10-29: aseguradora a crédito con vencimiento hoy + `payment_term_days` (30 si no tiene); dueño al contado. Editables en borrador |
| Líneas | Una por porción (decisión del usuario), aunque un concepto tenga dos porciones del mismo cliente. Concepto entero: su cantidad y precio; una parte: cantidad 1 y la cantidad real en la descripción (Ejemplo 5) |
| Una por cliente y versión | Decisión del usuario del 2026-10-29: lo acreditado se vuelve a facturar desde una versión nueva del reparto, no con otra factura en la misma versión |
| PDF | Decisión del usuario: la factura a la aseguradora trae el número de siniestro y la póliza |
| Entrega | Decisión del usuario: el control del deducible (A) se aplica a toda la recepción con siniestro abierto, también a las OT sin reparto. Las OT con reparto se controlan por porción y por factura; las particulares, como siempre |
| Cambio de comportamiento | Con un siniestro abierto de deducible desconocido (nulo) la recepción ya no se entrega. `ClaimTest` (M3) entregaba con deducible nulo: ahora usa deducible 0 |
| Excepciones | Los errores de entrega salen de `VehicleDeliveryException` (como los demás `DELIVERY_*`); `AllocationBillingService` solo responde si falta algo |
| Contrato (F) | `invoices[]` e `invoices_count` en el detalle de la OT con `invoices.show`; `invoice` queda como clave heredada. El historial (`vehicle-history.view`) agrega `invoices[]` sin permiso propio, como ya mostraba `invoice`, y `summary.by_recipient` |
| Bloqueo | Generar: siniestro → OT → reparto → factura. Emitir bloquea la factura y después el reparto (la generación no bloquea facturas existentes, así que no se cruzan) |
| Seeder | La OT de C05 suma un extra aprobado (a cargo del dueño) y `AllocationInvoiceSeeder` (después de `InvoiceSeeder`, con el cajero) emite las dos facturas: la de la aseguradora a crédito, impaga, y la del dueño al contado, cobrada. Es el escenario obligatorio de §7.1; el opcional (deducible mayor a 0) no se sembró. `DatabaseSeederTest` ajusta los conteos de facturación y verifica las dos facturas |
| Pruebas | `tests/Feature/Claims/AllocationInvoiceTest` (5): Ejemplo 1 facturado a cada responsable (importes de la especificación: 1.980.000 y 1.067.000 con IVA), duplicado y cliente sin porciones, `invoices[]` y su ausencia para el mecánico; entrega por factura e historial por destinatario; deducible en la generación, la emisión y la entrega, y `CLAIM_DEDUCTIBLE_LOCKED`; corrección con `ALLOCATION_HAS_INVOICES` resuelta con una nota de crédito; permisos. Los helpers del Ejemplo 1 pasaron a `ClaimTestCase` |
| Fuera de alcance | M10 (deducible mayor a 0, espera G1), M11 (avisos a aseguradoras) y M12 (retenciones, espera V17) |

### 2.71 Reportes del módulo de aseguradoras (2026-10-30)

Entrega M11 de la especificación de aseguradoras ([especificación](especificacion-aseguradoras.md), §9; decisión D y V7).
Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.30.

| Tema | Decisión |
|---|---|
| Alcance | Decisión del usuario del 2026-10-30: M11 son los reportes. Los avisos a la aseguradora (plantillas, contacto de facturación, preferencias) esperan V7; mientras tanto rige D (cliente de la aseguradora sin avisos) |
| Cuentas por cobrar | Decisión del usuario: reporte nuevo `reports/receivables` con permiso `reports.receivables` (cajero), en lugar de ampliar el reporte de clientes. Misma regla de vencimiento que las cuentas por pagar. Agrega antigüedad por días de atraso |
| Tipo de destinatario | Enum `InvoiceRecipientType` (`insurer|customer`). Una aseguradora dada de baja sigue clasificando como aseguradora |
| Resumen del siniestro | Decisión del usuario: por siniestro (`claims/{claim}/summary`) y además un reporte (`reports/claims`, permiso `reports.claims`, cajero; período por fecha del siniestro) |
| Visibilidad | Decisión del usuario: por bloque según permiso. Presupuestado, autorizado y aceptado con `claims.show`; el reparto con `work-order-allocations.show`; facturado y cobrado con `invoices.show` (el jefe de taller no ve facturas, como hoy). Las alertas siguen la misma visibilidad |
| Unidades | Presupuesto, autorización, aceptación y reparto sin IVA; facturación con IVA. Van en bloques separados y no se suman entre sí |
| Totales | Presupuestos: solo los aprobados (los que pasan a OT); se listan todos los no cancelados. Facturas: solo las emitidas; los borradores se cuentan aparte |
| Contrato | Aditivo: `recipient_type` y `recipient_label` en `reports/clients` (`receivables.clients`). Tres rutas nuevas; sin migración |
| Verificación en MySQL | Resúmenes, cuentas por cobrar, reporte de siniestros y CSV corridos de solo lectura sobre la base local sembrada (4 siniestros) |
| Pruebas | `tests/Feature/Claims/InsurerReportsTest` (4): cuentas por cobrar por destinatario con antigüedad, pagos y filtros (aseguradora dada de baja incluida) y exportación; resumen del siniestro de lo presupuestado a lo cobrado con complementario en borrador y alertas; bloques según permiso y permisos de los reportes; reporte de siniestros con filtros, período y exportación. Los reportes existentes no cambiaron sus tests |
| Fuera de alcance | Avisos a la aseguradora (V7), M10 (deducible mayor a 0, espera G1) y M12 (retenciones, espera V17) |

### 2.72 Filtro por tipo de cliente (2026-10-30)

Pedido por la fase FA1 del frontend (aseguradoras y siniestros): el alta de una aseguradora puede vincular un cliente
empresa existente, y el buscador necesita listar solo empresas.

| Tema | Decisión |
|---|---|
| Filtro | `GET clients?kind=person|company` (decisión del usuario del 2026-10-30: en el backend, no filtrando en el frontend, porque el listado es paginado). Aditivo; un valor fuera del enum responde `422 VALIDATION_ERROR` en `kind` |
| Empresas en producción | El frontend admite clientes empresa desde FA0 (2026-10-30): se levanta la advertencia de M1 |
| Pruebas | `ClientKindTest::test_clients_are_filtered_by_kind` |

### 2.73 Conceptos vendidos en el reparto (2026-10-30)

Pedido por la fase FA3 del frontend (reparto y facturación): el editor del borrador muestra una fila por concepto y
necesita saber cuánto debe sumar cada uno aunque el borrador guardado esté incompleto.

| Tema | Decisión |
|---|---|
| Contrato | `WorkOrderAllocationResource.concepts` (decisión del usuario del 2026-10-30: en el backend, no deduciéndolo de las porciones en el frontend). Aditivo y de solo lectura (`AllocationService::concepts`, sobre `WorkOrderSaleBreakdown`): `base_total` (R1), `coverable` (R4: ni extra ni línea del dueño) y `authorized_total` del ítem en la autorización vigente (R3, por ítem). Sin migración ni cambios de reglas |
| Pruebas | `WorkOrderAllocationTest::test_the_allocation_lists_the_sold_concepts` (suma igual a la venta, `coverable`, autorizado y extra) |

### 2.74 Discrepancias D3, D7 y D8 (2026-10-30)

Decisiones del usuario del 2026-10-30 sobre las discrepancias que quedaban abiertas ([deuda técnica](deuda-tecnica.md)). Migración `000070`, probada
en MySQL (también su `down`).

| Tema | Decisión |
|---|---|
| D3 | Se elimina `receptions.approved_by` (columna con su clave foránea, `fillable`, relación, búsqueda del listado y clave del detalle). Nunca se asignaba: siempre era `null`. Cambio de contrato: `ShowReceptionResource` ya no trae `approved_by`; el frontend solo la tenía en el tipo |
| D7 | Índice único en `clients.email`. Los dados de baja ya liberan el email con el sufijo `//deleted_` |
| D8 | `clients.document_number` y `clients.email`, `NOT NULL` (la API ya los exigía) |
| Datos existentes | La migración no inventa datos: si hay clientes sin documento o sin email, o emails repetidos, se detiene con el conteo. En la base local había uno sin email (el cliente de ejemplo del escenario C15) y se completó con el email que ahora le da el seeder |
| Ejemplos | `ClientsSeeder::WITHOUT_EMAIL` pasa a `C15_OWNER`, con email; C15 queda como un presupuesto enviado con su aviso. Los avisos omitidos de ejemplo bajan de 2 a 1 (C16, dado de baja) |
| Avisos sin email | El control de `ClientNotificationService` (omitido al registrar, `CLIENT_WITHOUT_EMAIL` al reenviar) queda como defensa, sin cambios: solo se alcanza con un email vacío, y su test usa eso |
| Pruebas | `ClientKindTest::test_the_database_requires_a_unique_email_and_the_document`, `ReceptionTest` (sin `approved_by`), `DatabaseSeederTest` y los helpers de tests que creaban clientes sin documento o sin email. Dos ajustes por el cambio: `ClaimTestCase` repetía `ana@example.com` entre los clientes de un mismo test (ahora solo el primero), y un test de recordatorios que esperaba avisos omitidos por falta de email reinicia el registro de emails antes de verificar |

### 2.75 Deducible facturado: modalidad neta (M10, 2026-10-30)

Entrega M10 de la especificación (§6.6, Ejemplo 7), con la modalidad candidata que salió de la respuesta a G1. Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.31.

| Tema | Decisión |
|---|---|
| Habilitación | Decisión del usuario del 2026-10-30: implementada y probada completa, detrás de `insurer.deductible_net_mode` (`INSURER_DEDUCTIBLE_NET_MODE`), **apagado por defecto**. La respuesta a G1 la dio un dueño de taller que lleva la contabilidad; la confirmación escrita de un contador (V21) es el requisito para encenderlo en producción |
| IVA del deducible (V15) | Decisión del usuario: se indica en cada siniestro (`deductible_includes_tax`), sin valor por defecto, como la unidad de los importes de una autorización (M6) |
| Deducible mayor que lo cubierto (V16) | Decisión del usuario: se rechaza la confirmación (`ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED`) hasta tener la respuesta |
| Factura del deducible | Decisión del usuario: en la misma factura del dueño (sigue "una vigente por cliente y versión", M9) |
| Modalidad | En el siniestro, copiada de la aseguradora al abrirse (§4.3). Apagado el interruptor, no se elige (422 de validación) y lo cargado no tiene efecto |
| Porción del deducible | `owner_deductible` sobre los mismos conceptos, descontada de lo cubierto en orden de concepto (determinista); R1/R2 sin cambios. La propuesta la arma y el editor la muestra como una columna más |
| R11 | Nombre nuevo (R10 ya era "la OT con reparto no se factura entera"): las porciones del deducible suman la base del deducible asignado a la OT (0 sin la modalidad). Se revalida al generar y al emitir las facturas: si el deducible, su IVA o la modalidad cambian después de confirmar, se genera otra versión |
| R5 | No cuenta el deducible: lo cubren el control del deducible aceptado, R7 y R11 |
| Cambios en el siniestro | Modalidad e IVA del deducible, bloqueados con una factura vigente a la aseguradora (`CLAIM_DEDUCTIBLE_LOCKED`), igual que el importe |
| Datos de ejemplo | Sin escenario: el interruptor viene apagado y `DatabaseSeederTest` no cambia |
| Migración | `000071` (columnas nulas), probada en MySQL con su `down` |
| Pruebas | `tests/Feature/Claims/DeductibleNetModeTest` (5): Ejemplo 7 (propuesta, reglas, facturas de 1.760.000 y 1.287.000 con la línea del deducible, bloqueo del siniestro y entrega), interruptor apagado (validación, regla A en factura y entrega), IVA sin indicar y sin IVA, R11 al confirmar y al facturar, deducible mayor que lo cubierto y modalidad copiada de la aseguradora. Los tests de M8 y M9 no cambiaron |
| Corrección | La revisión del frontend (2026-10-30) mostró que `deductible_fiscal_pending` seguía en `true` con la modalidad neta (el reparto y el resumen decían "no se factura"). Ahora es deducible mayor a 0 **que no se factura** (`AllocationBillingService::deductibleInvoiced`: modalidad neta en vigor y su IVA indicado). Con su verificación en el test del Ejemplo 7 |
| Frontend | Hecho el 2026-10-30: modalidad e IVA en el siniestro y la aseguradora, columna del deducible y reglas nuevas en el editor del reparto |
| Pendiente | V16 (respuesta), V20 (documento de la modalidad) y V21 (encender) |

### 2.76 Emails de ejemplo en mail.com.py (2026-10-30)

Los emails de ejemplo de clientes, aseguradoras (contactos), proveedores y siniestros usaban `example.com` (y `.test`), que publican un "null MX": no pasan `email:rfc,dns` con `EMAIL_DNS_CHECK=true`, y no se podía editar un siniestro de ejemplo (el email del asegurado se copia del cliente).

| Tema | Decisión |
|---|---|
| Dominio | Decisión del usuario del 2026-10-30: `mail.com.py`, como los usuarios de ejemplo. `nombre@example.com` → `nombre@mail.com.py`; `nombre@empresa.example.com` y `nombre@empresa.test` → `nombre.empresa@mail.com.py` |
| Riesgo | Es un dominio real con correo: con un SMTP configurado, un aviso reenviado de un cliente de ejemplo sale de verdad (hoy `MAIL_MAILER=log`). `NotificationSeeder` sigue usando el mailer `array` |
| Base local | Los seeders no corrigen lo que ya existe: los datos de ejemplo de la base local se actualizaron con el mismo reemplazo (clientes, asegurados de siniestros, contactos de aseguradoras y proveedores) |
| Pruebas | `DatabaseSeederTest` (email del cliente C15) |

### 2.77 Actualización de dependencias (2026-11-01)

Pedido del usuario: las versiones más actuales y compatibles en los dos repositorios, para dejar iguales sus dos equipos.

| Tema | Decisión |
|---|---|
| Backend | `composer update` dentro de los rangos de `composer.json`, sin cambiarlos: Laravel 13.39, PHPUnit 12.5.42, Symfony 7.4.22 y otros parches. `composer outdated` queda vacío y `composer audit` sin avisos |
| Frontend | `npm update` dentro de los rangos, más ApexCharts (abajo). Siguen por compatibilidad `typescript` 6.0.3 (`typescript-eslint` exige `<6.1.0`) y `@types/node` 24 (el runtime es Node 22) |
| Licencia de los gráficos | Decisión del usuario, informado del cambio: `apexcharts` 4.7.0 → 8.7.0 y `react-apexcharts` 1.7.0 → 2.2.0, en versión exacta. Ya no son MIT: licencia dual, gratis por debajo de USD 2 millones de ingresos anuales; la OEM (paga) puede aplicar a un SaaS con gráficos interactivos. **Revisar antes del primer taller comercial** |
| Efecto en el frontend | `react-apexcharts` 2 es ESM: se quitó el envoltorio de `default` en `Chart.tsx`. El paquete lazy de gráficos pasa a unos 280 kB gzip; `react-apexcharts/core` permitiría reducirlo |
| Vulnerabilidades | Producción, sin avisos en los dos repositorios. Quedan 12 moderadas en el frontend, solo de desarrollo (`minimatch`, por ESLint), sin arreglo compatible |
| Pruebas | Backend: 472 tests. Frontend: 38 tests, build y lint después de `npm ci`. Ningún test cubre los gráficos: se renderizaron los tipos en uso (barras, barras horizontales y donut, con las opciones de los reportes) en Chrome sin interfaz, sin errores, y se revisó la captura |
| Reinstalar | `composer install` y `npm ci`, nunca `npm install`: la diferencia entre los equipos era un `package-lock.json` reescrito sin cambios en `package.json` |

### 2.78 Configuración del taller en la base (T1, 2026-11-01)

Primera entrega de la línea T, la única sin validaciones pendientes. Sirve también sin SaaS. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.32.

| Tema | Decisión |
|---|---|
| Alcance | `company.*`, tasa de IVA por defecto, remitente y horarios de avisos, en `system_settings` (sin migración). Quedan afuera `invoice.decimals`, `maintenance.*`, `insurer.*` y los destinatarios internos: la especificación no los incluye |
| Valores | Solo se guarda lo cambiado; `null` vuelve al `.env`. El frontend manda solo los campos cambiados, para no fijar en la base los valores del `.env` |
| Aplicación | `config()->set`, como prevé la especificación (§3.6): el resto del código no cambia. Por request (una consulta), por job y en la tarea de recordatorios, no al arrancar: la base puede no estar disponible (`composer install`, `migrate`) |
| Worker | `Queue::before` reaplica antes de cada job, y el remitente va en el `Envelope` porque el mailer guarda el global al crearse |
| Tasa de IVA | Decisión del usuario: editable por el administrador (0, 5 o 10), con aviso previo en la pantalla y `meta.warnings`. Rige desde que se guarda, también en documentos en curso |
| Hora de los recordatorios | Decisión del usuario: en hora de Paraguay. **Cambio de comportamiento:** con el valor por defecto salían a las 08:00 UTC (05:00 de Paraguay) y ahora a las 08:00 de Paraguay. La tarea pasa a `everyMinute()` con `when()`: no se puede leer la base al cargar `routes/console.php` |
| Permiso | Se reutiliza `system-settings.update`, también para leer: los datos solo se usan en esa pantalla |
| Hallazgo | La aplicación corre en UTC: deuda #17, resuelta después (2.79) |
| Tasa de un documento ya calculado | La prueba en el navegador mostró que el PDF de un presupuesto aprobado al 10 % decía "IVA 5%" junto a su importe del 10 %: la etiqueta salía de la configuración, que hasta T1 era fija. Ahora sale de los importes guardados (`Budget::taxRate`), sin migración. El diálogo "Facturar OT" tampoco afirma ya "IVA 10%": era un texto fijo |
| Pruebas | `tests/Feature/Settings/WorkshopSettingsTest` (14): valores por defecto, reemplazo, vuelta al `.env`, tasa 0, tasa nueva en la factura y su aviso, tasa del PDF del presupuesto, totales iguales por defecto, validaciones, permisos por rol, auditoría, remitente, job, comando y hora local. Frontend: `WorkshopSettingsCard.test.tsx` (4). Revisión en Chrome (2026-11-01) sobre una copia temporal de la base (`synctaller_t1`, borrada después): error de validación, aviso de la tasa, guardado, recarga, vaciar un campo, PDF, factura al 5 % y 403 de la recepcionista, sin errores de consola |

### 2.79 Zona horaria: hora de Paraguay (deuda #17, 2026-11-01)

| Tema | Decisión |
|---|---|
| Problema | La aplicación corría en UTC: desde las 21:00 de Paraguay `now()` ya era el día siguiente. Una factura emitida a la noche salía con fecha de mañana, y el pago con la fecha real se rechazaba por "anterior a la emisión". También se movían filtros y reportes |
| Opción elegida | Decisión del usuario, entre tres (toda la aplicación en hora local; guardar UTC y calcular el día local; parche mínimo): `app.timezone` = `APP_TIMEZONE`, por defecto `America/Asuncion`. Un solo cambio corrige `whereDate`, validaciones (`today`), rangos y fechas de los Resources, sin tocar cada uso |
| Por qué no UTC | Es el estándar, pero exigía revisar unos 49 filtros, 77 formatos de fecha y 22 rangos, y cada omisión sería un error silencioso. Paraguay no tiene horario de verano (UTC-3 fijo), así que la hora local no es ambigua, y la base por taller (T2) permite que cada taller tenga su zona |
| Límite | En un país con horario de verano habría una hora ambigua por año, y un informe entre talleres de distintas zonas necesitaría convertir horas |
| Datos | Decisión del usuario: la base local solo tiene datos de ejemplo, sin conversión. Sus horas ya estaban pensadas como locales (una OT a las 17:00 se veía a las 14:00 y ahora a las 17:00) |
| API | Las fechas con hora siguen viajando en UTC (`Z`); el frontend las muestra según el navegador. Sin cambios de contrato |
| T1 | Se quitó `notifications.timezone`: ya no hace falta |
| Frontend | `AuthorizationFormModal` calculaba hoy con `toISOString()` (UTC): usa `todayInput()` |
| **Antes de T6** | Laravel escribe la hora local y las columnas `timestamp` de MySQL la convierten según la zona de la sesión. Aquí es la del sistema (UTC-3). En producción, fijar `database.connections.mysql.timezone` o `default-time-zone` en `-03:00`, y usar la misma al restaurar un respaldo |
| Pruebas | `tests/Feature/Settings/TimezoneTest` (3), con instantes absolutos en UTC: fallan con `APP_TIMEZONE=UTC`. Frontend: fecha propuesta a la noche. Revisión en Chrome sobre una copia temporal (`synctaller_tz`, borrada después): OT con sus horas correctas y factura emitida con la fecha y la hora del reloj, también en MySQL |

### 2.80 Revisión del spike T0 y decisiones para T2 (2026-11-01)

Auditoría y medición antes de T2 (`spike-t0/informe.md`, sección 8). No se cambió código del producto ni se aprobó todavía
instalar la dependencia en `main`. Se llaman **TD** porque `D1–D10` ya son las discrepancias de la [deuda técnica](deuda-tecnica.md).

| # | Decisión del usuario |
|---|---|
| TD1 | Paso 0 hecho en una rama descartable. Lo necesario para repetirlo está en `spike-t0/` |
| TD2 | Paquete **4.2.3 desde el 2026-11-09**, cuando cumple dos semanas. 4.3.0 no aporta lo suficiente con un `tenants:migrate` propio. **T2 no empieza antes** y repite la medición con esa versión |
| TD3 | `tenants.domain`, sin `tenant_domains` |
| TD4 | Id entero |
| TD5 | `active` y `suspended` en T2; `provisioning` y `cancelled` en T5; el mantenimiento es un dato aparte. Sin `deleted` ni `provisioning_failed`: la fila del taller no se borra |
| TD6 | Hora de recordatorios por taller, como en T1, recorriendo los activos cada minuto |
| TD7 | Reintentos de jobs hasta 6 horas |
| TD8 | Sin `X-Tenant`: hosts reales también en local y tests |
| TD9 | Los umbrales de G no cambian; conexión persistente solo en la central |
| TD10 | `DB_DATABASE` vacío en producción: sin taller activo, una consulta falla |
| TD11 | Taller cancelado: `404 TENANT_NOT_FOUND` |

| Hallazgo | Efecto en T2 y T3 |
|---|---|
| El registro de Spatie se instancia al arrancar, antes de identificar el taller | La tarea `initializeCache()` es obligatoria también en HTTP: sin ella, los permisos se comparten entre talleres. Comprobado |
| `forgetCachedPermissions()` borra la cache | No usarla al activar un taller (corrige §3.6): suma unos 140 ms por request |
| El paquete borra el job si no encuentra el taller, antes de lanzar la excepción | Por lectura del código, no llegaría a `failed_jobs`: validar al despachar y no borrar filas de `tenants`. Verificar con un test |
| Las tareas de cambio no abren conexión, y la activación corre en `JobProcessing`, antes del middleware del job | Una tarea que consulte la base, como aplicar T1, haría fallar el job antes del middleware. Se separa cambiar (sin E/S) de preparar (`TenantRuntime::ensureReady()`) |
| `ApplyWorkshopSettings` corre en tres lugares | Se unifica en T2 |
| `$tries = 1` es incompatible con liberar el job | `retryUntil` con `maxExceptions = 1`: un error dentro de `handle` no se reintenta, porque podría duplicar el email |
| `failed_jobs` y `job_batches` usan `DB_CONNECTION` | Fijarlos en la central. También CORS para los dominios de taller |
| Sin límite de intentos en el login | Fuera de multitenancy. Resolver antes del primer taller comercial y probar el prefijo del `RateLimiter` |

Plan: pasos 1 a 3 en T2 (base central, identificación, unificar T1), 4 y 5 en T3 (jobs, scheduler) y 6 y 7 en T5
(`tenants:migrate`, suspensión). Los tests permanentes van en `tests/Feature/Tenancy` y cada uno debe fallar al quitar su
protección.

### 2.81 Skills del proyecto (2026-11-01)

Primeras Skills de Claude Code, versionadas en `.claude/skills/`. Las reglas siguen en `docs/README.md` y los `CLAUDE.md`: las Skills
indican qué leer, no las repiten.

| Tema | Decisión |
|---|---|
| `retomar` | Solo lectura: informa por separado el último commit y el último checkpoint validado, y propone el siguiente paso. No corre los tests |
| `cerrar-entrega` | Solo la invoca el usuario. Se detiene si la entrega no está validada, pide confirmación si no puede determinar qué documentar y no hace commit |
| `validar-docs` | Solo lectura. Enlaces, documentos huérfanos, rutas citadas y cifras contra el código |
| Cifras | Toda cifra se compara con el código, salvo una marca explícita en su misma cláusula. Las excluidas se cuentan y `--detalle` las lista. Motivo: un filtro para evitar falsos positivos había ocultado el error de `README.md`, 45 services en vez de 47 |
| Validador en PHP | PHP es requisito del proyecto; Node es opcional en el backend. Pruebas: `.claude/skills/validar-docs/scripts/check-docs-test.php` |
| Local | `.claude/settings.local.json` queda fuera de Git |
| `medir-tenancy` | Sin crear: se decide al arrancar T2, con un caso real que medir |

### 2.82 Monorepo, estilo con Pint y baseline de tests (2026-11-24)

| Tema | Decisión |
|---|---|
| Monorepo | Decisión del usuario: `synctaller-backend` y `synctaller-frontend` se unen en `rubenminarro/synctaller` sin su historial de Git. Cada app conserva sus dependencias, lock y `.env`; la raíz orquesta (`package.json`) y valida (CI con filtro por carpeta) |
| Estilo | Decisión del usuario: se aplicó `vendor/bin/pint` con su configuración por defecto (preset de Laravel) a todo el backend, en un cambio solo de formato (389 archivos), aprovechando el arranque del monorepo. Resuelve la deuda #18. Desde entonces `pint --test` corre en `npm run lint` y en la CI |
| Baseline | La corrida completa posterior (tests del backend, ESLint, Vitest y build) quedó en verde y es la línea base, registrada en `CLAUDE.md` y en la última verificación del roadmap |
| Tests en el día a día | Decisión del usuario: solo tests puntuales de lo que se toca; la suite completa, a pedido del usuario. La CI la corre en cada push y pull request |

### 2.83 Respuestas de la contadora y plan que sigue (2026-11-24)

El cuestionario del 2026-10-29 volvió respondido por **una contadora** (confirmado por el usuario; el documento no trae los
datos de quien responde). Transcripción y efectos en la [especificación](especificacion-aseguradoras.md), §10.1
("Respuestas de la contadora"). Ninguna regla vigente cambia hasta implementar cada entrega.

| Tema | Decisión |
|---|---|
| V21 | Cumplida: es la confirmación escrita de un contador que pedían M10 y M12. Lo que valía como base (2.67) queda confirmado con los ajustes de abajo |
| V16 | Respuesta: el dueño paga el valor real, nunca el deducible completo, y la aseguradora recibe factura. Decisión del usuario («lo más conveniente»): el deducible facturado en una OT es **como máximo lo cubierto** por la aseguradora en ella; lo que sobra no se cobra; la aseguradora se factura por lo que le quede y, si no le queda nada, no hay factura en cero. Reemplaza el rechazo de 2.75 (`ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED`) |
| M10 | El interruptor se enciende después de implementar V16. Hasta entonces sigue apagado por defecto |
| V17 y M12 | Rediseño (§9, versión 4): cualquier cliente puede retener; IVA o renta; número y timbrado del comprobante; un comprobante para varias facturas; solo facturas a crédito. Decisión del usuario: el **importe lo carga el cajero** tal como figura en el comprobante y, para el IVA, la API sugiere el 30 % del IVA. El monto mínimo para retener no se valida. Falta aprobar el diseño |
| V19 | Decisión del usuario (la práctica general con cualquier empresa): se anula solo una factura **emitida en el mes en curso** (todavía no declarada), con el motivo de siempre; después corresponde una nota de crédito. Cambia la anulación vigente (6.10) al implementarse |
| V10 | Decisión del usuario: los datos del cliente (dirección, teléfono y correo) **no bloquean** la emisión. La factura los guarda y los muestra, y la API informa los que faltan para que el frontend avise |
| V11 | `REC-` ya cumple la numeración correlativa. El recibo agrega la condición de la factura y el siniestro con su póliza |
| V18 | El timbrado de la nota de crédito registrada pasa a ser obligatorio. «Antes del cierre del ejercicio» es una recomendación: no se valida |
| V15 y V20 | V15 confirma el diseño (el deducible no incluye IVA salvo que la póliza lo diga; 10 %). V20 suma dos tipos de documento al siniestro: contrato y cédula del declarante |
| V22 | Anticipos sigue fuera del MVP; la factura a crédito con recibos ya cubre una de las dos formas |
| V14 y G10 | Conservación: 5 años. Exportación antes de borrar y suspensión por etapas (aviso, gracia, solo lectura): revisan P9 en la línea T, decisión comercial pendiente |
| Sin respuesta | V3 y V13 (talleres), V5 y la parte legal de V13 (asesor legal). No bloquean. Van en el [cuestionario pendiente](https://claude.ai/artifact/2APciv4PaFoKoPsDfAtJv1), junto con los términos comerciales de la suspensión (V14) y confirmaciones opcionales de la contadora sobre V16, V19, V10 y M12 |
| Orden | 1) recibo completo (V11); 2) M12, si se aprueba el diseño; 3) datos del cliente en la factura (V10); 4) ajustes chicos (V18, V20, V15); 5) anulación (V19); 6) V16 y encender M10. Cada una en su rama |

### 2.84 Retenciones de IVA y renta (M12, 2026-11-24)

Entrega M12 con el diseño de la versión 4 de la [especificación](especificacion-aseguradoras.md) (§9), aprobado por
el usuario al pedir que empiece. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.33.

| Tema | Decisión |
|---|---|
| Alcance | Cualquier cliente puede retener, no solo las aseguradoras (V17). Solo facturas emitidas a crédito |
| Importe | Decisión del usuario: el del comprobante, cargado por el cajero. La API sugiere el 30 % del IVA (`invoice.vat_withholding_percentage`), menos lo ya retenido de IVA y sin pasar el saldo; para la renta no hay sugerencia porque no se conoce su porcentaje (pregunta C4 del cuestionario pendiente) |
| Comprobante | Número y timbrado obligatorios. Un comprobante puede cubrir varias facturas: una fila por factura. Duplicado = mismo comprobante e impuesto vigentes en la misma factura (409) |
| Monto mínimo | No se valida (V17: solo se retiene por encima de un monto): se registra lo que dice el comprobante |
| Rutas | `invoices/{invoice}/withholdings`, como las notas de crédito (P10): registrar, anular con motivo, listar y ver. Una por factura, sin endpoint para varias a la vez |
| Estado de cobro | Una retención cuenta como un pago: con saldo, `partial`; sin saldo, `paid`. `credited` queda para la factura saldada solo con notas de crédito. Por eso la factura de la aseguradora de C05 de los datos de ejemplo pasó de `unpaid` a `partial` |
| Anulación de la factura | Bloqueada con retenciones vigentes (`INVOICE_HAS_WITHHOLDINGS`), como con pagos y notas de crédito |
| Caja y reportes | Sin movimiento de caja: `payments/summary` y lo cobrado del reporte de ventas no cambian; el reporte de ventas trae `withholdings` aparte, por la fecha de la retención |
| Saldo | `Invoice::balance()` resta las retenciones vigentes. Todo lugar que precargaba `creditNotes` o `credited_total` precarga también `withholdings` o `withheld_total`, para no hacer una consulta por factura |
| Migración | `000072` (tabla `invoice_withholdings`), probada en MySQL con su `down` |
| Datos de ejemplo | `WithholdingSeeder`: la retención de IVA sugerida y una de renta anulada en la factura de la aseguradora de C05. `DatabaseSeederTest` verifica los dos estados y los dos impuestos |
| Pruebas | `tests/Feature/Invoices/InvoiceWithholdingTest` (5): sugerencia, saldo, estado, caja y ventas; condición, tope, fechas, validación y duplicados; anulación y bloqueo de la factura; cuentas por cobrar y PDF; permisos por rol |
| Verificación | En el navegador, sobre una base temporal sembrada: cajero (alta con la sugerencia, error de tope, anulación, reporte de ventas y resumen del siniestro) y recepcionista (solo lectura) |

### 2.85 Recibo completo (V11, 2026-11-24)

Primera entrega del orden de la sección 2.83. La contadora respondió (V11) que el recibo, sin timbrado pero correlativo,
declara la factura que cancela, la forma de pago (contado o crédito), la fecha y los detalles del siniestro. Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.18.

| Tema | Decisión |
|---|---|
| Numeración | `REC-` ya era correlativo y sin huecos (los pagos se anulan, no se borran): sin cambios |
| Forma de pago | Se muestra la **condición de la factura** (siempre crédito: solo esas tienen recibo), además del medio de pago que ya estaba |
| Siniestro | Número (con el código `SIN-`), póliza y aseguradora cuando la factura sale de un reparto (M9), sea la de la aseguradora o la del dueño. La factura en PDF sigue mostrándolo solo en la de la aseguradora |
| Pruebas | `AllocationInvoiceTest` (recibo de la factura a la aseguradora con el siniestro) y `DocumentPdfTest` (factura particular, sin siniestro), sobre el HTML que recibe la vista |

### 2.86 Datos del cliente en la factura (V10, 2026-11-24)

Tercera entrega del orden de la sección 2.83. La contadora respondió (V10) que toda factura consigna dirección, teléfono
y correo del cliente. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.10.

| Tema | Decisión |
|---|---|
| Bloqueo | Decisión del usuario (2.83): dirección, teléfono y correo **no bloquean** la emisión. Solo el RUC/CI sigue bloqueando |
| Copia | El borrador copia del cliente dirección, teléfono y correo; editables en borrador como el resto de la cabecera |
| Factura particular | No copiaba la dirección (solo la del reparto lo hacía). Decisión del usuario: se corrige en esta entrega |
| Facturas anteriores | Decisión del usuario: quedan sin teléfono ni correo. Una factura emitida conserva lo que se imprimió; no se completan con los datos actuales del cliente |
| Contrato | Solo se agregan claves: `customer.phone`, `customer.email` y `customer.missing` (`address`, `phone`, `email`) en el detalle. El listado no cambia |
| Validación | Teléfono y correo con el formato del alta de clientes; el correo hasta 255 caracteres (el tamaño de la columna) |
| Migración | `000073` (`customer_phone` y `customer_email` en `invoices`), probada en MySQL con su `down` |
| Frontend | Teléfono y correo en el detalle y en "Editar datos"; aviso en el borrador con los datos que faltan |
| Pruebas | `InvoiceDraftTest` (copia, edición, validación, `missing` y emisión sin bloqueo), `AllocationInvoiceTest` (copia en el reparto), `DocumentPdfTest` (PDF) y `EditInvoiceModal.test.tsx` |
| Pendiente | El dígito verificador del RUC (la otra parte de V10) sigue esperando la documentación de la SET |

### 2.87 Ajustes V18, V20 y V15 (2026-11-25)

Cuarta entrega del orden de la sección 2.83: los ajustes chicos que dejaron las respuestas de la contadora. Reglas vigentes
en [reglas de negocio](reglas-de-negocio.md), 6.28 (notas de crédito), 6.24 (documentos del siniestro) y 6.31 (IVA del
deducible).

| Tema | Decisión |
|---|---|
| V18, timbrado | El timbrado de la nota de crédito registrada pasa a ser **obligatorio** (`stamp_number` `required`; `VALIDATION_ERROR`, 422). Decisión del usuario: solo para los registros nuevos. Las notas ya registradas sin timbrado quedan como están (la columna sigue admitiendo nulo) y no se agrega cómo completarlas |
| V18, plazo | «Antes del cierre del ejercicio» es una recomendación: decisión del usuario, no se valida ni se avisa |
| V20 | Tipos nuevos en `ClaimDocumentType`: `contract` ("Contrato") y `declarant_id` ("Cédula del declarante"). La columna `type` es texto: sin migración |
| V15 | Decisión del usuario: «no incluye IVA» es el valor inicial **solo en el formulario de alta del frontend**. La API no cambia (nulo sigue siendo posible y sigue bloqueando con la modalidad neta) y los siniestros existentes no se tocan. Sin deducible el campo no se muestra y el alta envía `null` |
| Contrato | Cambia una validación (timbrado obligatorio) y se suman dos valores al enum de tipos de documento. Sin rutas, permisos ni `error_code` nuevos |
| Datos de ejemplo | `CreditNoteSeeder` carga el timbrado en sus notas |
| Pruebas | `CreditNoteTest` (sin timbrado → 422), `ClaimDocumentTest` (los dos tipos nuevos), `AllocationInvoiceTest` (el body con timbrado) y `claims/api.test.ts` (valor inicial del alta) |

### 2.88 Anulación solo en el mes de emisión (V19, 2026-11-25)

Quinta entrega del orden de la sección 2.83. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.10.

| Tema | Decisión |
|---|---|
| Regla | Una factura emitida se anula solo si `issue_date` cae en el mes en curso: todavía no se declaró. Después corresponde una nota de crédito registrada (6.28). `issue_date` es siempre el día de la emisión, así que es una referencia confiable |
| Mes | El de la zona de la aplicación (`APP_TIMEZONE`, `America/Asuncion`). El último minuto del mes todavía admite anular |
| Error | `INVOICE_CANCELLATION_PERIOD_CLOSED`, 422, nuevo. Se valida después de `INVOICE_NOT_CANCELLABLE` y antes de pagos, notas de crédito y retenciones |
| Excepciones | Decisión del usuario: ninguna, ni para el administrador. Sin permiso nuevo |
| Alcance | Decisión del usuario: todas las facturas, también las del reparto (6.29) |
| Contrato | Campo nuevo `is_cancellable` en el detalle (`ShowInvoiceResource`): emitida y dentro del mes. Así el frontend no repite la regla. Sin rutas, permisos ni códigos HTTP nuevos |
| Frontend | Decisión del usuario: fuera de plazo el botón "Anular" no se muestra y un aviso remite a la nota de crédito (solo a quien tiene `invoices.cancel`) |
| Datos existentes | Las facturas emitidas en meses anteriores dejan de poder anularse desde la entrega. Los datos de ejemplo anulan el mismo día de la emisión: no cambian |
| Pruebas | `InvoiceIssueTest` (límite del mes con instantes en UTC y borrador no anulable) e `InvoiceDetailPage.test.tsx` (botón y aviso) |

### 2.89 Deducible mayor que lo cubierto y encendido de M10 (V16, 2026-11-25)

Sexta y última entrega del orden de la sección 2.83. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.31.
Reemplaza el rechazo provisorio de la sección 2.75.

| Tema | Decisión |
|---|---|
| Tope | El deducible que se factura en una OT (porciones `owner_deductible`) es la base del deducible asignado, como máximo lo que la aseguradora cubre en ella: sus porciones más las del deducible. Un solo cálculo, `AllocationBillingService::expectedOwnerDeductible`, para la propuesta, R11 y el control al facturar (`ownerDeductibleBase` conserva la base sin tope para la propuesta) |
| Lo que sobra | Decisión del usuario (recomendación): no se cobra ni pasa a otra OT del mismo siniestro. R7 y la sugerencia del deducible de la OT siguiente siguen contando el deducible asignado entero; para cobrarlo en otra OT, el cajero baja a mano el de la primera |
| Regla retirada | `deductible_covered` y su `ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED` dejan de existir: un deducible mayor que lo cubierto se confirma |
| Factura en cero | No hace falta código: sin porciones, la aseguradora no figura entre los responsables y generarle la factura da `ALLOCATION_CLIENT_NOT_RESPONSIBLE` (422, existente). La entrega no cambia |
| Revalidación | Con el tope alcanzado, si el deducible baja o sube sin quedar por debajo de lo cubierto (por ejemplo, al indicar que incluye el IVA), R11 sigue cumpliéndose y no se pide otra versión del reparto: el dueño ya paga el máximo |
| Contrato | Campo nuevo `summary.deductible_uncollected` en el reparto (base sin IVA que no se cobra, `0.00` si no hay). Sin rutas, permisos ni códigos HTTP nuevos |
| Cancelación del siniestro | Decisión del usuario (recomendación): las porciones `owner_deductible` también la bloquean, con el mismo `CLAIM_HAS_INSURER_ALLOCATIONS`. Sin eso, con todo lo cubierto pasado al deducible, el siniestro se cancelaba con la factura del deducible vigente. Cambia el mensaje, no el código |
| Encendido de M10 | Decisión del usuario (recomendación): `INSURER_DEDUCTIBLE_NET_MODE` pasa a `true` por defecto (`config/insurer.php` y `.env.example`) y el interruptor se conserva para apagarlo sin tocar código. La modalidad sigue eligiéndose por aseguradora y por siniestro: sin ella rige la regla A. Cada `.env` existente conserva su valor |
| Datos de ejemplo | Decisión del usuario (recomendación): sin escenario nuevo; los siniestros de ejemplo no tienen modalidad y `DatabaseSeederTest` no cambia |
| Frontend | El editor del reparto pierde la etiqueta de `deductible_covered` y muestra un aviso con el deducible no cobrado, en el borrador y en el confirmado, con el importe de la API |
| Pruebas | `DeductibleNetModeTest`: el caso del deducible mayor que lo cubierto pasa a confirmarse (sin porciones de la aseguradora, `deductible_uncollected`, cancelación bloqueada, cambio del IVA sin otra versión, factura de la aseguradora rechazada, la del dueño de 3.047.000 y la entrega); el del interruptor apagado lo fija explícitamente |

### 2.90 T2, paso 1: base central, paquete y modelo `Tenant` (2026-11-25)

Primer paso de T2 según el plan de la sección 2.80. Solo infraestructura: **la API no cambia**, porque todavía nada activa
un taller. La identificación por host es el paso 2.

| Tema | Decisión |
|---|---|
| Medición | Se repitió el paso 0 con 4.2.3 y diez talleres (`spike-t0/informe.md`, sección 9). Con la conexión persistente a la central, todos los endpoints quedan dentro de los umbrales de G (+11,2 ms de p95 como máximo, umbral 15 ms) |
| Paquete | Decisión del usuario: se aprueba `spatie/laravel-multitenancy` **4.2.3**, fija (TD2). La 4.3.1 (2026-11-04) ya cumple dos semanas, pero sus cambios son de colas: se revisa al llegar a T3 |
| Conexiones | `central` (registro de talleres, `DB_CENTRAL_DATABASE`, por defecto `synctaller_central`, con `PDO::ATTR_PERSISTENT`) y `tenant` (plantilla sin base, sin conexión persistente), como en §3.3. Usan el motor de `DB_CONNECTION`: MySQL en desarrollo, SQLite en los tests. `DB_CONNECTION` no cambia hasta el paso 2 |
| Tabla `tenants` | En `database/migrations/central`, que el `migrate` de siempre no ve: `id`, `name`, `domain` y `database` únicos, `status` (`App\Enums\TenantStatus`: `active` y `suspended`, TD5) y `maintenance` (booleano). Se migra con `php artisan migrate --database=central --path=database/migrations/central` |
| Modelo | `App\Models\Tenant` hereda del modelo del paquete, que fija la conexión central. Sin escenario en los seeders de ejemplo: no es un dato del taller |
| Tareas al activar | La base del paquete, más dos propias en `app/Multitenancy/Tasks`: `PrefixTenantCacheTask` (prefijo `tenant:{id}:`) y `SwitchTenantPermissionsCacheTask` (`initializeCache()`, sin `forgetCachedPermissions()`, 2.80) |
| Prefijo de cache | Hallazgo de la medición: el del paquete (`tenant_id_{id}`, sin separador) hace que la clave `0abc` del taller 1 y la `abc` del taller 10 coincidan. Se usa el de §3.6, con separador |
| Colas | `queues_are_tenant_aware_by_default = false` hasta T3. El paquete revisa todos los jobs: uno que considere del taller y no traiga taller lo borra y falla, y en este paso ningún job lleva taller |
| Base local | Decisión del usuario: se crea `synctaller_central` en el MySQL de desarrollo y se migra. `synctaller` no se toca |
| Pruebas | `tests/Feature/Tenancy` (10 tests), con la central en otro archivo SQLite (`database/testing-central.sqlite`) migrado una vez por ejecución (`Tests\Concerns\UsesCentralDatabase`). Se comprobó que cada test de las tareas falla al quitar su protección: la tarea de base, el prefijo propio, la tarea de permisos y las colas apagadas |

### 2.91 Se quita la guía de Postman (2026-11-25)

| Tema | Decisión |
|---|---|
| Guía | Decisión del usuario: se borra `docs/testing/guia-postman.md` con la carpeta `docs/testing/` y todas sus referencias (los `CLAUDE.md`, el `README.md`, el índice de `docs/`, `development/testing.md`, `modules/README.md` y la especificación). Ya figuraba como no ejecutada contra la API actual |
| Contrato | Sin documento manual: el contrato es el código (`routes/api.php`, Form Requests y Resources), con el formato común de `backend/CLAUDE.md`, y lo cubren los tests de cada módulo |
| Por cambio | "Cambiar la API" deja de pedir actualizar la guía en `docs/README.md` y en el `CLAUDE.md` de la raíz |

### 2.92 Avisos de seguridad en dependencias (deuda #19, 2026-11-25)

| Tema | Decisión |
|---|---|
| Alcance | Decisión del usuario: resolver la deuda #19 antes del paso 2 de T2. `composer audit` informaba 8 avisos en 5 paquetes; tres tocan el host o los proxies de confianza, que importan para identificar el taller por el host |
| Versiones | Las primeras que corrigen todos los avisos y tienen dos semanas publicadas: `laravel/framework` 13.42.0 (2026-11-10; la corrección empieza en 13.40.0) y `symfony/http-foundation`, `http-kernel`, `routing` y `yaml` 7.4.23 (2026-11-04). Las 7.4.24 y Laravel 13.43 y 13.44 son de la última semana y quedan fuera |
| Actualización mínima | Solo esos cinco paquetes (`composer update` con la versión de cada uno, sin `--with-dependencies`): con dependencias, Composer subía otros 25 paquetes a versiones de esta semana. El `composer.json` no cambia: las restricciones ya admitían esas versiones |
| Proxies | La aplicación no configura proxies de confianza (`bootstrap/app.php`), así que el aviso de `private_ranges` no la alcanzaba como está. Se corrige igual: el paso 2 puede necesitarlos detrás de un balanceador |
| Revisión | Entre 13.39 y 13.42 no hay cambios que rompan lo que usa la aplicación: correcciones de base de datos, colas y colecciones, y `preventLazyLoading` con `cursor()`, que la aplicación no usa |

### 2.93 T2, paso 2: identificación del taller por el host (2026-11-25)

Segundo paso de T2 según el plan de la sección 2.80. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md),
6.34. La API no cambia mientras haya un solo taller: lo nuevo son los cuatro `error_code` `TENANT_*`.

| Tema | Decisión |
|---|---|
| Middleware | `IdentifyTenant`, en el grupo `api` antes de `ApplyWorkshopSettings` y de `auth:sanctum`, con el orden de §3.2. No olvida el taller al terminar: cada request es un proceso. `getHost()` ya da el host en minúsculas y sin puerto |
| Errores | `TenantException` (hereda de `AppException`) con los cuatro códigos de §3.2. Mensajes aprobados por el usuario. Si la base no responde, el taller no queda activo y el detalle va al log |
| Conexión por defecto | Decisión del usuario: `tenant` **solo en HTTP**. Una tarea nueva, `SwitchDefaultConnectionTask`, la cambia al activar un taller y devuelve la anterior al olvidarlo. La consola, el worker y el scheduler siguen con `DB_CONNECTION` hasta T3, donde se completa el fallo cerrado de TD10. Motivo: la cola, la cache y los recordatorios todavía no saben de talleres, y con `tenant` sin base dejarían de funcionar |
| Colas | Hallazgo: con los listeners de colas del paquete, un job que no es "del taller" olvida el taller y al terminar lo vuelve a activar, lo que reconecta `tenant`. Un job `sync` (en los tests, o un `dispatchSync`) dejaba el resto del request fuera de su conexión. Hasta T3 no se registran (`DeferQueueTenancyAction`): los jobs corren donde se procesan, como antes de la línea T. T3 los hace llevar su taller (§3.5) |
| Registro | Decisión del usuario: comando `tenants:register {name} {domain} {database}`, que solo crea la fila (el alta completa es T5). El dominio es solo el host, en minúsculas |
| Desarrollo | Decisión del usuario: el taller #1 se registra con dominio `127.0.0.1` y base `synctaller`, el host al que ya llama el frontend (`VITE_API_URL`). Sin cambios en el frontend ni en el `.env` |
| Frontend | Decisión del usuario: sin cambios. El SPA ya muestra el `message` de la API; una pantalla propia para los `TENANT_*` se decide con varios talleres reales. CORS para varios orígenes y `VITE_API_URL` por taller quedan para T4 |
| Proxies | Sin proxies de confianza: se usa el `Host` del request. Se configuran con la infraestructura (T4) |
| Tests | Todo test corre en un taller de prueba (`TestCase`, id 1000) registrado con el host de `APP_URL` y la base de siempre, activado antes de RefreshDatabase para que su transacción quede en `tenant`. La central se migra una vez por ejecución para toda la suite (reemplaza `UsesCentralDatabase`). Los tests con varios talleres usan bases extra (`UsesTenantDatabases`, `database/testing-tenant-{nombre}.sqlite`) y la transacción en la conexión fija `sqlite`, porque cambiar de taller reconecta `tenant`. `tests/Feature/Tenancy` pasa de 10 a 25 tests; cada uno se comprobó contra su protección quitada |

### 2.94 Suspensión y baja de un taller: se mantiene P9 (2026-11-26)

Decisión comercial que quedó pendiente con las respuestas de la contadora a V14 y G10 (2.83): conservar 5 años, garantizar
acceso, exportación e integridad antes de borrar, y sugerencia de suspender por etapas (aviso, gracia, solo lectura). Se
suma al plan de T5; no hay código antes. Detalle en la [especificación](especificacion-aseguradoras.md), §3.9 y §10.

| Tema | Decisión del usuario |
|---|---|
| Suspensión | Se mantiene el **bloqueo total y reversible** de P9: todas las rutas del taller, incluidos el login y el branding, responden `403 TENANT_SUSPENDED`. Sin etapas de aviso, gracia ni solo lectura, que salen de las alternativas futuras |
| Acceso | Un taller suspendido o dado de baja no ingresa |
| Motivo | La suspensión es la misma cualquiera sea el motivo |
| Baja | Se entrega la exportación completa y la plataforma **conserva la base 5 años** antes de borrarla; la fila de `tenants` queda `cancelled` (TD5) |
| Exportación | A pedido, mientras el taller está suspendido y durante los 5 años posteriores a la baja. La hace la plataforma con un procedimiento operativo (runbook de T5), no es una funcionalidad de la app. Así se cumple lo que pide V14: acceso, exportación e integridad antes de borrar |
| Pendiente | La parte legal de V14 (datos personales durante la suspensión), con un asesor legal |

### 2.95 T2, paso 3: preparar el taller (2026-11-26)

Tercer y último paso de T2 según el plan de la sección 2.80. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md),
6.32 y 6.34. La API no cambia: ninguna ruta, permiso ni `error_code` nuevo.

| Tema | Decisión |
|---|---|
| Punto de entrada | `App\Multitenancy\TenantRuntime::ensureReady()`, la fase "preparar" de §3.3: con un taller activo comprueba que su base responde y aplica `system_settings` (T1). Cambiar de taller sigue sin E/S |
| Dónde corre | Decisión del usuario: en los **cuatro** caminos desde ahora, no solo en HTTP: `IdentifyTenant` (después de `makeCurrent()`), `Queue::before`, el filtro `when()` del scheduler y el comando `notifications:send-reminders`. Eran cuatro, no tres como decía 2.80. Sin taller activo (consola y worker hasta T3) aplica la configuración sobre la conexión por defecto, como antes, y un error sigue su curso. En T3 el middleware del job y el recorrido de talleres del scheduler usan el mismo punto de entrada |
| `ApplyWorkshopSettings` | Se borra: lo reemplaza `ensureReady()` dentro de `IdentifyTenant`. La comprobación de la base sale de `IdentifyTenant` y pasa a `TenantRuntime`. `remindersDue()` ya no aplica la configuración: la espera aplicada |
| Configuración ilegible | Decisión del usuario: si la base conecta pero no se puede leer `system_settings` (por ejemplo, sin migrar), responde `503 TENANT_UNAVAILABLE` en vez de un 500, con el detalle en el log (`No se pudo aplicar la configuración del taller.`) y el taller sin activar. Mismo código y mensaje que una base que no responde |
| Entre talleres | `WorkshopSettingService` sigue siendo un singleton: los valores originales que recuerda son los del `.env`, así que valen para cualquier taller y un valor guardado en uno no llega a otro que no lo tiene |
| Tests | `tests/Feature/Tenancy` pasa de 25 a 30 (`TenantRuntimeTest`); cada uno se comprobó contra su protección quitada |

### 2.96 T3, paso 4: colas por taller (2026-11-26)

Primer paso de T3 según el plan de la sección 2.80 (pasos 4 y 5 de la revisión del spike). Diseño aprobado por el usuario
el 2026-11-26, en dos entregas: este paso (la infraestructura en la central y los jobs con su taller) y el paso 5 (el
scheduler por taller y el fallo cerrado de TD10). Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.17,
6.32 y 6.34. La API no cambia: ninguna ruta, permiso, `error_code` ni código HTTP nuevo.

| Tema | Decisión |
|---|---|
| Hallazgo: la cola en la base del taller | La cola, la cache, `failed_jobs` y `job_batches` no nombraban conexión: en HTTP iban a la conexión por defecto, `tenant`, y el worker leía `DB_CONNECTION`. Con un solo taller son la misma base; con dos, los avisos del segundo no se enviarían nunca. §3.1 ya las ubicaba en la central |
| Infraestructura en la central | Migración nueva en `database/migrations/central` con `jobs`, `job_batches`, `failed_jobs`, `cache` y `cache_locks`, y las cinco conexiones fijadas en `central` (`config/queue.php` y `config/cache.php`), sin variable de entorno. Las tablas iguales de las bases de taller no se borran (§3.8: primero se agrega, después se quita): quedan sin uso hasta `tenants:migrate` (T5), deuda técnica #20 |
| Jobs con su taller | Vuelve la acción de colas del paquete (se borra `DeferQueueTenancyAction`) y `queues_are_tenant_aware_by_default = true`: todo job lleva el id del taller activo al despacharlo (en el Context de Laravel) y el worker lo activa antes de correrlo |
| Despacho sin taller | `RequireTenantForQueuedJobs` (`Queue::createPayloadUsing`): despachar un job del taller sin taller activo lanza una excepción en ese momento. Sin esto, el paquete lo borraría al procesarlo sin dejarlo en `failed_jobs` (hallazgo de 2.80). Un job que implementa `NotTenantAware` se despacha igual |
| Middleware del job | `PrepareTenant` reemplaza a `Queue::before`, que corría en `JobProcessing` y no podía liberar el job: con el taller en mantenimiento, o si `ensureReady()` falla, libera el job con espera (30 s, 2, 5 y 15 min, §3.11). Liberarlo no cuenta como excepción |
| Taller suspendido | Decisión del usuario: se descarta ya en T3, como dice §3.5, y no en T5. El middleware borra el job; si es un aviso (`DiscardsForSuspendedTenant`), antes lo deja `failed` con el motivo `Taller suspendido.`, sin sumar intento, y se puede reenviar después de reactivar el taller. Si el taller además está en mantenimiento, primero espera |
| `SendClientNotification` | Trait `RunsInTenant`: el middleware, `retryUntil` de 6 horas desde el despacho (TD7) y `maxExceptions = 1` en vez de `$tries = 1`. Una excepción dentro de `handle` sigue sin reintentarse, porque podría duplicar el email |
| Vence `retryUntil` con la base caída | Decisión del usuario: se acepta. El job queda en `failed_jobs` de la central y el aviso, `pending` en el taller (no se puede escribir en una base caída): no se puede reenviar (`CLIENT_NOTIFICATION_PENDING`) hasta que la plataforma corra `queue:retry`. Va en el runbook ([despliegue](produccion.md)); la regla de reenvío no cambia |
| Permisos en memoria | Hallazgo: `initializeCache()` de Spatie no vacía los permisos ya cargados. En un worker, el taller B usaba la colección del A. `SwitchTenantPermissionsCacheTask` llama también a `clearPermissionsCollection()`, que no consulta la base ni la cache |
| Configuración al olvidar el taller | Hallazgo: `WorkshopSettingService` no la restauraba, y un worker se quedaba con el remitente y los datos de empresa del último taller. Tarea nueva `RestoreWorkshopSettingsTask` (`restore()`, sin consultas) |
| Comando de recordatorios | Ajuste de alcance necesario: con el despacho sin taller rechazado, el comando dejaría de funcionar en la consola hasta el paso 5. Se adelanta del paso 5: `notifications:send-reminders` recorre los talleres activos y sin mantenimiento (o los de `--tenant`), activa y prepara cada uno, y un taller que falla queda en el log y no frena a los demás (código 1). Al terminar deja el taller que estaba activo. El filtro de hora del scheduler sigue sin taller hasta el paso 5 |
| Paquete | Decisión del usuario: sigue 4.2.3. La 4.3.1 (2026-11-04) solo evita deserializar jobs para decidir si son del taller. La 4.3.2 (2026-11-26) mantiene el prefijo de cache en los stores ya resueltos (como el `RateLimiter`), que nuestra tarea de prefijo tampoco actualiza: se revisa desde el 2026-12-10, antes del límite de intentos del login (2.80) |
| Desarrollo | Antes de usar esta versión: vaciar la cola vieja de `synctaller` con el código anterior y migrar la central. El historial de `failed_jobs` queda en `synctaller` ([setup](desarrollo.md#instalación-en-una-computadora-nueva)) |
| Tests | `tests/Feature/Tenancy` pasa de 30 a 40: `TenantQueueTest` (7, con la cola `database` de la central y un worker en el mismo proceso), `ReminderCommandTest` (3) y uno nuevo en `SwitchTenantTest` (los permisos en memoria, en lugar del job sin taller, que ya no aplica). Cada uno se comprobó contra su protección quitada. Los tests que simulaban `Queue::before` con un `JobProcessing` falso pasan por el middleware real |

### 2.97 T3, paso 5: scheduler por taller y fallo cerrado (2026-11-26)

Segundo y último paso de T3, con el diseño aprobado el 2026-11-26 (2.96). Con este paso T3 queda completo. Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.17, 6.32 y 6.34. La API no cambia: ninguna ruta, permiso,
`error_code` ni código HTTP nuevo. Sin migraciones ni cambios en el frontend.

| Tema | Decisión |
|---|---|
| Un job por taller | `SendTenantReminders` (`RunsInTenant`) corre `NotificationReminderService::run()` en su taller y deja los conteos en el log. `notifications:send-reminders` ya no registra los recordatorios en su proceso: despacha un job por taller activo y sin mantenimiento, o por los de `--tenant` (§3.5) |
| Hora de cada taller (TD6) | El scheduler corre `notifications:send-reminders --due` cada minuto, sin filtro `when()`. Con `--due`, el comando activa y prepara cada taller, lee su `reminders_at` y despacha si ya llegó la hora |
| Hora perdida | Decisión del usuario: **se recupera el día**. No hace falta el minuto exacto (`remindersTimeReached()`, antes `remindersDue()`): basta con que ya haya pasado la hora y que hoy no se haya despachado. Un taller que a su hora estaba en mantenimiento, suspendido o con la base caída, o un servidor apagado, recibe los recordatorios en cuanto se puede ese día. Si se adelanta la hora a una que ya pasó, salen en ese momento. Las claves de deduplicación evitan avisos repetidos |
| Día despachado | Se guarda en la cache de la central (`notifications:reminders-dispatched:{id}`, 48 horas), después de despachar. Un taller que no se pudo preparar no se marca y se vuelve a intentar al minuto siguiente: deja un error en el log en cada minuto mientras siga caído. Si se borra la cache, puede volver a despachar el mismo día, y la deduplicación evita los avisos repetidos. Una vez despachado, los reintentos y la suspensión son del job (2.96) |
| Comando manual | Decisión del usuario: sin `--due`, despacha a todos o a los de `--tenant` sin mirar la hora y sin marcar el día. Muestra a qué talleres despachó; los conteos van al log del job, que procesa `queue:work` |
| Fallo cerrado (TD10) | Decisión del usuario: **en el código**, sin cambiar el `.env` de desarrollo. `TenantRuntime::ensureReady()` sin taller activo lanza una excepción en vez de aplicar la configuración de `DB_CONNECTION`. Era el último camino que consultaba la conexión por defecto sin taller (el filtro del scheduler). En desarrollo, `migrate`, `db:seed` y `tinker` siguen con su base. La alternativa (conexión por defecto `tenant` también en la consola) se descartó porque exigía `--database` en esos comandos hasta `tenants:migrate` (T5) |
| Sesiones | Revisado: `SESSION_DRIVER=database` usa la conexión por defecto, pero `routes/web.php` no tiene rutas y la API no abre sesión (Bearer). Sin cambios |
| Tests | `tests/Feature/Tenancy` pasa de 40 a 45: `ReminderCommandTest` pasa de 3 a 8 (job por taller en su taller, hora de cada taller una vez por día, recuperación después del mantenimiento, taller caído sin marcar, `--tenant`, taller activo al terminar, entrada del scheduler y fallo cerrado con una conexión por defecto sin base). Usa la cola y la cache `database` de la central: la `array` de los tests se vacía al cambiar de taller. En `TenantRuntimeTest`, el test sin taller pasa a comprobar el fallo cerrado. Cada protección nueva se comprobó quitándola. En `WorkshopSettingsTest` y `NotificationReminderTest` cambian el test del filtro del scheduler y el de la salida del comando |

### 2.98 T4: storage por taller (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26, según §3.7 de la [especificación](especificacion-aseguradoras.md) y la
fila T4 de §9, e implementado el mismo día. Reglas vigentes en [reglas de negocio](reglas-de-negocio.md), 6.24 y 6.34.
Sin migraciones ni cambios en el frontend; ninguna ruta, permiso, `error_code` ni código HTTP nuevo. Hoy todos los talleres comparten las raíces de los discos: `public`
(`storage/app/public`: branding, fotos de recepción y de diagnóstico, firmas de entrega) y `claim_documents`
(`storage/app/claim-documents`). Las rutas guardadas en la base son relativas al disco, así que T4 cambia solo la raíz.

| Tema | Decisión |
|---|---|
| Raíces | Público: `storage/app/public/tenants/{id}/…`. Privado: `storage/app/tenants/{id}/private/…`. Las rutas guardadas (`branding/…`, `receptions/…`, `diagnostic-items/{id}/…`, `deliveries/…`, `claims/{id}/…`) no cambian |
| Mecanismo | Los discos `public` y privado toman la raíz del taller activo al resolverse: driver `tenant_local` (`App\Multitenancy\TenantStorage`, registrado en `AppServiceProvider`), un disco `local` cuyo `{tenant}` en `root` y `tenant_url` se reemplaza por el id del taller. Una tarea nueva, `SwitchTenantStorageTask` (después de la de cache), olvida las instancias de esos discos al activar y al olvidar un taller, como las tareas de cache y permisos (2.96). Vale igual en el request, el job y el scheduler. Las carpetas se crean al primer uso (`lazy_root_creation`) |
| Fallo cerrado | Sin taller activo, usar uno de esos discos lanza una excepción, como `ensureReady()` (TD10, 2.97). No hay raíz por defecto donde un archivo quede mezclado |
| Disco privado | `claim_documents` pasa a llamarse `tenant_private` (nombre propuesto en §3.7), sin `serve` y sin URL firmada ni `temporaryUrl`. `ClaimDocumentService::pathFor` no cambia. P8 usará este disco |
| Disco `local` | Sin cambios (deuda #14, decisión E) |
| URL pública | Decisión del usuario: se arma con el `domain` del taller, con el esquema y el puerto de `APP_URL` (por ejemplo `http://127.0.0.1:8000/storage/tenants/1/…`), para que un taller nunca reciba enlaces con el host de otro. `ReceptionPhotoResource` deja `asset('storage/'.…)` y usa `Storage::disk('public')->url()`, como el resto |
| Contrato | Sin cambios de forma: `url`, `logo_url`, `logo_black_url`, `favicon_url` y `signature_url` siguen iguales; cambia su valor. Sin cambios en el frontend. Los PDF incrustan las imágenes en base64 |
| Archivos existentes | Decisión del usuario: el proyecto está en desarrollo y los archivos y datos actuales no se conservan. T4 no incluye un comando para moverlos ni compatibilidad con las raíces viejas. Si T6 necesita moverlos, se decide ahí. A pedido del usuario se borraron las carpetas viejas de desarrollo, ninguna en git: `storage/app/claim-documents` (vacía) y `storage/app/public/diagnostic-items` (38 archivos) |
| Validación | Decisión del usuario: T4 queda validada con los tests y la prueba con `php artisan serve`, **sin revisión en navegador** (las pantallas no cambian; cambian los valores de las URL) |
| Acceso entre talleres | El criterio de §9 (archivos de A no accesibles por rutas de B) lo cumple la API: cada taller resuelve sus discos con su raíz. Los archivos públicos los sirve el servidor web por el enlace `public/storage`, sin pasar por la API: cerrarlos por host es una regla de Nginx, que queda como requisito del [despliegue](produccion.md). Hasta P8 son públicos por diseño (deuda #15) |
| Alcance | Decisión del usuario: CORS con varios orígenes, `VITE_API_URL` por taller y proxies de confianza, que 2.93 dejaba para "T4", salen de T4. Dependen del hosting (V9) y quedan como deuda #22 |
| Tests | Los que usan `Storage::fake` no cambian, salvo el nombre del disco privado (`ClaimDocumentTest`, `ClaimTestCase`, `DatabaseSeederTest`). `tests/Feature/Tenancy` pasa de 45 a 49 tests (51 corridas en PHPUnit, por el data provider) con `TenantStorageTest` (discos reales sobre una carpeta temporal): lo guardado con A no se ve desde B en los dos discos, fallo cerrado sin taller en los dos (también con el disco ya resuelto), URL con el host del taller y URL de las fotos de recepción. Cada test se comprobó quitándole su protección: la tarea, el fallo cerrado, el host del taller y el `url()` del disco en `ReceptionPhotoResource` |

### 2.99 Skills de proceso y protecciones de Claude Code (2026-11-26)

A pedido del usuario, después de analizar las skills del proyecto. No cambia código de la aplicación, rutas, permisos ni contratos. Todo
vive en `.claude/`.

| Tema | Decisión |
|---|---|
| Flujo de una entrega | Implementar → tests puntuales → `revisar-navegador` → `validar-docs` → `cerrar-entrega` → commit y PR → CI → merge → `registrar-ci` |
| `registrar-ci` (nueva) | Registra en el roadmap la corrida de la CI sobre `main` después del merge, con las cifras sacadas del log por `gh` (script `ci-resumen.mjs`), y destraba las próximas tareas. Se mantiene un PR aparte por corrida, como hasta ahora: la fila habla de `main`, no de la rama. Se ejecuta solo a pedido del usuario |
| `revisar-navegador` (nueva) | Reemplaza el procedimiento que se rearmaba en cada sesión. Usa un entorno aislado en el scratchpad: base SQLite del taller y central, taller `127.0.0.1` registrado, siembra por `tenants:artisan` (deuda #23) y `LARAVEL_STORAGE_PATH` propio, así que los archivos subidos y los logs no tocan `backend/storage`. La API se sirve con `serve --no-reload`, para que reciba las variables del proceso. Chrome headless por DevTools Protocol, sin dependencias, con un usuario por rol. Detecta páginas 403 y 404, respuestas de la API con status 400 o más, excepciones y errores de consola. `frontend/CLAUDE.md` pide una base MySQL temporal: la skill usa SQLite y avisa cuando el cambio depende del motor. Queda para decisión del usuario si se ajusta esa regla |
| `cerrar-entrega` | Hace `git fetch` antes del diff, deduce la entrega de la rama y acepta los resultados de los tests como argumento. Define un formato breve para la fila local de **Última verificación** (el detalle va al historial) y termina proponiendo el mensaje de commit |
| `.claude/settings.json` (nuevo) | Reglas `deny` para `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `config:cache` y `npm install`, en Bash y PowerShell. Un hook `PreToolUse` (`.claude/hooks/proteger-main.mjs`) bloquea `git commit` y `git push` en `main`, y un push hacia `main` desde otra rama. Las reglas de `CLAUDE.md` pasan a ser obligatorias para Claude Code. Para el usuario no cambia nada |

### 2.100 Deuda #23: la siembra activa su taller (2026-11-26)

Decisión del usuario: la siembra activa el taller por su cuenta, en lugar de corregir solo la guía. Regla vigente en
[reglas de negocio](reglas-de-negocio.md), 6.34 (siembra de ejemplo). Sin migraciones ni cambios en el frontend;
ninguna ruta, permiso, `error_code` ni código HTTP nuevo.

| Tema | Decisión |
|---|---|
| Problema | Desde T4 (2.98) los seeders escriben en los discos del taller, que sin taller activo fallan (fallo cerrado). La guía sembraba con `migrate --seed` antes de migrar la central y registrar el taller, así que una instalación nueva quedaba sin datos de ejemplo. Los tests no lo veían porque corren dentro de un taller |
| Mecanismo | `Database\Seeders\SeedingTenant::run()` envuelve la siembra de `DatabaseSeeder`. Con un taller activo (tests, `tenants:artisan`) usa ese y no lo olvida. Sin taller activo, busca en la central el taller cuya `database` es la de la conexión por defecto (en SQLite, la ruta resuelta: relativa o absoluta da igual) y lo activa con `makeCurrent()`, como `tenants:artisan`, sin `ensureReady()`. Al terminar lo olvida, también si la siembra falla |
| Sin taller | Sin taller registrado para esa base, o sin la central migrada, no siembra nada. El mensaje indica el comando que falta (`tenants:register` o el `migrate` de la central). En producción `DB_DATABASE` va vacío, así que la siembra de ejemplo no encuentra taller y no corre |
| Guía | `README.md` y `development/setup.md`: primero la central y el registro del taller, después `migrate --seed`. Ese orden evita además otro fallo: desde T3, paso 4 (2.96), las migraciones limpian la cache de permisos, que vive en la central, y sin la central migrada `migrate` falla antes de sembrar |
| Alcance | Solo `DatabaseSeeder`. `db:seed --class=RolesAndPermissionsSeeder` (actualizar un equipo) sigue sin taller, como antes: no usa los discos. La skill `revisar-navegador` siembra ahora con `migrate --seed` |
| Tests | `tests/Feature/Seeders/SeedingTenantTest` (5): sin taller activo siembra en el de la base y lo olvida después, lo encuentra con la ruta escrita de otra forma, lo olvida también si la siembra falla, sin taller para la base no siembra nada, y con taller activo siembra en ese y lo mantiene. Cada test se comprobó quitándole su protección |

### 2.101 T5: plan en pasos y paso 1, `tenants:migrate` (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26, según §3.8 y §3.9 de la [especificación](especificacion-aseguradoras.md)
y la fila T5 de §9. Es el paso 6 del plan de 2.80. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.34.
Agrega una migración central y no cambia el frontend. No agrega rutas, permisos, `error_code` ni códigos HTTP.

**Plan de T5** (decisiones del usuario):

| Paso | Contenido |
|---|---|
| 1 | `tenants:migrate` (esta sección) |
| 2 | Quitar las tablas de cola y cache sin uso de las bases de taller (deuda #20), en un despliegue posterior al paso 1 (regla de §3.8: primero agregar, después quitar) |
| 3 | Alta completa: `provisioning` → base → migraciones → roles → administrador inicial → `system_settings` → `active`. El administrador inicial se crea con nombre y email, y una contraseña aleatoria que se muestra una sola vez en la consola. No depende del correo |
| 4 | Suspender, reactivar y dar de baja (`cancelled` → `404 TENANT_NOT_FOUND`, TD11), más la pantalla de taller suspendido del frontend (§7.3, P9) |
| 5 | Restauración con un comando (cambio verificado de `tenants.database`) y fecha de baja guardada en la central. El backup (`mysqldump` y storage), el borrado de la base a los 5 años y la exportación asistida quedan como runbook, porque dependen del hosting (V9) |

**Paso 1:**

| Tema | Decisión |
|---|---|
| Alcance | Decisión del usuario: sin `--tenant`, migra los talleres `active` y `suspended`, con o sin mantenimiento. Un suspendido conserva el esquema al día para que funcione al reactivarlo y para la exportación asistida. Los estados de los pasos 3 y 4 (`provisioning` y `cancelled`) no se migran |
| Bloqueo | Decisión del usuario: el taller se bloquea solo si la migración falla (§3.8). Mientras migra sigue atendiendo, porque las migraciones son compatibles hacia atrás: se migra y después se publica el código |
| Mecanismo | `App\Console\Commands\MigrateTenants`. Por taller: toma un lock y activa el taller con `makeCurrent()`, sin `ensureReady()`, porque con el esquema viejo leer la configuración podría fallar. Después aplica las migraciones pendientes de `database/migrations` en la conexión `tenant` y olvida el taller |
| `Migrator` y no `migrate` | El comando `migrate --force` crea la base si no existe (en SQLite el archivo y en MySQL un `CREATE DATABASE`). Un taller que apuntara a una base caída o mal escrita recibiría una vacía con todas las migraciones. El comando usa el `Migrator` y lee primero las migraciones ya aplicadas, lo que conecta con la base: una base que falta falla ahí y no se crea |
| Lock | `tenants:migrate:{id}` en la cache de la central, por una hora. Se toma sin taller activo, porque con uno la clave llevaría su prefijo (`tenant:{id}:`) y otra corrida no la vería. El comando olvida el taller activo al empezar y después de cada taller, y al terminar deja el que estaba. Un taller con el lock tomado se informa como en curso, no se toca y el comando termina con código 1 |
| Registro | Tabla central nueva `tenant_migration_runs` (migración `2026_11_26_000002`, modelo `TenantMigrationRun`, enum `TenantMigrationRunStatus`): una fila por taller y corrida con el estado (`running`, `succeeded`, `failed`), las migraciones aplicadas (también las que llegaron a aplicarse antes de una falla), el error, si la corrida puso el mantenimiento y las fechas. El detalle de la falla queda ahí y en el log (`Falló la migración del taller.`, con su `tenant_id`), nunca en una respuesta de la API |
| Falla | El taller pasa a `maintenance = true` (`503 TENANT_MAINTENANCE`), los demás siguen y el comando termina con código 1 |
| `--failed` | Repite los talleres cuya última corrida terminó `failed`. Una corrida que quedó `running` porque el proceso se cortó no cuenta: la corrida normal siguiente la cubre. Cuando una corrida sale bien después de una fallida que puso el mantenimiento, lo quita. Un mantenimiento puesto a mano (el taller ya lo tenía al fallar) no se quita nunca |
| Tests | `tests/Feature/Tenancy/TenantMigrateCommandTest` (8), con bases SQLite vacías que el test crea y borra. Comprueba que migra activos y suspendidos y registra cada corrida, que el taller que falla queda en mantenimiento sin crear su base y los demás se migran, que una falla a mitad registra lo aplicado, que `--failed` repite solo los fallidos y les quita el mantenimiento, que no quita un mantenimiento manual, que el lock se respeta con un taller activo al empezar y después de migrar otro, que un id desconocido se informa y que se conserva el taller activo. Cada protección se comprobó quitándola: el mantenimiento al fallar, quitarlo solo si lo puso el comando, quitarlo al salir bien, el lock, olvidar el taller antes del lock y después de cada taller, el filtro de `--failed`, los suspendidos y el `migrate --force` sin la lectura previa. Una comprobación previa con `getPdo()` resultó redundante y se quitó |
| MySQL | Migración central aplicada en `synctaller_central`. Con el taller #1, `tenants:migrate` responde "sin migraciones pendientes" (código 0), `--failed` "No hay talleres con la última corrida fallida." y `--tenant=99` código 1 |

### 2.102 T5, paso 2: sin tablas de cola y cache en las bases de taller (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26. Resuelve la deuda #20. Es el paso 2 del plan de 2.101 y cumple la regla de
§3.8 de la [especificación](especificacion-aseguradoras.md): las tablas se agregaron en la central en T3, paso 4
(2.96), y se quitan del taller ahora, con `tenants:migrate` (paso 1) ya en `main`. Agrega una migración de taller y no
cambia el frontend, rutas, permisos, `error_code` ni códigos HTTP. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.34.

| Tema | Decisión |
|---|---|
| Migración | Migración de taller nueva `0001_01_01_000074_drop_queue_and_cache_tables`: `up()` borra `jobs`, `job_batches`, `failed_jobs`, `cache` y `cache_locks` si existen, y `down()` las vuelve a crear con el esquema de las originales |
| Migraciones originales | Decisión del usuario: `0001_01_01_000001` y `0001_01_01_000002` no se editan, porque ya están aplicadas. Un taller nuevo (paso 3) crea las cinco tablas y las borra en la misma corrida |
| Protección | Decisión del usuario: la migración lanza una excepción si la conexión es la central, por su nombre o porque apunta a la misma base (en SQLite el mismo archivo; en los demás motores, el mismo servidor, puerto y base). Evita que un `migrate` con `DB_DATABASE` mal puesto borre la cola y la cache reales. Solo lee la configuración: no llama a código de la aplicación |
| Datos | Las cinco tablas de `synctaller` estaban vacías al aplicarla (también `failed_jobs`, al contrario de lo que decía la deuda #20), así que no se perdió nada |
| Tests | `tests/Feature/Tenancy/TenantQueueTablesTest` (3): la base del taller no tiene las cinco tablas y la central sí; en una base SQLite vacía, revertir la migración las vuelve a crear y aplicarla otra vez las quita; y no corre sobre una conexión con la base central. Cada protección se comprobó quitándola: el borrado, el `down()`, la comprobación de la central y la comparación por base (no solo por nombre) |
| `SwitchTenantTest` | Guardaba la cache de sus tests en la conexión `sqlite`, la base de taller de los tests, y sin la tabla `cache` fallaba. Ahora usa la cache `database` de la central, como en producción. Sigue fallando si se quita la tarea de permisos (`SwitchTenantPermissionsCacheTask`) |
| MySQL | `tenants:migrate` con el taller #1: "1 migración aplicada" (código 0), con la corrida `succeeded` en `tenant_migration_runs`; las cinco tablas quedaron solo en `synctaller_central` y la segunda corrida no tiene pendientes. Llamada directa a `up()` sobre una copia de la conexión central: rechazada, sin borrar nada. La cache de la central sigue respondiendo |

### 2.103 T5, paso 3: alta completa de un taller (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26, según §3.9 de la [especificación](especificacion-aseguradoras.md) y el
paso 3 del plan de 2.101. Agrega dos comandos, el estado `provisioning` y una migración central; no cambia el frontend,
rutas, permisos, `error_code` ni códigos HTTP. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.34.

| Tema | Decisión |
|---|---|
| Comando | `App\Console\Commands\CreateTenant`: `tenants:create {name} {domain} {database}` con los datos del administrador y de la empresa como opciones, para correrlo sin preguntas. `tenants:register` no cambia: sigue siendo el camino de una instalación que ya tiene su base (§3.10, T6) |
| Secuencia | Fila en `provisioning` → crear la base → migraciones → `RolesAndPermissionsSeeder` → administrador inicial → `system_settings` → comprobar el taller con `TenantRuntime::ensureReady()` (lo mismo que hará cada request) → `active` |
| Administrador | Decisión del usuario: el alta pide los cuatro datos que exige `users` (`--admin-email`, `--admin-username`, `--admin-first-name`, `--admin-last-name`), todos obligatorios y con las reglas del alta de usuarios, sin inventar ninguno. La contraseña es aleatoria (`Str::password(20)`) y se muestra una sola vez en la consola; no se guarda ni va al log. No depende del correo. Si el administrador ya existe (un alta retomada), conserva su contraseña |
| `system_settings` | Decisión del usuario: con la tabla vacía, los PDF y los correos tomarían los datos de la empresa del `.env`, que en producción son de la plataforma. El alta pide nombre comercial, razón social y RUC (`--company-name`, `--company-legal-name`, `--company-tax-id`, obligatorios) y guarda vacíos los demás datos de la empresa (actividad, dirección, ciudad, teléfono y email). El IVA, el remitente y los recordatorios siguen saliendo del `.env` hasta que el administrador los cambie en Configuración |
| Base | Decisión del usuario: la crea el comando (`App\Multitenancy\TenantDatabase`). En MySQL, `CREATE DATABASE IF NOT EXISTS` con el charset y la collation de la conexión `tenant`, por la conexión central, cuyo usuario necesita el permiso `CREATE`; en SQLite, el archivo. El nombre solo admite `[a-z0-9_]` (hasta 64) en MySQL, porque va dentro de la sentencia, y en SQLite una ruta `.sqlite` en una carpeta que existe |
| Base en uso | El alta no se hace sobre una base que ya tiene tablas, salvo que sea la del mismo taller en alta que se retoma: así no cae sobre la de otro taller ni sobre una con datos. Una base existente y vacía se acepta |
| Migraciones | `App\Multitenancy\TenantMigrator`, extraído de `tenants:migrate` sin cambiar su comportamiento: usa el `Migrator`, que no crea la base. Crearla es el paso explícito anterior. El alta no registra en `tenant_migration_runs`: su error queda en el taller |
| Falla | Decisión del usuario: el taller queda en `provisioning` con el error en la columna central nueva `tenants.provisioning_error` (migración `2026_11_26_000003`) y en el log (`Falló el alta del taller.`, con su `tenant_id`). Se retoma corriendo `tenants:create` otra vez con el mismo dominio y la misma base: cada paso se puede repetir. Al terminar, el error se borra |
| Descarte | Decisión del usuario: `tenants:discard {id} [--force]` (`DiscardTenant`) borra la base y la fila, solo de un taller en `provisioning`, que nunca atendió ni tuvo jobs: es la única excepción a que la fila no se borra (§3.1). Pide confirmación salvo con `--force`, nunca borra la base central ni la de la conexión por defecto (en SQLite compara las rutas resueltas) y relee el estado con el lock tomado |
| En alta | `IdentifyTenant` responde `404 TENANT_NOT_FOUND` a un taller en `provisioning`, como si no existiera. `tenants:migrate` (activos y suspendidos) y el scheduler (activos) ya lo excluían |
| Lock | `tenants:provision:{dominio}` en la cache de la central, por una hora, tomado sin taller activo como en 2.101. Usa el dominio porque antes del alta el taller no tiene id; `tenants:discard` toma el mismo. Los dos comandos dejan al terminar el taller que estaba activo |
| Retomar | Solo se retoma un taller en `provisioning` con el mismo dominio y la misma base. Un taller activo o suspendido con esos datos no se retoma: responde que el dominio y la base ya están en uso. Si hay uno en alta con otro dominio o con otra base, el comando lo indica con su id |
| Mensajes | La aplicación no tiene traducciones (`APP_LOCALE=en`, sin `lang/`): los mensajes de validación en español van en el comando, como en los Form Requests |
| Tests | `tests/Feature/Tenancy/CreateTenantCommandTest` (10), `DiscardTenantCommandTest` (6) y uno nuevo en `IdentifyTenantTest`, con bases SQLite que el test borra. El alta completa se comprueba entrando con el administrador por el host del taller nuevo. Cada protección se comprobó quitándola: el 404 en alta, la base con tablas, el lock de los dos comandos, conservar la contraseña al retomar, los datos de la empresa vacíos, dejar el taller que estaba activo, retomar solo un taller en alta, el estado y la confirmación del descarte, la base central protegida y la comparación de rutas resueltas |
| MySQL | Migración central aplicada en `synctaller_central`. Con `EMAIL_DNS_CHECK=false` (los dominios `.com.py` de prueba no tienen DNS): rechazos de `synctaller` (base con tablas) y de un nombre con comillas invertidas, los dos con código 1; alta de `prueba-alta.localhost` → `synctaller_prueba_alta` (utf8mb4, `utf8mb4_unicode_ci`) con código 0; repetirla responde que el dominio y la base ya están en uso. Con `php artisan serve`, login del administrador por ese host y `GET system-settings/workshop` con los tres datos de la empresa y los demás vacíos. `tenants:discard` rechazó el taller activo; vuelto a `provisioning` a mano para limpiar, lo descartó y borró la base |
| Entorno local | Al empezar, `vendor` no tenía `spatie/laravel-multitenancy` (se instaló desde el lock con `composer install`, sin cambiar versiones), `synctaller_central` no tenía tablas y `synctaller` estaba en la migración `000071`, con `jobs` y `cache`: un estado anterior a T2, distinto del que registran 2.93 a 2.102. No se corrigió: el taller #1 de desarrollo queda sin registrar hasta que el usuario lo decida |

### 2.104 T5, paso 4: suspensión, reactivación y baja de un taller (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26, según §3.9 y §7.3 de la [especificación](especificacion-aseguradoras.md),
P9, TD11 y el paso 4 del plan de 2.101, con las decisiones de 2.94. Agrega tres comandos, el estado `cancelled`, una
migración central y la pantalla de taller suspendido del frontend. No agrega rutas, permisos, `error_code` ni códigos
HTTP: `403 TENANT_SUSPENDED` y `404 TENANT_NOT_FOUND` ya existían. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.17 y 6.34.

| Tema | Decisión |
|---|---|
| Comandos | `tenants:suspend {id}` (`active` → `suspended`), `tenants:reactivate {id}` (`suspended` → `active`) y `tenants:cancel {id} [--force]` (`active` o `suspended` → `cancelled`). Buscan el taller por id, como `tenants:discard`. La transición está en `App\Multitenancy\TenantStatusTransition`: relee la fila con `lockForUpdate` dentro de una transacción de la central, así dos comandos a la vez no pasan los dos desde el mismo estado. Desde otro estado, o con un id desconocido, terminan con código 1 sin cambiar nada. El cambio queda en el log (`Cambió el estado del taller.` con `tenant_id` y `status`) |
| Qué no tocan | Ni el mantenimiento, ni los tokens, ni los datos, ni la base. No activan el taller. Al reactivar, las sesiones vuelven a funcionar (§3.9) y los avisos que quedaron `failed` por la suspensión se pueden reenviar |
| Baja desde | Decisión del usuario: desde `active` o `suspended`, con confirmación salvo `--force` |
| Baja final | Decisión del usuario: ningún comando revierte una baja; `tenants:reactivate` solo acepta suspendidos. Una corrección se haría a mano, con el runbook del paso 5 |
| Fecha de baja | Decisión del usuario: se adelanta al paso 4, que es el que da de baja (el plan de 2.101 la ponía en el paso 5). Columna central `tenants.cancelled_at` (migración `2026_11_26_000004`), que completa `tenants:cancel`; desde ahí corren los 5 años de conservación de la base (2.94). El paso 5 la usa para el runbook del borrado |
| `cancelled` | `TenantStatus::CANCELLED` ("Dado de baja"). La columna `status` es `string(20)`: no necesita migración. `IdentifyTenant` lo responde como `404 TENANT_NOT_FOUND` (TD11), aun con un token vigente. `tenants:migrate` (activos y suspendidos) y el scheduler (activos) ya lo excluían |
| Jobs | Hueco cubierto: `PrepareTenant` solo descartaba los jobs de un taller `suspended`, y con la base conservada el job de un taller dado de baja se habría ejecutado (un aviso se habría enviado). Ahora descarta los dos estados; `DiscardsForSuspendedTenant::discardForSuspendedTenant()` recibe el estado y el aviso queda `failed` con `Taller suspendido.` o `Taller dado de baja.` (`ClientNotificationService::CANCELLED_TENANT_ERROR`), sin sumar intento. La interfaz conserva su nombre |
| Frontend | Decisión del usuario: solo `TENANT_SUSPENDED` (§7.3, P9); mantenimiento, base caída y taller no encontrado siguen como un error común. El interceptor de `src/services/api.ts` marca el taller suspendido (`src/lib/tenantStatus.ts`) ante ese `error_code` en cualquier request, también el branding y el login; `TenantSuspendedGate` (`src/pages/TenantSuspendedPage.tsx`) reemplaza al router por la pantalla "Taller suspendido", con un texto genérico y "Reintentar", que recarga la app. No borra el token: si el taller se reactivó, la sesión sigue. Las mutaciones no muestran toast con ese `error_code`. La pantalla va fuera del router porque el taller no atiende ninguna ruta |
| Tests | Backend: `tests/Feature/Tenancy/TenantStatusCommandsTest` (9, nuevo), uno nuevo en `IdentifyTenantTest` (dado de baja con token → 404) y en `TenantQueueTest` (aviso de un taller dado de baja → `failed` con su motivo), y un taller dado de baja en los tests existentes de `tenants:migrate` y de recordatorios. Cada protección se comprobó quitándola: el 404 de la baja, el descarte de jobs y su motivo, la relectura con la fila bloqueada, la fecha de baja, la confirmación, los estados de origen de cada comando y la exclusión en `tenants:migrate` y en el scheduler. Frontend: `src/services/api.test.ts` (3) y `src/pages/TenantSuspendedPage.test.tsx` (3), cada uno comprobado quitando la marca del interceptor o el gate |
| MySQL | Migración central aplicada en `synctaller_central`. Con una fila temporal (ya borrada) y `php artisan serve`: suspender (código 0), repetir (código 1), `GET /api/branding` con ese host → `403 TENANT_SUSPENDED`, reactivar, dar de baja con `--force` (código 0, con la fecha), `GET /api/branding` → `404 TENANT_NOT_FOUND`, reactivar el dado de baja (código 1) y un id desconocido (código 1) |
| Navegador | `/revisar-navegador` con administrador y cajero, sobre el entorno aislado (SQLite): con sesión abierta en Facturas, se suspendió el taller y la app y el login mostraron la pantalla (`403` en `/branding` y `/me`, sin excepciones ni errores de consola); al reactivarlo, "Reintentar" volvió a la app con la misma sesión y Facturas cargó normal |
| Dominio | Un taller dado de baja conserva su dominio y su base, que son únicos: no se reutilizan para otro taller mientras exista la fila |

### 2.105 T5, paso 5: restauración de un taller y runbooks (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26, según §3.9 de la [especificación](especificacion-aseguradoras.md) y el
paso 5 del plan de 2.101, con las decisiones de 2.94. La fecha de baja ya estaba hecha (paso 4, 2.104). Agrega un
comando y una migración central, y los procedimientos operativos en [`deployment.md`](produccion.md). No
cambia el frontend, rutas, permisos, `error_code` ni códigos HTTP. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.34.
Con este paso, T5 queda completo.

| Tema | Decisión |
|---|---|
| Comando | `App\Console\Commands\RestoreTenant`: `tenants:restore {id} {database} [--force]`. Cambia `tenants.database` a una base restaurada con otro nombre, después de verificarla (§3.9: cambio atómico de puntero). No importa el backup, que depende del hosting (V9), ni toca la base anterior: se borra a mano según el runbook |
| Estados | Decisión del usuario: activo, suspendido y dado de baja (la base conservada sirve para la exportación asistida). No cambia el estado. Rechaza un taller en `provisioning` (se retoma o se descarta, 2.103) y uno con la base borrada |
| Taller activo | Decisión del usuario: se permite, con un aviso en la confirmación de que lo guardado en la base actual después del backup se pierde. Con `--force` no pregunta. El caso típico es una base caída, que ya no recibe escrituras |
| Migraciones | Decisión del usuario: si a la base restaurada le faltan migraciones (un backup viejo), se le aplican con `TenantMigrator` antes del cambio. `TenantMigrator::pending()` es nuevo. Si una falla, el puntero no cambia y el taller sigue con su base de antes |
| Base borrada | Decisión del usuario: columna central `tenants.database_deleted_at` (migración `2026_11_26_000005`), que completa a mano el runbook del borrado a los 5 años. La fila queda `cancelled`; así se distingue una base conservada de una borrada, y `tenants:restore` la rechaza |
| Verificación | Sin conectar con el taller: nombre válido, distinto del actual (en SQLite, por la ruta resuelta), ni la central ni la de la conexión por defecto, ni la de otro taller, y que exista y tenga tablas. Con la base nueva activa solo en memoria (la fila no cambia): que responda y qué migraciones le faltan. Después de confirmar: migrarla, `TenantRuntime::ensureReady()` (lo que hará cada request) y al menos un usuario `administrador` |
| Mismo taller | Si la base actual responde y tiene RUC (`company.tax_id`), la restaurada tiene que tener el mismo: así no se apunta al dump de otro taller. Si no responde (el caso típico), la confirmación muestra el nombre comercial y el RUC de la base restaurada y advierte que no se pudo comprobar |
| Confirmación | Antes de migrar, porque migrar ya modifica la base restaurada. Muestra la base actual y la nueva, el estado, la identidad, las migraciones pendientes y el aviso del taller activo |
| Cambio | Toma el lock de `tenants:migrate` (`tenants:migrate:{id}`), para no cruzarse con una migración. Relee la fila con `lockForUpdate` dentro de una transacción de la central y solo cambia si sigue con la misma base, en un estado restaurable y sin la base borrada. Después borra la cache de permisos del taller (la clave lleva su id y tenía los roles de la base anterior). La configuración del taller no se cachea. Queda en el log `Cambió la base del taller.` con `tenant_id`, `from` y `to`; una falla al conectar o preparar, `Falló la restauración del taller.` |
| Workers | No hace falta reiniciarlos: cada job relee el taller en la central y reconecta al activarlo |
| Reutilización | Las protecciones de base de `tenants:discard` (la central, la conexión por defecto y la comparación de rutas resueltas) pasan a `TenantDatabase::isProtected()` y `same()`, sin cambiar su comportamiento |
| Runbooks | En `deployment.md`: backup (`mysqldump` por taller, la central y el storage del taller), restauración, exportación asistida (un CSV por tabla, el dump y los archivos, sin `personal_access_tokens`, `password_reset_tokens`, `sessions`, `migrations` ni la columna `password` de `users`), borrado a los 5 años (base y storage, con `database_deleted_at`) y corrección manual de una baja (pendiente de 2.104) |
| Tests | `tests/Feature/Tenancy/RestoreTenantCommandTest` (14), con copias de una base de taller migrada que el test borra. Cada protección se comprobó quitándola: el RUC, la confirmación, la migración, el administrador, la cache de permisos, el lock, la misma base, la central y la conexión por defecto, la base de otro taller, la base vacía, el estado, la base borrada y el taller activo releído al terminar. La relectura con la fila bloqueada no tiene test: no se puede intercalar otro cambio dentro de un comando de consola |
| MySQL | Migración central aplicada en `synctaller_central`. Con un taller temporal (`tenants:create`, `synctaller_prueba_restore`): `mysqldump` importado en `synctaller_prueba_restore_r` sin el registro de la `000074`; rechazos de la misma base, `synctaller`, `synctaller_central`, una base que no existe y un nombre con comilla invertida (código 1); la restauración aplicó la `000074` y cambió el puntero (código 0), y con `php artisan serve`, `GET /api/branding` por el host del taller respondió 200. La fila y las dos bases se borraron al terminar |

### 2.106 Tarea P8: fotos y firmas a privado, diseño, paso 1 (firma), paso 2 (fotos) y paso 3 (comando) (2026-11-26)

Diseño aprobado por el usuario el 2026-11-26. Resuelve la deuda #15 según P8 (§3.7 de la
[especificación](especificacion-aseguradoras.md)): después de T4, primero la firma y después las fotos. Hasta
ahora, la firma de entrega, las fotos de recepción y las de diagnóstico se guardaban en el disco `public`, con URL
permanente y sin permiso ni auditoría. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.12.

**Diseño (los tres pasos):**

| Tema | Decisión |
|---|---|
| Disco | Firma, fotos de recepción y fotos de diagnóstico pasan a `tenant_private` (T4, 2.98) con las mismas rutas relativas (`deliveries/…`, `receptions/…`, `diagnostic-items/{id}/…`). Sin migración de base: `path` y `signature_path` no cambian. En `public` queda solo el branding |
| Rutas | Una ruta de la API por tipo: `GET vehicle-deliveries/{delivery}/signature` (paso 1), `GET receptions/{reception}/photos/{photo}/file` y `GET diagnostic-items/{item}/photos/{photo}/file` (paso 2). Responden la imagen en línea, con `nosniff` y `Cache-Control: private, no-store`. Sin archivo, `404` con un `error_code` propio |
| Permisos | Decisión del usuario: se reusan los de la pantalla (`vehicle-deliveries.show`, `receptions-photos.index`, `diagnostic-item-photos.index`). La matriz de roles no cambia |
| Auditoría | Decisión del usuario: solo la firma. Cada vista registra `downloaded` sobre la entrega (`vehicle_delivery`). Las fotos no, porque cada miniatura de una galería dejaría un registro. El PDF de entrega (que lleva la firma) tampoco: sigue como estaba |
| Contrato | Decisión del usuario: `signature_url` y `url` conservan el nombre, pero traen la URL absoluta de la ruta de la API (con el host del taller), que exige el token: ya no sirve para un `<img src>` directo. El `path` interno que exponía `DiagnosticItemPhotoResource` se quita (paso 2) |
| Frontend | La imagen se baja con el cliente de la API (con el token) y se muestra como URL `blob:`: `getBlob` (`services/api.ts`), `usePrivateImage` (`lib/`) y `PrivateImage` (`components/ui/`). La consulta no se repite al volver a la pantalla (`staleTime: Infinity`, cada vista de la firma se audita) y `queryClient` libera la URL `blob:` cuando la caché descarta la consulta, también al cerrar sesión. Así no hace falta `setState` en un efecto |
| Existentes | Decisión del usuario: un comando idempotente (`tenants:privatize-files --tenant=`) mueve los archivos de `public` a `tenant_private` y saltea los que ya están (paso 3). Lo usará T6. En desarrollo no hay archivos que mover (2.98) |
| Pasos | 1: firma (disco, ruta, auditoría, PDF, `signature_url` y pantalla de entrega). 2: fotos (controladores, recursos, borrado en cascada del diagnóstico, seeder y `PhotoGallery`). 3: el comando. Cada paso en su rama, con backend y frontend juntos |
| Fuera de alcance | Borrar una foto sigue eliminando el archivo (en los siniestros la baja es lógica). No cambian roles ni reglas de edición |

**Paso 1 (firma):**

| Tema | Decisión |
|---|---|
| Backend | `VehicleDeliveryService::SIGNATURE_DISK` (`tenant_private`) para guardar, borrar si el alta falla y leer en el PDF (`DocumentPdfService`). `VehicleDeliveryService::signature()` audita y devuelve el contenido; sin firma o sin archivo, `404 DELIVERY_SIGNATURE_NOT_FOUND` (`VehicleDeliveryException`). `FileResponse::privateImageResponse()` arma la respuesta en línea. `VehicleDelivery::signatureUrl()` devuelve `route('vehicle-deliveries.signature')` |
| Frontend | `DeliveryDetailPage` muestra la firma con `PrivateImage` ("Cargando imagen…" mientras baja y "No se pudo cargar la imagen." si falla) |
| Tests | `VehicleDeliveryTest` (3 nuevos y uno ajustado): la firma queda solo en el disco privado, la sirve la ruta con sus headers y deja un registro con el usuario (el PDF no), el mecánico recibe `403` y sin sesión `401`, y sin firma o sin archivo `404` sin registro. `DocumentPdfTest` simula el disco privado. Cada protección se comprobó quitándola: el permiso, el disco, la auditoría y `no-store`. Frontend: `PrivateImage.test.tsx` (4): baja con el cliente de la API, no repite la descarga al volver a montar, libera la URL al vaciar la caché y avisa del error sin reintentar |
| Revisión | En el navegador, en el entorno aislado (SQLite), con una firma de prueba en la entrega `ENT-000001`: administrador, recepcionista y cajero la ven; una entrega sin firma muestra "No se cargó la firma."; el mecánico recibe la pantalla 403. Por curl: `signature_url` apunta a la API, la ruta responde `image/png` en línea con `nosniff` y `no-store`, y sin token `401`. La auditoría quedó con un `downloaded` por vista y usuario. El entorno no aísla el storage de la API (deuda #25): con autorización del usuario, la firma se copió a `backend/storage` durante la revisión y se borró al terminar |

**Paso 2 (fotos), 2026-11-26:**

| Tema | Decisión |
|---|---|
| Backend | `PhotoFileService` (`DISK = tenant_private`) para subir, reemplazar y borrar las fotos de recepción y de diagnóstico, en el borrado en cascada del ítem (`DiagnosticItemController::destroy`) y en `DiagnosticItemPhotoSeeder`. `PhotoFileService::image()` devuelve el contenido o lanza el 404 del módulo: `RECEPTION_PHOTO_FILE_NOT_FOUND` (`ReceptionException`) y `DIAGNOSTIC_ITEM_PHOTO_FILE_NOT_FOUND` (`DiagnosticException`). Las rutas `receptions.photos.file` y `diagnostic-items.photos.file` usan el permiso `index` de cada controlador y `privateImageResponse()`, sin auditoría. `ReceptionPhoto::fileUrl()` y `DiagnosticItemPhoto::fileUrl()` arman `url`; `DiagnosticItemPhotoResource` ya no trae `path` |
| Frontend | `PhotoGallery` muestra cada miniatura con `usePrivateImage` ("Cargando imagen…" y "No se pudo cargar la imagen." dentro del recuadro, sin afectar a las demás); el enlace abre la misma URL `blob:` en otra pestaña. El tipo `Photo` no cambia |
| Tests | `ReceptionTest` y `DiagnosticTest` (2 nuevos cada uno, y los de fotos en el disco privado): la foto queda solo en `tenant_private`, `url` apunta a la ruta (también en el detalle del ítem), la ruta responde la imagen con sus headers y sin registro de auditoría, la foto de otra recepción o ítem da 404, el cajero recibe `403` y sin sesión `401`, y sin archivo el 404 propio. `DatabaseSeederTest` verifica las fotos sembradas en el disco privado. Cada protección se comprobó quitándola: el permiso, el disco (también en el seeder y en el borrado del ítem), `no-store` y el `path` del recurso. Se quitó de `TenantStorageTest` el test de la URL pública de las fotos, que ya no existe. Frontend: `PhotoGallery.test.tsx` (3) |
| Entorno de revisión | Con autorización del usuario, se corrigió la deuda #25 en esta entrega: `entorno.mjs` lanza la API con `php -d variables_order=EGPCS -S` y el router de Laravel (desde `backend/public`) en lugar de `artisan serve`, así `LARAVEL_STORAGE_PATH` llega a `$_ENV` y el storage, el log y los archivos quedan en la carpeta temporal |
| Revisión | En el navegador, en el entorno aislado (SQLite) con el storage ya aislado: administrador, recepcionista, jefe de taller y mecánico ven la foto de recepción subida y las sembradas del diagnóstico (el recepcionista, con subir, editar y eliminar en una recepción pendiente); el cajero recibe la pantalla 403 en las dos. Por curl: la ruta responde `image/jpeg` en línea con `nosniff` y `no-store` a esos roles, `403` al cajero, `401` sin token y `404` con la foto de otra recepción |
| Revisión al cerrar | Repetida el 2026-11-26 en otra sesión, en un entorno aislado nuevo (SQLite): una foto subida por la API como recepcionista a la recepción #33 y la galería del ítem "Amortiguador delantero" del diagnóstico #10 (2 fotos sembradas). Mismos resultados por rol en la pantalla y por curl; el archivo quedó en `tenant_private` de la carpeta temporal y `backend/storage` no cambió |
| Hallazgos | Dos problemas anteriores a P8, registrados sin corregir: el alta de fotos de recepción puede dejar una foto sin archivo (deuda #26) y un texto que no es UTF-8 se guarda y después rompe las respuestas (deuda #27) |

**Paso 3 (comando), 2026-11-27:**

| Tema | Decisión |
|---|---|
| Comando | `php artisan tenants:privatize-files --tenant={id}` (`PrivatizeTenantFiles`). Activa el taller, recorre las rutas de su base (`vehicle_deliveries.signature_path`, `reception_photos.path` y `diagnostic_item_photos.path`) y mueve cada archivo de `public` a `tenant_private` con la misma ruta: primero lo escribe en privado y después lo borra del público, así un corte deja dos copias y no ninguna. Lo que no está en la base (el branding) no se toca. Acepta un taller en cualquier estado. Al terminar deja el taller que estaba activo |
| Ya en privado | Decisión del usuario (2026-11-27): se saltea sin sobrescribirlo y, si sigue en público, esa copia se deja y se informa. La existencia se mira con `fileExists` (no `exists`, que también es verdadero para una carpeta) |
| Faltantes | Decisión del usuario (2026-11-27): un archivo que no está en ningún disco solo se informa; no cambia el código de salida |
| Errores | Un archivo que no se puede mover se informa (el detalle va al log, `No se pudo pasar el archivo al disco privado.`), conserva su copia pública y los demás siguen. El comando termina con código 1 si hubo alguno, si falta `--tenant` o si el taller no existe. La salida cierra con el resumen: movidos, ya en privado (con copia en público), faltantes y con error |
| Tests | `PrivatizeTenantFilesCommandTest` (6, en `tests/Feature/Tenancy`, con los discos reales en una carpeta temporal): mueve los tres tipos y deja el branding, la segunda corrida no cambia nada, no sobrescribe lo ya privado y deja su copia pública, informa los faltantes con código 0, un archivo que no se puede mover conserva su copia y los demás siguen (código 1), y rechaza la falta de `--tenant` o un taller inexistente. Cada protección se comprobó quitándola: el borrado de la copia pública, el salteo de lo ya privado, los faltantes sin error, el `catch` por archivo, el reinicio de los contadores en cada corrida y `fileExists` |
| Prueba en MySQL | Con el taller #1 de desarrollo, sin archivos en ningún disco (2.98): 38 faltantes informados, nada movido y código 0; `--tenant=99` y sin `--tenant`, código 1. No escribió nada |

### 2.107 Deuda #26: la subida de fotos de recepción no deja fotos sin archivo (2026-11-27)

Decisión del usuario: corregir la deuda #26. Sin migraciones ni cambios en el frontend; ninguna ruta, permiso, `error_code`
ni código HTTP nuevo, y la respuesta de `POST receptions/{reception}/photos` no cambia.

| Tema | Decisión |
|---|---|
| Problema | `ReceptionPhotoController::store` hacía `DB::commit()` y armaba la respuesta dentro del mismo `try`. Si la respuesta fallaba después del commit, el `catch` borraba los archivos y llamaba a `DB::rollBack()`, ya sin efecto sobre la subida: las filas de `reception_photos` quedaban sin archivo (`404 RECEPTION_PHOTO_FILE_NOT_FOUND`). Ese `rollBack()` fuera de lugar además deshace una transacción exterior si la hay: en los tests deshacía la que envuelve a cada test |
| Corrección | Igual que `DiagnosticItemPhotoController::store`: el guardado de archivos y filas va en `DB::transaction` dentro del `try`, y el `catch` solo borra los archivos ya subidos. La respuesta se arma después, fuera del `try`. Si falla al responder, la subida queda completa (filas y archivos) y el cliente recibe `500`; al recargar, las fotos aparecen |
| Fotos ya afectadas | No se corrigen: los datos de desarrollo son descartables y no hay instalación en producción |
| Tests | En `ReceptionTest` (2): si la respuesta falla después de guardar (la URL de la foto, con el generador de URLs envuelto), las dos fotos conservan su archivo; si falla el guardado de la segunda foto, no queda ninguna fila ni ningún archivo de la subida. El primero falla con el código anterior y el segundo se comprobó quitando el borrado de archivos del `catch` |

### 2.108 Deuda #27: un texto que no es UTF-8 se rechaza con 422 (2026-11-30)

Decisión del usuario: corregir la deuda #27 rechazando el texto (no normalizándolo), en toda la API y con el
`error_code` existente. Sin migraciones ni cambios en el frontend; ninguna ruta, permiso ni `error_code` nuevo.

| Tema | Decisión |
|---|---|
| Problema | La regla `string` no comprueba la codificación. Una descripción de foto en Latin-1 se guardaba y después cada respuesta que la incluía fallaba al codificar el JSON (`500`) |
| Alcance | Toda la API, con un middleware (`App\Http\Middleware\RejectInvalidUtf8`) agregado al final del grupo `api`. La validación está repartida en 118 Form Requests (y una validación dentro de `ClientController`): una regla por campo obligaba a tocarlos todos y no cubría los campos futuros. Revisa todos los textos de `input()` (body de formulario o JSON y query), también los anidados y las claves. Los archivos no se revisan |
| Respuesta | `422 VALIDATION_ERROR` con el formato existente: `errors.<campo>` (en notación con puntos, como `photos.0.description`) = "El campo contiene caracteres no válidos.". Si la clave tampoco es UTF-8, se informa con sus bytes inválidos reemplazados por `?`, para que la respuesta siga siendo JSON válido |
| Orden | Va después de `SubstituteBindings` en el grupo `api`, y la prioridad de middlewares de Laravel pone la autenticación antes que esa: un request sin token sigue respondiendo `401`. A un usuario sin permiso, en cambio, el texto mal codificado le responde `422` antes del `403` del permiso (el permiso es middleware del controller); no expone datos. Las rutas públicas (login) también rechazan |
| Body JSON | Un body JSON con bytes inválidos no llega a decodificarse (Laravel lo toma vacío), así que no puede guardar texto mal codificado; queda como estaba |
| Datos ya guardados | No se corrigen: los datos de desarrollo son descartables y no hay instalación en producción |
| Tests | `tests/Feature/Http/InvalidUtf8Test` (7, con los helpers de `ReceptionTestCase`): alta y edición de fotos (no guarda nada y conserva el valor anterior), query, clave inválida, `401` sin token, ruta pública y body JSON (no se decodifica ni guarda). Sin el middleware fallan 5; los del `401` y el body JSON pasan igual, porque protegen el orden y un comportamiento que ya existía |

### 2.109 V9a: arquitectura de producción, deuda #22 y T6 como primera alta (2026-11-30)

Decisión del usuario: V9 se divide en dos. V9a (esta sección) fija la arquitectura sin elegir proveedor; V9b (proveedor y
plan del VPS, proveedor de DNS y destino de los respaldos) se decide antes de publicar T6. Solo documentación: sin cambios
de código, rutas, permisos ni `error_code`. El detalle operativo está en [`deployment.md`](produccion.md),
"Arquitectura".

| Tema | Decisión |
|---|---|
| Taller en uso | No hay ninguno, ni en producción ni en otro servidor. La base `synctaller` es de desarrollo y sus datos son descartables |
| T6 | Pasa de "migrar la instalación actual" a "**primera alta en producción**": desplegar según `deployment.md` y dar de alta el taller con `tenants:create`. §3.10 de la especificación (registrar el taller #1 con la base actual) y el paso de archivos con `tenants:privatize-files` quedan sin uso en T6; los comandos se conservan. La especificación no se reescribe |
| Servidor | Un VPS Linux con acceso root: Nginx, PHP-FPM 8.3, MySQL 8 (zona `-03:00`), Supervisor para `queue:work` y cron para `schedule:run`. Un hosting compartido no da el worker permanente, el permiso `CREATE`/`DROP` de `tenants:create` ni la configuración de Nginx |
| Dominios | Un subdominio por taller (`{taller}.<dominio>`), con DNS comodín y certificado comodín de Let's Encrypt (desafío DNS-01). No hay dominios propios por taller |
| Deuda #22 | Resuelta sin código: la SPA y la API van en el mismo host, Nginx sirve la build en `/` y pasa `/api` a Laravel. Una sola build, con `VITE_API_URL=/api` (Axios acepta la ruta relativa; `src/services/api.ts` es el único uso). Sin CORS en producción (mismo origen) ni proxies de confianza (Nginx y PHP-FPM en el mismo servidor); si se agrega un CDN o un balanceador, se configuran entonces. `FRONTEND_URL` y `SANCTUM_STATEFUL_DOMAINS` quedan para desarrollo: la autenticación es por token Bearer, sin cookies. `APP_URL` es `https://<dominio>`, porque `TenantStorage` toma de ahí el esquema y el puerto |
| Archivos públicos | Se quita el requisito de 2.98 de que Nginx sirva `/storage/tenants/{id}` solo en el host de su taller: obligaba a mantener una tabla de host a id. Desde P8 (2.106) en `public` solo queda el branding, que no es sensible, y se acepta que se pueda pedir desde otro subdominio |
| Validación del subdominio | `tenants:create` no exige el dominio del sistema ni reserva subdominios (`www`, `api`, `admin`). Queda como deuda #28, antes del primer taller comercial |
| Respaldos | Diario, de cada base de taller y de la central, con sus carpetas de storage; retención de 30 días, fuera del servidor. El destino, en V9b |

### 2.110 Deuda #28: el alta exige un subdominio del sistema (2026-11-30)

Decisión del usuario. `tenants:create` aceptaba cualquier host que cumpliera `^[a-z0-9.-]+$`. V9a (2.109) fijó un
subdominio por taller con DNS y certificado comodín, que cubren un solo nivel. Solo backend: sin migraciones, rutas,
permisos ni `error_code` (es un comando de consola).

| Tema | Decisión |
|---|---|
| Dominio del sistema | `multitenancy.base_domain`, desde `TENANT_BASE_DOMAIN`. En desarrollo y en los tests (`phpunit.xml`, `.env.example`) es `localhost`; en producción, el de V9b. Se compara en minúsculas y sin puntos en los bordes |
| Sin dominio del sistema | El alta se rechaza (fallo cerrado): un `.env` incompleto no vuelve a aceptar cualquier host |
| Forma | `{subdominio}.{base_domain}`, de un solo nivel. El subdominio es una etiqueta de DNS: letras minúsculas, números y guiones, sin guion en los bordes, hasta 63 caracteres. El dominio base solo no es un taller |
| Reservados | `multitenancy.reserved_subdomains`, una lista amplia: `www`, `api`, `admin`, `app`, `mail`, `smtp`, `imap`, `pop`, `ftp`, `ns1`, `ns2`, `cdn`, `static`, `assets`, `status`, `soporte`, `support`, `ayuda`, `help`, `blog`, `docs`, `panel`, `dashboard`, `billing`, `test`, `demo`, `dev` y `staging`. Se amplía en la configuración |
| Talleres registrados | No se revalidan. Un alta en `provisioning` se retoma con su dominio aunque no cumpla la regla |
| `tenants:register` | Queda igual: es el camino de una instalación existente (§3.10), con un host como `127.0.0.1`, y T6 no lo usa (2.109) |
| Mensajes | Uno por motivo: falta el dominio del sistema, no es un subdominio de un nivel, etiqueta no válida o subdominio reservado. Un host con esquema o puerto sigue con el mensaje de antes, sin repetirlo |
| Tests | 4 nuevos en `CreateTenantCommandTest`: forma y reservados (con el límite de 63 caracteres aceptado), dominio base y reservados tomados de la configuración, rechazo sin dominio del sistema y alta retomada con un dominio anterior. Cada protección comprobada quitándola |

### 2.111 V9b: infraestructura de producción contratada y repositorio alineado a sus versiones (2026-11-30)

Decisión del usuario: la infraestructura de V9b quedó contratada y probada. El inventario completo (servidor, acceso,
seguridad, DNS, respaldos, correo) y las fases que faltan están en
[`infraestructura/produccion.md`](produccion.md#infraestructura). Sin cambios de código de la aplicación, rutas,
permisos ni `error_code`.

| Tema | Decisión |
|---|---|
| Servidor | Hostinger KVM 2 (2 vCPU, 8 GB, 100 GB NVMe), Campinas, Ubuntu 24.04 LTS. Acceso solo por SSH con clave como `deploy`; UFW (22, 80 y 443), fail2ban y `unattended-upgrades`; zona `America/Asuncion` |
| Versiones | PHP 8.5 (PPA `ondrej/php`), MySQL 9.7 LTS (repositorio oficial), Node 26 LTS, Nginx estable de nginx.org, Composer 2 y Supervisor. Reemplazan a PHP-FPM 8.3 y MySQL 8 de V9a (2.109). Drivers: `mysql` y `database` para sesión, cola y cache (sin Redis) |
| Dominio y DNS | `synctaller.com` en Cloudflare (registrador y DNS), registros `A @` y `A *` en "DNS only". `TENANT_BASE_DOMAIN=synctaller.com` |
| Certificado | Let's Encrypt comodín por DNS-01, con `certbot` y el plugin `dns-cloudflare` (token "Edit zone DNS" limitado a la zona) |
| Respaldos | Cloudflare R2, bucket privado `synctaller-backups`, borrado a los 30 días por ciclo de vida, credenciales limitadas al bucket. Se accede por el disco `s3` de Laravel |
| Correo | Resend, dominio `mail.synctaller.com` (DKIM, SPF y DMARC en PASS), remitente `no-responder@mail.synctaller.com`, sin tracking |
| Secretos | Ningún token, clave ni contraseña en el repositorio ni en la documentación: solo en el `.env` del servidor y en los paneles. `backend/.env.example` lleva los nombres de las variables, vacías |
| CI | PHP 8.5 y Node 26 (desde `frontend/.nvmrc`). La suite sigue sobre SQLite; un job nuevo, `backend-mysql`, migra la central y da de alta un taller con `tenants:create` sobre `mysql:9.7`. Correr la suite completa sobre MySQL queda como deuda #29 |
| PHP en el repositorio | `"php": "^8.3"` se mantiene y `config.platform.php` se fija en 8.3.30, la versión del entorno de desarrollo: el lock se resuelve para la versión más baja en uso y sirve en 8.5 (`composer why-not php 8.5` sin resultados). Cuando desarrollo pase a PHP 8.5, se suben los dos a 8.5 en un cambio propio |
| Node en el repositorio | `engines.node` `>=26` y `frontend/.nvmrc` con `26`. Todas las dependencias del lock admiten Node 26 |
| Paquetes nuevos | `resend/resend-php` 1.18.0 (transporte `resend`) y `league/flysystem-aws-s3-v3` 3.35.3 (disco `s3`), en versión exacta y con dos semanas publicadas; los transitivos nuevos se fijaron en el lock con la misma antigüedad |
| `.env.example` | `MAIL_MAILER` sigue en `log`, porque la plantilla la copian el setup de desarrollo y la CI; el valor de producción (`resend`) queda indicado en un comentario. Remitente, nombre y variables de R2 con los valores de producción, y claves vacías |
| Avisos de seguridad | `composer audit` informa 5 avisos de Symfony 7.4.23 que ya estaban en `main`; la corrección (7.4.24) cumple dos semanas el 2026-12-08. Queda como deuda #30 |

### 2.112 Deuda #24: vaciar un dato de la empresa no vuelve al `.env` (2026-11-30)

Decisión del usuario. En Configuración, un campo vacío borraba lo guardado y volvía al `.env` (reglas 6.32). `tenants:create`
(2.103) guarda vacíos la actividad, la dirección, la ciudad, el teléfono y el correo del taller para no mostrar los de la
plataforma: vaciarlos después en Configuración traía de vuelta esos datos. Se decide por grupos, porque un vacío no sirve
igual en todos los campos (una tasa vacía sería `0` y un remitente vacío rompe el envío). Sin migraciones, rutas ni
permisos; mismo `PATCH system-settings/workshop`, mismo `422 VALIDATION_ERROR`.

| Campos | Al vaciarlos |
|---|---|
| Actividad, dirección, ciudad, teléfono y correo del taller (`WorkshopSettings::BLANKABLE`, los mismos que deja vacíos el alta) | Se guardan vacíos en `system_settings` |
| Nombre, razón social y RUC | `422 VALIDATION_ERROR` ("El dato es obligatorio: encabeza los comprobantes."). Se pueden no enviar, pero no vaciar |
| Tasa de IVA, remitente, hora y días de los recordatorios | Como antes: vuelven al valor de la instalación |

| Tema | Decisión |
|---|---|
| Lo ya guardado | No cambia: un dato que ya había vuelto al `.env` sigue así hasta que se lo edite |
| Frontend | Solo el texto de ayuda del formulario; sigue enviando `null` por un campo vaciado y muestra el `422` en el campo |
| Tests | En `WorkshopSettingsTest`, el que comprobaba la vuelta al `.env` se reemplaza por tres: los cinco datos se guardan vacíos (y siguen vacíos en otro request), los tres obligatorios se rechazan, y tasa, remitente y hora vuelven al valor de la instalación. Los dos primeros, comprobados quitando su protección |

### 2.113 Fase 6 del lado del repositorio: proceso de publicación y respaldo diario (2026-12-01)

Decisión del usuario: el código se publica con un script que el usuario `deploy` corre en el servidor (sin despliegue
desde la CI ni secretos en GitHub) y el respaldo es un comando de Artisan propio, sin dependencias nuevas. La contraseña
de MySQL para `mysqldump` va en un archivo temporal con permisos 600. La sección 2.112 es la de la deuda #24, en otra
rama. Sin migraciones, rutas, permisos ni `error_code`. Nada de esto se ejecutó todavía en el servidor: las fases 4.1 a 6
de la [infraestructura](produccion.md#infraestructura) siguen pendientes.

| Tema | Decisión |
|---|---|
| Archivos del servidor | Carpeta nueva `deploy/` en la raíz: el sitio de Nginx, el pool de PHP-FPM, el programa de Supervisor, la línea de cron y `deploy.sh`. Sin secretos: el `.env` de producción vive solo en el servidor (`shared/.env`) |
| Releases | `/var/www/synctaller/releases/<fecha>-<sha>`, con `shared/.env` y `shared/storage` enlazados y `current` apuntando a la publicada. Se conservan las últimas 5. El código sale de una copia bare (`repo.git`) con `git archive`: la release no lleva `.git` |
| Orden | Armar la release (`composer install --no-dev`, `npm ci` y build con `VITE_API_URL=/api`), migrar la central y después los talleres con el código nuevo, cachés (`config`, `route`, `view`) y `storage:link`, y recién entonces cambiar `current` (atómico), recargar PHP-FPM y `queue:restart`. Cumple el orden de [despliegue](produccion.md): la release anterior atiende mientras se migra |
| Fallas | Antes de publicar, la release nueva se borra y nada cambia. Si `tenants:migrate` falla en un taller, ese taller queda en mantenimiento (runbook) y el despliegue sigue, con código de salida 2. `deploy.sh rollback` vuelve a la release anterior sin tocar las bases (las migraciones son compatibles hacia atrás) |
| Nginx | Un sitio para `synctaller.com` y `*.synctaller.com`: HTTP a HTTPS, un servidor por defecto que corta los hosts ajenos (444), la SPA con vuelta a `index.html` (sin cache) y `/assets` con cache de un año, `/api` y `/up` a PHP-FPM con `$realpath_root` y `SCRIPT_NAME` fijo, `/storage` desde el enlace de `storage:link`. `client_max_body_size 64m` (hasta 10 fotos de 5 MB). Cabeceras: HSTS de un año sin `includeSubDomains`, `nosniff`, `Referrer-Policy` y `X-Frame-Options: DENY` |
| PHP-FPM | Pool `synctaller` con el usuario `deploy` y socket para `nginx`. `pm.max_children = 16` (8 GB): con el worker y el scheduler, el `max_connections` por defecto de MySQL (151) alcanza. Subidas de hasta 10 MB y 64 MB por request |
| Cola y scheduler | Supervisor con un `queue:work database --max-time=3600`; cron del sistema (`/etc/cron.d/synctaller`) con `schedule:run` cada minuto, como `deploy` |
| `tenants:backup` | Vuelca la central y la base de cada taller con base (activos, suspendidos y dados de baja sin `database_deleted_at`; un alta en `provisioning` no) con `mysqldump --single-transaction --routines --triggers --hex-blob --no-tablespaces`, comprimido, y sus dos carpetas de storage en `.tar.gz`. Sube a `{fecha}-{hora}/central.sql.gz` y `{fecha}-{hora}/tenant-{id}/…` del disco `backup.disk` (`s3`, R2). `--tenant` respalda solo esos talleres, sin la central |
| Credenciales del volcado | Las de la conexión central, en un archivo de opciones (`--defaults-extra-file`) creado con permisos 600 en una carpeta de trabajo que se borra al terminar: la contraseña no aparece en la lista de procesos |
| Fallas del respaldo | Un taller que falla no corta a los demás: se registra en el log (`Falló el respaldo del taller.` con su `tenant_id`) y el comando termina con código 1. La retención de 30 días la aplica el bucket: el comando no borra respaldos |
| Horario | Todos los días a las 03:00 de Paraguay, en el scheduler (`withoutOverlapping`) |
| Tests | `BackupTenantsCommandTest`, 7 tests: qué talleres se respaldan, la contraseña fuera de la línea de comandos, los archivos comprimidos, la falla de un taller, `--tenant`, la subida fallida y el horario. `mysqldump` se simula con `Process::fake`. Cada protección comprobada quitándola |
| Sin probar | `deploy.sh` y los archivos del servidor no se pueden probar fuera del servidor: solo la sintaxis (`bash -n`) y la lógica de elegir y borrar releases, sobre carpetas de prueba. Se prueban en la fase 6 |

### 2.114 Producción montada: fases 4.1 a 6 en el servidor (2026-12-01)

Las fases 4.1 a 6 de la [infraestructura](produccion.md#infraestructura) se hicieron en el servidor el 2026-12-01, en
otra conversación; acá solo se registran. El sistema quedó publicado en `https://synctaller.com` con la release
`20261201160307-7e32d92`, sin talleres. Sin cambios de código, migraciones, rutas, permisos ni `error_code`.

| Tema | Decisión |
|---|---|
| Versiones | PHP 8.5.13, Nginx 1.30.8, MySQL 9.7.4 LTS, Composer 2.11.3 y Node 26.14.0, dentro de lo fijado en V9b (2.111) |
| Nombres de bases | Todas se llaman `synctaller_*`: la central `synctaller_central` y cada taller `synctaller_<subdominio>`. El usuario `synctaller` tiene ``GRANT ALL ON `synctaller\_%`.*``: alcanza a todas las bases del sistema, con `CREATE` y `DROP` para el alta y el descarte (2.103), y a ninguna otra. MySQL 9.7 marca como obsoletos los comodines en `GRANT` |
| `FLUSH_TABLES` | El usuario tiene además `GRANT FLUSH_TABLES ON *.*`: `mysqldump --single-transaction` lo exige en MySQL 9.7 y sin él `tenants:backup` (2.113) falla con el error 1227 |
| MySQL | `bind-address = 127.0.0.1`, `mysqlx = OFF` y `default-time-zone = '-03:00'` |
| Nginx y PHP-FPM | Nginx corre como `nginx` (paquete de nginx.org), sin `default.conf`. El pool `www` de PHP-FPM quedó desactivado; atiende solo el pool `synctaller` del repositorio |
| `sudoers` | La regla de recarga de PHP-FPM, en `/etc/sudoers.d/synctaller-deploy` |
| Certificado | ECDSA para `synctaller.com` y `*.synctaller.com`, con renovación automática y recarga de Nginx |
| Acceso SSH | Una clave por PC, en lugar de copiar la privada entre equipos. Una PC nueva genera la suya y su clave pública se agrega desde la consola web de hPanel |
| Comprobado | `tenants:backup` subió `2026-12-01-161637/central.sql.gz` a R2 y el correo de Laravel salió por Resend. Falta la restauración de prueba |
| Prefijo en el alta | Decisión del usuario: `tenants:create` va a exigir el prefijo `synctaller_` en el nombre de la base, porque hoy, fuera de la convención, falla por permisos de MySQL con un error poco claro. Se implementa en una entrega propia |
| Reconstrucción | Los comandos de instalación de la fase 4.1 y los pasos de la primera vez de la fase 6 se conservan en la [infraestructura](produccion.md#infraestructura), "Reconstrucción", para montar el servidor de nuevo |

### 2.115 El alta y la restauración exigen el prefijo `synctaller_` en la base (2026-12-01)

Decisión del usuario (propuesta en 2.114): con MySQL, `tenants:create` y `tenants:restore` rechazan una base que no siga
la convención `synctaller_*`. En producción el usuario de MySQL solo tiene permisos sobre esas bases, y fuera de ellas el
alta o la restauración fallaban con un error de permisos poco claro. Sin migraciones, rutas, permisos ni `error_code`:
son comandos de consola.

| Tema | Decisión |
|---|---|
| Regla | El nombre debe empezar con `multitenancy.database_prefix` (`synctaller_`, fijo en la config, sin variable de entorno) y tener algo después. Mensaje: "La base debe empezar con synctaller_, como synctaller_taller1: el usuario de MySQL solo tiene permisos sobre esas bases." |
| Dónde | `TenantDatabase::outsideConvention()`, después de `invalidName()`. En `tenants:create` es parte de la validación: el rechazo es antes de registrar el taller (código 1, nada creado). En `tenants:restore`, entre los motivos de rechazo, antes de conectar con el servidor |
| Alcance | Decisión del usuario: `create` y `restore`. `tenants:discard` no lo exige, para poder descartar una base anterior a la convención (en desarrollo, la `synctaller` del taller #1). Un alta en `provisioning` con otro nombre tampoco se retoma: se descarta |
| SQLite | No aplica: en los tests la base es una ruta de archivo |
| Tests | `CreateTenantCommandTest` (3 nuevos: la regla, el rechazo del alta sin registrar el taller y SQLite fuera de la regla) y `RestoreTenantCommandTest` (1 nuevo: el rechazo sin cambiar la base). Con el prefijo vacío fallan los tres que cubren la regla: los comandos siguen hasta MySQL (`QueryException`) |

### 2.116 Catálogo inicial por taller y demo separada (Fase B, 2026-12-02)

Hasta acá `tenants:create` sembraba solo roles y permisos, el administrador y `system_settings`, y `DatabaseSeeder`
mezclaba los datos paramétricos con la demo por escenarios. Decisión del usuario: el catálogo es un **punto de partida
editable** de cada taller; el alta lo copia completo y la resincronización con talleres existentes **solo agrega lo que
falta y nunca modifica ni borra** lo que el taller cambió. Se eligió la opción 3 (datos versionados que los seeders
leen) con un registro de claves sembradas. Reglas 6.35.

| Tema | Decisión |
|---|---|
| Por qué un registro y no el nombre | El nombre es editable: con el nombre como clave, una marca renombrada volvía con el nombre viejo. Y `part_categories` y `maintenance_plans` se borran de verdad (sin `SoftDeletes`): un borrado volvía. Los códigos (`SRV-`, `DIA-`) tampoco sirven: salen de la serie de cada taller |
| `catalog_seeds` | Tabla nueva del taller (migración `000075`): `key` única, `table`, `record_id` y `seeded_at`. Una clave registrada no se vuelve a sembrar aunque el registro se haya renombrado, desactivado o borrado. Una sola migración; ninguna columna nueva en las tablas del catálogo ni cambio de contrato |
| Adopción | Si la clave es nueva pero el taller ya tiene un registro con el mismo nombre (o código, en las categorías de servicio), incluso dado de baja, se adopta sin modificarlo y se registra la clave. Así la base de desarrollo, ya sembrada, no se duplica |
| Padres | Un ítem cuyo padre no está disponible (la marca de un modelo, el ítem o la categoría de un vínculo del checklist, borrados) se omite **sin registrarse**. Un plan cuyo servicio no está queda sin servicio (la columna lo admite) y una plantilla sin su categoría queda general |
| Datos | `backend/database/data/catalog/*.php`, cada ítem con su clave estable (`brand:toyota`, `vehicle_model:toyota/hilux`, `service:cambio-aceite-filtro`, `checklist_link:<ítem>/<categoría>`…). La clave no se cambia nunca; el nombre sí se puede corregir en los datos (llega solo a los talleres nuevos). 369 ítems: 5 categorías de servicio, 25 marcas, 250 modelos, 17 servicios, 31 plantillas de diagnóstico, 3 planes de mantenimiento, 15 ítems del checklist con 14 vínculos y 9 categorías de repuestos |
| Qué va al catálogo | Lo paramétrico. Decisiones del usuario: los servicios llevan sus precios de referencia (el taller los edita y la resincronización no los toca); los repuestos, proveedores, aseguradoras y el timbrado son solo demo (datos ficticios); los ejemplos inactivos ("Lavado de motor", "Carburador") son solo demo |
| Seeders | `CatalogSeeder` (lee los datos y crea por los Services: los códigos salen de su serie) y `DemoSeeder` (los escenarios de siempre, en el mismo orden). `DatabaseSeeder` = roles + catálogo + demo, para desarrollo y tests. Se borraron `BrandSeeder`, `VehicleModelSeeder`, `ServiceCategorySeeder`, `CheckListItemSeeder`, `CheckListItemServiceCategorySeeder`, `PartCategorySeeder` y `MaintenancePlanSeeder`; `ServiceSeeder` y `DiagnosticItemTemplateSeeder` quedan con su ejemplo inactivo |
| Taller demo | Columna `tenants.is_demo` en la central (migración `2026_12_02_000001`), que se fija en el alta (`tenants:create --demo`). Decisión del usuario: un demo no pasa nunca a comercial (trae timbrado y datos fiscales ficticios); un alta retomada con otro tipo se rechaza |
| Protección de la demo | `DemoSeeder` se niega en producción si el taller activo no es demo: ni `db:seed` ni `tenants:artisan` la cargan en un taller comercial. `tenants:seed --demo` es más estricto: exige `--tenant` y un taller demo en cualquier entorno |
| Avisos de la demo | En producción la demo siembra con la cola descartando trabajos (conexión `null`) y el correo en `array`: sus avisos van a direcciones ficticias y no deben salir por Resend. En desarrollo no cambia nada |
| Contraseñas de la demo | Los usuarios de ejemplo usan `ADMIN_PASSWORD`/`TEST_PASSWORD`, que en producción no están (y con `config:cache`, `env()` no se lee). Por comando reciben una contraseña aleatoria que se muestra una vez (`seeding.demo_password`); los que ya existían conservan la suya |
| Comandos | `tenants:create` siembra el catálogo después de roles y permisos (y la demo con `--demo`). `tenants:seed --catalog [--tenant=*]` resincroniza (sin `--tenant`, activos y suspendidos); `tenants:seed --demo --tenant={id}` siembra catálogo y demo en un taller demo |
| PHP | `composer.json` pide `^8.5` y `config.platform.php` es `8.5.13`, la del servidor (2.114). El lock solo cambió el hash. Local ya en 8.5.13 |
| Tests | `CatalogSeederTest` (5: siembra completa y segunda corrida, renombre/precio/bajas que no vuelven, adopción, ítem nuevo que llega, padre borrado), `SeedTenantsCommandTest` (6) y `CreateTenantCommandTest` (catálogo en el alta y 2 nuevos: el alta demo completa, unos 80 s, y el tipo de un alta retomada). Sin el chequeo del registro fallan tres de `CatalogSeederTest`; sin el de disponibilidad del padre, el suyo |

### 2.117 Límite de intentos del login (Fase C, C5, 2026-12-02)

Requisito antes del primer taller comercial (2.80, `deployment.md`). Plan de la Fase C aprobado por el usuario el
2026-12-02 en este orden: C5 primero, después la re-codificación de imágenes (C1), ClamAV para documentos (C2), el
monitoreo (C3) y el reemplazo de ApexCharts por Chart.js (C4). Decisiones del usuario para esas entregas: favicon solo
PNG, antivirus con cierre seguro si no responde, alertas de errores por correo (Resend) y ningún gráfico con licencia
restrictiva. Reglas 6.34.

| Tema | Decisión |
|---|---|
| Sin esperar a la 4.3.2 | Decisión del usuario: no esperar al 2026-12-10. La deuda #21 (el `RateLimiter` resuelto conserva el prefijo de cache de su primer taller) se evita sin actualizar el paquete: las claves llevan el id del taller (`login:{id}:user:{correo}\|{ip}`, `login:{id}:ip:{ip}`). La 4.3.2 se revisa igual desde esa fecha |
| Límites | Aprobados por el usuario: 5 intentos fallidos por correo e IP y 20 por IP, en una ventana fija de 60 s (sin bloqueo creciente). Solo cuentan los fallidos; un login correcto borra el contador de su correo e IP. Sin límite por correo solo: permitiría bloquear la cuenta de otro. Configurables (`LOGIN_*`, `config/auth.php`) |
| Respuesta | `429 TOO_MANY_REQUESTS` (ya mapeado), con el tiempo restante en el mensaje y en `Retry-After`, sin probar la contraseña. El frontend no cambió: `LoginPage` muestra el mensaje general |
| Registro | Un aviso en el log al bloquear (`Login bloqueado por intentos.`), sin evento nuevo de auditoría: los fallidos ya se auditan (`LOGIN_FAILED`) |
| Nginx | `limit_req` en `location = /api/login`: 10 por minuto por IP, ráfaga de 10, para todos los talleres. El 429 de Nginx devuelve un JSON fijo con el formato de la API. Los registros DNS van sin el proxy de Cloudflare, así que la IP es la del cliente. Validado con `nginx -t` y 25 pedidos sobre `nginx:1.30` en Docker (con certificados de prueba): 11 pasan y el resto recibe el JSON con `Retry-After: 60`. Ese 429 no lleva las cabeceras de seguridad del servidor (una `location` con `add_header` no las hereda): aceptado, no trae contenido. Se instala en el servidor desde la conversación de producción |
| Tests | `LoginThrottleTest` (5) y `LoginThrottleTenantsTest` (1, con la cache `database` de la central: sin el id del taller en la clave, el bloqueo de A alcanza a B, que es la deuda #21). Sin normalizar el correo, sin el límite por IP o sin borrar el contador, falla el test que lo cubre |
| Navegador | `/revisar-navegador` en el entorno aislado (SQLite): cinco intentos fallidos con `jefetaller1` muestran «Email incorrecto.»; el sexto, con la contraseña correcta, «Demasiados intentos de inicio de sesión. Intente de nuevo en 39 segundos.»; `caja1` entra normalmente desde la misma IP. Sin errores de consola ni excepciones |

### 2.118 Re-codificación de las imágenes subidas (Fase C, C1, 2026-12-02)

Primera parte de la deuda #16 (requisito antes del primer taller comercial): hasta acá cada imagen se guardaba byte por
byte tal como llegaba, con su EXIF (el GPS de las fotos de celular) y con cualquier contenido escondido detrás de una
imagen válida. Diseño aprobado por el usuario el 2026-12-02. Reglas 6.36.

| Tema | Decisión |
|---|---|
| Cómo | `App\Support\ImageSanitizer`, con GD y `exif` (ya instalados en local y en el servidor; sin dependencias nuevas): `getimagesize` antes de decodificar, decodificación, achicado, orientación del EXIF y codificación en el mismo formato (JPEG y WEBP con calidad 85, PNG con transparencia) |
| Dónde | El trait `SanitizesImages` de los Form Requests reemplaza cada archivo validado por su versión re-codificada (`Validator::setValue`), así que `validated()` ya trae la imagen limpia y un error responde 422 antes de tocar la base o el disco. Los controllers que leían `$request->file()` (reemplazo de foto de recepción, firma, documento de siniestro, logo y favicon) pasan a `validated()`. Ocho requests: fotos de recepción y de diagnóstico (alta y reemplazo), firma, documento de siniestro (solo si es imagen), logo y favicon |
| Fotos | Decisión del usuario: se achican a 2560 px de lado. La firma, el logo, el favicon y las imágenes de documentos no se achican |
| Límite | 25 megapíxeles, medidos antes de decodificar: una imagen chica en bytes podría ocupar gigas al decodificarla. Se achica antes de rotar, para que dos copias entren en los 256 MB de PHP-FPM |
| Favicon | Decisión del usuario: solo PNG. Se quitaron ICO y SVG (y el filtro de SVG por expresión regular): el archivo es público, un SVG podría ejecutar código y GD no re-codifica ninguno de los dos. El frontend acepta solo `.png` y cambió el texto de ayuda |
| Documentos | `size` y `sha256` pasan a ser los del archivo guardado, el que se descarga. El PDF se guarda igual que antes, hasta C2 |
| Archivos anteriores | Decisión del usuario: no hace falta convertir ni conservar lo que ya está en el storage; no hay talleres reales |
| Errores | `422 VALIDATION_ERROR` en el campo (`photos.0.file`, `file`, `signature`, `logo`, `favicon`), sin `error_code` nuevo |
| Tests | `ImageSanitizerTest` (7, carpeta nueva `tests/Feature/Uploads`): EXIF y orientación, achicado antes de girar, PNG con transparencia y WEBP, archivos que no son imagen, tipos por campo, megapíxeles sin decodificar e imagen dañada. Uno por subida en `ReceptionTest`, `DiagnosticTest`, `VehicleDeliveryTest`, `ClaimDocumentTest` y `SystemLogoTest`, con un JPEG con EXIF real (trait `Tests\Concerns\MakesImages`). `SystemFaviconTest`, ajustado a solo PNG. Sin el reemplazo en `validated()` fallan los cinco de punta a punta; sin la orientación, dos; sin el achicado, tres |
| Navegador | Entorno aislado (SQLite). La herramienta no elige archivos en un formulario: la foto (3000 × 1500, EXIF con orientación 6) y el favicon se subieron por la API del entorno. La foto guardada mide 1280 × 2560, sin EXIF, y la recepción la muestra derecha; un favicon SVG respondió 422. La tarjeta del favicon muestra el texto nuevo; su vista previa no carga en el entorno aislado porque `/storage` responde 403 fuera de `public/storage` (limitación del entorno, no de C1: en producción lo sirve Nginx) |

### 2.119 Antivirus para los PDF subidos (Fase C, C2, 2026-12-02)

Segunda y última parte de la deuda #16, que queda resuelta: las imágenes se re-codifican desde C1 (2.118) y ahora los PDF
de los documentos de siniestros pasan por ClamAV antes de guardarse. Diseño y decisiones del usuario del 2026-12-02.
Reglas 6.37.

| Tema | Decisión |
|---|---|
| Cómo | `clamd` por su socket con el comando INSTREAM (`App\Support\Antivirus\ClamdScanner`, detrás de la interfaz `VirusScanner`), sin dependencias nuevas: los paquetes de Composer que lo hacen (`quahog`, `clamav-validator`) tienen poco mantenimiento y no agregan nada. El archivo viaja por el socket, así que clamd no necesita permisos sobre los temporales de PHP. `clamscan` se descartó porque carga las firmas en cada llamada |
| Dónde | Trait `ScansForViruses` de los Form Requests, llamado al final de `after()`: el rechazo llega antes de tocar la base o el disco. Un request que ya tiene un error de validación no llega al antivirus. Hoy lo usa solo `UploadClaimDocumentRequest` |
| Alcance | Decisión del usuario: solo los PDF. Las imágenes ya se re-codifican y de ellas quedan solo los píxeles |
| Virus | Decisión del usuario: `422 VALIDATION_ERROR` en `file` («El archivo no se aceptó: el antivirus detectó contenido malicioso.»), sin `error_code` nuevo, como los rechazos de C1. Un aviso en el log con la firma, el taller, el usuario y el nombre del archivo |
| Sin antivirus | Cierre seguro (decidido para la Fase C, 2.117). Decisión del usuario: `503 ANTIVIRUS_UNAVAILABLE` («No se pudo analizar el archivo. Intente de nuevo en unos minutos.»). Cualquier respuesta distinta de OK o FOUND (sin conexión en 2 s, sin respuesta en 30 s, error de clamd, respuesta desconocida) cuenta como caído. `AntivirusException::report()` deja una sola línea de error con el motivo, el taller y el usuario, en lugar del informe con la traza que Laravel hace de toda `AppException` |
| Desarrollo | Decisión del usuario: `ANTIVIRUS_DRIVER=none` deja pasar los archivos sin analizar, con un aviso en el log, y solo fuera de producción: con `APP_ENV=production` responde 503. El valor por defecto es `clamd` y cualquier valor desconocido también usa clamd. `.env.example` y `phpunit.xml` traen `none`; un `backend/.env` de desarrollo sin la variable usa clamd y rechaza los PDF hasta agregarla |
| Archivos anteriores | No se analizan, como en C1: no hay talleres reales |
| Frontend | Sin cambios: el 422 se ve bajo el campo Archivo y el 503 como aviso, con el formulario abierto |
| Servidor | `clamav-daemon` y `clamav-freshclam` de Ubuntu, con el socket `/run/clamav/clamd.ctl` (modo 666 por defecto, alcanza para el usuario `deploy` de PHP-FPM). clamd usa alrededor de 1 GB (medido en Docker) y hasta el doble por un momento al recargar las firmas: entra en los 8 GB. Se instala desde la conversación de producción ([`produccion.md`](produccion.md), "Pendiente en el servidor"); hasta entonces, en producción, toda subida de PDF responde 503 |
| Tests | `VirusScannerTest` (8, en `tests/Feature/Uploads`): el protocolo contra un clamd simulado en otro proceso (`tests/Fixtures/fake-clamd.php`, por TCP): limpio, firma detectada con el marcador partido entre dos bloques, error de clamd, respuesta desconocida, conexión cerrada, tiempo agotado y sin clamd; el driver `none` dentro y fuera de producción, y la elección del driver. `ClaimDocumentTest` (4 nuevos): el PDF se analiza antes de guardarse, el infectado da 422 con su aviso, sin antivirus da 503 con una sola línea de error, y no se analizan las imágenes ni un request con errores. Sin la llamada al antivirus fallan tres; sin el corte por errores o sin saltar las imágenes, uno; sin `report()`, el del 503 |
| Prueba real | `ClamdScanner` contra `clamav/clamav:1.4.7` en Docker: EICAR (`Eicar-Test-Signature`), un PDF limpio y uno de 10 MB (0,67 s) dieron lo esperado, y con el contenedor detenido, 503 |
| Navegador | Entorno aislado (SQLite) con la API contra el clamd de Docker y una firma propia (`.hdb`) para un PDF inofensivo: el antivirus de Windows borraría un EICAR en disco. `capturar.mjs` suma el paso `archivo`, que elige un archivo en el formulario. Administrador y recepcionista: el PDF marcado muestra el mensaje bajo Archivo y no se guarda; el limpio se sube y aparece en la lista. Con clamd detenido, el administrador ve el aviso del 503 y el log tiene una sola línea |

### 2.120 Monitoreo: alertas por correo, chequeos de /up y latidos (Fase C, C3, 2026-12-02)

Hasta acá los errores quedaban en el log del servidor sin que nadie los leyera, y `/up` solo comprobaba que Laravel
arrancara. Diseño y decisiones del usuario del 2026-12-02 (alertas por correo con Resend, decidido en 2.117). Reglas 6.38.

| Tema | Decisión |
|---|---|
| Qué avisa | Decisión del usuario: toda línea del log de nivel `error` o más grave, no solo los 500. Así llegan también los fallos que el código ya registraba (respaldo, migración, alta, restauración, base de un taller, recordatorios, antivirus) y los jobs que fallan |
| Cómo | Canal de log `alerts` (driver `monolog`, `AlertMailHandler`), agregado siempre al `stack` en `config/logging.php`: no depende de `LOG_STACK`. Sin `ALERT_MAIL_TO` no manda nada, así que en desarrollo y en los tests no hace falta apagarlo |
| Sin cola | El correo sale en el momento: la cola está en la base central, y un aviso encolado no saldría justo cuando la base falla. Si el envío falla, queda un `warning` en el log (no dispara otro correo) y, mientras se manda uno, ningún error lleva a otro envío |
| Frecuencia | Decisión del usuario: el mismo error (mensaje, y clase, archivo y línea de la excepción) manda a lo sumo un correo por hora, con cuántas veces ocurrió desde el anterior, y 20 por hora en total. El cupo de Resend es el mismo de los avisos a clientes. El conteo va en un archivo de `storage` con bloqueo exclusivo (`AlertThrottle`), no en la cache, que está en la base central |
| Contenido | Mensaje, nivel, fecha, entorno, origen (método, host y ruta, o el comando), contexto del log y la excepción con 10 pasos de la traza sin argumentos. Nada del cuerpo, del query ni de las cabeceras: podrían traer contraseñas o datos de clientes |
| Errores de negocio | Laravel informaba toda `AppException` como error, también los 422 y 409 previstos: habrían llenado la casilla. Con `dontReportWhen`, las de estado menor a 500 dejan de informarse; las de 500 o más (antivirus, taller no disponible o en mantenimiento) siguen. Cambia el log, no las respuestas |
| `/up` | Decisión del usuario: base central, antivirus y disco. Un listener del evento `DiagnosingHealth` de Laravel (`HealthChecks`): `select 1` en la central, PING a clamd (método nuevo de `ClamdScanner`; con `none` en producción, falla) y el disco de `storage` hasta el 90 % (`HEALTH_DISK_MAX_USED_PERCENT`). Si falla, 500 sin decir qué (Laravel no muestra el motivo con `APP_DEBUG=false`); el motivo se informa y llega por correo |
| Externo | Decisión del usuario: Better Stack, con cuenta gratuita del usuario. Consulta `/up` y el vencimiento del certificado, y recibe los latidos: `Heartbeat::ping()` desde el scheduler cada minuto y desde el respaldo diario al terminar (con `/fail` si falló, la convención de Better Stack y de Healthchecks.io). Sin URL no se manda nada; un latido que falla se informa y la tarea sigue |
| Log | En producción, `LOG_STACK=daily` (14 días): el log iba a un solo archivo que crecía sin límite. Es un cambio del `.env` del servidor, no del código |
| Orden en el servidor | Activar el monitoreo después de instalar ClamAV (C2): sin clamd, `/up` responde 500 desde el despliegue |
| Tests | Carpeta nueva `tests/Feature/Monitoring` (16): `AlertMailTest` (6: correo de un 500 sin datos del pedido, avisos y errores de negocio sin correo, agrupación con el conteo, tope por hora, sin destinatario, envío fallido), `HealthCheckTest` (5: todo bien, base, clamd, `none` en producción y disco) y `HeartbeatTest` (5: URL y `/fail`, sin URL, latido fallido, scheduler cada minuto y respaldo bien y mal). `VirusScannerTest` suma el PING (1) y el clamd simulado pasa a `Tests\Concerns\RunsFakeClamd`. Cada protección comprobada quitándola: el corte de los 4xx, el canal en el `stack`, la agrupación, el tope, el envío fallido, cada chequeo de `/up`, `/fail` y el latido del respaldo fallido |
| Prueba real | PING contra `clamav/clamav:1.4.7` en Docker: PONG en 0,015 s; sin clamd, el motivo de la conexión. El envío por Resend y Better Stack se prueban al activarlos en el servidor |
| Navegador | Sin revisión: las pantallas no cambian |

### 2.121 Gráficos con Chart.js en lugar de ApexCharts (Fase C, C4, 2026-12-02)

ApexCharts dejó de ser MIT desde `apexcharts` 5.1.0 y `react-apexcharts` 1.8.0 (2.77): la licencia OEM paga puede aplicar a
un SaaS con gráficos interactivos. Decisión del usuario del 2026-12-02 (2.117): ningún gráfico con licencia restrictiva.
Solo cambia el frontend: sin cambios de API, permisos, reglas ni `error_code`.

| Tema | Decisión |
|---|---|
| Librería | `chart.js` **4.6.1** (MIT, 2026-10-22), en versión exacta. Su única dependencia es `@kurkle/color` (MIT). La 4.6.2 (2026-11-23) no tenía las dos semanas que pide la regla de dependencias; decisión del usuario: usar la 4.6.1. Salen `apexcharts` y `react-apexcharts` con sus dependencias. Las dependencias de producción quedan sin vulnerabilidades conocidas (`npm audit --omit=dev`) |
| Sin adaptador | Decisión del usuario: la versión "más adecuada y moderna". `react-chartjs-2` 6.0.0 salió el 2026-11-30 y la 5.3.1 ya está reemplazada, así que el componente usa Chart.js directo (`useRef` y `useEffect`, unas 30 líneas): una dependencia menos |
| Interfaz | `Chart.tsx` expone una interfaz propia (`type`: `bar`, `horizontalBar` o `donut`; `label` para lectores de pantalla, `labels`, `series`, `formatValue`, `integer`, `colorPerBar`, `height`), sin tipos de la librería: un cambio de librería futuro no toca los reportes. Se quitaron `line` y `area`, que ningún reporte usaba |
| Estilo | Decisión del usuario: no hace falta que se vean como antes, sino lo más modernos posible. Barras redondeadas con ancho máximo (reemplaza el ajuste manual para pocas barras), grilla punteada solo en el eje de valores, tooltip oscuro con el formato del reporte, anillo fino con la leyenda abajo (sin borde separador si tiene un solo valor) y una animación de 400 ms que se apaga con `prefers-reduced-motion` |
| Colores | Los de Tabler (primary, green, orange, purple, cyan, red, yellow, pink), leídos de sus variables. Tabler 1.7 los define con `oklch()` y `light-dark()`, que Chart.js no interpreta: el navegador resuelve la variable y un canvas de 1×1 la pasa a RGB. Un `MutationObserver` sobre los atributos `data-bs-theme*` de `<html>` redibuja el gráfico al cambiar el tema, el color principal o la tipografía |
| Recreación | El gráfico se recrea solo si cambian los datos o el tema; el formateador se lee por referencia, porque los reportes pasan una función nueva en cada render. Se destruye al desmontarse |
| Peso | El paquete diferido de gráficos pasa de unos 280 kB gzip a 60 kB: se registran solo barras, anillo, ejes, tooltip y leyenda |
| Tests | `ChartCanvas.test.tsx` (7, con Chart.js simulado porque jsdom no dibuja en canvas): barras verticales y horizontales con el formato en el eje y el tooltip, color por barra y marcas enteras, anillo, borde del anillo con un valor, sin recreación si los datos no cambian y destrucción al desmontar, y redibujo al cambiar el tema. Cada protección comprobada quitándola |
| Navegador | Ventas, Productividad y Presupuestos con administrador (claro y oscuro), cajero, jefe de taller y recepcionista (cada uno ve sus reportes) y el mecánico (403), en el entorno aislado (SQLite). En Chrome headless la captura de un canvas animado queda en el primer cuadro aunque el canvas ya tenga el dibujo final (comprobado leyendo sus píxeles): las capturas se tomaron emulando `prefers-reduced-motion: reduce` |

### 2.122 Fase C en el servidor (2026-12-02)

C1 a C5 pasan del repositorio al servidor: paso 7 del [montaje](produccion.md#paso-7-fase-c-en-el-servidor-hecho), con
sus comandos y comprobaciones. Sin cambios de código.

| Tema | Decisión |
|---|---|
| Orden | ClamAV y las variables de `shared/.env` antes del despliegue de `main`: sin `clamd`, el código de C2 y C3 rechaza los PDF (`503`) y deja `/up` en 500. Después, la configuración de Nginx de C5 y Better Stack |
| ClamAV | El de Ubuntu (1.5.4), con la configuración del paquete. `clamav-daemon` no arranca solo si al instalarse todavía no había firmas: se arranca y se habilita con `systemctl enable --now`. `clamav-freshclam` tampoco queda habilitado al inicio: `systemctl enable` |
| Better Stack | Plan gratuito, en la cuenta del usuario: monitor de `/up` cada 3 minutos y heartbeats "scheduler" (1 minuto, 5 de gracia) y "respaldo" (1 día, 2 horas de gracia), con aviso por correo. El plan no incluye el aviso de vencimiento del certificado ni del dominio: se acepta, porque el certificado se renueva solo y el dominio está en Cloudflare |
| Pendiente | La prueba del antivirus por la aplicación (necesita un taller: el de prueba de la Fase D) y el primer latido del respaldo ([producción](produccion.md#pendiente-en-el-servidor)) |

### 2.123 Fase D: taller de prueba y antivirus por la aplicación (2026-12-02)

Primera parte de la Fase D, en el servidor: paso 8 del [montaje](produccion.md#paso-8-fase-d-en-el-servidor-hecho),
con sus comandos y comprobaciones. Sin cambios de código.

| Tema | Decisión |
|---|---|
| Taller de prueba | Taller #1, `prueba.synctaller.com`, base `synctaller_prueba`, con `--demo`. El usuario eligió `demo`, pero es un subdominio reservado (`multitenancy.reserved_subdomains`); se usó `prueba`, la alternativa del runbook |
| Orden | El taller de prueba antes del primer respaldo nocturno con Better Stack (03:00 del 2026-12-03): así ese respaldo ya lo incluye y sirve para la restauración de prueba desde R2 |
| Prueba del antivirus | Desde el servidor y por la API, no desde la pantalla: en la PC del usuario (Windows) Defender borraría el archivo EICAR. El PDF limpio sí se subió desde la pantalla |
| Archivo EICAR | Un PDF mínimo con la cadena EICAR dentro de un `stream`. La subida exige un contenido PDF (`mimetypes`) y ClamAV solo reconoce la cadena al principio de un archivo: suelta después de `%PDF-1.4` dio `OK`; dentro del `stream`, `Eicar-Signature FOUND` y la subida, `422` |
| Pendiente | El primer latido del respaldo, la restauración de prueba del taller #1 y el alta del piloto, que espera sus datos ([producción](produccion.md#pendiente-en-el-servidor)) |

### 2.124 Respaldo sin las líneas de GTID (Fase D, 2026-12-03)

El primer respaldo nocturno con el taller #1 llegó a R2 completo (heartbeat "respaldo" en "Up"), pero la restauración de
prueba falló al importar el dump con el usuario de la aplicación: `ERROR 1227 (42000) at line 18`, que exige SUPER,
SYSTEM_VARIABLES_ADMIN o SESSION_VARIABLES_ADMIN. MySQL 9.7 trae GTID activo por defecto (`gtid_mode=ON`), y así
`mysqldump` agrega `SET @@SESSION.SQL_LOG_BIN= 0;` y `SET @@GLOBAL.GTID_PURGED=…`, que solo sirven para replicación.
Reproducido en Docker (`mysql:9.7`, 9.7.4) con los permisos de producción: el mismo error en la misma línea.

| Tema | Decisión |
|---|---|
| Corrección | `tenants:backup` vuelca con `--set-gtid-purged=OFF`: el dump sale sin esas líneas y el usuario de la aplicación lo importa. Probado en Docker: importación con código 0 y los datos intactos, acentos incluidos. No hay réplicas, así que no se pierde nada |
| Alternativas descartadas | Dar SYSTEM_VARIABLES_ADMIN al usuario de la aplicación (más permisos de los que necesita) e importar como root de MySQL (deja el runbook atado a un acceso que no todos los operadores tienen) |
| Respaldos ya hechos | Los de R2 anteriores al despliegue (desde el 2026-12-01) conservan las líneas. El runbook los importa filtrándolas con `sed`, probado en Docker sobre un dump con GTID. Vencen solos a los 30 días |
| Observación | `mysqldump` 9.7 avisa `SELECT command denied … for table 'column_masking_policy'` al volcar con el usuario de la aplicación, pero termina con código 0 y el dump se importa completo: no se cambia |

### 2.125 Fase D: restauración de prueba del taller #1 desde R2 (2026-12-03)

Punto 4 del paso 8 del [montaje](produccion.md#paso-8-fase-d-en-el-servidor-hecho), en el servidor, con sus comandos
y comprobaciones. Sin cambios de código. Con esto, de la Fase D solo queda el alta del piloto.

| Tema | Decisión |
|---|---|
| Respaldo usado | Uno nuevo del taller #1 (`tenants:backup --tenant=1`, `2026-12-03-145756`), hecho después de desplegar la 2.124, y no el de las 03:00 con el filtro del runbook: así la prueba cubre también la corrección |
| Prueba de que se restauró | Un cliente cargado en `prueba` después del respaldo, que desapareció; el cargado antes del respaldo siguió. El taller se suspendió durante el cambio de base, como pide el runbook |
| Herramienta para bajar de R2 | El disco de respaldos de la aplicación desde `tinker`, sin configurar `rclone` en el servidor: usa las credenciales que ya están en `shared/.env` |
| Archivos | No se restauraron (paso 3 del runbook, opcional): `private.tar.gz` se bajó y se comprobó que se lee. Sin `public.tar.gz`: la carpeta pública del taller #1 está vacía y el comando no sube una carpeta vacía |
| Base del taller #1 | Desde entonces, `synctaller_prueba_r`; `synctaller_prueba` se borró |

### 2.126 Fase D: alta del taller piloto y reinicio de MySQL a la madrugada (2026-12-04)

Punto 5 del paso 8 del [montaje](produccion.md#paso-8-fase-d-en-el-servidor-hecho), en el servidor, y una alerta del
monitoreo del mismo día. Sin cambios de código. Con el primer login en el piloto (punto 6), la Fase D queda completa.

| Tema | Decisión |
|---|---|
| Taller piloto | Taller #2, `autopora.synctaller.com`, base `synctaller_autopora`, comercial: sin `--demo`, con el catálogo inicial (369 ítems) y sin datos de ejemplo |
| Email del administrador | Uno que controla el usuario, no el del dueño del taller: el alta no manda correos, la contraseña solo se muestra en la consola y la aplicación no tiene recuperación de contraseña. El administrador cambia el email después desde la pantalla de usuarios. No queda en el repositorio (`--admin-email=…`) |
| RUC | Sin el prefijo "RUC" (`80045773-0`): el sistema lo agrega al mostrarlo |
| Contraseña del alta | Quedó expuesta al copiarla en el chat de trabajo: el administrador la cambió después del primer login, el mismo día |
| Primer login | Hecho el 2026-12-04 con el usuario `autopora` |
| Alerta del 2026-12-04, 06:18 | `SQLSTATE[HY000] [2002] Connection refused` en la central, desde `queue:work`. El journal muestra una parada ordenada de MySQL (`Deactivated successfully`, `Stopped` a las 06:18:43, `Started` a las 06:18:48; pico de 593 MB, sin swap), no una caída. El log tiene solo tres errores, a las :41, :44 y :47 (el worker reintenta cada 3 segundos), y el worker siguió solo. Sin acción |
| Causa del reinicio | Confirmada: `unattended-upgrades` (`apt-daily-upgrade.service`, 06:18:33) actualizó `libssl3t64` y `openssl` (3.0.13-0ubuntu3.16 → 3.18) a las 06:18:36, y enseguida systemd reinició los servicios que usan OpenSSL: MySQL, Nginx, PHP-FPM, Supervisor (el worker), ClamAV, fail2ban y SSH (el patrón de `needrestart`). MySQL no se actualizó. Es lo esperado con las actualizaciones de seguridad activas: no se cambia. Se agrega al runbook qué mirar ante esta alerta y cuándo no hace falta actuar |

### 2.127 Avisos de seguridad en Laravel y Symfony (deuda #30, 2026-12-04)

| Tema | Decisión |
|---|---|
| Alcance | `composer audit` sobre `main` (`4fd0fa9`) el 2026-12-04: 19 avisos en 4 paquetes. Los 5 de Symfony de la deuda #30 y 14 nuevos de `laravel/framework`, publicados el 2026-12-03 y el 2026-12-04: uno alto (CVE-2026-142610, agotamiento de recursos en la validación `numeric`, corregido en 13.44.1), doce medios y uno bajo (corregidos en 13.43.0) |
| Exposición | Alcanzan a la aplicación los de validación: `numeric` y `decimal` (28 Requests), `exists` con enteros o booleanos en MySQL (producción), archivos subidos, `email` y comodines con claves vacías. No la alcanzan `TrustProxies` (sin proxies de confianza, 2.109), `JsonSchema` ni los componentes dinámicos de Blade. Los de Symfony, como dice la deuda: sin proxies y el correo por la API de Resend |
| Excepción a las dos semanas | Decisión del usuario: subir hoy, aunque 13.44.1 y 7.4.24 (2026-11-24) recién cumplen dos semanas el 2026-12-08. Motivo: el taller piloto está en producción desde el 2026-12-04 y el aviso alto no se corrige en 13.43.0. Se descartaron 13.43.0 hoy y el resto el 2026-12-08 (dos pasos) y esperar al 2026-12-08 |
| Actualización mínima | `laravel/framework` 13.44.1 y `symfony/http-foundation`, `http-kernel`, `mailer` y `routing` 7.4.24, con la versión de cada uno y sin `--with-dependencies`, como en 2.92. `http-foundation` entra porque `http-kernel` 7.4.24 la exige. No se sube ningún otro paquete y el `composer.json` no cambia. `composer audit` queda sin avisos |
| Revisión | Notas de 13.43.0 a 13.44.1: además de las correcciones de los avisos, cambian `email` (RFC 5321), `not_regex` (la aplicación no lo usa), `exists` y `unique` (comparan enteros y booleanos como texto y conservan todos los `where` de una columna) y los comodines con claves vacías. Lo demás son agregados (colas, Redis, Blade) que la aplicación no usa |

### 2.128 Despliegue de la actualización de seguridad (deuda #30, 2026-12-04)

Despliegue en el servidor de lo decidido en 2.127, después del merge del PR #80 y con la CI en verde sobre `main`
(`1b498a6`). Sin cambios de código.

| Tema | Resultado |
|---|---|
| Despliegue | `deploy.sh` como `deploy`: `Publicado 20261204114142-1b498a6.`, código 0. Sin migraciones nuevas |
| Servicio | `/up` responde 200 en `https://synctaller.com` y en `https://autopora.synctaller.com` |
| Versiones en el servidor | Las del `composer.lock` de `1b498a6` (`composer install --no-dev` del despliegue). En `current/backend`: `php8.5 artisan --version` da `Laravel Framework 13.44.1` y `composer audit --no-dev --locked`, `No security vulnerability advisories found.` |

### 2.129 La suite del backend también sobre MySQL (deuda #29, 2026-12-04)

| Tema | Decisión |
|---|---|
| Alcance | Decisión del usuario: la suite corre también sobre MySQL, salvo los tests de varios talleres. Se descartaron la suite completa sobre MySQL (crear y borrar bases reales en unos 15 archivos de test) y cerrar la deuda como riesgo aceptado. Solo en la CI: en local sigue SQLite |
| Arnés | `tests/bootstrap.php` prepara los archivos SQLite solo con `DB_CONNECTION=sqlite`; con MySQL, las bases las da el entorno (`DB_DATABASE`, `DB_CENTRAL_DATABASE`), que manda sobre los `<env>` de `phpunit.xml` porque no se fuerzan. `config/database.php` ya armaba `central` y `tenant` con el motor de `DB_CONNECTION` |
| Suites de `phpunit.xml` | `Feature` (567 tests) corre sobre los dos motores. `SQLite` (139 tests: `tests/Feature/Tenancy` y `SeedingTenantTest`) solo sobre SQLite: crea y borra bases de taller como archivos `.sqlite` y transacciona en la conexión `sqlite`. Sin `--testsuite` corren las dos, así que en local y en el job `backend` nada cambia (706 tests). Un test nuevo de `Tenancy` queda en la suite `SQLite` sin marcarlo |
| CI | Job nuevo `backend-tests-mysql`: `mysql:9.7`, bases `synctaller_testing` y `synctaller_testing_central`, `php artisan test --testsuite=Feature`. El alta de un taller sobre MySQL la sigue cubriendo el job de humo `backend-mysql` |
| Primera corrida | Sobre MySQL 8.4.3 local (bases temporales, borradas al terminar): 564 de 567. Las 3 fallas eran de los tests, no del código: `sum()` de una columna decimal devuelve `1800000.00` en MySQL y `1800000` en SQLite (`DeductibleNetModeTest`, que le pegaba `.00`; ahora `Decimal::of`); MySQL reordena las claves de una columna JSON (`UserPreferenceTest`; la API arma la respuesta sobre `DEFAULTS` y no depende del orden); con `utf8mb4_unicode_ci` `name = 'Toyota'` también encuentra `TOYOTA` (`CatalogSeederTest`) |
| Límite | Los `lockForUpdate` ahora se ejecutan sobre el motor que los respeta, pero la suite corre en un solo proceso: no prueba concurrencia real ni bloqueos mutuos |

### 2.130 El disco `local` sin `serve` (deuda #14, 2026-12-04)

| Tema | Decisión |
|---|---|
| Cambio | Decisión del usuario: `'serve' => false` en el disco `local` de `config/filesystems.php`. Revierte el "sin desactivarlo en esta etapa" de la decisión E (2026-10-28): con un taller comercial en producción (2.126) no queda motivo para mantener una ruta que nadie usa |
| Motivo | Con `serve` activo, Laravel registra `GET` y `PUT storage/{path}` (`storage.local` y `storage.local.upload`) con URL firmada por la `APP_KEY`, sin permisos, taller ni auditoría. Ningún archivo de la aplicación va a ese disco (los del taller van a `public` o `tenant_private`), así que nada lo necesita |
| Alcance | Se mantiene el disco y sigue siendo el de por defecto (`FILESYSTEM_DISK=local`); se descartó borrarlo o cambiar el disco por defecto, más invasivo y sin necesidad. En producción las rutas ya no llegaban a PHP: el `location /storage/` de Nginx responde solo archivos estáticos o 404. El cambio cierra el acceso en el resto de los entornos y ante cualquier `URL::temporarySignedRoute` futuro |
| Test | `tests/Feature/Http/LocalDiskNotServedTest.php` (2): sin las dos rutas, y `GET` y `PUT /storage/…` responden 404 (con `serve` activo respondían 403 por la firma; comprobado volviéndolo a activar) |

### 2.131 El prefijo de cache también en los stores ya resueltos (deuda #21, 2026-12-05)

| Tema | Decisión |
|---|---|
| Cambio | Decisión del usuario: corregirlo ya, sin esperar a que la 4.3.2 de `spatie/laravel-multitenancy` cumpla dos semanas (2026-12-10). `PrefixTenantCacheTask` sobrescribe `setCachePrefix()` con la corrección de la 4.3.2 (PR #657 del paquete): si el store tiene `setPrefix()` (`database`, `redis`, `memcached` y otros), le cambia el prefijo ahí mismo; si no (`array`), sigue el reinicio del paquete. El paquete sigue en 4.2.3 y no se agrega ninguna dependencia |
| Motivo | El paquete cambiaba el prefijo y volvía a resolver la cache, pero un objeto que ya tenía su store, como el `RateLimiter`, seguía con el prefijo del primer taller: en un worker o en un request, sus conteos se mezclaban entre talleres. Hoy solo lo usa el login, que ya lo evitaba con el id del taller en la clave (2.117); la corrección cubre cualquier uso futuro |
| Al actualizar el paquete | Con la 4.3.2 o posterior, la sobrescritura sobra y se borra; el test queda |
| Test | `SwitchTenantTest::test_a_rate_limiter_resolved_before_switching_keeps_each_tenant_count_apart`: un `RateLimiter` resuelto en el taller 1 no ve sus intentos en el 10, los vuelve a ver en el 1 y sin taller usa el prefijo original. Falla sin la corrección (comprobado). Reconstruye `TasksCollection` sin taller activo, porque la tarea toma su store de `cache.default` al construirse y los tests arrancan con `array` |

### 2.132 Catálogo de chapería y selector del diagnóstico por categoría (2026-12-06)

Hallazgo del taller piloto: una recepción de chapería traía 2 ítems de checklist y el catálogo de diagnóstico tenía 3 de
chapería, mezclados con todo el resto en el selector.

| Tema | Decisión |
|---|---|
| Catálogo inicial | Decisión del usuario, sobre una lista propuesta: 8 ítems de checklist de chapería (paragolpes, ópticas, vidrios, espejos, abolladuras, óxido, cierre de puertas, molduras) y 12 ítems de diagnóstico de chapería (puerta, paragolpes, guardabarros, capó, zócalos, parabrisas, óptica, espejo, puerta desalineada, daño estructural, tono, barniz). «Luces principales funcionan» no tenía categoría y nunca entraba en un checklist: se vincula a Electricidad. El catálogo pasa de 369 a 398 ítems y llega a los talleres en uso con `tenants:seed --catalog`, que solo agrega (reglas 6.35) |
| Checklist | Sin cambios en la regla 6.2: los ítems de General solo entran si la recepción tiene esa categoría (decisión del usuario) |
| Selector del diagnóstico | Decisión del usuario: por defecto ofrece los ítems de las categorías de la recepción y de General, con el interruptor «Ver todo el catálogo» para un hallazgo fuera de lo pedido. Es ayuda de la pantalla: la API acepta cualquier ítem vigente. Se descartó validarlo en la API (un hallazgo de otra categoría es legítimo) |
| API | `GET diagnostic-item-templates` acepta `category_ids` (separadas por coma o como lista), además de `category_id`. `GET diagnostics/{id}` incluye `reception.service_categories` (campo nuevo; nada se quita). Sin rutas, permisos ni `error_code` nuevos |
| Tests | `CatalogSeederTest` (conteos y un vínculo nuevo que llega a un ítem que el taller ya tiene), `DiagnosticItemTemplateTest` (filtro por varias categorías y categorías de la recepción en el diagnóstico) y la cifra del catálogo en `CreateTenantCommandTest` y `SeedTenantsCommandTest` |
| Documentación | Incluye la corrección de las cifras de `desarrollo.md` (aviso de `validar-docs`): 709 tests, `Tenancy` 133 y sin la carpeta `Unit`, que ya no existe |

### 2.133 Despliegue del catálogo de chapería en el servidor (2026-12-06)

Despliegue de 2.132 después del merge del PR #88, con la CI en verde sobre `main` (`ede98db`).

| Tema | Resultado |
|---|---|
| Despliegue | `deploy.sh` como `deploy`: `Publicado 20261206012609-ede98db.`, código 0. Sin migraciones pendientes en la central ni en los talleres #1 y #2 |
| Hallazgo | Las primeras tres corridas de `tenants:seed --catalog --tenant=2` informaron `0 ítems nuevos`: la terminal había entrado a `current/backend` el 2026-12-04 y seguía en esa release (`20261204114142-1b498a6`, con el catálogo anterior), aunque el prompt dijera `current`. `pwd -P` mostraba la release nueva porque resuelve el texto de la ruta; `readlink /proc/$$/cwd` mostró la real. Las corridas no cambiaron nada: el seeder solo agrega |
| Siembra | Desde la release nueva (`cd` de nuevo; en `diagnostic_item_templates.php`, 15 ítems de chapería): `Taller #2 (Auto Pora): catálogo con 29 ítems nuevos y 0 adoptados.` (8 ítems de checklist, 12 de diagnóstico y 9 vínculos con categorías). Comprobado por el usuario en la pantalla |
| Runbook | Filas "Desplegar" y "Llevar a los talleres lo nuevo del catálogo" de [producción](produccion.md#runbook-procedimientos-operativos): volver a entrar a `current` después de cada despliegue y comprobar la release con `readlink /proc/$$/cwd` |
| Taller #1 | No se sembró: es el taller de prueba. Recibe el catálogo nuevo con `tenants:seed --catalog --tenant=1` cuando haga falta |

### 2.134 `spatie/laravel-multitenancy` 4.3.2 (deuda #21, 2026-12-06)

| Tema | Decisión |
|---|---|
| Cambio | Decisión del usuario: subir el paquete de 4.2.3 a **4.3.2**, fija, sin esperar al 2026-12-10, cuando la 4.3.2 (publicada el 2026-11-26) cumplía las dos semanas de la regla de dependencias. Se borra la sobrescritura de `setCachePrefix()` en `PrefixTenantCacheTask` (2.131); queda `makeCurrent()` con el prefijo `tenant:{id}:` |
| Motivo | La corrección de la 4.3.2 (PR #657 del paquete) es la misma que adelantó 2.131: si el store tiene `setPrefix()`, le cambia el prefijo ahí mismo, y si no (`array`), sigue el reinicio. Con el paquete actualizado, la sobrescritura sobraba |
| 4.3.0 | Agrega `--continue-on-error` a `tenants:artisan` y a los comandos con el trait `TenantAware` del paquete. Sin efecto: no usamos ninguno de los dos y, sin la opción, el comportamiento es el de antes |
| 4.3.1 | Con la acción por defecto (`MakeQueueTenantAwareAction`, la nuestra), decide si un job es del taller por el nombre de su clase en el payload, sin deserializarlo. Las clases de `queueable_to_job` (mails, notificaciones, listeners, closures y broadcasts) siguen el camino anterior. No cambia la configuración ni los contratos públicos. Revisa lo que 2.96 dejó para después |
| Test | `SwitchTenantTest::test_a_rate_limiter_resolved_before_switching_keeps_each_tenant_count_apart` (2.131) queda: ahora cubre la corrección del paquete. Comprobado quitando el bloque de `setPrefix()` del `PrefixCacheTask` del paquete en `vendor/`: falla («1 is identical to 0») y vuelve a pasar al restaurarlo |
| Lock | `composer update spatie/laravel-multitenancy` solo cambió ese paquete (y el hash). `composer audit` sin avisos |
| Entorno local | La documentación daba el entorno local en PHP 8.5.13 (2.116), pero solo estaba instalado el 8.3.30: funcionaba porque `vendor/composer/platform_check.php` era del 2026-11-24, anterior a `^8.5`, y al regenerarlo `artisan` dejó de arrancar con 8.3. A pedido del usuario se instaló PHP 8.5.13 en Laragon (`C:\laragon\bin\php\php-8.5.13-Win32-vs17-x64`, zip oficial thread safe con su SHA-256 verificado, `php.ini` con las extensiones y límites del 8.3); activarlo en el menú de Laragon queda del lado del usuario. El 8.3.30 sigue instalado |

### 2.135 Despliegue de `spatie/laravel-multitenancy` 4.3.2 en el servidor (2026-12-07)

Despliegue de 2.134 después del merge de los PR #92 y #93, con la CI en verde sobre `main` (`8fc33b0`). El usuario lo
corrió en el servidor: Claude no tiene acceso por SSH (la clave pide frase).

| Tema | Resultado |
|---|---|
| Despliegue | `deploy.sh` como `deploy`: release `20261207141554-c8f3b14`. Sin migraciones nuevas ni ítems de catálogo: no hace falta `tenants:seed` |
| Versiones en el servidor | Después de volver a entrar a `current/backend`, `readlink /proc/$$/cwd` da `/var/www/synctaller/releases/20261207141554-c8f3b14/backend`; en su `composer.lock`, `spatie/laravel-multitenancy` `4.3.2`; `php8.5 artisan --version`, `Laravel Framework 13.44.1` |

### 2.136 Avisos de cobro a la aseguradora (M11, V7 reabierta, 2026-12-07)

Última parte de M11 ([especificación](especificacion-aseguradoras.md), §9). V7 estaba cerrada como "sin recordatorios"
(decisión D, 2026-10-29) y M11 se había limitado a los reportes (2.71). El usuario la reabrió el 2026-12-07. Reglas
vigentes en [reglas de negocio](reglas-de-negocio.md), 6.39.

| Tema | Decisión |
|---|---|
| Qué avisos | Decisión del usuario: solo el cobro de facturas, por vencer y vencida. Se descartaron por ahora el presupuesto para autorizar, la reparación terminada y el estado de cuenta periódico (G8) |
| Destinatario | Decisión del usuario: el contacto de rol Facturación con email (el principal primero), con el email del cliente empresa como respaldo. No a todos los contactos del rol |
| Activación | Decisión del usuario: por aseguradora y por tipo, apagadas por defecto (también en las existentes): el despliegue no manda nada hasta que el taller las active |
| Avisos de cliente | Decisión del usuario: se reemplazan. El cliente de una aseguradora vigente no recibe los avisos de cliente aunque tenga la casilla activa, para no duplicar recordatorios por la misma factura. Se quita la advertencia del alta con un cliente existente (6.22), que ya no aplica. Eliminada la aseguradora, el cliente vuelve a recibirlos |
| Detalles propuestos y aceptados | Los mismos plazos que los recordatorios de cliente (3 y 7 días, `config/notifications.php`), sin configuración por aseguradora; sin el PDF de la factura (los recordatorios de cliente tampoco lo adjuntan); sin copia al taller |
| Datos | Dos columnas booleanas en `insurers` (migración `000076`) y dos tipos en `ClientNotificationType`. Sin tabla nueva: el aviso queda en `client_notifications`, a nombre del cliente de la aseguradora, y se consulta y reenvía en las mismas pantallas |
| Contrato | `PATCH insurers/{id}` acepta las dos casillas; `ShowInsurerResource` las devuelve con `billing_recipient`; `ShowClientResource` agrega `insurer`. `error_code` nuevo: `INSURER_NOTIFICATIONS_DISABLED` (422). Ningún `error_code` ni código HTTP existente cambia. `meta.warnings` del alta queda sin uso, con el mismo formato |
| Omitido y luego activado | El aviso omitido de un período no se vuelve a registrar al activar la casilla (`dedupe_key`), como pasa hoy con la casilla del cliente: lo cubre el período siguiente o un reenvío |
| Frontend | Tarjeta "Avisos de cobro" en la ficha de la aseguradora (un interruptor por tipo, el destinatario y un aviso si está inactiva); en la ficha del cliente, "Avisos: de la aseguradora" con el enlace; el detalle de un aviso de cobro no advierte por la casilla del cliente |
| Tests | `InsurerNotificationTest` (4): destinatario, omisiones, deduplicación, reenvío, reemplazo de los avisos de cliente y permisos. El reemplazo, comprobado quitando la regla. También sobre MySQL 8.4.3 local, en bases temporales |

### 2.137 Despliegue de los avisos de cobro a la aseguradora en el servidor (2026-12-07)

Despliegue de 2.136 después del merge del PR #95, con la CI en verde sobre `main` (`304e09a`). El usuario lo corrió en el
servidor.

| Tema | Resultado |
|---|---|
| Despliegue | `deploy.sh` como `deploy`: `Publicado 20261207162203-304e09a.`, código 0. Central sin migraciones; en los talleres #1 (de prueba) y #2 (Auto Pora), `1 migración aplicada.` (`000076`) |
| Comprobación | Después de volver a entrar a `current/backend`, `readlink /proc/$$/cwd` da `/var/www/synctaller/releases/20261207162203-304e09a/backend`; `migrate:status` muestra `000076` como `Ran` (lote 2) en los dos talleres |
| Estado inicial | Los avisos de cobro quedan apagados en todas las aseguradoras (valor por defecto de la migración): no sale ningún aviso hasta que el taller los active en la ficha de cada una. Desde este despliegue, el cliente de una aseguradora vigente ya no recibe los avisos de cliente (6.39) |

### 2.138 Deuda #13 resuelta: clientes aseguradoras (2026-12-07)

| Tema | Decisión |
|---|---|
| Decisión | Del usuario: la [deuda #13](deuda-tecnica.md) pasa a resuelta |
| Motivo | Lo que la originó (sin aseguradora, siniestro, póliza ni deducible; sin factura dividida ni cuentas por cobrar por aseguradora) ya está en el código: M1 a M12 y P10, con los avisos de cobro desde 2.136 y su despliegue en 2.137. Sus preguntas abiertas se respondieron con decisiones del usuario y de la especificación |
| Lo que queda | Solo validaciones externas, que no dependen del código: la confirmación escrita del contador sobre la parte fiscal (V21), V3, V5 y V13 sin respuesta (no bloquean) y la parte legal. Siguen en el [roadmap](roadmap.md), "Pendiente sin fase", con su detalle en el §10 de la [especificación](especificacion-aseguradoras.md). Si una respuesta cambia una regla, se abre una tarea nueva |

### 2.139 Cierre de V3, V5 y V13 (validaciones externas, 2026-12-07)

Decisiones del usuario sobre las preguntas del §10.1 de la [especificación](especificacion-aseguradoras.md) que seguían
sin respuesta. Solo documentación: ninguna cambia una regla de negocio ni el código.

| Tema | Decisión |
|---|---|
| V3 (talleres) | Se cierra sin efecto. Medía si el MVP servía sin facturar ni entregar los siniestros con deducible (decisión A); M10 está encendida desde el 2026-11-25 (2.89) |
| V5 (asesor legal) | Se cierra sin consulta: el sistema se respalda en la regla vigente de B (R5 de las reglas 6.27, aceptación del dueño sin tolerancia). Si una norma exigiera otra forma de consentimiento, se abre una tarea nueva |
| V13 (talleres y asesor legal) | Se cierra: según el usuario no hay traba legal y se sigue como está. Fotos y firmas son privadas desde P8 (2.106) |
| V14 | Queda abierta solo su parte legal (datos personales durante la suspensión); la fiscal se respondió el 2026-11-24 (2.83) y la comercial se decidió en 2.94 |
| Corrección | 2.138 daba como pendiente la confirmación escrita del contador (V21): se cumplió el 2026-11-24 con las respuestas de la contadora (§10.1) |
| Especificación | Tabla nueva "Cierres del usuario (2026-12-07)" en §10.1; el estado de la cabecera y el pie dejan de decir que el módulo no es apto para producción, y el riesgo de la utilidad comercial del MVP (A) queda cerrado |
| Cuestionario | El [cuestionario pendiente](https://claude.ai/artifact/2APciv4PaFoKoPsDfAtJv1) queda con la parte legal de V14 y las confirmaciones opcionales C1–C4 de la contadora |
| Módulos | `/validar-docs` encontró que `modulos.md` seguía dando el módulo por «EN DESARROLLO», sin la regla 6.39 ni las secciones del historial posteriores a 2.84: pasa a COMPLETADO, como en el roadmap |
| RUC (V10) | El dígito verificador no depende de nadie externo (algoritmo público de la SET): pasa al [roadmap](roadmap.md), "Pendiente sin fase", como tarea propia con el alcance por decidir |

### 2.140 Dígito verificador del RUC (V10, 2026-12-07)

Lo que quedaba de V10 después de 2.86. Regla vigente en [reglas de negocio](reglas-de-negocio.md), 6.1.

| Tema | Decisión |
|---|---|
| Alcance | Decisión del usuario: todo `document_number` de cliente con forma de RUC (dígitos, guion y un dígito), de una persona o de una empresa. La CI sin guion y los códigos con letras no se validan |
| Algoritmo | Módulo 11 de la SET con pesos de 2 a 11 de derecha a izquierda; resto mayor que 1 → 11 − resto, si no 0 (`App\Support\Ruc`) |
| Respuesta | `422 VALIDATION_ERROR` en `document_number` (o `client.document_number` en el alta de una aseguradora, que reutiliza las reglas de `StoreClientRequest`). Sin `error_code`, rutas ni permisos nuevos. El frontend ya muestra el error debajo del campo |
| Edición | Recomendación aceptada: se valida solo si el documento cambia. El formulario manda siempre el documento, y sin esto no se podría editar un cliente cargado antes con un dígito incorrecto |
| Datos de ejemplo | Recomendación aceptada: los RUC de `ClientsSeeder` (`80012345-0`, `80023456-1`, `80045678-5`), `VehiclesSeeder` e `InsurerSeeder` (`80098765-9`, `80076543-5`) pasan a tener el dígito correcto. Las bases ya sembradas conservan los anteriores, que se siguen editando; volver a sembrar una de ellas no encontraría esos clientes por documento y chocaría con su email único: los datos de ejemplo se siembran en bases nuevas |
| Fuera de alcance | Recomendación aceptada: el RUC del proveedor (`tax_id`), el RUC/CI editable de la factura (`customer_tax_id`) y el del taller (`company.tax_id`, `tenants:create`) no se validan por ahora |
| Tests | `ClientRucTest` (5): algoritmo, alta de empresa y de persona, alta de aseguradora y edición. Cada protección comprobada quitándola. Los RUC aleatorios de `ClientKindTest`, `ClaimTestCase` e `InsurerTest` se arman con `Ruc::withCheckDigit` |

### 2.141 Despliegue del dígito verificador del RUC en el servidor (2026-12-07)

Despliegue de 2.140 después del merge de los PR #100 y #101, con la CI en verde sobre `main` (`7e2cbae`). El usuario lo
corrió en el servidor: Claude no tiene acceso por SSH (la clave pide frase).

| Tema | Resultado |
|---|---|
| Despliegue | `deploy.sh` como `deploy`: `Publicado 20261207182921-7a2448f.` Sin migraciones ni ítems de catálogo: no hace falta `tenants:seed`. El código de salida no quedó en la salida copiada; `Publicado` descarta el 1 y, sin migraciones, el 2 |
| Comprobación | Después de volver a entrar a `current/backend`, `readlink /proc/$$/cwd` da `/var/www/synctaller/releases/20261207182921-7a2448f/backend` |
| Segunda publicación | Con el PR de este registro sin mergear, `/retomar` no vio la 2.141 y se volvió a correr `deploy.sh` sobre el mismo `7a2448f`. La release publicada es `20261207183607-7a2448f` (el `readlink` da `/var/www/synctaller/releases/20261207183607-7a2448f/backend`); la de las 18:29 quedó como la anterior para un rollback. Mismo código y sin migraciones: nada cambió en las bases |
| Datos de ejemplo | Los clientes del taller de prueba (#1) conservan los RUC anteriores, que se siguen editando (2.140). No se volvió a sembrar |

### 2.142 Datos personales durante la suspensión y después de la baja (V14, 2026-12-11)

Respuesta de un asesor legal a la parte legal de V14, la última validación externa abierta (2.139). Marco citado: Ley
N.º 7593/2025 de Protección de Datos Personales (exigible desde noviembre de 2027), Ley N.º 125/91 y Código Civil. El
detalle está en el §10.1 de la [especificación](especificacion-aseguradoras.md). Solo documentación: no cambia ninguna
regla de negocio ni el código.

| Tema | Decisión |
|---|---|
| P9 y la baja (2.94) | Se mantienen. El bloqueo total cumple el resguardo pasivo, y los 5 años de conservación coinciden con la prescripción tributaria. No hace falta pedir consentimiento ni avisar a los clientes por la suspensión |
| Pedidos de los titulares | Procedimiento nuevo en el runbook de [producción](produccion.md#runbook-procedimientos-operativos): un taller suspendido o dado de baja no entra a la app, así que lo pide por escrito y la plataforma lo ejecuta como encargada, en 30 días corridos. En la supresión se conserva lo fiscal, contractual o probatorio y se borra o neutraliza el resto de la ficha del cliente |
| Brechas de seguridad | Procedimiento nuevo en el mismo runbook: contener, medir el alcance, registrar y avisar sin demora a cada taller afectado, para su notificación de 72 horas (exigible desde noviembre de 2027). Decisión del usuario: escribirlo ahora |
| Fotos con personas | Decisión del usuario: son responsabilidad del taller que las carga. La app no las controla ni las recorta |
| Borrado a los 5 años | Se aclara el motivo para no borrar (un litigio o reclamo pendiente) y que los backups se borran a los 30 días |
| Quién respondió | Decisión del usuario: no se registra el nombre de quien respondió, solo su rol |
| Cuestionario | El [cuestionario pendiente](https://claude.ai/artifact/2APciv4PaFoKoPsDfAtJv1) queda con la respuesta de V14 y solo las confirmaciones opcionales C1–C4 de la contadora. Se quitan los nombres de personas |

### 2.143 Confirmaciones de la contadora C1–C4 (2026-12-11)

Respuestas de la contadora a las confirmaciones opcionales del cuestionario sobre las decisiones tomadas con sus
respuestas del 2026-11-24 (2.83 a 2.87). El detalle está en el §10.1 de la [especificación](especificacion-aseguradoras.md).
Solo documentación: las cuatro decisiones se mantienen y no cambian ninguna regla ni el código.

| Tema | Decisión |
|---|---|
| C1 (V16) | Confirmada: si el deducible absorbe todo lo cubierto, la aseguradora no recibe factura; la recibe solo cuando le queda un remanente |
| C2 (V19) | Confirmado el límite del mes de emisión para anular; después, nota de crédito. La ventana de cancelación de SIFEN (48 o 120 horas) se considera solo si algún día se integra, porque hoy está fuera de alcance |
| C3 (V10) | Confirmado: el RUC/CI bloquea la emisión y dirección, teléfono y correo solo avisan. La contadora sugiere exigir la dirección en la ficha de una empresa. Decisión del usuario: sigue opcional |
| C4 (V17) | Confirmado: la renta no tiene una tasa única, así que no tiene sugerencia. La contadora sugiere registrar también el tipo de constancia (física o electrónica) y el monto base. Decisión del usuario: no se agregan, porque el tratamiento contable está fuera de SyncTaller (6.33). El RUC del agente y la fecha ya están (`customer_tax_id` de la factura y `withholding_date`), y el desglose es una retención por factura |
| Cuestionario | Respondido entero: no queda ninguna pregunta pendiente |

### 2.144 jsdom 30 en los tests del frontend (2026-12-11)

jsdom estaba retenido en 29.1.1 porque la 30 pedía Node 22.22 o más y el entorno era Node 22. Desde el 2026-11-30 el
entorno es Node 26, así que ese motivo dejó de aplicar.

| Tema | Decisión |
|---|---|
| Versión | `jsdom` 30.1.3, exacta: la última de la 30, publicada el 2026-10-15. Pide `node ^22.22.2 \|\| ^24.15.0 \|\| >=26.0.0` |
| Alcance | Solo el entorno de tests (`devDependencies`). En el lock cambian solo las dependencias de jsdom (`undici` 8, `whatwg-url` 17, `data-urls` 8, `@asamuzakjp/css-color` 7 y `dom-selector` 10, entre otras). Sin cambios en los tests ni en el código |
| jsdom 31 | Ya existe (31.0.1, del 2026-11-13), pero la tarea pedida fue la 30. Subir a la 31 queda para otra tarea |
| `npm audit` | Informa 10 vulnerabilidades (9 moderadas y 1 crítica), las mismas que con el lock de `main` antes de este cambio: `minimatch` y `typescript-eslint` (por ESLint) y `cross-spawn`. Ninguna viene de jsdom |

### 2.145 jsdom 31 y avisos de `npm audit` del frontend (2026-12-11)

Cierre de lo que quedó fuera de la 2.144. Decisiones del usuario: hacerlo el mismo día sin `cross-spawn` (su versión
corregida todavía no cumple las dos semanas) y aplicar la regla de las dos semanas también a las dependencias transitivas,
fijándolas con `overrides`.

| Tema | Decisión |
|---|---|
| jsdom | 31.0.1 (2026-11-13), exacta. La 31 dejó de usar las librerías de CSS (`@csstools/*`, `css-tree`, `@asamuzakjp/*`) y suma `bcp-47` y `parse5-parser-stream`. No se pudo leer su changelog: se juzgó por los tests, que no cambiaron |
| ESLint | `eslint` 10.16.0 (2026-11-27) y `typescript-eslint` 8.74.0 (2026-11-23), las dos exactas: con `^`, npm tomaba `typescript-eslint` 8.75.0, del 2026-12-07. Sin hallazgos nuevos de lint |
| `overrides` | `minimatch` 11.0.9 (2026-11-16) y `brace-expansion` 5.0.12 (la que ya estaba): sin el override, npm resolvía `minimatch` 11.0.12 (2026-12-08) y `brace-expansion` 5.1.4 (2026-12-07). Las demás transitivas que cambiaron tienen más de dos semanas |
| `npm audit` | De 9 avisos moderados (`minimatch` < 11.0.8, por ESLint y `typescript-eslint`) a uno bajo: `minimatch` 11.0.6 a 11.0.9 ([GHSA-3924-r96c-gp9w](https://github.com/advisories/GHSA-3924-r96c-gp9w)), que npm cuenta 9 veces por la cadena de `typescript-eslint`. Sigue el crítico de `cross-spawn` < 7.1.1 (por ESLint, solo Windows, solo herramientas de desarrollo) |
| Pendiente | `cross-spawn` 7.1.1 (2026-11-28) y `minimatch` 11.0.10 (2026-11-30) cumplen las dos semanas el 2026-12-12 y el 2026-12-14: se suben juntas desde el 2026-12-14 (roadmap, "Pendiente sin fase") |
| Test lento | `ClientFormModal.test.tsx` ("crea una empresa…") falló una vez, en la primera corrida después de `npm install`; después, cinco corridas completas en verde. Tarda 2 a 2,6 s con la suite en paralelo, contra 5 s de límite: probable timeout en frío. Sin cambios en el test |

### 2.146 `cross-spawn` y `minimatch` sin avisos de `npm audit` (2026-12-11)

Cierre de lo que la 2.145 dejó para el 2026-12-14. **Excepción a la regla de las dos semanas, decidida por el usuario:**
se hace el 2026-12-11, con `cross-spawn` 7.1.1 publicada hace 13 días y `minimatch` 11.0.10 hace 11. La regla no cambia:
la excepción vale solo para estas dos versiones.

| Tema | Decisión |
|---|---|
| `overrides` | `cross-spawn` 7.1.1 (2026-11-28), nuevo, y `minimatch` de 11.0.9 a 11.0.10 (2026-11-30). `brace-expansion` sigue en 5.0.12. Las dos usan las mismas dependencias que ya estaban: en el lock cambian solo esos dos paquetes |
| `npm audit` | 0 vulnerabilidades: se cierran el crítico de `cross-spawn` < 7.1.1 (por ESLint, solo Windows) y el bajo de `minimatch` 11.0.6 a 11.0.9 ([GHSA-3924-r96c-gp9w](https://github.com/advisories/GHSA-3924-r96c-gp9w)) |
| Motivo | Cerrar el aviso crítico ese mismo día en lugar de esperar tres días más |

### 2.147 Plan de evolución de Facturación, Cobros y Siniestros (línea FCS, 2026-12-11)

El usuario pidió auditar los tres dominios y planificar su evolución sin programar. La auditoría sobre `main` (`6cb2f35`)
y el plan, en dos versiones, quedaron en [`plan-facturacion-cobros-siniestros.md`](plan-facturacion-cobros-siniestros.md);
el usuario **aprobó la versión 2** el mismo día. Aprobarlo no autoriza a implementar: cada entrega pide su autorización y
su plan de detalle.

| Tema | Decisión |
|---|---|
| Orden | Fase 0 (integridad y seguridad) → 1 (facturación) → 2A (caja, estado de cuenta, cobranza) → 2B (saldos del cliente) → 3 (conciliación) → 4 (siniestros) → 5 (aseguradoras) → 6 (validación integral). Cobros y conciliación antes que los indicadores de aseguradoras (D-14) |
| Defectos encontrados | R-1 (anular una nota de crédito de un reparto sustituido vuelve a facturar la porción), R-2 (timbrado nuevo que repite números da 500), R-3 (recibo `REC-` con `max()`), R-4 (número de nota de crédito sin timbrado ni bloqueo): se corrigen en la Fase 0 |
| Seguridad (R-6) | Los permisos de registro y anulación ya son distintos, pero el cajero tiene los dos. Matriz de permisos por rol aprobada antes de los módulos (D-13) y autorización adicional por operación como política configurable, `none` por defecto (D-10) |
| Arquitectura | `Invoice::balance()` sigue siendo la única fórmula del saldo; `FinancialLedgerQuery` es solo de consulta; documentos y pagos inmutables; conciliación en tablas aparte; el estado del siniestro no depende de sus etapas; todo en la base del taller |
| Caja | Por puesto o terminal, con usuarios autorizados; una sesión abierta por caja; cierre inmutable; pagos en efectivo a proveedores como egresos (D-07) |
| Saldos del cliente | Saldo a favor, aplicación y devolución son operaciones distintas y sin automatismos. Su implementación espera la validación contable del anticipo y de la nota de crédito sobre lo cobrado (C-1, C-2) |
| Otras decisiones aprobadas | D-01, D-03, D-04 (30 días y 80 %), D-05, D-06, D-11 y D-12, con su detalle en el plan, §6.1 |
| Pendiente | Del usuario: D-01b, D-06b, D-07a a D-07d, D-13 (contenido), D-15, D-16. Contables: C-1 a C-4. Normativas: N-1 a N-4 |

### 2.148 Nota de crédito de un reparto sustituido (INT-01, 2026-12-11)

Primera tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario con el `error_code` propuesto en
el plan. Corrige R-1: `CreditNoteService::cancel` solo miraba el estado de la nota, así que se podía anular la nota de
crédito de una factura cuyo reparto ya estaba sustituido; la versión vieja volvía a tener facturado neto y la porción
quedaba facturada dos veces (una en la versión vieja y otra en la vigente).

| Tema | Decisión |
|---|---|
| Regla | Si el reparto de la factura está `superseded`, la anulación responde `409 CREDIT_NOTE_ALLOCATION_SUPERSEDED` y la nota sigue vigente. Las facturas sin reparto y las de un reparto confirmado se anulan como antes |
| Bloqueo | Factura → nota de crédito → reparto (`lockForUpdate`), el mismo orden que la emisión (factura → reparto). Así una anulación y la confirmación de otra versión no pasan las dos con datos viejos |
| Contrato | Sin cambios en rutas, permisos ni respuestas exitosas; un `error_code` nuevo. El frontend no cambia: el diálogo de anulación muestra el `message` de la API |
| Corrección autorizada | Qué hacer con una nota de un reparto sustituido mal cargada sigue pendiente (D-01b) |
| Verificación manual | En el navegador (SQLite), con un reparto sustituido armado sobre la siembra: cajero y administrador reciben el 409 y el aviso con el mensaje, y la nota sigue «Registrada»; la nota de una factura sin reparto se anula como antes; el recepcionista ve la nota sin el botón «Anular». El botón sigue visible en la nota que no se puede anular: ocultarlo pediría un dato nuevo de la API y no entró en esta tarea |

### 2.149 Recibos `REC-` con la serie de documentos (INT-03, 2026-12-11)

Segunda tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario. Corrige R-3: el recibo de un pago
a crédito se calculaba con `Payment::lockForUpdate()->max('receipt_sequence') + 1`, que bloquea la tabla de pagos y
serializa todos los pagos a crédito, y una colisión del índice único respondía 500.

| Tema | Decisión |
|---|---|
| Serie | `DocumentSeries::RECEIPT` (clave `receipt`, prefijo `REC-`), con `DocumentSequenceService` como los demás códigos internos: el contador de la serie se bloquea al final (factura → pago → serie), admite huecos y no reutiliza números. `receipt_sequence` se sigue guardando, derivado del número |
| Continuidad | En el primer uso la serie arranca en el máximo `receipt_sequence` + 1, no en el máximo id del pago: los recibos del piloto siguen su numeración. Por eso la serie declara su columna de código (`receipt_number`) y su columna de inicio |
| Conflicto | Un número repetido responde `409 DOCUMENT_CODE_CONFLICT`. El pago tiene dos índices únicos (`receipt_number` y `receipt_sequence`) y el motor informa el primero que falla: los dos se reconocen como choque del código |
| Contrato | Sin cambios en rutas, permisos, formato del número ni respuestas exitosas; los pagos al contado no usan la serie. El frontend no cambia |
| Concurrencia | La prueba contra MySQL con pagos simultáneos queda para INT-05, que extiende `tests/Manual/document_sequence_concurrency.php` |

### 2.150 Número de nota de crédito único por timbrado (INT-04, 2026-12-14)

Tercera tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario. Corrige R-4: el número de una nota
de crédito era único entre las vigentes sin mirar el timbrado, y el control solo bloqueaba la factura de la nota, así que
dos registros simultáneos sobre facturas distintas podían cargar el mismo número.

| Tema | Decisión |
|---|---|
| Regla | El número es único por timbrado entre las vigentes, en cualquier factura: el mismo número con otro timbrado se acepta. Una nota anulada libera su número, como antes |
| Notas sin timbrado | Decisión del usuario: una nota anterior a V18 sin timbrado bloquea su número para cualquier timbrado (no se sabe cuál tenía). Se descartó tratarlas como un grupo aparte |
| Concurrencia | Decisión del usuario: índice único `(stamp_number, number, registered_key)`, con `registered_key` columna virtual que vale 1 si la nota está vigente y nulo si está anulada (los nulos no chocan). Se descartó dejar solo el control con la factura bloqueada que decía el plan: no cubre facturas distintas. El índice no depende de la normativa (el plan excluye esos, Fase 0, punto 7). Las notas sin timbrado no entran en el índice; no hace falta, porque ya no se crean |
| Conflicto | El control previo y el índice responden el mismo `409 CREDIT_NOTE_DUPLICATE_NUMBER`, nunca un 500. El mensaje ahora nombra el timbrado |
| Datos existentes | La regla anterior era más estricta (número único entre las vigentes), así que la migración `000077` no puede fallar con los datos de los talleres |
| Contrato | Sin cambios en rutas, permisos, `error_code` ni código HTTP; solo el texto del mensaje. El frontend no cambia |
| Mayúsculas | Como antes, MySQL compara el número sin distinguir mayúsculas (`nc-1` = `NC-1`); SQLite, sí. No se cambia |
| Tests | `CreditNoteTest` (2 nuevos): unicidad por timbrado entre facturas, número liberado al anular, nota sin timbrado, y un duplicado simultáneo (insertado entre el control y el alta) que responde 409. Cada parte comprobada quitándola: el timbrado en el control, la nota sin timbrado, la traducción del choque y el índice. `CreditNoteTest` también sobre MySQL 8.4.3 local, en bases temporales: la columna virtual y el índice se crean y los 8 tests pasan. La vuelta atrás de la migración no se probó |

### 2.151 Numeración entre timbrados del mismo establecimiento y punto (INT-02 mitigación, 2026-12-14)

Cuarta tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario. Mitiga R-2: `invoices.number` es
único sin el timbrado, y un timbrado nuevo (o reactivado) que arrancaba en un número ya usado en su establecimiento y punto
hacía fallar la emisión con un 500. La regla definitiva (reiniciar o continuar la numeración al cambiar de timbrado) espera
N-1; esta mitigación no la decide ni toca el índice.

| Tema | Decisión |
|---|---|
| Criterio | Decisión del usuario: al crear un timbrado activo o reactivar uno, su próximo número debe ser mayor al último usado en su establecimiento y punto, por cualquier timbrado y contando las facturas anuladas (su número no se reutiliza). `409 INVOICE_STAMP_NUMBER_CONFLICT`, con el mínimo en el mensaje. Se descartó rechazar solo el número exacto: permitía usar huecos, pero el choque podía aparecer en una emisión posterior |
| Corrección | Decisión del usuario: el próximo número no se edita después del alta. Un timbrado que choca se desactiva y se registra otro. Se descartó permitir editarlo hacia adelante |
| Cuándo se controla | Al crear un timbrado activo y al reactivar uno. Un timbrado inactivo no se controla hasta reactivarlo; uno activo no se vuelve a controlar al editarlo, porque avanza sobre sus propios números |
| Emisión | Si igual choca (datos cargados por fuera), `409 INVOICE_NUMBER_CONFLICT` en lugar de 500. La transacción se revierte: el timbrado no avanza y no queda un hueco en la numeración fiscal |
| Contrato | Dos `error_code` nuevos (409); sin cambios en rutas, permisos ni en los existentes. El frontend muestra el `message` de los dos sin cambios de código; la ayuda del campo "Próximo número" ahora dice que debe ser mayor al último número emitido en el establecimiento y punto |
| Próximo número vacío | Defecto anterior encontrado en la revisión en el navegador: el formulario manda `next_number: null` cuando el campo queda vacío, y ese null pisaba el valor por defecto, así que el alta respondía 500 (la columna no admite nulos). Los tests no lo veían porque omitían el campo. Ahora vacío vale 1 (y `is_active` vacío, activo), como dice la ayuda |
| Tests | `InvoiceIssueTest` (2 nuevos): alta y reactivación que chocan, alta con el próximo número vacío (`null`), otro punto de expedición, timbrado inactivo, edición de uno activo y choque al emitir sin que el timbrado avance. Cada parte comprobada quitándola: el control al crear, el control al reactivar, la traducción del choque al emitir y el valor por defecto del próximo número vacío. `InvoiceIssueTest` también sobre MySQL 8.4.3 local, en bases temporales (antes de la corrección del próximo número vacío) |
| Navegador | Revisión (SQLite) con el administrador: ayuda nueva, alta con el próximo número vacío y reactivación que chocan (el `message` del 409 en el aviso), alta con un número mayor e inactivo; el cajero ve la lista sin acciones y el recepcionista, el 403. Solo en tema oscuro |

### 2.152 Matriz de permisos financieros y de siniestros (SEG-01, 2026-12-14)

Quinta tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario. La auditoría (R-6) encontró que
los permisos de registrar y de anular ya son distintos, pero cada rol operativo recibe los dos: el cajero registra y anula
facturas, notas de crédito, retenciones, pagos y pagos a proveedores, y el depósito registra y anula compras. La
[matriz](matriz-permisos.md) documenta la asignación actual, los cambios y los permisos nuevos de las Fases 1 a 5.

| Tema | Decisión |
|---|---|
| Anulaciones | Decisión del usuario: solo el administrador anula los documentos financieros (factura, nota de crédito, retención, pago, pago a proveedor, compra y, en las fases nuevas, movimientos de caja, saldos a favor y lotes). Se descartaron un rol nuevo de supervisión y el jefe de taller |
| Aprobaciones | Decisión del usuario: los permisos de aprobación de SEG-04 (`*.approve-*`) van al administrador, como las anulaciones |
| Reparto | Decisión del usuario: la confirmación y el borrado del borrador del reparto siguen en el cajero. Es parte del flujo de facturar el siniestro, una versión confirmada no se borra (se reemplaza) y `destroy` es un permiso distinto de `store` |
| Permisos nuevos | Operar va al cajero; configurar (cajas, cuentas bancarias, umbrales, políticas) al administrador; las etapas de siniestro, a recepcionista y jefe de taller. Nombres propuestos, ajustables al implementar cada fase |
| Alcance | Solo documentación: los roles no cambian hasta SEG-02 |
| Aprobación | El usuario aprobó la matriz tal como está el 2026-12-14 (D-13): SEG-01 completada y SEG-02 sin bloqueo |

### 2.153 Registrar no es anular: anulaciones financieras solo del administrador (SEG-02, 2026-12-14)

Sexta tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario. Aplica la sección 2 de la
[matriz de permisos](matriz-permisos.md) (D-13, 2.152). Los endpoints ya exigían su propio `*.cancel` y el frontend ya
ocultaba "Anular" sin él: el cambio está en los roles.

| Tema | Decisión |
|---|---|
| Roles | `RolesAndPermissionsSeeder` deja de asignar `invoices.cancel`, `invoice-credit-notes.cancel`, `invoice-withholdings.cancel`, `payments.cancel` y `supplier-payments.cancel` al cajero, y `purchases.cancel` al depósito. Los talleres nuevos ya nacen así |
| Talleres existentes | Decisión del usuario: migración de taller `000078`, que quita solo esos permisos de esos roles (si existen) y limpia la cache de permisos; no toca nada más del rol ni lo que el taller agregó. Corre sola con `tenants:migrate` en el despliegue. Se descartó volver a correr el seeder (pisaría los ajustes de cada taller) y un paso manual en el runbook. `down()` los devuelve |
| Pantalla de roles | Decisión del usuario: no impide darle otra vez una anulación a un rol que registra. La matriz es la asignación por defecto; el dueño puede delegar, y el control adicional es SEG-04 |
| Contrato | Sin cambios en rutas, `error_code` ni códigos HTTP: el cajero y el depósito reciben el `403 FORBIDDEN` de siempre al anular. El frontend no cambia: "Anular" ya dependía del `*.cancel` |
| Tests | Por endpoint, sobre documentos reales (la ruta resuelve el modelo antes del permiso): el cajero registra y recibe 403 al anular factura, pago, nota de crédito, retención y pago a proveedor; el depósito, al anular una compra; el administrador anula. `WorkshopRolesTest`: ningún rol del taller recibe una anulación, y la migración quita solo esas, respeta un permiso agregado por el taller, se revierte y se repite sin error. `WorkshopRolesTest` también sobre MySQL 8.4.3 local, en bases temporales |
| Navegador | Revisión (SQLite): el cajero ve la factura emitida sin "Anular" y el depósito, la compra recibida sin "Anular"; el administrador ve "Anular" en las dos |

### 2.154 Trazabilidad uniforme de las anulaciones (SEG-03, 2026-12-14)

Séptima tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario con las opciones 1a, 2b, 3a y 4a.

| Tema | Decisión |
|---|---|
| Inventario | Factura, nota de crédito, retención, pago, pago a proveedor, compra, entrega, recepción y siniestro ya guardaban quién, cuándo y el motivo obligatorio (3 a 1000 caracteres) y lo mostraban en el detalle. Pagos a proveedores y entregas, que el plan pedía verificar, cumplían |
| Alcance (1a) | Decisión del usuario: solo esos documentos y el reparto. La cancelación de presupuesto, OT, ítem y repuesto en OT no pide motivo ni guarda traza propia: queda como deuda técnica #31, porque pedirlo cambiaría el contrato (hoy se llaman sin cuerpo) |
| Reparto (2b) | Decisión del usuario: el borrador se sigue borrando. La auditoría registra quién y cuándo, y el borrador no tuvo efecto fiscal ni de dinero. Excepción documentada en la regla |
| Motivo tipificado (3a) | Decisión del usuario, con el catálogo propuesto: `CancellationReasonCode` (`data_entry_error`, `duplicate`, `client_request`, `wrong_data`, `other`), uno solo para todos. Migración de taller `000079`: `cancellation_reason_code` opcional en las 9 tablas; las anulaciones anteriores quedan sin código. La API acepta `reason_code` (opcional; otro valor → `422`) y devuelve `cancellation_reason_code` como `{ value, label }` o `null`. El siniestro cancelado con su recepción hereda el código. En los documentos inmutables el código entra en los campos que se pueden cambiar al anular |
| Frontend | `ConfirmDialog` con `reason.withCode` agrega "Tipo de motivo" (opcional, "Sin tipificar") en los 9 diálogos de anular; el detalle muestra «Tipo · texto» (`cancellationReasonText`, `src/lib/cancellation.ts`) |
| Patrón (4a) | Regla en `backend/CLAUDE.md` y en reglas de negocio 6.20. `CancellationTraceTest` recorre las tablas del taller: toda tabla con alguna columna de la traza debe tenerlas todas y estar en su lista, así una entidad nueva no puede quedar a medias. En MySQL lista solo el esquema del taller (`getTables()` sin esquema trae todas las bases del servidor: así falló la primera corrida local) |
| Contrato | Solo se agregan un campo opcional en el cuerpo y una clave en la respuesta; sin cambios en rutas, permisos, `error_code` ni códigos HTTP |
| Verificación | Tests de anulación de los 9 módulos con y sin código, más un código inválido; quitar el guardado del código o una tabla de la migración hace fallar un test. Vitest del diálogo. Navegador (SQLite): el administrador anula una factura con "Duplicado" y el detalle muestra «Duplicado · …»; la recepcionista cancela una recepción sin tipo y se ve solo el texto |

### 2.155 La contraseña inicial de un taller se muestra tal como se guardó (2026-12-14)

La CI sobre `main` después del merge de SEG-03 (`4de43c2`, corrida 49353378616) falló en un solo test, ajeno a SEG-03: `CreateTenantCommandTest > it provisions a tenant that its admin can log into`, con un 401 en el login del administrador. El mismo código había pasado en la CI del pull request. Arreglo autorizado por el usuario (opciones 1a y 2a).

| Tema | Decisión |
|---|---|
| Causa | `tenants:create` y `tenants:seed --demo` generan la contraseña con `Str::password(20)`, que usa `<`, `>` y `\`, y la mostraban con `warn()`. La consola de Symfony interpreta `</>`, `<info>` o `<bg=…>` como estilo y `\<` como escape: se mostraba otra contraseña. Con 200 000 contraseñas generadas, 3385 (1,7 %) se mostraban alteradas. Explica también el 401 intermitente del taller demo en la corrida local de SEG-02 (2.153) |
| Arreglo | `App\Support\InitialPassword`: `generate()` (la misma `Str::password(20)`), `forConsole()` (la escapa con `OutputFormatter::escape`) y `fake()` solo para tests. Las tres líneas que la muestran (administrador y usuarios de ejemplo en `tenants:create`, usuarios de ejemplo en `tenants:seed`) usan `forConsole()`. Con escape, 0 de 200 000 alteradas |
| Producción | Un taller creado desde el 2026-12-02 (`6641e1c`) pudo haber recibido una contraseña de administrador mal mostrada (alrededor de 1 de cada 60). No se puede saber desde el código; quien la usó lo habrá notado al no poder entrar. Nota en el runbook de `produccion.md` y deuda técnica #32 |
| Tests | `CreateTenantCommandTest` fuerza una contraseña con `</>`, `\<` e `<info>` (administrador) y otra con `<bg=red>` y `</>` (demo): se muestran tal cual y permiten entrar. `InitialPasswordTest`: casos fijos y 2000 contraseñas generadas se muestran sin cambios. Sin el escape, fallan los tres |
| CI de SEG-03 | Decisión del usuario (2a): no se re-ejecuta la corrida fallida; la de `main` después de este arreglo registra las dos entregas |

### 2.156 Catálogo y política inicial de la autorización adicional (D-15, SEG-04, 2026-12-14)

Decisión del usuario sobre D-15 del plan FCS (historial 2.147), con la recomendación propuesta. Abre el diseño de SEG-04
en [`diseno-seg-04.md`](diseno-seg-04.md), aprobado el mismo día con las preguntas P-1 a P-7 respondidas según la propuesta.

| Tema | Decisión |
|---|---|
| Contexto | Por la matriz aprobada (D-13, 2.152) y SEG-02 (2.153), hoy solo el administrador anula y solo el administrador aprueba. Como nadie aprueba su propia solicitud, `second_user` exige dos administradores; con uno solo, la operación quedaría trabada |
| Catálogo | Las 7 operaciones del plan, aplicadas por etapas: anular factura, pago, nota de crédito y retención se pueden configurar desde SEG-04. Cierre de caja con diferencia, devolución de dinero y anulación de un saldo a favor se activan con las Fases 2A y 2B. Se descartaron "solo lo que existe hoy" (cada fase volvería a tocar el catálogo) y sumar compras, pagos a proveedores o entregas (fuera del plan y de la matriz) |
| Política inicial | `none` en todas: con `none` el contrato no cambia. Se descartaron arrancar la anulación de pagos con `second_user` y todas con `second_user` |
| Protección | La API no deja activar `second_user` en una operación si no queda otro usuario que pueda aprobarla |
| Umbrales | Monto mínimo y antigüedad mínima, opcionales y vacíos por defecto (sin valor: se aplica siempre) |
| Diseño (P-1 a P-7) | Decisión del usuario: todas según la propuesta. Con los dos umbrales, basta con alcanzar uno (P-1). Al aprobar, la traza del documento queda a nombre del solicitante; el aprobador, en la solicitud (P-2). El solicitante puede retirar su solicitud pendiente (P-3). Volver a `none` no retira las pendientes (P-4). Se acepta la clave nueva `pending_approval`, siempre `null` con `none` (P-5). Los 4 permisos de aprobación se crean ahora y los 3 de la Fase 2 con su fase (P-6). Las solicitudes no vencen (P-7) |
| Para después | Si algún rol distinto del administrador vuelve a anular con aprobación, ahí `second_user` tiene más sentido. Cambia la matriz: es otra decisión, fuera de D-15 |

### 2.157 Autorización adicional de operaciones sensibles (SEG-04, 2026-12-14)

Octava tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario según el
[diseño](diseno-seg-04.md) aprobado (2.156). Regla de negocio 6.40.

| Tema | Decisión |
|---|---|
| Datos | Migraciones de taller `000080` (`operation_policies`: una fila por operación, `mode`, `min_amount`, `min_age_days`, quién la cambió; `operation_approvals`: documento polimórfico, estado `pending`, `approved`, `rejected` o `withdrawn`, solicitante, motivo y tipo, monto y fecha del documento al pedir, quién decidió y sus notas) y `000081` (los 8 permisos de esta tarea, asignados al rol `administrador` de los talleres existentes; `down()` los quita). Sin fila, la operación está en `none` |
| Servicios | `OperationPolicyService` decide si hace falta aprobación y crea la solicitud; lo usan los 4 servicios de anulación. `OperationApprovalService` aprueba, rechaza y retira, y depende de esos servicios: así no hay dependencia circular |
| Diferencia con el diseño | El diseño decía que los 4 servicios separarían "comprobar" de "ejecutar". En cambio, cada `cancel()` comprueba las reglas del documento y recibe opcionalmente la solicitud ya aprobada: sin ella, pide aprobación si la política lo exige; con ella, anula. Mismo resultado, menos código cambiado; al aprobar se vuelven a comprobar las reglas igual que en una anulación directa |
| Contrato | Con `none` las 4 anulaciones responden igual que antes. Con aprobación, `202` con la solicitud. Clave nueva `pending_approval` (`{ id, requested_by, requested_at }` o `null`) en factura, pago, nota de crédito y retención. 7 rutas nuevas (`operation-policies`, `operation-approvals` y sus acciones); sin cambios en las existentes, sus permisos ni sus `error_code` |
| Avisos | Dos tipos nuevos de la bandeja interna: `operation_approval_requested` a quienes pueden aprobar (menos el solicitante) y `operation_approval_decided` al solicitante |
| Frontend | Los 4 diálogos de anular avisan si la anulación quedó pendiente (`postCancellation`, que distingue el `202`). El documento muestra la solicitud (`PendingApprovalNotice`), oculta "Anular" mientras espera y ofrece "Retirar solicitud" a quien la pidió. Pantallas nuevas "Caja › Aprobaciones" (`/operation-approvals`, bandeja con filtro por estado y operación) y "Configuración › Autorizaciones" (`/operation-policies`); el diseño hablaba de "Ajustes": se hizo una pantalla propia, porque la configuración del sistema guarda claves sueltas y esta es una tabla por operación. Las 3 operaciones de la Fase 2 aparecen deshabilitadas |
| Tests | `OperationApprovalTest` (12): `none` como antes, catálogo, protección de los dos aprobadores, operación no disponible, flujo completo de un pago (`202`, `409` repetido, `403` autoaprobación, avisos, anulación a nombre del solicitante, `409` ya decidida), rechazo, retiro, umbrales por monto y antigüedad, documento que cambió antes de aprobarse, aprobador dado de baja, aprobador por permiso, cajero sin permiso y la migración de permisos. Quitar la protección de autoaprobación o el umbral por monto hace fallar su test. Vitest del servicio, de la pantalla de políticas y del detalle de factura con solicitud propia, ajena y `202` |
| Navegador | Revisión (SQLite) con dos administradores: A activa la aprobación de facturas y pagos y pide anular un pago y una factura; B ve los avisos, aprueba la factura (queda anulada con el motivo de A) y rechaza el pago (sigue registrado); A recibe los dos avisos y retira un segundo pedido. El cajero no ve Aprobaciones ni Autorizaciones (403 por ruta). La revisión llevó a mostrar el nombre de quien cambió una política, reescribir los diálogos de aprobar y rechazar y evitar que "Retirar solicitud" se desborde en el modal del pago |
| Sin verificar | El bloqueo al decidir (`lockForUpdate`) y la migración nueva solo corrieron sobre SQLite en esta entrega; la CI los corre sobre MySQL |

### 2.158 Prueba de concurrencia de facturación y cobros contra MySQL (INT-05, 2026-12-15)

Novena y última tarea de la Fase 0 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. La suite corre
en un solo proceso, así que no prueba bloqueos reales: hasta ahora solo `document_sequence_concurrency.php` (E3) los
probaba, y solo sobre una serie aislada. No cambia código de la aplicación.

| Tema | Decisión |
|---|---|
| Script | `backend/tests/Manual/billing_concurrency.php <base> [escenario\|todos] [procesos] [rondas]`. Cada ronda arma sus datos, lanza N procesos PHP que arrancan en el mismo instante y verifica el resultado en la base. Falla ante una excepción sin `error_code` de negocio (un 500 para el usuario, deadlocks incluidos), un código no previsto, un proceso que llegó tarde al arranque (sin concurrencia real) o un invariante roto. Informa las esperas de bloqueo de InnoDB de cada ronda como prueba de que hubo competencia |
| Escenarios | **emision:** N borradores emitidos a la vez con el mismo timbrado y un borrador que todos intentan emitir (numeración única, correlativa y sin huecos; el compartido se emite una vez, el resto `INVOICE_NOT_ISSUABLE`). **pagos:** N pagos a la misma factura que juntos superan el saldo (entran exactamente los que caben; lo pagado nunca supera el total; el resto `PAYMENT_EXCEEDS_BALANCE`). **recibos:** 5 pagos por proceso sobre N facturas a crédito (los `REC-` no se repiten, sin `DOCUMENT_CODE_CONFLICT`). **responsable:** todos facturan el mismo reparto y cliente, y después emiten esas facturas (una vigente por cliente y versión, `WORK_ORDER_ALREADY_INVOICED`; ninguna porción facturada por más de su importe, R8). **reparto:** la mitad confirma el borrador nuevo y la otra mitad factura la versión confirmada, con ventaja de 50 ms alternada por ronda para que gane cada lado (una sola versión confirmada; ninguna sustituida con factura vigente, R-1) |
| Datos | Un taller de demostración propio (`tenants:create --demo`): el timbrado vigente, una factura emitida de molde para los borradores y el reparto de C05. El script se niega a correr fuera de MySQL, sobre `synctaller`, sobre la central o sobre un taller que no sea de demostración. Para volver a facturar el reparto anula sus facturas con el administrador (antes, pagos, notas de crédito y retenciones); una emitida en otro mes se anula con el reloj en su mes de emisión, solo como preparación |
| Resultado | Sobre MySQL 8.4.3 local, 8 procesos y 3 rondas por escenario (72 s): todo en verde, de 7 a 62 esperas de bloqueo por ronda y los dos desenlaces del reparto. **No se encontró ningún defecto**: los órdenes de bloqueo actuales (factura → reparto → timbrado al emitir; siniestro → OT → reparto al facturar y al confirmar; factura → serie al pagar) no producen deadlocks en estos flujos |
| Comprobación | Cada protección se quitó y el script falló: el pago sin bloquear la factura aceptó 8 pagos donde cabían 4 (pagado el doble del total); la emisión sin bloquear el timbrado chocó números (la mitigación de INT-02 los devolvió como `409`, no `500`); facturar el reparto sin bloquear siniestro, OT ni reparto dejó hasta 6 facturas vigentes por cliente; confirmar sin bloquear siniestro, OT ni la versión anterior reprodujo R-1: versiones sustituidas con una factura vigente |
| CI | Dos pasos nuevos en el job `backend-mysql` (MySQL 9.7): alta de un segundo taller con `--demo` y el script con 8 procesos y 2 rondas. Queda como regresión de la concurrencia, que SIN-05 y VAL-02 vuelven a pedir. Suma el tiempo de la siembra de la demo (unos 3 minutos en local) y del script (unos 50 s) |
| Fuera de alcance | Dos numeraciones calculan el siguiente con `max() + 1` bajo bloqueo, el patrón que INT-03 sacó de los recibos: la entrega (`delivery_sequence`) y el pago a proveedor (`PAG-`, desde el `id`). No estaban en INT-05; quedan en la deuda técnica (#33) |

### 2.159 PDF de un documento sin copia del emisor (D-06b, 2026-12-15)

Decisión del usuario sobre D-06b del plan FCS (historial 2.147), con la recomendación propuesta. Completa lo que FAC-01
necesita del usuario; la tarea sigue esperando N-2 (qué datos del emisor se copian).

| Tema | Decisión |
|---|---|
| Contexto | Por D-06, las facturas y notas de crédito anteriores a FAC-01 no se completan con datos actuales: la API las marca (`issuer_snapshot_available: false`) y un reporte las lista. Faltaba decidir qué muestra su PDF, que hoy arma el encabezado con los datos vigentes del taller (`DocumentPdfService`, claves `company.*` de la configuración del taller) |
| Decisión | El PDF sigue mostrando los datos actuales del taller y agrega una leyenda: son los vigentes al reimprimir, no los de la emisión. En la base no se guarda nada, así que D-06 se mantiene |
| Descartado | Solo la leyenda, sin datos del taller: más estricto, pero deja el comprobante sin nombre ni RUC del emisor y le sirve menos al cliente |
| Para FAC-01 | El texto exacto de la leyenda se define con la implementación. Los documentos con copia muestran la copia, sin leyenda |

### 2.160 Datos del emisor que se conservan en factura y nota de crédito (N-2, 2026-12-15)

Validación normativa N-2 del plan FCS (historial 2.147), respondida por la contadora el 2026-12-15 con referencia al
Decreto 6539/2005 (arts. 11, 18, 19 y 23), la RG DNIT 06/2024 (arts. 6 a 8) y la Ley 6380/2019 (art. 92). Con D-06b
(2.159), FAC-01 queda sin bloqueos. Decisiones del usuario sobre el alcance: las dos con la recomendación propuesta.

| Tema | Respuesta y decisión |
|---|---|
| Datos de la factura (N-2.1) | Obligatorios: razón social, RUC con dígito verificador, actividad económica, domicilio principal, dirección del establecimiento emisor cuando es distinta y número de timbrado con su vigencia. Opcionales: nombre de fantasía, teléfono y email. La ciudad se muestra expresamente |
| Qué se conserva (N-2.2) | Todos los datos del emisor tal como estaban al emitir; una reimpresión muestra los originales y la configuración del taller nunca los actualiza. Es la copia de FAC-01: datos del taller y del timbrado (número, inicio y fin de vigencia, establecimiento y punto de expedición). Hoy la factura copia número y fin de vigencia del timbrado, no el inicio |
| Establecimientos (N-2.3) | La factura identifica el establecimiento desde donde se expide y, si es distinto de la casa matriz, su dirección. Hoy cada taller tiene una sola dirección. **Decisión del usuario:** tarea aparte, FAC-08 (establecimientos con dirección propia), después de FAC-01; FAC-01 deja la dirección del establecimiento vacía. Descartado: incluirlo en FAC-01 |
| Inicio de vigencia (N-2.4) | No es obligatorio en el comprobante preimpreso tradicional; sí en el KuDE electrónico, cuyo timbrado no tiene fin de vigencia. **Decisión del usuario:** distinguir timbrado tradicional y electrónico queda con SIFEN (N-4, proyecto futuro); FAC-01 copia igual el inicio de vigencia. Descartado: el tipo de timbrado ahora |
| Nota de crédito (N-2.5) | Registrada después de emitida fuera del sistema (P10), no hace falta copiar todos los datos del emisor si se conserva el documento original: basta RUC y razón social, además de sus datos propios (número, fecha, timbrado, factura original, motivo, importes e IVA). Adjunto y motivo tipificado ya están en FAC-03 |
| El PDF (N-2.6) | Sin emisión autorizada que lo respalde, el PDF del sistema no es comprobante tributario. Ya se cumple: la factura en PDF lleva la leyenda "no válido como documento fiscal" (reglas 6.18) |
| Fuera de alcance | Configuración fiscal con varias actividades económicas, DTE y KuDE (N-4) |

### 2.161 Servicio común de almacenamiento seguro (FAC-04, 2026-12-15)

Primera tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. Extrae de los
documentos de siniestros (M4, reglas 6.24) lo que FAC-03 necesita para los adjuntos de las notas de crédito (D-05). Es
un refactor: no cambia el comportamiento ni el contrato.

| Tema | Decisión |
|---|---|
| Servicio | `SecureFileStorage` (`app/Services`). `store(archivo, carpeta, $persist)` abre la transacción; `$persist` es del módulo: hace sus bloqueos y comprobaciones, llama a `$write()` (escribe el archivo con nombre UUID y la extensión del contenido, y devuelve `original_name`, `path`, `mime`, `size` y `sha256`) y crea el registro. Si algo falla después de escribir, borra el archivo. `download(registro, usuario, excepción 404 del módulo, datos de auditoría)` y `safeFileName` |
| Validación | `ValidatesFileExtension` (`Http/Requests/Concerns`): la extensión del nombre tiene que corresponder al contenido; cada Form Request declara por campo las extensiones aceptadas y su tipo MIME. Se suma a `SanitizesImages` (C1) y `ScansForViruses` (C2), que ya eran comunes |
| Decisiones del usuario | Con el plan: el servicio va en `app/Services` sin subcarpeta, como todos (el plan proponía `app/Services/Files/`), y la validación de la extensión se separa ahora, no con FAC-03 |
| Siniestros | `ClaimDocumentService` delega en el servicio y conserva las reglas del siniestro (`CLAIM_NOT_EDITABLE`), la carpeta (`directoryFor`, reemplaza a `pathFor`) y la baja lógica. Sin cambios en rutas, permisos, mensajes, `error_code`, códigos HTTP, rutas de los archivos (`claims/{id}/<uuid>.<ext>`) ni datos de la auditoría |
| Diferencia | `size` y `sha256` se calculan sobre el contenido que se escribe, no sobre el archivo subido: es lo que la regla 6.24 ya decía (en una imagen re-codificada son los del archivo guardado) |
| Tests | `SecureFileStorageTest` (7, nuevo): nombre interno y datos, extensión según el contenido, archivo y registro revertidos ante una falla después de escribir, nada guardado ante una falla antes, descarga auditada con nombre saneado, archivo faltante sin auditoría y nombre de descarga. `ClaimDocumentTest` (12) en verde sin cambios, como pedía el plan. Quitar el borrado del archivo, la transacción, la auditoría de la descarga o el cruce de extensión y contenido hace fallar su test |
| Fuera de alcance | Fotos de recepción y diagnóstico, firma de la entrega y logo: son imágenes con su propio flujo (C1, P8). Si los adjuntos de las notas de crédito aceptan XML se decide en FAC-03 |

### 2.162 Copia de los datos del emisor (FAC-01, 2026-12-15)

Segunda tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan, después de D-06b
(2.159) y N-2 (2.160). Reglas 6.10, 6.14, 6.18 y 6.28.

| Tema | Decisión |
|---|---|
| Datos | Migración de taller `000082`: `invoices.issuer_snapshot` (JSON) y `invoices.stamp_valid_from`; `invoice_credit_notes.issuer_snapshot` (JSON). Los documentos anteriores quedan en `null` (D-06). `000083`: permiso `reports.issuer-snapshots`, dado al `administrador` de los talleres existentes (`down()` lo quita), y en `RolesAndPermissionsSeeder` |
| Copia | `App\Support\IssuerSnapshot`. Al emitir (`InvoiceService::issue`), las claves de `config('company')` que muestra el PDF (nombre, razón social, RUC, actividad, dirección, ciudad, teléfono y correo) más `establishment_address`, vacía hasta FAC-08; los vacíos quedan en `null`. Al registrar la nota (`CreditNoteService::register`), RUC y razón social (N-2.5) |
| Decisiones del usuario | Con el plan, las tres recomendaciones: el inicio de vigencia como columna propia, junto a `stamp_number` y `stamp_valid_until`, no dentro del JSON; la nota copia los datos vigentes al registrarla, no los de la copia de su factura; el reporte entra completo (API, exportación y pantalla) |
| PDF | Con copia, el encabezado sale de la copia. Emitida o anulada sin copia: los datos vigentes y la leyenda "Datos del emisor vigentes al reimprimir: el documento es anterior a la copia de los datos de su emisión" (D-06b). Borrador: los vigentes sin leyenda. El logo, el inicio de vigencia (N-2.4: no hace falta en el timbrado tradicional) y los demás comprobantes no cambian |
| API | Campos nuevos: en el detalle de la factura `issuer_snapshot_available` (`null` en borrador), `issuer` y `stamp.valid_from` (dentro de `stamp`, junto a `valid_until`; el plan lo llamaba `stamp_valid_from`); en la nota, `issuer_snapshot_available` e `issuer`. `GET reports/issuer-snapshots`: facturas emitidas o anuladas y notas sin copia, con CSV y PDF por el exportador común; sin período |
| Frontend | Aviso en el detalle de una factura sin copia, marca "Sin copia del emisor" en la nota y la pestaña "Sin copia del emisor" en Reportes (sin filtro de fechas, como cuentas por cobrar), con el permiso en la ruta y el menú |
| Hallazgo en la revisión | Al sembrar la demo (`tenants:create --demo`, `tenants:seed --demo`) la configuración del taller todavía no estaba aplicada: las facturas de ejemplo copiaban los datos del `.env` de la instalación. `SeedTenants::seedCurrent` llama a `TenantRuntime::ensureReady()` antes de la demo, como pide la regla 6.32 para un proceso fuera de los caminos de siempre. `CreateTenantCommandTest` lo comprueba |
| Tests | `IssuerSnapshotTest` (7): la copia al emitir y que un cambio posterior del taller no la altera (API, datos del PDF y HTML); sin copia, los datos vigentes con la leyenda, también anulada; el borrador sin marca ni leyenda; la copia de la nota; el reporte (JSON, CSV y PDF); 403 para los otros cinco roles; la migración del permiso. Quitar la copia al emitir, el uso de la copia en el PDF, la leyenda, la copia de la nota, el filtro del reporte, el permiso o la preparación del taller antes de la demo hace fallar su test. Vitest del aviso y de los parámetros del reporte |
| Navegador | Revisión (SQLite) con el administrador: factura con copia sin aviso, factura sin copia con el aviso y su nota con la marca, y el reporte con 1 factura y 1 nota, más su CSV y PDF. El cajero no ve la pestaña y la API le responde `403 FORBIDDEN` |
| MySQL | La primera corrida de la CI falló en `backend-tests-mysql`: MySQL guarda las claves de una columna JSON reordenadas (por largo y después alfabéticamente) y el test comparaba la copia con `assertSame`, que exige el orden. El orden no es parte del contrato: el test compara claves, valores y tipos sin orden. `IssuerSnapshotTest` en verde sobre MySQL 8.4.3 local, en bases temporales borradas al terminar, con las dos migraciones nuevas |

### 2.163 Separación comercial y fiscal (FAC-05, 2026-12-15)

Tercera tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. Regla 6.10.

| Tema | Decisión |
|---|---|
| Objetivo | Sacar de `InvoiceService::issue` la numeración y el timbrado (A1 del plan), para que una emisión electrónica futura sea otra implementación y no un cambio en la facturación comercial. Sin campos de SIFEN |
| Diseño | Interfaz `App\Services\FiscalIssuer` con un método, `assign(Invoice, ?int $stampId, fecha)`, que devuelve un `App\Support\FiscalAssignment` inmutable: número, columnas fiscales que la factura guarda (`invoice_stamp_id`, `stamp_number`, `stamp_valid_from`, `stamp_valid_until`) y el mensaje del choque de número. `StampIssuer` la implementa con lo que antes hacía `issue` (bloquear el timbrado activo y vigente, controlar que no esté agotado, numerar y avanzar `next_number`). `AppServiceProvider` liga la interfaz, como `VirusScanner` |
| `InvoiceService::issue` | Bloquea la factura, valida (estado, reparto, RUC, vencimiento), delega en `FiscalIssuer` en el mismo punto que antes y guarda el estado, la copia del emisor (FAC-01) y lo asignado. Sigue convirtiendo el choque de número en 409 `INVOICE_NUMBER_CONFLICT`, con el mensaje de la asignación. No referencia `InvoiceStamp` (aceptación del plan) |
| Sin cambios | Rutas, Requests, Resources, códigos HTTP, `error_code` y mensajes; el parámetro `invoice_stamp_id`; el orden de bloqueo factura → timbrado (INT-05) |
| Decisión del usuario | Con el plan: `FiscalIssuer` y `StampIssuer` en `app/Services` sin subcarpeta, como `SecureFileStorage` en FAC-04; el plan proponía `app/Services/Fiscal/`. El conteo de `backend/CLAUDE.md` pasa a 55 services: incluye la interfaz |
| Tests | `FiscalIssuerTest` (5): el contenedor resuelve `StampIssuer`; con un emisor fiscal de prueba la factura guarda su número y sus datos y el timbrado real no avanza; una factura que no se puede emitir no llega al emisor fiscal; el choque de número usa el mensaje de la asignación; `InvoiceService.php` no menciona `InvoiceStamp` ni `next_number`. `InvoiceIssueTest` sin cambios cubre el timbrado. Quitar el binding, los datos fiscales, el mensaje de la asignación o el orden de la delegación hace fallar su test |
| Sin verificar | `billing_concurrency.php`, que también emite: prepararlo en local escribe en `backend/storage` y en la base central de desarrollo; lo corre el job `backend-mysql` de la CI |

### 2.164 Control de timbrados (FAC-02, 2026-12-15)

Cuarta tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. D-04 (30 días y 80 %).
Reglas 6.10, 6.17 y 6.32.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Las tres recomendaciones: el porcentaje de uso se calcula contra un **número final opcional** del timbrado (no existía: solo el próximo número y el tope 9999999, contra el que el 80 % no llegaría nunca); el aviso va al **administrador y al cajero**; sale **una vez por umbral** y por timbrado, no todos los días |
| Datos | Migración de taller `000084` sobre `invoice_stamps`: `first_number` (primer número del rango), `last_number` (número final, opcional) y las marcas `expiry_alerted_at` y `usage_alerted_at`. `first_number` hace falta porque por INT-02 un timbrado no siempre empieza en 1: en el alta es el próximo número, que después no se edita; en los timbrados anteriores la migración toma el menor número de sus facturas o, sin facturas, su próximo número. `last_number` no se completa |
| Rango | `last_number` en el alta y en `PATCH invoice-stamps/{id}`, no menor al próximo número del alta ni al último usado (`INVOICE_STAMP_INVALID_RANGE`, 422, nuevo). `StampIssuer` (FAC-05) corta la emisión en el número final con `INVOICE_STAMP_EXHAUSTED`, como antes en el tope |
| API | En `InvoiceStampResource`, solo campos nuevos: `first_number`, `last_number`, `last_used_number`, `available_numbers`, `usage_percent` (con un decimal), `days_to_expiry` y `alerts.expiry` y `alerts.usage`, que calcula el backend con los umbrales del taller. Los umbrales son campos de la configuración del taller (`invoice_stamp_alert_days`, `invoice_stamp_alert_usage_percent`), sin permisos nuevos (matriz de permisos, Fase 1) |
| Aviso | Tipo `invoice_stamp_alert` ("Timbrado por vencer" o "Timbrado por agotarse", con enlace a Timbrados). Lo manda `NotificationReminderService::invoiceStampReminders`, dentro de la tarea diaria de cada taller, por timbrado activo con la fila bloqueada: vigente y a no más de los días del umbral, o con número final y en el porcentaje del umbral o más. La marca evita repetirlo; `InvoiceStampService` la borra al cambiar la vigencia o el número final. El resultado de la tarea suma `invoice_stamps` al log |
| Frontend | Timbrados: columnas "Último usado" y "Disponibles"; "Vence en N días" bajo la vigencia y "N % usado" bajo los disponibles, con las marcas "Por vencer" y "Por agotarse"; "Número final" en el alta y la edición. Configuración del taller: sección "Avisos de timbrado". Bandeja: el tipo nuevo |
| Hallazgos de la revisión | La tabla de timbrados con columnas propias para el % de uso y el vencimiento no entraba en el ancho de la pantalla (quedaban cortados la marca de vencimiento, el estado y la edición): pasaron a una segunda línea de las columnas existentes. Además, quitar el control de timbrado inactivo no hacía fallar ningún test porque la tarea ya recorre solo los activos; el test comprueba ahora la marca en la API |
| Tests | `InvoiceStampUsageTest` (8): datos de uso de un rango que no empieza en 1 y sin número final; validaciones del número final; la emisión que se corta; el aviso de vencimiento una vez al administrador y al cajero (no a la recepcionista) y otra vez tras cambiar la vigencia; el aviso de uso desde el umbral, no en un inactivo, y habilitado de nuevo al cambiar el número final; los umbrales configurables; la migración. Quitar cada una de las diez protecciones hace fallar su test. En MySQL 8.4.3 local, con `InvoiceIssueTest`, en bases temporales borradas al terminar. Vitest de la tabla, la edición y los umbrales |
| Navegador | Revisión (SQLite) con un timbrado bajo los dos umbrales. Administrador: la tabla con las dos marcas, el número final en el alta y la edición, los umbrales y los dos avisos en la bandeja. Cajero: la tabla sin edición, los mismos avisos y 403 en la configuración |

### 2.165 Notas de crédito: motivo, verificación y adjuntos (FAC-03, 2026-12-16)

Quinta tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario. D-05 (tabla propia de los
adjuntos) y la [matriz de permisos](matriz-permisos.md) (SEG-01). Regla 6.28.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Confirmadas el 2026-12-16, tal como las proponía la implementación: seis tipos de motivo; adjuntos PDF, XML y también la foto del talonario (JPG, PNG o WEBP); verificar exige un adjunto vigente, se hace una vez y no se quita; con la nota verificada sus adjuntos no se agregan ni se dan de baja; una nota verificada se puede anular igual; la baja de un adjunto es lógica y conserva el archivo mientras N-3 siga abierta; el tipo de motivo es obligatorio en el registro |
| Motivo | `CreditNoteReasonCode`: `return` (Devolución), `discount` (Descuento o bonificación), `price_error` (Error de precio o cantidad), `service_not_rendered` (Servicio no prestado), `insurer_adjustment` (Ajuste con la aseguradora) y `other` (Otro). Acompaña al motivo en texto, que sigue obligatorio. Las notas anteriores quedan en `null` y no se completan |
| Datos | Migración de taller `000085`: `invoice_credit_notes.reason_code`, `verified_by` y `verified_at`; tabla `credit_note_documents` (nota, nombre original, ruta interna única, MIME, tamaño, `sha256`, notas, quién subió, baja lógica con quién y motivo). `000086`: los permisos `invoice-credit-notes.verify` y `credit-note-documents.destroy` al `administrador`, y `credit-note-documents.store` y `.download` al administrador y al cajero, en los talleres existentes (`down()` los quita); también en `RolesAndPermissionsSeeder` |
| Verificación | `POST invoices/{i}/credit-notes/{c}/verify`. Solo una nota `registered` y sin verificar (`CREDIT_NOTE_NOT_VERIFIABLE`, 422) con al menos un adjunto vigente (`CREDIT_NOTE_DOCUMENT_REQUIRED`, 422). Bloquea la nota, como las altas y bajas de adjuntos: una baja simultánea no deja una nota verificada sin adjuntos. El modelo admite fijar la verificación una sola vez; lo demás sigue inmutable (`CREDIT_NOTE_IMMUTABLE`) |
| Adjuntos | `…/credit-notes/{c}/documents` (`POST`, multipart), `…/{d}/download` y `DELETE …/{d}` con motivo, con `scopeBindings`: un adjunto de otra nota o dado de baja responde 404. `CreditNoteDocumentService` usa `SecureFileStorage` (FAC-04): disco `tenant_private`, carpeta `credit-notes/{id}`, nombre UUID, descarga auditada (`downloaded`, archivo faltante `CREDIT_NOTE_DOCUMENT_FILE_MISSING`, 404). Validación como los documentos de siniestros (6.24): extensión y contenido real que coincidan, hasta 10 MB, imágenes re-codificadas (C1) y PDF y XML por el antivirus (C2). El XML se guarda y se descarga, nunca se interpreta; necesita la declaración `<?xml …?>`. Con la nota anulada o verificada, agregar o dar de baja responde `CREDIT_NOTE_DOCUMENTS_LOCKED` (422) |
| API | Solo campos nuevos en `InvoiceCreditNoteResource`: `reason_code` (`{ value, label }` o `null`), `verified_at`, `verified_by` y `documents[]` (metadatos, nunca la ruta ni una URL). El cambio de contrato es `reason_code` obligatorio en `POST …/credit-notes` |
| Frontend | En la tarjeta de notas de crédito del detalle de la factura: "Tipo de motivo" en el registro y como prefijo del motivo; las marcas "Verificada" y "Sin verificar"; el botón "Verificar" (deshabilitado sin adjunto) con su confirmación; la lista de adjuntos con descarga y baja con motivo, y "Adjuntar documento". Cada botón, según el permiso y el estado de la nota |
| Tests | `CreditNoteDocumentTest` (12, nuevo): tipo de motivo obligatorio y su etiqueta; guardado privado y listado en la nota; XML e imágenes; archivos peligrosos o con extensión que no coincide; antivirus solo en PDF y XML; descarga auditada; baja que conserva el archivo; adjuntos de otra nota; la verificación con y sin adjunto y el bloqueo posterior; nota anulada; permisos por rol; migraciones en talleres existentes. `CreditNoteTest`, `IssuerSnapshotTest`, `AllocationInvoiceTest` y `OperationApprovalTest` envían el tipo de motivo. Vitest: `CreditNotes.test.tsx` (5, nuevo) y `creditNotes.test.ts` |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `CreditNoteDocumentTest` y `CreditNoteTest` en verde (20, 747 aserciones). También la vuelta atrás, que ningún test cubre: `migrate:rollback --step=2` quita la tabla, las tres columnas, la llave foránea de `verified_by` y los 4 permisos con sus asignaciones; migrar otra vez los asigna a los roles existentes según la matriz y crea el índice único de `path` |
| Navegador | Revisión (SQLite). Cajero: registra con tipo de motivo, adjunta un PDF con notas y lo descarga; no ve "Verificar", la baja ni "Anular". Administrador: registra, sube un PDF y un XML, descarga el XML, lo da de baja con motivo y verifica; después la nota muestra "Verificada" con su fecha y usuario, y sin "Adjuntar" ni baja. En la base: el XML dado de baja conserva su archivo y cada descarga dejó su registro `downloaded` |
| Fuera de alcance | El borrado físico de adjuntos espera N-3. La nota de crédito no tiene historial propio (FAC-06) |

### 2.166 Historial de la factura (FAC-06, 2026-12-16)

Sexta tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. Permiso según la
[matriz de permisos](matriz-permisos.md) (SEG-01). Regla 6.19.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Con el plan, las cinco recomendaciones: el historial reúne la factura y todo lo que cuelga de ella en una sola línea de tiempo (P-1); un resumen en español armado por el backend más los campos cambiados con nombre en español, sin IP ni navegador (P-2); la nota de crédito no tiene historial propio: va dentro del de su factura (P-3); paginado, 25 por página y lo más reciente primero (P-4); una tarjeta al final del detalle de la factura, no una pestaña (P-5) |
| Datos | Sin tablas nuevas: lee `audit_logs`. Migración de taller `000087`: el permiso `invoices.history`, dado al administrador y al cajero de los talleres existentes (`down()` lo quita); también en `RolesAndPermissionsSeeder` |
| API | `GET invoices/{invoice}/history` (`InvoiceHistoryController`, `InvoiceHistoryService`). Junta los registros de la factura, sus líneas, pagos, notas de crédito con sus líneas y adjuntos (también los dados de baja y las descargas), retenciones y solicitudes de autorización (SEG-04) sobre la factura o sobre cualquiera de esos documentos, por `(auditable_type, auditable_id)`, que tiene índice. Cada registro: `event`, `subject` (`type`, `id`, `label`), `summary`, `changes` (solo en las modificaciones), `user` y `created_at`. Sin cambios en los contratos existentes |
| Resúmenes | Por tipo y evento: "Factura creada como borrador", "Factura emitida con el número …", "Pago registrado: Gs. … en efectivo, recibo …", "Pago anulado: <motivo>", "Nota de crédito … registrada por Gs. …", "… verificada", "Adjunto … subido / descargado / dado de baja", "Retención de IVA registrada …", "Autorización solicitada para anular … : <motivo>", "Solicitud de autorización aprobada / rechazada / retirada". Los campos cambiados salen con su nombre en español y sus valores formateados (guaraníes, fechas, estados y otros enums con su etiqueta); se ocultan los identificadores internos, quién lo hizo (ya va en `user`), la copia del emisor, la ruta y el hash del archivo |
| Frontend | Tarjeta "Historial" al final del detalle de la factura, solo con el permiso. Se pide recién al abrirla ("Ver historial") y usa la paginación común. Cada registro: resumen, fecha y usuario ("Sistema" si no hay), el documento y los cambios como "Campo: antes → después" |
| Hallazgo de la revisión | Las facturas de los datos de ejemplo muestran "Sin registros": `DatabaseSeeder` usa `WithoutModelEvents`, así que la siembra no audita. No es un error del historial; quedó anotado en la regla 6.19. Para revisarlo se generaron movimientos desde la interfaz |
| Tests | `InvoiceHistoryTest` (6): qué entra (factura, línea, pago y su anulación, nota con línea, adjunto, descarga y verificación, retención) y que no se cuela otra factura; que no salgan IP, navegador ni la ruta del archivo; los campos en español; paginación y orden, con `page` inválida en 422; la solicitud de anulación y su aprobación con el usuario de cada una; permisos por rol (cajero sí; recepcionista, jefe de taller, depósito y mecánico 403; factura inexistente 404); la migración. Quitar el filtro por factura de los pagos hace fallar su test. Vitest: `InvoiceHistory.test.tsx` (4) |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `InvoiceHistoryTest` en verde (6, 242 aserciones); `migrate:rollback --step=1` quita el permiso y migrar otra vez se lo da al administrador y al cajero |
| Navegador | Revisión (SQLite). Cajero: registra una nota, adjunta un PDF y ve su historial (3 registros). Administrador: verifica la nota y ve 4 registros, con "Verificada el: — → …". Recepcionista: ve la factura sin la tarjeta. La segunda página no se vio en el navegador (la factura tenía menos de 25 registros): la cubren el test del backend y el de Vitest |
| Fuera de alcance | La descarga del PDF de la factura no se audita, así que no aparece. Otros documentos (presupuestos, OT, compras) no tienen historial propio |

### 2.167 Movimientos financieros del cliente (FAC-07, 2026-12-16)

Séptima tarea de la Fase 1 de la línea FCS (historial 2.147), autorizada por el usuario con su plan. Es la base del estado
de cuenta del cliente (COB-05) y de la aseguradora (ASE-01).

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Con el plan, las cinco recomendaciones: un documento anulado queda con su movimiento original y suma un contramovimiento en la fecha de la anulación, para que un período ya consultado no cambie (P-1); cada movimiento va con la fecha del documento (emisión de la factura y de la nota, fecha del pago y de la retención), no con la del registro (P-2); solo la capa de consulta y sus tests: el endpoint, la pantalla, el PDF y el CSV son COB-05, con su permiso `clients.statement` (P-3); en `app/Services`, sin subcarpeta, como FAC-04 y FAC-05 (P-4); con fecha de inicio, lo anterior se resume en un saldo anterior (P-5) |
| Diseño | `FinancialLedgerQuery::forClient(Client, ?desde, ?hasta)`, de solo lectura: lee facturas emitidas o anuladas, pagos, notas de crédito y retenciones; no guarda movimientos ni arma una contabilidad paralela (plan FCS, principio 2). Devuelve `opening_balance`, `movements` (fecha, tipo, documento, factura, descripción en español, debe, haber y saldo acumulado), `total_debit`, `total_credit` y `closing_balance`. Montos con IVA, en guaraníes, como `Invoice::balance()`; los borradores no cuentan. Una aseguradora se consulta por su cliente (`insurers.client_id`) |
| Orden | Por fecha; en el mismo día, primero las facturas, después notas, retenciones y pagos, y al final las anulaciones; dentro del mismo tipo, por orden de alta |
| Datos y contrato | Sin migraciones, permisos, rutas ni cambios en los contratos existentes |
| Tests | `FinancialLedgerQueryTest` (4): el saldo a hoy cuadra con la suma de `balance()` de las facturas emitidas del cliente (contado y crédito, pago y nota anulados, nota vigente, retención, factura anulada), sin borradores ni movimientos de otro cliente y sin escribir en la base; un período con su saldo anterior y las fechas de los documentos (una anulación posterior queda afuera y aparece en el período siguiente); una aseguradora; un cliente sin documentos. Quitar el contramovimiento de los pagos anulados o el filtro por cliente hace fallar los tests |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `FinancialLedgerQueryTest` en verde (4, 215 aserciones) |
| Navegador | Sin revisión: la entrega no tiene pantalla |
| Fuera de alcance | Saldos a favor y anticipos (2B, sujetos a C-1 y C-2): cuando existan entrarán como movimientos propios |

### 2.168 Establecimientos con dirección propia (FAC-08, 2026-12-16)

Octava y última tarea de la Fase 1 de la línea FCS (historial 2.147). Cumple N-2.3 (historial 2.160): la factura emitida
desde un establecimiento distinto de la casa matriz muestra su dirección. [Diseño](diseno-fac-08.md) aprobado por el
usuario el 2026-12-16 con las seis propuestas. Regla 6.10.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Con el diseño: tabla `establishments` propia, enlazada al timbrado por el código (P-1); la casa matriz no se registra (P-2); la copia suma la ciudad, `establishment_city` (P-3); los permisos de los timbrados, sin permisos nuevos (P-4); una tarjeta en la pantalla de timbrados (P-5); código fijo, el resto editable y sin baja (P-6) |
| Datos | Migración de taller `000088`: `establishments` (`code` char(3) único, `name`, `address`, `city`). Modelo `Establishment` con `Auditable`; relación `InvoiceStamp::establishmentRecord` por código (la columna `establishment` ya es el código) |
| Emisión | `StampIssuer` busca el establecimiento del timbrado y lo devuelve en `FiscalAssignment::$establishment` (opcional, `null` en la casa matriz); `InvoiceService::issue` lo pasa a `IssuerSnapshot::forInvoice()`. `InvoiceService` sigue sin conocer el timbrado (FAC-05) y el orden de bloqueo no cambia (INT-05) |
| API | `GET`, `POST` y `PATCH establishments` (`EstablishmentController`, `EstablishmentService`); el `PATCH` rechaza `code` con un 422. Aditivo: `establishment_detail` en el timbrado y `establishment_city` en `issuer`. Sin `error_code` nuevos |
| PDF | Con dirección en la copia, la línea "Establecimiento 002: dirección – ciudad" debajo del domicilio principal; el código sale del número. Una factura sin copia no la completa (D-06) |
| Frontend | `EstablishmentsCard` en `/invoice-stamps`: lista, alta y edición según `invoice-stamps.store` y `.update`; la tabla de timbrados muestra el nombre del establecimiento. Etiqueta "Establecimiento" en la auditoría |
| Tests | `EstablishmentTest` (6): alta, lista y edición auditada; código único, de 3 dígitos y fijo, y dirección obligatoria; el cajero solo lista y los otros cuatro roles reciben 403; la factura de un establecimiento registrado copia dirección y ciudad, el PDF las muestra y editar después no las cambia; la casa matriz sin dirección propia; el timbrado con su establecimiento. `IssuerSnapshotTest` con la clave nueva. Quitar la búsqueda del establecimiento al emitir o el rechazo del código en la edición hace fallar su test. Vitest de la tarjeta (4) y de la pantalla de timbrados |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `EstablishmentTest` e `IssuerSnapshotTest` en verde (13, 328 aserciones), con la migración nueva |
| Navegador | Revisión (SQLite) con el administrador (alta y edición del establecimiento 002, timbrado 002, emisión de la factura `002-001-0000001` y su PDF con la línea del establecimiento), el cajero (lista sin botones; 403 en la API al registrar y editar) y la recepcionista (403 en la pantalla) |
| Fuera de alcance | Datos por punto de expedición, tipo de timbrado y SIFEN (N-4), la dirección en la nota de crédito (N-2.5) y completar las facturas anteriores (D-06) |

### 2.169 Decisiones de caja para la Fase 2A (D-07a a D-07d y D-16, 2026-12-16)

Al iniciar la Fase 2A de la línea FCS (historial 2.147), el usuario resolvió las cinco decisiones que la bloqueaban,
todas según la propuesta. Con ellas se escribió el [diseño de COB-01 a COB-04](diseno-cob-caja.md), propuesto y pendiente
de aprobación. Corrige el roadmap, que con FAC-08 había dado la Fase 2A por desbloqueada sin estas decisiones.

| Decisión | Resolución | Motivo |
|---|---|---|
| D-07a | Exigir una sesión abierta para cobrar en efectivo es un ajuste del taller, apagado al principio. Apagado, el cobro va a la sesión abierta si la hay y, si no, queda fuera de caja; encendido, el efectivo sin sesión se rechaza | Exigir caja desde el primer día podía trabar el cobro del piloto (riesgo del plan) |
| D-07b | Los cheques no entran en el arqueo: el cierre los lista aparte, sin conteo ni diferencia | El cheque no es efectivo; se comprueba contra la lista |
| D-07c | Un usuario autorizado en varias cajas abiertas elige la caja en cada cobro; con una sola, se usa esa sin preguntar | Explícito y sin estado guardado ("caja activa") que pueda quedar desactualizado |
| D-07d | Una sesión cerrada no se reabre; los errores se corrigen con movimientos o anulaciones en una sesión abierta | La sesión cerrada es inmutable, como los documentos emitidos |
| D-16 | Sin tolerancia: toda diferencia de caja se justifica. La aprobación de otro usuario se regula con la política de SEG-04 `cash_session_difference` y su monto mínimo | Reutiliza la autorización adicional existente en lugar de un ajuste nuevo |

### 2.170 Cajas y usuarios autorizados (COB-01, 2026-12-16)

Primera tarea de la Fase 2A de la línea FCS. El usuario aprobó el 2026-12-16 el [diseño de COB-01 a
COB-04](diseno-cob-caja.md) con las cinco propuestas, y con él esta entrega. Regla 6.41.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | Con el diseño: COB-01 sola y después COB-02 a COB-04 juntas (P-1); la sesión espera la aprobación del cierre con diferencia en `closing`, sin operaciones (P-2); saldo inicial libre, sugerido con el último contado (P-3); un movimiento manual no se anula después del cierre (P-4); el ajuste de D-07a vale para todo el efectivo, cobros y pagos a proveedores (P-5) |
| Datos | Migración de taller `000089`: `cash_registers` (`name` único, `is_active`) y `cash_register_user` (par único, borrado en cascada). Modelo `CashRegister` con `Auditable` y `authorizes(User)` |
| Permisos | Migración `000090`: `cash-registers.index` y `.show` (administrador y cajero), `.store`, `.update` y `.destroy` (administrador), según la matriz. También en `RolesAndPermissionsSeeder` para los talleres nuevos |
| API | `GET`, `POST`, `GET {id}`, `PATCH` y `DELETE cash-registers` (`CashRegisterController`, `CashRegisterService`). `user_ids` reemplaza la lista de autorizados; el cambio se audita en la caja (`updated` con `users` antes y después), sin un evento nuevo. Sin `error_code` nuevos en esta entrega |
| Frontend | Pantalla `/cash-registers` ("Cajas", menú Caja): lista con estado y autorizados; alta, edición (nombre, activa y autorizados con casillas) y baja según el permiso; el cajero solo consulta. Etiqueta "Caja" en la auditoría |
| Pendiente | Con COB-02: no desactivar con una sesión abierta, no eliminar con sesiones y mostrar la sesión abierta |
| Tests | `CashRegisterTest` (6): alta, lista y detalle; la edición reemplaza los autorizados y se audita; validaciones; baja; el cajero solo consulta y los otros cuatro roles reciben 403; la migración de permisos en un taller existente. Quitar la auditoría de los autorizados o el permiso del cajero en la migración hace fallar su test. Vitest de la pantalla (4) |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `CashRegisterTest` en verde (6, 77 aserciones), con las migraciones nuevas |
| Navegador | Revisión (SQLite) con el administrador (alta de "Caja mostrador" con una cajera autorizada, edición con un autorizado más y desactivación, alta y baja de otra caja, auditoría), la cajera (lista sin botones, ítem "Cajas" en el menú) y la recepcionista (403 y sin el ítem) |

### 2.171 Sesiones de caja, operaciones y cierre con arqueo (COB-02 a COB-04, 2026-12-16)

Segunda entrega de la Fase 2A, con las tres tareas juntas (P-1), según el [diseño](diseno-cob-caja.md). El usuario aprobó
el plan el 2026-12-16, con tres decisiones nuevas según la propuesta. Regla 6.41.

| Tema | Decisión |
|---|---|
| Decisiones del usuario | P-6: anular un pago cuya sesión está en `closing` → `409 CASH_SESSION_NOT_OPEN` (la sesión espera su cierre y no admite cambios). P-7: una anulación con SEG-04 guarda la sesión resuelta al pedirla; si al aprobar ya no está abierta, 409 y la solicitud sigue pendiente (se retira y se vuelve a pedir). P-8: un cobro en efectivo con `payment_date` pasada se acepta; la sesión se toma por el momento del registro |
| Datos | Migraciones de taller `000091` (`cash_sessions`, con `open_register_id` único: el id de la caja mientras no cierra, `null` al cerrar; así la base admite una sola sesión sin cerrar por caja), `000092` (`cash_movements`), `000093` (`cash_session_id` y `cancel_cash_session_id` en `payments` y `supplier_payments`; `cash_session_id` en `operation_approvals`) |
| Permisos | Migración `000094`: `cash-sessions.index`, `.show`, `.open`, `.close` y `cash-movements.store` (administrador y cajero); `cash-movements.cancel` y `cash-sessions.approve-difference` (administrador), según la matriz. También en `RolesAndPermissionsSeeder` |
| Inmutabilidad | Sesión cerrada sin cambios ni baja, y movimiento sin cambios salvo su anulación, protegidos en el modelo además del servicio |
| Ajuste D-07a | `cash_session_required` en los datos del taller (booleano, apagado por defecto, `config/cash.php`); `GET cash-sessions/current` lo informa en `meta.session_required` para el aviso del formulario |
| SEG-04 | `cash_session_difference` pasa a disponible: monto = la diferencia en valor absoluto, fecha = la apertura. Aprobar cierra; rechazar o retirar vuelve a `open` y borra el conteo. Los avisos y la bandeja dicen "cerrar con diferencia" en lugar de "anular" |
| Concurrencia (cambia la regla 20 del diseño) | El diseño ordenaba caja → sesión → documento → pago. Con `billing_concurrency.php` en MySQL, el escenario de pagos simultáneos sobrepagó la factura: leer la sesión antes de bloquear la factura fija la instantánea de REPEATABLE READ, y la lectura posterior ve el saldo viejo. Orden final: documento (con la primera consulta de la transacción) → pago → sesión → serie de recibos; abrir bloquea la caja |
| Pruebas de concurrencia | Escenarios nuevos `apertura` (8 procesos abren la misma caja: una sesión, el resto 409) y `cierre` (cobros contra el cierre: los que entran antes suman al esperado, el resto 409). Sin el bloqueo de la sesión, `cierre` falla (4 cierres y un esperado que no suma los cobros) |
| Frontend | Pantalla `/cash-sessions` ("Sesiones de caja", menú Caja): mis cajas abiertas con "Movimiento" y "Cerrar caja", historial con filtros y detalle con el esperado y su desglose, los totales por medio, los cheques y los movimientos (anular, solo administrador). Apertura con el fondo sugerido (P-3); cierre con la diferencia de referencia y la justificación. Selector de caja (`CashSessionPicker`) en el cobro, el pago a proveedor y sus anulaciones; caja del pago en su detalle; sesión actual en `/cash-registers`; interruptor del ajuste en los datos del taller; textos del cierre en la bandeja de aprobaciones |
| Fuera de alcance | Lo del diseño (sección 8): COB-05, COB-06, Fase 2B, conciliación y asignar a una sesión los pagos anteriores |
| Tests | `CashSessionTest` (8) y `CashOperationsTest` (4), nuevos; `OperationApprovalTest` cuenta la operación nueva y `CancellationTraceTest` suma `cash_movements` a las tablas con traza de anulación. Quitar la comprobación de autorizado, la regla P-6 o, a la vez, la comprobación de sesión abierta y el índice único hace fallar algún test. Vitest: `CashSessionForms.test.tsx` (4, selector de caja y cierre) y el interruptor del ajuste en `WorkshopSettingsCard` |
| MySQL | En MySQL 8.4.3 local, en bases temporales borradas al terminar: `tests/Feature/Cash` y `CancellationTraceTest` en verde (20, 492 aserciones) y `billing_concurrency.php` en verde en todos los escenarios (8 procesos) |
| Navegador | Revisión (SQLite) con la cajera (apertura, cobro en efectivo con vuelto, retiro, detalle con el esperado de 130.000 y cierre sin diferencia), el administrador (fondo sugerido, dos cajas abiertas con el selector obligatorio, anulación en la sesión del pago, cierre con faltante pendiente de aprobación y el ajuste), un segundo administrador (aprueba el cierre) y la recepcionista (403 y sin ítems de caja). Con el ajuste encendido, la cajera cobra en la caja que abrió el administrador, porque la sesión es de la caja (regla 8) |

### 2.172 Diseño del estado de cuenta y de las gestiones de cobranza (COB-05 y COB-06, 2026-12-17)

Con COB-01 a COB-04 en `main` y la CI en verde, se escribió el [diseño de COB-05 y COB-06](diseno-cob-cobranza.md), que
cierra la Fase 2A de la línea FCS (historial 2.147). El usuario lo aprobó el 2026-12-17 con las ocho preguntas de su
sección 9 respondidas según la propuesta. Solo documentación: el código llega con cada entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | COB-05 y después COB-06, cada una en su rama | El estado de cuenta se usa solo; la cobranza suma tabla, recordatorio y pantalla propios |
| P-2 Período | La pantalla propone los últimos 3 meses, con el saldo anterior, y se puede cambiar | Muestra lo reciente sin perder el saldo arrastrado (FAC-07, P-5) |
| P-3 Facturas pendientes | El estado de cuenta suma las facturas con saldo, su vencimiento y atraso, y un resumen de saldo y vencido | Responde "qué debe y desde cuándo" sin ir al reporte; usa el mismo cálculo que las cuentas por cobrar |
| P-4 Email | Sin envío desde el sistema en esta entrega: se descarga el PDF | Menor alcance; el envío puede sumarse después con los avisos al cliente |
| P-5 Promesa | El backend deriva el estado de la promesa (`pending`, `kept`, `broken`) de los pagos y retenciones vigentes entre la gestión y la fecha prometida | El cliente no duplica cálculos; una promesa incumplida aparece sola en la agenda |
| P-6 Seguimiento | Se cierra al registrar otra gestión del mismo cliente, o a mano | La gestión siguiente es la prueba de que se hizo el contacto |
| P-7 Edición | Solo notas, persona contactada, próximo contacto, responsable y el seguimiento; sin baja | Lo que pasó en el contacto no se reescribe; un error se corrige con otra gestión |
| P-8 Recordatorio | Al responsable, o a quien registró si no hay responsable, una vez por gestión | Un aviso con dueño, sin repartirlo a todos los cobradores |

### 2.173 Estado de cuenta del cliente (COB-05, 2026-12-17)

Primera entrega del [diseño de COB-05 y COB-06](diseno-cob-cobranza.md) (historial 2.172), autorizada por el usuario el
2026-12-17. Regla 6.42.

| Tema | Decisión |
|---|---|
| API | `GET clients/{client}/statement` (`ClientStatementController`, `ClientStatementRequest`), JSON o `?format=csv|pdf`. Permiso nuevo `clients.statement` para el administrador y el cajero, en el seeder y en la migración `000095` para los talleres existentes. Sin `error_code` nuevos ni cambios en los contratos existentes |
| Cálculo | `ClientStatementService::build` no calcula saldos: junta `FinancialLedgerQuery::forClient` (movimientos del período con el saldo anterior) y `ReportService::receivables` con el cliente (resumen y facturas pendientes a hoy), así que el saldo coincide con el reporte de cuentas por cobrar |
| Parámetros | El diseño los nombraba `from` y `to`; se usaron `date_from` y `date_to`, con los mismos mensajes que los reportes, para que la pantalla y la API hablen igual que el resto de los filtros por período. Sin fechas, toda la historia |
| Exportación | CSV propio (UTF-8 con BOM, `;`, coma decimal, como los reportes) y PDF `pdf.statement` sobre el layout de los comprobantes, con la leyenda "Documento informativo, sin valor fiscal". No usa `ReportExportService`: el estado de cuenta tiene encabezado del cliente, saldo anterior y totales que la exportación genérica no arma |
| Frontend | `ClientStatementCard` en la ficha del cliente (con `clients.statement`): período propuesto de 3 meses (`defaultStatementPeriod`, en fecha local), resumen a hoy, movimientos con su saldo, facturas pendientes con enlace (con `invoices.show`) y descarga CSV y PDF. El reporte de cuentas por cobrar ya enlazaba a la ficha del cliente: sin cambios |
| Tests | `ClientStatementTest` (6, 232 aserciones): el saldo y las facturas pendientes coinciden con el reporte de cuentas por cobrar; período con saldo anterior y resumen a hoy; validación del período y del formato, cliente inexistente y cliente sin documentos; CSV y PDF; permisos por rol; la migración (vuelta atrás y repetición). Vitest: `ClientStatementCard.test.tsx` (6): el período propuesto (también fin de mes y cambio de año), los parámetros sin fechas vacías, la tarjeta, los enlaces según el permiso y la descarga con el período elegido |
| Navegador | Revisión (SQLite) con el administrador y la cajera: la tarjeta con el período propuesto y sin fecha desde, las descargas, un cliente con una factura vencida hace 47 días y el cliente de una aseguradora con retenciones y una anulación. La recepcionista no ve la tarjeta y la API le responde 403. La revisión corrigió el texto del vencimiento más antiguo ("Vence el" cuando todavía no venció) y la alineación de los importes y el número de factura en el PDF |
| MySQL | Sin corrida en MySQL: la migración solo inserta el permiso, sin cambios de esquema ni consultas propias del motor |
| Fuera de alcance | COB-06 (gestiones de cobranza), el envío por email (P-4) y el estado de cuenta por aseguradora (ASE-01) |

### 2.174 Gestiones de cobranza (COB-06, 2026-12-17)

Segunda y última entrega del [diseño de COB-05 y COB-06](diseno-cob-cobranza.md) (historial 2.172), autorizada por el
usuario el 2026-12-17. Con ella se completa la Fase 2A. Regla 6.43.

| Tema | Decisión |
|---|---|
| Datos | Tabla `collection_actions` (migración `000096`), con índices por cliente y contacto, por seguimiento y fecha, y por resultado y fecha prometida. Modelo `CollectionAction` con `Auditable`; enums `CollectionChannel`, `CollectionResult`, `PromiseStatus` y `FollowUpStatus` (este último no estaba en el diseño: el estado del seguimiento también es un enum cerrado) |
| API | `GET|POST collection-actions` y `GET|PATCH collection-actions/{id}` (`CollectionActionController`, `CollectionService`). Permisos `collection-actions.index`, `.store` y `.update` para el administrador y el cajero, en el seeder y en la migración `000097`. Sin `error_code` nuevos; el `409 CLIENT_IN_USE` de la baja del cliente suma el caso de las gestiones, con el mensaje ampliado |
| Responsables | Endpoint `GET collection-actions/assignees` (permiso `.store`), que el diseño no tenía: el formulario necesita elegir el responsable y el cajero no tiene acceso a `users`. Devuelve los usuarios con `collection-actions.store`, la misma condición con que se valida `assigned_to` |
| Promesa | El estado se calcula en SQL (`promisePaidSql`) para que el filtro `promise_status` y el valor de cada fila den lo mismo: pagos y retenciones registrados del cliente, o de la factura, entre el día del contacto y la fecha prometida. Una promesa ya cubierta queda `kept` aunque la fecha no haya pasado |
| Seguimiento | El alta cierra primero los seguimientos pendientes del cliente (cada uno auditado) y después crea la gestión. La edición usa `lockForUpdate`; un seguimiento hecho rechaza cambios de fecha o responsable con un error de validación en el campo |
| Recordatorio | `CollectionService::followUpReminders`, desde `NotificationReminderService::run` (clave `collection_follow_ups` en el log del comando). Marca `reminded_at` sin auditar (es un dato técnico, como en los demás recordatorios); al cambiar la fecha se vuelve a habilitar. El saldo del aviso es la suma de `balance()` de las facturas emitidas del cliente |
| Frontend | `features/collections`: tarjeta "Gestiones de cobranza" en la ficha del cliente (con `collection-actions.index`), pantalla `/collections` "Cobranza" en el grupo Caja del menú (seguimientos hasta hoy con "Míos" o "Todos", promesas incumplidas y el listado con filtros por resultado y estado de la promesa), formularios de alta (campos de promesa solo con "Promesa de pago"; responsable solo con próximo contacto; selector de facturas emitidas del cliente con `invoices.index`) y de edición limitada. El saldo a hoy (regla 17 del diseño) se ve en la tarjeta del estado de cuenta de la misma ficha; la pantalla "Cobranza" no lo muestra. Aviso `collection_follow_up` con enlace a la ficha y etiqueta de auditoría `collection_action` |
| Tests | `CollectionActionTest` (9): validación (promesa según el resultado, factura de otro cliente o en borrador, contacto futuro, próximo contacto pasado, responsable sin permiso); cierre de seguimientos solo del mismo cliente; estado de la promesa con pagos parciales, una retención, un pago anulado, otro anterior al contacto y el alcance de la factura, y el filtro; edición limitada, seguimiento hecho y auditoría; recordatorio una vez, al responsable o a quien registró, y de nuevo con otra fecha; agenda; baja del cliente; permisos por rol con la lista de responsables; la migración. `NotificationReminderTest` suma la clave nueva del log. Vitest: `CollectionActionForms.test.tsx` (4): el cuerpo del alta, la agenda, los campos según el resultado y la edición |
| MySQL | `CollectionActionTest`, `ClientStatementTest` y `NotificationReminderTest` (22, 809 aserciones) también sobre MySQL 8.4 local, en bases temporales borradas al terminar: la consulta del estado de la promesa usa `date()` y subconsultas correlacionadas |
| Navegador | Revisión (SQLite) con el administrador y la cajera: alta con promesa y próximo contacto, la gestión anterior del cliente cerrada como "Hecho", la agenda "Míos" y "Todos", el modal de edición y marcar hecho, sin errores. La recepcionista no ve la tarjeta ni el menú y recibe 403 en `/collections` |
| Fuera de alcance | La cobranza por aseguradora (ASE-02), gestiones automáticas a partir de los avisos por email y el saldo en la pantalla "Cobranza" |

### 2.175 Valores únicos en los datos de los tests (2026-12-17)

La corrida de la CI sobre `main` después del merge de COB-06 (`50058516018`) falló en `backend-tests-mysql`:
`FinancialLedgerQueryTest` creó dos clientes con el mismo email (`qa-762849@example.com`, índice único
`clients_email_unique`). El mismo código había pasado en la corrida del pull request. Volver a correr el job, a pedido del
usuario, fue la salida inmediata; la causa se corrigió aparte.

| Tema | Decisión |
|---|---|
| Causa | Los helpers de los tests armaban columnas únicas con `random_int`: el email y el documento del cliente en `WorkOrderPartsTestCase`, el documento en `ClaimTestCase` y en los tests de `Tenancy`, el RUC `8009`/`8001` más 4 cifras (solo 9000 valores) de aseguradoras y empresas, y el número de las notas de crédito. Un test que crea varios clientes puede sacar dos veces el mismo valor |
| Arreglo | `Tests\TestCase::uniqueDigits($digits)`: un contador de la corrida con la cantidad de cifras pedida, distinto en cada llamada. Reemplaza esos sorteos en 12 archivos; solo cambian los tests |
| Sin cambios | Los teléfonos (no son únicos), los emails con `Str::random` (36⁸ valores o más), los números de referencia y de certificado, y `claim_number` (no es único) |

### 2.176 Diseño de los presupuestos complementarios (SIN-01, 2026-12-17)

Con la Fase 2A completa y la CI de `main` en verde, se empezó la Fase 4 de la línea FCS (historial 2.147), la única sin
bloqueo, con el [diseño de SIN-01](diseno-sin-01.md). El usuario lo aprobó el 2026-12-17 con las ocho preguntas de su
sección 9 respondidas según la propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | Todo SIN-01 en una entrega y una rama | Tipo, envío y daño del diagnóstico son columnas del mismo presupuesto y se muestran en las mismas pantallas |
| P-2 Padre | Solo un presupuesto inicial aprobado de la misma recepción | El complementario cubre lo que excede lo ya aprobado (P5 y P7 de la especificación de aseguradoras) |
| P-3 Niveles | Un solo nivel: todos los complementarios cuelgan del inicial | Reportes y resumen del siniestro sin cadenas |
| P-4 Alcance | Cualquier recepción, con o sin siniestro | El trabajo adicional también se documenta para un cliente particular |
| P-5 Envío a la aseguradora | A mano, con fecha y medio opcional, con el presupuesto enviado o aprobado; corregible hasta la primera autorización; no bloquea nada | El envío al cliente y a la aseguradora son momentos distintos; la fecha alimenta el tiempo de autorización de ASE-03 |
| P-6 Daño del diagnóstico | El presupuesto señala los ítems de diagnóstico que lo motivan, y se ven sus fotos | Vincula la evidencia sin copiar fotos ni atar cada línea a un ítem |
| P-7 Datos existentes | Quedan "inicial", sin padre ni fecha de envío ("sin dato") | No se infiere un vínculo que nadie registró |
| P-8 Cambios | Tipo, padre e ítems de diagnóstico solo en borrador | Igual que el resto del presupuesto: lo enviado no cambia |

### 2.177 Presupuestos complementarios (SIN-01, 2026-12-17)

Implementación del [diseño de SIN-01](diseno-sin-01.md) (historial 2.176), autorizada por el usuario el 2026-12-17. Primera
tarea de la Fase 4 de la línea FCS. Regla 6.44.

| Tema | Decisión |
|---|---|
| Datos | Migración `000098`: `budgets.kind` (`initial` por defecto), `parent_budget_id` (`restrictOnDelete`), `insurer_sent_at` (fecha), `insurer_sent_channel` e `insurer_sent_by`, y la tabla `budget_diagnostic_item` (en cascada con los dos lados). Enum `BudgetKind`. El medio del envío usa `ClientDecisionChannel`, como el de la autorización |
| Padre | `BudgetService::ensureValidParent`: inicial, aprobado, de la misma recepción y distinto del propio presupuesto. `BUDGET_PARENT_INVALID` con el motivo en `message` |
| Daño del diagnóstico | Se reemplaza la lista entera en cada alta o edición del borrador. La pantalla muestra las fotos de cada ítem con `GET diagnostic-items/{id}/photos` (permiso `diagnostic-item-photos.index`): el presupuesto solo trae `photos_count`, como decía el diseño |
| Envío a la aseguradora | `PUT budgets/{id}/insurer-sent` con `insurer-authorizations.store`. Corrección bloqueada cuando ya hay fecha y una autorización; sin fecha previa se admite después de la autorización, con una fecha no posterior a la primera `decided_at` (regla 11) |
| Pantallas | Alta del presupuesto con "Tipo" (solo si hay iniciales aprobados) y el daño del diagnóstico (con permiso de diagnósticos); la edición del borrador (antes solo notas) suma los dos campos. Detalle con el tipo, el inicial o los complementarios, la tarjeta "Daño del diagnóstico" y el envío a la aseguradora. Listado con la insignia "Complementario" y el filtro por tipo. Resumen del siniestro con los complementarios debajo de su inicial y la fecha de envío ("sin dato") |
| Revisión en navegador | Sobre una base SQLite temporal: el administrador creó un complementario de BUD-000027 con el daño del diagnóstico (con sus 2 fotos), lo envió y registró el envío a la aseguradora; vio el inicial con su complementario, el listado filtrado y el resumen del siniestro. La recepcionista y el jefe de taller corrigieron el envío; el cajero lo ve sin el botón y sin las fotos (no tiene `diagnostic-item-photos.index`). Sin problemas |
| Tests | `BudgetSupplementTest` (9): alta y detalle, presupuestos sin padre, padres inválidos, cambios solo en borrador, ítems de diagnóstico, envío (condiciones, fechas, corrección y autorización previa), resumen del siniestro y permisos por rol. Vitest: `BudgetLinks.test.tsx` (5) y `groupSupplements` (2) |

### 2.178 Diseño de las etapas del siniestro (SIN-02, 2026-12-17)

Con SIN-01 en `main` y la CI en verde (`44a0f31`), se escribió el [diseño de SIN-02](diseno-sin-02.md), que aplica la
decisión D-12 del plan (etapas registradas a mano, con sugerencias y cierre automático). El usuario lo aprobó el 2026-12-17
con las nueve preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | Todo SIN-02 en una entrega y una rama | Etapas, sugerencia y tablero leen los mismos datos |
| P-2 Catálogo | Ocho etapas fijas en el código: inspección, presupuesto, autorización de la aseguradora, aceptación del dueño, espera de repuestos, reparación, facturación y entrega, y otra (con notas) | La sugerencia y los reportes necesitan valores conocidos; un ABM no hace falta todavía |
| P-3 Sugerencia | Derivada de presupuestos, autorización, OT e inspección; solo se marca la diferencia | D-12: la etapa la decide una persona |
| P-4 Reapertura | Al anular la entrega se reabre la etapa que se cerró con ella | El siniestro vuelve a donde estaba |
| P-5 Edición | Solo la etapa abierta: responsable, notas, a quién se espera, próximo seguimiento y documentos; etapa e inicio fijos; las cerradas no cambian | Las duraciones registradas no se reescriben; un error se corrige con la etapa correcta |
| P-6 Documentos | Se eligen entre los documentos del siniestro | Un solo lugar para los archivos (M4), sin otra subida |
| P-7 Existentes | Los siniestros abiertos quedan "Sin etapa", con la sugerencia | No se inventa una fecha de inicio |
| P-8 Tablero | Columnas por etapa, con "Míos" o "Todos", aseguradora y atrasados | Muestra la carga de trabajo y lo vencido de un vistazo |
| P-9 Recordatorio | Sin aviso en la bandeja en esta entrega | Menor alcance; el tablero muestra los atrasados |

### 2.179 Etapas del siniestro (SIN-02, 2026-12-17)

Implementación del [diseño de SIN-02](diseno-sin-02.md) (historial 2.178), autorizada por el usuario el 2026-12-17. Segunda
tarea de la Fase 4 de la línea FCS. Regla 6.45.

| Tema | Decisión |
|---|---|
| Datos | Migración `000099`: `claim_stage_events` (etapa, inicio, fin, motivo de cierre, responsable, a quién se espera, próximo seguimiento, notas, quién la abrió y quién la cerró) y `claim_stage_event_documents` (documentos del siniestro, `restrictOnDelete`). Migración `000100`: los permisos `claim-stages.*` en los talleres existentes, según la matriz. Enums `ClaimStage`, `ClaimStageEndReason` y `ClaimStageWaitingOn` |
| Una abierta por siniestro | Se controla en `ClaimStageService` con el siniestro bloqueado (`lockForUpdate`), no con un índice único |
| Cierre automático | `ClaimStageEvent::closeOpenFor` desde `ClaimStatusService` (entrega y cancelación de la recepción) y `ClaimService::cancel`. La reapertura al anular la entrega solo vuelve a abrir la última etapa si se cerró con `claim_closed` |
| Rutas anidadas | La relación del siniestro se llama `stages()` (y no `stageEvents()`): la ruta `claims/{claim}/stages/{stage}` resuelve la etapa dentro del siniestro con esa relación |
| Contrato | Aditivo: `current_stage` en el listado y el detalle del siniestro, cargado solo con `claim-stages.index` (trait `CurrentStageField`). Duración en días (`days`) y atraso calculados por la API |
| Pantallas | Ficha del siniestro: tarjeta "Etapa" (etapa abierta, sugerencia con "Registrar la sugerida", "Cambiar etapa", "Editar", "Cerrar etapa" e historial). Listado: columna "Etapa" y botón "Tablero". Pantalla `/claims/board` ("Tablero de siniestros" en el menú) con columnas por etapa y filtros Todos/Míos, aseguradora y atrasados |
| Revisión en navegador | Sobre una base SQLite temporal: el administrador registró "Inspección del perito" con un documento; la recepcionista editó notas y seguimiento; el jefe de taller vio el error de "Otra" sin notas, la registró con notas y la cerró a mano, y vio la sugerencia "Facturación y entrega"; el cajero vio ficha, listado y tablero sin acciones; el mecánico, 403 en el tablero y sin el ítem del menú. Detalles menores sin corregir: la ayuda de las notas de "Otra" se repite junto al error, y el tablero muestra también las columnas vacías |
| Tests | `ClaimStageTest` (10): alta y cierre de la anterior, validaciones, edición limitada, cierre manual, cierre automático y reapertura, sugerencia (con un complementario durante la reparación y con OT terminadas), tablero con filtros y permisos por rol. Sobre MySQL 8.4.3, en bases temporales: `ClaimStageTest` y `BudgetSupplementTest` (19). Vitest: `ClaimStages.test.tsx` (6). No se probó la vuelta atrás de las migraciones `000099` y `000100` |

### 2.180 Diseño de la vigencia, los motivos de rechazo y los requisitos de las aseguradoras (SIN-03, 2026-12-17)

Con SIN-02 en `main` y la CI en verde (`c320040`), se escribió el [diseño de SIN-03](diseno-sin-03.md), que aplica la
decisión D-11 del plan (requisitos de las aseguradoras solo informativos). El usuario lo aprobó el 2026-12-17 con las once
preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Vencida | Solo se señala (insignia, alerta del resumen y marcador del tablero); crear la OT sigue permitido | El plan pide autorizaciones más completas sin bloqueos nuevos; la confirmación con la aseguradora la hace una persona |
| P-2 Corrección | La vigencia se informa al registrar y no se edita; para extenderla, una versión nueva | La autorización sigue siendo inmutable (M6); una versión que no sube importes no pide evidencia |
| P-3 Plazo habitual | Opcional en la ficha de la aseguradora (1 a 365 días); propone la fecha en el formulario | Evita cargar la misma fecha a mano; la API no la completa sola |
| P-4 Hasta cuándo | La marca se muestra mientras ninguna OT del presupuesto empezó | Con el trabajo en curso, la vigencia ya cumplió su función |
| P-5 Motivos | Ocho motivos fijos en el código, con "Otro" y notas obligatorias | ASE-03 y SIN-04 necesitan valores conocidos; un ABM no hace falta todavía |
| P-6 Obligatorio | En las líneas no cubiertas y parciales de las autorizaciones nuevas; las anteriores quedan sin motivo | Sin el motivo no se puede analizar después; no se inventa en las existentes |
| P-7 Requisitos | Lista de control por siniestro: cumplido, no corresponde o pendiente, con notas y documento opcional | D-11: informa lo que falta sin bloquear |
| P-8 Avisos | Sin aviso en la bandeja en esta entrega | Menor alcance; el presupuesto, el siniestro y el tablero lo muestran |
| P-9 Quién marca | Con `claims.update` (administrador, recepcionista y jefe de taller) | No hace falta un permiso nuevo; el cajero consulta |
| P-10 Estado | Siniestro abierto o cerrado; cancelado no (`CLAIM_REQUIREMENT_CLAIM_CANCELLED`) | Los requisitos de facturación suelen cumplirse después de la entrega |
| P-11 Entregas | Todo SIN-03 en una entrega y una rama | Vigencia, motivos y requisitos tocan las mismas pantallas |

### 2.181 Vigencia de la autorización, motivos de rechazo y requisitos de las aseguradoras (SIN-03, 2026-12-17)

Implementación del [diseño de SIN-03](diseno-sin-03.md) (historial 2.180), autorizada por el usuario el 2026-12-17. Tercera
tarea de la Fase 4 de la línea FCS. Regla 6.46.

| Tema | Decisión |
|---|---|
| Datos | Migración `000101`: `valid_until` en la autorización, `rejection_reason` en sus líneas, `authorization_validity_days` en la aseguradora y las tablas `insurer_requirements` y `claim_requirement_checks` (única por siniestro y requisito; documento opcional). Migración `000102`: los permisos `insurer-requirements.*` en los talleres existentes. Enums `InsurerRejectionReason` (8 motivos) y `ClaimRequirementStatus` |
| Vencimiento | Lo calcula la API (`InsurerAuthorization::expiryMatters`, `isExpired`, `expiresSoon`, `daysToExpiry`) con la fecha del taller: solo cuenta en la versión vigente, con fecha y sin OT del presupuesto empezada. "Vence pronto" es a 7 días o menos. Contrato aditivo: `valid_until`, `is_expired`, `expires_soon` y `days_to_expiry` en la autorización y en el presupuesto |
| Motivo | Obligatorio en líneas parciales y no cubiertas, prohibido en las autorizadas; con "Otro", las notas de la línea son obligatorias. Las líneas anteriores a SIN-03 quedan sin motivo y la pantalla dice "Sin motivo informado" |
| Requisitos | ABM en la ficha de la aseguradora (`insurers/{insurer}/requirements`), nombre único sin distinguir mayúsculas, baja que se convierte en desactivación (409 `INSURER_REQUIREMENT_IN_USE`) si ya se marcó en algún siniestro. Lista del siniestro en `claims/{claim}/requirements` (`PUT` para marcar con `claims.update`; "pendiente" borra la marca). Un documento usado en una marca no se da de baja (`CLAIM_DOCUMENT_IN_USE`) |
| Señales | Resumen del siniestro: alerta de autorización vencida (siniestro abierto) y de requisitos pendientes (con `insurer-requirements.index`). Tablero: marcador "Autorización vencida". Nada bloquea (D-11) |
| Pantallas | Formulario de la autorización: "Vigente hasta", propuesto con el plazo habitual de la aseguradora hasta que se toca, y columna "Motivo de la aseguradora" con notas. Tarjeta de la autorización: insignias "Vencida", "Vence en N días" o "Vence hoy". Ficha de la aseguradora: plazo habitual y tarjeta "Requisitos para los siniestros". Ficha del siniestro: tarjeta "Requisitos de la aseguradora" con Cumplido, No corresponde y Pendiente |
| Revisión en navegador | Sobre una base SQLite temporal: el administrador registró una autorización sin motivo (422 con el error en la línea) y con motivo y vigencia vencida, y vio la alerta del resumen y el marcador del tablero; la recepcionista cargó el plazo (30 días), dos requisitos y el error del nombre repetido, marcó uno como cumplido con notas y vio la fecha propuesta (16/01/2027); el jefe de taller vio y pudo marcar; el cajero, ficha y lista sin acciones; mecánico y depósito, 403 en aseguradora, siniestro y tablero. Ajustes durante la revisión: el rótulo del plazo en la ficha ("Vigencia: N días por autorización") y el ancho mínimo del selector de decisión |
| Tests | `InsurerAuthorizationValidityTest` (4) e `InsurerRequirementTest` (4); `InsurerAuthorizationTest`, `WorkOrderInsurerFlowTest` y `ClaimTestCase` adaptados al motivo obligatorio. Sobre MySQL 8.4.3, en bases temporales: los dos nuevos e `InsurerAuthorizationTest` (15). Vitest: `ClaimRequirements.test.tsx` nuevo, `AuthorizationFormModal.test.tsx` y `api.test.ts` ampliados. No se probó la vuelta atrás de las migraciones `000101` y `000102` |

### 2.182 Diseño de la línea de tiempo del siniestro (SIN-04, 2026-12-18)

Con SIN-03 en `main` y la CI en verde (`89455d4`), se escribió el [diseño de SIN-04](diseno-sin-04.md). El usuario lo
aprobó el 2026-12-18 con las diez preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código
llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Origen | Los eventos se derivan de las tablas existentes al consultar; sin tabla ni permisos nuevos | Los siniestros anteriores tienen su historia completa y ningún servicio cambia |
| P-2 Sin fecha propia | Quedan fuera (rechazo y envío al cliente del presupuesto, respuestas a los extras, requisitos vueltos a pendiente); no se reconstruyen desde la auditoría | No se inventan datos; la auditoría es del administrador |
| P-3 Alcance | Las seis categorías del plan más los hitos del siniestro, los presupuestos, las OT y los requisitos | Sin ellos la secuencia del trámite queda incompleta |
| P-4 Anulados | Se muestran: el alta marcada como anulada o sustituida y la anulación con su motivo | La historia de un siniestro incluye lo que se corrigió |
| P-5 Orden | Del más reciente al más antiguo; dentro del día, por hora o por el momento del registro | Lo último es lo que más se consulta; el desempate hace el orden estable |
| P-6 Importes | Sí, con la indicación del IVA de cada evento | Autorización y reparto van sin IVA y la facturación con IVA: no se mezclan sin rótulo |
| P-7 Paginación | Sin paginar | Un siniestro tiene decenas de eventos |
| P-8 Ubicación | Tarjeta "Línea de tiempo" al final de la ficha del siniestro | Sigue el patrón de las demás tarjetas de la ficha |
| P-9 Entregas | Todo SIN-04 en una entrega y una rama | Servicio, ruta y tarjeta son una sola pieza |
| P-10 Exportación | Sin PDF ni CSV en esta entrega | Menor alcance; queda para cuando se pida |

### 2.183 Línea de tiempo del siniestro (SIN-04, 2026-12-18)

Implementación del [diseño de SIN-04](diseno-sin-04.md) (historial 2.182), autorizada por el usuario el 2026-12-18. Cuarta
tarea de la Fase 4 de la línea FCS. Regla 6.47.

| Tema | Decisión |
|---|---|
| Datos | Sin migraciones ni permisos nuevos. `ClaimTimelineService` arma los eventos al consultar, con una consulta por categoría y los nombres de los responsables en una sola; el enum `ClaimTimelineCategory` da las diez categorías y el permiso de cada una |
| API | `GET claims/{claim}/timeline` con `claims.show`: `{ categories, events }`. Respecto del ejemplo del diseño, cada evento suma `reason` (el motivo de una anulación, baja o cancelación, como `cancellationReasonText`), `automatic` (cierres por entrega o cancelación, sin usuario) y `voided_label` (la insignia del alta no vigente, con el género del documento: "Anulada", "Anulado", "Sustituido", "Invalidada", "Dado de baja"…) |
| Diferencias con el diseño | La retención va sin rótulo de IVA (`amount_includes_tax = null`) y no "con IVA" como decía la regla 6: su importe es el impuesto retenido. Los pagos enlazan a la factura, porque no tienen pantalla propia. Dos eventos registrados en el mismo segundo (la cancelación del siniestro y el cierre automático de su etapa) quedan en un orden estable pero sin significado |
| Alcance | Como el resumen del siniestro: presupuestos y OT no cancelados de la recepción; facturas emitidas de esas OT, también las anuladas. Las entregas cuentan desde el alta del siniestro (y hasta su cancelación, si la hubo), para no atribuir a un siniestro nuevo la entrega de uno anterior |
| Pantalla | Tarjeta "Línea de tiempo" al final de la ficha del siniestro, con el componente `timeline` de Tabler: ícono y color claro por categoría, filtro con un botón por categoría (todas activas por defecto), fecha con hora cuando la hay, importe con "con IVA" o "sin IVA", responsable o "Automático" y enlace al documento. Los enlaces usan `link-primary`: Tabler hace que un enlace dentro de un `h4` herede el color |
| Revisión en navegador | Sobre una base SQLite temporal, en SIN-000002 (19 eventos de ocho categorías), SIN-000001 (cerrado) y SIN-000004 (cancelado): el administrador y el cajero vieron todas las categorías y el filtro ocultó facturación y pagos; la recepcionista, sin "Pagos"; el jefe de taller, sin "Facturación" ni "Pagos"; mecánico y depósito, 403. Ajustes durante la revisión: el título de las OT y los repartos ("OT OT-000020" pasó a "Orden de trabajo OT-000020" y "Reparto de OT-000020") y el color de los enlaces |
| Tests | `ClaimTimelineTest` (6): todas las categorías y el orden, el pago con solo fecha antes de la factura del mismo día, cierre y reapertura por una entrega anulada, documento dado de baja y pago anulado con su motivo, siniestro cancelado con la etapa cerrada sola, cada categoría y cada enlace según el permiso de cuatro roles, 403 del mecánico y del depósito, 404 y la cantidad de consultas, que no crece con los eventos. También sobre MySQL 8.4.3, en bases temporales. Vitest: `ClaimTimeline.test.tsx` nuevo (3) |

### 2.184 Diseño de la regresión de R-1 y la concurrencia del reparto (SIN-05, 2026-12-18)

Con SIN-04 en `main` y la CI en verde (`8988da8`), se escribió el [diseño de SIN-05](diseno-sin-05.md). El usuario lo
aprobó el 2026-12-18 con las ocho preguntas de su sección 8 respondidas según la propuesta. Solo documentación: el código
llega con la entrega. SIN-05 no cambia reglas ni contratos: si una prueba encuentra un defecto, se corrige en otra tarea.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Alcance | Tests de PHPUnit, dos escenarios de concurrencia y una verificación de los datos existentes | R-1 se corrigió en INT-01; después llegaron SEG-04 y los complementarios, que abren caminos no probados |
| P-2 Escenario `nota` | Anular la nota de crédito contra confirmar la versión nueva, con procesos a la vez sobre MySQL | Es la carrera exacta de R-1 y no la cubría INT-05 (confirmar contra facturar) |
| P-3 Invariantes | Un servicio de solo lectura, `AllocationIntegrityService`, con I-1 a I-5, usado por los tests, el script y el comando | Una sola definición de "porción facturada dos veces"; el escenario `reparto` contaba facturas vigentes, que no sirve con una factura acreditada entera |
| P-4 Aprobación (SEG-04) | Se prueba que la aprobación de una anulación pedida antes de sustituir el reparto recibe el 409 y la solicitud queda pendiente | SEG-04 llegó después de INT-01 y vuelve a llamar a la anulación |
| P-5 Escenario `deducible` | Dos OT del mismo siniestro (inicial y complementario) confirman a la vez un deducible entero | Los complementarios (SIN-01) reparten el deducible entre varias OT; solo estaba probado en secuencia |
| P-6 Comando | `claims:check-allocations [--tenant=]`, de solo lectura, para correr una vez sobre el piloto | El piloto estuvo en el servidor del 2026-12-07 al 2026-12-11 sin la corrección de INT-01 |
| P-7 Hallazgos | Solo se informan; la corrección se decide aparte (D-01b) | Corregir datos fiscales exige una decisión del usuario |
| P-8 Entregas | Una entrega y una rama; con SIN-05 la Fase 4 queda completa | — |

### 2.185 Corrección de R-1 en concurrencia al confirmar el reparto (SIN-05, 2026-12-18)

El escenario `nota` encontró que R-1 seguía abierto en MySQL: anular la nota de crédito y confirmar la versión nueva
ganaban las dos en todas las rondas (6 de 6, con 8 procesos), y la versión sustituida quedaba con facturado neto. El usuario
decidió el 2026-12-18 corregirlo dentro de SIN-05, en la misma rama, en lugar de en otra tarea como decía 2.184.

| Tema | Resolución |
|---|---|
| Causa | `AllocationService::confirm` corría los controles (lecturas sin bloqueo) y recién después bloqueaba la versión confirmada anterior. En REPEATABLE READ la primera lectura sin bloqueo fija la instantánea: si la anulación tomaba antes el bloqueo de esa versión, la confirmación la esperaba y después leía las notas con la instantánea vieja, veía la nota registrada y sustituía la versión. El orden inverso ya estaba bien: la anulación lee el reparto con bloqueo y lo ve sustituido (INT-01). Es el mismo error que COB-04 en la caja (2.137) |
| Corrección | La versión anterior se bloquea junto con el borrador, antes de los controles. El orden de bloqueo no cambia (siniestro → OT → reparto); sin cambios de reglas, contratos, permisos ni `error_code`: la anulación que gana deja a la confirmación con `ALLOCATION_HAS_INVOICES` (409) |
| Escenario `deducible` | Se arma sobre el siniestro C07 de la demo con un deducible común (no la modalidad neta del diseño): en la neta, liberar el deducible entre rondas exige rehacer las porciones del reparto. El control R7 que se prueba es el mismo en las dos modalidades. La modalidad neta queda probada en secuencia en `AllocationIntegrityTest` |
| Verificación | MySQL 8.4.3 local, en bases temporales borradas al terminar: `billing_concurrency.php` en verde en los nueve escenarios (8 procesos, 4 rondas); en `nota` ganó cada lado en rondas alternas. Sin la corrección, `nota` fallaba en todas las rondas |

### 2.186 Regresión de R-1 y concurrencia del reparto (SIN-05, 2026-12-18)

Entrega de SIN-05 según su [diseño](diseno-sin-05.md) (2.184), con la corrección de 2.185. Con ella la Fase 4 de la línea FCS
queda completa (P-8). Sin migraciones, rutas, permisos ni `error_code` nuevos, y sin cambios en el frontend.

| Tema | Resolución |
|---|---|
| Invariantes | `AllocationIntegrityService::findings()`, de solo lectura: I-1 (una versión confirmada y un borrador por OT), I-2 (ninguna versión sustituida con facturado neto, R-1), I-3 (ninguna porción facturada, emitida y neta de notas de crédito, por más de su importe, R8), I-4 (una factura vigente por cliente y versión) e I-5 (los deducibles confirmados no superan el del siniestro). Cada hallazgo informa invariante, siniestro, OT, versión y detalle |
| Comando | `claims:check-allocations [--tenant=]`: revisa cada taller con base (o uno) y muestra los hallazgos en una tabla; código 1 con algún hallazgo, un taller que no existe o una base que no se pudo revisar. No corrige nada (P-7, D-01b). Queda por correr una vez sobre el piloto, en el servidor ([producción](produccion.md)) |
| Script de concurrencia | `billing_concurrency.php` suma `nota` y `deducible` y corre las invariantes al final de cada ronda; `reparto` dejó de contar facturas vigentes de la versión sustituida (lo cubre I-2). La CI los corre con el paso existente (`todos 8 2`) |
| Tests | `AllocationIntegrityTest` (5): el ciclo completo (dos facturas, cobro, nota anulada y vuelta a cargar, anulación del pago y la factura, versión nueva y su facturación, segunda factura rechazada) con las invariantes en cada paso; R-1 con SEG-04 (la aprobación recibe `CREDIT_NOTE_ALLOCATION_SUPERSEDED` y la solicitud queda pendiente); dos OT del siniestro con el deducible entero en la modalidad neta; cada invariante rota detectada por el servicio y el comando; taller inexistente. Después de la corrección: `tests/Feature/Claims` (93, 2946 aserciones) y `OperationApprovals` (12, 337 aserciones) en verde |
| Navegador | Sin revisión: la entrega no toca pantallas |

### 2.187 Cuestionario contable C-1 a C-4 y diseño de las cuentas bancarias (CON-01, 2026-12-18)

Con la Fase 4 completa, lo que sigue de la línea FCS depende de las validaciones contables de la sección 6.3 del
[plan](plan-facturacion-cobros-siniestros.md): C-1 y C-2 bloquean la Fase 2B y C-3 y C-4 bloquean CON-02. El 2026-12-18
se armó el cuestionario para la contadora, con el funcionamiento actual, un ejemplo y preguntas numeradas por tema,
sin suponer respuestas. Se entrega como archivo Markdown, fuera del repositorio. Mientras llegan las respuestas, se
escribió el [diseño de CON-01](diseno-con-01.md), que no depende de ellas. El usuario lo aprobó el 2026-12-18 con las
seis preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entrega | CON-01 sola, ahora | Es chica y deja el catálogo listo para cuando lleguen C-3 y C-4; hasta CON-02 solo sirve para cargar las cuentas |
| P-2 Cuenta en el cobro | No se pide: la registra la acreditación (CON-02) | Es lo que dice el plan; el cobro no cambia |
| P-3 Cuenta en el pago a proveedor | No, fuera de la Fase 3 | El plan concilia cobros, no pagos |
| P-4 Datos obligatorios | Nombre, banco, tipo y número; titular y notas opcionales | Sin titular se entiende que es el taller |
| P-5 Moneda | Solo guaraníes, sin campo de moneda | Como el resto del sistema |
| P-6 Orden | El del plan: CON-01 → CON-02 → CON-03 → CON-04 → CON-05; CON-02 espera C-3 y C-4 | — |

### 2.188 Cuentas bancarias del taller (CON-01, 2026-12-18)

Entrega de CON-01 según su [diseño](diseno-con-01.md) (2.187). Reglas en 6.48. No cambia ningún contrato, permiso,
`error_code` ni código HTTP existente.

| Tema | Resolución |
|---|---|
| Datos | Migración `000103`: `bank_accounts`, con nombre único e índice único sobre banco y número. Enum `BankAccountType` (`checking`, `savings`). `BankAccount` usa `Auditable` |
| Unicidad | `BankAccountService` recorta y colapsa los espacios de los textos de una línea antes de guardar, y compara banco y número en minúsculas, con la fila bloqueada: `BANK_ACCOUNT_DUPLICATED` (409). En SQLite, `LOWER()` solo pasa a minúsculas las letras ASCII: una mayúscula acentuada guardada (p. ej. "ITAÚ") no coincide con su minúscula. En MySQL compara la intercalación de la columna |
| Baja | Sin control de uso: en CON-01 nada usa una cuenta. `BANK_ACCOUNT_IN_USE` llega con CON-02 |
| Permisos | Migración `000104` (cinco `bank-accounts.*`, como la `000090` de las cajas) y `RolesAndPermissionsSeeder`: administrador todos, cajero `index` y `show` |
| Frontend | `features/bank-accounts`: `BankAccountsPage` (`DataTable` con búsqueda y filtro por estado, alta y edición en `FormModal`, baja en `DeleteDialog`), `bankAccountInput` para el cuerpo del request; ruta `/bank-accounts` y "Cuentas bancarias" en el grupo Caja del menú; `bank_account` en las entidades de la auditoría |
| Tests | `BankAccountTest` (7, 102 aserciones): alta, listado con búsqueda y filtro, edición, desactivación y auditoría, unicidad normalizada, validación, baja, permisos por rol y migración sobre un taller existente. `tests/Feature/Seeders`, `Roles`, `Access` y `Audit` (43, 491 aserciones) en verde. Vitest: `BankAccountsPage.test.tsx` (6) |
| Navegador | Revisión en Chrome headless sobre SQLite: administrador (alta, duplicado con el aviso del 409, alta con titular, desactivación, baja y auditoría), cajero (solo lista, sin botones) y recepcionista (sin el menú; 403 en `/bank-accounts`) |

### 2.189 Validación contable de C-1 a C-4 (2026-12-18)

El usuario informó el 2026-12-18 que la contadora confirmó, sin cambios, las respuestas al cuestionario de C-1 a C-4
(2.187). El texto de las respuestas tenía señales de haber salido de una herramienta de IA (enlaces con
`utm_source=chatgpt.com`), así que no se registró hasta tener la confirmación: la validación es la de la contadora.
Cita la Ley 6380/2019 (art. 83), los
Decretos 872/2023, 3107/2019, 3182/2019 y 6539/2005 y la Resolución 29/01. El archivo queda fuera del repositorio: las
decisiones están en esta tabla y en el [plan](plan-facturacion-cobros-siniestros.md), sección 6.3.

| N.º | Decisión | Qué implica para el diseño |
|---|---|---|
| C1-D01 | Cobrar un anticipo hace nacer el IVA (Ley 6380, art. 83). Se emite una **factura por el anticipo**; un recibo interno no la reemplaza | Cambia COB-08: el recibo `ANT-` del plan no alcanza |
| C1-D02 | La factura final se emite **por la diferencia**, asociada a la factura del anticipo; el anticipo no se vuelve a facturar ni a registrar como cobro | Vínculo entre facturas; la OT ya no se factura siempre por su total |
| C1-D03 | Un anticipo se aplica solo a la operación y al receptor fiscal para los que se recibió; no se vuelve un saldo general | Entre el dueño y la aseguradora no se aplica sin validarlo antes con la contadora, caso por caso |
| C1-D04 | Devolver un anticipo facturado son dos operaciones: la nota de crédito (si corresponde legalmente) y la salida de dinero | Igual que C2-D04 |
| C1-D05 | Un anticipo no aplicado no pasa a ingreso por el paso del tiempo | Antigüedad y alerta administrativa, sin contabilización automática |
| C2-D01 | Se emite la nota de crédito sobre una factura pagada **sin anular el pago** | COB-09: flexibilizar `CREDIT_NOTE_EXCEEDS_BALANCE` |
| C2-D02 a D04 | Nota de crédito, saldo a favor, aplicación y devolución son operaciones separadas. La aplicación deja una constancia (no es factura ni nota de crédito, ni un movimiento ficticio de dinero). La devolución deja un comprobante con medio, motivo, quién autorizó y quién ejecutó; en efectivo, conviene la firma del cliente | Confirma COB-07 |
| C2-D05 | El saldo a favor tiene un titular identificado por RUC o documento, y solo se aplica a facturas del mismo receptor | El crédito de una factura a la aseguradora no paga una del dueño |
| C2 (6) | El saldo a favor no vence solo: se muestra su antigüedad, con alertas y una resolución administrativa documentada | Sin vencimiento automático |
| C3-D01 | La comisión de la procesadora es un gasto del taller: la factura queda pagada por lo cobrado al cliente | Confirma CON-02 |
| C3-D02 | Las **retenciones de la procesadora** (IVA 0,90909 % del total; IRE 1 % sin IVA, cuando corresponda) no son comisiones ni retenciones del cliente: son créditos o anticipos tributarios, con su categoría y su comprobante | Entidad nueva en CON-02; las tasas se verifican según el régimen de cada taller |
| C3-D02 | La comisión se documenta con la factura-liquidación de la procesadora (Resolución 29/01): procesadora, número, fecha, comisión, IVA, total y adjunto | Sin un módulo de compras completo |
| C3-D03 | Liquidaciones que agrupan varios cobros con tarjeta, con el detalle de comisión y retención por cobro | CON-02 por liquidación, no por cobro |
| C3-D04 | Dos fechas: la del pago del cliente salda la factura y la de acreditación sirve a la conciliación | — |
| C4-D01 | Los gastos bancarios son un gasto del taller, sin tocar el saldo de la factura | Confirma CON-02 |
| C4-D02 | Si la aseguradora paga menos, la diferencia queda como saldo pendiente hasta una resolución documentada; nada se da por perdido ni se acredita de forma automática | Una pérdida por incobrable exige nota de crédito y análisis aparte |
| C4-D03 | Un cobro mal cargado se anula con motivo y se registra de nuevo | Ya es así (SEG-03) |
| C4-D04 | Sin umbral automático para aceptar diferencias: límites de autorización configurables por taller, con quién aprobó y el motivo | Encaja en SEG-04 |
| C4-D05 | El dinero de más es saldo a favor del pagador identificado; una transferencia de varias facturas se concilia completa antes, y si no se sabe cómo repartirla queda pendiente de imputación | CON-03 depende de los saldos a favor (2B) |

Otras recomendaciones confirmadas: distinguir un depósito en garantía de un anticipo del precio, y conservar
`Invoice::balance()` como fuente única del saldo de cada factura.

Consecuencias en el plan: C-1 a C-4 quedan resueltas y la Fase 2B y CON-02 dejan de estar bloqueadas, pero sus diseños
cambian. El recibo `ANT-` de COB-08 pasa a ser una factura de anticipo con la factura final por la diferencia, y CON-02
suma las procesadoras, sus liquidaciones y sus retenciones. Los nuevos diseños se presentan antes de implementar.

### 2.190 Cierre de la especificación de aseguradoras y N-3 (2026-12-18)

Una revisión de la [especificación de aseguradoras](especificacion-aseguradoras.md) del 2026-12-18 comprobó que ya no
tiene nada pendiente. Las líneas E, T y M están implementadas y en el servidor desde el 2026-12-07 (2.137). Las
validaciones externas están respondidas o cerradas; las últimas fueron V14 (2.142) y C1–C4 (2.143). Decisiones del
usuario:

| Tema | Decisión |
|---|---|
| Especificación | Se cierra como registro y pasa de HTML a Markdown (`especificacion-aseguradoras.md`) sin cambiar el contenido. Lleva al principio un aviso de documento cerrado que remite a los documentos vigentes. Las referencias del resto de la documentación, incluido este historial, apuntan ahora al archivo nuevo: solo cambió la extensión del enlace |
| Fuera de alcance | Lo que la especificación dejó fuera del MVP pasa al [plan FCS](plan-facturacion-cobros-siniestros.md). Los anticipos ya eran la Fase 2B. Convenios y tarifas (G7), facturas consolidadas de varias OT (G8) y coaseguro (G9) se suman a su §6.5. `modulos.md` ya no remite a la especificación para eso |
| N-3 (plazo de conservación) | Respondida con los 5 años de G10: los dio la contadora el 2026-11-24 (2.83) y el asesor legal los mantuvo (2.142). El borrado físico de los adjuntos de las notas de crédito (FAC-03) y de los documentos de siniestros dados de baja queda sin bloqueo, pero necesita su diseño antes de implementarse. Hasta entonces los archivos se conservan, como hoy |
| Ideas descartadas | El directorio compartido de aseguradoras en la base central (§3.1) y la identidad central de usuarios entre talleres (§3.4) no se registran como pendientes. Si vuelven, se tratan como una tarea nueva |

No cambia el código ni ninguna regla: en las reglas 6.24 y 6.28 solo cambia el texto del plazo de conservación.

### 2.191 Diseño de la acreditación de los cobros (CON-02, 2026-12-18)

Con C-3 y C-4 validadas (2.189), se escribió el [diseño de CON-02](diseno-con-02.md). Las transferencias y los cheques se
acreditan cobro por cobro y las tarjetas, por liquidación de la procesadora, con su comisión y sus retenciones de IVA e
IRE. La acreditación nunca cambia el cobro ni el saldo de la factura. El usuario lo aprobó el 2026-12-18 con las diez
preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con cada entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | Dos: CON-02a (transferencias y cheques, rechazo, anulación y diferencias) y CON-02b (procesadoras y liquidaciones de tarjeta) | CON-02a cubre los cobros de las aseguradoras y no depende de las procesadoras |
| P-2 Estado pendiente | Derivado: un cobro por transferencia, cheque o tarjeta sin acreditación vigente | `PaymentService::register` no cambia y no hay que crear filas para los cobros anteriores. Se aparta del plan, que proponía guardar `pending` |
| P-3 Procesadoras | Permisos propios `card-processors.*`: ver administrador y cajero; configurar solo administrador | Como las cuentas bancarias; la matriz no las preveía |
| P-4 Anulación | Solo el administrador (`payment-settlements.cancel`, nuevo) | Como las demás anulaciones (SEG-02) |
| P-5 Adjunto | Opcional al registrar la liquidación | La factura-liquidación puede llegar después del extracto |
| P-6 Aviso de rechazo | Por la bandeja interna, a los usuarios con `payments.cancel` | El cobro rechazado sigue registrado hasta que el administrador lo anula |
| P-7 Vista previa | Totales y neto esperado de la liquidación calculados por el backend, sin guardar | El cliente no repite cálculos de dinero |
| P-8 Cobros anteriores | Todos los cobros registrados por transferencia, cheque o tarjeta desde el inicio del piloto (2026-12-04) | Sin fecha de corte |
| P-9 Retenciones | Se cargan como vienen en la liquidación, sin calcularlas | Las tasas dependen del régimen de cada taller (C3-D02) |
| P-10 Comprobante | La factura-liquidación con su adjunto, sin número de comprobante por retención | — |

Otras decisiones del diseño: una diferencia entre lo acreditado y lo esperado pide motivo y pasa por la operación sensible
nueva `settlement_difference` (SEG-04, con umbral por taller, C4-D04). Mientras espera, la acreditación queda en
`awaiting_approval`. Un cobro con la acreditación confirmada no se anula (`409 PAYMENT_SETTLED`, un `error_code` nuevo en
un endpoint que ya existe). Permisos nuevos fuera de la matriz: `card-processors.*`, `payment-settlements.cancel` y
`payment-settlements.approve-difference`.

### 2.192 Acreditación de transferencias y cheques (CON-02a, 2026-12-18)

Primera entrega del [diseño de CON-02](diseno-con-02.md) (2.191), autorizada por el usuario el 2026-12-18. Reglas vigentes
en [reglas de negocio 6.49](reglas-de-negocio.md#649-acreditación-de-los-cobros).

* **Datos:** tabla `payment_settlements` (migración `000105`) y los seis permisos `payment-settlements.*` (`000106`):
  consultar, confirmar y rechazar para administrador y cajero; anular y aprobar la diferencia, solo administrador.
* **SEG-04:** operación nueva `settlement_difference` ("Acreditar un cobro con diferencia"), sin política al migrar.
  `OperationApprovalService` ejecuta su aprobación y, al rechazarla o retirarla, anula la acreditación: el cobro vuelve
  a pendientes.
* **Bloqueos nuevos en endpoints existentes:** anular un cobro acreditado → `PAYMENT_SETTLED` (409); eliminar una cuenta
  usada → `BANK_ACCOUNT_IN_USE` (409). Los cobros traen la clave nueva `settlement`.
* **Interfaz:** pantalla `/payment-settlements` (Caja › Acreditaciones) con las pestañas Pendientes y Acreditaciones;
  columna "Acreditación" en los pagos de la factura y fila en el detalle del cobro; aviso interno
  `payment_settlement_rejected`. La bandeja de aprobaciones distingue la acreditación con diferencia de una anulación
  ("Aprobar y acreditar"): la revisión en el navegador encontró que la presentaba como "Aprobar y anular".

| Diferencia con el diseño | Resolución | Motivo |
|---|---|---|
| Índice único parcial para la acreditación vigente | Columna única `open_payment_id`: el cobro mientras la acreditación está vigente, `null` al anularla | MySQL no tiene índices parciales; la columna única protege igual en MySQL y en SQLite |
| `PAYMENT_SETTLED` solo con la acreditación confirmada (regla 3) | También con la acreditación esperando la aprobación de su diferencia | Si no, anular el cobro dejaría una solicitud sobre un dinero que ya no figura cobrado |
| Tarjeta en la bandeja | En CON-02a solo se rechaza; confirmarla responde `PAYMENT_NOT_SETTLEABLE` | Se acredita con la liquidación de la procesadora, que llega con CON-02b |

Verificado: `PaymentSettlementTest` (9, 374 aserciones), `Invoices` y `Tenancy` (216), y las carpetas de cobros,
cuentas, auditoría, permisos, avisos, caja y aprobaciones; Vitest (38), ESLint y build. Revisión en el navegador (SQLite)
con administrador, un segundo administrador que aprobó la diferencia, cajero y recepcionista. Las migraciones no se
probaron en MySQL, ni la doble acreditación concurrente que pide el diseño (sección 11): PENDIENTE DE VERIFICACIÓN.

### 2.193 Verificación de CON-02a en MySQL (2026-12-18)

Cierra lo que 2.192 dejó pendiente de verificación. El usuario lo pidió después del merge de CON-02a.

* **Migraciones `000105` y `000106`:** la CI del merge (`12a4f73`) ya las había corrido en MySQL. El job
  `backend-tests-mysql` pasó con 747 tests, incluido `PaymentSettlementTest`. Además, se migraron en el MySQL 8.4.3
  local al dar de alta un taller de demostración con `tenants:create --demo`.
* **Doble acreditación concurrente** (sección 11 del [diseño](diseno-con-02.md)): escenario nuevo `acreditacion` en
  `tests/Manual/billing_concurrency.php`, que la CI corre en `backend-mysql` (2.158). Ocho procesos a la vez sobre un
  mismo cobro por transferencia confirman, rechazan y, en las rondas pares, anulan el cobro. Comprueba en la base:
  * se acepta como máximo una acreditación;
  * si no se aceptó ninguna, es porque el cobro quedó anulado;
  * nunca queda un cobro anulado con la acreditación confirmada;
  * el saldo de la factura no cambia.
* **Resultado** en MySQL 8.4.3 local, sobre bases descartables que se borraron al terminar:
  * `acreditacion 8 4`: las 4 rondas ok, con 7 esperas de bloqueo cada una.
  * `todos 8 2`: los 10 escenarios ok.
  * Se vieron tres desenlaces: gana una confirmación; gana un rechazo y el cobro se anula después; y, tras la anulación,
    las confirmaciones tardías reciben `PAYMENT_NOT_SETTLEABLE`.
  * No se dio el caso en que la anulación del cobro pierde contra una confirmación (`PAYMENT_SETTLED`); lo cubre
    `PaymentSettlementTest`.

### 2.194 Liquidaciones de tarjeta (CON-02b, 2026-12-18)

Segunda y última entrega del [diseño de CON-02](diseno-con-02.md) (2.191), autorizada por el usuario el 2026-12-18 con
las propuestas de las preguntas Q-1 a Q-4 del plan. Reglas vigentes en
[reglas de negocio 6.49](reglas-de-negocio.md#649-acreditación-de-los-cobros), "Liquidaciones de tarjeta".

* **Decisiones del usuario (Q-1 a Q-4):**
  * Q-1: la diferencia de una liquidación usa la misma política `settlement_difference` que las transferencias.
  * Q-2: el adjunto se sube después de registrar, con un endpoint propio y baja lógica, con
    `payment-settlements.confirm`, mientras la liquidación esté vigente.
  * Q-3: una línea no se anula sola; se anula la liquidación entera (`SETTLEMENT_NOT_CANCELLABLE`).
  * Q-4: comisión y retenciones ≥ 0 y su suma no supera el cobro; el IVA de la comisión no supera la comisión total;
    guaraníes enteros.
* **Datos:** tablas `card_processors` (migración `000107`), `card_settlements` y `card_settlement_documents`, y en
  `payment_settlements` la liquidación de la línea, la comisión y las retenciones (`000108`). Los cinco permisos
  `card-processors.*` (`000109`): consultar para administrador y cajero; alta, edición y baja, solo administrador.
* **Una liquidación es cabecera más líneas:** cada cobro es una fila de `payment_settlements` confirmada con
  `card_settlement_id`, así el cobro se ve acreditado como cualquier otro (bloqueo `PAYMENT_SETTLED`, pestaña
  Acreditaciones) sin repetir la lógica de CON-02a.
* **Bloqueos nuevos en endpoints existentes:** anular una acreditación que es línea de una liquidación →
  `SETTLEMENT_NOT_CANCELLABLE` (409); eliminar una cuenta usada en una liquidación → `BANK_ACCOUNT_IN_USE` (409). Las
  acreditaciones traen las claves nuevas `commission_amount`, `vat_withholding_amount`, `income_withholding_amount` y
  `card_settlement`.
* **Corrección de CON-02a (deadlock):** el escenario de concurrencia nuevo encontró deadlocks (1213) en MySQL entre un
  rechazo y una liquidación sobre cobros vecinos. La vigencia se comprobaba con `lockForUpdate()->exists()` sobre filas
  que no existen, que en InnoDB toma un bloqueo de hueco y choca con el `INSERT` del otro proceso. Ahora se comprueba
  sin bloqueo y la garantiza la columna única: el `INSERT` duplicado se traduce a `PAYMENT_ALREADY_SETTLED` (como en
  `CashSessionService`). Lo mismo para el número de la liquidación (`CARD_SETTLEMENT_DUPLICATED`).
* **Interfaz:** pantalla `/card-processors` (Caja › Procesadoras de tarjeta). En `/payment-settlements`, los cobros con
  tarjeta de Pendientes se eligen (también en varias páginas) y "Registrar liquidación" abre el formulario con una fila
  por cobro, donde los totales, el neto por línea y la diferencia salen de la vista previa del backend. Pestaña nueva
  "Liquidaciones de tarjeta": la lista, y el detalle con las líneas, el adjunto y "Anular". En Acreditaciones, la línea
  muestra su liquidación y su comisión, sin "Anular". La bandeja de aprobaciones nombra la liquidación y su procesadora.
  La revisión en el navegador encontró dos fallas del formulario, corregidas: la vista previa se pedía con la comisión
  todavía vacía (422) y se volvía a pedir al registrar (409).

| Diferencia con el diseño | Resolución | Motivo |
|---|---|---|
| Número único por procesadora (regla 9) | Único entre las vigentes: columna única `open_document_number`, `null` al anular | Anulada para corregirla, la liquidación se vuelve a cargar con el mismo número, como la acreditación (`open_payment_id`) |
| Adjunto en el alta (P-5) | Se sube después, en el detalle (Q-2) | Un multipart con decenas de líneas complica la validación; la subida aparte reutiliza la de las notas de crédito (FAC-03) |
| Permisos de las liquidaciones | Los de `payment-settlements.*`; solo `card-processors.*` es nuevo (`000109`, que el diseño no numeraba) | Una liquidación es una acreditación de varios cobros: mismo rol y misma separación entre registrar y anular |
| Anular una acreditación (regla 12) | La línea de una liquidación no se anula sola (Q-3) | Anularla dejaría la liquidación con totales que no coinciden con su documento |

Verificado:

* Backend: `CardSettlementTest` (9) y `CardProcessorTest` (3); con ellos, las carpetas `PaymentSettlements`,
  `Payments`, `BankAccounts`, `Audit`, `Access`, `Roles`, `OperationApprovals` y `Uploads` (109 tests, 2216
  aserciones) en verde sobre el código final; Pint sin pendientes.
* Migraciones probadas en MySQL 8.4.3 local, con un taller de demostración (`tenants:create --demo`) sobre bases
  descartables.
* Concurrencia: escenario nuevo `liquidacion` en `tests/Manual/billing_concurrency.php`, en MySQL 8.4.3 local, ok en
  las 6 rondas. Sobre los cobros A y B de una factura y C de otra, a la vez: dos liquidaciones AB con el mismo número,
  una CB, el rechazo de C y, en las rondas pares, la anulación de B. Comprueba que cada cobro tenga como máximo una
  acreditación vigente, que no haya dos liquidaciones vigentes con el mismo número y que los saldos no cambien.
  `acreditacion` y `deducible` también ok.
* Frontend: Vitest de los archivos tocados (18), ESLint y build.
* Revisión en el navegador (SQLite, antivirus `none`) con administrador, un segundo administrador que aprobó la
  diferencia, adjuntó y anuló, cajero (liquida y adjunta, sin anular; procesadoras solo consulta) y recepcionista (403).

### 2.195 Diseño de los lotes de pago (CON-03, 2026-12-19)

Se escribió el [diseño de CON-03](diseno-con-03.md). Un lote registra en una sola transacción una transferencia o un
cheque de un pagador que paga varias facturas, con sus retenciones, y se acredita como un único movimiento del banco. El
usuario eligió el 2026-12-19 hacerlo **sin el excedente** (opción B): un lote se registra solo si su importe queda
imputado entero a facturas. El saldo a favor y el dinero pendiente de imputación (C4-D05) llegan con la Fase 2B, que
extenderá este diseño. El usuario lo aprobó ese día con las nueve preguntas de su sección 9 respondidas según la
propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| Alcance | Opción B: suma de los cobros igual al importe de la transferencia (`422 PAYMENT_BATCH_AMOUNT_MISMATCH`) | No frenar la Fase 3 esperando la 2B. Alternativa descartada: diseñar primero la Fase 2B |
| P-1 Entregas | Una: registrar, anular y acreditar el lote | Sin la acreditación, los cobros del lote no tendrían cómo acreditarse |
| P-2 Mínimo | Dos facturas | Con una sola es un cobro común |
| P-3 Caja | La regla de cualquier cobro que no es en efectivo (COB-03): la sesión abierta del usuario, o fuera de caja | Sin una regla distinta para el lote |
| P-4 Acreditación | Una por lote, con la diferencia y los gastos en su cabecera; cada cobro recibe su fila de acreditación | La transferencia es un movimiento del banco; la bandeja y `PAYMENT_SETTLED` de CON-02 no cambian |
| P-5 Vista previa | Calculada por el backend, sin guardar | El cliente no repite cálculos de dinero (como CON-02b) |
| P-6 Anulación | El lote entero; un cobro o una retención del lote no se anula suelto (`409 PAYMENT_IN_BATCH`, `WITHHOLDING_IN_BATCH`) | La transferencia se concilia completa (C4-D05) |
| P-7 Política | `payment_batch_cancel` propia (SEG-04), sin política activa al migrar, con `payment-batches.approve-cancel` | Configurable aparte de `payment_cancel` |
| P-8 Contado | Admite facturas al contado para los cobros; las retenciones siguen siendo de facturas a crédito | Reglas actuales de cobros y retenciones |
| P-9 Cobros anteriores | No se agrupan: CON-03 vale para los lotes nuevos | Sin herramienta de agrupación |

Otras decisiones del diseño: el lote recibe un código `LOT-` de una serie nueva; las facturas se bloquean por id
ascendente y un error en cualquier línea revierte el lote entero. Cambian cuatro endpoints existentes, que responden los
`error_code` nuevos cuando el cobro o la retención pertenece a un lote: anular el cobro, anular la retención y confirmar o
rechazar la acreditación de un cobro suelto. El permiso `payment-batches.approve-cancel` no estaba en la matriz.

### 2.196 Lotes de pago (CON-03, 2026-12-19)

Entrega única del [diseño de CON-03](diseno-con-03.md) (2.195), autorizada por el usuario el 2026-12-19. Reglas vigentes
en [reglas de negocio 6.50](reglas-de-negocio.md#650-lotes-de-pago).

* **Datos:** tablas `payment_batches` y `payment_batch_settlements`, `payment_batch_id` (nulo) en `payments` e
  `invoice_withholdings` y `payment_batch_settlement_id` en `payment_settlements` (migración `000110`; la clave foránea
  de esta última se nombra a mano, `payment_settlements_batch_settlement_foreign`, por el límite de 64 caracteres). Los
  cinco permisos `payment-batches.*` (`000111`). Serie nueva `payment_batch` (`LOT-`) y operación sensible
  `payment_batch_cancel` (SEG-04, en `none`).
* **Reutilización:** cada línea pasa por `PaymentService::register` e `InvoiceWithholdingService::register` (que reciben
  el lote), así valen sus reglas y sus `error_code`; el lote solo los reubica en la línea (`payments.N.amount`). La
  acreditación del lote crea una fila de `payment_settlements` por cobro con `PaymentSettlementService::createOpen`,
  como las liquidaciones de tarjeta (2.194).
* **Endpoints existentes que cambian:** anular un cobro o una retención de un lote → `PAYMENT_IN_BATCH` /
  `WITHHOLDING_IN_BATCH` (409); confirmar o rechazar suelto el cobro de un lote → `PAYMENT_IN_BATCH` (422); anular la
  fila de acreditación de un cobro de un lote → `SETTLEMENT_NOT_CANCELLABLE` (409). Los cobros, las retenciones y las
  acreditaciones suman la clave `payment_batch`. `GET payment-settlements/pending` deja de listar los cobros de un lote.
* **Interfaz:** Caja › Lotes de pago (`/payment-batches`): lista con filtro de estado, página de registro (pagador, datos
  de la transferencia, cobro por factura abierta, retenciones, vista previa del backend; "Registrar lote" se habilita
  con la transferencia imputada entera) y detalle (cobros, retenciones, acreditación, "Anular lote" para el
  administrador). En Acreditaciones › Pendientes, una tabla "Lotes de pago pendientes" con Confirmar y Rechazar. En la
  factura y el cobro, el lote se muestra con su código y sin "Anular". La bandeja de aprobaciones y las notificaciones
  enlazan al lote.

| Diferencia con el diseño | Resolución | Motivo |
|---|---|---|
| Orden de bloqueo (regla 7: la serie de lotes, última) | Facturas → serie de lotes → cobros → sesión de caja → serie de recibos | El cobro es inmutable y nace con su `payment_batch_id`: el lote tiene que existir antes. Solo los lotes usan esa serie, y ya se ordenan por sus facturas, así que no cierra ciclos con los cobros sueltos (lo confirma el escenario `lote`) |
| Lote en `GET payment-settlements/pending` (sección 5) | El endpoint excluye los cobros de un lote; las filas de los lotes salen de `GET payment-batches?settlement_status=pending` | No mezclar dos recursos en una lista paginada; la pantalla muestra las dos tablas en Pendientes |
| Acreditación vigente única | Columna única `open_payment_batch_id` (`null` al anularla), como `open_payment_id` | Sin índices parciales, igual en MySQL y SQLite; evita el `lockForUpdate` sobre filas inexistentes (2.194) |
| Aviso del rechazo (regla 13) | Tipo existente `payment_settlement_rejected`, con el lote como sujeto | Sin tipo nuevo de notificación: el aviso es el mismo, con otro enlace |
| Anulación del lote | Acepta `cash_session_id`, como la anulación del cobro | Un cobro del lote puede estar en una caja ya cerrada (COB-03, regla 14) |
| Tamaño del lote (no previsto) | Hasta 100 líneas de cobro y 100 de retención | Acota la transacción y los bloqueos |
| Errores de la acreditación del lote (no previstos) | Ya acreditado → `PAYMENT_ALREADY_SETTLED` (409); lote anulado → `PAYMENT_NOT_SETTLEABLE` (422) | Los de CON-02, sin códigos nuevos |

Verificado:

* Backend: `PaymentBatchTest` (12): registro con vista previa, recibos, saldos y auditoría; `PAYMENT_BATCH_AMOUNT_MISMATCH`;
  reglas por línea; facturas al contado y borradores; un error en la última línea revierte todo (sin cobros,
  retenciones ni números consumidos); anulación con y sin política; acreditación, rechazo con aviso y diferencia con
  política; permisos por rol. Con él, las carpetas `PaymentSettlements`, `Payments`, `OperationApprovals`, `Audit`,
  `Access`, `Roles`, `Seeders`, `Cash`, `Notifications` y `BankAccounts` (145 tests, 3936 aserciones) en verde; Pint sin
  pendientes. La corrección de `ShowPaymentBatchResource` que salió de la revisión en el navegador vino después: sobre
  ella corrió de nuevo `PaymentBatchTest` (12, 864 aserciones), el único que usa ese Resource.
* Migraciones `000110` y `000111` en MySQL 8.4.3 local: subida, `down` y subida, sobre una base descartable.
* Concurrencia: escenario nuevo `lote` en `tests/Manual/billing_concurrency.php`, en MySQL 8.4.3 local con un taller de
  demostración descartable: ok en 3 rondas de 8 procesos. Sobre tres facturas del mismo pagador, a la vez: lotes AB,
  lotes CB con las líneas en orden inverso y cobros sueltos de A, todos por el saldo entero. Sin deadlocks; comprueba
  que ninguna factura quede pagada de más, que cada lote tenga sus dos cobros y que no queden cobros de un lote
  rechazado. Las corridas siguientes en el mismo equipo marcaron "procesos que llegaron después del arranque" (también
  en `pagos` y `acreditacion`, que no cambiaron), por la carga del equipo; las invariantes dieron bien en todas.
* Frontend: Vitest de los archivos tocados (45, con `batchInput.test.ts` y `PaymentBatches.test.tsx`: cuerpo del registro,
  vista previa, error `422` por línea y la fila del lote en Pendientes), ESLint y build.
* Revisión en el navegador (SQLite) con cajero (registra con retención, ve el lote en Pendientes y lo rechaza; sin
  "Anular"), administrador (anula el lote rechazado, registra otro, lo acredita, ve "Anular lote" deshabilitado y anula la
  acreditación; el cobro del lote, en la factura, sin "Anular") y recepcionista (403 y sin el ítem en el menú). Encontró
  y se corrigieron: la condición de la factura salía siempre "Contado" (el estado de cuenta ya trae el texto), los campos
  de la retención se marcaban inválidos sin error, la fila de la retención quedaba angosta, el detalle no marcaba
  "Lote a anular" (la acreditación no tenía cargado su lote; test agregado) y se ofrecía anular la acreditación de un
  lote ya anulado.

### 2.197 Diseño de la conciliación contra el extracto (CON-04, 2026-12-20)

Se escribió el [diseño de CON-04](diseno-con-04.md). El sistema solo registra las entradas de dinero a las cuentas del
taller (acreditaciones sueltas, liquidaciones de tarjeta y acreditaciones de lote), no sus débitos ni su saldo, y la
importación de extractos está fuera del plan (6.5): la conciliación es un **punteo manual** de esas entradas contra el
extracto, por cuenta y período, que se abre, se puntea y se cierra, y queda como historial. El usuario lo aprobó el
2026-12-20 con las diez preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega
con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Unidad | Un documento por cuenta y período de extracto, con su punteo | Deja historial de quién revisó qué y cuándo |
| P-2 Saldos | No se cargan ni se comparan | El sistema no conoce los débitos de la cuenta: un saldo no se puede comparar |
| P-3 Partidas sin registro | Se anotan con fecha, importe y descripción, informativas, sin crear cobros | Dejan a la vista el dinero sin identificar para CON-05 y la Fase 2B (C4-D05) |
| P-4 Borrador y cierre | Abierta mientras se puntea, cerrada al terminar; una abierta por cuenta (`409 BANK_RECONCILIATION_OPEN_EXISTS`) y períodos vigentes sin superponerse (`409 BANK_RECONCILIATION_PERIOD_OVERLAP`) | El punteo puede llevar más de una sesión |
| P-5 Arrastre | Se marcan también los movimientos anteriores al período que quedaron sin conciliar | Un movimiento no conciliado no se pierde al cerrar |
| P-6 Bloqueo | Una acreditación, liquidación o acreditación de lote marcada no se anula (`409 SETTLEMENT_RECONCILED`) hasta desmarcarla o anular la conciliación | Una conciliación cerrada nunca queda con un movimiento que ya no existe |
| P-7 Anulación | Solo el administrador (`bank-reconciliations.cancel`, nuevo), con motivo (SEG-03), sin política de aprobación | No mueve dinero ni saldos (SEG-02) |
| P-8 Adjunto | El extracto, opcional, uno o varios archivos (PDF o imagen) | Respaldo sin frenar el cierre |
| P-9 Fecha distinta | Se marca igual y se anota la fecha del extracto, sin cambiar la acreditación; un importe distinto no se marca | La fecha puede diferir por el canje bancario; un importe distinto es un error de carga (C4-D03) |
| P-10 Movimientos anteriores | Todos los acreditados desde CON-02a (2026-12-18) quedan pendientes de conciliar | Sin fecha de corte |

Otras decisiones del diseño: los movimientos son los vigentes (`confirmed` o `registered`) por su `credited_amount` y su
`credited_on`; un movimiento está en una sola conciliación vigente (`409 MOVEMENT_ALREADY_RECONCILED`); los totales los
calcula el backend y se guardan al cerrar; nada se reabre: se anula y se hace de nuevo. Cambian cuatro endpoints
existentes: anular una acreditación, una liquidación de tarjeta o una acreditación de lote responde
`SETTLEMENT_RECONCILED`, y eliminar una cuenta con conciliaciones responde `BANK_ACCOUNT_IN_USE`. El permiso
`bank-reconciliations.cancel` no estaba en la matriz, y `bank-reconciliations.index` incluye ver el detalle.

### 2.198 Conciliación contra el extracto (CON-04, 2026-12-21)

Entrega única del [diseño de CON-04](diseno-con-04.md) (2.197), autorizada por el usuario el 2026-12-21. Reglas vigentes
en [reglas de negocio 6.51](reglas-de-negocio.md#651-conciliación-contra-el-extracto).

* **Datos:** tablas `bank_reconciliations`, `bank_reconciliation_items`, `bank_reconciliation_unregistered_lines` y
  `bank_reconciliation_documents` (migración `000112`; cuatro claves foráneas se nombran a mano por el límite de 64
  caracteres) y los permisos `bank-reconciliations.index`, `.store` y `.cancel` (`000113`). Enums
  `BankReconciliationStatus` y `ReconciliationMovementType` (que arma la clave `tipo:id`).
* **Endpoints existentes que cambian:** `POST payment-settlements/{id}/cancel`, `POST card-settlements/{id}/cancel` y
  `POST payment-batch-settlements/{id}/cancel` → `SETTLEMENT_RECONCILED` (409) con el movimiento marcado en una
  conciliación vigente; `DELETE bank-accounts/{id}` → `BANK_ACCOUNT_IN_USE` también por una conciliación (su mensaje
  ahora nombra las dos causas). Las tres acreditaciones suman la clave `reconciliation`.
* **Interfaz:** Caja › Conciliaciones (`/bank-reconciliations`, `features/reconciliation/`): lista con filtros de cuenta
  y estado y el modal "Nueva conciliación"; detalle con los datos del extracto, los totales de la API, los movimientos con
  una casilla por fila (la fecha en el extracto se anota antes de marcar), las partidas sin registro y el extracto
  adjunto; "Cerrar conciliación" avisa lo que queda sin conciliar; cerrada, muestra solo lo conciliado. En
  Acreditaciones, en el detalle de la liquidación y en el del lote, "Conciliado (período)" enlaza a la conciliación y
  "Anular" no se ofrece.

| Diferencia con el diseño | Resolución | Motivo |
|---|---|---|
| Lectura de las marcas al anular un movimiento (sección 4: "sin bloquear la conciliación") | Se leen con `sharedLock()` sobre `bank_reconciliation_items`; la conciliación sigue sin bloquearse | El escenario `conciliacion` en MySQL encontró la carrera: con REPEATABLE READ, la lectura simple veía la foto anterior a una marca ya confirmada y la acreditación quedaba anulada y conciliada (2 de 4 rondas). La lectura con bloqueo ve lo confirmado y espera a la marca en curso; el orden cuenta → conciliación → movimiento no cambia, así que no abre un ciclo |
| Fecha en el extracto (regla 6) | Igual a `credited_on`, se guarda vacía | Solo informa una diferencia |
| Marcar varios (sección 5) | Hasta 100 movimientos por pedido | Acota la transacción y los bloqueos, como los lotes (2.196) |
| Adjunto (sección 4) | Solo mientras está abierta (`BANK_RECONCILIATION_NOT_OPEN`); sin baja; descarga sin el archivo → `BANK_RECONCILIATION_DOCUMENT_FILE_MISSING` (404, código nuevo) | Cerrada no admite cambios (regla 9); un extracto adjunto no se corrige, se anula la conciliación |
| Anulación | Vacía `open_movement_key` marca por marca | Cada liberación queda en la auditoría (regla 14) |
| Filtro de fechas del historial | `date_from` y `date_to` buscan los períodos que tocan ese rango | Una conciliación de noviembre aparece al buscar el 15 de noviembre |
| Totales de una anulada (regla 8: guardados al cerrar) | Anulada abierta, guarda los totales de ese momento; la cerrada conserva los del cierre | La revisión en el navegador mostró que una anulada sin cerrar quedaba en el historial con totales en cero (test agregado) |
| "Anular" en la fila de un cobro de un lote (error de CON-03, fuera del diseño) | La lista de Acreditaciones ya no lo ofrece y enlaza al lote; el tipo `PaymentSettlement` suma `payment_batch`, que la API ya mandaba | El backend lo rechazaba (`SETTLEMENT_NOT_CANCELLABLE`), pero el botón confundía. Lo encontró la revisión en el navegador; el usuario pidió corregirlo en esta rama (test agregado) |

Verificado:

* Backend: `BankReconciliationTest` (13, 689 aserciones, en SQLite): el ejemplo del diseño con los tres tipos de
  movimiento y el arrastre, con los cobros de las facturas idénticos antes y después; una abierta por cuenta y
  períodos superpuestos (también con una anulada); movimientos que no se marcan; un movimiento en una sola conciliación;
  desmarcar y el límite del período; cambios sobre una cerrada o anulada; totales de una anulada abierta;
  `SETTLEMENT_RECONCILED` en las tres anulaciones y anulación permitida después de desmarcar o de anular la conciliación;
  `BANK_ACCOUNT_IN_USE`; el adjunto; auditoría; permisos por rol, y la migración en talleres existentes. Sobre MySQL
  8.4.3 local (bases descartables), antes del ajuste de los totales: `BankReconciliationTest`, `PaymentSettlementTest`,
  `CardSettlementTest`, `PaymentBatchTest`, `BankAccountTest` y `CancellationTraceTest` (51, 2463 aserciones). Pint sin
  pendientes.
* Migraciones `000112` y `000113` en MySQL 8.4.3 local: subida, `down` y subida, con los nombres de las claves foráneas.
* Concurrencia: escenario nuevo `conciliacion` en `tests/Manual/billing_concurrency.php`, en MySQL 8.4.3 local con un
  taller de demostración descartable. Procesos que marcan la misma acreditación a la vez, en las rondas pares uno que la
  anula, y otros que abren una conciliación en otra cuenta a la vez; cada cuarta ronda las marcas esperan 50 ms, así la
  anulación gana. Comprueba que haya a lo sumo una marca, que nunca quede una acreditación anulada y conciliada, y una
  sola conciliación abierta por cuenta. Antes de la corrección falló en 2 de 4 rondas (la carrera de la primera fila de
  la tabla); después, ok en 6 rondas y en 8 con la espera. `acreditacion`, `liquidacion` y `lote`, ok en 2 rondas cada uno.
* Frontend: Vitest de los archivos tocados (26, con `BankReconciliations.test.tsx`: totales de la API, arrastre, marcar
  con la fecha del extracto, desmarcar, el `409` de un movimiento ya conciliado, partidas, cierre, solo lectura,
  anulación y la lista; y `PaymentSettlementsPage.test.tsx`: la fila del lote y la acreditación conciliada sin
  "Anular"), ESLint y build.
* Revisión en el navegador (SQLite) con cajero (abre, puntea los tres tipos con una fecha del extracto distinta, anota
  una partida y cierra; sin "Anular"), administrador ("Conciliado" en la acreditación, la liquidación y el lote, sin su
  "Anular"; anula una cerrada y una abierta, y las acreditaciones vuelven a ofrecer "Anular") y recepcionista (403 en la
  lista y el detalle, sin el ítem en el menú).

### 2.199 Diseño de los reportes de pendientes, comisiones y diferencias (CON-05, 2026-12-21)

Se escribió el [diseño de CON-05](diseno-con-05.md), la última tarea de la Fase 3. Son tres reportes **de solo lectura**
sobre lo que registraron CON-02, CON-03 y CON-04: lo pendiente (sin acreditar, en aprobación, rechazado y todavía no
anulado, acreditado sin conciliar y partidas del extracto sin registro), las comisiones, retenciones y gastos bancarios,
y las diferencias entre lo cobrado y lo acreditado. No hay tablas ni columnas nuevas ni `error_code` propios: solo el
permiso `reports.settlements`, que la matriz ya preveía. El usuario lo aprobó el 2026-12-21 con las ocho preguntas de
su sección 9 respondidas según la propuesta. Solo documentación: el código llega con la entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Reportes | Tres (pendientes, comisiones y gastos, diferencias) en una pestaña "Acreditaciones" de Reportes, con un solo permiso (`reports.settlements`) | Responden a preguntas distintas con filtros distintos, y los usa la misma gente |
| P-2 Pendientes | Muestran el estado de hoy, sin fecha pasada | Reconstruir el estado de una fecha pasada exige leer la auditoría, y para trabajar no hace falta |
| P-3 Antigüedad | Hasta 7 días, de 8 a 15, de 16 a 30 y más de 30 | Una transferencia o un cheque se acreditan en días, no en meses |
| P-4 Fecha de las comisiones | La del documento (la factura-liquidación) | Es la que usa la contadora para el IVA y las retenciones (C3-D02) |
| P-5 Partidas sin registro | Las de conciliaciones vigentes, abiertas y cerradas, con el estado a la vista | Dinero sin identificar todavía, a la espera de la Fase 2B (C4-D05) |
| P-6 Diferencias en aprobación | Entran en el reporte, con su estado | Ya están cargadas y esperan una decisión |
| P-7 Acceso | Administrador y cajero | Como prevé la matriz y como las bandejas de acreditación |
| P-8 Dashboard | Sin bloque nuevo en esta entrega | El reporte de pendientes ya lo resume |

Otras decisiones del diseño: lo anulado no cuenta; las retenciones de la procesadora se informan aparte de la
comisión (C3-D02); una diferencia en contra se muestra y no se imputa (C4-D02); los gastos bancarios y las diferencias
se filtran por la fecha de acreditación (C3-D04); CSV y PDF con el mecanismo de los demás reportes; una entrega, con la
que la Fase 3 queda completa (sin el excedente de CON-03, que llega con la Fase 2B).

### 2.200 Reportes de pendientes, comisiones y diferencias (CON-05, 2026-12-21)

Entrega única del [diseño de CON-05](diseno-con-05.md) (2.199), autorizada por el usuario el 2026-12-21. Reglas vigentes
en 6.52. Con ella la Fase 3 queda completa, sin el excedente de CON-03, que llega con la Fase 2B.

* **Backend:** `SettlementReportService`, con tres reportes de solo lectura en `ReportController`
  (`GET reports/settlements/pending|fees|differences`, un `SettlementReportRequest` para los tres y el mecanismo de
  descarga de los demás reportes, con las etiquetas nuevas en `ReportExportService`). "Acreditado sin conciliar" reutiliza
  `BankReconciliationService::movementsQuery()` y `describe()` (6.51), así que la regla es la misma que la de la
  conciliación, sin el límite de un período. Permiso `reports.settlements` (administrador y cajero) en
  `RolesAndPermissionsSeeder` y en la migración `000114`. Sin tablas, columnas ni `error_code` nuevos, y sin cambios en
  los endpoints existentes.
* **Frontend:** pestaña "Acreditaciones" en `/reports` (`SettlementsReportView`), con tres vistas (Pendientes, Comisiones
  y gastos, Diferencias), los filtros de cuenta, medio, procesadora y signo, el período solo en las dos últimas
  (`isUndated`) y la descarga por la ruta de la vista (`reportPath`). La vista puede llegar en la URL
  (`?report=settlements&view=…`): la usan los botones "Ver reporte" de `/payment-settlements` y `/bank-reconciliations`.
  Las filas enlazan a la factura, al lote, a las aprobaciones y a las conciliaciones según el permiso del usuario.

Diferencias con el diseño:

* "Quién rechazó" es quien cargó la acreditación rechazada (`created_by`): el rechazo crea la fila y no hay columna
  aparte. Los usuarios se muestran por `name`, como en el resto de la API.
* El filtro `method` de los pendientes también se aplica a lo que está en aprobación y a lo rechazado; `bank_account_id`,
  a todo lo que tiene cuenta (en aprobación, rechazado, sin conciliar y partidas sin registro). Lo sin acreditar todavía
  no tiene cuenta.
* El reporte de diferencias trae `by_type` (cantidad y neto por tipo de entrada), que el diseño no detallaba.

Verificación:

* Backend: `SettlementReportTest` (8 nuevos, 735 aserciones en SQLite y 771 en MySQL 8.4.3 local, en bases temporales
  borradas al terminar): los cinco bloques de los pendientes con su antigüedad, lo anulado y lo resuelto que sale
  (anular el cobro rechazado, conciliar, acreditar el lote), lo que está en aprobación, comisiones y retenciones por la
  fecha del documento con subtotales por procesadora y gastos bancarios de sueltas y lotes, diferencias con signo, por
  tipo y con quién las aprobó (sin repetir las líneas de una liquidación), filtros inválidos, CSV y PDF, permisos por
  rol y la migración (subida, `down` y subida). `tests/Feature/Reports`, `Seeders`, `Roles` y `Access` en verde (54,
  1712 aserciones). Pint sin pendientes.
* Frontend: Vitest de los archivos tocados (`features/reports`: 11, con `SettlementsReport.test.tsx` nuevo y los casos de
  las acreditaciones en `api.test.ts`; `payment-settlements` y `reconciliation`: 18), ESLint y build.
* Revisión en el navegador (SQLite) con administrador y cajero (las tres vistas con datos cargados por la API, montos
  contra lo cargado, descarga CSV y "Ver reporte" desde Acreditaciones y Conciliaciones) y recepcionista (sin la
  pestaña, 403 en `/payment-settlements` y en los tres endpoints).

### 2.201 Diseño de los saldos a favor, los anticipos y las notas de crédito sobre lo cobrado (COB-07 a COB-09, 2026-12-21)

Se escribió el [diseño de la Fase 2B](diseno-cob-saldos.md) con las respuestas de la contadora a C-1 y C-2 (2.189). El
cambio principal respecto del plan: el anticipo **no es un saldo a favor**, porque cobrarlo hace nacer el IVA (C1-D01).
Se documenta con una factura de anticipo de la OT, y la factura final lleva una línea negativa por cada anticipo, con su
tasa, para quedar "por la diferencia" (C1-D02). El saldo a favor nace solo de una nota de crédito que supera el saldo de
una factura ya cobrada (COB-09, sin anular el pago: C2-D01) o del remanente de un lote de pago (C4-D05, lo que CON-03
dejó pendiente). Se aplica a mano a una factura del mismo cliente, con una constancia `APL-`, o se devuelve con un
comprobante `DEV-` que pasa por `client_refund` (SEG-04). `Invoice::balance()` suma las aplicaciones recibidas y los
saldos a favor nacidos de la factura, y sigue siendo la fuente única del saldo. El permiso `client-credits.store` de la
matriz no se crea: no hay alta manual de saldos. El usuario lo aprobó el 2026-12-21 con las diez preguntas de su
sección 9 respondidas según la propuesta. Solo documentación: el código llega con cada entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | Dos: primero COB-07 y COB-09, con el remanente del lote; después COB-08 | La primera cambia `balance()` y sus precargas, y conviene asentarla antes de tocar la facturación de la OT. Con C-1, COB-09 es el origen natural de los saldos |
| P-2 IVA del anticipo | La tasa del taller (10 %), editable en el borrador | Una sola línea, como cualquier factura |
| P-3 Anticipo sin cobrar entero | Se descuenta igual; lo que falta se sigue debiendo en la factura de anticipo. Un anticipo en borrador frena la factura final | El descuento es fiscal y no depende del cobro |
| P-4 Devolución en efectivo | Exige siempre una caja abierta, aunque el ajuste del taller no la exija para cobrar | El dinero sale de un cajón y tiene que entrar en el arqueo |
| P-5 Anticipo antes de la OT | No: cuelga de la OT, que nace al aprobar el presupuesto | La operación del anticipo (C1-D03) es la OT |
| P-6 Lote sin facturas | Sí: una transferencia que no se sabe imputar queda entera como saldo a favor del pagador | C4-D05: pendiente de imputación |
| P-7 Cobro suelto de más | No genera saldo a favor: sigue `PAYMENT_EXCEEDS_BALANCE` | El cajero cobra lo que se debe |
| P-8 Alertas por antigüedad | Sin alertas automáticas; filtros por antigüedad en las listas | Nada vence solo (C1-D05, C2 (6)) |
| P-9 Baja administrativa | Existe: solo el administrador, con motivo y la política `client_credit_cancel` | La resolución administrativa documentada de C2 (6) |
| P-10 Forma de la factura final | Se confirma con la contadora antes de la entrega 2 | El formato del documento impreso es fiscal |

Otras decisiones del diseño: los códigos internos `SAF-`, `APL-` y `DEV-` (series nuevas); el saldo a favor que nace de
una factura de anticipo solo se aplica a la misma OT; mientras un saldo a favor tenga uso, su origen no se anula, y el
cobro de una factura que dio origen a un saldo a favor vigente tampoco; las facturas de anticipo no cuentan como la
factura de la OT, pero sí para la entrega y las cuentas por cobrar; el anticipo del dueño nunca se descuenta de la
factura de la aseguradora (C1-D03).

### 2.202 Saldos a favor, aplicaciones y devoluciones (COB-07 y COB-09, 2026-12-22)

Entrega 1 del [diseño de la Fase 2B](diseno-cob-saldos.md) (2.201), autorizada por el usuario el 2026-12-22. Reglas
vigentes en 6.53; cambian también 6.28 (nota de crédito), 6.40 (operaciones de SEG-04) y 6.50 (lotes de pago). COB-08
(anticipos) queda para la entrega 2.

* **Backend:** tablas `client_credits`, `client_credit_applications` y `client_refunds`, y la columna
  `payment_batches.credit_remainder_amount` (migración `000115`); permisos `client-credits.index|show|apply|refund`
  (administrador y cajero), `client-credits.cancel|approve-cancel` y `client-refunds.approve` (administrador) en la
  `000116` y en `RolesAndPermissionsSeeder`. Series `SAF-`, `APL-` y `DEV-`. `ClientCreditService` concentra aplicar,
  devolver (con `client_refund` y caja abierta si es en efectivo), dar de baja (`client_credit_cancel`), anular
  aplicaciones y devoluciones, y los saldos que nacen de una nota de crédito o del remanente de un lote.
  `ClientCreditController` expone la lista (filtros por estado, origen, cliente y antigüedad), el detalle, las acciones y
  la constancia PDF de la devolución. `Invoice::balance()` suma las aplicaciones recibidas y los saldos a favor nacidos de
  la factura (`balanceSums()` para las listas) y las precargas de los servicios que lo usan se ampliaron. La nota de
  crédito ya no rechaza lo que supera el saldo (`CREDIT_NOTE_EXCEEDS_BALANCE` se retira): el excedente pasa a saldo a
  favor. El lote acepta `credit_remainder` con cero o una factura. El estado de cuenta (6.42) muestra las aplicaciones y
  los saldos nacidos, y el disponible del cliente; el resumen de la sesión de caja, las devoluciones.
* **Frontend:** `/client-credits` (lista y detalle, ítem "Saldos a favor" del menú Caja) con aplicar, devolver, dar de
  baja y anular; tarjeta "Saldos a favor" y filas nuevas del cobro en el detalle de la factura; el excedente de la nota de
  crédito avisado antes de registrarla; la marca del remanente en el formulario del lote y el saldo en su detalle; el
  disponible en el estado de cuenta del cliente; las devoluciones en el detalle de la sesión de caja; y el enlace al saldo
  desde las aprobaciones.

Diferencias con el diseño:

* `INVOICE_HAS_CREDIT_APPLICATIONS` (409, nuevo): una factura emitida con aplicaciones vigentes no se anula; primero se
  anulan las aplicaciones. El diseño no cubría ese caso.
* `CLIENT_CREDIT_DATE_INVALID` (422, nuevo): la fecha de la aplicación o de la devolución no puede ser anterior a la del
  saldo, ni la de la aplicación a la emisión de la factura.
* La etiqueta de `client_credit_cancel` es "Dar de baja un saldo a favor": "anular" se reserva para la anulación con el
  origen.
* Sin seeders de ejemplo para los saldos a favor, como en CON-02 a CON-05: la demo no cambia.
* La concurrencia en MySQL mostró que, después de una lectura común en la misma transacción, la suma de las aplicaciones
  podía salir de una foto vieja (REPEATABLE READ) y una nota se anulaba con su saldo ya aplicado. El saldo se bloquea con
  sus aplicaciones y devoluciones (`lockCredit`, lectura bloqueante) y la guarda de la regla 14 lee con `sharedLock`.

Verificación:

* Backend: `ClientCreditTest` (8 nuevos) y el caso nuevo del remanente en `PaymentBatchTest`; ajustados `CreditNoteTest`,
  `OperationApprovalTest` y `CancellationTraceTest`. Las carpetas afectadas (`Invoices`, `Payments`, `Cash`, `Clients`,
  `Reports`, `OperationApprovals`, `Collections`, `Claims`, `Documents`, `Notifications` y `Vehicles`) en verde (306, 9933
  aserciones), y después de la corrección de los bloqueos `ClientCredits`, `PaymentBatchTest`, `CreditNoteTest`,
  `OperationApprovals`, `Audit`, `Access`, `Roles` y `Seeders` (84, 2637 aserciones), en SQLite. Migraciones `000115` y
  `000116` en MySQL 8.4.3 local (subida, `down` y subida). Concurrencia en MySQL 8.4.3, en bases temporales borradas al
  terminar: el escenario nuevo `saldo` (aplicar, devolver y anular la nota a la vez) falló antes de la corrección y pasó
  8 de 8 rondas después; `nota`, `lote` y `pagos` en verde. Pint sin pendientes.
* Frontend: Vitest de los archivos tocados en verde (`ClientCredits.test.tsx` nuevo, 5; lotes, facturas, cajas, clientes
  y aprobaciones), ESLint y build.
* Revisión en el navegador (SQLite) con administrador y cajero: lista y detalle de los saldos (con "Dar de baja" y las
  anulaciones solo para el administrador), las facturas de origen y de destino con sus montos y saldos, el lote con
  remanente, el estado de cuenta con el disponible, los formularios de aplicar, devolver en efectivo (aviso sin caja
  abierta) y el lote con la marca del remanente; recepcionista con 403 en `/client-credits` y su detalle.

### 2.203 Confirmación de la contadora sobre la factura final con anticipos (P-10, 2026-12-22)

El usuario informó el 2026-12-22 que la contadora confirmó, sin cambios, la forma de la factura final que propuso el
[diseño](diseno-cob-saldos.md) (P-10, regla 19): una línea de descuento por cada factura de anticipo emitida de la misma OT
y el mismo cliente, por su total menos sus notas de crédito, en negativo, con la misma tasa de IVA del anticipo y el
número de su factura en la descripción; el usuario no la elige ni la edita. Con eso la entrega 2 (COB-08) queda sin
bloqueo, y el usuario la autorizó ese mismo día.

### 2.204 Anticipos con factura de anticipo y factura final por la diferencia (COB-08, 2026-12-22)

Entrega 2 del [diseño de la Fase 2B](diseno-cob-saldos.md) (2.201), autorizada por el usuario el 2026-12-22 con la forma de
la factura final confirmada por la contadora (2.203). Reglas vigentes en 6.54. Con ella la Fase 2B queda completa.

* **Backend:** migración `000117` (`invoices.kind`, `standard` o `advance`, con el índice `work_order_id, kind`, e
  `invoice_items.advance_invoice_id`), enum `InvoiceKind`, `AdvanceInvoiceService` (alta del borrador, responsables,
  líneas de descuento, control por tasa y lista) y `AdvanceInvoiceController` (`POST work-orders/{id}/advance-invoices`,
  `GET advance-invoices`). `InvoiceService` agrega las líneas de descuento al generar la factura de la OT y la del
  reparto, rechaza editarlas y, en un anticipo, mantiene el importe con IVA al cambiar la tasa. Las facturas de anticipo
  quedan fuera de `currentInvoice(s)` de la OT y de `WORK_ORDER_ALREADY_INVOICED`. Notas de crédito y anulación de un
  anticipo descontado se rechazan; el saldo a favor que nace de un anticipo guarda la OT; la entrega exige cobrado un
  anticipo de contado; el resumen del siniestro y el historial de la factura muestran el tipo.
* **Frontend:** tarjeta "Anticipos" en el detalle de la OT (lista con su estado, saldo y factura que lo descuenta, y el
  modal para generarlo: cliente, importe con IVA, tasa y descripción); en el detalle de la factura, el tipo en el
  pretítulo y la tarjeta, el aviso del anticipo (en borrador, pendiente o descontado), la línea de descuento con el enlace
  al anticipo y sin edición, y sin "Anular" ni notas de crédito en un anticipo descontado; pantalla `/advance-invoices`
  (ítem "Anticipos" del menú Caja, `invoices.index`) con filtros por estado y descuento, la OT y su estado y la antigüedad
  de los pendientes.

Diferencias con el diseño:

* `ADVANCE_EXCEEDS_INVOICE` se controla **por tasa de IVA**, no solo sobre el total: un anticipo al 5 % no puede bajar de
  una factura final que no tiene esa tasa, porque su base gravada quedaría negativa. El mensaje dice el excedente y la tasa.
* `ADVANCE_LINE_NOT_EDITABLE` (422, nuevo): la línea de descuento no se edita. El diseño decía que el usuario no la edita,
  sin código.
* Tampoco se anula una nota de crédito de un anticipo descontado (`ADVANCE_ALREADY_DEDUCTED`): cambiaría el importe que la
  factura final ya descontó.
* Responsables a los que se les puede facturar un anticipo: el dueño y, con reparto, la aseguradora del siniestro y los
  clientes del reparto confirmado (el diseño decía "con porción en el reparto vigente o en el presupuesto"). Al cliente
  con su factura final vigente no se le ofrece (`advance_clients`).
* Condición del anticipo: a crédito con el plazo de la aseguradora si el cliente es una aseguradora, al contado si no.
* Sin permiso nuevo: la lista usa `invoices.index`, así que la recepcionista también la ve (como las facturas).
* Sin seeders de ejemplo: la demo no cambia.
* La concurrencia en MySQL mostró dos problemas que SQLite no muestra. Anular un anticipo mientras se generaba la factura
  final hacía un deadlock: el cambio de estado reescribe el índice `(work_order_id, status)` y MySQL bloquea la OT para
  comprobar la clave foránea, después de la factura. Emitir o anular una factura de anticipo bloquea ahora primero su OT
  (el orden de la regla 25), y el índice nuevo no lleva `status`. Además, la guarda del anticipo descontado leía las líneas
  con una subconsulta, que no hereda el bloqueo de la consulta exterior y salía de una foto vieja: se anulaba el anticipo
  ya descontado. Se lee en dos consultas con `sharedLock`.

Verificación:

* Backend: `AdvanceInvoiceTest` (5 nuevos) y `AdvanceAllocationTest` (1 nuevo, siniestro con anticipo del dueño y entrega);
  las carpetas afectadas (`Invoices`, `Deliveries`, `Claims`, `ClientCredits`, `WorkOrders`, `Audit`, `Access`, `Roles`,
  `Seeders`, `Reports` y `Vehicles`) en verde (287, 9461 aserciones), en SQLite, y `AdvanceInvoiceTest` otra vez después
  de la corrección de `advance_clients`. La CI sobre MySQL encontró que `advance_clients` usaba `distinct()` sobre una
  relación ordenada por `id`, que MySQL rechaza y SQLite no; se quitó (los repetidos ya se descartan en PHP) y `Claims`,
  `Invoices`, `Deliveries`, `WorkOrders`, `ClientCredits` y `Vehicles` pasaron en MySQL 8.4.3 local (225 tests, 7636
  aserciones). Migración `000117` en MySQL 8.4.3 local (subida, `down` y subida). Concurrencia en MySQL 8.4.3, en
  bases temporales borradas al terminar: el escenario nuevo `anticipo` (generar la factura final contra notas de crédito
  y la anulación del anticipo) falló antes de las correcciones y pasó 8 de 8 rondas después, con los tres resultados
  (gana la anulación, gana la nota o gana la factura final); `emision`, `nota` y `saldo` en verde. Pint sin pendientes.
* Frontend: Vitest de `src/features/invoices` en verde (27, con `WorkOrderAdvances.test.tsx` nuevo y los casos de
  anticipo del detalle), ESLint y build.
* Revisión en el navegador (SQLite) con administrador, cajero y recepcionista: el modal y el borrador del anticipo, el
  anticipo descontado con su aviso y sin acciones, la factura final con la línea negativa (583.000 − 50.000 = 533.000) y
  sin edición, la tarjeta de la OT y la lista con sus filtros; la recepcionista ve la lista y la tarjeta sin el botón. La
  revisión encontró que se ofrecía un anticipo al cliente que ya tenía su factura final; se corrigió `advance_clients`.

### 2.205 Diseño de la gestión financiera de aseguradoras (ASE-01 a ASE-03, 2026-12-22)

Se escribió el [diseño de la Fase 5](diseno-ase.md): el estado de cuenta por aseguradora (ASE-01), su cobranza (ASE-02) y
el reporte de aseguradoras (ASE-03). Como la aseguradora está vinculada 1:1 a un cliente empresa, la fase **no crea
saldos, tablas, columnas ni `error_code`**: reutiliza el estado de cuenta del cliente (COB-05), las gestiones (COB-06),
los lotes (CON-03) y el resumen del siniestro (M11), y les suma el contexto del siniestro. Solo se crean los permisos
`insurers.statement` y `reports.insurers` que la matriz ya preveía (migración `000118`). El reporte reutiliza los cálculos
de `reports/claims` y `reports/receivables`, así que sus totales cuadran con ellos. El usuario lo aprobó el 2026-12-22 con
las nueve preguntas de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con cada entrega.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Entregas | Dos: ASE-01 y ASE-02 juntas; después ASE-03 | Las dos primeras comparten la ficha de la aseguradora; el reporte es independiente |
| P-2 Ficha de la aseguradora | Tarjetas, como la ficha del cliente, en lugar de la pestaña "Cuenta" del plan | La ficha no tiene pestañas y la del cliente ya resolvió lo mismo con tarjetas |
| P-3 Saldo por siniestro | Sí, debajo de las facturas pendientes | La aseguradora paga y reclama por siniestro |
| P-4 Aseguradora eliminada | Sin estado de cuenta desde la aseguradora (`404`); sí desde su cliente | Como el resto de la ficha; el saldo no se pierde |
| P-5 Contacto de la gestión | Se guarda el nombre como texto; el formulario sugiere los contactos de la aseguradora | Sin columna nueva; la gestión es un registro de lo que pasó y no cambia si el contacto cambia |
| P-6 Período del reporte | Siniestros con la fecha del siniestro en el período | Igual que `reports/claims`, para que los totales cuadren |
| P-7 Tiempo de autorización | Días corridos del envío a la primera respuesta (versión 1, de cualquier resultado); sin fecha de envío, "sin dato" | Mide cuánto tarda la aseguradora en responder; el riesgo del plan pide no contar cero |
| P-8 Días de cobro | De la emisión al movimiento que saldó la factura, solo las saldadas; las pendientes, aparte con su atraso | Mide el tiempo real de cobro, comparable con el plazo de pago |
| P-9 Rentabilidad | La de la OT entera (cierre económico), aclarado en pantalla, solo con `work-orders.view-economics` | El cierre económico es por OT; prorratear costos por porción no tiene una base confiable |

### 2.206 Estado de cuenta y cobranza por aseguradora (ASE-01 y ASE-02, 2026-12-22)

Entrega 1 del [diseño de la Fase 5](diseno-ase.md) (2.205), autorizada por el usuario el 2026-12-22. Reglas 6.55.

* **Estado de cuenta (ASE-01):** `InsurerStatementService` envuelve `ClientStatementService::build` con el cliente de la
  aseguradora, así que no tiene saldos propios. Suma el siniestro de cada factura, la antigüedad por tramos (sobre las
  mismas facturas pendientes del resumen), el plazo de pago y el saldo por siniestro. Controller y ruta nuevos
  (`InsurerStatementController`, `insurers.statement`); reutiliza `ClientStatementRequest`. El CSV y el PDF
  (`pdf.insurer-statement`) son propios; para no repetir el período y el formato de los números,
  `ClientStatementService::periodLabel` y `csvValue` pasaron de privados a públicos.
* **Cobranza (ASE-02):** sin tabla ni permiso nuevos. `GET collection-actions` suma el filtro `recipient_type` y, en cada
  gestión, `client.insurer` e `invoice.claim` (campos adicionales). El recordatorio de seguimiento enlaza a la
  aseguradora vigente (`subject.type = insurer`, nuevo en la bandeja del frontend). En el frontend: tres tarjetas en la
  ficha de la aseguradora (estado de cuenta, gestiones con los contactos sugeridos y lotes de pago con "Registrar lote"),
  el filtro "Destinatario" y la marca "Aseguradora" en "Cobranza", y el pagador elegido por `?client_id=` en el alta del
  lote.
* **Número del siniestro en el lote:** la revisión en el navegador mostró que el formulario del lote identificaba la
  factura con el código interno (`SIN-…`), mientras la ficha usaba el número de la aseguradora. A pedido del usuario, las
  facturas pendientes de `reports/receivables` con `client_id` suman `claim_number` (campo adicional; el CSV y el PDF ya
  tenían la etiqueta) y el formulario lo muestra, con el código si falta.
* **Permisos:** `insurers.statement` y `reports.insurers` para el administrador y el cajero (seeder y migración
  `000118`); `reports.insurers` no se usa hasta ASE-03.

Verificación:

* Backend (SQLite): `InsurerStatementTest` (6) e `InsurerCollectionTest` (3) nuevos; `tests/Feature/Collections`,
  `Clients`, `Insurers`, `Roles`, `Seeders`, `Access`, `Notifications`, `PaymentSettlements`, `InsurerReportsTest` e
  `InsurerNotificationTest` en verde (159 tests, 4824 aserciones). Después de `claim_number`: `InsurerStatementTest`,
  `ClientStatementTest`, `InsurerReportsTest` y `PaymentBatchTest` (29, 1628 aserciones). Los 9 nuevos pasaron en MySQL
  8.4.3 local, en bases temporales borradas al terminar (331 aserciones), con la migración `000118` (subida, `down` y
  subida), antes de `claim_number`. Pint sin pendientes.
* Frontend: Vitest de `insurers` y `collections` (17, con `InsurerStatementCard.test.tsx` nuevo y el caso de los contactos
  sugeridos) y, después de `claim_number`, de `payment-batches`, `clients` y `reports` (32); ESLint y build.
* Revisión en el navegador (SQLite) con administrador y cajero (la ficha con las tres tarjetas, registrar una gestión,
  "Cobranza" filtrada por aseguradoras y por clientes, "Registrar lote" con el pagador elegido) y con recepcionista y jefe
  de taller (la ficha sin las tarjetas y `403` en "Cobranza"). El número de siniestro en el lote se agregó después de la
  revisión y no se volvió a mirar en el navegador.

### 2.207 Reporte de aseguradoras (ASE-03, 2026-12-23)

Entrega 2 del [diseño de la Fase 5](diseno-ase.md) (2.205), autorizada por el usuario el 2026-12-23. Cierra la Fase 5.
Reglas 6.56.

* **Sin cálculos de dinero propios:** `InsurerReportService` agrupa por aseguradora las filas de
  `ClaimSummaryService::report` (`reports/claims`), así que los montos y sus totales coinciden con ese reporte; el bloque a
  hoy sale de `ReportService::receivables`. Los días de cobro toman las facturas del bloque de facturación del resumen de
  cada siniestro. Endpoint en `ReportController::insurers`, con `InsurersReportRequest`; las etiquetas del CSV y el PDF,
  en `ReportExportService`. Sin tablas, columnas, permisos ni `error_code` nuevos.
* **Precisiones al diseño, al implementar (no son decisiones de negocio nuevas):**
  * El tiempo de autorización mide los presupuestos no cancelados con líneas a cargo de la aseguradora: son los únicos
    a los que se les puede registrar el envío (`BUDGET_INSURER_SEND_NOT_ALLOWED`). La fecha de envío nunca es posterior
    a la primera decisión (SIN-01), así que no hay días negativos.
  * Los motivos de rechazo cuentan las autorizaciones vigentes de presupuestos no cancelados, como el bloque de
    presupuestos del resumen del siniestro. Las líneas anteriores a SIN-03 no tienen motivo: van como "Sin motivo
    registrado".
  * Una factura queda saldada con saldo cero; su fecha es la más tardía de sus cobros, notas de crédito, retenciones y
    aplicaciones vigentes (las fechas de `FinancialLedgerQuery`).
  * Con `insurer_id`, el bloque a hoy suma solo esa aseguradora; sin filtro, sus totales son los de `reports/receivables`.
  * La rentabilidad cuenta cada OT una vez, aunque dos siniestros compartan la recepción.
* **Frontend:** pestaña "Aseguradoras" en `/reports` (`InsurersReportView`): indicadores, tabla por aseguradora,
  motivos de rechazo (en total y por aseguradora), cuentas por cobrar a hoy y, si el backend la manda, la rentabilidad.
  El filtro de aseguradora de "Siniestros" vale también aquí; el de estado, no. "Sin dato" en vez de cero cuando no hay
  medición.
* **Observación de la revisión en el navegador:** en los datos de ejemplo, lo facturado a la aseguradora (1.650.000) no
  es cobrado (0) más saldo (1.605.000): la diferencia es una retención. Es la definición de `reports/claims`, donde lo
  cobrado no incluye las retenciones (6.30); el reporte la reutiliza sin cambios.

Verificación:

* Backend (SQLite): `InsurerReportTest` (5, nuevo): montos con datos conocidos (69,23 % autorizado, diferencia,
  totales iguales a `reports/claims`), tiempo de autorización sin fecha de envío ("sin dato") y medido (4 días), días de
  cobro solo con la factura saldada (10 días), motivos de rechazo, el bloque a hoy igual a `reports/receivables`,
  siniestro cancelado y aseguradora eliminada, filtro `insurer_id`, período sin datos, validación, rentabilidad solo con
  `work-orders.view-economics` (JSON, CSV y PDF) y permisos por rol. Con `tests/Feature/Reports`, `Access`, `Roles`,
  `Seeders`, `Insurers` e `InsurerReportsTest`: 76 tests, 2482 aserciones. Pint sin pendientes. `InsurerReportTest` también
  en MySQL 8.4.3 local (218 aserciones), en bases temporales borradas al terminar.
* Frontend: Vitest de `src/features/reports` (14, con `InsurersReport.test.tsx` nuevo), ESLint y build.
* Revisión en el navegador (SQLite) con el administrador (período amplio, filtro de aseguradora, enlace a la ficha,
  rentabilidad, CSV y PDF), el cajero (sin la rentabilidad, CSV y PDF) y la recepcionista (sin la pestaña). La revisión
  corrigió dos plurales ("1 cerrado", "1 factura").

### 2.208 Diseño de la validación integral (VAL-01 a VAL-07, 2026-12-23)

Se escribió el [diseño de la Fase 6](diseno-val.md), la última de la línea FCS: la validación de las Fases 0 a 5 en
conjunto. **No agrega funciones, tablas, rutas, permisos ni `error_code`**: agrega dos tests (permisos por endpoint
contra la matriz, VAL-03, y aislamiento de los avisos entre talleres, VAL-04), un comando de solo lectura
(`integrity:check`, VAL-05), un script de volumen (VAL-06) y corridas más amplias de lo que ya existe (VAL-01, VAL-02 y
VAL-07). La fase valida y no corrige en silencio: cada hallazgo se corrige en su propia rama, con autorización, o pasa a la
deuda técnica. El relevamiento encontró que los tests de `Tenancy` reemplazan el trabajo de los avisos en lugar de
correrlo, que `OPERATION_APPROVAL_SELF` se prueba en 2 de las 9 operaciones sensibles y que `reports/insurers` recalcula
las cuentas por cobrar una vez por aseguradora, además de R-5. El usuario lo aprobó el 2026-12-23 con las ocho preguntas
de su sección 9 respondidas según la propuesta. Solo documentación: el código llega con cada entrega, en cuatro.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 Evidencia de VAL-01 | La corrida de la CI sobre el commit de `main` que cierra la fase, sin corrida local completa | La CI corre la suite sobre MySQL 9.7, la versión de producción; la local usa 8.4.3 |
| P-2 Anexo ruta por rol | No se agrega a la matriz | El test de VAL-03 lo garantiza; un anexo quedaría viejo con cada ruta nueva |
| P-3 Dónde corre VAL-05 | En el servidor, sobre una copia del piloto restaurada en una base temporal (`synctaller_<taller>_val`) que se borra al terminar | Los datos personales no salen del servidor y la revisión no toca la base en uso |
| P-4 Efectivo sin sesión | Con `cash_session_required` apagado se informa aparte; no es un hallazgo | D-07a lo permite |
| P-5 Volumen de VAL-06 | El del piloto, contado por el usuario en el servidor con una consulta de solo lectura que se prepara con la entrega 3 | Un volumen inventado no dice si el piloto va a tener problemas |
| P-6 Umbral de VAL-06 | Menos de 3 segundos y de 128 MB de memoria pico, con 10 veces el volumen del piloto | Deja margen para el crecimiento del piloto y de los talleres nuevos |
| P-7 Corrección de R-5 | Si no cumple el umbral, entra en la fase como entrega aparte con su diseño, antes del cierre | La fase no cierra con un problema de rendimiento conocido; la respuesta no cambia |
| P-8 Deuda #33 | Fuera de VAL-02: sigue en la deuda técnica | No está en el plan ni es un flujo financiero de FCS |

### 2.209 Permisos por endpoint y aislamiento de los avisos (VAL-03 y VAL-04, 2026-12-23)

Entrega 1 de la Fase 6 ([diseño](diseno-val.md)): dos tests nuevos, sin cambios en el código de la aplicación. Ninguno
encontró un error: los roles sembrados coinciden con la matriz y los avisos de un taller no salen de otro.

**VAL-03**, `tests/Feature/Access/EndpointPermissionTest.php`, con la [matriz](matriz-permisos.md) como dato en
`tests/Fixtures/permission-matrix.php` (149 permisos):

* Los cinco roles del taller reciben exactamente los permisos de la matriz, y cada uno existe.
* Toda ruta de `/api` (400) tiene un `permission:` que existe, salvo 14 con su motivo: el login y el logo (públicas), las
  del propio usuario (`me/*`, `logout`, `cash-sessions/current`) y decidir o retirar una solicitud de SEG-04, que el
  servicio controla con el `approve-*` de la operación.
* Cada rol recibe `403 FORBIDDEN` en cada ruta cuyo permiso no tiene (más de 1000 combinaciones), y ningún rol del taller
  pasa por las 16 anulaciones financieras.
* En las 9 operaciones sensibles, quien pidió la solicitud recibe `403 OPERATION_APPROVAL_SELF` al aprobarla y al
  rechazarla, aunque sea administrador; sin el `approve-*`, `403 FORBIDDEN`. Hasta ahora se probaba en 2.

**VAL-04**, `tests/Feature/Tenancy/ReminderIsolationTest.php`: dos talleres reales con los mismos ids corren los avisos
reales (`NotificationReminderService`) por la cola `database` de la central y un worker. El taller A solo da el aviso de
timbrado; el B solo el email de la factura vencida de su aseguradora y el seguimiento de cobranza. Con su propio umbral
(5 días contra 30), el timbrado de B no avisa, y el email de B no sale con el remitente de A.

| Decisión | Resolución | Motivo |
|---|---|---|
| Cómo probar el 403 | Sin resolver los modelos de la ruta (`SubstituteBindings` fuera), con `1` en cada parámetro, en lugar de un documento real por ruta | Con un id inexistente la ruta responde 404 antes de mirar el permiso; así el middleware real se prueba en todas las rutas, no solo en las anulaciones, sin armar 16 documentos distintos |
| Solicitudes de VAL-03 | Creadas directamente, sobre un documento que no existe | El control de la autoaprobación está antes de tocar el documento; la decisión completa con documento real ya la prueban los tests de SEG-04 |
| Cola de VAL-04 | `database` y un worker, no `sync` | Con `sync` el job corría en el taller que dejó activo el comando: quitar `RunsInTenant` no hacía fallar el test |
| Límite conocido | No detecta una ruta protegida con otro permiso existente (por ejemplo, el alta con el de consulta) | Haría falta la tabla ruta por rol, que P-2 descartó; en las anulaciones sí lo detecta, porque el test fija las 16 |

Cada comprobación se probó quitándola: un `*.cancel` en el cajero, el control de la autoaprobación, una ruta sin
permiso, un permiso mal escrito, la vuelta atrás de la configuración del taller y `RunsInTenant` hacen fallar el test que
la cubre. El test de VAL-03 suma unos 35 segundos a la suite, casi todos en el recorrido de rutas por rol.

Comprobaciones (corrida local en la rama `test/val-03-04-permisos-y-avisos`, sin la suite completa):

* Backend (SQLite): `tests/Feature/Access` (26, 4551 aserciones, con `EndpointPermissionTest`: 5 nuevos), `Roles` (2),
  `OperationApprovals` (12, 338), `Notifications` (17, 287) y `Tenancy` (138, 2848, con `ReminderIsolationTest`: 1
  nuevo); Pint sin pendientes.
* Sin cambios en el frontend ni en pantallas: sin revisión en el navegador.

### 2.210 Revisión de integridad de un taller (VAL-05, 2026-12-23)

Entrega 2 de la Fase 6 ([diseño](diseno-val.md)): el comando `integrity:check` (`IntegrityCheckService`, reglas 6.57).
Revisa en solo lectura los saldos, el reparto, el efectivo sin sesión de caja y la copia del emisor de cada taller, o de
una copia restaurada con `--database`. El procedimiento sobre el servidor quedó en el runbook de
[producción](produccion.md#runbook-procedimientos-operativos), "Revisar la integridad de un taller". Falta correrlo
sobre una copia del piloto: lo hace el usuario después del despliegue, y su resultado se registra aparte.

| Decisión | Resolución | Motivo |
|---|---|---|
| Comparaciones del saldo | Solo contra el estado de cuenta del cliente (`FinancialLedgerQuery`), que arma los movimientos documento por documento. Se quitaron las previstas contra `balanceSums`, contra `reports/receivables` y contra `paymentStatus()` | Las tres salen de `Invoice::balance()`: no podían fallar sin que fallara también la fórmula que comparan |
| Ajuste `cash.session_required` | Se lee la fila de `system_settings` del taller; sin fila, el valor del `.env` | Desde la consola, activar el taller no aplica sus ajustes (lo hace `TenantRuntime::ensureReady()` en los requests y los jobs): leyendo la configuración, el comando habría ocultado los cobros sin sesión de un taller que la exige. Lo encontró el test |
| Cortes de fecha | Salen de los datos: la primera sesión de caja, la última modificación del ajuste y el primer documento con copia del emisor | Las fechas de despliegue de cada taller no están en su base; con los datos, lo anterior a cada cambio queda como esperable sin una lista a mano |
| Copia de la base | La copia se activa solo en memoria; su nombre termina en `_val` y no puede ser la base de ningún taller | El taller sigue en su base mientras se revisa la copia, y un error de tipeo no apunta a la base en uso |
| Solo lectura | Transacción que siempre se revierte, con el motor en solo lectura | Una escritura por error falla en el motor, no depende de que el código no la haga |

Cada revisión se probó quitándola: el saldo negativo, la factura anulada con documentos vigentes, la comparación con el
estado de cuenta, la sesión obligatoria, la copia del emisor posterior, el modo de solo lectura y el cambio de base con
`--database` hacen fallar el test que la cubre. En MySQL 8.4.3, con `SET SESSION TRANSACTION READ ONLY` el `INSERT` falla
(`ERROR 1792`) y, al volver a `READ WRITE`, la base acepta escrituras. En MySQL, el test que comprueba que la revisión no
cambia nada listaba las tablas de todas las bases del servidor: ahora lista solo las de la base del taller.

Comprobaciones (corrida local en la rama `feature/val-05-integridad`, sin la suite completa):

* Backend (SQLite): `tests/Feature/Integrity` (7 nuevos, 165 aserciones), `Claims` (94, 3000), `Invoices` (84, 2986),
  `Payments` (15, 474), `Cash` (18, 478), `ClientCredits` (8, 524), `Reports` (19, 1328) y `Tenancy` (141 corridas,
  2867, con `IntegrityCheckDatabaseTest`: 3 nuevos); Pint sin pendientes.
* `tests/Feature/Integrity` en MySQL 8.4.3 local (7 tests, 165 aserciones), en bases temporales borradas al terminar.
* Sin cambios en el frontend ni en pantallas: ESLint sin errores y sin revisión en el navegador.

### 2.211 Resultado de la revisión de integridad en el servidor (VAL-05, 2026-12-23)

El usuario corrió `integrity:check` en el servidor el 2026-12-23, con la release `20261223151857-02acaa1`, siguiendo el
runbook de [producción](produccion.md#runbook-procedimientos-operativos) ("Revisar la integridad de un taller"). Las
copias se armaron con un respaldo hecho en el momento (`tenants:backup --tenant=N`), no con el de la noche, y se
borraron al terminar. **Ningún hallazgo:** VAL-05 queda COMPLETADO.

| Corrida | Resultado |
|---|---|
| Piloto (taller #2), copia `synctaller_autopora_val` del respaldo `2026-12-23-152503` | Código 0. Sin facturas emitidas ni anuladas (0 de 0 clientes), sin efectivo sin sesión ni documentos sin copia del emisor; reparto sin hallazgos. `claims:check-allocations --tenant=2` sobre su base, también código 0 |
| Taller #1 (de prueba), copia `synctaller_prueba_val` del respaldo `2026-12-23-170147` | Código 0. 19 facturas de 11 clientes; 6 registros en efectivo sin sesión (2.729.000, del 2026-09-07 al 2026-11-14) esperables, anteriores a la primera sesión de caja (2026-12-23 16:39:35); 21 documentos sin copia del emisor esperables, anteriores al primero con copia (2026-12-23) |

| Decisión | Resolución | Motivo |
|---|---|---|
| Cómo cerrar VAL-05 con el piloto sin facturas | El usuario decidió completar la prueba en el taller #1, no facturar en el piloto | Las facturas del piloto son registros fiscales reales: consumen su timbrado y no se borran. Sin facturas, en el piloto solo se pudo revisar el reparto |
| Recorrido en el taller #1 | En la app de producción, antes del respaldo: primera sesión de caja, sesión obligatoria encendida, factura `001-001-0000019` emitida (guarda la copia del emisor), cobro parcial en efectivo con la caja abierta y nota de crédito | Cada revisión del comando tiene datos cargados por la app, en MySQL de producción, y no solo los de los tests |

Con la caja cerrada y la sesión obligatoria encendida, la app rechazó otro cobro en efectivo: «Para operar en efectivo
hay que abrir una caja: no tiene ninguna caja abierta en la que esté autorizado.» La revisión lo confirma del lado de
los datos: el cobro nuevo tiene sesión y no aparece entre los registros en efectivo sin sesión.

Observaciones de la corrida:

* El despliegue aplicó 16 migraciones en cada taller: hasta ese día el servidor no tenía lo hecho en las fases recientes.
  Por eso el taller #1 no tenía ningún documento con copia del emisor antes de la factura de la prueba.
* Antes de la corrida sobre las copias, el comando se corrió una vez sobre las bases en uso de los dos talleres (sin
  `--database`), con los mismos resultados. Es de solo lectura y no cambió nada, pero se apartó de lo decidido en P-3
  (revisar una copia).

### 2.212 Volumen de los reportes de saldos (VAL-06, 2026-12-23)

Entrega 3 de la Fase 6 ([diseño](diseno-val.md)): el script `backend/tests/Manual/receivables_volume.php` y sus mediciones, sin
cambios en el código de la aplicación. **R-5 se confirma:** seis de los siete endpoints medidos no cumplen el umbral de P-6, y ya
fallan con 5000 facturas. La corrección es una entrega aparte, con su diseño (P-7).

**Conteo del piloto (P-5):** el usuario corrió `receivables_volume_count.sql` en el servidor el 2026-12-23. El piloto tiene 1
cliente, 2 recepciones (la última del 2026-12-06), 1 OT completada y ninguna factura: no sirve como base ni para proyectar.

| Decisión | Resolución | Motivo |
|---|---|---|
| Volumen (reemplaza lo decidido en P-5 y P-6) | Fijo: 50 000 facturas, 5000 clientes y 30 aseguradoras, la alternativa de P-5, con dos escalones previos de 5000 y 15 000. Decisión del usuario del 2026-12-23 | 10 veces el volumen del piloto es cero; los escalones muestran desde qué tamaño falla |
| Umbral | Sin cambios: menos de 3 segundos y de 128 MB por endpoint, exigido con 50 000 facturas | El de P-6 |
| Ritmo de los datos | 600 facturas por mes hacia atrás desde hoy, en los tres escalones | El volumen alarga la historia y no el mes en curso: así se ve solo el efecto de R-5 |
| Cómo se mide | Por el endpoint real (token y permisos), un proceso por medición y la mediana de tres; una sola corrida si pasa de 9 segundos | La memoria pico es la de una petición, y repetir no cambia una falla clara |

Segundos y memoria pico por escalón (MySQL 8.4.3 y PHP 8.5.13 locales, en una notebook de 2,2 GHz):

| Endpoint | 5000 facturas | 15 000 facturas | 50 000 facturas | Umbral |
|---|---|---|---|---|
| `reports/receivables` (JSON) | 7,1 s, 130 MB | 22,8 s, 310 MB | 75,2 s, 978 MB | No cumple |
| `reports/receivables` (CSV) | 7,2 s, 130 MB | 23,3 s, 310 MB | 73,8 s, 978 MB | No cumple |
| `reports/receivables` (PDF) | 14,5 s, 150 MB | 28,5 s, 324 MB | 79,3 s, 990 MB | No cumple |
| Estado de cuenta del cliente (50, 150 y 500 facturas) | 0,5 s, 38 MB | 0,7 s, 40 MB | 1,6 s, 46 MB | Cumple |
| Estado de cuenta de la aseguradora (375, 1125 y 3750 facturas) | 3,1 s, 48 MB | 4,8 s, 70 MB | 14,2 s, 160 MB | No cumple |
| `reports/insurers` (mes en curso) | 32,1 s, 134 MB | 41,5 s, 314 MB | 110,3 s, 982 MB | No cumple |
| `dashboard` (administrador) | 5,9 s, 98 MB | 13,0 s, 222 MB | 52,5 s, 662 MB | No cumple |

* **Efecto en producción:** los segundos dependen de la máquina y el servidor puede ser más rápido; la memoria, mucho menos.
  PHP-FPM tiene un límite de 256 MB (`deploy/php-fpm/synctaller.conf`): interpolando, `reports/receivables` dejaría de
  responder (`500`) cerca de las 12 000 facturas emitidas y el tablero, cerca de las 17 700. Son unos 10 y 15 años con 100
  facturas por mes, o 20 y 30 meses con 600. El piloto no está cerca.
* **Causa de R-5:** el tiempo no está en las consultas (5,9 de 75,2 segundos) sino en armar en memoria todas las facturas emitidas
  con sus relaciones, cuando solo 1225 de 50 019 tienen saldo.
* **Precargar las sumas no alcanza:** `Invoice::balanceSums` sobre las 50 000, aun sin modelos, tarda 6 segundos y llega a 250 MB.
  La corrección que esbozaba el diseño tiene que dejar en SQL también el filtro de las que tienen saldo.
* **Hallazgo aparte de R-5:** `reports/insurers` hace 6494 consultas para los 140 siniestros del mes, con cualquier volumen: 17
  segundos con 1000 facturas. La mitad (3215 consultas, 7 segundos) es `ClaimSummaryService::report`, que resume cada siniestro
  por separado y que también usa `reports/claims`. Corregir solo R-5 no lo lleva al umbral.
* **PDF:** dibujar la tabla de clientes suma unos 5 a 7 segundos a los del reporte: tampoco cumpliría solo con R-5 corregido.

Límites: no carga líneas de factura ni de OT, así que los bloques del tablero ajenos a los saldos trabajan con pocos datos; los
siniestros cargados no tienen presupuesto de la aseguradora ni autorizaciones, así que `reports/insurers` puede tardar más con
datos reales.

Comprobaciones (corrida local en la rama `test/val-06-mediciones`, sin la suite completa):

* En cada escalón, la cantidad de facturas con saldo y el saldo total de `reports/receivables` coinciden con los calculados en SQL, y
  ninguna factura cargada queda con saldo negativo.
* La primera corrida no concentraba facturas en el cliente medido; se corrigió, el script ahora lo comprueba y esa fila se midió
  de nuevo con los datos recargados. Las demás filas son de la primera corrida.
* Taller de demostración, base central y storage temporales, borrados al terminar. Pint sin pendientes. Sin cambios en pantallas: sin
  revisión en el navegador.

### 2.213 Diseño de la corrección de R-5 (VAL-06, 2026-12-23)

Se escribió el [diseño de la corrección de R-5](diseno-r5.md), la entrega aparte que preveía P-7 de la Fase 6 (2.208), con el
reporte de aseguradoras incluido por decisión del usuario. Los reportes pasan a traer de la base solo las facturas con saldo, los
estados de cuenta arman sus movimientos sin modelos y los reportes de siniestros precargan sus datos en lote. **Los números y el
contrato en JSON y CSV no cambian.** El usuario lo aprobó el 2026-12-23 con las cinco preguntas de su sección 9 respondidas según la
propuesta. Solo documentación: el código llega con cada entrega.

El relevamiento, con prototipos sobre las 50 000 facturas de 2.212, encontró dos cosas que VAL-06 no había medido:
`reports/clients` repite el problema (28,0 s y 686 MB), y el PDF no puede cumplir el umbral con listados largos, porque lo que
cuesta es dibujar la tabla (1000 filas, 30,8 s y 470 MB, sobre un límite de 256 MB en producción). La consulta propuesta trae las mismas
1225 facturas y el mismo saldo que `reports/receivables` en 1,0 s y 42 MB, contra 75,2 s y 978 MB. Las bases temporales se borraron al
terminar.

| Decisión | Resolución | Motivo |
|---|---|---|
| P-1 `reports/clients` | Entra en la corrección | Es el mismo problema y usa la misma consulta |
| P-2 Umbral del PDF | 10 segundos y 200 MB, con hasta 250 filas. JSON y CSV mantienen los 3 segundos y 128 MB | Dibujar 250 filas ya tarda más de 3 segundos |
| P-3 PDF de más de 250 filas | Los reportes imprimen las primeras 250 de cada tabla, con una leyenda que remite al CSV y los totales completos; los estados de cuenta no se recortan: `422 VALIDATION_ERROR`, que pide acortar el período o usar el CSV | El estado de cuenta se entrega y tiene que estar completo |
| P-4 Entregas | Tres: saldos y estados de cuenta; siniestros y aseguradoras; límite del PDF y mediciones de cierre | Cada una se compara por separado contra la versión anterior |
| P-5 Gestión de cobranza y aviso de vencidas | Pasan a la misma consulta, en la entrega 1 | Un solo criterio de factura con saldo |

### 2.214 Saldos y estados de cuenta sin cargar todas las facturas (R-5, entrega 1, 2026-12-24)

Entrega 1 de la [corrección de R-5](diseno-r5.md) (2.213), en la rama `fix/r5-saldos`. **Los números y el contrato en JSON y CSV no
cambian.** Sin migraciones, rutas, permisos ni `error_code` nuevos.

| Tema | Resolución |
|---|---|
| Facturas con saldo | `Invoice::outstanding()` las elige en SQL, con las sumas de cada documento agrupadas por factura. `Invoice::balance()` sigue siendo la única fórmula del importe, y las dos leen los documentos de la misma lista (`BALANCE_DOCUMENTS`). La usan cuentas por cobrar, el tablero, `reports/clients` (P-1), el saldo de la gestión de cobranza y el aviso de vencidas (P-5) |
| Estados de cuenta | `FinancialLedgerQuery` arma los movimientos con filas simples, sin modelos; el de la aseguradora busca el siniestro solo de las facturas que muestra |
| Filtros por fecha del tablero | Fuera del diseño (sección 8), agregado por decisión del usuario el 2026-12-24: el reporte de ventas y el resumen de caja, que alimentan el tablero, filtran por un rango (`App\Support\DateRange`) en lugar de `whereDate`, que envuelve la columna en `date()` y no usa su índice. El límite superior es «menor que el día siguiente», porque SQLite guarda la fecha con hora. Los demás `whereDate` del sistema no se tocaron |
| Orden de "por condición" | El reporte de ventas ordena sus facturas por id: el orden de esas filas salía del de lectura, que cambia al usar el índice |

Segundos y memoria pico con las 50 000 facturas de 2.212 (MySQL 8.4.3 local):

| Endpoint | Antes | Ahora | Umbral (P-6 de la Fase 6; PDF, P-2 de 2.213) |
|---|---|---|---|
| `reports/receivables` (JSON) | 75,2 s, 978 MB | 2,0 s, 52 MB | Cumple |
| `reports/receivables` (CSV) | 73,8 s, 978 MB | 1,9 s, 52 MB | Cumple |
| `reports/receivables` (PDF) | 79,3 s, 990 MB | 14,0 s, 198 MB | No cumple: entrega 3 |
| Estado de cuenta del cliente | 1,6 s, 46 MB | 0,6 s, 40 MB | Cumple |
| Estado de cuenta de la aseguradora más grande, toda la historia | 14,2 s, 160 MB | 3,9 s, 116 MB | No cumple: es el caso sin garantía del diseño (punto 8). Con el mes en curso, cerca de 1 s medido en el servicio |
| `dashboard` (administrador) | 52,5 s, 662 MB | 1,7 s, 44 MB | Cumple |

* **El tablero se midió otro día que el resto, con la máquina más rápida.** Antes del cambio de fechas había dado 3,8 s. Alternando las
  dos versiones en las mismas condiciones, ese cambio lo baja de unos 1,9 a 1,5 s: en un equipo tan lento como en la primera medición
  puede quedar cerca de los 3 s.
* `reports/clients`, que el script no mide todavía, pasó de 28,0 a 2,2 s medido en el servicio. `reports/insurers` es de la entrega 2.

Comprobaciones (corrida local, sin la suite completa):

* **Mismos resultados que `main`**, sobre las 50 000 facturas con anulaciones de cada tipo de documento: cuentas por cobrar (completo, de
  un cliente y de una aseguradora), `reports/clients`, las ventas del tablero, los estados de cuenta con y sin período y el saldo de la
  gestión de cobranza. En el CSV del estado de cuenta solo difiere la hora de emisión. El filtro de cuentas por cobrar por tipo de destinatario no se comparó con
  `main`. El cambio de fechas se comparó aparte con la versión anterior, en seis períodos: ventas, resumen de caja y tablero, idénticos.
* **Tests nuevos:** `OutstandingInvoicesTest` (la consulta contra `balance()` con cada documento vigente y anulado, el libro de movimientos
  con todos los tipos, y que las facturas saldadas no se carguen) y los bordes del período en `ReportTest`. Ningún test existente se
  modificó.
* **SQLite:** 124 tests y 5319 aserciones, en verde. **MySQL 8.4.3:** los de saldos, estados de cuenta, reportes, cobros, notas de crédito y retenciones, también en
  verde (los de estados de cuenta, antes del cambio de fechas, que no los toca).
* Bases y storage temporales, borrados al terminar. Sin cambios en pantallas: sin revisión en el navegador. La que prevé el diseño
  queda pendiente, con propuesta de hacerla al final de las tres entregas.

### 2.215 Reportes de siniestros y de aseguradoras leídos en lote (R-5, entrega 2, 2026-12-24)

Entrega 2 de la [corrección de R-5](diseno-r5.md) (2.213), en la rama `fix/r5-aseguradoras`. **Los números y el contrato no cambian.** Sin
migraciones, rutas, permisos ni `error_code` nuevos.

| Tema | Resolución |
|---|---|
| Resumen de siniestros | `ClaimSummaryService` lee juntos los datos de todos los siniestros y arma cada resumen con lo leído; el detalle de un siniestro es el mismo código con un lote de uno. El reporte va de a 500 siniestros, para que un período largo no los tenga todos en memoria |
| Métodos aparte para el lote | Cambio respecto del punto 11 del diseño, aprobado por el usuario el 2026-12-24: `fullyInvoiced()` y `lastAcceptances()` son para los reportes, y `isFullyInvoiced()`, `lastAcceptance()` y `hasInsurerItems()` siguen leyendo siempre de la base. También los usan controles previos a escribir (la entrega, la creación de la OT), donde un dato precargado y desactualizado dejaría pasar algo indebido |
| Reporte de aseguradoras | Usa las filas y las facturas del primer resumen, sin pedirlo otra vez, y lee en lote presupuestos, primeras autorizaciones y facturas |
| Por cobrar a hoy | `ReportService::receivablesByClient()`: una sola lectura agrupada, en lugar de una por aseguradora. Con `recipient_type=insurer` la consulta trae solo las facturas de aseguradoras |

Mediciones con las 50 000 facturas (MySQL 8.4.3 local). El script ahora carga presupuesto, autorización, aceptación y reparto facturado en cada
siniestro, y deja abiertos los del último mes: por eso el "antes" no es el de 2.212.

| Endpoint (mes en curso) | Antes | Ahora | Umbral (3 s, 128 MB) |
|---|---|---|---|
| `reports/claims` | 10,6 s, 40 MB, 3927 consultas | 1,2 s, 48 MB, 33 consultas | Cumple |
| `reports/insurers` | 20,5 s, 50 MB, 7870 consultas | 2,9 y 3,1 s, 48 MB, 133 consultas | **En el límite del tiempo**; la memoria cumple |

* **Condiciones:** antes y ahora se midieron el mismo día, sobre los mismos datos (154 siniestros en el mes) y con la máquina libre; el "antes",
  una sola vez. Con otros procesos corriendo, `reports/insurers` llegó a dar entre 4 y 5 s.
* **Dónde queda el tiempo de `reports/insurers`:** cerca del 40 % en las filas de los siniestros, un 35 % en las facturas con saldo y un 12 % en los
  motivos de rechazo y la rentabilidad, que consultan por aseguradora (no por siniestro). Estos dos no se tocaron: el plan
  aprobado los dejaba fuera, salvo decisión del usuario.

Comprobaciones (corrida local, sin la suite completa):

* **Mismas respuestas que `main`**, byte a byte, sobre la base de volumen con casos agregados (autorizaciones vencidas y de dos versiones, dos
  siniestros en una recepción, presupuestos cancelados y eliminados, repartos sustituidos, borradores, anulaciones, notas de crédito y una
  aseguradora eliminada): `reports/claims` y `reports/insurers` (JSON y CSV, con y sin filtros), 13 resúmenes de siniestros,
  `reports/receivables` por tipo de destinatario y de un cliente, `reports/clients` y el estado de cuenta de una aseguradora.
* **Tests nuevos:** `ClaimReportsBatchTest` (las mismas consultas con 2 siniestros que con 6, "por cobrar a hoy" contra `reports/receivables`, dos
  siniestros de una recepción y los métodos en lote contra los de a uno). Ningún test existente se modificó.
* **SQLite:** 238 tests y 7101 aserciones, en verde (siniestros, aseguradoras, reportes, entregas, clientes, presupuestos, OT, integridad y
  facturas con saldo). **MySQL 8.4.3:** 40 tests y 2438 aserciones, en verde (los de los dos reportes, los demás reportes, la vigencia de las
  autorizaciones y las facturas con saldo).
* Bases y storage temporales, borrados al terminar. Sin cambios en pantallas: la revisión en el navegador sigue prevista para el final de las
  tres entregas.

### 2.216 Límite del PDF y cierre de R-5 (R-5, entrega 3, 2026-12-25)

Entrega 3 y última de la [corrección de R-5](diseno-r5.md) (2.213), en la rama `fix/r5-pdf`. **Los números y el contrato en JSON y CSV no
cambian.** Sin migraciones, rutas, permisos ni `error_code` nuevos.

| Tema | Resolución |
|---|---|
| PDF de los reportes | Hasta 250 filas por tabla (P-3) y, agregado al diseño, hasta 4000 celdas por documento: las tablas chicas van enteras y las largas se reparten el resto. Una tabla recortada lleva la leyenda con el total de filas. Decisión del usuario del 2026-12-25 |
| Por qué un tope de celdas | El tiempo de dibujo depende de las celdas: con datos inventados, 250 filas de 9 columnas tardaron 2,9 s y 102 MB; de 21 (siniestros), 7,6 s y 200 MB; y tres tablas de 250 × 12, 15,3 s y 294 MB, más que los 256 MB de producción |
| PDF de los estados de cuenta | Con más de 250 filas, `422 VALIDATION_ERROR` en `format`. En el de la aseguradora cuentan también las de "Saldo por siniestro", que se dibujan igual (decisión del usuario del 2026-12-25; el diseño contaba solo movimientos y pendientes) |
| Mensaje del `422` | Propio (`ClientException`), no el de la validación: la descarga muestra `message`, y el genérico "Los datos proporcionados no son válidos." no decía qué hacer |
| Motivos de rechazo y rentabilidad de `reports/insurers` | Se leen una vez para todas las aseguradoras, en lugar de una por aseguradora. La entrega 2 los había dejado como estaban; el diseño no los mencionaba. Incluidos por decisión del usuario del 2026-12-25 |

Mediciones finales con las 50 000 facturas (MySQL 8.4.3 local, mediana de tres, con la máquina libre):

| Endpoint | VAL-06 (2.212) | Final | Umbral |
|---|---|---|---|
| `reports/receivables` (JSON) | 75,2 s, 978 MB | 1,2 s, 52 MB | 3 s, 128 MB |
| `reports/receivables` (CSV) | 73,8 s, 978 MB | 1,3 s, 52 MB | 3 s, 128 MB |
| `reports/clients` | — | 1,5 s, 54 MB | 3 s, 128 MB |
| `reports/claims` (mes en curso) | — | 0,8 s, 48 MB | 3 s, 128 MB |
| `reports/insurers` (mes en curso) | 110,3 s, 982 MB | 1,6 s, 48 MB, 48 consultas | 3 s, 128 MB |
| Estado de cuenta del cliente, toda la historia | 1,6 s, 46 MB | 0,3 s, 40 MB | 3 s, 128 MB |
| Estado de cuenta de la aseguradora más grande, toda la historia | 14,2 s, 160 MB | 2,2 s, 116 MB | 3 s, 128 MB |
| `dashboard` (administrador) | 52,5 s, 662 MB | 1,8 s, 44 MB | 3 s, 128 MB |
| PDF de `reports/receivables` (250 de 444 filas) | 79,3 s, 990 MB | 4,6 s, 128 MB | 10 s, 200 MB |
| PDF de `reports/claims`, un trimestre (190 de 556 filas) | — | 8,9 s, 186 MB | 10 s, 200 MB |
| PDF de `reports/insurers` | — | 3,7 s, 94 MB | 10 s, 200 MB |
| PDF del estado de cuenta del cliente, 15 meses | — | 1,8 s, 82 MB | 10 s, 200 MB |
| PDF del estado de cuenta de la aseguradora, 15 días | — | 3,0 s, 100 MB | 10 s, 200 MB |

* **Los tiempos dependen de la carga de la máquina.** Con otros procesos corriendo, el PDF de siniestros llegó a 25 s, el tablero a 4,1 s y
  el estado de cuenta de la aseguradora a 3,6 s. La memoria y la cantidad de consultas no cambiaron.
* **El PDF de siniestros queda con poco margen**, en tiempo y en memoria. Bajar el tope de celdas lo aliviaría.
* **Una aseguradora muy grande no puede descargar el PDF de un mes:** la de la prueba tiene 120 movimientos, 90 facturas pendientes y 90
  siniestros, 300 filas. Con 15 días (240 filas) sí, o el CSV. Las pendientes son a hoy, así que acortar el período no las reduce.

Comprobaciones (corrida local, sin la suite completa):

* **Mismas respuestas que `main`** en JSON y CSV, sobre la base de volumen con casos agregados (aseguradora eliminada, presupuestos y OT
  cancelados, líneas sin motivo y recepciones con dos siniestros, 19 de ellas de distinta aseguradora en los tres últimos meses):
  `reports/insurers` con cinco combinaciones de filtros, `reports/claims`, `reports/receivables`, `reports/clients` y los dos estados
  de cuenta. En los estados de cuenta en CSV se dejó afuera la hora de emisión.
* **Tests nuevos:** el recorte y su leyenda, el reparto de celdas, el `422` de los dos estados de cuenta con 250 y 251 filas, y los motivos y
  la rentabilidad de cada aseguradora contra su propio reporte. `ClaimReportsBatchTest` comprueba ahora que las consultas no
  crecen tampoco con las aseguradoras.
* **SQLite:** 146 tests y 4446 aserciones, en verde. **MySQL 8.4.3:** 40 tests y 1704 aserciones, en verde.
* **Navegador (las tres entregas), con administrador y cajero sobre SQLite:** tablero, reportes de clientes, cuentas por cobrar, siniestros y
  aseguradoras, y los dos estados de cuenta, sin errores. El mensaje del `422` se lee en el aviso, y el cajero no ve la
  rentabilidad.
* Bases y storage temporales, borrados al terminar.

---

## 3. Frontend

Decisiones de la SPA (`frontend/`). El plan por fases (F0 a F14 y FA0 a FA4, del 2026-10-21 al 2026-11-01) se completó y
se retiró; queda lo que explica el código actual.

### Base (2026-10-21)

| Tema | Decisión | Motivo |
|---|---|---|
| Permisos en el cliente | Endpoint `GET /api/me` con el usuario, sus roles y los **nombres** de sus permisos | `POST /login` solo trae IDs y no había forma de revalidar el token al recargar. Evita duplicar el seeder |
| Token | `localStorage` | La sesión sobrevive a recargas; los tokens no expiran y `POST /logout` los revoca |
| Datos remotos | TanStack Query | Caché, invalidación tras mutaciones y estados uniformes en unas 40 pantallas |
| Formularios | Estado de React + `FormField` con errores `422` | Sin librería extra hasta que haga falta |
| Gráficos | ApexCharts por `components/ui/Chart.tsx`, con carga diferida | Es la de las demos de Tabler; los colores salen de sus variables CSS. Chunk aparte |
| Tests | Vitest + Testing Library (2026-10-30, FA0) | Probar sobre todo los formularios delicados y el armado de los requests |

### Preferencias visuales (2026-10-24)

* Se aplican como atributos `data-bs-*` en `<html>` (`features/preferences/theme.ts`; `theme_primary` →
  `data-bs-theme-primary`). No se usan `tabler-theme.js` ni `sidebar.ts`: guardan en `localStorage` y tocan el DOM por su cuenta.
* La fuente es el backend (`GET /me` trae `preferences`). `localStorage` (`synctaller.preferences`) guarda una copia solo
  para el primer pintado: un script en `index.html` la aplica antes de React, sin parpadeo.
* Los predeterminados reproducen el aspecto original (barra lateral oscura), así que la app escribe siempre todos los atributos.

### Catálogo de ítems de diagnóstico (2026-10-24)

| Tema | Decisión |
|---|---|
| Campos | Título único, categoría opcional, descripción, severidad sugerida, requiere reparación o reemplazo, tiempo y recomendación. Sin costo: el precio va en el presupuesto |
| Quién lo administra | Administrador y jefe de taller; el mecánico lo consulta y lo usa |
| Ítem usado y borrado | Baja lógica: el diagnóstico guarda su copia y el vínculo (`template.deleted`) |

### Módulo de aseguradoras (FA0 a FA4, 2026-10-30)

| Tema | Decisión |
|---|---|
| Orden | FA0 (compatibilidad: clientes empresa, respuesta al presupuesto, `credited`, `invoices[]`) primero, porque habilita crear empresas en producción |
| Siniestros | Ítem propio en el menú y tarjeta en el detalle de la recepción; el alta se hace desde la recepción |
| Aseguradora | El alta ofrece cliente nuevo o existente; para buscar solo empresas, `GET clients?kind=company` (historial 2.72) |
| Autorización | La unidad de los importes (con o sin IVA) no tiene valor inicial; la evidencia se elige o se sube desde el formulario |
| Excepciones internas | Se otorgan en contexto y tienen una pantalla de consulta; la OT usa la excepción con una casilla explícita |
| Reparto | Propuesta del backend editada por concepto en una tabla (una columna por tipo de porción), con los `checks` a la vista; lo vendido por concepto lo informa el backend (historial 2.73) |
| Errores de la entrega | Se muestran con el mensaje del backend, sin repetir la regla |
| Reportes | El reporte de siniestros agrupa sus importes por etapa; las facturas de un cliente de cuentas por cobrar se ven filtrando el reporte |
| Deducible neto (M10) | La modalidad se elige solo al editar; el IVA del deducible es opcional, con aviso; la columna del deducible aparece solo cuando se usa |

### Retenciones (M12, 2026-11-24)

| Tema | Decisión |
|---|---|
| Ubicación | Tarjeta "Retenciones" en el detalle de la factura, debajo de las notas de crédito, y la fila "Retenido" en el cobro y en el resumen del siniestro |
| Formulario | Arranca en IVA con la sugerencia del backend como importe; el texto de ayuda no repite el porcentaje (es configuración del backend) |
| Reporte de ventas | Tarjeta "Retenciones" aparte de lo cobrado, solo si hubo retenciones en el período |

### Datos del cliente en la factura (V10, 2026-11-24)

| Tema | Decisión |
|---|---|
| Aviso | Alerta amarilla arriba del detalle, solo en el borrador, con los datos que trae `customer.missing`; no bloquea el botón "Emitir" (la regla la decide el backend, 2.86) |
| Edición | Teléfono y correo en el modal "Editar datos", junto a la dirección; vacíos se mandan como `null` |
| Detalle | Filas "Teléfono" y "Correo" en la tarjeta de la factura, con "—" cuando faltan (también en las facturas anteriores a V10) |

### Ajustes V18, V20 y V15 (2026-11-25)

| Tema | Decisión |
|---|---|
| Nota de crédito | "Timbrado" pasa a ser obligatorio en el formulario; el error por campo lo da el backend (2.87) |
| Documentos del siniestro | "Contrato" y "Cédula del declarante" en el selector de tipo, después de "Póliza" |
| IVA del deducible | El alta arranca en "No incluye IVA"; la edición muestra lo guardado (un siniestro sin indicar sigue sin indicar). La ayuda recuerda que, por lo general, la póliza no lo incluye salvo que diga «IVA incluido» |
