# Plan de evolución: Facturación, Cobros y Siniestros (línea FCS)

Versión 2, **aprobada por el usuario el 2026-12-11** (historial 2.147). Guía de desarrollo para evolucionar los tres
dominios sin romper lo existente. El estado de cada tarea se lleva en la tabla de la [sección 7](#7-estado-de-las-tareas);
el de la línea, en el [roadmap](roadmap.md). Las reglas vigentes siguen en [`reglas-de-negocio.md`](reglas-de-negocio.md):
este plan no las reemplaza; cada tarea que cambie una regla la actualiza allí.

Aprobar el plan no autoriza a implementar: cada entrega empieza con la autorización del usuario y su plan de detalle
aprobado, como siempre. Los nombres de tablas, endpoints y `error_code` de este documento son propuestas: se confirman en
el plan de cada entrega contra el código de ese momento.

| Sección | Contenido |
|---|---|
| [1. Auditoría](#1-auditoría-del-2026-12-11) | Estado real de los tres dominios al 2026-12-11 |
| [2. Clasificación de los hallazgos](#2-clasificación-de-los-hallazgos) | Defectos, brechas de seguridad, riesgos, mejoras y validaciones externas |
| [3. Matriz de funcionalidades](#3-matriz-de-funcionalidades) | Qué existe, qué se mejora y qué se construye |
| [4. Arquitectura objetivo](#4-arquitectura-objetivo) | Principios y relación entre los dominios |
| [5. Fases](#5-fases) | Fases 0 a 6, con tareas, dependencias, riesgos, pruebas y criterios de aceptación |
| [6. Decisiones y validaciones](#6-decisiones-y-validaciones) | Aprobadas, pendientes, contables, normativas y futuras |
| [7. Estado de las tareas](#7-estado-de-las-tareas) | Una fila por tarea |
| [8. Cambios entre versiones](#8-cambios-entre-versiones) | De la versión 1 a la 2 |

---

## 1. Auditoría del 2026-12-11

Sobre `main` en `6cb2f35`. Se revisaron servicios, modelos, migraciones, rutas, permisos, tests y documentación.

**Conclusiones generales:**

* Buena parte de lo pedido ya existe: antigüedad de deuda en tramos (`ReportService::receivables`), versiones inmutables
  de autorizaciones y repartos, copia de los datos del cliente y del timbrado en la factura, IVA por línea, reporte de
  siniestros (presupuestado → autorizado → aceptado → repartido → facturado → cobrado) e historial de timbrados (no se
  borran y se auditan). El plan no los repite.
* No existe el concepto de "módulo contratado por taller": `Tenant` no lo tiene y el único control de acceso es el
  permiso.
* La suite corre sobre SQLite, que no reproduce el bloqueo de filas. La concurrencia real solo se probó con
  `tests/Manual/document_sequence_concurrency.php` (MySQL).
* Tests del área al 2026-12-11: `Invoices` 27, `Payments` 11, `Claims` 63, `Insurers` 7, `Reports` 11.

### 1.1 Facturación

| Tema | Estado | Evidencia |
|---|---|---|
| Factura `draft → issued → cancelled`, inmutable una vez emitida | Implementado | `Invoice::booted()` |
| IVA por línea (exento, 5 y 10 %), totales y liquidación con BCMath | Implementado | `InvoiceItem::recalculate`, `InvoiceService::recalculateTotals` |
| Copia de los datos del cliente, del timbrado y la tasa por línea | Implementado | `customer_*`, `stamp_number`, `stamp_valid_until`, `invoice_items.tax_rate` |
| Copia de los datos del taller emisor | No implementado | `DocumentPdfService` usa `config('company')` al generar el PDF |
| Plazo de anulación (mes de emisión, V19) | Implementado | `Invoice::isWithinCancellationPeriod` |
| Facturación por responsable desde el reparto | Implementado | `InvoiceService::generateForAllocation`, `AllocationBillingService` |
| Timbrados: uno activo por establecimiento y punto, bloqueo al emitir, agotado | Implementado | `InvoiceStampService`, `InvoiceService::lockStamp` |
| Timbrados: uso, próximo número, alertas de vencimiento | Parcial | Se deducen de `next_number` y `valid_until`, sin exponerse ni avisar |
| Historial de timbrados | Implementado | Sin ruta de baja; `InvoiceStamp` es `Auditable` |
| Notas de crédito externas por línea, parciales, hasta el saldo, inmutables | Implementado | `CreditNoteService` (P10) |
| Notas de crédito: adjuntos, verificación, motivo tipificado | No implementado | Solo `reason` y `registered_by` |
| Nota de crédito sobre lo cobrado | Implementado en COB-09 (2026-12-22, historial 2.202): el excedente nace como saldo a favor | — |
| Emisión fiscal propia y SIFEN | Fuera de alcance (P10) | — |
| Separación comercial y fiscal | No implementado | Numeración y timbrado dentro de `InvoiceService::issue` |
| Movimientos financieros unificados | No implementado | `Invoice::balance()` es la única fórmula del saldo |

### 1.2 Cobros

| Tema | Estado | Evidencia |
|---|---|---|
| Pagos parciales, medios `cash/card/transfer/check`, vuelto, recibo `REC-` a crédito | Implementado | `PaymentService` |
| Pago inmutable, anulación con motivo | Implementado | `Payment::booted()` |
| Resumen de caja por medio y período | Implementado (por fecha) | `PaymentService::summary` |
| Apertura y cierre de caja | No implementado | — |
| Un pago para varias facturas | No implementado | `payments.invoice_id` obligatorio |
| Antigüedad de deuda (1-30, 31-60, 61-90, más de 90) y vencido / por vencer | Implementado | `reports/receivables` |
| Gestiones de cobranza, promesas, responsable | No implementado | Solo avisos automáticos (6.17, 6.39) |
| Estado de cuenta cronológico | Parcial | Saldo por factura |
| Anticipos y saldos a favor | No implementado | — |
| Conciliación y comisiones | No implementado | Solo `reference` y `bank` |
| Retenciones de IVA y renta | Implementado | `InvoiceWithholdingService` (M12) |

### 1.3 Siniestros

| Tema | Estado | Evidencia |
|---|---|---|
| Estado `open/closed/cancelled` sincronizado con la recepción | Implementado | `ClaimStatusService` |
| Etapas operativas | No implementado | Las alertas de `ClaimSummaryService` son lo más cercano |
| Autorizaciones con versiones, número, fecha, perito, medio, decisión por línea, invalidación y evidencia | Implementado | `InsurerAuthorizationService` (M6) |
| Vigencia, motivo de rechazo por línea, requisitos por aseguradora | No implementado | — |
| Presupuesto complementario | Parcial | Otro presupuesto en la recepción, sin vínculo al original |
| Separación cubierto / dueño / rechazado / pendiente | Implementado (implícito) | `responsibility` del ítem y decisión de la autorización |
| Repartos: versiones, inmutabilidad, R1 a R11, deducible, excepciones, bloqueo siniestro → OT → reparto | Implementado | `AllocationService` (M8 a M10) |
| Reportes por siniestro y por aseguradora | Parcial | `reports/claims`, `claims/{id}/summary`; faltan tiempos y rentabilidad por aseguradora |
| Fecha de envío del presupuesto | No existe | `budgets` solo guarda `approved_at` |

---

## 2. Clasificación de los hallazgos

### 2.1 Defectos de integridad (Fase 0)

| # | Defecto | Tarea |
|---|---|---|
| R-1 | Se puede anular una nota de crédito de una factura cuyo reparto ya está sustituido: la versión vieja vuelve a tener facturado neto y la porción queda facturada dos veces. `CreditNoteService::cancel` solo controla el estado de la nota | INT-01 |
| R-2 | Un timbrado nuevo con el mismo establecimiento y punto arranca en `next_number = 1`; `invoices.number` es único sin incluir el timbrado. Si la numeración choca, la emisión responde 500 | INT-02 |
| R-3 | El recibo `REC-` se calcula con `Payment::lockForUpdate()->max(...)`: serializa los pagos a crédito y una colisión responde 500 | INT-03 |
| R-4 | El número de nota de crédito es único entre las vigentes sin tener en cuenta el timbrado y sin bloqueo | INT-04 |

### 2.2 Brechas de seguridad y control (Fase 0)

| # | Brecha | Tareas |
|---|---|---|
| R-6 | Los permisos de registrar y de anular ya son distintos (`payments.store` / `payments.cancel`, etc.), pero el rol cajero recibe los dos y no hay controles adicionales para operaciones sensibles | SEG-01 a SEG-04 |

### 2.3 Riesgos a vigilar

| # | Riesgo | Seguimiento |
|---|---|---|
| R-5 | `ReportService::receivables` carga en memoria todas las facturas emitidas con saldo | VAL-06: confirmado el 2026-12-23 (historial 2.212); su corrección tiene [diseño](diseno-r5.md) aprobado el 2026-12-23 (historial 2.213), en tres entregas: la 1 (saldos y estados de cuenta) hecha el 2026-12-24 (historial 2.214) y la 2 (siniestros y aseguradoras) ese mismo día (2.215) y la 3 (límite del PDF y mediciones finales) el 2026-12-25 (2.216): **corregido** |

### 2.4 Mejoras funcionales

Las tareas FAC, COB, CON, SIN y ASE de las Fases 1 a 5.

### 2.5 Validaciones externas

Contables (C-1 a C-4) y normativas (N-1 a N-4), en la [sección 6](#6-decisiones-y-validaciones).

---

## 3. Matriz de funcionalidades

| Pedido | Existe | Mejorar | Construir | Tareas |
|---|---|---|---|---|
| A1 Separación comercial y fiscal | — | Sacar numeración y timbrado de `InvoiceService` | `FiscalIssuer` | FAC-05 |
| A2 Notas de crédito | Registro, líneas, saldo, inmutabilidad | Motivo, verificación, unicidad por timbrado | Adjuntos; saldo a favor | INT-04, FAC-03, FAC-04, COB-07, COB-09 |
| A3 Movimientos financieros | `Invoice::balance()` | — | `FinancialLedgerQuery` | FAC-07 |
| A4 Timbrados | Activo, vigencia, agotado, historial | Datos de uso | Alertas | INT-02, FAC-02 |
| A5 Integridad histórica | Cliente, timbrado, IVA por línea | — | Copia del emisor | FAC-01 |
| B1 Caja | Resumen por fecha | — | Cajas, sesiones, movimientos, cierre | COB-01 a COB-04 |
| B2 Cuentas por cobrar | Antigüedad, vencido | — | Gestiones de cobranza, estado de cuenta | COB-05, COB-06 |
| B3 Anticipos y saldos a favor | — | — | Saldos, aplicaciones, devoluciones | COB-07, COB-08 |
| B4 Conciliación | `reference`, `bank` | — | Acreditación, lotes, conciliación | CON-01 a CON-05 |
| B5 Integración | Saldo único | Sumar aplicaciones de saldo | — | COB-07 |
| C1 Etapas | Alertas del resumen | — | Eventos de etapa | SIN-02 |
| C2 Autorizaciones | Versiones, perito, número, evidencia | Vigencia, motivos de rechazo | Requisitos por aseguradora | SIN-03 |
| C3 Complementarios | Varios presupuestos por recepción | Vínculo, fecha de envío | — | SIN-01 |
| C4 Cobranza de aseguradoras | Antigüedad, avisos | — | Reutiliza COB-05 y COB-06 | ASE-01, ASE-02 |
| C5 Indicadores | Reporte de siniestros, rentabilidad por OT | Filtro por aseguradora | Tiempos promedio | ASE-03 |
| C6 Repartos | M8 a M10 | R-1 | Concurrencia en MySQL | INT-01, SIN-05, VAL-02 |
| Seguridad | Permisos separados por nombre | Asignación por rol | Matriz, política de autorización | SEG-01 a SEG-04 |

---

## 4. Arquitectura objetivo

```
Siniestros (Claim, InsurerAuthorization, WorkOrderAllocation)
      │  porciones por responsable
      ▼
Facturación comercial (InvoiceService) ──► Emisión fiscal (FiscalIssuer)
      │                                     ├─ hoy: StampIssuer (timbrado)
      │                                     └─ futuro: SIFEN
      │  Invoice::balance() = total − pagos − notas de crédito − retenciones − saldos aplicados
      ▼
Cobros (Payment, aplicaciones de saldo) ──► Caja (CashRegister → CashSession → operaciones)
      │                                    └─ Conciliación (PaymentSettlement, PaymentBatch)
      ▼
FinancialLedgerQuery (solo lectura) ──► estado de cuenta del cliente o la aseguradora, cobranza, reportes

Transversal: permisos por rol (SEG-01) + política de autorización adicional por operación (SEG-04)
```

**Principios:**

1. `Invoice::balance()` es la única fórmula del saldo. Todo lo que lo reduzca entra ahí.
2. `FinancialLedgerQuery` es una capa de consulta: no duplica movimientos ni arma una contabilidad paralela.
3. Los documentos emitidos y los pagos son inmutables: se corrigen con anulación con motivo o con un documento que los
   compense.
4. La conciliación vive en entidades separadas de los pagos originales.
5. El estado general del siniestro no depende de sus etapas operativas.
6. Una base por taller: las tablas nuevas van en la base del taller, nada en la central. Las tareas programadas siguen el
   patrón por taller de `notifications:send-reminders --due` (con `TenantRuntime::ensureReady`) y los jobs, el middleware
   `PrepareTenant`.
7. Lo disponible para el taller y los permisos de sus usuarios se controlan por separado. Hoy no hay módulos por taller;
   si llegan, serán un control adicional y nunca reemplazarán al permiso.

---

## 5. Fases

Validaciones proporcionales: en cada tarea, los tests del módulo tocado; la suite completa en la Fase 6.

### Fase 0: Integridad y seguridad

1. **Objetivo:** corregir R-1 a R-4, separar el registro de la anulación y crear el control de operaciones sensibles.
2. **Situación actual:** defectos confirmados en el código. Las anulaciones de factura, pago, nota de crédito y
   retención ya guardan `cancelled_by`, `cancelled_at` y `cancellation_reason`. El cajero tiene registro y anulación.
3. **Problemas:** secciones 2.1 y 2.2.
4. **Tareas:**
   * **INT-01:** rechazar la anulación de una nota de crédito de una factura cuyo reparto está sustituido (propuesta:
     `409 CREDIT_NOTE_ALLOCATION_SUPERSEDED`). El procedimiento correctivo autorizado queda para D-01b.
   * **INT-02 (mitigación):** al crear o editar un timbrado, rechazar un `next_number` que choque con un número de
     factura existente; al emitir, convertir la colisión en un 409 controlado. La regla definitiva espera N-1.
   * **INT-03:** recibos `REC-` con `DocumentSequenceService`: admite huecos, no reutiliza números.
   * **INT-04:** número de nota de crédito único por timbrado, controlado con la factura bloqueada.
   * **INT-05:** script de concurrencia contra MySQL (emisión, pagos, recibos, confirmación del reparto y facturación por
     responsable), como `tests/Manual/document_sequence_concurrency.php`.
   * **SEG-01: matriz de permisos por rol.** Documento con los permisos financieros y de siniestros, existentes y de las
     Fases 1 a 5, por rol, incluidos los de aprobación. Sin su aprobación (D-13) no se implementan módulos nuevos.
     Está en [`matriz-permisos.md`](matriz-permisos.md).
   * **SEG-02: separación entre registrar y anular.** Cada anulación financiera exige su `*.cancel` y nunca el de
     registro (facturas, pagos, notas de crédito, retenciones, pagos a proveedores, borradores del reparto); un test por
     endpoint (con `store` y sin `cancel` → 403); reasignación de roles según la matriz.
   * **SEG-03: trazabilidad uniforme de las anulaciones.** Usuario, fecha y motivo obligatorio en toda anulación
     (verificar pagos a proveedores, entregas y repartos); motivo tipificado opcional además del texto; toda entidad
     nueva sigue el patrón.
   * **SEG-04: política configurable de autorización adicional.** Catálogo de operaciones sensibles (anular pago,
     factura, nota de crédito o retención; cerrar caja con diferencia; devolver dinero; anular un saldo a favor). Política
     por operación y por taller: `none` (por defecto) o `second_user`, con umbrales opcionales de monto o antigüedad. Con
     `second_user` la operación queda como solicitud pendiente y la aprueba otro usuario con `<operación>.approve`; el
     solicitante nunca aprueba la suya. Se guardan solicitante, aprobador, fechas y motivo.
5. **Funciones existentes que cambian:** `CreditNoteService::cancel`, `InvoiceService::issue`, `InvoiceStampService`,
   `PaymentService::receipt`, `RolesAndPermissionsSeeder` y los servicios de anulación.
6. **Archivos y componentes:** esos servicios, `DocumentSeries`, `OperationApprovalService` (nuevo),
   `WorkshopSettingService`; en el frontend, los diálogos de anulación, la bandeja de solicitudes y la configuración.
7. **Base de datos:** serie `REC` en `document_sequences`; `operation_approvals`; motivo tipificado opcional en las tablas
   que se anulan. Ningún índice que dependa de la normativa.
8. **API:** `error_code` nuevos; `operation-approvals` (`index`, `approve`, `reject`); con `second_user`, la anulación
   responde `202` con la solicitud. Con `none` el contrato no cambia.
9. **Frontend:** mensajes nuevos, estado "Pendiente de aprobación", bandeja del aprobador, configuración en Ajustes (solo
   administrador).
10. **Dependencias:** SEG-02 → SEG-01 y D-13; INT-02 definitiva → N-1.
11. **Riesgos:** cambiar los roles del piloto exige sincronizar los permisos en cada base de taller; una política mal
    configurada traba la caja (por eso `none` por defecto).
12. **Pruebas:** `CreditNoteTest`, `AllocationInvoiceTest`, `InvoiceIssueTest`, `PaymentTest`; matriz de 403; nadie
    aprueba su propia solicitud; script de MySQL.
13. **Aceptación:** el escenario R-1 se rechaza; ningún timbrado ni emisión da 500; 0 recibos repetidos bajo
    concurrencia; ninguna anulación con solo el permiso de registro; toda anulación con usuario, fecha y motivo; con
    `none`, contrato sin cambios.
14. **Orden:** INT-01 → INT-03 → INT-04 → INT-02 → SEG-01 → SEG-02 → SEG-03 → SEG-04 → INT-05.

### Fase 1: Consolidación de facturación

1. **Objetivo:** integridad histórica, timbrados, notas de crédito, borde fiscal y capa de consulta.
2. **Situación actual:** la factura copia cliente, timbrado y tasa; el emisor sale de la configuración actual.
3. **Problemas:** la reimpresión de una factura vieja muestra los datos actuales del taller; emisión acoplada al
   timbrado; nota de crédito sin adjuntos ni verificación.
4. **Tareas:**
   * **FAC-01: copia de los datos del emisor** en la factura y la nota de crédito, al emitir o registrar. Las anteriores
     no se completan (D-06): la API las marca (`issuer_snapshot_available: false`) y un reporte las lista. Campos según N-2
     (historial 2.160): en la factura, razón social, nombre de fantasía, RUC, actividad, domicilio principal y ciudad,
     dirección del establecimiento (vacía hasta FAC-08), teléfono y email, y del timbrado número, inicio y fin de
     vigencia, establecimiento y punto de expedición; en la nota de crédito, RUC y razón social. El PDF sin copia muestra
     los datos actuales con una leyenda (D-06b).
   * **FAC-02: control de timbrados.** Último número usado, próximo, disponibles, porcentaje de uso y días al
     vencimiento; aviso interno con umbrales configurables por taller (iniciales: 30 días y 80 %), desde una tarea
     programada por taller.
   * **FAC-03: notas de crédito.** Motivo tipificado; verificación (`verified_by`, `verified_at`); adjuntos PDF/XML en
     la tabla propia `credit_note_documents`.
   * **FAC-04: servicio común de almacenamiento seguro**, extraído de `ClaimDocumentService` (MIME real, antivirus,
     `tenant_private`, nombre UUID, descarga auditada). `ClaimDocumentService` lo usa sin cambiar su contrato.
   * **FAC-05: separación comercial y fiscal.** Interfaz `FiscalIssuer` y su implementación `StampIssuer`;
     `InvoiceService::issue` delega. Sin campos de SIFEN.
   * **FAC-06: historial del documento** desde `audit_logs`, con un permiso de lectura propio.
   * **FAC-07: `FinancialLedgerQuery`.** Movimientos por cliente y período (factura, pago, nota de crédito, retención) con
     saldo acumulado.
   * **FAC-08: establecimientos con dirección propia** (N-2.3, historial 2.160). La factura emitida desde un
     establecimiento distinto de la casa matriz muestra su dirección: se registra por establecimiento y FAC-01 la copia
     al emitir. Diseño de datos a definir en su plan.
5. **Funciones existentes que cambian:** `InvoiceService::issue`, `CreditNoteService`, `ClaimDocumentService`,
   `DocumentPdfService`, `InvoiceStampResource`.
6. **Archivos y componentes:** `app/Services/Fiscal/`, `app/Services/Finance/`, `app/Services/Files/`; en el frontend,
   `invoices/`, `invoice-stamps/`, `CreditNotes.tsx`.
7. **Base de datos:** `issuer_snapshot` en `invoices` e `invoice_credit_notes`; motivo y verificación en
   `invoice_credit_notes`; `credit_note_documents`; umbrales en `system_settings`.
8. **API:** campos aditivos en timbrados y facturas; `POST …/credit-notes/{c}/verify`; `…/credit-notes/{c}/documents`;
   `GET invoices/{i}/history`.
9. **Frontend:** panel del timbrado, verificación y adjuntos de la nota, pestaña de historial, aviso de documento sin
   copia del emisor.
10. **Dependencias:** Fase 0; N-3 para el borrado de adjuntos (respondida el 2026-12-18, historial 2.190); FAC-01 para FAC-08. N-2 respondida el 2026-12-15
    (historial 2.160).
11. **Riesgos:** el refactor de `ClaimDocumentService` (se cubre con `ClaimDocumentTest` sin cambios).
12. **Pruebas:** cambiar el RUC del taller no altera una factura emitida; `ClaimDocumentTest` en verde; aviso de
    timbrado por taller; el estado de cuenta cuadra con la suma de `balance()`.
13. **Aceptación:** contratos sin cambios (solo campos nuevos); `InvoiceService` no referencia `InvoiceStamp`; los
    documentos sin copia quedan identificados y no se completan.
14. **Orden:** FAC-04 → FAC-01 → FAC-05 → FAC-02 → FAC-03 → FAC-06 → FAC-07 → FAC-08.

### Fase 2: Evolución de cobros

**2A** (caja, estado de cuenta y cobranza) se implementa después de la Fase 1. **2B** (saldos del cliente) esperaba C-1
y C-2, validadas el 2026-12-18 (historial 2.189). Su diseño se revisa con esas respuestas: el anticipo se factura
(C1-D01 y D02).

1. **Objetivo:** caja por puesto, estado de cuenta, cobranza y, en 2B, saldos del cliente.
2. **Situación actual:** pagos sólidos; resumen de caja por fecha.
3. **Problemas:** cobros sin caja; pagos a proveedores en efectivo fuera de la caja; anular después del cierre alteraría
   una caja cerrada.
4. **Tareas:**

   **2A**
   * **COB-01: cajas o puestos** (`cash_registers`): nombre, estado y usuarios autorizados a operar.
   * **COB-02: sesiones** (`cash_sessions`): caja, usuario que abre, saldo inicial, usuario que cierra, estado
     `open/closed`. Una sola sesión abierta por caja (con la caja bloqueada). Opera cualquier usuario autorizado; el
     historial por usuario sale del `created_by` de cada operación.
   * **COB-03: operaciones de la sesión**, en tres grupos:
     * efectivo (pagos en efectivo, ingresos y egresos manuales, retiros y pagos en efectivo a proveedores como
       egresos): afecta el arqueo;
     * otros medios (tarjeta, transferencia, cheque): se vinculan para el resumen por medio y no entran en el efectivo
       esperado (cheque: D-07b);
     * no monetarias (retenciones, notas de crédito, aplicaciones de saldo): sin caja.

     Los movimientos manuales (`cash_movements`) son inmutables y se anulan con motivo.
   * **COB-04: cierre.** Efectivo esperado, contado, diferencia, justificación obligatoria con diferencia, resumen por
     medio. Sesión cerrada inmutable; una anulación posterior va como contrapartida en la sesión abierta de quien anula;
     cerrar con diferencia puede pasar por SEG-04.
   * **COB-05: estado de cuenta del cliente** sobre FAC-07 (pantalla, PDF, CSV).
   * **COB-06: gestiones de cobranza** (`collection_actions`): canal, resultado, promesa de importe y fecha, próximo
     contacto, responsable; recordatorio en la bandeja interna.

   **2B (C-1 y C-2 validadas el 2026-12-18, historial 2.189)**
   * **COB-07: tres operaciones distintas, sin automatismos:**
     * saldo a favor: nace de una nota de crédito sobre lo cobrado o de un anticipo; sin movimiento de caja;
     * aplicación a una factura: siempre manual e indicando la factura; reduce `balance()`; sin caja;
     * devolución de dinero: egreso real con su medio; en efectivo sale de la caja; pasa por SEG-04.
   * **COB-08: anticipos**, aplicación y devolución, con las operaciones de COB-07. Según C-1 (historial 2.189), el
     anticipo se documenta con una factura, no con el recibo `ANT-` previsto; la factura final va por la diferencia,
     asociada a la del anticipo, y se aplica solo a la misma operación y el mismo receptor. El diseño lo detalla.
   * **COB-09: nota de crédito sobre lo cobrado:** flexibilizar `CREDIT_NOTE_EXCEEDS_BALANCE` después de C-2.
5. **Funciones existentes que cambian:** 2A: `PaymentService`, `SupplierPaymentService`, `PaymentService::summary`.
   2B: `Invoice::balance()`, `paymentStatus()`, precargas `withSum`, `VehicleDeliveryService`,
   `ReportService::receivables`, `ClaimSummaryService`, `NotificationReminderService`.
6. **Archivos y componentes:** `CashRegisterService`, `CashSessionService`, `CollectionService`, `ClientBalanceService`
   (2B); en el frontend, `features/cash/`, `features/collections/`, `features/client-balances/` (2B).
7. **Base de datos:** 2A: `cash_registers`, `cash_register_user`, `cash_sessions`, `cash_movements`,
   `collection_actions`, `cash_session_id` (nulo en lo anterior) en `payments` y `supplier_payments`. 2B:
   `client_credits`, `client_credit_applications`, `client_refunds`.
8. **API:** `cash-registers` (con usuarios); `cash-sessions` (`open`, `close`, `current`, `index`, `show`) y sus
   `movements`; `clients/{id}/statement`; `collection-actions`; en 2B, `client-credits` con `apply` y `refund`.
9. **Frontend:** administración de cajas, apertura, operación y arqueo; estado de cuenta en el cliente; cobranza en
   cuentas por cobrar; en 2B, saldos.
10. **Dependencias:** 2A → Fase 1 (FAC-07) y SEG-01. 2B → C-1 y C-2 (validadas el 2026-12-18, historial 2.189),
    D-08, D-09 y SEG-04.
11. **Riesgos:** exigir caja puede trabar el cobro del piloto (D-07a); usuario en varias cajas abiertas (D-07c);
    concurrencia cierre-pago (orden caja → sesión → factura); en 2B, el cambio de `balance()` toca muchas precargas.
12. **Pruebas:** esperado con vuelto, proveedores, retiros y movimientos; una sesión abierta por caja (también en
    MySQL); usuario no autorizado rechazado; anulación después del cierre; en 2B, límites de aplicación y devolución y
    saldo idéntico en todas las pantallas.
13. **Aceptación:** ningún pago en dos sesiones; sesión cerrada inmutable; las no monetarias no alteran el arqueo; saldo
    idéntico en factura, cuentas por cobrar, siniestro y entrega; ningún saldo aplicado sin acción explícita.
14. **Orden:** COB-01 → COB-02 → COB-03 → COB-04 → COB-05 → COB-06; con la validación: COB-07 → COB-08 → COB-09.

### Fase 3: Conciliación financiera

1. **Objetivo:** confirmar acreditaciones y registrar comisiones, diferencias y pagos en lote.
2. **Situación actual:** solo `reference` y `bank`; un pago, una factura.
3. **Problemas:** el pago es inmutable; la aseguradora paga varias facturas en una transferencia.
4. **Tareas:**
   * **CON-01:** cuentas bancarias del taller.
   * **CON-02: acreditación** (`payment_settlements`): `pending/confirmed/rejected`, fecha, importe acreditado,
     comisión, diferencia, cuenta. Un rechazo se resuelve anulando el pago con motivo tipificado (SEG-04). Según C-3
     y C-4 (historial 2.189), las tarjetas se concilian por liquidación de la procesadora, con su factura-liquidación,
     comisión y retenciones de IVA e IRE aparte; el diseño lo detalla.
   * **CON-03: lote de pago:** varios pagos y retenciones de una misma transferencia, en una transacción. COMPLETADO el
     2026-12-19 sin el excedente ([diseño](diseno-con-03.md), historial 2.196; reglas 6.50).
   * **CON-04:** conciliación manual contra el extracto, con historial. COMPLETADO el 2026-12-21 ([diseño](diseno-con-04.md),
     historial 2.198; reglas 6.51).
   * **CON-05:** reportes de pendientes, comisiones y diferencias. COMPLETADO el 2026-12-21 ([diseño](diseno-con-05.md),
     historial 2.200; reglas 6.52).
5. **Funciones existentes que cambian:** `PaymentService::register`, `InvoiceWithholdingService`.
6. **Archivos y componentes:** `PaymentSettlementService`, `PaymentBatchService`; `features/reconciliation/`.
7. **Base de datos:** `bank_accounts`, `payment_settlements`, `payment_batches`; `payment_batch_id` (nulo) en `payments`
   e `invoice_withholdings`.
8. **API:** `bank-accounts`, `payment-settlements` (`confirm`, `reject`), `payment-batches`, `reports/settlements`.
9. **Frontend:** bandeja de acreditaciones pendientes; lote multi-factura.
10. **Dependencias:** Fase 2A, SEG-04, C-3 y C-4 (validadas el 2026-12-18, historial 2.189). El excedente de una
    transferencia es saldo a favor (C4-D05): esa parte de CON-03 necesita los saldos de la Fase 2B.
11. **Riesgos:** lote parcial: una transacción y facturas bloqueadas en orden de id.
12. **Pruebas:** la comisión no cambia el saldo; un lote con error se revierte entero; concurrencia lote-pago en MySQL.
13. **Aceptación:** acreditado − comisión = depositado; todo pago sin acreditar figura pendiente; ningún pago original
    se modifica.
14. **Orden:** CON-01 → CON-02 → CON-03 → CON-04 → CON-05.

### Fase 4: Evolución operativa de siniestros

1. **Objetivo:** seguimiento operativo, autorizaciones más completas, complementarios explícitos.
2. **Situación actual:** modelo económico maduro (M6 a M10); R-1 corregido en la Fase 0; sin fecha de envío del
   presupuesto.
3. **Problemas:** sin etapas; complementario sin vínculo; autorizaciones sin vigencia ni motivos de rechazo.
4. **Tareas:**
   * **SIN-01: complementarios:** `budgets.parent_budget_id` y `kind`, `insurer_sent_at`, vínculo con las fotos del daño
     adicional (diagnóstico).
   * **SIN-02: etapas** (`claim_stage_events`: etapa, inicio, fin, responsable, notas, motivo de espera, próximo
     seguimiento, documentos). Registro manual, etapa sugerida que señala diferencias, cierre automático de la etapa
     abierta al cerrar o cancelar el siniestro (en la transacción de `ClaimStatusService`). Solo con el siniestro
     abierto.
   * **SIN-03: autorizaciones:** vigencia, motivo de rechazo por línea, requisitos por aseguradora como lista de control
     informativa, sin bloqueos.
   * **SIN-04: línea de tiempo del siniestro** (etapas, autorizaciones, documentos, repartos, facturas y pagos).
   * **SIN-05: no reintroducir R-1:** regresión de doble facturación de una porción y concurrencia del reparto en MySQL.
5. **Funciones existentes que cambian:** `ClaimStatusService`, `BudgetService`, `InsurerAuthorizationService`,
   `ClaimSummaryService`.
6. **Archivos y componentes:** `ClaimStageService`; `features/claims/`, `features/insurers/`.
7. **Base de datos:** `claim_stage_events`, `claim_stage_event_documents`, `insurer_requirements`; columnas en `budgets`
   e `insurer_authorizations`.
8. **API:** `claims/{id}/stages`, `claims/{id}/timeline`, `insurers/{id}/requirements`, campos aditivos en
   autorizaciones.
9. **Frontend:** tablero por etapa con próximo seguimiento; lista de control de requisitos.
10. **Dependencias:** Fase 0 y SEG-01.
11. **Riesgos:** etapa contradictoria con el estado: "solo abierto", cierre automático y sugerencia.
12. **Pruebas:** transiciones; cierre al entregar y reapertura al anular la entrega; el mecánico no ve nada; SIN-05.
13. **Aceptación:** ninguna etapa cambia `claims.status`; cada etapa con inicio, fin y responsable; los requisitos nunca
    bloquean; regresión de R-1 en verde.
14. **Orden:** SIN-01 → SIN-02 → SIN-03 → SIN-04 → SIN-05.

### Fase 5: Gestión financiera de aseguradoras

1. **Objetivo:** estado de cuenta, cobranza e indicadores por aseguradora.
2. **Situación actual:** `reports/receivables` (tipo de destinatario), `reports/claims`, avisos de cobro (6.39).
3. **Problemas:** sin tiempos promedio ni rentabilidad por aseguradora.
4. **Tareas:**
   * **ASE-01:** estado de cuenta por aseguradora (COB-05 con datos del siniestro).
   * **ASE-02:** cobranza por aseguradora (COB-06 y lotes de CON-03).
   * **ASE-03:** `reports/insurers`: volumen, tiempo de autorización (`insurer_sent_at` → `decided_at`), días de cobro,
     porcentaje autorizado, diferencia presupuestado − autorizado, pendiente y rentabilidad (con
     `work-orders.view-economics`).
5. **Funciones existentes que cambian:** `ReportService`, `ReportExportService::LABELS`.
6. **Archivos y componentes:** `ReportService`; `features/reports/InsurersReportView.tsx`, ficha de la aseguradora.
7. **Base de datos:** ninguno.
8. **API:** `GET insurers/{id}/statement`, `GET reports/insurers` (`?format=csv|pdf`).
9. **Frontend:** pestaña "Cuenta" en la aseguradora; reporte nuevo.
10. **Dependencias:** Fases 2A y 3 (D-14) y SIN-01.
11. **Riesgos:** datos anteriores a SIN-01 sin fecha de envío: "sin dato", nunca cero.
12. **Pruebas:** cálculos con datos conocidos; rentabilidad condicionada al permiso.
13. **Aceptación:** totales que cuadran con `reports/claims` y `reports/receivables`.
14. **Orden:** ASE-01 → ASE-02 → ASE-03.

### Fase 6: Validación integral

* **VAL-01:** suite completa en SQLite y MySQL.
* **VAL-02:** concurrencia en MySQL: emisión, recibos, sesión única por caja, cierre contra pago, lotes, aplicación de
  saldos, reparto contra facturación, anulación de notas de crédito.
* **VAL-03:** permisos por endpoint contra SEG-01: nadie anula con solo el permiso de registro; nadie aprueba su propia
  solicitud.
* **VAL-04:** aislamiento entre talleres: avisos de timbrado y cobranza por taller (suite `Tenancy`).
* **VAL-05:** integridad sobre una copia del piloto en una base temporal: fórmula del saldo, porciones facturadas de más,
  pagos en efectivo sin sesión, documentos sin copia del emisor.
* **VAL-06:** R-5 con volumen realista.
* **VAL-07:** `/revisar-navegador` con cada rol involucrado.

**Aceptación:** todo en verde, sin cambios en los `error_code` ni en los códigos HTTP existentes.

---

## 6. Decisiones y validaciones

### 6.1 Aprobadas conceptualmente (2026-12-11)

| # | Decisión | Tareas |
|---|---|---|
| D-01 | Se rechaza la anulación de notas de crédito de repartos sustituidos, salvo un procedimiento correctivo autorizado (D-01b) | INT-01 |
| D-03 | Los recibos internos admiten huecos y no reutilizan números | INT-03 |
| D-04 | Alertas de timbrado configurables; iniciales: 30 días y 80 % de uso | FAC-02 |
| D-05 | Tabla propia para los documentos de notas de crédito y servicio común de almacenamiento seguro | FAC-03, FAC-04 |
| D-06 | Las copias históricas no se completan con datos actuales; se identifican los documentos sin ellas | FAC-01 |
| D-06b | El PDF de un documento sin copia del emisor muestra los datos actuales del taller con una leyenda que lo aclara (aprobada el 2026-12-15, historial 2.159) | FAC-01 |
| D-07 | Caja por puesto o terminal, con responsable de apertura, usuarios autorizados y responsable de cierre | COB-01 a COB-04 |
| D-07a | Exigir sesión abierta para cobrar en efectivo es un ajuste del taller, apagado al principio (2026-12-16, historial 2.169) | COB-02 |
| D-07b | Los cheques no entran en el arqueo: el cierre los lista aparte (2026-12-16, historial 2.169) | COB-04 |
| D-07c | Con varias cajas abiertas, el usuario elige la caja en cada cobro (2026-12-16, historial 2.169) | COB-03 |
| D-07d | Una sesión cerrada no se reabre; se corrige en una sesión abierta (2026-12-16, historial 2.169) | COB-04 |
| D-16 | Sin tolerancia para la diferencia de caja: toda diferencia se justifica; la aprobación, por SEG-04 (2026-12-16, historial 2.169) | COB-04 |
| D-10 | Permisos diferenciados para registrar y anular, con controles adicionales según la operación | SEG-02, SEG-04 |
| D-11 | Requisitos de las aseguradoras solo informativos | SIN-03 |
| D-12 | Etapas registradas a mano, con sugerencias y cierre automático al cerrar el siniestro | SIN-02 |
| D-13 | La matriz de permisos por rol se aprueba antes de implementar los módulos | SEG-01 |
| D-14 | Cobros y conciliación antes que los indicadores de aseguradoras | Orden de fases |

### 6.2 Pendientes de aprobación del usuario

| # | Pendiente | Bloquea |
|---|---|---|
| D-01b | Procedimiento correctivo autorizado para notas de crédito de repartos sustituidos | Nada de la Fase 0 |
| D-06b | Qué muestra el PDF de un documento sin copia del emisor | Nada: resuelta el 2026-12-15 (historial 2.159), datos actuales con leyenda; pasa a §6.1 |
| D-07a | ¿Cobrar en efectivo exige sesión abierta, o es una política por taller? | Nada: resuelta el 2026-12-16 (historial 2.169); pasa a §6.1 |
| D-07b | ¿Los cheques entran en el arqueo? | Nada: resuelta el 2026-12-16 (historial 2.169); pasa a §6.1 |
| D-07c | Usuario autorizado en varias cajas abiertas: ¿elige la caja en cada cobro? | Nada: resuelta el 2026-12-16 (historial 2.169); pasa a §6.1 |
| D-07d | ¿Se reabre una sesión cerrada? Propuesta: no; se corrige en la siguiente | Nada: resuelta el 2026-12-16 (historial 2.169); pasa a §6.1 |
| D-13 | Contenido de la matriz: qué rol recibe cada permiso de registro, anulación y aprobación | Nada: [matriz](matriz-permisos.md) aprobada el 2026-12-14 (historial 2.152) |
| D-15 | Operaciones del catálogo de SEG-04 y si alguna arranca con `second_user` | Nada: resuelta el 2026-12-14 (historial 2.156): las 7 operaciones, aplicadas por etapas, todas en `none`, con protección del segundo aprobador y umbrales opcionales. Diseño en [`diseno-seg-04.md`](diseno-seg-04.md) |
| D-16 | Tolerancia de la diferencia de caja | Nada: resuelta el 2026-12-16 (historial 2.169), sin tolerancia; pasa a §6.1 |

### 6.3 Requieren validación contable

| # | Cuestión | Decisión | Bloquea |
|---|---|---|---|
| C-1 | Tratamiento fiscal del anticipo: ¿genera IVA al cobrarse?, ¿factura o recibo? No se asume que sea un documento interno sin consecuencias fiscales | Validada el 2026-12-18 (historial 2.189, C1-D01 a D05): el anticipo genera IVA y se factura; la factura final va por la diferencia, asociada a la del anticipo; se aplica solo a su operación y su receptor | Nada (cambia el diseño de COB-08) |
| C-2 | Nota de crédito sobre lo cobrado: saldo a favor y devolución como operaciones distintas | Validada el 2026-12-18 (historial 2.189, C2-D01 a D05): nota de crédito sin anular el pago; saldo a favor, aplicación y devolución separados; titular identificado y aplicación solo al mismo receptor; sin vencimiento automático | Nada |
| C-3 | Comisiones de tarjeta: ¿gasto aparte, sin afectar lo cobrado? | Validada el 2026-12-18 (historial 2.189, C3-D01 a D04): comisión como gasto; retenciones de IVA e IRE de la procesadora aparte; liquidaciones que agrupan cobros; dos fechas | Nada (cambia el diseño de CON-02) |
| C-4 | Diferencias entre lo cobrado y lo acreditado | Validada el 2026-12-18 (historial 2.189, C4-D01 a D05): gastos bancarios como gasto; lo no pagado queda pendiente; sin umbral automático, límites de autorización por taller; el excedente es saldo a favor | Nada |

La contadora confirmó las respuestas el 2026-12-18. Queda abierto un caso de C1-D03: aplicar un anticipo del dueño a
una factura de la aseguradora, o al revés, se valida con la contadora caso por caso.

### 6.4 Requieren validación normativa

| # | Cuestión | Decisión | Bloquea |
|---|---|---|---|
| N-1 | Numeración al cambiar de timbrado en el mismo establecimiento y punto | D-02 | INT-02 definitiva |
| N-2 | Datos del emisor que deben constar y conservarse en factura y nota de crédito | Respondida por la contadora el 2026-12-15 (historial 2.160) | Nada |
| N-3 | Plazo de conservación de documentos y adjuntos fiscales (G10) | Respondida el 2026-12-18 (historial 2.190): 5 años, la respuesta de G10 de la contadora (2026-11-24, historial 2.83), que el asesor legal mantuvo (2.142) | Nada: el borrado físico de adjuntos de FAC-03 espera su diseño |
| N-4 | Requisitos y calendario de SIFEN para el taller | — | Proyecto futuro |

### 6.5 Fuera de alcance (proyectos futuros)

* SIFEN y emisión electrónica.
* Emisión de notas de crédito fiscales desde el sistema.
* Importación de extractos bancarios y conciliación automática.
* Aplicación automática de saldos a favor y anticipos.
* Convenios y tarifas acordadas con las aseguradoras, y repuestos que provee la aseguradora (G7 de la
  [especificación](especificacion-aseguradoras.md)).
* Facturas consolidadas de varias OT para una aseguradora (G8).
* Coaseguro: más de una aseguradora por siniestro (G9).
* Módulos contratados por taller.
* Contabilidad general.

---

## 7. Estado de las tareas

| Fase | Tareas | Estado | Bloqueos |
|---|---|---|---|
| 0 | INT-01 | COMPLETADO el 2026-12-11 (historial 2.148) | — |
| 0 | INT-03 | COMPLETADO el 2026-12-11 (historial 2.149) | — |
| 0 | INT-04 | COMPLETADO el 2026-12-14 (historial 2.150) | — |
| 0 | INT-02 (mitigación) | COMPLETADO el 2026-12-14 (historial 2.151) | — |
| 0 | INT-05 | COMPLETADO el 2026-12-15 (historial 2.158) | — |
| 0 | SEG-01 | COMPLETADO el 2026-12-14: [matriz](matriz-permisos.md) aprobada (D-13, historial 2.152) | — |
| 0 | SEG-02 | COMPLETADO el 2026-12-14 (historial 2.153) | — |
| 0 | SEG-03 | COMPLETADO el 2026-12-14 (historial 2.154) | — |
| 0 | SEG-04 | COMPLETADO el 2026-12-14 ([diseño](diseno-seg-04.md), historial 2.156 y 2.157) | — |
| 1 | FAC-01 | COMPLETADO el 2026-12-15 (historial 2.162) | — |
| 1 | FAC-04 | COMPLETADO el 2026-12-15 (historial 2.161) | — |
| 1 | FAC-05 | COMPLETADO el 2026-12-15 (historial 2.163) | — |
| 1 | FAC-02 | COMPLETADO el 2026-12-15 (historial 2.164) | — |
| 1 | FAC-03 | COMPLETADO el 2026-12-16 (historial 2.165); el borrado físico de adjuntos, a los 5 años (N-3, respondida el 2026-12-18, historial 2.190), espera su diseño | — |
| 1 | FAC-06 | COMPLETADO el 2026-12-16 (historial 2.166) | — |
| 1 | FAC-07 | COMPLETADO el 2026-12-16 (historial 2.167) | — |
| 1 | FAC-08 | COMPLETADO el 2026-12-16 (historial 2.168, [diseño](diseno-fac-08.md)) | — |
| 2A | COB-01 a COB-06 | COMPLETADA el 2026-12-17: [diseño de COB-01 a COB-04](diseno-cob-caja.md) aprobado el 2026-12-16; COB-01 COMPLETADO el 2026-12-16 (historial 2.170); COB-02 a COB-04 COMPLETADO el 2026-12-16 (historial 2.171); [diseño de COB-05 y COB-06](diseno-cob-cobranza.md) aprobado el 2026-12-17 (historial 2.172); COB-05 COMPLETADO el 2026-12-17 (historial 2.173); COB-06 COMPLETADO el 2026-12-17 (historial 2.174) | — (Fase 1, D-07a a D-07d y D-16 resueltas el 2026-12-16) |
| 2B | COB-07 a COB-09 | COMPLETA el 2026-12-22: [diseño](diseno-cob-saldos.md) aprobado el 2026-12-21 (historial 2.201), en dos entregas: COB-07 y COB-09 COMPLETADO el 2026-12-22 (historial 2.202); COB-08 COMPLETADO el 2026-12-22 (historial 2.203 y 2.204) | Sin bloqueo: C-1 y C-2 validadas el 2026-12-18 (historial 2.189) |
| 3 | CON-01 a CON-05 | COMPLETA el 2026-12-21, sin el excedente de CON-03 (Fase 2B): [diseño de CON-01](diseno-con-01.md) aprobado el 2026-12-18 (historial 2.187); CON-01 COMPLETADO el 2026-12-18 (historial 2.188); [diseño de CON-02](diseno-con-02.md) aprobado el 2026-12-18 (historial 2.191), en dos entregas (CON-02a y CON-02b); CON-02a COMPLETADO el 2026-12-18 (historial 2.192); CON-02b COMPLETADO el 2026-12-18 (historial 2.194); [diseño de CON-03](diseno-con-03.md) aprobado el 2026-12-19 (historial 2.195), sin el excedente (Fase 2B); CON-03 COMPLETADO el 2026-12-19 (historial 2.196); [diseño de CON-04](diseno-con-04.md) aprobado el 2026-12-20 (historial 2.197); CON-04 COMPLETADO el 2026-12-21 (historial 2.198); [diseño de CON-05](diseno-con-05.md) aprobado el 2026-12-21 (historial 2.199); CON-05 COMPLETADO el 2026-12-21 (historial 2.200) | — (C-3 y C-4 validadas el 2026-12-18, historial 2.189) |
| 4 | SIN-01 a SIN-05 | COMPLETA el 2026-12-18: [diseño de SIN-01](diseno-sin-01.md) aprobado el 2026-12-17 (historial 2.176); SIN-01 COMPLETADO el 2026-12-17 (historial 2.177); [diseño de SIN-02](diseno-sin-02.md) aprobado el 2026-12-17 (historial 2.178); SIN-02 COMPLETADO el 2026-12-17 (historial 2.179); [diseño de SIN-03](diseno-sin-03.md) aprobado el 2026-12-17 (historial 2.180); SIN-03 COMPLETADO el 2026-12-17 (historial 2.181); [diseño de SIN-04](diseno-sin-04.md) aprobado el 2026-12-18 (historial 2.182); SIN-04 COMPLETADO el 2026-12-18 (historial 2.183); [diseño de SIN-05](diseno-sin-05.md) aprobado el 2026-12-18 (historial 2.184); SIN-05 COMPLETADO el 2026-12-18 (historial 2.185 y 2.186) | — (Fase 0 completa el 2026-12-15) |
| 5 | ASE-01 a ASE-03 | COMPLETA el 2026-12-23 | — (Fases 2A y 3 y SIN-01 completas; la Fase 3, el 2026-12-21); [diseño](diseno-ase.md) aprobado el 2026-12-22 (historial 2.205); ASE-01 y ASE-02 completadas el 2026-12-22 (2.206); ASE-03, el 2026-12-23 (2.207) |
| 6 | VAL-01 a VAL-07 | PENDIENTE | — (Fases 0 a 5 completas; la Fase 5, el 2026-12-23); [diseño](diseno-val.md) aprobado el 2026-12-23 (historial 2.208); VAL-03 y VAL-04 COMPLETADO el 2026-12-23 (historial 2.209); VAL-05 COMPLETADO el 2026-12-23 (historial 2.210; corrida en el servidor sin hallazgos, 2.211) |

---

## 8. Cambios entre versiones

**Versión 1 (2026-12-11):** auditoría, matriz, arquitectura, Fases 0 a 6 y decisiones D-01 a D-14.

**Versión 2 (2026-12-11, aprobada):**

* R-1 se resuelve solo en la Fase 0 (INT-01); la Fase 4 solo comprueba que no se reintroduzca (SIN-05). Nota del
  2026-12-18: el escenario de concurrencia de SIN-05 encontró una carrera de R-1 que INT-01 no cubría, y se corrigió en
  SIN-05 por decisión del usuario (historial 2.185).
* Hallazgos separados en defectos, brechas de seguridad, riesgos, mejoras y validaciones externas. R-6 aclarado: los
  permisos ya son distintos; el problema es su asignación y la falta de controles adicionales.
* Tareas nuevas SEG-01 a SEG-04; la Fase 0 pasa a ser "Integridad y seguridad".
* INT-02 dividida en una mitigación sin dependencias y una regla definitiva que espera N-1.
* Caja rediseñada: caja o puesto con usuarios autorizados, sesión que no pertenece a un solo usuario, una sesión abierta
  por caja; operaciones en efectivo, otros medios y no monetarias; pagos en efectivo a proveedores como egresos.
* Fase 2 dividida en 2A y 2B; saldo a favor, aplicación y devolución como operaciones distintas y sin automatismos; el
  anticipo puede tener consecuencias fiscales (C-1).
* FAC-04 (almacenamiento seguro común) como tarea propia; FAC-01 identifica los documentos sin copia en lugar de
  completarlos; umbrales del timbrado configurables.
* Decisiones reorganizadas en aprobadas, pendientes, contables, normativas y futuras; nuevas D-01b, D-06b, D-07a a
  D-07d, D-15 y D-16.
* Principio nuevo: separar lo disponible para el taller de los permisos de cada usuario.
