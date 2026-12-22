# Diseño de COB-07 a COB-09: saldos a favor, anticipos y notas de crédito sobre lo cobrado

Diseño funcional y de datos de la Fase 2B de la línea FCS ([plan](plan-facturacion-cobros-siniestros.md), sección 4,
Fase 2, "2B"). Incorpora las respuestas de la contadora a C-1 y C-2 (historial 2.189) y completa lo que CON-03 dejó
afuera: el excedente de una transferencia como saldo a favor (C4-D05, [diseño de CON-03](diseno-con-03.md), sección 10).

**Estado:** IMPLEMENTADO el 2026-12-22. APROBADO el 2026-12-21 por el usuario, con las diez preguntas de la sección 9 respondidas según la propuesta
(historial 2.201). Se implementa en dos entregas (sección 8); ninguna empieza sin su autorización. **Entrega 1 (COB-07
y COB-09) implementada el 2026-12-22** (historial 2.202, reglas 6.53); la contadora confirmó sin cambios la forma de la
factura final (P-10, regla 19; historial 2.203) y la **entrega 2 (COB-08) se implementó el 2026-12-22** (historial 2.204, reglas 6.54).

## 1. Punto de partida

| Tema | Situación en el código (2026-12-21) |
|---|---|
| Saldo de la factura | `Invoice::balance()` = total − cobrado − notas de crédito − retenido. Las precargas `withSum` (`paid_total`, `credited_total`, `withheld_total`) están en unos 15 archivos: `InvoiceController`, `ShowInvoiceResource`, `ShowPaymentResource`, `ReportService`, `ReportExportService`, `ClaimSummaryService`, `NotificationReminderService`, `AllocationBillingService` y otros |
| Notas de crédito | Externas, registradas sobre una factura emitida (P10, FAC-03). `CreditNoteService::register` rechaza la que supera el saldo: `422 CREDIT_NOTE_EXCEEDS_BALANCE` ("para acreditar lo cobrado, anule antes el pago") |
| Cobros | `PaymentService::register`: hasta el saldo (`PAYMENT_EXCEEDS_BALANCE`); sesión de caja con `CashSessionService::resolveFor` (COB-03) |
| Lotes | `PaymentBatchService` (CON-03, reglas 6.50): la transferencia debe quedar imputada entera (`PAYMENT_BATCH_AMOUNT_MISMATCH`). El excedente se dejó para esta fase |
| Facturación de la OT | `InvoiceService::generate` (OT completada, una factura vigente por OT: `WORK_ORDER_ALREADY_INVOICED`, total igual a la venta del cierre: `INVOICE_TOTAL_MISMATCH`) y `generateForAllocation` (siniestro: una factura vigente por cliente y versión del reparto). `invoices.work_order_id` es obligatorio |
| Anticipos | No existen. La OT nace al aprobar el presupuesto (`WorkOrderService::createFromBudget`) |
| Entrega | `VehicleDeliveryService` exige saldo cero en las facturas al contado de la OT |
| SEG-04 | `client_refund` (devolución, umbral por importe, aprueba `client-refunds.approve`) y `client_credit_cancel` (aprueba `client-credits.approve-cancel`) están en el catálogo y responden `422 OPERATION_NOT_AVAILABLE` hasta esta fase |
| Permisos | La [matriz](matriz-permisos.md), "Fase 2B", prevé `client-credits.index`, `.show`, `.store`, `.apply`, `.refund` (administrador y cajero) y `.cancel` (administrador). Todavía no existen |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan | Saldo a favor, aplicación y devolución son operaciones distintas y **sin automatismos**; la aplicación siempre indica la factura y reduce `balance()`; la devolución es un egreso real que pasa por SEG-04 | Reglas 1 a 16 |
| C1-D01 | Cobrar un anticipo hace nacer el IVA: se emite una **factura de anticipo** | El anticipo no es un saldo a favor: es una factura (reglas 17 y 18). Cambia lo que el plan llamaba recibo `ANT-` |
| C1-D02 | La factura final va **por la diferencia**, asociada a la del anticipo, que no se vuelve a facturar ni a cobrar | Líneas de descuento del anticipo en la factura final (reglas 19 a 21) |
| C1-D03 | El anticipo se aplica solo a su operación y su receptor | Misma OT y mismo cliente. Entre dueño y aseguradora, nunca desde el sistema (la contadora lo valida caso por caso, fuera del sistema) |
| C1-D04 y C2-D04 | Devolver es nota de crédito más salida de dinero, dos operaciones | El anticipo que sobra se acredita con una nota y el saldo a favor que nace se devuelve (regla 23) |
| C1-D05 y C2 (6) | Nada vence ni pasa a ingreso por el paso del tiempo: antigüedad, alertas y resolución administrativa documentada | Reglas 15, 16 y 24 |
| C2-D01 | La nota de crédito sobre una factura pagada **no anula el pago** | COB-09: lo que la nota supera del saldo pasa a saldo a favor (regla 2) |
| C2-D02 | La aplicación deja una constancia: no es factura, nota de crédito ni movimiento de dinero | Código `APL-` y sin caja (regla 7) |
| C2-D04 | La devolución deja un comprobante con medio, motivo, quién autorizó y quién ejecutó; en efectivo, la firma del cliente | Código `DEV-` con PDF y línea de firma (regla 11) |
| C2-D05 | Titular identificado; se aplica solo a facturas del mismo receptor | Mismo `client_id` (regla 6) |
| C4-D05 | El dinero de más de una transferencia es saldo a favor del pagador; si no se sabe cómo repartirla, queda pendiente de imputación | El lote admite un remanente que pasa a saldo a favor del pagador (regla 4) |
| Historial 2.189 | `Invoice::balance()` sigue siendo la fuente única del saldo; un depósito en garantía no es un anticipo | Regla 3; el depósito queda fuera de alcance |

## 3. Reglas propuestas

### COB-07 y COB-09: el saldo a favor

1. Un **saldo a favor** (`client_credits`) es dinero ya cobrado que el taller le debe a un cliente (o a una aseguradora,
   por su cliente vinculado). Tiene titular (`client_id`), importe, fecha, origen y un código interno `SAF-000001`. Nace
   **solo** de dos orígenes, nunca a mano:
   * **nota de crédito sobre lo cobrado** (COB-09): la parte de la nota que supera el saldo de la factura;
   * **remanente de un lote de pago** (C4-D05): lo que la transferencia trae de más o lo que no se sabe a qué facturas
     imputar.
2. **COB-09.** Se quita `CREDIT_NOTE_EXCEEDS_BALANCE`: una nota de crédito vale hasta lo que le queda a cada línea, como
   hoy, aunque la factura esté cobrada. Si la nota supera el saldo, en la misma transacción nace un saldo a favor por la
   diferencia y la factura queda en cero. El pago no se toca (C2-D01). Ejemplo: factura de 1.000.000 cobrada entera;
   nota de 300.000 → saldo de la factura 0 y saldo a favor de 300.000. Con 200.000 sin cobrar, la misma nota deja la
   factura en 0 y un saldo a favor de 100.000.
3. **Saldo de la factura:** `balance()` = total − cobrado − notas de crédito − retenido − **aplicaciones recibidas** +
   **saldos a favor que nacieron de ella**. Así la factura de origen no queda negativa y la que recibe la aplicación baja
   su saldo. `paymentStatus()` cuenta la aplicación como cobrada (`partial` o `paid`). Todas las precargas `withSum` suman
   las dos columnas nuevas: el saldo es idéntico en factura, cuentas por cobrar, siniestro, entrega, estado de cuenta y
   recordatorios (aceptación del plan).
4. **Remanente del lote.** Un lote puede registrar menos imputación que la transferencia solo si se marca "el remanente
   queda como saldo a favor" (`credit_remainder: true`); sin la marca sigue `PAYMENT_BATCH_AMOUNT_MISMATCH`. El saldo a
   favor nace con el lote, a nombre de su pagador. El lote puede tener una sola factura o ninguna en ese caso (P-6): una
   transferencia que no se sabe a qué facturas imputar queda entera como saldo a favor y se aplica después. La
   acreditación del lote (CON-02) no cambia: se acredita la transferencia entera.
5. **Saldo disponible** de un saldo a favor = importe − aplicado − devuelto − dado de baja (todo lo vigente). Estado
   calculado: `available` (le queda), `used` (en cero) o `cancelled` (anulado su origen).

### Aplicación a una factura

6. **Aplicar** es manual e indica la factura: factura **emitida**, del **mismo cliente** que el saldo a favor
   (`422 CLIENT_CREDIT_OTHER_CLIENT`) y, si el saldo nació de una factura de anticipo, de **la misma OT**
   (`422 CLIENT_CREDIT_OTHER_OPERATION`, C1-D03). Importe hasta el disponible del saldo y hasta el saldo de la factura
   (`422 CLIENT_CREDIT_EXCEEDS_AVAILABLE`, `422 CLIENT_CREDIT_EXCEEDS_BALANCE`). Fecha no anterior a la del saldo ni a la
   emisión de la factura.
7. La aplicación es una **constancia** con código `APL-000001` (C2-D02): sin caja, sin recibo `REC-` y sin acreditación
   bancaria. No es un cobro: no entra en el resumen de caja ni en los reportes de cobros, y en el estado de cuenta figura
   como "Aplicación de saldo a favor".
8. Se anula con motivo (SEG-03), solo el administrador: el importe vuelve al saldo a favor y a la factura. No se anula si
   la factura está anulada (primero hay que resolver la factura, como con los cobros).

### Devolución de dinero

9. **Devolver** es un egreso real, contra un saldo a favor con disponible: importe hasta el disponible, medio (`cash`,
   `transfer` o `check`), fecha, motivo y, en transferencia o cheque, la cuenta bancaria del taller de la que sale (CON-01)
   y la referencia. Pasa por la política `client_refund` (SEG-04): con política activa queda en `202` hasta que otro
   usuario con `client-refunds.approve` la apruebe; el comprobante guarda quién la pidió (autorizó) y quién la ejecutó.
10. **En efectivo sale de la caja**: siempre exige una sesión abierta del usuario, aunque el ajuste "exigir caja para
    cobrar en efectivo" esté apagado (P-4), y entra al esperado del arqueo como egreso. Transferencia y cheque se vinculan
    a la sesión abierta si hay una (resumen por medio), sin tocar el efectivo, como los cobros (COB-03).
11. Cada devolución tiene código `DEV-000001` y un **comprobante en PDF** con el titular, el saldo a favor y su origen,
    importe, medio, motivo, quién autorizó, quién ejecutó y una línea para la firma del cliente (C2-D04).
12. Se anula con motivo, solo el administrador: el importe vuelve al saldo a favor. En efectivo con la sesión ya cerrada,
    la anulación entra como contrapartida en la sesión abierta de quien anula (COB-04, D-07d).

### Anulación del origen y baja administrativa

13. Mientras el saldo a favor tenga aplicaciones o devoluciones vigentes, su origen no se anula:
    `409 CREDIT_NOTE_CREDIT_USED` (nota de crédito) y `409 PAYMENT_BATCH_CREDIT_USED` (lote). Sin uso, anular la nota o el
    lote anula también su saldo a favor, en la misma transacción.
14. Un cobro o una retención de una factura que dio origen a un saldo a favor vigente no se anula
    (`409 INVOICE_HAS_CLIENT_CREDIT`): anular el cobro dejaría la factura debiendo y el dinero devuelto o aplicado igual.
    Primero se anula la nota de crédito (regla 13).
15. **Baja administrativa** (C2 (6)): el administrador puede dar de baja el disponible de un saldo a favor con un motivo
    obligatorio (por ejemplo, la resolución que documentó la contadora). Pasa por la política `client_credit_cancel`
    (SEG-04). No toca la factura de origen. Es la única forma de dejar en cero un saldo sin aplicarlo ni devolverlo, y
    nunca ocurre sola.
16. **Antigüedad:** la lista de saldos a favor muestra la antigüedad del disponible y permite filtrar por más de 30, 60 y
    90 días. Sin alertas automáticas en esta fase (P-8).

### COB-08: anticipos

17. Un **anticipo** se documenta con una **factura de anticipo** (`invoices.kind = advance`, C1-D01). Se genera desde una
    OT que no está cancelada y que todavía no tiene factura final vigente para ese cliente: cliente (el dueño o, en un
    siniestro, un cliente con porción en el reparto vigente o en el presupuesto), importe, tasa de IVA (por defecto la
    del taller, P-2) y descripción ("Anticipo OT-000123"). Una sola línea. Después sigue el circuito de cualquier
    factura: borrador, emisión con timbrado, cobro con recibo, anulación, notas de crédito.
18. Las facturas de anticipo **no cuentan** como la factura de la OT: `WORK_ORDER_ALREADY_INVOICED`, la factura vigente
    por responsable del reparto, el control de los repartos (INT-01) y el reporte de documentos sin facturar las
    excluyen. Sí cuentan para la entrega (una de contado con saldo la frena, como hoy) y para las cuentas por cobrar.
19. **Factura final por la diferencia** (C1-D02): al generar la factura final de la OT (o la de un cliente desde el
    reparto), el sistema agrega una **línea de descuento** por cada factura de anticipo **emitida** de la misma OT y el
    mismo cliente, por su total menos sus notas de crédito, con su misma tasa de IVA, el número de la factura de anticipo
    en la descripción y el importe en negativo. Es obligatoria por norma, no una aplicación de saldo: el usuario no la
    elige ni la edita, y el control `INVOICE_TOTAL_MISMATCH` se hace sobre las demás líneas.
20. Si los anticipos superan el total de la factura final, no se genera (`422 ADVANCE_EXCEEDS_INVOICE`, con el
    excedente): primero se registra la nota de crédito sobre la factura de anticipo por lo que sobra, que nace como saldo
    a favor (regla 2) y se devuelve (regla 9). Un anticipo en borrador o sin emitir no se descuenta y frena la generación
    (`409 ADVANCE_INVOICE_DRAFT`): se emite o se elimina antes (P-3).
21. Una factura de anticipo descontada en una factura final vigente no se anula ni recibe notas de crédito
    (`409 ADVANCE_ALREADY_DEDUCTED`): primero se anula la factura final. Una factura de anticipo con saldo sin cobrar se
    descuenta igual: lo que falta se sigue debiendo en la factura de anticipo (P-3).
22. **Siniestros:** el anticipo del dueño solo se descuenta de la factura del dueño desde el reparto; el de la aseguradora,
    de la de la aseguradora. Pasar un anticipo de uno al otro no se hace en el sistema (C1-D03).
23. **OT cancelada con anticipo:** el anticipo no se descuenta de nada. Se resuelve con una nota de crédito sobre la
    factura de anticipo (nace el saldo a favor, regla 2) y la devolución (regla 9), o se deja hasta que el cliente decida.
    Ese saldo a favor solo se aplica a la misma OT (regla 6), así que en la práctica se devuelve.
24. **Anticipos sin aplicar:** la lista de anticipos muestra los emitidos que todavía no se descontaron, con su antigüedad
    y el estado de la OT (C1-D05). Nada se da de baja solo.

### Concurrencia y auditoría

25. Orden de bloqueo: **factura → saldo a favor → serie de códigos** al aplicar; **saldo a favor → sesión de caja → serie**
    al devolver; **factura → nota de crédito → saldo a favor** al registrar o anular la nota; **facturas del lote (por
    id) → serie de lotes → cobros → saldo a favor** en el lote; **OT → facturas de anticipo de la OT (por id) → factura
    final** al generar la factura final. Dos aplicaciones o devoluciones simultáneas del mismo saldo a favor no lo dejan
    negativo (escenario nuevo de `billing_concurrency.php` en MySQL).
26. Auditoría de todo: nacimiento y anulación del saldo a favor, aplicación, devolución, baja y sus anulaciones, y la
    factura de anticipo como cualquier factura.

**Ejemplo completo.** OT-000200 de un cliente particular, presupuesto 5.500.000 con IVA 10 %. El cliente deja 1.100.000
de anticipo: factura de anticipo 001-001-0000501 por 1.100.000 (IVA 100.000), cobrada en efectivo. La OT termina en
5.500.000; la factura final 001-001-0000530 lleva las líneas de la OT (5.500.000) y "Anticipo, factura 001-001-0000501"
por −1.100.000: total 4.400.000 (IVA 400.000). Si después hay un descuento de 300.000, se registra la nota de crédito
sobre la factura final; si ya estaba cobrada, nace un saldo a favor de 300.000 (SAF-000012) que se aplica a otra factura
del mismo cliente (APL-000004) o se le devuelve en efectivo desde la caja (DEV-000003, con su firma).

## 4. Datos

Migraciones de taller desde `000115` (tablas y columnas) y una de permisos y series.

### `client_credits`

| Columna | Tipo | Notas |
|---|---|---|
| `id`, `code` | | `SAF-000001` (serie `CLIENT_CREDIT`) |
| `client_id` | FK `clients` | El titular |
| `origin` | string | `credit_note` o `payment_batch` (enum `ClientCreditOrigin`) |
| `invoice_credit_note_id` | FK null | Origen nota de crédito |
| `source_invoice_id` | FK null | La factura de la nota (suma en su `balance()`, regla 3) |
| `payment_batch_id` | FK null | Origen lote |
| `work_order_id` | FK null | Solo si la factura de origen es de anticipo (regla 6) |
| `credit_date` | date | Fecha de la nota o del lote |
| `amount` | decimal(14,2) | |
| `written_off_amount`, `written_off_at`, `written_off_by`, `written_off_reason` | null | Baja administrativa (regla 15) |
| `status` | string | `registered` o `cancelled` (con su origen) |
| columnas de anulación (SEG-03), `created_by`, `timestamps` | | Se agrega a `CancellationTraceTest` |

### `client_credit_applications`

`id`, `code` (`APL-`, serie `CREDIT_APPLICATION`), `client_credit_id`, `invoice_id`, `application_date`, `amount`,
`notes`, `status` (`registered`/`cancelled`), columnas de anulación, `created_by`, `timestamps`.

### `client_refunds`

`id`, `code` (`DEV-`, serie `CLIENT_REFUND`), `client_credit_id`, `refund_date`, `amount`, `method` (`PaymentMethod`:
`cash`, `transfer` o `check`), `bank_account_id` (FK null, obligatoria en transferencia y cheque), `reference`, `reason`,
`cash_session_id` (FK null), `requested_by` (quien autorizó o pidió), `created_by` (quien ejecutó), `operation_approval_id`
(null), `status`, columnas de anulación, `timestamps`.

### Cambios en tablas existentes

* `invoices.kind`: string, `standard` por defecto (enum `InvoiceKind`: `standard`, `advance`); índice
  (`work_order_id`, `kind`, `status`).
* `invoice_items.advance_invoice_id`: FK null a `invoices`. Marca la línea de descuento del anticipo (regla 19); no se
  edita.
* `payment_batches.credit_remainder_amount`: decimal, 0 por defecto (regla 4).
* La sesión de caja suma las devoluciones en efectivo al esperado (egreso) y las de otros medios al resumen por medio.

## 5. API

| Método y ruta | Permiso | Qué hace |
|---|---|---|
| `GET client-credits` | `client-credits.index` | Saldos a favor, paginados; filtros por titular, origen, estado y antigüedad |
| `GET client-credits/{id}` | `client-credits.show` | El saldo, con sus aplicaciones, devoluciones y baja |
| `POST client-credits/{id}/applications` | `client-credits.apply` | Aplicar a una factura (reglas 6 y 7) |
| `POST client-credit-applications/{id}/cancel` | `client-credits.cancel` | Anular una aplicación (regla 8) |
| `POST client-credits/{id}/refunds` | `client-credits.refund` | Devolver (reglas 9 a 11). `201`, o `202` con la solicitud |
| `GET client-refunds/{id}/pdf` | `client-credits.show` | Comprobante de la devolución |
| `POST client-refunds/{id}/cancel` | `client-credits.cancel` | Anular una devolución (regla 12) |
| `POST client-credits/{id}/write-off` | `client-credits.cancel` | Baja administrativa (regla 15). `200`, o `202` con la solicitud |
| `POST work-orders/{id}/advance-invoices` | `invoices.store` | Generar una factura de anticipo en borrador (regla 17) |
| `GET advance-invoices` | `invoices.index` | Anticipos, con su estado de descuento y antigüedad (regla 24) |

`clients/{client}/statement` (COB-05) suma los saldos a favor disponibles del cliente y los movimientos nuevos
(nacimiento, aplicación, devolución y baja). `ShowInvoiceResource` suma `kind`, `applied_credit_total`,
`generated_credit_total`, sus aplicaciones y saldos a favor, y en la factura final las líneas de anticipo con su factura.

`error_code` nuevos: `CLIENT_CREDIT_OTHER_CLIENT`, `CLIENT_CREDIT_OTHER_OPERATION`, `CLIENT_CREDIT_EXCEEDS_AVAILABLE`,
`CLIENT_CREDIT_EXCEEDS_BALANCE`, `CLIENT_CREDIT_NOT_AVAILABLE` (anulado o en cero) (422);
`CLIENT_CREDIT_APPLICATION_NOT_CANCELLABLE`, `CLIENT_REFUND_NOT_CANCELLABLE` (422); `CREDIT_NOTE_CREDIT_USED`,
`PAYMENT_BATCH_CREDIT_USED`, `INVOICE_HAS_CLIENT_CREDIT` (409); `ADVANCE_EXCEEDS_INVOICE`,
`ADVANCE_INVOICE_NOT_ALLOWED` (OT cancelada o ya facturada) (422); `ADVANCE_INVOICE_DRAFT`, `ADVANCE_ALREADY_DEDUCTED`
(409). La devolución en efectivo sin caja responde el `CASH_SESSION_REQUIRED` existente.

**Cambios en endpoints existentes:** `POST invoices/{invoice}/credit-notes` deja de responder
`CREDIT_NOTE_EXCEEDS_BALANCE` y puede crear un saldo a favor (la respuesta suma `client_credit`); `POST payment-batches`
y `.../preview` aceptan `credit_remainder`; las anulaciones de cobro, retención, nota y lote responden los `409` de las
reglas 13 y 14; `POST work-orders/{id}/invoice` y la factura desde el reparto agregan las líneas de anticipo y responden
los errores de las reglas 20 y 21. Los demás contratos no cambian: solo se suman campos.

## 6. Permisos y aprobaciones

| Permiso | Adm | Caj | Origen |
|---|---|---|---|
| `client-credits.index`, `.show`, `.apply`, `.refund` | ✓ | ✓ | Matriz, Fase 2B |
| `client-credits.cancel` | ✓ | | Matriz, Fase 2B (anula aplicaciones y devoluciones y da de baja) |
| `client-refunds.approve`, `client-credits.approve-cancel` | ✓ | | Matriz, aprobaciones de SEG-04 |

`client-credits.store` de la matriz **no se crea**: no hay alta manual de saldos (regla 1) y el anticipo se factura con
`invoices.store`, que el cajero ya tiene. Las operaciones `client_refund` y `client_credit_cancel` de SEG-04 pasan a estar
disponibles, sin política activa al migrar (modo `none`). El resto de los roles no cambia.

## 7. Interfaz

* **Saldos a favor** (`/client-credits`, grupo Caja): lista con código, titular, origen, fecha, importe, disponible,
  antigüedad y estado; detalle con el origen enlazado, aplicaciones, devoluciones y las acciones "Aplicar", "Devolver" y
  "Dar de baja" según el permiso.
* **Aplicar:** elige una factura emitida con saldo del mismo cliente (y de la misma OT si corresponde) e importe, con el
  saldo antes y después que devuelve la API.
* **Devolver:** importe, medio, cuenta y referencia; en efectivo, la caja abierta. Al terminar, descarga del comprobante.
* **Factura:** en el detalle, las aplicaciones recibidas y el saldo a favor nacido de ella; al registrar una nota de
  crédito que supera el saldo, un aviso de que el excedente será saldo a favor.
* **Cliente:** el estado de cuenta muestra el saldo a favor disponible.
* **OT:** "Generar factura de anticipo" y la lista de sus anticipos; la factura final muestra las líneas de descuento.
* **Lote de pago:** la casilla "El remanente queda como saldo a favor del pagador", con el importe en la vista previa.

## 8. Entregas

Propuesta (P-1): **dos entregas**.

1. **COB-07 y COB-09 (más el remanente del lote):** saldo a favor, aplicación, devolución, baja y nota de crédito sobre lo
   cobrado. Es el núcleo: cambia `balance()` y sus precargas, y conviene asentarlo antes de tocar la facturación de la OT.
2. **COB-08:** facturas de anticipo y factura final por la diferencia. Usa la entrega 1 para el anticipo que sobra.

El orden del plan (COB-07 → COB-08 → COB-09) se ajusta porque, con C-1, el anticipo ya no es un saldo a favor y COB-09 es
el origen natural de los saldos.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cuántas entregas? | Dos (sección 8) | Una sola; o tres, como el plan |
| P-2 | ¿Qué tasa de IVA lleva la factura de anticipo? | La del taller por defecto (10 %), editable en el borrador | Proporcional a las tasas del presupuesto |
| P-3 | ¿Se descuenta un anticipo emitido que no está cobrado entero? | Sí: lo que falta se sigue debiendo en la factura de anticipo (regla 21). Un anticipo en borrador frena la factura final | Exigir que el anticipo esté cobrado antes de generar la factura final |
| P-4 | ¿La devolución en efectivo exige siempre una caja abierta? | Sí, aunque cobrar en efectivo no la exija (regla 10): el dinero sale de un cajón | Seguir el ajuste del taller (D-07a), como los cobros |
| P-5 | ¿Se puede pedir un anticipo antes de que exista la OT (con el presupuesto enviado y sin aprobar)? | No: la OT nace al aprobar el presupuesto, y el anticipo cuelga de ella | Sí, desde el presupuesto, y pasa a la OT al aprobarlo |
| P-6 | ¿Un lote puede quedar entero como saldo a favor (sin facturas), para la transferencia que no se sabe imputar? | Sí (regla 4, C4-D05) | Al menos una factura; lo demás se resuelve fuera del sistema |
| P-7 | ¿Un cobro suelto que supera el saldo de la factura genera saldo a favor? | No: sigue `PAYMENT_EXCEEDS_BALANCE`. El cajero cobra lo que se debe | Sí, con una marca como el lote |
| P-8 | ¿Alertas automáticas por antigüedad de los saldos a favor y anticipos? | No en esta fase: filtros por antigüedad en las listas (reglas 16 y 24) | Recordatorio en la bandeja interna a los 30, 60 y 90 días |
| P-9 | ¿La baja administrativa de un saldo a favor existe? | Sí, solo el administrador, con motivo y política `client_credit_cancel` (regla 15) | No: un saldo a favor solo se aplica o se devuelve |
| P-10 | ¿Hay que confirmar con la contadora la forma de la factura final (líneas negativas del anticipo con su IVA)? | Sí, antes de la entrega 2: es la forma habitual, pero el formato del documento impreso es fiscal | No, se implementa así |

## 10. Fuera de alcance

* Aplicación automática de saldos a favor y anticipos (plan, sección 6.5).
* Aplicar un anticipo del dueño a una factura de la aseguradora, o al revés (C1-D03, caso por caso fuera del sistema).
* Emitir notas de crédito fiscales desde el sistema: siguen siendo externas y se registran (P10).
* Depósitos en garantía, que no son anticipos (historial 2.189).
* Conciliar las devoluciones por transferencia o cheque contra el extracto (CON-04): quedan como líneas del extracto sin
  movimiento registrado, como hoy. Puede ser una tarea siguiente.
* Saldos a favor de proveedores (anticipos a proveedores).

## 11. Pruebas y documentación

**Backend:** nota de crédito sobre factura pagada, parcial y total, con nacimiento del saldo a favor y saldo de la factura
en cero; `balance()` idéntico con y sin precargas en todas las pantallas que lo usan; aplicación con cada límite
(otro cliente, otra OT, disponible, saldo de la factura, factura no emitida) y su anulación; devolución en cada medio,
con y sin política, en efectivo con y sin caja, el esperado del arqueo, anulación con la sesión cerrada y el PDF; baja
administrativa con y sin política; anulación del origen con y sin uso (`CREDIT_NOTE_CREDIT_USED`,
`PAYMENT_BATCH_CREDIT_USED`) e `INVOICE_HAS_CLIENT_CREDIT`; lote con remanente y entero como saldo; factura de anticipo
(alta, emisión, cobro y exclusión de `WORK_ORDER_ALREADY_INVOICED`), factura final con las líneas de descuento por tasa,
`ADVANCE_EXCEEDS_INVOICE`, `ADVANCE_INVOICE_DRAFT`, `ADVANCE_ALREADY_DEDUCTED`, siniestro con anticipo del dueño;
concurrencia en MySQL (escenario `saldo`: aplicaciones y devoluciones simultáneas del mismo saldo, y nota de crédito
contra cobro); migraciones en MySQL (subida, `down` y subida); auditoría; permisos por rol.

**Frontend:** Vitest de la lista y el detalle de saldos a favor, de los formularios de aplicar y devolver, del aviso en la
nota de crédito y de la factura de anticipo; ESLint y build. Revisión en el navegador con administrador, cajero y
recepcionista (403).

**Documentación:** reglas de negocio (sección nueva 6.53), historial (aprobación e implementación de cada entrega),
matriz de permisos (sin `client-credits.store`), SEG-04 (las dos operaciones disponibles), `DocumentSeries`
(`SAF-`, `APL-`, `DEV-`), reglas 6.50 (el remanente del lote), módulos, plan (sección 7) y roadmap; este diseño pasa a
"APROBADO" y después a "IMPLEMENTADO".
