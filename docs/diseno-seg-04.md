# Diseño de SEG-04: autorización adicional de operaciones sensibles

Diseño funcional y de datos de la tarea SEG-04 de la Fase 0 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4). Parte de D-15, resuelta por el usuario el 2026-12-14
(historial 2.156), y de la [matriz de permisos](matriz-permisos.md) aprobada (D-13).

**Estado:** APROBADO por el usuario el 2026-12-14, con las preguntas de la sección 8 respondidas según la propuesta
(historial 2.156). Implementado el 2026-12-14 (historial 2.157, que registra las diferencias con este diseño).

## 1. Punto de partida

| Tema | Situación en el código (2026-12-14) |
|---|---|
| Quién anula | Solo el administrador tiene `invoices.cancel`, `payments.cancel`, `invoice-credit-notes.cancel` e `invoice-withholdings.cancel` (SEG-02, historial 2.153) |
| Cómo se anula | `POST …/cancel` con `reason` (obligatorio) y `reason_code` (opcional, SEG-03). El servicio bloquea el documento (`lockForUpdate`), comprueba su estado y responde `200` con el documento anulado |
| Reglas propias | Factura: solo en el mes de emisión (`INVOICE_CANCELLATION_PERIOD_CLOSED`, V19), sin pagos ni notas de crédito vigentes. Nota de crédito: no de un reparto sustituido (`CREDIT_NOTE_ALLOCATION_SUPERSEDED`, INT-01) |
| Configuración del taller | `system_settings` (clave y valor) con `WorkshopSettingService`; pantalla "Configuración del sistema" (`/system-settings`) |
| Bandeja interna | `InternalNotificationType`, destinatarios por rol en `config/notifications.php` |
| Usuarios | Sin campo de activo: un usuario dado de baja queda con `deleted_at` (`SoftDeletes`) |

Hoy el solicitante y el aprobador son siempre administradores. Por eso, una operación con `second_user` exige **dos
administradores**.

## 2. Decisiones de D-15

| Parte | Decisión |
|---|---|
| Catálogo | Las 7 operaciones del plan, aplicadas por etapas. Las 4 que existen hoy se pueden configurar desde esta entrega. Las otras 3 se activan con su fase |
| Política inicial | `none` en todas. Con `none` la anulación funciona como hoy |
| Protección | No se puede activar `second_user` si no queda otro usuario que pueda aprobar |
| Umbrales | Monto mínimo y antigüedad mínima, los dos opcionales y vacíos por defecto |

### Catálogo

| Operación (`operation`) | Documento | Monto | Fecha para la antigüedad | Permiso de aprobación | Disponible |
|---|---|---|---|---|---|
| `invoice_cancel` | Factura | `total` | `issue_date` | `invoices.approve-cancel` | Sí |
| `payment_cancel` | Pago | `amount` | `payment_date` | `payments.approve-cancel` | Sí |
| `credit_note_cancel` | Nota de crédito | `total` | `issue_date` | `invoice-credit-notes.approve-cancel` | Sí |
| `withholding_cancel` | Retención | `amount` | `withholding_date` | `invoice-withholdings.approve-cancel` | Sí |
| `cash_session_difference` | Cierre de caja con diferencia | Diferencia (valor absoluto) | — | `cash-sessions.approve-difference` | Con la Fase 2A (COB-04) |
| `client_refund` | Devolución de dinero | Monto devuelto | — | `client-refunds.approve` | Desde COB-07 (historial 2.202) |
| `client_credit_cancel` | Baja de un saldo a favor | Disponible | Fecha del saldo | `client-credits.approve-cancel` | Desde COB-07 (historial 2.202) |

La factura solo se anula en su mes de emisión (V19), así que su antigüedad nunca supera los 30 días. Un umbral mayor no
tiene efecto, y la pantalla lo advierte.

## 3. Reglas propuestas

1. **Política por operación:** `mode` toma el valor `none` (por defecto) o `second_user`, con `min_amount` (guaraníes,
   opcional) y `min_age_days` (días, opcional). Si una operación no tiene política guardada, vale `none`.
2. **Cuándo se pide aprobación:** con `second_user` y sin umbrales, se pide siempre. Con umbrales, se pide si el documento
   alcanza **alguno** de ellos (monto ≥ `min_amount` **o** antigüedad ≥ `min_age_days`) (P-1).
3. **Las reglas del documento van primero:** al pedir la anulación se comprueban las mismas reglas que hoy (estado,
   período, pagos, notas de crédito, reparto). Si fallan, responde el error de siempre y no se crea ninguna solicitud.
4. **Solicitud pendiente:** si hace falta aprobación, la anulación no se ejecuta. Se crea la solicitud con el motivo, el
   tipo de motivo, el monto y la fecha del documento, y la API responde `202` con la solicitud. El documento sigue vigente.
5. **Una sola solicitud pendiente por documento y operación:** pedir otra responde `409 OPERATION_APPROVAL_PENDING`.
6. **Nadie aprueba su propia solicitud:** responde `403 OPERATION_APPROVAL_SELF`. Rige también para quien la rechaza.
7. **Aprobar ejecuta la anulación:** en una transacción, se vuelven a comprobar las reglas del documento. Si el documento
   cambió (por ejemplo, la factura recibió un pago), responde el error del documento y la solicitud sigue pendiente; el
   aprobador la rechaza. La traza del documento (`cancelled_by`, `cancelled_at`, motivo) es la del **solicitante**, con la
   fecha de la aprobación. La solicitud guarda además quién aprobó y cuándo (P-2).
8. **Rechazar:** con una nota obligatoria (3 a 1000 caracteres, como el motivo). El documento no cambia.
9. **Retirar:** el solicitante puede retirar su solicitud pendiente (P-3).
10. **Solo se decide una vez:** una solicitud aprobada, rechazada o retirada no se vuelve a decidir
    (`409 OPERATION_APPROVAL_NOT_PENDING`).
11. **Protección al configurar:** para activar `second_user` deben existir al menos **dos** usuarios sin baja con el
    permiso de aprobación de esa operación. Si no, responde `422 OPERATION_POLICY_NO_APPROVER`.
12. **Protección al pedir:** si al pedir la anulación no hay otro usuario sin baja que pueda aprobar (por ejemplo, se dio de
    baja un administrador), responde `409 OPERATION_APPROVAL_NO_APPROVER`. El mensaje explica que se cambie la política. La
    anulación nunca se ejecuta sin aprobación.
13. **Operaciones no disponibles:** configurar una de las operaciones que todavía no existen responde
    `422 OPERATION_NOT_AVAILABLE`. Eran 3 de la Fase 2; desde COB-04 (historial 2.171) quedaron 2, las de la Fase 2B, y desde COB-07 (historial 2.202),
    ninguna: el código queda para una operación futura.
14. **Cambiar la política no toca lo pendiente:** si se pasa a `none`, las solicitudes pendientes siguen esperando su
    decisión (P-4).
15. **Auditoría:** las políticas y las solicitudes se registran en `audit-logs`, como el resto de las entidades.

## 4. Datos

Las tablas van en la base de cada taller, con migraciones de taller numeradas después de `000079`.

### `operation_policies`

| Columna | Tipo | Nota |
|---|---|---|
| `id` | bigint | |
| `operation` | string, único | Valor del enum `SensitiveOperation` |
| `mode` | string | `none` \| `second_user` (enum `ApprovalMode`) |
| `min_amount` | decimal(14,2), null | En guaraníes enteros, como los documentos |
| `min_age_days` | unsigned int, null | |
| `updated_by` | FK `users`, null | |
| timestamps | | |

Se usa una tabla propia en lugar de `system_settings` porque cada política tiene varias columnas con tipo y se audita
como entidad.

### `operation_approvals`

| Columna | Tipo | Nota |
|---|---|---|
| `id` | bigint | |
| `operation` | string | `SensitiveOperation` |
| `approvable_type`, `approvable_id` | morph | Factura, pago, nota de crédito o retención |
| `status` | string | `pending` \| `approved` \| `rejected` \| `withdrawn` (enum `OperationApprovalStatus`) |
| `requested_by`, `requested_at` | FK `users`, timestamp | |
| `reason`, `reason_code` | text, string null | Lo que pidió el solicitante; se aplica tal cual al aprobar |
| `amount`, `document_date` | decimal(14,2), date null | Datos del documento al pedir, para la bandeja y para auditar el umbral |
| `decided_by`, `decided_at` | FK `users` null, timestamp null | Quien aprobó o rechazó |
| `decision_notes` | text null | Obligatoria al rechazar |
| timestamps | | |

Índice en (`status`, `operation`). La regla 5 la cumple el servicio, con `lockForUpdate` sobre el documento, igual que
la anulación de hoy. Una restricción única parcial no sirve igual en MySQL y en SQLite.

## 5. API

### Endpoints nuevos

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET operation-policies` | `operation-policies.index` | Las 7 operaciones con `mode`, umbrales, `available`, `label` y cuántos usuarios pueden aprobar |
| `PATCH operation-policies/{operation}` | `operation-policies.update` | La política actualizada; `422` según las reglas 11 y 13 |
| `GET operation-approvals` | `operation-approvals.index` | Paginado; filtros `status` (por defecto `pending`), `operation`, `requested_by` y fechas |
| `GET operation-approvals/{id}` | `operation-approvals.show` | Detalle con el documento resumido (número, cliente y monto) |
| `POST operation-approvals/{id}/approve` | El `approve-*` de la operación | `200` con la solicitud y el documento anulado |
| `POST operation-approvals/{id}/reject` | El `approve-*` de la operación | `200`; cuerpo `notes` obligatorio |
| `POST operation-approvals/{id}/withdraw` | Ser el solicitante | `200` (P-3) |

### Endpoints que cambian

Los 4 `…/cancel` (factura, pago, nota de crédito y retención):

* Con `none`, o sin alcanzar el umbral: sin cambios (`200`).
* Con aprobación requerida: `202`, con `message` "La anulación quedó pendiente de aprobación." y `data` con la solicitud
  (`OperationApprovalResource`).
* Errores nuevos: `409 OPERATION_APPROVAL_PENDING` y `409 OPERATION_APPROVAL_NO_APPROVER`.

Los Resources del detalle de esos 4 documentos suman `pending_approval`, con la solicitud resumida (`id`, `requested_by`,
`requested_at`) o `null`. Es una clave nueva que con `none` siempre llega en `null` (P-5).

### `error_code` nuevos

| Código | HTTP | Cuándo |
|---|---|---|
| `OPERATION_APPROVAL_PENDING` | 409 | Ya hay una solicitud pendiente para el documento |
| `OPERATION_APPROVAL_NO_APPROVER` | 409 | No hay otro usuario que pueda aprobar |
| `OPERATION_APPROVAL_SELF` | 403 | Aprobar o rechazar la propia solicitud |
| `OPERATION_APPROVAL_NOT_PENDING` | 409 | Decidir o retirar una solicitud ya resuelta |
| `OPERATION_POLICY_NO_APPROVER` | 422 | Activar `second_user` sin dos usuarios que puedan aprobar |
| `OPERATION_NOT_AVAILABLE` | 422 | Configurar una operación que todavía no existe (ninguna desde COB-07) |

Se documentan en una regla de negocio nueva, la 6.N siguiente de [`reglas-de-negocio.md`](reglas-de-negocio.md).

### Permisos

Son los de la sección "Fase 0, SEG-04" de la [matriz](matriz-permisos.md), todos del administrador: `operation-policies.*`,
`operation-approvals.index|show` y los 4 `*.approve-cancel` de las operaciones disponibles. Se crean en
`RolesAndPermissionsSeeder` y, en los talleres existentes, con una migración de taller, como en SEG-02. Los 3 permisos de
la Fase 2 se crean con su fase (P-6).

## 6. Bandeja interna

| Aviso nuevo | Destinatarios | Cuándo |
|---|---|---|
| `operation_approval_requested` | Usuarios con el permiso de aprobación de la operación, menos el solicitante | Al crear la solicitud |
| `operation_approval_decided` | El solicitante | Al aprobarla o rechazarla |

Los avisos de hoy van por rol (`config/notifications.php`). Estos van **por permiso**, porque el aprobador lo define el
permiso, no el rol.

## 7. Frontend

* **Diálogos de anular (4):** si la respuesta es `202`, se muestra el aviso "Quedó pendiente de aprobación" en lugar de
  "Anulado", se cierra el diálogo y se refresca el detalle. Los `409` nuevos se muestran con su `message`.
* **Detalle del documento:** con `pending_approval`, una insignia "Pendiente de aprobación" con quién la pidió y cuándo, y
  el botón "Anular" deshabilitado. El solicitante ve "Retirar solicitud".
* **Bandeja `/operation-approvals`** (menú, permiso `operation-approvals.index`): `DataTable` con la operación, el
  documento (con enlace), el monto, quién la pidió, cuándo y el motivo. Acciones "Aprobar" (`ConfirmDialog`) y
  "Rechazar" (`ConfirmDialog` con nota obligatoria), ocultas en las solicitudes propias. Filtro por estado.
* **Ajustes, "Autorizaciones"** (permiso `operation-policies.index`): una fila por operación con el modo, el monto mínimo
  y los días mínimos. Las 3 de la Fase 2 aparecen deshabilitadas, con "Disponible con la Fase 2". Junto a cada operación,
  cuántos usuarios pueden aprobarla. En la factura, el aviso de que la antigüedad no supera el mes de emisión.

## 8. Preguntas respondidas

El usuario aceptó todas las propuestas el 2026-12-14 (historial 2.156).

| N.º | Pregunta | Respuesta |
|---|---|---|
| P-1 | Con monto y antigüedad cargados a la vez, ¿se pide aprobación si se cumple **alguno** o solo si se cumplen **los dos**? | Alguno (O): es el control más estricto y el más fácil de explicar |
| P-2 | Al aprobar, ¿la traza del documento queda a nombre del solicitante o del aprobador? | Del solicitante, que es quien decidió anular. El aprobador queda en la solicitud y en la auditoría |
| P-3 | ¿El solicitante puede retirar su solicitud pendiente? | Sí: sin eso, un pedido por error solo se cierra con el rechazo de otro usuario |
| P-4 | Al volver una operación a `none`, ¿las solicitudes pendientes siguen esperando o se retiran solas? | Siguen esperando: la política nueva no decide sobre pedidos hechos con la anterior |
| P-5 | El plan pide que con `none` el contrato no cambie. ¿Se acepta la clave nueva `pending_approval`, siempre `null` con `none`? | Sí: solo agrega una clave y no cambia rutas, permisos, `error_code` ni códigos HTTP (el mismo criterio que SEG-03) |
| P-6 | La matriz pone los 7 permisos de aprobación en SEG-04. ¿Se crean ahora los 4 de las operaciones que existen y los otros 3 con su fase? | Sí: un permiso sin operación no tiene uso. La matriz no cambia, solo cuándo se crea cada uno |
| P-7 | ¿Las solicitudes vencen (por ejemplo, la de una factura que pasa de mes)? | No vencen. Si el documento ya no se puede anular, la aprobación falla con el error del documento y se rechaza. Sin tarea programada |

## 9. Entregas y pruebas

Una sola rama `feature/seg-04-autorizacion-adicional` con el backend y el frontend:

1. **Backend:**
   * enums y migraciones;
   * `OperationApprovalService`: decidir si hace falta aprobación, crear, aprobar, rechazar y retirar;
   * los 4 servicios de anulación separan "comprobar" de "ejecutar", para reutilizar las comprobaciones al aprobar;
   * controladores, Requests y Resources;
   * permisos y migración de taller;
   * avisos.
2. **Frontend:**
   * tipos y servicio `operationApprovalsApi`;
   * diálogos con `202`;
   * insignia y "Retirar";
   * bandeja y pantalla de Ajustes.
3. **Tests:**
   * con `none`, las 4 anulaciones responden igual que hoy (contrato);
   * con `second_user`: `202`, documento vigente, aprobación de otro usuario → anulado con la traza del solicitante;
   * autoaprobación → `403`; doble solicitud → `409`; decidir dos veces → `409`;
   * umbrales: por debajo → `200`, en el límite → `202`, con O entre los dos;
   * protección: un solo administrador → `422` al configurar y `409` al pedir tras la baja del segundo;
   * documento que cambia entre la solicitud y la aprobación → error del documento y solicitud pendiente;
   * permisos: sin `approve-cancel` → `403`;
   * migración de permisos en un taller existente;
   * la concurrencia de aprobar dos veces a la vez, sobre MySQL (script de la Fase 0);
   * Vitest de los diálogos con `202` y de la pantalla de políticas.
4. **Navegador:**
   * administrador A configura y pide, administrador B aprueba y rechaza;
   * con un solo administrador, la protección;
   * el cajero no ve la bandeja ni Ajustes.
