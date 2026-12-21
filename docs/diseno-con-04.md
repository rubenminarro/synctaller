# Diseño de CON-04: conciliación contra el extracto

Diseño funcional y de datos de CON-04, la cuarta tarea de la Fase 3 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 3: "CON-04: conciliación manual contra el extracto, con
historial"). Permite comparar, cuenta por cuenta y período por período, el dinero que el sistema registra como acreditado
([CON-02](diseno-con-02.md) y [CON-03](diseno-con-03.md)) con el extracto del banco. Deja constancia de qué se encontró,
qué falta y quién lo revisó.

**Estado:** IMPLEMENTADO el 2026-12-21 en una entrega (historial 2.198; reglas 6.51). Propuesto y aprobado por el usuario
el 2026-12-20, con las diez preguntas de la sección 9 respondidas según la propuesta (historial 2.197). Las diferencias
con este diseño están en el historial 2.198.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-20) |
|---|---|
| Cuentas | `bank_accounts` (CON-01, reglas 6.48): nombre, banco, tipo, número, titular, estado. **Sin saldo**: el sistema no registra débitos (pagos a proveedores, gastos, transferencias propias) |
| Entradas de dinero | Hay tres registros con cuenta, fecha (`credited_on`) e importe acreditado (`credited_amount`, lo que muestra el extracto): la **acreditación suelta** de una transferencia o un cheque (`payment_settlements` sin `card_settlement_id` ni `payment_batch_settlement_id`, CON-02a), la **liquidación de tarjeta** (`card_settlements`, CON-02b) y la **acreditación del lote** (`payment_batch_settlements`, CON-03). Las filas de `payment_settlements` de una liquidación o de un lote son su detalle, no movimientos aparte |
| Estados | Acreditación suelta y de lote: `awaiting_approval`, `confirmed`, `rejected`, `cancelled`. Liquidación: `awaiting_approval`, `registered`, `cancelled`. Solo `confirmed` y `registered` significan que el dinero llegó |
| Correcciones | Nada se edita: una acreditación o una liquidación mal cargada se anula (administrador, con motivo, SEG-02 y SEG-03) y se carga de nuevo (C4-D03). Anularla devuelve sus cobros a pendientes |
| Efectivo | Los retiros de caja (`CashMovementType::WITHDRAWAL`) no tienen cuenta de destino: su depósito en el banco quedó fuera de la Fase 3 (CON-02, sección 10) |
| Adjuntos | `SecureFileStorage` (FAC-03), con la tabla de documentos de la liquidación como antecedente (`card_settlement_documents`) |
| Permisos | La [matriz](matriz-permisos.md), "Fase 3", prevé `bank-reconciliations.index` y `.store` (administrador y cajero). Todavía no existen |
| Fuera del plan | Importar extractos y conciliar automáticamente ([plan](plan-facturacion-cobros-siniestros.md), sección 6.5) |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan | Conciliación **manual** contra el extracto, **con historial** | El usuario marca los movimientos que ve en el extracto; cada conciliación queda guardada con quién la hizo y cuándo |
| Plan, 6.5 | Sin importar extractos ni conciliar automáticamente | El extracto se lee a mano; puede adjuntarse como respaldo (P-8) |
| Plan | La conciliación vive en entidades separadas de los pagos originales | Tablas propias; no cambia cobros, acreditaciones ni saldos |
| C3-D04 | Dos fechas: la del pago salda la factura; la de acreditación sirve a la conciliación | La conciliación usa `credited_on`, nunca `payment_date` |
| C4-D01, C4-D02 | Los gastos bancarios son gasto; lo que la aseguradora no pagó queda pendiente en la factura | La conciliación no toca saldos de facturas ni registra gastos |
| C4-D03 | Un registro mal cargado se anula con motivo y se carga de nuevo | Un movimiento del sistema que no está en el extracto no se corrige desde la conciliación: queda sin conciliar hasta que se anule su acreditación |
| C4-D05 | Dinero que no se sabe cómo imputar queda pendiente de imputación | Fase 2B. CON-04 solo lo deja anotado como partida del extracto sin registro (P-3) |

## 3. Reglas propuestas

### Qué se concilia

1. Una **conciliación** es la revisión de **una cuenta** del taller contra **un extracto**: cuenta, período (desde y
   hasta, las fechas del extracto), referencia del extracto (número u hoja, opcional) y notas.
2. Los **movimientos del sistema** de una cuenta son sus entradas de dinero vigentes: acreditaciones sueltas
   `confirmed`, liquidaciones de tarjeta `registered` y acreditaciones de lote `confirmed`, cada una por su
   `credited_amount` y su `credited_on`. Las que están en aprobación, rechazadas o anuladas no cuentan: el dinero no
   llegó o todavía no está aceptado.
3. **Sin saldos** (P-2): el sistema no conoce los débitos de la cuenta, así que no se carga saldo inicial ni final ni se
   comparan saldos. La conciliación compara entradas.

### Punteo

4. Una conciliación se crea **abierta**. Mientras está abierta, el usuario **marca** los movimientos del sistema que
   encuentra en el extracto y los **desmarca** si se equivocó. Puede marcar movimientos con `credited_on` dentro del
   período y también los **anteriores sin conciliar** (arrastre, P-5); nunca uno posterior al fin del período
   (`422 MOVEMENT_NOT_RECONCILABLE`), de otra cuenta o que no esté vigente según la regla 2 (mismo código).
5. Un movimiento está en **una sola conciliación vigente** (abierta o cerrada) (`409 MOVEMENT_ALREADY_RECONCILED`).
6. Si la fecha del extracto difiere de `credited_on`, se anota en el punteo (**fecha en el extracto**, informativa, P-9)
   sin cambiar la acreditación. El importe no admite diferencia: si el extracto muestra otro importe, la acreditación
   está mal cargada, no se marca y se corrige anulándola (C4-D03).
7. **Partidas del extracto sin registro** (P-3): créditos que el extracto muestra y el sistema no tiene (una
   transferencia sin identificar, un depósito de efectivo, un interés). Se anotan con fecha, importe y descripción. Son
   informativas: no crean cobros ni saldos a favor, y CON-05 y la Fase 2B las podrán usar.
8. El backend calcula los **totales** (el cliente no repite la cuenta): conciliado (suma de lo marcado), sin conciliar
   (movimientos del sistema del período y anteriores no marcados en ninguna conciliación vigente), partidas sin registro
   y **total de créditos según la conciliación** (conciliado + partidas sin registro), para compararlo a ojo con el
   extracto.

### Cierre y período

9. **Cerrar** fija la conciliación: guarda los totales de la regla 8, quién y cuándo, y no admite más cambios. Se puede
   cerrar con movimientos sin conciliar: quedan pendientes y aparecen en la siguiente conciliación de la cuenta (regla 4).
10. Por cuenta, **una sola conciliación abierta** a la vez (`409 BANK_RECONCILIATION_OPEN_EXISTS`), y los períodos de
    las conciliaciones vigentes **no se superponen** (`409 BANK_RECONCILIATION_PERIOD_OVERLAP`). Puede haber huecos
    entre períodos (un mes sin conciliar).
11. Se puede crear y cerrar una conciliación sobre una cuenta **inactiva** (para revisar su pasado). Una cuenta con una
    conciliación, incluso anulada, no se elimina (`409 BANK_ACCOUNT_IN_USE`, que ya existe).

### Anulación y efecto sobre las acreditaciones

12. **Anular** una conciliación, abierta o cerrada, libera todos sus movimientos. Solo el administrador
    (`bank-reconciliations.cancel`), con motivo y tipo de motivo (SEG-03), sin política de aprobación (P-7): no mueve
    dinero ni saldos. Nada se reabre: se anula y se hace de nuevo.
13. Una acreditación suelta, una liquidación de tarjeta o una acreditación de lote **marcada** en una conciliación
    vigente **no se anula** (`409 SETTLEMENT_RECONCILED`, P-6): primero se desmarca (si la conciliación está abierta) o
    se anula la conciliación (si está cerrada). Así una conciliación cerrada nunca queda con un movimiento que ya no
    existe.

### Auditoría

14. Todo queda en la auditoría: alta, cambios de datos, marcas y desmarcas, partidas sin registro, adjunto, cierre y
    anulación.

**Ejemplo:** cuenta "Itaú cuenta corriente", extracto de noviembre (del 01 al 30). En el sistema la cuenta tiene, con
`credited_on` en noviembre, una transferencia de 1.200.000 (día 5), una liquidación de tarjeta de 1.570.500 (día 12) y un
lote de 4.295.000 (día 20), y un cheque de 800.000 acreditado el 28 de octubre que no se concilió en octubre. El extracto
muestra los cuatro, el cheque con fecha 2 de noviembre, más un crédito de 350.000 del día 25 sin identificar. Se marcan
los cuatro (el cheque con su fecha en el extracto) y se anota la partida de 350.000. Totales: conciliado 7.865.500, sin
conciliar 0, partidas sin registro 350.000, total de créditos 8.215.500, que coincide con los créditos del extracto. Si
la transferencia del día 5 no estuviera en el extracto, se cierra igual: queda sin conciliar y el cajero revisa si hay
que rechazarla.

## 4. Datos

Migraciones de taller desde `000112` (tablas) y una de permisos, como `000111`.

### `bank_reconciliations`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `bank_account_id` | FK `bank_accounts` | Restrict |
| `period_start`, `period_end` | date | `period_end` ≥ `period_start` |
| `statement_reference` | string(100), null | Número u hoja del extracto |
| `status` | string | `open`, `closed` o `cancelled` (enum `BankReconciliationStatus`) |
| `open_bank_account_id` | bigint, null, único | La cuenta mientras está abierta, o null: una abierta por cuenta también sin bloqueo (como `open_payment_id`) |
| `reconciled_amount`, `unreconciled_amount`, `unregistered_amount` | decimal(14,2), null | Totales de la regla 8, guardados al cerrar |
| `reconciled_count`, `unreconciled_count` | integer, null | Ídem |
| `notes` | text, null | |
| `closed_at`, `closed_by` | | Al cerrar |
| `created_by` y columnas de anulación (SEG-03) | | Se agrega a `CancellationTraceTest` |
| `timestamps` | | |

Índice `(bank_account_id, status, period_start)`. La superposición de períodos se controla en el servicio con la cuenta
bloqueada.

**Orden de bloqueo:** cuenta → conciliación → movimiento (acreditación, liquidación o acreditación de lote). Anular un
movimiento bloquea el movimiento y consulta sus marcas sin bloquear la conciliación, así que los dos caminos no se
cruzan; la unicidad de `open_movement_key` cubre la carrera entre dos conciliaciones.

### `bank_reconciliation_items`

Un movimiento marcado. Tiene exactamente una de las tres FK.

| Columna | Tipo | Notas |
|---|---|---|
| `id`, `bank_reconciliation_id` | | |
| `payment_settlement_id` | FK, null | Acreditación suelta |
| `card_settlement_id` | FK, null | Liquidación de tarjeta |
| `payment_batch_settlement_id` | FK, null | Acreditación de lote |
| `open_movement_key` | string(40), null, único | `payment_settlement:12`, etc., mientras la conciliación está vigente: regla 5 también sin bloqueo; se vacía al anular |
| `amount`, `credited_on` | | Copia del movimiento al marcarlo |
| `statement_date` | date, null | Fecha en el extracto si difiere (regla 6) |
| `created_by`, `timestamps` | | |

Desmarcar borra la fila (la auditoría la registra).

### `bank_reconciliation_unregistered_lines`

`id`, `bank_reconciliation_id`, `statement_date`, `amount` (decimal 14,2, mayor que 0), `description` (string 255),
`created_by`, `timestamps`. Se borran mientras la conciliación está abierta.

### Adjunto

`bank_reconciliation_documents`, igual que `card_settlement_documents`, sobre `SecureFileStorage` (PDF o imagen hasta
10 MB).

## 5. API

| Método y ruta | Permiso | Qué hace |
|---|---|---|
| `GET bank-reconciliations` | `bank-reconciliations.index` | Conciliaciones, paginadas; filtros por cuenta, estado y fechas (el historial) |
| `GET bank-reconciliations/{id}` | `bank-reconciliations.index` | La conciliación, con sus marcas, partidas, adjuntos y totales (regla 8; calculados si está abierta, guardados si está cerrada) |
| `GET bank-reconciliations/{id}/movements` | `bank-reconciliations.index` | Movimientos del sistema candidatos (regla 4): los marcados aquí y los sin conciliar hasta `period_end`, paginados, con tipo, referencia, pagador, fecha e importe |
| `POST bank-reconciliations` | `bank-reconciliations.store` | Abrir (reglas 1 y 10) |
| `PATCH bank-reconciliations/{id}` | `bank-reconciliations.store` | Cambiar período, referencia y notas mientras está abierta (el período no puede dejar afuera un movimiento ya marcado) |
| `POST bank-reconciliations/{id}/items` | `bank-reconciliations.store` | Marcar uno o varios movimientos (`type` e `id`, con `statement_date` opcional). Devuelve los totales |
| `DELETE bank-reconciliations/{id}/items/{item}` | `bank-reconciliations.store` | Desmarcar. Devuelve los totales |
| `POST`, `DELETE bank-reconciliations/{id}/unregistered-lines[/{line}]` | `bank-reconciliations.store` | Partidas sin registro (regla 7) |
| `POST bank-reconciliations/{id}/documents` | `bank-reconciliations.store` | Adjuntar el extracto (multipart) |
| `GET bank-reconciliations/{id}/documents/{document}` | `bank-reconciliations.index` | Descargarlo |
| `POST bank-reconciliations/{id}/close` | `bank-reconciliations.store` | Cerrar (regla 9) |
| `POST bank-reconciliations/{id}/cancel` | `bank-reconciliations.cancel` | Anular (regla 12) |

`PaymentSettlementResource`, `CardSettlementResource` y `PaymentBatchSettlementResource` suman `reconciliation`
(`id`, `status`, período y cuenta, o `null`). Los campos nuevos no cambian los existentes.

`error_code` nuevos: `BANK_RECONCILIATION_OPEN_EXISTS` (409), `BANK_RECONCILIATION_PERIOD_OVERLAP` (409),
`BANK_RECONCILIATION_NOT_OPEN` (409, cambios sobre una cerrada o anulada), `BANK_RECONCILIATION_NOT_CANCELLABLE` (409,
ya anulada), `MOVEMENT_NOT_RECONCILABLE` (422), `MOVEMENT_ALREADY_RECONCILED` (409) y `SETTLEMENT_RECONCILED` (409).
Reutiliza `BANK_ACCOUNT_IN_USE` (409).

**Cambio en endpoints existentes:** `POST payment-settlements/{id}/cancel`, `POST card-settlements/{id}/cancel` y
`POST payment-batch-settlements/{id}/cancel` responden `409 SETTLEMENT_RECONCILED` cuando el movimiento está marcado
en una conciliación vigente (regla 13), y `DELETE bank-accounts/{id}` responde `BANK_ACCOUNT_IN_USE` también por una
conciliación. Los demás contratos no cambian.

## 6. Permisos y aprobaciones

| Permiso | Adm | Caj | Origen |
|---|---|---|---|
| `bank-reconciliations.index` | ✓ | ✓ | Matriz, Fase 3. Incluye ver el detalle (la matriz no prevé `.show`) |
| `bank-reconciliations.store` | ✓ | ✓ | Matriz, Fase 3: abrir, puntear, adjuntar y cerrar |
| `bank-reconciliations.cancel` | ✓ | | Nuevo, como las demás anulaciones (SEG-02) |

Sin operación sensible nueva en SEG-04 (P-7). El resto de los roles no cambia.

## 7. Interfaz

* **Conciliaciones** (`/bank-reconciliations`, grupo Caja del menú, `features/reconciliation/` según el plan): lista con
  cuenta, período, referencia, estado, conciliado, sin conciliar y quién la cerró; filtro por cuenta. Es el historial.
  "Nueva conciliación" abre un modal con cuenta, período, referencia y notas.
* **Detalle** (página propia): cabecera con los datos y los totales de la API; tabla de **movimientos del sistema** con
  una casilla por fila (marcar o desmarcar), tipo (transferencia, cheque, liquidación, lote), referencia o código,
  pagador o procesadora, fecha, importe y, si se marcó, la fecha en el extracto; las filas anteriores al período se
  rotulan "De un período anterior". Debajo, **partidas del extracto sin registro** con su alta y baja, y el adjunto.
  Botones "Cerrar conciliación" y, para el administrador, "Anular". Cerrada, la página es de solo lectura.
* **Acreditaciones** (CON-02): cada acreditación, liquidación y lote muestra "Conciliado (período)" con un enlace; el
  botón "Anular" se oculta mientras esté conciliado (el backend lo valida igual).

## 8. Entregas

Propuesta: **una entrega**. Abrir, puntear, cerrar y anular forman un solo flujo; el bloqueo de la regla 13 tiene que
llegar con la primera conciliación cerrada.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Qué es una conciliación? | Un documento por cuenta y período de extracto, con su punteo, que se cierra (reglas 1, 4 y 9) | Una marca "conciliado" en cada movimiento, sin documento ni período |
| P-2 | ¿Se cargan los saldos del extracto? | No: el sistema no registra los débitos de la cuenta, así que un saldo no se puede comparar (regla 3) | Saldo inicial y final informativos, sin comparación |
| P-3 | ¿Se anotan los créditos del extracto que el sistema no tiene? | Sí, como partidas informativas con fecha, importe y descripción (regla 7), sin crear cobros | No se anotan: la conciliación solo mira los movimientos del sistema |
| P-4 | ¿Borrador y cierre? | Sí: abierta mientras se puntea, cerrada al terminar; una abierta por cuenta (reglas 4, 9 y 10) | Se registra de una vez, ya cerrada |
| P-5 | ¿Se pueden conciliar movimientos de fechas anteriores al período? | Sí, los que quedaron sin conciliar (arrastre, regla 4) | Solo los del período: los anteriores necesitan su propia conciliación |
| P-6 | ¿Una acreditación conciliada se puede anular? | No, hasta desmarcarla o anular la conciliación (`SETTLEMENT_RECONCILED`, regla 13) | Sí, y la conciliación cerrada queda marcada "con movimientos anulados" |
| P-7 | ¿Quién anula una conciliación y con qué control? | Solo el administrador, con motivo, sin política de aprobación (regla 12) | También el cajero que la abrió, si sigue abierta; o con política SEG-04 |
| P-8 | ¿Se adjunta el extracto? | Opcional, uno o varios archivos (PDF o imagen) | Obligatorio para cerrar; o sin adjuntos |
| P-9 | ¿Qué pasa si la fecha del extracto difiere de la acreditación? | Se marca igual y se anota la fecha del extracto (regla 6) | No se marca: se anula la acreditación y se carga con la fecha correcta |
| P-10 | ¿Qué movimientos anteriores a CON-04 entran? | Todos los acreditados desde CON-02a (2026-12-18), como pendientes de conciliar | Solo los acreditados desde que CON-04 llegue al servidor |

## 10. Fuera de alcance

* Importar extractos (CSV, OFX, PDF) y conciliar automáticamente (plan, 6.5).
* Saldos y débitos de las cuentas: pagos a proveedores, gastos, transferencias entre cuentas propias (contabilidad
  general, plan 6.5).
* Depósitos del efectivo de la caja en el banco: un retiro de caja no tiene cuenta de destino.
* Imputar una partida sin registro a facturas o a un saldo a favor (C4-D05): Fase 2B.
* Reportes de pendientes, comisiones y diferencias (CON-05), que usará los datos de esta conciliación.
* Cuentas en moneda extranjera.

## 11. Pruebas y documentación

**Backend:** abrir, editar, cerrar y anular; una abierta por cuenta y períodos superpuestos (también con una anulada,
que no cuenta); marcar los tres tipos de movimiento; rechazar en aprobación, rechazados, anulados, de otra cuenta y
posteriores al período; arrastre de un período anterior; un movimiento en dos conciliaciones (también concurrente en
MySQL, escenario nuevo `conciliacion` de `billing_concurrency.php`: dos conciliaciones marcando lo mismo, y marcar
mientras se anula la acreditación); totales abiertos y guardados al cerrar; cambios sobre una cerrada
(`BANK_RECONCILIATION_NOT_OPEN`); `SETTLEMENT_RECONCILED` en las tres anulaciones existentes y anulación permitida
después de desmarcar o de anular la conciliación; `BANK_ACCOUNT_IN_USE`; partidas sin registro; adjunto; los saldos de
las facturas y las acreditaciones idénticos antes y después; auditoría; permisos por rol.

**Frontend:** Vitest del detalle (marcar, desmarcar y totales devueltos por la API, partidas, cierre y errores `409`)
y de la lista, ESLint y build. Revisión en el navegador con administrador (todo, incluida la anulación y el bloqueo de
anular una acreditación conciliada), cajero (abrir, puntear y cerrar, sin anular) y recepcionista (403).

**Documentación:** reglas de negocio (sección nueva 6.51), historial (aprobación e implementación), matriz de permisos
("existen desde CON-04" y `.cancel`), módulos, plan (sección 7) y roadmap; este diseño pasa a "APROBADO" y después a
"IMPLEMENTADO".
