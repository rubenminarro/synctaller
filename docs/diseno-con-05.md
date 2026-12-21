# Diseño de CON-05: reportes de pendientes, comisiones y diferencias

Diseño funcional y de datos de CON-05, la quinta y última tarea de la Fase 3 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 3: "CON-05: reportes de pendientes, comisiones y
diferencias"). Reúne en tres reportes de solo lectura lo que registraron [CON-02](diseno-con-02.md),
[CON-03](diseno-con-03.md) y [CON-04](diseno-con-04.md): qué dinero falta acreditar o conciliar, cuánto se llevaron la
procesadora y el banco, y dónde lo acreditado no coincidió con lo cobrado.

**Estado:** IMPLEMENTADO el 2026-12-21 en una entrega (historial 2.200; reglas 6.52). Aprobado por el usuario el
2026-12-21, con las ocho preguntas de la sección 9 respondidas según la propuesta (historial 2.199). Las diferencias
con este diseño están en el historial 2.200.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-21) |
|---|---|
| Pendientes de acreditar | Derivados, sin fila (reglas 6.49): un cobro `registered` por transferencia, cheque o tarjeta sin acreditación vigente. `GET payment-settlements/pending` los lista de a uno, sin los cobros de un lote; el lote pendiente sale en `GET payment-batches?settlement_status=pending`. Son dos bandejas de trabajo, paginadas, sin totales ni antigüedad agrupada |
| En aprobación | Acreditaciones sueltas, liquidaciones de tarjeta y acreditaciones de lote `awaiting_approval` (política `settlement_difference`, SEG-04). Se ven en cada bandeja y en `operation-approvals` |
| Rechazadas sin resolver | Una acreditación `rejected` deja el cobro registrado hasta que el administrador lo anula ("Cobro a anular"); un lote rechazado, ídem (`batch_needs_cancel`). No hay una lista que las junte |
| Sin conciliar | `GET bank-reconciliations/{id}/movements` muestra lo sin conciliar de **una** conciliación abierta. Fuera de una conciliación no hay vista por cuenta |
| Partidas del extracto sin registro | `bank_reconciliation_unregistered_lines` (CON-04): dinero que llegó y el sistema no tiene. Solo se ven dentro de cada conciliación |
| Comisiones y retenciones de tarjeta | `card_settlements`: bruto, comisión, IVA de la comisión, retención de IVA, retención de IRE, neto esperado, acreditado y diferencia, por liquidación; por cobro, en `payment_settlements` (comisión y retenciones, sin el IVA de la comisión, que solo está en la cabecera) |
| Gastos bancarios | `bank_charges` en `payment_settlements` (acreditación suelta) y en `payment_batch_settlements` (lote). Son gasto del taller (C4-D01) y no tocan saldos |
| Diferencias | `difference_amount` y `difference_reason` en las tres entradas. Sueltas y lotes: acreditado + gastos − cobrado; liquidación: acreditado − neto esperado. Si pasaron por SEG-04, la aprobación (`operation_approvals`, relación polimórfica, con `decided_by`) dice quién la aprobó |
| Reportes | `ReportController` y `ReportService`: un permiso por reporte, sin paginar, período `date_from`/`date_to` (`ReportRequest`, por defecto el mes en curso) y descarga con `?format=csv|pdf` (`ReportExportService`, que traduce las claves con `LABELS`). En el frontend, una pestaña por reporte en `features/reports/ReportsPage.tsx`, según el permiso |
| Permisos | La [matriz](matriz-permisos.md), "Fase 3", prevé `reports.settlements` (administrador y cajero). Todavía no existe |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan | CON-05: reportes de pendientes, comisiones y diferencias; API `reports/settlements` | Tres reportes bajo `reports/settlements/…`, con un solo permiso (P-1) |
| Plan, aceptación | "Todo pago sin acreditar figura pendiente" | El reporte de pendientes lista todos, sin fecha de corte, con su antigüedad |
| C3-D01, C4-D01 | La comisión de la procesadora y los gastos bancarios son gasto del taller, sin tocar la factura | El reporte los **informa** para la contadora; no registra compras ni gastos (CON-02, sección 10) |
| C3-D02 | Las retenciones de la procesadora son créditos o anticipos tributarios, con su comprobante (la factura-liquidación) | Se informan aparte de la comisión, por liquidación, con número y timbrado |
| C3-D04 | Dos fechas: la del cobro salda la factura; la de acreditación sirve a la conciliación | Pendientes por fecha del cobro; gastos y diferencias por fecha de acreditación; comisiones según P-4 |
| C4-D02 | Lo que la aseguradora no pagó queda pendiente en la factura hasta una resolución documentada | El reporte de diferencias muestra la diferencia; no la imputa ni la da por perdida |
| C4-D05 | El dinero sin identificar queda pendiente de imputación (Fase 2B) | Las partidas sin registro de CON-04 aparecen entre los pendientes, informativas |
| Patrón de reportes | Solo lectura, sin paginar, CSV y PDF con el mismo permiso | Igual que `reports.receivables` y `reports.claims` |

## 3. Reglas propuestas

### Común a los tres

1. Son **de solo lectura**: no crean, cambian ni anulan nada, y no tienen `error_code` propios (filtros inválidos →
   `422 VALIDATION_ERROR`).
2. Los calcula el **backend** con BCMath (el cliente no suma). Montos en guaraníes enteros, como el resto de la Fase 3.
3. Lo anulado **no cuenta**: cobros, lotes, acreditaciones, liquidaciones y conciliaciones anuladas quedan afuera. Lo que
   está en aprobación cuenta solo donde se dice.
4. Filtro común opcional: `bank_account_id` (donde hay cuenta). Descarga con `?format=csv|pdf`.

### Reporte 1: pendientes (foto al día de hoy)

5. Muestra el estado **actual** (`as_of` = hoy), sin período: lo pendiente es lo que hoy no está resuelto (P-2). Cinco
   bloques, cada uno con cantidad e importe, y el detalle:
   * **Sin acreditar:** cobros `registered` por transferencia, cheque o tarjeta sin acreditación vigente, fuera de lote
     (como `GET payment-settlements/pending`), y lotes `registered` sin acreditación vigente (una fila por lote, por el
     importe de la transferencia). Por fila: tipo (cobro o lote), medio, código o número, pagador, factura o
     cantidad de facturas, fecha del cobro, importe y **días pendiente** (desde la fecha del cobro o del lote).
     **Antigüedad** en tramos (P-3): hasta 7 días, de 8 a 15, de 16 a 30 y más de 30. Por medio, subtotales.
   * **En aprobación:** acreditaciones sueltas, liquidaciones y acreditaciones de lote `awaiting_approval`, con la
     diferencia que espera aprobación y desde cuándo.
   * **Rechazadas sin resolver:** acreditaciones `rejected` cuyo cobro sigue `registered` y acreditaciones de lote
     `rejected` cuyo lote sigue `registered` ("a anular", reglas 6.49 y 6.50), con el motivo del rechazo y quién
     rechazó.
   * **Acreditado sin conciliar:** movimientos del sistema de CON-04 (suelta `confirmed`, liquidación `registered`,
     lote `confirmed`) sin marca en una conciliación vigente, **por cuenta**, con la fecha de acreditación, los días
     desde entonces y la fecha de la última conciliación cerrada de la cuenta. Es la misma regla de "sin conciliar" de
     6.51, sin el límite de un período.
   * **Partidas del extracto sin registro:** las de conciliaciones vigentes (P-5), por cuenta, con fecha, importe,
     descripción y la conciliación (período y estado). Es el dinero que llegó y nadie identificó (C4-D05).
6. Filtros: `bank_account_id` (para los dos últimos bloques y para lo ya acreditado), `method`. El efectivo nunca
   aparece (no se acredita).

### Reporte 2: comisiones, retenciones y gastos (por período)

7. **Liquidaciones de tarjeta** `registered` con fecha en el período (P-4: fecha del documento, la de la
   factura-liquidación), una fila por liquidación: procesadora, número, timbrado, fecha del documento, fecha de
   acreditación, cuenta, cantidad de cobros, bruto, comisión (IVA incluido), IVA de la comisión, retención de IVA,
   retención de IRE, neto esperado, acreditado y diferencia.
8. **Por procesadora**, subtotales de las mismas columnas. Las retenciones van separadas de la comisión (C3-D02): son un
   crédito tributario, no un gasto.
9. **Gastos bancarios:** acreditaciones sueltas y de lote `confirmed` con `bank_charges` mayor que 0 y fecha de
   acreditación en el período: fecha, cuenta, tipo, cobro o lote, pagador y gasto. Subtotal por cuenta.
10. **Totales del período:** comisiones, IVA de las comisiones, retenciones de IVA, retenciones de IRE y gastos
    bancarios. Filtros: `card_processor_id` y `bank_account_id`.

### Reporte 3: diferencias (por período)

11. Toda entrada con `difference_amount` distinto de 0 y fecha de acreditación en el período: acreditación suelta
    (`confirmed` o `awaiting_approval`), liquidación (`registered` o `awaiting_approval`) y acreditación de lote
    (`confirmed` o `awaiting_approval`). Las filas de detalle de una liquidación o un lote no se repiten.
12. Por fila: fecha de acreditación, tipo, referencia (cobro, número de liquidación o lote), pagador o procesadora,
    cuenta, lo esperado (cobro, neto esperado o transferencia), lo acreditado, los gastos, la **diferencia con signo**
    (positiva: llegó de más; negativa: llegó de menos), el motivo, el estado y, si pasó por SEG-04, quién la pidió y
    quién la aprobó.
13. **Totales:** de más, de menos y neto, con la cantidad de cada uno, y por tipo. Una diferencia en contra no se imputa
    a nada (C4-D02): queda pendiente en la factura y el reporte solo la muestra. Filtros: `bank_account_id` y `sign`
    (`positive`, `negative`).

**Ejemplo:** en noviembre, el reporte 2 muestra dos liquidaciones de Bancard por 3.200.000 de bruto, 160.000 de
comisión (14.545 de IVA), 29.091 de retención de IVA y 29.091 de IRE, y 25.000 de gastos bancarios en una transferencia
de Itaú. El reporte 3 muestra esa transferencia: cobro 1.200.000, acreditado 1.170.000, gastos 25.000, diferencia
−5.000, motivo "la aseguradora descontó una tasa", aprobada por el administrador. El reporte 1, hoy, muestra tres
cheques sin acreditar (uno de 34 días), una liquidación esperando aprobación, 1.570.500 acreditados en Itaú sin
conciliar desde el 12 de noviembre y la partida de 350.000 sin identificar de la conciliación de noviembre.

## 4. Datos

**Sin tablas ni columnas nuevas.** Los tres reportes leen lo que ya existe. Una migración de permisos, como `000113`
(`000114_add_settlement_report_permission`), crea `reports.settlements` y se lo da al cajero en los talleres existentes.

Consultas sobre los índices actuales: `payment_settlements (status, credited_on)`, `card_settlements (status,
credited_on)`, `payment_batches (status, batch_date)` y `open_movement_key` (único). Si P-4 elige la fecha del documento,
la consulta por `card_settlements.document_date` recorre las liquidaciones registradas, pocas por mes; no hace falta un
índice nuevo.

## 5. API

| Método y ruta | Permiso | Qué hace |
|---|---|---|
| `GET reports/settlements/pending` | `reports.settlements` | Reporte 1 (reglas 5 y 6). Filtros `bank_account_id` y `method`; sin período |
| `GET reports/settlements/fees` | `reports.settlements` | Reporte 2 (reglas 7 a 10). `date_from`, `date_to` (por defecto el mes en curso), `card_processor_id`, `bank_account_id` |
| `GET reports/settlements/differences` | `reports.settlements` | Reporte 3 (reglas 11 a 13). `date_from`, `date_to`, `bank_account_id`, `sign` |

Los tres aceptan `format=json|csv|pdf`, como los demás reportes, y devuelven `period` (o `as_of`), los totales y las
listas de filas, con las claves nuevas en `ReportExportService::LABELS`. Sin `error_code` nuevos ni cambios en los
endpoints existentes.

## 6. Permisos

| Permiso | Adm | Caj | Origen |
|---|---|---|---|
| `reports.settlements` | ✓ | ✓ | Matriz, Fase 3: los tres reportes y sus descargas |

El resto de los roles no cambia: los reportes muestran importes de cobros y cuentas del taller, como las bandejas de
acreditación, que tampoco ven.

## 7. Interfaz

* **Reportes** (`/reports`): una pestaña nueva **"Acreditaciones"**, visible con `reports.settlements`, con tres vistas
  (selector arriba, como el filtro de destinatario de Cuentas por cobrar): **Pendientes**, **Comisiones y gastos** y
  **Diferencias**. Cada una usa los componentes de `ReportParts.tsx` (tarjetas de totales, tablas y botones CSV y PDF)
  y sus filtros (cuenta, procesadora, medio, signo; período donde corresponde).
* **Pendientes:** tarjetas por bloque (cantidad e importe), la antigüedad en tramos y una tabla por bloque. Cada fila
  enlaza a lo que hay que hacer: el cobro o el lote en la bandeja de acreditaciones, la aprobación en
  `operation-approvals`, la conciliación abierta de la cuenta.
* **Acreditaciones** (CON-02) y **Conciliaciones** (CON-04): un enlace "Ver reporte" a la vista que corresponde, para
  quien tenga el permiso.

## 8. Entregas

Propuesta: **una entrega**. Los tres reportes comparten permiso, pestaña y forma; no hay datos nuevos ni bloqueos. Con
CON-05 la Fase 3 queda completa (sin el excedente de CON-03, que llega con la Fase 2B).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Uno o tres reportes? | Tres (pendientes, comisiones y gastos, diferencias) en una pestaña, con un solo permiso (`reports.settlements`) | Un solo reporte con las tres secciones; o tres permisos |
| P-2 | ¿Los pendientes son una foto de hoy o se pueden ver a una fecha pasada? | Foto de hoy (regla 5): rehacer el estado a una fecha pasada exige leer la auditoría y no hace falta para trabajar | "Pendientes al" una fecha, reconstruidos con las fechas de alta y anulación |
| P-3 | ¿Qué tramos de antigüedad para lo sin acreditar? | Hasta 7 días, 8 a 15, 16 a 30 y más de 30: una transferencia o un cheque se acreditan en días, no en meses | Los de cuentas por cobrar (1 a 30, 31 a 60, 61 a 90, más de 90) |
| P-4 | ¿Por qué fecha se filtran las comisiones y retenciones de tarjeta? | Por la **fecha del documento** (la factura-liquidación): es la que la contadora usa para el IVA y las retenciones | Por la fecha de acreditación, como los gastos bancarios y las diferencias |
| P-5 | ¿Qué partidas del extracto sin registro se listan? | Las de conciliaciones vigentes, abiertas y cerradas, con el estado a la vista | Solo las de conciliaciones cerradas |
| P-6 | ¿Las diferencias en aprobación entran en el reporte de diferencias? | Sí, con su estado: son diferencias que alguien ya cargó y espera aprobar | Solo las aprobadas o confirmadas |
| P-7 | ¿Quién ve los reportes? | Administrador y cajero, como prevé la matriz | Solo el administrador |
| P-8 | ¿Un bloque en el dashboard (pendientes de acreditar y sin conciliar)? | No en esta entrega: el reporte de pendientes ya lo resume | Sí, un bloque con `reports.settlements` |

## 10. Fuera de alcance

* Registrar la comisión, el IVA de la comisión, las retenciones o los gastos bancarios como compra, gasto o crédito
  fiscal (contabilidad general, plan 6.5): el reporte los informa.
* Imputar una diferencia o una partida sin registro a una factura o a un saldo a favor (C4-D02, C4-D05): Fase 2B.
* Saldos de las cuentas bancarias y débitos (CON-04, regla 3).
* Pendientes a una fecha pasada (P-2) y bloque del dashboard (P-8), si se eligen las propuestas.
* Exportar en el formato de un sistema contable o del Marangatu.

## 11. Pruebas y documentación

**Backend:** cada bloque del reporte de pendientes (cobro suelto, lote, en aprobación, rechazada a anular, acreditado
sin conciliar, partida sin registro), con lo anulado afuera y lo resuelto que deja de aparecer (acreditar, anular el
cobro, conciliar); tramos de antigüedad; un cobro de lote que no se repite como cobro suelto; comisiones y retenciones
por liquidación y por procesadora, con la fecha que elija P-4 y sin las anuladas ni en aprobación; gastos bancarios de
sueltas y lotes; diferencias con signo, sin repetir las filas de detalle de una liquidación o un lote, con quién aprobó;
filtros; CSV y PDF; permisos por rol (administrador, cajero, recepcionista 403); totales idénticos en SQLite y MySQL
(`sum()` normalizado con `Decimal::of`).

**Frontend:** Vitest de las tres vistas (totales y filas que devuelve la API, filtros en el request, enlaces) y de la
pestaña según el permiso; ESLint y build. Revisión en el navegador con administrador y cajero (las tres vistas y las
descargas) y recepcionista (sin la pestaña; 403 en la API).

**Documentación:** reglas de negocio (sección nueva 6.52), historial (aprobación e implementación), matriz de permisos
("existe desde CON-05"), módulos (Fase 3 completa), plan (sección 7) y roadmap; este diseño pasa a "APROBADO" y después
a "IMPLEMENTADO".
