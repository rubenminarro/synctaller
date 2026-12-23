# Matriz de permisos financieros y de siniestros

SEG-01 de la línea FCS ([plan](plan-facturacion-cobros-siniestros.md), Fase 0). Qué rol recibe cada permiso de registro,
anulación y aprobación, hoy y en las Fases 1 a 5. Sin su aprobación (D-13) no se implementan módulos nuevos; SEG-02
aplica los cambios a los roles y VAL-03 los verifica por endpoint.

**Estado:** APROBADA por el usuario el 2026-12-14 (D-13, historial 2.152). Los cambios de la sección 2 se aplicaron en
SEG-02 (historial 2.153): el seeder ya no los asigna y la migración `000078` los quita en los talleres existentes. Decisiones del usuario: solo
el administrador anula los documentos financieros, los permisos de aprobación de SEG-04 van al administrador y el
reparto del siniestro sigue en el cajero.

**Verificación (VAL-03, historial 2.209):** las secciones 1 y 3, con los cambios de la sección 2 aplicados, están como dato
en `backend/tests/Fixtures/permission-matrix.php`, y `EndpointPermissionTest` exige que los roles sembrados coincidan. Un
cambio en esta matriz cambia ese archivo en la misma rama.

Roles: **Adm** administrador, **Rec** recepcionista, **Jefe** jefe de taller, **Caj** cajero, **Dep** depósito, **Mec**
mecánico (`mechanic`). El administrador recibe todos los permisos; su columna se marca igual para leer la matriz
completa. Fuera de este documento quedan los permisos operativos del taller (recepción, diagnóstico, presupuestos,
órdenes de trabajo, inventario): su asignación no cambia.

## Reglas

1. **Registrar no es anular.** Toda anulación financiera exige su `*.cancel`, que nunca recibe el rol que registra.
   Hoy solo el administrador anula.
2. **Nadie aprueba su propia solicitud** (SEG-04). Los permisos `*.approve-*` habilitan aprobar las solicitudes de
   otros usuarios; con la política `none` (por defecto) no hay solicitudes.
3. **Configurar es del administrador:** timbrados, cajas, cuentas bancarias, umbrales y políticas de autorización.
4. **Ver acompaña a la función:** quien opera un documento lo lista y lo ve; los roles que solo consultan reciben
   `index` y `show`.
5. **Borrar un borrador no es anular:** `invoices.destroy`, `purchases.destroy` y `work-order-allocations.destroy` se
   aplican a borradores, sin efecto fiscal ni de caja, y quedan en el rol que registra.

## 1. Matriz actual

Desde `RolesAndPermissionsSeeder` en `main` (`0ee6870`). Las filas marcadas **Cambia** son las que modifica la
propuesta (sección 2).

### Facturación y cobros

| Permiso | Adm | Rec | Jefe | Caj | Dep | Mec | Propuesta |
|---|---|---|---|---|---|---|---|
| `invoice-stamps.index` | ✓ | | | ✓ | | | — |
| `invoice-stamps.store`, `.update` | ✓ | | | | | | — |
| `invoices.index`, `.show` | ✓ | ✓ | | ✓ | | | — |
| `invoices.store`, `.update`, `.issue`, `.destroy` | ✓ | | | ✓ | | | — |
| `invoices.cancel` | ✓ | | | ✓ | | | **Cambia:** solo Adm |
| `invoice-credit-notes.store` | ✓ | | | ✓ | | | — |
| `invoice-credit-notes.cancel` | ✓ | | | ✓ | | | **Cambia:** solo Adm |
| `invoice-withholdings.store` | ✓ | | | ✓ | | | — |
| `invoice-withholdings.cancel` | ✓ | | | ✓ | | | **Cambia:** solo Adm |
| `payments.index`, `.show`, `.store`, `.summary` | ✓ | | | ✓ | | | — |
| `payments.cancel` | ✓ | | | ✓ | | | **Cambia:** solo Adm |
| `reports.sales`, `.clients`, `.receivables`, `.claims` | ✓ | | | ✓ | | | — |
| `reports.profitability`, `work-orders.view-economics` | ✓ | | | | | | — |
| `client-notifications.index`, `.show`, `.resend` | ✓ | ✓ | | ✓ | | | — |

### Compras y proveedores

| Permiso | Adm | Rec | Jefe | Caj | Dep | Mec | Propuesta |
|---|---|---|---|---|---|---|---|
| `purchases.index`, `.show` | ✓ | | ✓ | ✓ | ✓ | | — |
| `purchases.store`, `.update`, `.destroy`, `.receive` | ✓ | | | | ✓ | | — |
| `purchases.cancel` | ✓ | | | | ✓ | | **Cambia:** solo Adm |
| `supplier-payments.index`, `.show`, `accounts-payable.view` | ✓ | | ✓ | ✓ | ✓ | | — |
| `supplier-payments.store`, `.summary` | ✓ | | | ✓ | | | — |
| `supplier-payments.cancel` | ✓ | | | ✓ | | | **Cambia:** solo Adm |

### Siniestros y aseguradoras

| Permiso | Adm | Rec | Jefe | Caj | Dep | Mec | Propuesta |
|---|---|---|---|---|---|---|---|
| `insurers.index`, `.show` | ✓ | ✓ | ✓ | ✓ | | | — |
| `insurers.store`, `.update`, `.destroy`, `.change-status` | ✓ | ✓ | | | | | — |
| `claims.index`, `.show` | ✓ | ✓ | ✓ | ✓ | | | — |
| `claims.store`, `.update`, `.cancel` | ✓ | ✓ | ✓ | | | | — (cancelar un siniestro no es una anulación financiera) |
| `claim-documents.index`, `.download` | ✓ | ✓ | ✓ | ✓ | | | — |
| `claim-documents.store` | ✓ | ✓ | ✓ | | | | — |
| `claim-documents.destroy` | ✓ | | | | | | — |
| `insurer-authorizations.index`, `.show` | ✓ | ✓ | ✓ | ✓ | | | — |
| `insurer-authorizations.store` | ✓ | ✓ | ✓ | | | | — |
| `work-order-allocations.index`, `.show` | ✓ | ✓ | ✓ | ✓ | | | — |
| `work-order-allocations.store`, `.update`, `.destroy`, `.confirm` | ✓ | | | ✓ | | | — (decisión 3a: el reparto sigue en el cajero) |
| `internal-exceptions.index`, `.show` | ✓ | | ✓ | ✓ | | | — |
| `internal-exceptions.grant` | ✓ | | ✓ | | | | — |

### Otros financieros

| Permiso | Adm | Rec | Jefe | Caj | Dep | Mec | Propuesta |
|---|---|---|---|---|---|---|---|
| `vehicle-deliveries.index`, `.show` | ✓ | ✓ | ✓ | ✓ | | | — |
| `vehicle-deliveries.store` | ✓ | ✓ | | | | | — |
| `vehicle-deliveries.cancel` | ✓ | | | | | | — |
| `mechanic-commissions.index` | ✓ | | ✓ | | | ✓ | — |
| `mechanic-commissions.view-all` | ✓ | | ✓ | | | | — |
| `mechanic-commissions.settle` | ✓ | | | | | | — |
| `audit-logs.index`, `.show`, `system-settings.update` | ✓ | | | | | | — |

## 2. Cambios a los permisos actuales (SEG-02)

| Permiso | Hoy | Propuesta |
|---|---|---|
| `invoices.cancel` | Adm, Caj | Adm |
| `invoice-credit-notes.cancel` | Adm, Caj | Adm |
| `invoice-withholdings.cancel` | Adm, Caj | Adm |
| `payments.cancel` | Adm, Caj | Adm |
| `supplier-payments.cancel` | Adm, Caj | Adm |
| `purchases.cancel` | Adm, Dep | Adm |

Efecto: el cajero y el depósito ya no anulan; un error de carga lo anula el administrador. El frontend ya oculta
"Anular" sin el permiso. SEG-02 sincroniza los roles en cada base de taller (riesgo de la Fase 0).

## 3. Permisos nuevos de las Fases 1 a 5

Nombres propuestos, con la forma `<recurso>.<acción>`; cada fase puede ajustarlos al implementar sin cambiar a quién se
asignan.

### Fase 0, SEG-04: autorización adicional

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `operation-policies.index`, `.update` | Ver y configurar la política por operación (Ajustes) | ✓ | | | | | |
| `operation-approvals.index`, `.show` | Bandeja de solicitudes pendientes | ✓ | | | | | |
| `invoices.approve-cancel` | Aprobar la anulación de una factura | ✓ | | | | | |
| `payments.approve-cancel` | Aprobar la anulación de un pago | ✓ | | | | | |
| `invoice-credit-notes.approve-cancel` | Aprobar la anulación de una nota de crédito | ✓ | | | | | |
| `invoice-withholdings.approve-cancel` | Aprobar la anulación de una retención | ✓ | | | | | |
| `cash-sessions.approve-difference` | Aprobar el cierre de caja con diferencia | ✓ | | | | | |
| `payment-settlements.approve-difference` | Aprobar una acreditación con diferencia (CON-02a) | ✓ | | | | | |
| `payment-batches.approve-cancel` | Aprobar la anulación de un lote de pago (CON-03) | ✓ | | | | | |
| `client-refunds.approve` | Aprobar una devolución de dinero (2B) | ✓ | | | | | |
| `client-credits.approve-cancel` | Aprobar la anulación de un saldo a favor (2B) | ✓ | | | | | |

El solicitante de cada operación es quien tiene el permiso de la operación (hoy, solo el administrador anula). Nunca
aprueba su propia solicitud. Las operaciones del catálogo y si alguna arranca con `second_user` son D-15, resuelta el
2026-12-14 (historial 2.156): las 7, todas en `none`. El diseño está en [`diseno-seg-04.md`](diseno-seg-04.md).

### Fase 1: consolidación de facturación

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `invoice-credit-notes.verify` | Verificar una nota registrada (FAC-03) | ✓ | | | | | |
| `credit-note-documents.store`, `.download` | Adjuntar y bajar el PDF/XML de la nota (FAC-03) | ✓ | | | ✓ | | |
| `credit-note-documents.destroy` | Borrar un adjunto (FAC-03, sujeto a N-3) | ✓ | | | | | |
| `invoices.history` | Historial del documento desde la auditoría (FAC-06) | ✓ | | | ✓ | | |
| `reports.issuer-snapshots` | Documentos sin copia del emisor (FAC-01) | ✓ | | | | | |

FAC-08 (establecimientos con dirección propia) tampoco: usa `invoice-stamps.index`, `.store` y `.update` (historial 2.168).

FAC-02 (control de timbrados) no agrega permisos: los datos de uso van en `invoice-stamps.index`, y los umbrales, en
`system-settings.update`.

### Fase 2A: caja, estado de cuenta y cobranza

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `cash-registers.index`, `.show` | Ver las cajas | ✓ | | | ✓ | | |
| `cash-registers.store`, `.update`, `.destroy` | Configurar cajas y sus usuarios autorizados | ✓ | | | | | |
| `cash-sessions.index`, `.show` | Ver sesiones y arqueos | ✓ | | | ✓ | | |
| `cash-sessions.open`, `.close` | Abrir y cerrar la sesión de una caja autorizada | ✓ | | | ✓ | | |
| `cash-movements.store` | Ingresos, egresos y retiros manuales | ✓ | | | ✓ | | |
| `cash-movements.cancel` | Anular un movimiento manual | ✓ | | | | | |
| `clients.statement` | Estado de cuenta del cliente (pantalla, PDF, CSV) | ✓ | | | ✓ | | |
| `collection-actions.index`, `.store`, `.update` | Gestiones de cobranza | ✓ | | | ✓ | | |

Operar una caja exige además figurar entre sus usuarios autorizados (COB-01): el permiso solo no alcanza.

COB-01 (historial 2.170) crea los cinco `cash-registers.*` (migración `000090`). COB-02 a COB-04 (historial 2.171) crean
`cash-sessions.index`, `.show`, `.open`, `.close`, `cash-movements.store` y `.cancel`, y `cash-sessions.approve-difference`
de SEG-04 (migración `000094`). COB-05 (historial 2.173) crea `clients.statement` (migración `000095`) y COB-06
(historial 2.174), `collection-actions.index`, `.store` y `.update` (migración `000097`).

### Fase 2B: saldos del cliente (C-1 y C-2 validadas el 2026-12-18, historial 2.189)

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `client-credits.index`, `.show` | Ver saldos a favor, sus aplicaciones y devoluciones, y bajar el comprobante de la devolución (COB-07) | ✓ | | | ✓ | | |
| `client-credits.apply` | Aplicar un saldo a favor a una factura (COB-07) | ✓ | | | ✓ | | |
| `client-credits.refund` | Registrar una devolución de dinero (pasa por SEG-04) | ✓ | | | ✓ | | |
| `client-credits.cancel` | Anular una aplicación o una devolución y dar de baja un saldo a favor | ✓ | | | | | |
| `client-credits.approve-cancel` | Aprobar la baja de un saldo a favor (SEG-04) | ✓ | | | | | |
| `client-refunds.approve` | Aprobar una devolución de dinero (SEG-04) | ✓ | | | | | |

Implementado el 2026-12-22 (COB-07 y COB-09, historial 2.202; migración `000116`). `client-credits.store` no se creó:
un saldo a favor nace solo de una nota de crédito o de un lote; los anticipos de COB-08 (entrega 2) son facturas y usan
los permisos de facturación.

### Fase 3: conciliación financiera

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `bank-accounts.index`, `.show` | Ver las cuentas del taller | ✓ | | | ✓ | | |
| `bank-accounts.store`, `.update`, `.destroy` | Configurar las cuentas | ✓ | | | | | |
| `payment-settlements.index`, `.show`, `.confirm`, `.reject` | Bandeja de acreditaciones | ✓ | | | ✓ | | |
| `payment-settlements.cancel` | Anular una acreditación (CON-02, P-4) | ✓ | | | | | |
| `card-processors.index`, `.show` | Ver las procesadoras de tarjeta (CON-02b) | ✓ | | | ✓ | | |
| `card-processors.store`, `.update`, `.destroy` | Configurar las procesadoras (CON-02b) | ✓ | | | | | |
| `payment-batches.index`, `.show`, `.store` | Lotes de pago | ✓ | | | ✓ | | |
| `payment-batches.cancel` | Anular un lote | ✓ | | | | | |
| `bank-reconciliations.index`, `.store` | Conciliación contra el extracto | ✓ | | | ✓ | | |
| `bank-reconciliations.cancel` | Anular una conciliación (CON-04) | ✓ | | | | | |
| `reports.settlements` | Pendientes, comisiones y diferencias | ✓ | | | ✓ | | |

Rechazar una acreditación no anula el pago: el pago lo anula después el administrador, con motivo (CON-02).

CON-01 (historial 2.188) crea los cinco `bank-accounts.*` (migración `000104`). CON-02a (historial 2.192) crea los seis
`payment-settlements.*`, incluidos `.cancel` y `.approve-difference`, que la matriz no preveía (migración `000106`).
CON-02b (historial 2.194) crea los cinco `card-processors.*` (migración `000109`); las liquidaciones de tarjeta usan los
de `payment-settlements.*` (registrar y adjuntar con `.confirm`, anular con `.cancel`). CON-03 (historial 2.196) crea los
cinco `payment-batches.*`, incluido `.approve-cancel`, que la matriz no preveía (migración `000111`); la acreditación del
lote usa los de `payment-settlements.*`. CON-04 (historial 2.198) crea los tres
`bank-reconciliations.*`, incluido `.cancel`, que la matriz no preveía (migración `000113`); `.index` incluye el detalle
y la descarga del extracto. CON-05 (historial 2.200) crea `reports.settlements` (migración `000114`), con los tres
reportes y sus descargas: con él existen todos los permisos de esta fase.

### Fase 4: siniestros

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `claim-stages.index` | Ver las etapas y el tablero | ✓ | ✓ | ✓ | ✓ | | |
| `claim-stages.store`, `.update` | Registrar y cerrar etapas | ✓ | ✓ | ✓ | | | |
| `insurer-requirements.index` | Ver los requisitos por aseguradora | ✓ | ✓ | ✓ | ✓ | | |
| `insurer-requirements.store`, `.update`, `.destroy` | Configurar los requisitos | ✓ | ✓ | | | | |

SIN-01 y SIN-03 agregan campos a presupuestos y autorizaciones con sus permisos actuales. La línea de tiempo (SIN-04)
usa `claims.show` y muestra cada sección solo con su permiso, como el resumen del siniestro. El mecánico no ve nada del
siniestro (prueba de la Fase 4). Los permisos `claim-stages.*` existen desde SIN-02 (2026-12-17, historial 2.179): en los
talleres existentes los crea la migración `000100`. Los `insurer-requirements.*` existen desde SIN-03 (2026-12-17, historial
2.181), con la migración `000102`; marcar un requisito en el siniestro usa `claims.update`. La línea de tiempo está
implementada desde el 2026-12-18 (historial 2.183, reglas 6.47), sin permisos nuevos.

### Fase 5: aseguradoras

| Permiso | Para qué | Adm | Rec | Jefe | Caj | Dep | Mec |
|---|---|---|---|---|---|---|---|
| `insurers.statement` | Estado de cuenta por aseguradora (ASE-01) | ✓ | | | ✓ | | |
| `reports.insurers` | Reporte de aseguradoras (ASE-03) | ✓ | | | ✓ | | |

La cobranza por aseguradora (ASE-02) usa `collection-actions.*` y `payment-batches.*`. La rentabilidad del reporte solo
con `work-orders.view-economics`. Los dos permisos existen desde ASE-01 y ASE-02 (2026-12-22, historial 2.206): en los
talleres existentes los crea la migración `000118`; `reports.insurers` se usa desde ASE-03 (2026-12-23, historial 2.207).
