# Diseño de COB-01 a COB-04: caja por puesto, sesiones, operaciones y cierre

Diseño funcional y de datos de las tareas COB-01 a COB-04 de la Fase 2A de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 2). Parte de D-07 (caja por puesto o terminal, aprobada
el 2026-12-11) y de las decisiones D-07a a D-07d y D-16, tomadas por el usuario el 2026-12-16 (historial 2.169). El
estado de cuenta (COB-05) y las gestiones de cobranza (COB-06) tendrán su propio diseño.

**Estado:** IMPLEMENTADO. Aprobado por el usuario el 2026-12-16, con las cinco preguntas de la sección 9 respondidas según
la propuesta. COB-01 implementada el 2026-12-16 (historial 2.170) y COB-02 a COB-04 juntas el mismo día (historial
2.171), con tres decisiones más (P-6 a P-8) y el orden de bloqueo corregido (regla 20). Las reglas vigentes están en
[reglas de negocio](reglas-de-negocio.md), 6.41.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-16) |
|---|---|
| Cobros | `PaymentService::register` bloquea la factura y crea el pago (`cash`, `card`, `transfer`, `check`). En efectivo guarda lo entregado y el vuelto. Recibo `REC-` solo en facturas a crédito. No hay caja: cualquiera con `payments.store` cobra |
| Anulación de cobros | `PaymentService::cancel`, con la autorización adicional de SEG-04 (`payment_cancel`). Al aprobarla, `OperationApprovalService::execute` anula en nombre del solicitante |
| Pagos a proveedores | `SupplierPaymentService::register` y `cancel` (bloquean la compra). El efectivo que sale no queda en ninguna caja |
| Resumen de caja | `GET payments/summary` (`payments.summary`, pantalla `/cash-summary`): pagos vigentes por medio en un período, recibido y vuelto en efectivo. Es un resumen por fecha, sin arqueo |
| Configuración del taller | `WorkshopSettings::FIELDS` (`system_settings`), pantalla "Configuración del sistema", permiso `system-settings.update` |
| SEG-04 | La operación `cash_session_difference` ya está en el catálogo, sin documento (`available()` es `false`), y su permiso `cash-sessions.approve-difference` se crea con esta fase |
| Permisos | La [matriz](matriz-permisos.md), sección "Fase 2A", ya fija los permisos `cash-registers.*`, `cash-sessions.*` y `cash-movements.*`, y exige además figurar entre los usuarios autorizados de la caja. Ninguno existe todavía |

## 2. Decisiones ya tomadas

| N.º | Decisión (2026-12-16) | Cómo entra en este diseño |
|---|---|---|
| D-07 | Caja por puesto o terminal, con responsable de apertura, usuarios autorizados y responsable de cierre | Cajas (`cash_registers`) con usuarios autorizados; sesiones con quién abre y quién cierra |
| D-07a | Exigir una sesión abierta para cobrar en efectivo es un ajuste del taller, apagado al principio | Ajuste `cash_session_required`. Apagado: el cobro va a la sesión abierta si la hay y, si no, queda fuera de toda caja. Encendido: sin sesión abierta, el efectivo se rechaza |
| D-07b | Los cheques no entran en el arqueo | No suman al efectivo esperado; el cierre los lista aparte (cantidad, importe, banco y referencia), sin conteo ni diferencia |
| D-07c | Un usuario con varias cajas abiertas elige la caja en cada cobro | Con una sola sesión abierta disponible, se usa esa; con varias, el formulario pide elegir. No se guarda una "caja activa" |
| D-07d | Una sesión cerrada no se reabre | Sesión cerrada inmutable; los errores se corrigen con movimientos o anulaciones en una sesión abierta |
| D-16 | Sin tolerancia para la diferencia | Cualquier diferencia pide justificación. La aprobación de otro usuario se regula con la política de SEG-04 `cash_session_difference` y su monto mínimo, sin un ajuste nuevo |

## 3. Reglas propuestas

### Cajas (COB-01)

1. Una caja tiene nombre (único, p. ej. "Caja mostrador"), estado (activa o inactiva) y usuarios autorizados.
2. **Operar exige las dos cosas:** el permiso (`cash-sessions.open`, `.close`, `cash-movements.store`, o el de cobrar o
   pagar) y figurar entre los usuarios autorizados de la caja. Vale también para el administrador: para operar una caja
   se agrega a sí mismo (matriz, "Fase 2A").
3. Una caja **inactiva** no se puede abrir. No se desactiva con una sesión abierta (`409 CASH_REGISTER_HAS_OPEN_SESSION`).
4. Quitar a un usuario de una caja abierta se permite: desde ese momento no opera en ella. La sesión sigue abierta y la
   cierra otro autorizado.
5. **Baja:** solo una caja sin sesiones (`409 CASH_REGISTER_IN_USE`); con historia, se desactiva.

### Sesiones (COB-02)

6. **Apertura:** un usuario autorizado abre la sesión de una caja activa con un saldo inicial en efectivo (P-3).
7. **Una sola sesión abierta por caja** (`409 CASH_SESSION_ALREADY_OPEN`), garantizada por la base y no solo por el
   código (sección 4).
8. La sesión es de la caja, no de la persona: la opera cualquier usuario autorizado mientras esté abierta, y el
   historial por usuario sale del `created_by` de cada operación. Quién abre y quién cierra quedan registrados.
9. **Estados:** `open` → `closing` (cierre pendiente de aprobación, P-2) → `closed`. En `closing` no entran
   operaciones nuevas. `closed` es inmutable y no se reabre (D-07d).

### Operaciones (COB-03)

10. **Qué sesión toma una operación (D-07c):** las sesiones abiertas de las cajas activas en las que el usuario está
    autorizado. Con una, se usa esa sin preguntar. Con varias, el request trae `cash_session_id`; si falta,
    `422 CASH_SESSION_AMBIGUOUS`. Un `cash_session_id` de una sesión que no está abierta o de una caja no autorizada
    responde `409 CASH_SESSION_NOT_OPEN` o `403 CASH_REGISTER_NOT_AUTHORIZED`.
11. **Sin sesión disponible (D-07a):** con el ajuste apagado, la operación se registra fuera de caja
    (`cash_session_id` nulo), como hoy. Con el ajuste encendido, una operación **en efectivo** responde
    `422 CASH_SESSION_REQUIRED`. Los otros medios nunca exigen sesión.
12. **Tres grupos:**
    * **Efectivo**, que afecta el arqueo: cobros en efectivo (entra el monto; el vuelto ya está descontado porque se
      entrega en el momento), pagos a proveedores en efectivo (sale el monto) y movimientos manuales.
    * **Otros medios** (tarjeta, transferencia y cheque): se vinculan a la sesión para el resumen por medio y no entran
      en el efectivo esperado. Los cheques se listan aparte en el cierre (D-07b).
    * **No monetarias** (retenciones y notas de crédito): sin caja, como hoy.
13. **Movimientos manuales** (`cash_movements`): ingreso, egreso o retiro (efectivo que sale hacia la caja fuerte o el
    banco, que no es un gasto), con monto, concepto y quién lo registró. Son inmutables: se anulan con motivo
    (`cash-movements.cancel`), y solo mientras su sesión está abierta (P-4). Después del cierre, se corrigen con un
    movimiento contrario en otra sesión.
14. **Anulación de un cobro o de un pago a proveedor:**
    * si su sesión sigue abierta, la anulación queda en esa sesión y el efectivo se compensa ahí;
    * si ya cerró, la anulación va como contrapartida en una sesión abierta de quien anula (regla 10), y la sesión
      cerrada no cambia;
    * sin sesión disponible, rige la regla 11 (fuera de caja con el ajuste apagado; `422 CASH_SESSION_REQUIRED` en
      efectivo con el ajuste encendido);
    * con la autorización de SEG-04, la sesión de la contrapartida se elige al pedir la anulación y se guarda en la
      solicitud. Si al aprobar esa sesión ya no está abierta, la aprobación responde `409 CASH_SESSION_NOT_OPEN` y la
      solicitud sigue pendiente: el solicitante la retira y la vuelve a pedir.
15. **Ningún pago en dos sesiones:** cada pago tiene una sesión de registro y, si se anula, una de anulación. Ninguna
    cambia después.

### Cierre y arqueo (COB-04)

16. **Efectivo esperado** = saldo inicial + cobros en efectivo − cobros en efectivo anulados en la sesión − pagos a
    proveedores en efectivo + pagos a proveedores en efectivo anulados en la sesión + ingresos − egresos − retiros (los
    movimientos anulados no cuentan). Lo calcula el backend.
17. **Cierre:** un usuario autorizado informa el efectivo contado. Diferencia = contado − esperado. Con cualquier
    diferencia, la justificación es obligatoria (D-16, `422 VALIDATION_ERROR`).
18. **Resumen del cierre:** el esperado y su desglose; cobros y pagos a proveedores por medio (cantidad y total); y los
    cheques uno por uno.
19. **Cierre con diferencia y SEG-04:** si la política `cash_session_difference` está en `second_user` y la diferencia
    (en valor absoluto) alcanza su monto mínimo, la sesión pasa a `closing` y se crea la solicitud. Al aprobarla, queda
    `closed`. Al rechazarla o retirarla, vuelve a `open` y se borra el conteo: hay que contar de nuevo (P-2). Sin esa
    política, cierra directo.
20. **Concurrencia:** orden de bloqueo factura o compra (con la primera consulta de la transacción) → pago → sesión → serie
    de recibos. Abrir bloquea la caja. (El orden propuesto ponía la sesión antes del documento; en MySQL eso fija la
    instantánea de REPEATABLE READ antes de esperar el bloqueo de la factura y permitió sobrepagarla: historial 2.171.)
    Cobrar, pagar o registrar un movimiento bloquean la sesión y comprueban que siga `open`. Cerrar bloquea la sesión y
    calcula el esperado con ella bloqueada, así que un cobro simultáneo entra antes del cierre o se rechaza con
    `409 CASH_SESSION_NOT_OPEN`.

## 4. Datos

Migraciones de taller desde la `000089`. Los montos usan el mismo tipo que `payments.amount` (`decimal(14,2)`).

### `cash_registers`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `name` | string(80) | Único |
| `is_active` | boolean | Por defecto `true` |
| `created_at`, `updated_at` | timestamps | |

### `cash_register_user`

`cash_register_id` y `user_id` (claves foráneas, par único) con sus timestamps. Los cambios de autorizados se auditan en la
caja.

### `cash_sessions`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `cash_register_id` | FK | |
| `status` | string | `open`, `closing` o `closed` |
| `open_register_id` | bigint, null | Igual a `cash_register_id` mientras la sesión no está `closed`; `null` al cerrar. **Índice único:** una sola sesión sin cerrar por caja, también en MySQL |
| `opening_amount` | decimal(14,2) | Saldo inicial |
| `opened_by`, `opened_at` | FK a usuarios, datetime | |
| `expected_cash`, `counted_cash`, `difference` | decimal(14,2), null | Se guardan al cerrar (o al pedir el cierre con aprobación) |
| `difference_reason` | text, null | Obligatoria con diferencia |
| `closed_by`, `closed_at` | FK a usuarios, datetime, null | Quien pidió el cierre; `closed_at` cuando queda `closed` |
| `created_at`, `updated_at` | timestamps | |

### `cash_movements`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `cash_session_id` | FK | |
| `type` | string | `income`, `expense` o `withdrawal` |
| `amount` | decimal(14,2) | Mayor que cero |
| `description` | string(255) | Concepto, obligatorio |
| `status` | string | `registered` o `cancelled` |
| `created_by` | FK | |
| `cancelled_at`, `cancelled_by`, `cancellation_reason`, `cancellation_reason_code` | | Igual que en los pagos (SEG-03) |
| `created_at`, `updated_at` | timestamps | |

### Columnas nuevas

* `payments` y `supplier_payments`: `cash_session_id` y `cancel_cash_session_id`, FK nulas. Lo anterior queda en `null`:
  no se asigna a ninguna sesión.
* `operation_approvals`: `cash_session_id`, FK nula, la sesión elegida para la contrapartida (regla 14).
* Configuración del taller: `cash_session_required` (`cash.session_required`), booleano, `false` por defecto (D-07a).

Los modelos `CashRegister`, `CashSession` y `CashMovement` usan `Auditable`.

### SEG-04

`SensitiveOperation::CASH_SESSION_DIFFERENCE` pasa a tener documento: `CashSession`. El monto es el valor absoluto de la
diferencia; la fecha, la de apertura. `OperationApprovalService::execute` completa el cierre con
`CashSessionService`. Se crea el permiso `cash-sessions.approve-difference` (solo el administrador, según la matriz).

## 5. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET cash-registers` | `cash-registers.index` | Lista, con los usuarios autorizados y la sesión abierta, si la hay |
| `GET cash-registers/{id}` | `cash-registers.show` | La caja con sus autorizados |
| `POST cash-registers` | `cash-registers.store` | `201`; cuerpo `name`, `is_active` y `user_ids` |
| `PATCH cash-registers/{id}` | `cash-registers.update` | `200`; `user_ids` reemplaza la lista |
| `DELETE cash-registers/{id}` | `cash-registers.destroy` | `200`; solo sin sesiones |
| `GET cash-sessions` | `cash-sessions.index` | Paginado; filtros por caja, estado, usuario y fechas |
| `GET cash-sessions/current` | Ninguno extra | Las sesiones abiertas que el usuario puede operar (para el selector de caja) |
| `GET cash-sessions/{id}` | `cash-sessions.show` | La sesión con el esperado, su desglose, el resumen por medio y los cheques |
| `POST cash-sessions` | `cash-sessions.open` | `201`; cuerpo `cash_register_id` y `opening_amount` |
| `POST cash-sessions/{id}/close` | `cash-sessions.close` | `200` con la sesión `closed`, o `202` con la solicitud de SEG-04 y la sesión `closing`; cuerpo `counted_cash` y `difference_reason` |
| `GET cash-sessions/{id}/movements` | `cash-sessions.show` | Movimientos manuales de la sesión |
| `POST cash-sessions/{id}/movements` | `cash-movements.store` | `201` |
| `POST cash-movements/{id}/cancel` | `cash-movements.cancel` | `200`; motivo obligatorio y tipo de motivo opcional (SEG-03) |

Cambios aditivos en lo que ya existe:

* `POST invoices/{id}/payments`, `POST payments/{id}/cancel`, `POST purchases/{id}/supplier-payments` y
  `POST supplier-payments/{id}/cancel` aceptan `cash_session_id` opcional (regla 10).
* `PaymentResource` y `SupplierPaymentResource` suman `cash_session` y `cancel_cash_session` (`{ id, cash_register_name }`
  o `null`).
* `GET payments/summary` no cambia: sigue siendo el resumen por fecha.

`error_code` nuevos: `CASH_REGISTER_NOT_AUTHORIZED` (403), `CASH_REGISTER_INACTIVE` (422),
`CASH_REGISTER_HAS_OPEN_SESSION` (409), `CASH_REGISTER_IN_USE` (409), `CASH_SESSION_ALREADY_OPEN` (409),
`CASH_SESSION_NOT_OPEN` (409), `CASH_SESSION_REQUIRED` (422), `CASH_SESSION_AMBIGUOUS` (422) y
`CASH_MOVEMENT_NOT_CANCELLABLE` (422). Sin cambios en los códigos existentes.

## 6. Interfaz

* **Cajas** (`/cash-registers`, `cash-registers.index`): lista con estado, autorizados y sesión abierta. Alta, edición y
  baja en `FormModal` para el administrador.
* **Caja** (`/cash-sessions`, `cash-sessions.index`): arriba, las sesiones abiertas que el usuario puede operar, con
  "Abrir caja", "Movimiento" y "Cerrar caja". Debajo, el historial de sesiones.
* **Detalle de la sesión:** esperado y su desglose, operaciones (cobros, pagos a proveedores y movimientos), resumen por
  medio, cheques y, si cerró, contado, diferencia y justificación.
* **Cierre:** muestra el esperado que da la API y pide el contado; la diferencia en pantalla es solo una vista previa (la
  guarda el backend) y, si no es cero, pide la justificación.
* **Cobro y pago a proveedor:** con varias sesiones abiertas disponibles, el formulario agrega el selector "Caja"; con
  una, la muestra sin preguntar; sin ninguna, nada (o el aviso de que hay que abrir una caja para cobrar en efectivo, con
  el ajuste encendido).
* **Configuración del sistema:** el interruptor "Exigir caja abierta para operar en efectivo".
* **Menú:** "Caja" y "Cajas", en el grupo de cobros.

## 7. Entregas

Propuesta (P-1):

1. **COB-01:** cajas y usuarios autorizados, con su pantalla. No cambia cómo se cobra.
2. **COB-02 a COB-04 juntas:** sesiones, vínculo de cobros, pagos y movimientos, y cierre con arqueo. Separadas no
   sirven: una sesión sin operaciones o sin cierre no se puede usar, y quedaría así en `main`.

## 8. Fuera de alcance

* El estado de cuenta (COB-05) y la cobranza (COB-06), con diseño propio.
* Saldos a favor, anticipos y devoluciones (Fase 2B, sujeta a C-1 y C-2).
* Conciliación de tarjetas y transferencias (Fase 3).
* Asignar a una sesión los cobros y pagos anteriores.
* Varias monedas y fondo fijo por denominación de billetes.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cómo se entrega? | COB-01 sola y después COB-02 a COB-04 juntas (sección 7) | Una entrega por tarea, con sesiones que se abren pero todavía no se cierran |
| P-2 | ¿Qué pasa con la sesión mientras espera la aprobación del cierre con diferencia? | Queda `closing`, sin operaciones nuevas; al rechazar o retirar vuelve a `open` y se cuenta de nuevo | Se cierra en el momento y la aprobación solo queda registrada después |
| P-3 | ¿El saldo inicial es libre? | Sí, sugerido con el contado del último cierre de esa caja | Obligatoriamente igual al contado anterior |
| P-4 | ¿Un movimiento manual se anula después del cierre? | No: solo con su sesión abierta; después se registra un movimiento contrario | Sí, con la contrapartida en otra sesión abierta, como los cobros |
| P-5 | ¿El ajuste de D-07a vale también para los pagos a proveedores en efectivo? | Sí: un solo ajuste para todo el efectivo, cobros y pagos | Solo para los cobros |

## 10. Pruebas y documentación

**Backend:** cajas (alta, edición, autorizados, baja y desactivación con sesión abierta); una sola sesión sin cerrar por
caja, también en MySQL y con procesos en paralelo (`billing_concurrency.php`); usuario no autorizado rechazado aunque
tenga el permiso; selección de sesión (una, varias, ninguna, con el ajuste apagado y encendido); esperado con vuelto,
pagos a proveedores, retiros y movimientos anulados; los otros medios y las no monetarias no cambian el arqueo; cheques
listados aparte; anulación antes y después del cierre; cierre con diferencia sin justificación, directo y con SEG-04
(aprobar, rechazar y retirar); sesión cerrada inmutable; cobro simultáneo con el cierre. Permisos por rol según la matriz.

**Frontend:** Vitest de los formularios (apertura, movimiento, cierre y el selector de caja en el cobro), ESLint y build.
Revisión en el navegador con el administrador y el cajero, y un rol sin permiso para el 403.

**Documentación:** reglas de negocio (sección nueva de caja), historial, módulos, plan y roadmap; este diseño pasa a
"APROBADO" y después a "Implementado".
