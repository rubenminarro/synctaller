# Diseño de la Fase 5: gestión financiera de aseguradoras (ASE-01 a ASE-03)

Diseño funcional y de datos de la Fase 5 de la línea FCS ([plan](plan-facturacion-cobros-siniestros.md), sección 4,
Fase 5): el estado de cuenta por aseguradora (ASE-01), su cobranza (ASE-02) y el reporte de aseguradoras (ASE-03). No
crea saldos ni documentos: reúne con el contexto del siniestro lo que ya calculan el estado de cuenta del cliente
([COB-05](diseno-cob-cobranza.md)), las gestiones de cobranza (COB-06), los lotes de pago ([CON-03](diseno-con-03.md)) y
el resumen del siniestro (M11, SIN-01 y SIN-03).

**Estado:** APROBADO por el usuario el 2026-12-22, con las nueve preguntas de la sección 9 respondidas según la propuesta
(historial 2.205). Entrega 1 (ASE-01 y ASE-02) implementada el 2026-12-22 (historial 2.206; reglas 6.55), con
`claim_number` en las facturas pendientes de cuentas por cobrar para el formulario del lote. Entrega 2 (ASE-03) implementada
el 2026-12-23 (historial 2.207; reglas 6.56): la Fase 5 está completa.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-22) |
|---|---|
| Aseguradora | `Insurer` está vinculada 1:1 a un cliente empresa (`client_id`), que es el destinatario de sus facturas. La ficha (`/insurers/:id`, `InsurerDetailPage`) muestra los datos, los avisos de cobro, los contactos y los requisitos, en tarjetas y sin pestañas |
| Estado de cuenta | `GET clients/{client}/statement` (`clients.statement`, 6.42) ya funciona con el cliente de una aseguradora: los movimientos de `FinancialLedgerQuery` y, a hoy, el resumen y las facturas pendientes de `ReportService::receivables`. Las facturas pendientes traen `claim_code` (`invoice.allocation.claim`), pero los movimientos no traen el siniestro, ni el número que da la aseguradora, ni la póliza ni el vehículo |
| Cobranza | `collection_actions` (6.43) es por `client_id`: las gestiones de una aseguradora ya se registran en la ficha de su cliente. No hay filtro por tipo de destinatario, la gestión no muestra el siniestro de su factura y la ficha de la aseguradora no las muestra |
| Lotes | `payment-batches` (6.50) admite como pagador al cliente de la aseguradora (`client_id`) y se filtra por él. La ficha de la aseguradora no los muestra |
| Avisos de cobro | Por email (6.39), por vencer y vencidas, con los datos del siniestro. Son avisos, no gestiones |
| Cuentas por cobrar | `reports/receivables` separa por tipo de destinatario (`customer`, `insurer`), a hoy, con la antigüedad por tramos |
| Siniestros | `reports/claims` (`ClaimSummaryService::report`): una fila por siniestro con la fecha del siniestro en el período y filtro por aseguradora. Trae lo presupuestado a la aseguradora, lo autorizado, el reparto y, con IVA, lo facturado, cobrado y pendiente por destinatario |
| Autorizaciones | `budgets.insurer_sent_at` (SIN-01; vacía en los presupuestos anteriores: "sin dato"), `insurer_authorizations.decided_at`, `version`, `result` y `authorized_total`, y `insurer_authorization_items.rejection_reason` (SIN-03, ocho motivos) |
| Rentabilidad | `work_order_closings` (cierre económico, sin IVA): venta, costo, margen y `is_cost_complete`. `reports/profitability` y `work-orders.view-economics` son solo del administrador |
| Permisos | La [matriz](matriz-permisos.md), "Fase 5", fija `insurers.statement` y `reports.insurers` (administrador y cajero), y la cobranza con `collection-actions.*` y `payment-batches.*`. Todavía no existen |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan, Fase 5 | `GET insurers/{id}/statement` y `GET reports/insurers` (`?format=csv|pdf`); "base de datos: ninguno" | Sin tablas ni columnas nuevas; solo la migración de permisos |
| Plan, riesgos | Los presupuestos anteriores a SIN-01 no tienen fecha de envío: "sin dato", nunca cero | El tiempo de autorización cuenta solo los presupuestos con fecha y dice cuántos quedaron sin dato |
| Plan, aceptación | Los totales cuadran con `reports/claims` y `reports/receivables` | El reporte reutiliza esos dos cálculos y no tiene uno propio (regla 18) |
| Matriz (D-13) | `insurers.statement` y `reports.insurers` para el administrador y el cajero; rentabilidad solo con `work-orders.view-economics` | Sin cambios a la matriz |
| COB-05 y COB-06 | Ningún saldo nuevo; una gestión es un registro, no un documento | ASE-01 y ASE-02 reutilizan sus servicios |
| C4-D02 | Lo que la aseguradora no pagó queda pendiente en la factura hasta una resolución documentada | El reporte lo muestra como pendiente; no lo da por perdido |

## 3. Reglas propuestas

### Estado de cuenta por aseguradora (ASE-01)

1. **Qué es:** el estado de cuenta del cliente de la aseguradora (6.42), sin saldos propios, con el contexto del
   siniestro. Sale de `ClientStatementService::build` con `insurer.client`, así que el saldo coincide con el estado de
   cuenta del cliente y con `reports/receivables`.
2. **Siniestro por factura:** cada movimiento y cada factura pendiente cuya factura sale del reparto de un siniestro
   (`invoice.allocation.claim`) trae `claim`, con `id`, `code`, el número de siniestro de la aseguradora, la póliza, la
   chapa y el asegurado (el dueño de la recepción). Si la factura no viene de un siniestro, `claim` es `null` ("Sin
   siniestro").
3. **Resumen por siniestro (P-3):** debajo de las facturas pendientes, el saldo a hoy agrupado por siniestro: el
   siniestro, la cantidad de facturas, el saldo, lo vencido y el máximo atraso. Las facturas sin siniestro van en una
   fila aparte.
4. **Antigüedad:** el resumen suma los tramos de `reports/receivables` (al día, de 1 a 30, de 31 a 60, de 61 a 90 y más
   de 90 días) y muestra el plazo de pago de la aseguradora (`payment_term_days`) como referencia.
5. **Período y formatos:** como en 6.42: `date_from` y `date_to` opcionales; JSON, `?format=csv` y `?format=pdf`
   (`estado-de-cuenta-aseguradora-{id}[_{desde}_{hasta}]`). La pantalla propone los últimos 3 meses.
6. **PDF:** los datos del taller, la razón social, el RUC y el código de la aseguradora, el destinatario de facturación
   (`billing_recipient`), el período, el resumen, los movimientos con las columnas del siniestro, las facturas
   pendientes, el resumen por siniestro y la leyenda "Documento informativo, sin valor fiscal". No se envía por email
   desde el sistema (como P-4 de COB-05).
7. **Aseguradora inactiva o eliminada (P-4):** el estado de cuenta funciona con la aseguradora inactiva. Con la
   aseguradora eliminada la ruta responde `404`, como el resto de la ficha; su cliente conserva su estado de cuenta en
   `clients/{id}/statement`.

### Cobranza por aseguradora (ASE-02)

8. **Las gestiones son las de COB-06:** se registran con `client_id` = el cliente de la aseguradora, con las mismas
   reglas (6.43). No hay tabla, campo ni permiso nuevos.
9. **Persona contactada (P-5):** el formulario ofrece los contactos de la aseguradora (`insurers/{id}/contacts`), primero
   los de rol Facturación, para completar "Persona contactada". Se guarda el nombre como texto (`contact_name`), sin
   vínculo con el contacto: si el contacto cambia o se borra, la gestión no cambia.
10. **Siniestro de la gestión:** si la gestión tiene factura, el listado y el detalle muestran el siniestro de esa
    factura (`invoice.claim`, mismo formato que la regla 2). Sin factura, la gestión es por la deuda total de la
    aseguradora.
11. **Filtro por destinatario:** `GET collection-actions` acepta `recipient_type` (`customer` o `insurer`), con el mismo
    criterio que `reports/receivables` (también las aseguradoras eliminadas). La pantalla "Cobranza" suma ese filtro.
12. **Recordatorio:** el aviso `collection_follow_up` de una gestión de una aseguradora vigente enlaza a la ficha de la
    aseguradora en lugar de la del cliente.
13. **Lotes:** la ficha de la aseguradora lista sus lotes (`GET payment-batches?client_id=`) y ofrece "Registrar lote",
    que abre el formulario con el pagador ya elegido. En el formulario del lote, cada factura muestra su siniestro, para
    imputar la transferencia de la aseguradora contra su detalle de pago.
14. **Sin gestiones automáticas:** los avisos de cobro por email (6.39) no se registran como gestiones (fuera de
    alcance, como en COB-06).

### Reporte de aseguradoras (ASE-03)

15. **Endpoint:** `GET reports/insurers`, permiso `reports.insurers`. Período `date_from` y `date_to` (`ReportRequest`,
    por defecto el mes en curso) y filtro `insurer_id` opcional. JSON, `?format=csv` y `?format=pdf`
    (`ReportExportService`, con sus `LABELS`).
16. **Universo (P-6):** los siniestros con la fecha del siniestro en el período, como `reports/claims`. Una fila por
    aseguradora con siniestros en el período, también si está inactiva o eliminada, y la fila de totales.
17. **Volumen:** cantidad de siniestros, abiertos, cerrados y cancelados. Los montos suman todos los siniestros, también
    los cancelados, como `reports/claims` sin filtro de estado.
18. **Montos del período (sin IVA y con IVA, sin mezclarse):** por aseguradora, la suma de las filas de `reports/claims`:
    presupuestado a la aseguradora, autorizado, facturado a la aseguradora (neto de notas de crédito), cobrado y
    pendiente. Además:
    * **porcentaje autorizado** = autorizado ÷ presupuestado a la aseguradora × 100, con 2 decimales; `null` si lo
      presupuestado es cero;
    * **diferencia** = presupuestado a la aseguradora − autorizado.
    Con el mismo período y la misma aseguradora, los totales coinciden con `reports/claims`.
19. **Tiempo de autorización (P-7):** por cada presupuesto de un siniestro del período con fecha de envío
    (`insurer_sent_at`) y con al menos una autorización registrada, los días corridos entre el envío y la decisión de la
    primera autorización (`version` 1, de cualquier resultado). Se informa el promedio (1 decimal), el mínimo, el máximo,
    cuántos presupuestos se midieron y cuántos quedaron **sin dato** (sin fecha de envío o todavía sin respuesta). Sin
    ninguno medido, el promedio es `null` ("sin dato"), nunca cero.
20. **Motivos de rechazo:** sobre las autorizaciones vigentes de los siniestros del período, las líneas rechazadas o
    ajustadas por motivo (`rejection_reason`): cantidad e importe presupuestado de esas líneas, por aseguradora y en
    total.
21. **Días de cobro (P-8):** sobre las facturas emitidas a la aseguradora por los siniestros del período que ya están
    saldadas (saldo cero), los días corridos entre la emisión y el último cobro, retención, nota de crédito o aplicación
    de saldo vigente que la saldó. Se informa el promedio y la cantidad de facturas medidas, junto al plazo de pago de la
    aseguradora. Las facturas con saldo no entran en el promedio: se cuentan aparte, con su atraso máximo.
22. **Cuentas por cobrar a hoy:** un bloque aparte, que no depende del período: el saldo, lo vencido y los tramos de
    antigüedad de cada aseguradora, tomados de `reports/receivables` con `recipient_type=insurer`. Así el pendiente
    total coincide con ese reporte; el pendiente de la regla 18 es solo el de los siniestros del período.
23. **Rentabilidad (P-9), solo con `work-orders.view-economics`:** sobre las OT de los siniestros del período con cierre
    económico: venta, costo, margen bruto y porcentaje de margen (sin IVA), y cuántas OT no tienen cierre o tienen el
    costo incompleto. Es la rentabilidad de la OT entera (también la porción del dueño), no solo de lo que paga la
    aseguradora. Sin el permiso, el bloque no viene en el JSON ni en el CSV ni en el PDF.
24. **Sin datos:** sin siniestros en el período, el reporte responde con los totales en cero, las listas vacías y los
    promedios en `null`.

## 4. Datos

Ninguna tabla ni columna nueva. Una migración de taller (`000118`) crea `insurers.statement` y `reports.insurers` y los
da al cajero (el administrador los tiene todos), como la `000097`.

## 5. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET insurers/{insurer}/statement` | `insurers.statement` | Estado de cuenta (reglas 1 a 7). `date_from`, `date_to`; `?format=csv` y `?format=pdf` |
| `GET collection-actions` | `collection-actions.index` | Suma el filtro `recipient_type` (regla 11) y, en cada gestión, `invoice.claim` (regla 10). Campos adicionales: no cambia lo existente |
| `GET reports/insurers` | `reports.insurers` | Reporte (reglas 15 a 24). `date_from`, `date_to`, `insurer_id`; `?format=csv` y `?format=pdf` |

La lista de facturas del formulario de lotes suma el siniestro de cada factura (regla 13), como campo adicional. Sin
`error_code` nuevos: los errores son de validación (`VALIDATION_ERROR`), `403` sin el permiso y `404` con la aseguradora
eliminada.

## 6. Permisos

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `insurers.statement` | Estado de cuenta por aseguradora (ASE-01) | ✓ | | | ✓ | | |
| `reports.insurers` | Reporte de aseguradoras (ASE-03) | ✓ | | | ✓ | | |

Los de la matriz, sin cambios. La cobranza usa `collection-actions.*` y `payment-batches.*`; la rentabilidad del reporte,
`work-orders.view-economics` (solo el administrador). Ver la ficha de la aseguradora sigue pidiendo `insurers.show`.

## 7. Interfaz

* **Ficha de la aseguradora** (`/insurers/:id`), con tarjetas como la del cliente (P-2):
  * **"Estado de cuenta"** (con `insurers.statement`): el resumen con la antigüedad y el plazo de pago, el período, los
    movimientos con la columna del siniestro, las facturas pendientes, el resumen por siniestro y los botones CSV y PDF;
  * **"Gestiones de cobranza"** (con `collection-actions.index`): la tarjeta de COB-06 con el cliente de la aseguradora,
    con el siniestro de cada gestión y los contactos de la aseguradora en el formulario;
  * **"Lotes de pago"** (con `payment-batches.index`): los últimos lotes y "Registrar lote" (con `payment-batches.store`).
* **Cobranza** (`/collections`): el filtro "Destinatario" (todos, clientes o aseguradoras) y la columna del siniestro.
* **Lotes** (`/payment-batches/new?client_id=`): el pagador elegido desde la ficha; el siniestro en cada factura.
* **Reportes:** la pestaña "Aseguradoras" (`InsurersReportView`, con `reports.insurers`): la tabla por aseguradora con el
  volumen, los montos, el porcentaje autorizado, el tiempo de autorización y los días de cobro; los motivos de rechazo;
  las cuentas por cobrar a hoy; y, con el permiso, la rentabilidad. Cada aseguradora enlaza a su ficha.

## 8. Entregas

Propuesta (P-1), en este orden:

1. **ASE-01 y ASE-02:** la ficha de la aseguradora con el estado de cuenta, las gestiones y los lotes; el filtro de
   destinatario en "Cobranza"; la migración de permisos (con `reports.insurers`, que no se usa hasta la entrega 2).
2. **ASE-03:** el reporte de aseguradoras. Cierra la Fase 5.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cómo se entrega? | Dos entregas: ASE-01 y ASE-02 juntas (comparten la ficha), y después ASE-03 (sección 8) | Tres entregas, una por tarea |
| P-2 | ¿Cómo se muestra en la ficha de la aseguradora? | Tarjetas, como en la ficha del cliente (el plan decía una pestaña "Cuenta", pero la ficha no tiene pestañas) | Pestañas: "Datos", "Cuenta" y "Cobranza" |
| P-3 | ¿El estado de cuenta suma el saldo agrupado por siniestro? | Sí, debajo de las facturas pendientes (regla 3) | No: solo la columna del siniestro en cada fila |
| P-4 | ¿Hay estado de cuenta de una aseguradora eliminada? | No desde la aseguradora (`404`); sí desde su cliente (regla 7) | Sí, también desde la aseguradora eliminada |
| P-5 | ¿La gestión guarda a qué contacto de la aseguradora se llamó? | No: el formulario sugiere los contactos y se guarda el nombre como texto (regla 9) | Sí: una columna nueva `insurer_contact_id` en `collection_actions` |
| P-6 | ¿Qué siniestros entran en el período del reporte? | Los de fecha del siniestro en el período, como `reports/claims`, para que los totales cuadren (regla 16) | Los de facturas emitidas en el período |
| P-7 | ¿Cómo se mide el tiempo de autorización? | Días corridos del envío a la primera respuesta (versión 1, de cualquier resultado) (regla 19) | Hasta la autorización vigente; o en días hábiles |
| P-8 | ¿Cómo se miden los días de cobro? | De la emisión al movimiento que saldó la factura, solo las saldadas (regla 21) | Desde el vencimiento (atraso del pago); o incluir las pendientes con los días hasta hoy |
| P-9 | ¿La rentabilidad es la de la OT entera? | Sí, la del cierre económico de cada OT, aclarado en la pantalla (regla 23) | Prorrateada según la porción de la aseguradora en el reparto |

## 10. Fuera de alcance

* Envío del estado de cuenta por email o WhatsApp a la aseguradora.
* Registrar los avisos de cobro por email como gestiones.
* Resolución documentada de lo que la aseguradora no paga (C4-D02): queda pendiente en la factura.
* Indicadores por etapa del siniestro (tiempos promedio entre etapas de SIN-02).
* Cambios a la matriz de permisos.

## 11. Pruebas y documentación

**Backend:**

* ASE-01: el saldo coincide con `clients/{id}/statement` y con `reports/receivables` del cliente de la aseguradora; el
  siniestro en movimientos y facturas pendientes, y `null` sin siniestro; el resumen por siniestro y los tramos; período
  inválido; CSV y PDF; aseguradora inactiva (sí) y eliminada (`404`); permisos por rol (administrador y cajero sí;
  recepcionista y jefe de taller `403`).
* ASE-02: filtro `recipient_type` (también con una aseguradora eliminada); `invoice.claim` en el listado; recordatorio con
  el enlace a la aseguradora; la lista de facturas del lote con el siniestro.
* ASE-03: cálculos con datos conocidos (porcentaje autorizado, diferencia, promedio de autorización con presupuestos sin
  fecha y sin respuesta, días de cobro solo con saldadas, motivos de rechazo); los totales cuadran con `reports/claims`
  (mismo período) y con `reports/receivables` (bloque a hoy); siniestros cancelados contados aparte; rentabilidad solo con
  `work-orders.view-economics`, también en CSV y PDF; período sin datos; permisos por rol. También sobre MySQL.

**Frontend:** Vitest de la tarjeta del estado de cuenta de la aseguradora (el request con el período), del filtro de
destinatario y de la vista del reporte (sin el bloque de rentabilidad sin el permiso), ESLint y build. Revisión en el
navegador con el administrador y el cajero, y la recepcionista para el `403`.

**Documentación:** reglas de negocio (secciones nuevas), historial, módulos, matriz de permisos (el estado de los
permisos), plan y roadmap. Este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
