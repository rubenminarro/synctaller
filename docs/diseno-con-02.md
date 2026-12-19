# Diseño de CON-02: acreditación de los cobros

Diseño funcional y de datos de CON-02, la segunda tarea de la Fase 3 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 3: "CON-02: acreditación"). Registra si el dinero de un
cobro por transferencia, cheque o tarjeta llegó a una cuenta del taller ([CON-01](diseno-con-01.md)), cuándo, cuánto y
con qué descuentos, sin tocar el cobro ni el saldo de la factura.

**Estado:** IMPLEMENTADO. Propuesto y aprobado por el usuario el 2026-12-18, con las diez preguntas de la sección 9
respondidas según la propuesta (historial 2.191). Se implementa en dos entregas, CON-02a y CON-02b (sección 8).
CON-02a IMPLEMENTADO el 2026-12-18 (historial 2.192, reglas 6.49) y CON-02b también (historial 2.194), con las
diferencias que registra cada sección del historial.

CON-02 dejó de estar bloqueado con la validación contable de C-3 y C-4 (historial 2.189), que cambió el alcance del plan:
las tarjetas no se acreditan cobro por cobro sino por **liquidación de la procesadora**, con su factura-liquidación,
su comisión y sus retenciones de IVA e IRE.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-18) |
|---|---|
| Cobros | `payments` (reglas 6.10): `method` `cash`, `card`, `transfer` o `check`; `reference` (obligatoria salvo efectivo) y `bank` (el banco del cheque o de la transferencia del cliente, texto libre). `PaymentService::register` no registra a qué cuenta del taller entra el dinero |
| Saldo | `Invoice::balance()` es la fuente única del saldo (recomendación confirmada en 2.189). Un cobro registrado cuenta como cobrado desde su `payment_date` |
| Anulación del cobro | Solo administrador (SEG-02), con motivo y tipo de motivo (SEG-03), y aprobación de otro usuario si la política lo pide (SEG-04, `payment_cancel`) |
| Caja | Los cobros en efectivo van a una sesión de caja (COB-03). Los que no son en efectivo pueden quedar fuera de caja. El efectivo no se acredita: su paso al banco es un retiro de caja, fuera de esta fase |
| Cuentas | `bank_accounts` (CON-01, reglas 6.48), sin saldo y sin uso todavía: la baja nunca responde `BANK_ACCOUNT_IN_USE` |
| Procesadoras | No existen: ni entidad ni dato en el cobro con tarjeta |
| Aprobaciones | `operation_policies` admite modo `second_user` con umbral de monto (`min_amount`) por taller. `SensitiveOperation` tiene 7 operaciones |
| Adjuntos | Las notas de crédito tienen adjuntos privados (FAC-03, `SecureFileStorage`, PDF o imagen hasta 10 MB) |
| Permisos | La [matriz](matriz-permisos.md), "Fase 3", fija `payment-settlements.index`, `.show`, `.confirm` y `.reject` para administrador y cajero. No prevé procesadoras ni la anulación de una acreditación |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| C3-D01, C4-D01 | La comisión de la procesadora y los gastos bancarios son un gasto del taller: la factura queda pagada por lo cobrado al cliente | La acreditación nunca cambia el saldo de la factura ni el cobro |
| C3-D02 | Las retenciones de la procesadora (IVA 0,90909 % del total; IRE 1 % sin IVA, cuando corresponda) son créditos o anticipos tributarios, con su categoría y su comprobante; no son comisiones ni retenciones del cliente | Columnas propias en la liquidación, separadas de `invoice_withholdings`. Las tasas no se calculan: se cargan (dependen del régimen de cada taller) |
| C3-D02 | La comisión se documenta con la factura-liquidación de la procesadora: procesadora, número, fecha, comisión, IVA, total y adjunto | Liquidación con esos datos y adjunto |
| C3-D03 | Una liquidación agrupa varios cobros con tarjeta, con la comisión y la retención de cada uno | Líneas de la liquidación, una por cobro |
| C3-D04 | Dos fechas: la del pago salda la factura; la de acreditación sirve a la conciliación | `payment_date` no cambia; la acreditación tiene su `credited_on` |
| C4-D02 | Lo que la aseguradora no pagó queda pendiente en la factura | Ya es así: el cobro se registra por lo recibido |
| C4-D03 | Un cobro mal cargado se anula con motivo y se registra de nuevo | Una acreditación rechazada no anula el cobro: lo anula después el administrador (matriz, nota de la Fase 3) |
| C4-D04 | Sin umbral automático para aceptar diferencias: límites de autorización por taller, con quién aprobó y el motivo | Operación sensible nueva, `settlement_difference`, en SEG-04 |
| C4-D05 | El excedente es saldo a favor; una transferencia de varias facturas se concilia completa | Fuera de CON-02: es CON-03, que necesita la Fase 2B |
| Plan | Un rechazo se resuelve anulando el cobro con motivo (SEG-04); ningún cobro original se modifica | La acreditación es un registro aparte del cobro |

## 3. Reglas propuestas

### Qué se acredita

1. Se acreditan los cobros **registrados** por **transferencia, cheque o tarjeta**. El efectivo no (va a la caja).
2. Un cobro está **pendiente de acreditación** mientras no tenga una acreditación vigente (en aprobación, confirmada o
   rechazada). El
   estado pendiente es derivado (P-2): no se crea ninguna fila al registrar el cobro, así que `PaymentService::register`
   no cambia.
3. Un cobro anulado deja de estar pendiente. Un cobro con una acreditación **confirmada** no se puede anular
   (`409 PAYMENT_SETTLED`): primero se anula la acreditación (regla 12). Uno con la acreditación **rechazada** sí, y es
   lo esperado.
4. La acreditación **no cambia** el cobro, su fecha, su importe ni el saldo de la factura (C3-D01, C4-D01).

### Transferencia y cheque: acreditación por cobro

5. **Confirmar:** cuenta del taller (activa), fecha de acreditación (no anterior a `payment_date`), importe acreditado,
   gastos bancarios (0 por defecto) y notas. La **diferencia** es `importe acreditado + gastos bancarios − importe del
   cobro`.
6. Con diferencia distinta de 0, el motivo es obligatorio y la confirmación pasa por la política `settlement_difference`
   (SEG-04): con modo `second_user` y sin umbral, toda diferencia pide aprobación; con umbral, solo las de valor absoluto
   igual o mayor (C4-D04). Mientras espera, la acreditación queda guardada como `awaiting_approval`: es el registro al
   que se vincula la solicitud (SEG-04 aprueba sobre un registro que ya existe, como el cierre de caja con diferencia) y
   el cobro no se puede acreditar otra vez. Aprobada, pasa a `confirmed`; rechazada, a `cancelled`, y el cobro vuelve a
   pendientes.
7. **Rechazar:** el dinero no llegó (cheque devuelto, transferencia inexistente). Motivo obligatorio. El cobro sigue
   registrado y la factura sigue figurando cobrada hasta que el administrador anula el cobro; el rechazo avisa a los
   usuarios con `payments.cancel` por la bandeja interna (P-6).

### Tarjeta: liquidación de la procesadora

8. **Procesadora:** catálogo con nombre (único), RUC opcional (con dígito verificador, V10), estado y notas. Inactiva,
   no se elige en liquidaciones nuevas; usada, no se elimina (`409 CARD_PROCESSOR_IN_USE`).
9. **Liquidación:** procesadora, número de la factura-liquidación (único por procesadora,
   `409 CARD_SETTLEMENT_DUPLICATED`), timbrado, fecha del documento, fecha de acreditación, cuenta del taller, IVA de la
   comisión, adjunto opcional (P-5) y una línea por cada cobro con tarjeta que incluye, con su **comisión** (IVA
   incluido), su **retención de IVA** y su **retención de IRE**. Cada cobro entra entero y en una sola liquidación
   vigente.
10. El backend calcula los totales: bruto (suma de los cobros), comisión, retenciones y **neto esperado** (bruto −
    comisión − retenciones). Se carga el **importe acreditado** del extracto; si difiere del neto esperado, la diferencia
    sigue la regla 6, con la liquidación y sus líneas en `awaiting_approval` mientras espera.
11. Registrar la liquidación confirma la acreditación de todos sus cobros, con la fecha y la cuenta de la liquidación.
    No hay "rechazar" por liquidación: un cobro con tarjeta que la procesadora no pagó se rechaza solo (regla 7).

### Correcciones y uso

12. **Anular** una acreditación confirmada o rechazada, o una liquidación, devuelve sus cobros a pendientes. Solo
    administrador, con motivo y tipo de motivo (SEG-02 y SEG-03). Nada se edita: se anula y se carga de nuevo.
13. Una cuenta bancaria usada en una acreditación o liquidación vigente o anulada ya no se elimina
    (`409 BANK_ACCOUNT_IN_USE`, previsto en CON-01); una inactiva no se elige (`422 BANK_ACCOUNT_INACTIVE`).
14. Todo queda en la auditoría: alta, confirmación, rechazo, anulación y adjuntos.

**Ejemplo de tarjeta:** dos cobros de 1.100.000 y 550.000 en la liquidación 001-001-0004567 de la procesadora. Comisión
3 % con IVA: 33.000 y 16.500 (IVA de la comisión: 4.500). Retención de IVA (0,90909 %): 10.000 y 5.000. Retención de
IRE (1 % sin IVA): 10.000 y 5.000. Neto esperado: 1.650.000 − 49.500 − 15.000 − 15.000 = 1.570.500. Si el extracto
muestra 1.570.500, no hay diferencia; las dos facturas siguen pagadas por 1.100.000 y 550.000.

## 4. Datos

Migraciones de taller desde `000105` (tablas) y una de permisos y política, como `000104`.

### `payment_settlements`

Una fila por acreditación de un cobro; la vigente es la no anulada (índice único parcial en MySQL, control con bloqueo
en el servicio para SQLite).

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `payment_id` | FK `payments` | |
| `card_settlement_id` | FK `card_settlements`, null | Solo tarjeta |
| `status` | string | `awaiting_approval`, `confirmed`, `rejected`, `cancelled` (enum `PaymentSettlementStatus`) |
| `bank_account_id` | FK `bank_accounts`, null | Null si fue rechazada |
| `credited_on` | date, null | |
| `credited_amount` | decimal(14,2), null | En tarjeta, el neto de la línea |
| `bank_charges` | decimal(14,2) | 0 en tarjeta |
| `commission_amount`, `vat_withholding_amount`, `income_withholding_amount` | decimal(14,2) | Solo tarjeta; 0 en el resto |
| `difference_amount` | decimal(14,2) | Regla 5; en tarjeta, la de la liquidación queda en la cabecera |
| `notes` / `rejection_reason` | text, null | |
| `created_by`, `cancelled_at`, `cancelled_by`, `cancellation_reason`, `cancellation_reason_code` | | Como en los cobros |
| `timestamps` | | |

### `card_processors`

`id`, `name` (string 100, único), `tax_id` (string 20, null), `is_active`, `notes`, `timestamps`. Usa `Auditable`.

### `card_settlements`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `card_processor_id`, `bank_account_id` | FK | |
| `document_number` | string(20) | Único con la procesadora |
| `stamp_number` | string(30) | Timbrado de la factura-liquidación |
| `document_date`, `credited_on` | date | `credited_on` no anterior a la fecha de ningún cobro |
| `gross_amount`, `commission_amount`, `commission_vat_amount`, `vat_withholding_amount`, `income_withholding_amount`, `expected_net_amount` | decimal(14,2) | Calculados por el backend salvo `commission_vat_amount`, que se carga |
| `credited_amount`, `difference_amount` | decimal(14,2) | |
| `difference_reason` | text, null | |
| `status` | string | `awaiting_approval`, `registered` o `cancelled` |
| `created_by` y columnas de anulación | | Como en los cobros |

Adjunto: tabla `card_settlement_documents`, igual que `credit_note_documents` (FAC-03), sobre `SecureFileStorage`.

## 5. API

| Método y ruta | Permiso | Qué hace |
|---|---|---|
| `GET payment-settlements/pending` | `payment-settlements.index` | Cobros pendientes (regla 2), paginados; filtros por medio, fechas, cliente o aseguradora |
| `GET payment-settlements` | `payment-settlements.index` | Acreditaciones; filtros por estado, cuenta, medio y fechas |
| `GET payment-settlements/{id}` | `payment-settlements.show` | La acreditación |
| `POST payments/{payment}/settlement` | `payment-settlements.confirm` | Confirmar una transferencia o un cheque (reglas 5 y 6). `201`, o `202` con la solicitud si pide aprobación |
| `POST payments/{payment}/settlement/reject` | `payment-settlements.reject` | Rechazar (regla 7) |
| `POST payment-settlements/{id}/cancel` | `payment-settlements.cancel` (nuevo) | Anular (regla 12) |
| `GET`, `POST`, `PATCH`, `DELETE card-processors` | `card-processors.*` (nuevos, P-3) | Catálogo de procesadoras |
| `GET card-settlements`, `GET card-settlements/{id}` | `payment-settlements.index` y `.show` | Liquidaciones, con sus líneas |
| `POST card-settlements` | `payment-settlements.confirm` | Registrar una liquidación (reglas 9 a 11), multipart si trae adjunto |
| `POST card-settlements/preview` | `payment-settlements.confirm` | Totales y neto esperado sin guardar (P-7) |
| `POST card-settlements/{id}/cancel` | `payment-settlements.cancel` | Anular la liquidación |
| `GET card-settlements/{id}/documents/{document}` | `payment-settlements.show` | Descargar el adjunto |

`PaymentResource` suma `settlement` (estado y datos básicos de la acreditación vigente, o `null`). Los campos nuevos no
cambian los existentes.

`error_code` nuevos: `PAYMENT_NOT_SETTLEABLE` (422, efectivo o cobro anulado), `PAYMENT_ALREADY_SETTLED` (409),
`SETTLEMENT_DATE_BEFORE_PAYMENT` (422), `SETTLEMENT_NOT_CANCELLABLE` (409), `CARD_PROCESSOR_IN_USE` (409),
`CARD_SETTLEMENT_DUPLICATED` (409), `BANK_ACCOUNT_INACTIVE` (422), `CARD_PROCESSOR_INACTIVE` (422). Activa
`BANK_ACCOUNT_IN_USE` (409, previsto en CON-01).

**Cambio en un endpoint existente:** `POST payments/{id}/cancel` responde `409 PAYMENT_SETTLED` si el cobro tiene una
acreditación confirmada (regla 3). Es un `error_code` nuevo en un endpoint que ya existe; los demás contratos no cambian.

## 6. Permisos y aprobaciones

| Permiso | Adm | Caj | Origen |
|---|---|---|---|
| `payment-settlements.index`, `.show`, `.confirm`, `.reject` | ✓ | ✓ | Matriz, Fase 3 |
| `payment-settlements.cancel` | ✓ | | Nuevo (P-4), como las demás anulaciones (SEG-02) |
| `card-processors.index`, `.show` | ✓ | ✓ | Nuevo (P-3) |
| `card-processors.store`, `.update`, `.destroy` | ✓ | | Nuevo (P-3), como las cuentas |
| `payment-settlements.approve-difference` | ✓ | | Nuevo, para aprobar `settlement_difference` (SEG-04) |

`SensitiveOperation::SETTLEMENT_DIFFERENCE` ("Acreditar con diferencia"), sin política activa al migrar (modo `none`):
el administrador la configura con su umbral (C4-D04). El resto de los roles no cambia.

## 7. Interfaz

* **Acreditaciones** (`/payment-settlements`, grupo Caja del menú), con tres pestañas:
  * **Pendientes:** cobros por transferencia, cheque o tarjeta sin acreditar, con factura, cliente o aseguradora, medio,
    fecha, importe y antigüedad. Acciones "Confirmar" y "Rechazar" en transferencias y cheques; en tarjeta, selección
    múltiple y "Registrar liquidación".
  * **Acreditaciones:** confirmadas, rechazadas y anuladas, con su detalle y "Anular" para el administrador. Las
    rechazadas con el cobro todavía registrado se marcan "Cobro a anular".
  * **Liquidaciones de tarjeta:** lista y detalle con sus líneas, totales y adjunto.
* **Registrar liquidación:** `FormModal` amplio con la cabecera y una fila por cobro (comisión y retenciones). Los
  totales y el neto esperado los devuelve el backend: el formulario muestra lo que calcula la API en una vista previa
  (`POST card-settlements/preview`, sin guardar) para no repetir la cuenta en el cliente (P-7).
* **Procesadoras** (`/card-processors`): igual que las cuentas bancarias.
* **Detalle de la factura:** cada cobro muestra su estado de acreditación ("Pendiente", "Acreditado el …", "Rechazado").
* Rotulado: comisiones con IVA incluido; importes en guaraníes.

## 8. Entregas

Propuesta (P-1): **dos entregas**.

* **CON-02a:** acreditación de transferencias y cheques, rechazo, anulación, la política `settlement_difference`, la
  bandeja de pendientes y el bloqueo de anular un cobro acreditado. Es la parte que cubre los cobros de las
  aseguradoras.
* **CON-02b:** procesadoras, liquidaciones de tarjeta con sus líneas, retenciones y adjunto, y la vista previa.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Una entrega o dos? | Dos: CON-02a (transferencia y cheque) y CON-02b (tarjeta) | Una sola |
| P-2 | ¿El estado "pendiente" se guarda o se deriva? | Derivado: pendiente es "sin acreditación vigente". No cambia `PaymentService::register` ni hay que crear filas para los cobros anteriores | Crear la fila `pending` al registrar cada cobro, como sugería el plan |
| P-3 | ¿Las procesadoras tienen permisos propios? | Sí: `card-processors.*`, ver administrador y cajero, configurar solo administrador | Usar los de `bank-accounts.*` |
| P-4 | ¿Quién anula una acreditación o una liquidación? | Solo el administrador (`payment-settlements.cancel`) | También el cajero, que la cargó |
| P-5 | ¿El adjunto de la factura-liquidación es obligatorio? | Opcional: puede llegar después del extracto | Obligatorio al registrar |
| P-6 | ¿El rechazo avisa al administrador? | Sí, por la bandeja interna, a los usuarios con `payments.cancel` | Sin aviso; solo la marca "Cobro a anular" |
| P-7 | ¿Vista previa de los totales de la liquidación? | Sí, calculada por el backend sin guardar | Sin vista previa: los totales se ven después de guardar |
| P-8 | ¿Qué cobros anteriores aparecen como pendientes? | Todos los cobros registrados por transferencia, cheque o tarjeta desde el inicio del piloto (2026-12-04) | Una fecha de corte configurable: los cobros anteriores no se piden |
| P-9 | ¿Las retenciones de la procesadora se calculan? | No: se cargan tal como vienen en la liquidación (dependen del régimen del taller, C3-D02) | Sugerir 0,90909 % y 1 % como valor inicial editable |
| P-10 | ¿Se pide el número del comprobante de retención de la procesadora? | No por separado: el comprobante es la propia factura-liquidación con su adjunto | Número de comprobante por cada retención |

## 10. Fuera de alcance

* Una transferencia que paga varias facturas (CON-03) y el excedente como saldo a favor (C4-D05, Fase 2B).
* Conciliación contra el extracto (CON-04) y reportes de pendientes, comisiones y diferencias (CON-05).
* Registrar la comisión o las retenciones como compra o gasto contable: el sistema las guarda y CON-05 las informa.
* Depósitos de efectivo de la caja en el banco.
* Cuentas o cobros en moneda extranjera.
* Importar archivos de la procesadora o del banco.

## 11. Pruebas y documentación

**Backend:** confirmar y rechazar transferencia y cheque; fecha anterior al cobro; cuenta inactiva; efectivo y cobro
anulado rechazados; doble acreditación (también concurrente en MySQL); diferencia con y sin política, con umbral;
anular y volver a pendiente; `PAYMENT_SETTLED` al anular un cobro acreditado y anulación permitida si fue rechazado;
`BANK_ACCOUNT_IN_USE`; el saldo de la factura idéntico antes y después de cada operación; liquidación con totales,
diferencia, número duplicado, cobro en dos liquidaciones, adjunto y anulación; auditoría; permisos por rol.

**Frontend:** Vitest de los formularios de confirmación y de liquidación (cuerpo del request y errores `422`), ESLint y
build. Revisión en el navegador con administrador (todo, incluida la anulación y la aprobación de una diferencia),
cajero (confirmar, rechazar y liquidar, sin anular) y recepcionista (403).

**Documentación:** reglas de negocio (sección nueva 6.49), historial (aprobación e implementación), matriz de permisos
(permisos nuevos y "existen desde CON-02"), `SensitiveOperation` en SEG-04, módulos, plan (sección 7) y roadmap; este
diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
