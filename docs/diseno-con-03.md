# Diseño de CON-03: lotes de pago

Diseño funcional y de datos de CON-03, la tercera tarea de la Fase 3 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 3: "CON-03: lote de pago"). Registra en una sola
operación una transferencia o un cheque que paga varias facturas de un mismo pagador, con las retenciones que la
acompañan, y acredita esa transferencia como un único movimiento del banco ([CON-02](diseno-con-02.md)).

**Estado:** IMPLEMENTADO el 2026-12-19 (historial 2.196; reglas vigentes en
[reglas de negocio 6.50](reglas-de-negocio.md#650-lotes-de-pago)). Propuesto y aprobado por el usuario el 2026-12-19, con
las nueve preguntas de la sección 9 respondidas según la propuesta (historial 2.195). Las diferencias de la
implementación con este diseño están en el historial 2.196.

**Alcance acordado (2026-12-19):** opción B. CON-03 se hace ahora **sin el excedente**: un lote cuyo importe no queda
imputado entero a facturas no se registra. El excedente como saldo a favor (C4-D05) y el dinero pendiente de imputación
llegan con la Fase 2B (COB-07 a COB-09), que extenderá este diseño.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-19) |
|---|---|
| Cobros | `PaymentService::register` (reglas 6.10): un cobro, una factura emitida; importe hasta el saldo (`PAYMENT_EXCEEDS_BALANCE`); recibo correlativo `REC-` si la factura es a crédito; sesión de caja según `CashSessionService::resolveFor` (COB-03) |
| Retenciones | `InvoiceWithholdingService::register` (M12, V17): solo facturas emitidas a crédito; un comprobante que cubre varias facturas se registra en cada una, por separado |
| Pagador | La factura tiene `client_id`. La aseguradora factura a su cliente vinculado (`insurers.client_id`): "mismo pagador" es "mismo `client_id`" |
| Acreditación | `payment_settlements` (CON-02a, reglas 6.49): una fila vigente por cobro (`open_payment_id` único); la diferencia pasa por `settlement_difference` (SEG-04). Las liquidaciones de tarjeta (CON-02b) ya agrupan cobros con una cabecera y una fila por cobro (`card_settlement_id`) |
| Anulación del cobro | Solo administrador, con motivo (SEG-02, SEG-03), política `payment_cancel` (SEG-04); `409 PAYMENT_SETTLED` si tiene acreditación confirmada o en aprobación |
| Saldos a favor | No existen (Fase 2B). Catálogo de SEG-04: `client_refund` y `client_credit_cancel` esperan esa fase |
| Permisos | La [matriz](matriz-permisos.md), "Fase 3", prevé `payment-batches.index`, `.show`, `.store` (administrador y cajero) y `.cancel` (administrador). Todavía no existen |
| Estado de cuenta | `clients/{client}/statement` (COB-05) lista las facturas abiertas del cliente con su saldo |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan | Varios pagos y retenciones de una misma transferencia, en una transacción; un lote con error se revierte entero; facturas bloqueadas en orden de id | Regla 7 |
| Plan | Ningún pago original se modifica; acreditado − comisión = depositado | El lote crea cobros comunes; su acreditación sigue CON-02 (regla 11) |
| C4-D05 | El dinero de más es saldo a favor del pagador; una transferencia de varias facturas se concilia completa; si no se sabe cómo repartirla, queda pendiente de imputación | Opción B (2026-12-19): el lote exige imputación completa (regla 4). Lo demás, Fase 2B |
| C4-D02 | Lo que la aseguradora no pagó queda pendiente en la factura | Un lote puede pagar una factura en parte |
| C4-D04 | Sin umbral automático para las diferencias: política por taller | La acreditación del lote usa `settlement_difference` |
| SEG-02 | Solo el administrador anula documentos financieros, incluidos los lotes (historial, "Anulaciones") | `payment-batches.cancel` |

## 3. Reglas propuestas

### Qué es un lote

1. Un **lote** es una transferencia o un cheque de **un pagador** (un cliente o una aseguradora, por su `client_id`) que
   paga **dos o más facturas** suyas. Datos: pagador, medio (`transfer` o `check`), fecha, referencia, banco (obligatorio
   en cheque, como el cobro), **importe de la transferencia** y notas. Recibe un código interno `LOT-000001` (serie nueva
   de `DocumentSequenceService`).
2. **Líneas de cobro:** una por factura, con su importe. Cada factura, emitida, del pagador del lote y una sola vez en el
   lote. Cada línea crea un **cobro común** (`payments`), con la fecha, el medio, la referencia y el banco del lote, y su
   recibo `REC-` si la factura es a crédito. Para el resto del sistema (saldo, estado de cuenta, reportes, caja) es un
   cobro como cualquier otro, marcado con su lote.
3. **Líneas de retención** (opcionales): factura del lote, impuesto, importe, número y timbrado del comprobante y fecha,
   como hoy. Crean retenciones comunes (`invoice_withholdings`) marcadas con su lote. Valen las reglas actuales: solo
   facturas a crédito, sin duplicar comprobante e impuesto en la misma factura.

### Imputación completa (opción B)

4. La suma de las líneas de cobro **debe ser igual** al importe de la transferencia
   (`422 PAYMENT_BATCH_AMOUNT_MISMATCH`, con el faltante o el sobrante en el mensaje). Si la transferencia supera lo que
   se debe, el lote no se registra: el excedente será saldo a favor con la Fase 2B. Las retenciones no suman a la
   transferencia: cancelan saldo sin mover dinero.
5. En cada factura, cobro + retenciones del lote no superan su saldo (`422 PAYMENT_BATCH_EXCEEDS_BALANCE`, con la
   factura). Las reglas de cada cobro y retención siguen valiendo (fecha no anterior a la emisión, factura emitida, etc.)
   y responden con su `error_code` actual, con la línea en `errors`.
6. La interfaz ofrece **vista previa** calculada por el backend (P-5): por factura, saldo actual, cobro, retenciones y
   saldo después; y el total imputado contra la transferencia. El cliente no repite la cuenta.

### Atomicidad y concurrencia

7. Todo el lote va en una transacción. Orden de bloqueo: **facturas del lote por id ascendente** → cobros → sesión de
   caja → serie de recibos → serie de lotes (siempre última). Un error en cualquier línea revierte el lote entero: no
   quedan cobros, retenciones ni números de serie consumidos de un lote fallido (los recibos pueden dejar huecos, como
   hoy).
8. **Caja** (P-3): el lote sigue la regla de cualquier cobro que no es en efectivo (COB-03, `resolveFor` sin exigir
   sesión): queda en la sesión abierta del usuario si tiene una, o fuera de caja.

### Anulación

9. Un lote **se anula entero**: todos sus cobros y retenciones, en una transacción, con un motivo y su tipo (SEG-03).
   Solo el administrador (`payment-batches.cancel`), con la política nueva `payment_batch_cancel` (SEG-04, sin política
   activa al migrar). No se anula si su acreditación está confirmada o en aprobación (`409 PAYMENT_BATCH_SETTLED`):
   primero se anula la acreditación, como el cobro suelto (CON-02, regla 3).
10. Un cobro o una retención que pertenece a un lote **no se anula suelto** (`409 PAYMENT_IN_BATCH`,
    `409 WITHHOLDING_IN_BATCH`): la transferencia se concilia completa (C4-D05). Un lote mal cargado se anula y se
    carga de nuevo (C4-D03).

### Acreditación del lote

11. La transferencia es **un solo movimiento del banco**: se acredita una vez por lote, con la regla 5 de CON-02
    aplicada al lote: cuenta activa, fecha de acreditación no anterior a la del lote, importe acreditado y gastos
    bancarios; **diferencia** = acreditado + gastos − importe de la transferencia, con motivo y la política
    `settlement_difference`. Confirmar, rechazar (el dinero no llegó) y anular la acreditación del lote se hacen sobre el
    lote; cada uno de sus cobros recibe su fila de acreditación (como en las liquidaciones de tarjeta), así el estado
    "pendiente", el `PAYMENT_SETTLED` y la bandeja de CON-02 siguen funcionando sin cambios.
12. Un cobro de un lote no se confirma ni se rechaza suelto (`422 PAYMENT_IN_BATCH`). En la bandeja de pendientes el lote
    aparece como **una fila** (código, pagador, facturas, importe de la transferencia).
13. Rechazar la acreditación del lote avisa a los usuarios con `payment-batches.cancel` por la bandeja interna (como
    CON-02, P-6): el lote se anula después.

### Auditoría

14. Todo queda en la auditoría: alta y anulación del lote, y alta, confirmación, rechazo y anulación de su acreditación.

**Ejemplo:** la aseguradora transfiere 4.300.000 por tres facturas a crédito con saldos 2.000.000, 1.500.000 y
1.200.000, y envía un comprobante de retención de IVA de 100.000 sobre la primera. Lote: cobros de 1.900.000, 1.500.000
y 900.000 (suma 4.300.000 = transferencia), retención de 100.000 en la primera. Saldos después: 0, 0 y 300.000 (C4-D02).
Si la transferencia fuera de 4.700.000 y las facturas solo deben 4.600.000 (menos la retención), el lote no se registra
hasta la Fase 2B. El extracto muestra 4.295.000: se acredita con 5.000 de gastos bancarios y sin diferencia.

## 4. Datos

Migraciones de taller desde `000110` (tablas y columnas) y una de permisos y política, como `000109`.

### `payment_batches`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `code` | string(20), único | `LOT-000001` (serie `PAYMENT_BATCH`) |
| `client_id` | FK `clients` | El pagador |
| `method` | string | `transfer` o `check` (`PaymentMethod`) |
| `batch_date` | date | La fecha de los cobros |
| `reference` | string(100) | Obligatoria |
| `bank` | string(100), null | Obligatorio en cheque |
| `transfer_amount` | decimal(14,2) | Igual a la suma de sus cobros (regla 4) |
| `notes` | text, null | |
| `status` | string | `registered` o `cancelled` (enum `PaymentBatchStatus`) |
| `created_by` y columnas de anulación (SEG-03) | | Se agrega a `CancellationTraceTest` |
| `timestamps` | | |

`payments.payment_batch_id` e `invoice_withholdings.payment_batch_id`: FK nulas, con índice.

### `payment_batch_settlements`

La acreditación del lote; la vigente es la no anulada (como `payment_settlements`, con índice único parcial en MySQL y
bloqueo en el servicio para SQLite).

| Columna | Tipo | Notas |
|---|---|---|
| `id`, `payment_batch_id` | | |
| `status` | string | `awaiting_approval`, `confirmed`, `rejected`, `cancelled` (`PaymentSettlementStatus`) |
| `bank_account_id`, `credited_on`, `credited_amount`, `bank_charges`, `difference_amount`, `difference_reason` | | Como en `payment_settlements`; null si fue rechazada |
| `notes`, `rejection_reason` | text, null | |
| `created_by` y columnas de anulación | | |

`payment_settlements.payment_batch_settlement_id`: FK nula (nombre de índice propio, menos de 64 caracteres). Sus filas
llevan `credited_amount` igual al cobro y diferencia 0: la diferencia del lote queda en la cabecera.

## 5. API

| Método y ruta | Permiso | Qué hace |
|---|---|---|
| `GET payment-batches` | `payment-batches.index` | Lotes, paginados; filtros por pagador, estado, medio, fechas y estado de acreditación |
| `GET payment-batches/{id}` | `payment-batches.show` | El lote, con sus cobros, retenciones y acreditación |
| `POST payment-batches/preview` | `payment-batches.store` | Vista previa sin guardar (regla 6, P-5) |
| `POST payment-batches` | `payment-batches.store` | Registrar el lote (reglas 1 a 8) |
| `POST payment-batches/{id}/cancel` | `payment-batches.cancel` | Anular el lote (regla 9). `200`, o `202` con la solicitud si la política lo pide |
| `POST payment-batches/{id}/settlement` | `payment-settlements.confirm` | Acreditar el lote (regla 11). `201`, o `202` con la solicitud |
| `POST payment-batches/{id}/settlement/reject` | `payment-settlements.reject` | Rechazar (reglas 11 y 13) |
| `POST payment-batch-settlements/{id}/cancel` | `payment-settlements.cancel` | Anular la acreditación del lote |

Las facturas abiertas del pagador salen de `clients/{client}/statement` (COB-05), que el cajero ya tiene.
`PaymentResource` e `InvoiceWithholdingResource` suman `payment_batch` (`id` y `code`, o `null`); `GET
payment-settlements/pending` suma la fila del lote (regla 12). Los campos nuevos no cambian los existentes.

`error_code` nuevos: `PAYMENT_BATCH_AMOUNT_MISMATCH` (422), `PAYMENT_BATCH_EXCEEDS_BALANCE` (422),
`PAYMENT_BATCH_INVOICE_PAYER` (422, factura de otro pagador), `PAYMENT_BATCH_SETTLED` (409),
`PAYMENT_BATCH_NOT_CANCELLABLE` (422, ya anulado), `PAYMENT_IN_BATCH` (409 al anular, 422 al acreditar suelto) y
`WITHHOLDING_IN_BATCH` (409).

**Cambio en endpoints existentes:** `POST payments/{id}/cancel`, `POST invoices/{invoice}/withholdings/{withholding}/cancel`,
`POST payments/{payment}/settlement` y `.../settlement/reject` responden los `error_code` nuevos de la regla 10 y 12
cuando el cobro o la retención pertenece a un lote. Los demás contratos no cambian.

## 6. Permisos y aprobaciones

| Permiso | Adm | Caj | Origen |
|---|---|---|---|
| `payment-batches.index`, `.show`, `.store` | ✓ | ✓ | Matriz, Fase 3 |
| `payment-batches.cancel` | ✓ | | Matriz, Fase 3 |
| `payment-batches.approve-cancel` | ✓ | | Nuevo, para aprobar `payment_batch_cancel` (patrón `*.approve-cancel` de SEG-04) |

`SensitiveOperation::PAYMENT_BATCH_CANCEL` ("Anular un lote de pago"), sin política activa al migrar (modo `none`). La
acreditación del lote usa los `payment-settlements.*` existentes. El resto de los roles no cambia.

## 7. Interfaz

* **Lotes de pago** (`/payment-batches`, grupo Caja del menú): lista con código, pagador, medio, fecha, importe,
  facturas, estado y acreditación; detalle con sus cobros, retenciones y acreditación, y "Anular" para el administrador.
* **Registrar lote:** página propia (no modal, por el tamaño): pagador (cliente o aseguradora), datos de la transferencia
  y la tabla de sus facturas abiertas con su saldo, donde se carga el cobro de cada una y, opcionalmente, sus
  retenciones. "Vista previa" muestra lo que calcula la API: saldo después por factura y total imputado contra la
  transferencia. Registrar queda deshabilitado hasta que la vista previa no tenga diferencias (el backend lo valida
  igual).
* **Acreditaciones** (CON-02): en "Pendientes", el lote es una fila con "Confirmar" y "Rechazar"; el formulario es el de
  la transferencia, con el importe del lote.
* **Detalle de la factura:** el cobro o la retención de un lote muestra su código con un enlace al lote, y no ofrece
  "Anular".

## 8. Entregas

Propuesta (P-1): **una entrega**. Registrar, anular y acreditar el lote van juntos: un lote sin acreditación dejaría
sus cobros sin forma de acreditarse (la regla 12 bloquea hacerlo uno por uno).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Una entrega o dos? | Una (sección 8) | Dos: el lote primero y su acreditación después, con los cobros acreditables sueltos mientras tanto |
| P-2 | ¿Cuántas facturas como mínimo? | Dos: con una sola es un cobro común | Una o más: el lote también para una factura con su retención |
| P-3 | ¿El lote entra en la caja abierta del usuario? | Sí, con la regla de cualquier cobro que no es en efectivo (regla 8) | Siempre fuera de caja: es dinero que va al banco |
| P-4 | ¿La acreditación es una por lote? | Sí: la transferencia es un movimiento del banco (regla 11) | Por cobro, como CON-02a: los gastos y la diferencia se repartirían a mano |
| P-5 | ¿Vista previa calculada por el backend? | Sí, como la liquidación de tarjeta (CON-02b) | Sin vista previa: los saldos se ven después de guardar |
| P-6 | ¿Se anula el lote entero o se permite anular un cobro suelto? | Entero (reglas 9 y 10): la transferencia se concilia completa | Cobro suelto, con el lote marcado "incompleto" |
| P-7 | ¿Política de aprobación propia para anular un lote? | Sí, `payment_batch_cancel`, configurable aparte de `payment_cancel` | Usar la de `payment_cancel` |
| P-8 | ¿Un lote admite facturas al contado? | Sí, solo los cobros; las retenciones siguen siendo de facturas a crédito | Solo facturas a crédito |
| P-9 | ¿Los cobros anteriores de una misma transferencia se agrupan en un lote? | No: CON-03 vale para los lotes nuevos; los anteriores siguen sueltos | Una herramienta para agrupar cobros ya registrados |

## 10. Fuera de alcance

* El excedente como saldo a favor y el dinero pendiente de imputación (C4-D05): Fase 2B, que extenderá la regla 4.
* Lotes de tarjeta: las liquidaciones de la procesadora ya agrupan sus cobros (CON-02b).
* Conciliación contra el extracto (CON-04) y reportes (CON-05).
* Repartir automáticamente la transferencia entre las facturas (por antigüedad u otro criterio): la imputación la carga el
  usuario.
* Lotes con facturas de varios pagadores, en moneda extranjera o importados de un archivo.

## 11. Pruebas y documentación

**Backend:** lote correcto (cobros, recibos, retenciones y saldos); imputación incompleta y excedente
(`PAYMENT_BATCH_AMOUNT_MISMATCH`); cobro + retención sobre el saldo; factura de otro pagador, repetida, no emitida o
anterior a la emisión; retención sobre factura al contado; un error en la última línea revierte todo (sin cobros, sin
retenciones, sin recibos ni código consumido); anular el lote (con y sin política), bloqueo por acreditación y
`PAYMENT_IN_BATCH` / `WITHHOLDING_IN_BATCH` al anular suelto; acreditar, rechazar y anular la acreditación del lote,
con diferencia y política; la bandeja de pendientes con el lote; el saldo de cada factura idéntico antes y después de
acreditar; concurrencia en MySQL (`billing_concurrency.php`, escenario nuevo `lote`: un lote y cobros sueltos sobre las
mismas facturas, y dos lotes cruzados en distinto orden, sin bloqueos mutuos); auditoría; permisos por rol.

**Frontend:** Vitest de la página de registro (cuerpo del request, vista previa y errores `422` por línea) y de la fila
del lote en acreditaciones, ESLint y build. Revisión en el navegador con administrador (todo, incluida la anulación),
cajero (registrar, acreditar y rechazar, sin anular) y recepcionista (403).

**Documentación:** reglas de negocio (sección nueva 6.50), historial (aprobación e implementación), matriz de permisos
("existen desde CON-03" y `approve-cancel`), `SensitiveOperation` en SEG-04, `DocumentSeries`, módulos, plan
(sección 7) y roadmap; este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
