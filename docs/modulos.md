# Módulos

Fuente de verdad del estado de cada módulo y de su detalle (objetivo, reglas, dependencias y tests). Verificado el
2026-11-01 contra `main`: rutas, código y tests. El estado por fase y entrega está en el [roadmap](roadmap.md).

## Criterio

| Estado | Significa |
|---|---|
| **COMPLETADO** | Código y rutas presentes, con tests propios que pasan en la suite (488 en verde). Tiene pantallas en el frontend |
| **EN DESARROLLO** | Parte implementada y parte pendiente |
| **PENDIENTE** | Sin código |
| **PENDIENTE DE VERIFICACIÓN** | No se pudo comprobar con certeza |

El sistema está publicado desde el 2026-12-01 y atiende al taller piloto desde el 2026-12-04, con la Fase D completa
([roadmap](roadmap.md#producción-fases-a-a-d)). Para el frontend solo se comprobó que existe
la pantalla del módulo y que su suite pasa, no cada flujo.

## Módulos

| Módulo | Fase | Estado | Reglas | Detalle |
|---|---|---|---|---|
| Autenticación | Base | COMPLETADO | `backend/CLAUDE.md` | [Administración](#administración-del-sistema) |
| Usuarios, roles y permisos | Base | COMPLETADO | 6.20 | [Administración](#administración-del-sistema) |
| Clientes | Base, M1 | COMPLETADO | 6.1 | [Taller](#módulos-del-taller) |
| Vehículos y su catálogo | Base | COMPLETADO | 6.1 | [Taller](#módulos-del-taller) |
| Mecánicos | Base | COMPLETADO | 6.1, 6.8 | [Taller](#módulos-del-taller) |
| Recepción y checklist | Base | COMPLETADO | 6.2 | [Taller](#módulos-del-taller) |
| Diagnóstico y su catálogo | Base | COMPLETADO | 6.3 | [Taller](#módulos-del-taller) |
| Presupuestos | Base | COMPLETADO | 6.4 | [Taller](#módulos-del-taller) |
| Órdenes de trabajo | Base | COMPLETADO | 6.5 | [Taller](#módulos-del-taller) |
| Catálogo de repuestos y proveedores | FASE 10 | COMPLETADO | 6.6 | [Inventario y compras](#inventario-y-compras) |
| Inventario | FASE 11 | COMPLETADO | 6.6 | [Inventario y compras](#inventario-y-compras) |
| Repuestos en la OT | FASE 12 | COMPLETADO | 6.7 | [Inventario y compras](#inventario-y-compras) |
| Compras | FASE 21 | COMPLETADO | 6.15 | [Inventario y compras](#inventario-y-compras) |
| Pagos a proveedores | FASE 22 | COMPLETADO | 6.16 | [Inventario y compras](#inventario-y-compras) |
| Servicios y mano de obra | FASE 13 | COMPLETADO | 6.8 | [Facturación y cobros](#facturación-y-cobros) |
| Cierre económico | FASE 14 | COMPLETADO | 6.9 | [Facturación y cobros](#facturación-y-cobros) |
| Facturación | FASE 15 | COMPLETADO | 6.10 | [Facturación y cobros](#facturación-y-cobros) |
| Pagos | FASE 16 | COMPLETADO | 6.11 | [Facturación y cobros](#facturación-y-cobros) |
| Caja | FCS Fase 2A (COB-01 a COB-04) | COMPLETADO | 6.41 | [Facturación y cobros](#facturación-y-cobros) |
| Saldos a favor y anticipos | FCS Fase 2B (COB-07 a COB-09) | COMPLETADO | 6.53 y 6.54 | [Facturación y cobros](#facturación-y-cobros) |
| Conciliación financiera | FCS Fase 3 (CON-01 a CON-05) | COMPLETADO (el excedente de CON-03 llegó con COB-07) | 6.48 a 6.52 | [Facturación y cobros](#facturación-y-cobros) |
| Entrega del vehículo | FASE 17 | COMPLETADO | 6.12 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Historial del vehículo | FASE 18 | COMPLETADO | 6.13 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Mantenimiento preventivo | FASE 19 | COMPLETADO | 6.13 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Reportes y dashboard | FASE 20 | COMPLETADO | 6.14 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Notificaciones por email | FASE 23 | COMPLETADO | 6.17 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Exportación y comprobantes | FASE 24 | COMPLETADO | 6.18 | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Auditoría | FASE 25 | COMPLETADO | 6.19 | [Administración](#administración-del-sistema) |
| Autorización adicional | FCS Fase 0 (SEG-04) | COMPLETADO | 6.40 | [Administración](#administración-del-sistema) |
| Preferencias y logo | Extra | COMPLETADO | 6.21 | [Administración](#administración-del-sistema) |
| Configuración del taller | T1 | COMPLETADO | 6.32 | [Infraestructura SaaS](#infraestructura-saas) |
| **Aseguradoras y siniestros** | M1–M12, P10 | **COMPLETADO** | 6.22–6.31, 6.33, 6.39 | [Aseguradoras](#aseguradoras-y-siniestros) |
| **Infraestructura SaaS** | T0–T5, P8 y Fase D | **COMPLETADO** | Especificación §3 | [Infraestructura SaaS](#infraestructura-saas) |
| Notificaciones por WhatsApp | Sin fase | PENDIENTE | — | [Postventa y reportes](#postventa-reportes-y-avisos) |
| Fotos y firmas privadas | Tarea P8 | COMPLETADO | 6.2, 6.3, 6.12, deuda #15 | [Infraestructura SaaS](#infraestructura-saas) |

## Módulos del taller

Flujo central, desde el cliente hasta la orden de trabajo. Las reglas vigentes están en [`reglas-de-negocio.md`](reglas-de-negocio.md), y la historia en el
[historial](historial.md). Todos están **COMPLETADOS** según el
[criterio](#criterio); sus tests pasan en la suite del 2026-11-01.

### Clientes

| Campo | Detalle |
|---|---|
| Objetivo | Registrar personas y empresas |
| Implementado | ABM, tipo `person`/`company`, `display_name`, búsquedas por razón social, baja bloqueada si está en uso, dígito verificador del RUC (V10) |
| Pendiente | — |
| Reglas | `reglas-de-negocio.md` 6.1 |
| Depende de | Nada. De él dependen vehículos, recepciones, facturas y aseguradoras |
| Tests | `ClientKind` 9, `ClientRuc` 5, `ClientVehicle` 7, `Client` 5, `InUseDeletion` 5 |

### Vehículos y su catálogo

| Campo | Detalle |
|---|---|
| Objetivo | Registrar vehículos, marcas y modelos |
| Implementado | Vehículos, también anidados por cliente; placa o chasis; marcas y modelos; bajas bloqueadas si están en uso |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.1 |
| Depende de | Clientes |
| Tests | `Vehicle` 5, `BrandAndVehicleModel` 8 |

### Mecánicos

| Campo | Detalle |
|---|---|
| Objetivo | Ficha del mecánico, vinculada a su usuario |
| Implementado | ABM con costo por hora y comisión; baja bloqueada si tiene OT, asignaciones o diagnósticos |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.1 y 6.8 |
| Depende de | Usuarios |
| Tests | `Mechanic` 5, `DeletedMechanic` 1 |

### Recepción y checklist

| Campo | Detalle |
|---|---|
| Objetivo | Registrar el ingreso del vehículo |
| Implementado | Categorías de servicio, checklist generado, fotos, estado derivado del flujo, cancelación con motivo |
| Pendiente | — (las fotos son privadas desde P8, paso 2; historial 2.106) |
| Reglas | `reglas-de-negocio.md` 6.2 |
| Depende de | Clientes, vehículos |
| Tests | `Reception` 18, `ReceptionStatus` 9, `CheckListItem` 3 |

### Diagnóstico y su catálogo

| Campo | Detalle |
|---|---|
| Objetivo | Registrar la revisión técnica |
| Implementado | Diagnóstico con ítems y fotos; catálogo reutilizable, del que sale siempre cada ítem |
| Pendiente | — (las fotos son privadas desde P8, paso 2; historial 2.106) |
| Reglas | `reglas-de-negocio.md` 6.3 |
| Depende de | Recepción, mecánicos |
| Tests | `Diagnostic` 14, `DiagnosticItemTemplate` 7 |
| Observaciones | Fotos con permisos `diagnostic-item-photos.*` |

### Presupuestos

| Campo | Detalle |
|---|---|
| Objetivo | Cotizar y registrar la respuesta del cliente |
| Implementado | Estados, ítems, IVA, PDF, respuesta inmutable del cliente, responsable por línea, re-aceptación, complementarios con su presupuesto inicial, daño del diagnóstico y envío a la aseguradora (SIN-01) |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.4, 6.26 y 6.44 |
| Depende de | Recepción, diagnóstico, servicios, repuestos |
| Tests | `BudgetSupplement` 9, `BudgetLifecycle` 8, `BudgetClientAcceptance` 6, `BudgetAmountRange` 5, `BudgetItemResponsibility` 4, `BudgetSend` 3, `BudgetItemPermission` 1 |
| Observaciones | El presupuesto no guarda la tasa de IVA: el PDF la deduce de sus importes (`Budget::taxRate`) |

### Órdenes de trabajo

| Campo | Detalle |
|---|---|
| Objetivo | Ejecutar lo aprobado |
| Implementado | Creación desde el presupuesto, estados, ítems, responsable, bloqueo por autorización en siniestros |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.5 |
| Depende de | Presupuestos, mecánicos. De ella dependen repuestos, cierre, facturación y mantenimiento |
| Tests | `WorkOrderLifecycle` 9, `ClosingIntegrity` 2 |
| Observaciones | La OT entregada sigue `completed`: no hay estado de entrega |

Además, `DocumentSequence` (6 tests) cubre los códigos internos que usan estos módulos.

## Inventario y compras

Todos **COMPLETADOS** según el [criterio](#criterio). Historia y diseño original en el
[historial](historial.md).

### Catálogo de repuestos y proveedores (FASE 10)

| Campo | Detalle |
|---|---|
| Objetivo | Catálogo de repuestos, categorías y proveedores |
| Implementado | Repuestos con código y SKU, categorías, proveedores y vínculo repuesto–proveedor con `last_cost` |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.6 |
| Depende de | Nada. De él dependen inventario, compras y presupuestos |
| Tests | `Part` 12, `PartSupplier` 7, `Supplier` 4, `PartCategory` 3, `TextValidation` 4 |

### Inventario (FASE 11)

| Campo | Detalle |
|---|---|
| Objetivo | Controlar stock y costo |
| Implementado | Un depósito, stock con reservas, movimientos inmutables, costo promedio ponderado, ajustes por conteo |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.6 |
| Depende de | Catálogo de repuestos |
| Tests | `InventoryEntry` 9, `InventoryExitAndAdjustment` 8, `InventoryQuery` 8 |
| Observaciones | `part_stocks` solo cambia por `InventoryService::applyMovement()` |

### Repuestos en la OT (FASE 12)

| Campo | Detalle |
|---|---|
| Objetivo | Reservar y consumir repuestos en la ejecución |
| Implementado | Reserva, consumo, devolución, extras con aprobación registrada del cliente |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.7 |
| Depende de | OT, inventario |
| Tests | `ExtraPartApproval` 12, `WorkOrderPartFlow` 9, `WorkOrderPartOperations` 8 |

### Compras (FASE 21)

| Campo | Detalle |
|---|---|
| Objetivo | Registrar facturas de proveedores e ingresar stock |
| Implementado | Borrador, recepción, anulación, IVA por línea y actualización de `last_cost` |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.15 |
| Depende de | Proveedores, inventario |
| Tests | `Purchase` 8 |

### Pagos a proveedores (FASE 22)

| Campo | Detalle |
|---|---|
| Objetivo | Registrar egresos y cuentas por pagar |
| Implementado | Pagos parciales, anulación, resumen de egresos, cuentas por pagar |
| Pendiente | Fuera de alcance: retenciones, notas de crédito del proveedor, anticipos y moneda extranjera |
| Reglas | `reglas-de-negocio.md` 6.16 |
| Depende de | Compras |
| Tests | `SupplierPayment` 8 |

## Facturación y cobros

Todos **COMPLETADOS** según el [criterio](#criterio), salvo la caja (**EN DESARROLLO**). Historia en
[historial](historial.md).

### Servicios y mano de obra (FASE 13)

| Campo | Detalle |
|---|---|
| Objetivo | Catálogo de servicios y reparto del trabajo entre mecánicos |
| Implementado | Catálogo, asignación por porcentaje, horas reales opcionales y comisiones |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.8 |
| Depende de | Mecánicos, OT |
| Tests | `ServiceCatalog` 8, `LaborTime` 6, `WorkOrderCommission` 9 |
| Observaciones | Sin horas, el costo de mano de obra es `null`, nunca cero |

### Cierre económico (FASE 14)

| Campo | Detalle |
|---|---|
| Objetivo | Congelar venta, costos y margen al completar la OT |
| Implementado | `WorkOrderClosing` inmutable, comisiones congeladas y liquidación por período |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.9 |
| Depende de | OT, repuestos en la OT, servicios |
| Tests | `WorkOrderClosing` 7, `ClosingIntegrity` 2 |

### Facturación (FASE 15)

| Campo | Detalle |
|---|---|
| Objetivo | Emitir facturas con timbrado |
| Implementado | Timbrados, numeración, IVA con precios incluidos, contado o crédito, anulación solo en el mes de emisión (V19), PDF sin valor fiscal, notas de crédito registradas, datos de contacto del cliente con aviso de los que faltan (V10) y establecimientos con dirección propia en la factura (FAC-08, historial 2.168) |
| Pendiente | SIFEN y emisión de notas de crédito: fuera de alcance. `FinancialLedgerQuery` (FAC-07, historial 2.167) se muestra en el estado de cuenta del cliente (COB-05, historial 2.173) |
| Reglas | `reglas-de-negocio.md` 6.10 y 6.28 |
| Depende de | Cierre económico, clientes |
| Tests | `InvoiceDraft` 7, `InvoiceIssue` 10, `CreditNote` 8, `WorkOrderSaleBreakdown` 1, `FinancialLedgerQuery` 4 |
| Observaciones | Pasado el mes de emisión, una factura se corrige con una nota de crédito registrada (historial 2.88) |

### Pagos (FASE 16)

| Campo | Detalle |
|---|---|
| Objetivo | Registrar cobros |
| Implementado | Pagos parciales, medios de pago, vuelto, recibo para crédito, anulación y resumen de caja |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.11 |
| Depende de | Facturación |
| Tests | `Payment` 15 |
| Observaciones | Las retenciones de IVA y renta (M12, 6.33) cuentan como un pago: descuentan el saldo de la factura. Ver [aseguradoras](#aseguradoras-y-siniestros) |

### Caja (FCS Fase 2A, COB-01 a COB-04)

| Campo | Detalle |
|---|---|
| Objetivo | Caja por puesto: sesiones, operaciones en efectivo y otros medios, y cierre con arqueo ([diseño](diseno-cob-caja.md)) |
| Implementado | COB-01 (2026-12-16, historial 2.170): cajas con nombre, estado y usuarios autorizados; pantalla `/cash-registers`. COB-02 a COB-04 (2026-12-16, historial 2.171): sesiones con fondo inicial, cobros y pagos a proveedores vinculados a la sesión (selector de caja), movimientos manuales, ajuste para exigir caja en efectivo y cierre con arqueo (esperado, contado, diferencia justificada y aprobación por SEG-04); pantalla `/cash-sessions`. COB-05 (2026-12-17, historial 2.173): estado de cuenta del cliente (`GET clients/{id}/statement`, CSV y PDF) con resumen y facturas pendientes a hoy; tarjeta en la ficha del cliente. COB-06 (2026-12-17, historial 2.174): gestiones de cobranza con canal, resultado, promesa (estado derivado de pagos y retenciones), seguimiento con responsable y recordatorio en la bandeja; tarjeta en la ficha del cliente y pantalla `/collections` |
| Pendiente | — (la cobranza por aseguradora, ASE-02, reutiliza las gestiones de COB-06 desde el 2026-12-22, historial 2.206; ver [aseguradoras](#aseguradoras-y-siniestros)) |
| Reglas | `reglas-de-negocio.md` 6.41 a 6.43 |
| Depende de | Pagos, pagos a proveedores, autorización adicional (SEG-04); el estado de cuenta, de `FinancialLedgerQuery` (FAC-07) y del reporte de cuentas por cobrar |
| Tests | `CashRegister` 6, `CashSession` 8, `CashOperations` 4, `ClientStatement` 6, `CollectionAction` 9; escenarios `apertura` y `cierre` de `billing_concurrency.php` |

### Saldos a favor y anticipos (FCS Fase 2B, COB-07 a COB-09)

| Campo | Detalle |
|---|---|
| Objetivo | Lo que el taller le debe al cliente: nace de una nota de crédito sobre lo cobrado o del remanente de un lote, y se aplica a otra factura o se devuelve; y los anticipos, con su factura de anticipo y la factura final por la diferencia ([diseño](diseno-cob-saldos.md)) |
| Implementado | COB-07 y COB-09 (2026-12-22, historial 2.202): saldos a favor `SAF-` (nota de crédito que supera el saldo de la factura, sin anular el pago; remanente de un lote de pago, con una factura o ninguna), aplicación `APL-` a una factura del mismo cliente, devolución `DEV-` en efectivo (siempre con caja), transferencia o cheque, con comprobante para la firma y la política `client_refund` (SEG-04), baja administrativa del disponible (`client_credit_cancel`), anulación de aplicaciones y devoluciones, `balance()` con lo aplicado y lo generado, y el disponible en el estado de cuenta; pantallas `/client-credits` (lista con antigüedad y detalle), saldos a favor en la factura, el lote y la caja, y aviso del excedente al registrar la nota. COB-08 (2026-12-22, historial 2.204): factura de anticipo (`kind = advance`) desde la OT para el dueño o un responsable del siniestro, línea de descuento obligatoria en la factura final (también desde el reparto) por el anticipo emitido menos sus notas, límite por tasa de IVA, anticipo descontado bloqueado para notas y anulación, saldo a favor de un anticipo atado a su OT y la entrega frenada por un anticipo de contado con saldo; tarjeta "Anticipos" en la OT, línea de descuento y aviso en el detalle de la factura y pantalla `/advance-invoices` (pendientes con antigüedad y descontados) |
| Pendiente | Nada de la fase. Fuera de alcance (diseño, sección 10): aplicación automática, pasar un anticipo entre dueño y aseguradora y alertas por antigüedad |
| Reglas | `reglas-de-negocio.md` 6.53 y 6.54 (y 6.28, 6.40 y 6.50) |
| Depende de | Facturación, notas de crédito, lotes de pago, caja (COB-03) y autorización adicional (SEG-04) |
| Tests | `ClientCredit` 8; `PaymentBatch` 13 (con el remanente); `AdvanceInvoice` 5 y `AdvanceAllocation` 1; escenarios `saldo` y `anticipo` de `billing_concurrency.php` |

### Conciliación financiera (FCS Fase 3, CON-01 a CON-05)

| Campo | Detalle |
|---|---|
| Objetivo | Confirmar acreditaciones y registrar comisiones, diferencias y pagos en lote ([plan](plan-facturacion-cobros-siniestros.md), Fase 3) |
| Implementado | CON-01 (2026-12-18, historial 2.188, [diseño](diseno-con-01.md)): cuentas bancarias del taller con nombre, banco, tipo, número, titular, estado y notas; banco y número únicos; pantalla `/bank-accounts`. CON-02a (2026-12-18, historial 2.192, [diseño](diseno-con-02.md)): acreditación de los cobros por transferencia y cheque (confirmar con cuenta, fecha, importe y gastos; rechazar; anular), diferencia con aprobación (`settlement_difference`, SEG-04), cobro acreditado sin anulación (`PAYMENT_SETTLED`); pantalla `/payment-settlements` y estado de acreditación en la factura y el cobro. CON-02b (2026-12-18, historial 2.194): procesadoras de tarjeta (pantalla `/card-processors`) y liquidaciones de tarjeta con una línea por cobro (comisión con IVA incluido y retenciones de IVA e IRE), totales y vista previa del backend, diferencia con la misma aprobación, factura-liquidación adjunta y anulación de la liquidación entera; pestaña "Liquidaciones de tarjeta" en `/payment-settlements`. CON-03 (2026-12-19, historial 2.196, [diseño](diseno-con-03.md)): lotes de pago `LOT-` de un pagador sobre 2 a 100 facturas, con sus retenciones, imputados enteros a las facturas (sin excedente hasta la Fase 2B), vista previa del backend, anulación del lote entero (`payment_batch_cancel`, SEG-04) y una acreditación por lote; pantallas `/payment-batches` (lista, registro y detalle) y la fila del lote en Pendientes de `/payment-settlements`. CON-04 (2026-12-21, historial 2.198, [diseño](diseno-con-04.md)): conciliación manual contra el extracto por cuenta y período, que se abre, se puntea (con arrastre de lo no conciliado y la fecha en el extracto), anota las partidas del extracto sin registro, adjunta el extracto y se cierra con sus totales; anulación solo del administrador; una acreditación, liquidación o acreditación de lote conciliada no se anula (`SETTLEMENT_RECONCILED`); pantallas `/bank-reconciliations` (historial y detalle) y "Conciliado" en las acreditaciones. CON-05 (2026-12-21, historial 2.200, [diseño](diseno-con-05.md)): tres reportes de solo lectura (`reports.settlements`): pendientes a hoy (sin acreditar por antigüedad, en aprobación, rechazadas a anular, acreditado sin conciliar por cuenta y partidas del extracto sin registro), comisiones, retenciones y gastos bancarios del período, y diferencias del período con quién las aprobó; pestaña "Acreditaciones" en `/reports`, con CSV y PDF, y "Ver reporte" en las acreditaciones y las conciliaciones |
| Pendiente | — (el excedente de una transferencia como saldo a favor llegó con COB-07 el 2026-12-22, historial 2.202) |
| Reglas | `reglas-de-negocio.md` 6.48 a 6.52 |
| Depende de | Caja (Fase 2A) y autorización adicional (SEG-04) |
| Tests | `BankAccount` 7, `PaymentBatch` 13, `BankReconciliation` 13, `SettlementReport` 8; escenarios `acreditacion`, `liquidacion`, `lote` y `conciliacion` de `billing_concurrency.php` |

## Postventa, reportes y avisos

**COMPLETADOS** según el [criterio](#criterio), salvo WhatsApp. Historia en
[historial](historial.md).

### Entrega del vehículo (FASE 17)

| Campo | Detalle |
|---|---|
| Objetivo | Registrar la entrega con conformidad |
| Implementado | Comprobante, kilometraje, firma, anulación, controles de factura y deducible |
| Pendiente | — (la firma es privada desde P8, paso 1; historial 2.106) |
| Reglas | `reglas-de-negocio.md` 6.12 y 6.29 |
| Depende de | OT, facturación, pagos, siniestros |
| Tests | `VehicleDelivery` 14 |

### Historial del vehículo (FASE 18)

| Campo | Detalle |
|---|---|
| Objetivo | Consultar la vida del vehículo |
| Implementado | Resumen, visitas, repuestos, kilometraje; costos solo con permiso |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.13 |
| Depende de | Recepción, OT, facturación, entrega |
| Tests | `VehicleHistory` 6 |

### Mantenimiento preventivo (FASE 19)

| Campo | Detalle |
|---|---|
| Objetivo | Anticipar mantenimientos |
| Implementado | Planes por km y días, registro automático desde la OT, km estimado y alertas |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.13 |
| Depende de | Servicios, OT, vehículos |
| Tests | `Maintenance` 7 |

### Reportes y dashboard (FASE 20)

| Campo | Detalle |
|---|---|
| Objetivo | Dar visibilidad del negocio |
| Implementado | Ventas, presupuestos, rentabilidad, productividad, inventario, clientes, cuentas por cobrar, siniestros, aseguradoras (ASE-03), documentos sin copia del emisor y acreditaciones (pendientes, comisiones y diferencias, CON-05); dashboard por permisos |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.14, 6.30, 6.52 y 6.56 |
| Depende de | Casi todos los módulos, solo lectura |
| Tests | `Report` 9, `ReportExport` 3, `InsurerReports` 4, `SettlementReport` 8, `InsurerReport` 5, `ClaimReportsBatch` 4 |

### Notificaciones por email (FASE 23)

| Campo | Detalle |
|---|---|
| Objetivo | Avisar a clientes y al personal |
| Implementado | Avisos por email con registro y reenvío, bandeja interna, recordatorios diarios |
| Pendiente | Nada conocido. Los avisos de cobro a la aseguradora son de M11 (reglas 6.39) |
| Reglas | `reglas-de-negocio.md` 6.17 y 6.39 |
| Depende de | Presupuestos, recepción, facturación, mantenimiento |
| Tests | `ClientNotification` 6, `InternalNotification` 4, `NotificationReminder` 7, `InsurerNotification` 4 |
| Observaciones | Requiere `queue:work` y `schedule:run`. Envío real sin verificar |

### Exportación y comprobantes (FASE 24)

| Campo | Detalle |
|---|---|
| Objetivo | Descargar reportes y documentos |
| Implementado | PDF de presupuesto, factura, recibo y entrega; reportes en CSV y PDF |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.18 |
| Depende de | Reportes y documentos |
| Tests | `DocumentPdf` 5, `ReportExport` 3 |

### Notificaciones por WhatsApp

| Campo | Detalle |
|---|---|
| Objetivo | Sumar WhatsApp como canal |
| Estado | **PENDIENTE**, sin diseño ni fase asignada |
| Implementado | Nada. `NotificationChannel` solo tiene `MAIL`; `ClientDecisionChannel::WHATSAPP` solo registra por dónde respondió el cliente |

## Administración del sistema

Todos **COMPLETADOS** según el [criterio](#criterio).

### Autenticación

| Campo | Detalle |
|---|---|
| Objetivo | Identificar a cada usuario |
| Implementado | Login y logout con tokens Sanctum, `GET /me` con permisos y preferencias. Límite de intentos fallidos del login por taller y `limit_req` de Nginx (C5, 2026-12-02, historial 2.117; reglas 6.34) |
| Pendiente | Nada conocido |
| Reglas | `backend/CLAUDE.md` (arquitectura) |
| Tests | `Login` 9, `LoginThrottle` 5 y `LoginThrottleTenants` 1 (en `Tenancy`) |
| Observaciones | Los tokens no expiran |

### Usuarios, roles y permisos

| Campo | Detalle |
|---|---|
| Objetivo | Controlar quién puede hacer qué |
| Implementado | ABM de usuarios y roles, seis roles del taller, permisos por operación |
| Pendiente | Nada conocido |
| Reglas | `backend/CLAUDE.md` (roles) y `reglas-de-negocio.md` 6.20 |
| Tests | `UserManagement` 5, `RoleAndPermissionManagement` 7, `WorkshopRoles` 9, `PermissionsGroupedByModule` 2 |
| Observaciones | Probar los permisos con un rol propio, porque el administrador pasa todo |

### Auditoría (FASE 25)

| Campo | Detalle |
|---|---|
| Objetivo | Registrar quién cambió qué y cuándo |
| Implementado | Trait `Auditable`, eventos propios, consulta para el administrador; historial de cada factura para el administrador y el cajero (FAC-06, historial 2.166) |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.19 |
| Depende de | Todos los modelos con datos sensibles |
| Tests | `AuditLog` 6, `CancellationTrace` 2, `InvoiceHistory` 6 |
| Observaciones | Las actualizaciones masivas por query builder no se auditan |

### Autorización adicional (SEG-04)

| Campo | Detalle |
|---|---|
| Objetivo | Que una anulación sensible la apruebe otro usuario |
| Implementado | Política por operación (`none` o `second_user`, con umbrales opcionales de monto y antigüedad) para anular factura, pago, nota de crédito y retención; solicitudes pendientes, bandeja para aprobar o rechazar, retiro por el solicitante y avisos internos |
| Pendiente | — (todo el catálogo se configura desde COB-07: el cierre de caja con diferencia llegó con COB-04, la devolución de dinero y la baja de un saldo a favor con COB-07) |
| Reglas | `reglas-de-negocio.md` 6.40 |
| Depende de | Facturación, pagos, notificaciones internas |
| Tests | `OperationApproval` 12 |
| Observaciones | Todas las operaciones arrancan en `none`; `second_user` exige al menos dos usuarios que puedan aprobar (historial 2.156 y 2.157) |

### Preferencias y logo

| Campo | Detalle |
|---|---|
| Objetivo | Personalizar el tema y la identidad |
| Implementado | Preferencias por usuario, logo con versión negra, favicon |
| Pendiente | Nada conocido |
| Reglas | `reglas-de-negocio.md` 6.21 |
| Tests | `UserPreference` 7, `SystemLogo` 11, `SystemFavicon` 5 |

### Transversales

| Tema | Tests |
|---|---|
| Respuesta siempre en JSON y CORS | `JsonResponse` 3, `Cors` 3 |
| Datos de ejemplo | `DatabaseSeeder` 1 |
| Catálogo inicial y demo por taller (reglas 6.35) | `CatalogSeeder` 6, `SeedTenantsCommand` 6 |
| Zona horaria | `Timezone` 3 |

## Aseguradoras y siniestros

**Estado: COMPLETADO**, en el servidor desde el 2026-12-07 (historial 2.137). Reparaciones pagadas por una aseguradora: siniestros, autorizaciones, reparto del costo y facturación por
responsable.

| Dato | Referencia |
|---|---|
| Diseño y validaciones | [`especificacion-aseguradoras.md`](especificacion-aseguradoras.md), versión 4 (cerrada el 2026-12-18, historial 2.190) |
| Reglas vigentes | `reglas-de-negocio.md` 6.22 a 6.31, 6.33, 6.39, 6.44 a 6.47, 6.55 y 6.56 |
| Decisiones | [historial](historial.md), secciones 2.59 a 2.75, 2.83 a 2.89, 2.136 a 2.139 |
| Depende de | Clientes, recepción, presupuestos, OT, facturación, pagos y entrega |

### Estado por entrega

| Entrega | Objetivo | Estado | Reglas | Tests |
|---|---|---|---|---|
| M1 | Tipo de cliente | COMPLETADO | 6.1 | `ClientKind` 9 |
| M2 | Aseguradoras y contactos | COMPLETADO | 6.22 | `Insurer` 7 |
| M3 | Siniestros | COMPLETADO | 6.23 | `Claim` 8 |
| M4 | Documentos privados | COMPLETADO | 6.24 | `ClaimDocument` 12 |
| M5 | Responsable por línea | COMPLETADO | 6.4 | `BudgetItemResponsibility` 4 |
| M6 | Autorizaciones | COMPLETADO | 6.25 | `InsurerAuthorization` 7 |
| M7 | Bloqueo de OT y excepciones | COMPLETADO | 6.26 | `WorkOrderInsurerFlow` 8 |
| M8 | Reparto económico | COMPLETADO | 6.27 | `WorkOrderAllocation` 9, `WorkOrderSaleBreakdown` 1 |
| P10 | Notas de crédito registradas; motivo tipificado, adjuntos y verificación desde FAC-03 (historial 2.165) | COMPLETADO | 6.28 | `CreditNote` 8, `CreditNoteDocument` 12 |
| M9 | Facturas por responsable | COMPLETADO | 6.29 | `AllocationInvoice` 7 |
| M10 | Deducible facturado, modalidad neta | COMPLETADO, **encendido** desde V16 (2026-11-25) | 6.31 | `DeductibleNetMode` 5 |
| M11 | Reportes | COMPLETADO | 6.30 | `InsurerReports` 4 |
| M11 | Avisos de cobro a la aseguradora | COMPLETADO (2026-12-07, V7 reabierta) | 6.39 | `InsurerNotification` 4 |
| M12 | Retenciones de IVA y renta | COMPLETADO | 6.33 | `InvoiceWithholding` 5 |
| SIN-01 | Presupuestos complementarios, envío a la aseguradora y daño del diagnóstico (línea FCS, Fase 4) | COMPLETADO (2026-12-17, historial 2.177) | 6.44 | `BudgetSupplement` 9 |
| SIN-02 | Etapas del siniestro, etapa sugerida y tablero (línea FCS, Fase 4) | COMPLETADO (2026-12-17, historial 2.179) | 6.45 | `ClaimStage` 10 |
| SIN-03 | Vigencia de las autorizaciones, motivo de rechazo por línea y requisitos de las aseguradoras (línea FCS, Fase 4) | COMPLETADO (2026-12-17, historial 2.181) | 6.46 | `InsurerAuthorizationValidity` 4, `InsurerRequirement` 4 |
| SIN-04 | Línea de tiempo del siniestro (línea FCS, Fase 4) | COMPLETADO (2026-12-18, historial 2.183) | 6.47 | `ClaimTimeline` 6 |
| SIN-05 | Regresión de R-1 y concurrencia del reparto: invariantes, comando `claims:check-allocations` y corrección de la confirmación (línea FCS, Fase 4) | COMPLETADO (2026-12-18, historial 2.185 y 2.186) | 6.27 (confirmación del reparto) | `AllocationIntegrity` 5 |
| ASE-01 y ASE-02 | Estado de cuenta por aseguradora (siniestro por factura, antigüedad, plazo de pago y saldo por siniestro; CSV y PDF) y cobranza: gestiones, lotes y estado de cuenta en la ficha de la aseguradora, filtro por destinatario en "Cobranza" y recordatorio con enlace a la aseguradora (línea FCS, Fase 5, [diseño](diseno-ase.md)) | COMPLETADO (2026-12-22, historial 2.206) | 6.55 | `InsurerStatement` 6, `InsurerCollection` 3 |
| ASE-03 | Reporte de aseguradoras: volumen, autorizado y su porcentaje, tiempo de autorización, días de cobro, motivos de rechazo, cuentas por cobrar a hoy y rentabilidad (con `work-orders.view-economics`); pestaña "Aseguradoras" de `/reports` (línea FCS, Fase 5, [diseño](diseno-ase.md)) | COMPLETADO (2026-12-23, historial 2.207) | 6.56 | `InsurerReport` 5 |

El frontend cubre estas entregas (FA0–FA4, M10 y M12): ver la parte 3 del [historial](historial.md#3-frontend).

### Qué falta

Orden y decisiones en el [historial](historial.md), sección 2.83 (respuestas de la contadora del 2026-11-24).

| Pendiente | Qué lo destraba |
|---|---|
| Otros avisos a la aseguradora (presupuesto para autorizar, reparación terminada, estado de cuenta) | Decisión del usuario: descartados por ahora (historial 2.136) |

### Observaciones para continuar

* Las retenciones (M12) las carga el cajero con el importe del comprobante; la renta no tiene sugerencia porque no hay una tasa única: depende de la resolución y del régimen del proveedor (C4, historial 2.143).
* La parte fiscal la respondió una contadora el 2026-11-24. V3, V5 y V13 las cerró el usuario el 2026-12-07 (historial 2.139), y la parte legal de V14 la respondió un asesor legal el 2026-12-11 (2.142): no queda ninguna validación externa abierta.
* Un siniestro con deducible mayor a 0 se factura con la modalidad neta (encendida por defecto) y elegida en el siniestro; sin modalidad, o con el interruptor apagado, no se factura ni se entrega (decisión A).
* El deducible se factura como máximo lo cubierto por la aseguradora en la OT; lo que sobra no se cobra (V16).
* Hay que probar los permisos con cada rol: están repartidos entre recepcionista, jefe de taller y cajero (`backend/CLAUDE.md`, roles).

## Infraestructura SaaS

**Estado: COMPLETADO.** Operar varios talleres, con una base por taller: cada request a `api/*` y cada job usan la
base de su taller (reglas de negocio 6.34). T0 a T5 y P8 están completos, y la primera alta en producción (antes T6),
la Fase D del [roadmap](roadmap.md#producción-fases-a-a-d), terminó el 2026-12-04 con el taller piloto. Los comandos de operación están en el
[runbook](produccion.md#runbook-procedimientos-operativos).

| Dato | Referencia |
|---|---|
| Diseño | [`especificacion-aseguradoras.md`](especificacion-aseguradoras.md), §3 y §9 |
| Decisiones TD1–TD11 y plan | [historial](historial.md), sección 2.80 |
| Paso 1 de T2 | [historial](historial.md), sección 2.90 |
| Paso 2 de T2 | [historial](historial.md), sección 2.93; [reglas de negocio](reglas-de-negocio.md), 6.34 |
| Paso 3 de T2 | [historial](historial.md), sección 2.95; [reglas de negocio](reglas-de-negocio.md), 6.32 y 6.34 |
| Suspensión y baja (P9) | [historial](historial.md), secciones 2.94 y 2.104; [reglas de negocio](reglas-de-negocio.md), 6.34 |
| Paso 4 de T3 | [historial](historial.md), sección 2.96; [reglas de negocio](reglas-de-negocio.md), 6.17, 6.32 y 6.34 |
| Paso 5 de T3 | [historial](historial.md), sección 2.97; [reglas de negocio](reglas-de-negocio.md), 6.17, 6.32 y 6.34 |
| Restauración y runbooks (T5, paso 5) | [historial](historial.md), sección 2.105; [reglas de negocio](reglas-de-negocio.md), 6.34 |
| T4 | [historial](historial.md), sección 2.98; [reglas de negocio](reglas-de-negocio.md), 6.24 y 6.34 |
| Arquitectura de producción (V9a) y primera alta | [historial](historial.md), sección 2.109; [producción](produccion.md#arquitectura-v9a) |
| Validación del subdominio en el alta (deuda #28) | [historial](historial.md), sección 2.110; [reglas de negocio](reglas-de-negocio.md), 6.34 |
| Publicación y respaldo diario (paso 6 del lado del repositorio) | [historial](historial.md), sección 2.113; [producción](produccion.md#publicación), "Publicación", runbook y paso 6 del montaje |
| Catálogo inicial por taller y taller demo (Fase B) | [historial](historial.md), sección 2.116; [reglas de negocio](reglas-de-negocio.md), 6.35; [runbook](produccion.md#runbook-procedimientos-operativos) |

### Estado por entrega

| Entrega | Objetivo | Estado | Observaciones |
|---|---|---|---|
| T0 | Evaluar el paquete | COMPLETADO | Viable. Paso 0 medido el 2026-11-01 y repetido con 4.2.3 y diez talleres el 2026-11-25 (historial 2.80 y 2.90) |
| T1 | Configuración del taller en la base | COMPLETADO | `reglas-de-negocio.md` 6.32. Tests: `WorkshopSettings` 16. Campos vacíos por grupos desde la deuda #24 (2026-11-30, historial 2.112) |
| T2 | Base central e identificación | COMPLETADO | Paso 1 hecho el 2026-11-25: paquete 4.2.3, conexiones `central` y `tenant`, tabla `tenants` y tareas al activar un taller. Paso 2 hecho el 2026-11-25: `IdentifyTenant`, errores `TENANT_*`, conexión por defecto `tenant` en HTTP y comando `tenants:register`. Paso 3 hecho el 2026-11-26: `TenantRuntime::ensureReady()` prepara el taller en el request, en cada job, en el scheduler y en el comando de recordatorios; se borró `ApplyWorkshopSettings`. Tests en `tests/Feature/Tenancy` (30) |
| T3 | Colas, cache, permisos y scheduler | COMPLETADO | Diseño aprobado el 2026-11-26, en dos pasos. Paso 4 hecho el 2026-11-26 (2.96): cola, fallidos y cache en la central; todo job con su taller (`PrepareTenant`: libera con espera, descarta si el taller está suspendido); permisos y configuración limpios al cambiar de taller; recordatorios por taller. Paso 5 hecho el 2026-11-26 (2.97): un job de recordatorios por taller (`SendTenantReminders`), el scheduler con la hora de cada taller una vez por día (se recupera la hora perdida) y el fallo cerrado de TD10 en el código (`ensureReady()` sin taller falla). Tests en `tests/Feature/Tenancy` (45) |
| T4 | Storage por taller | COMPLETADO | Hecho el 2026-11-26 (2.98): driver `tenant_local` (`TenantStorage`) con raíces `tenants/{id}` en el disco público y en el privado (`tenant_private`, antes `claim_documents`), `SwitchTenantStorageTask`, fallo cerrado sin taller y URL pública con el host del taller. No conserva los archivos actuales. Tests en `tests/Feature/Tenancy` (49; 51 corridas en PHPUnit) |
| Tarea P8 | Fotos y firmas a privado | COMPLETADO | Diseño en 3 pasos aprobado el 2026-11-26 (2.106). Paso 1 (firma privada, `GET vehicle-deliveries/{delivery}/signature` con auditoría, y `PrivateImage` en el frontend) y paso 2 (fotos de recepción y de diagnóstico por la API, sin auditoría, y `PhotoGallery` con `usePrivateImage`) hechos el 2026-11-26. Paso 3 hecho el 2026-11-27: `tenants:privatize-files --tenant={id}` mueve los archivos existentes de `public` a `tenant_private` (idempotente; deja la copia pública de lo que ya estaba en privado e informa los faltantes). Resuelve la deuda #15. Tests en `tests/Feature/Tenancy` (109 corridas en PHPUnit) |
| T5 | Ciclo de vida | COMPLETADO | Plan en 5 pasos (2.101). Paso 1 hecho el 2026-11-26 (2.101): `tenants:migrate`. Paso 2 hecho el 2026-11-26 (2.102): las bases de taller ya no tienen las tablas de cola y cache. Paso 3 hecho el 2026-11-26 (2.103): alta completa con `tenants:create` (estado `provisioning`, base, migraciones, roles, administrador inicial y datos de la empresa) y `tenants:discard`. Paso 4 hecho el 2026-11-26 (2.104): `tenants:suspend`, `tenants:reactivate` y `tenants:cancel` (estado `cancelled` final, con `cancelled_at`), descarte de los jobs de un taller dado de baja y pantalla "Taller suspendido" del frontend. Paso 5 hecho el 2026-11-26 (2.105): `tenants:restore` (cambio verificado de `tenants.database`, con las migraciones que falten), `tenants.database_deleted_at` y runbooks de backup, restauración, exportación asistida, borrado a los 5 años y corrección de una baja. Tests en `tests/Feature/Tenancy` al cerrar T5 (102; 104 corridas en PHPUnit; desde P8, paso 2, son 101) |
| Fase D (antes T6) | Primera alta en producción: taller piloto | COMPLETADO | Requiere T1 a T5 y P8 (completas) y el hosting. V9a decidida el 2026-11-30 (2.109): VPS Linux, un subdominio por taller, SPA y API en el mismo host (deuda #22 resuelta). V9b contratada el 2026-11-30 (2.111). Lo del repositorio para el paso 6 del montaje está hecho el 2026-12-01 (2.113): `deploy/` (Nginx, PHP-FPM, Supervisor, cron y `deploy.sh`) y el respaldo diario `tenants:backup`. Pasos 4.1 a 6 del montaje hechos en el servidor el 2026-12-01 (2.114): el sistema está publicado, sin talleres. Desde el 2026-12-02 (2.116) el alta siembra el catálogo inicial (`tenants:seed --catalog` lo resincroniza) y `--demo` crea un taller de prueba con los datos de ejemplo. El 2026-12-02 (2.123) se creó el taller de prueba #1 (`prueba.synctaller.com`) y se probó el antivirus por la aplicación. El 2026-12-03 el respaldo nocturno ya incluyó el taller #1; su dump no se pudo importar con el usuario de la aplicación por las líneas de GTID, y `tenants:backup` vuelca desde entonces con `--set-gtid-purged=OFF` (2.124). Ese mismo día se restauró el taller #1 desde R2 con un respaldo nuevo (2.125). El 2026-12-04 se dio de alta el piloto, taller #2 (`autopora.synctaller.com`, comercial; 2.126), con su primer login ese mismo día. Sin datos ni archivos que migrar |

### Observaciones para continuar

* La línea T no bloquea a la línea de aseguradoras.
* La configuración de T1 se aplica en un solo punto, `TenantRuntime::ensureReady()` (historial 2.95): en el request, en el
  middleware de cada job y en el comando de recordatorios con `--due`, siempre con su taller. Sin taller activo lanza una
  excepción (fallo cerrado, TD10; historial 2.97): un proceso nuevo debe activar el taller antes de prepararlo.
* Todo job es del taller (2.96). Un job nuevo usa el trait `RunsInTenant`, para liberarse si el taller no está disponible y
  descartarse si está suspendido o dado de baja; si deja registro en el taller, implementa `DiscardsForSuspendedTenant`. Un job que no
  sea de ningún taller implementa `NotTenantAware`.
* Las tablas `jobs`, `failed_jobs`, `job_batches`, `cache` y `cache_locks` viven solo en la central: la migración de
  taller `000074` las quita de cada base de taller y no corre sobre la central (T5, paso 2; historial 2.102; deuda #20).

## Fuera de alcance por decisión

Quedaron fuera del MVP en el §10 de la [especificación](especificacion-aseguradoras.md). Hoy los registra el
[plan FCS](plan-facturacion-cobros-siniestros.md): los anticipos son la Fase 2B (COB-07 a COB-09), y la emisión de notas de
crédito y SIFEN, los convenios y tarifas con aseguradoras, el coaseguro y las facturas consolidadas de varias OT siguen
fuera de alcance (§6.5 del plan).

## PENDIENTE DE VERIFICACIÓN

Lo que no se pudo comprobar en esta auditoría.

| Tema | Por qué |
|---|---|
| Envío real de emails | En desarrollo el mailer es `log`; solo está probado con `Mail::fake()` |
| Scheduler y cola en un proceso real | Los recordatorios están probados por comando y por test, no con un `schedule:run` sostenido |
| Instalación desde cero | Esta auditoría no repitió el procedimiento en un equipo limpio |
| `composer setup` | No se ejecutó |
| Modalidad neta del deducible con el interruptor encendido | Probada en tests y en una base temporal, nunca en producción |
| Cada flujo del frontend | Los tests de Vitest cubren componentes y servicios puntuales, no flujos completos. Las revisiones en navegador cubrieron partes |
| Reinicio completo de MySQL con conexión persistente | Solo se probó cortar la conexión |
