# Diseño de COB-05 y COB-06: estado de cuenta del cliente y gestiones de cobranza

Diseño funcional y de datos de las tareas COB-05 y COB-06 de la Fase 2A de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 2). Cierran la Fase 2A después de la caja
([diseño de COB-01 a COB-04](diseno-cob-caja.md)). El estado de cuenta se apoya en los movimientos financieros de FAC-07
(historial 2.167). La aseguradora tiene su propio estado de cuenta (ASE-01) y su propia cobranza (ASE-02), que
reutilizan lo de este diseño.

**Estado:** APROBADO por el usuario el 2026-12-17, con las ocho preguntas de la sección 9 respondidas según la propuesta
(historial 2.172). COB-05 implementada el 2026-12-17 (historial 2.173), con los parámetros del período llamados
`date_from` y `date_to`, como en los reportes; regla 6.42. COB-06 implementada el 2026-12-17 (historial 2.174), con un
endpoint más para elegir el responsable (`GET collection-actions/assignees`); regla 6.43. IMPLEMENTADO.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-17) |
|---|---|
| Movimientos del cliente | `FinancialLedgerQuery::forClient(Client, ?desde, ?hasta)` (FAC-07) es de solo lectura. Devuelve `opening_balance`, `movements` (fecha, tipo, documento, factura, descripción, debe, haber y saldo acumulado), `total_debit`, `total_credit` y `closing_balance`. Los documentos anulados suman un contramovimiento en la fecha de la anulación. No tiene endpoint, pantalla, PDF ni CSV |
| Cuentas por cobrar | `GET reports/receivables` (`reports.receivables`; lo tienen el administrador y el cajero) da los saldos a hoy por destinatario y por cliente, con lo vencido y los días de atraso. Con `client_id` lista además las facturas abiertas. Exporta a CSV y PDF con `ReportExportService` |
| Exportación | Los reportes responden JSON, `?format=csv` o `?format=pdf` con el mismo `ReportController::report`. Los comprobantes usan `DocumentPdfService` (con el logo) |
| Bandeja interna | `InternalNotificationService` envía por rol (`config/notifications.php`) o a un usuario concreto (las decisiones de SEG-04 van al solicitante). El comando diario `notifications:send-reminders --due` (`NotificationReminderService`) corre a la hora de cada taller y ya avisa de las cuentas por pagar y los timbrados |
| Ficha del cliente | `ClientDetailPage` (`/clients/:id`) |
| Permisos | La [matriz](matriz-permisos.md), sección "Fase 2A", ya fija `clients.statement` y `collection-actions.index`, `.store` y `.update` para el administrador y el cajero. Todavía no existe ninguno |
| Baja del cliente | `ClientService::delete` rechaza con `409` a un cliente que tiene vehículos, recepciones o facturas |

## 2. Principios

* **Ningún saldo nuevo:** el estado de cuenta muestra lo que calcula `FinancialLedgerQuery`, y su saldo a hoy coincide
  con la suma de `Invoice::balance()` y con el reporte de cuentas por cobrar. No se guardan movimientos.
* **Una gestión de cobranza es un registro de lo que pasó, no un documento financiero:** no cambia saldos, facturas ni
  pagos.
* **El frontend no calcula:** saldos, vencimientos y el estado de una promesa de pago los da la API.

## 3. Reglas propuestas: estado de cuenta (COB-05)

1. **Qué muestra:** para un cliente y un período, el saldo anterior, los movimientos con su saldo acumulado, los totales
   de debe y haber, y el saldo final (FAC-07, sin cambios). Montos con IVA, en guaraníes.
2. **Período:** `from` y `to` son opcionales, y `to` no puede ser anterior a `from`. Lo anterior a `from` se resume en el
   saldo anterior. El período que propone la pantalla se decide en P-2.
3. **Facturas pendientes (P-3):** debajo de los movimientos, las facturas con saldo a hoy, con su vencimiento, los días de
   atraso y el saldo. Usa el mismo cálculo que `ReportService::receivables` con `client_id`, sin pedir el permiso del
   reporte. Arriba, el resumen: saldo total, vencido y la factura más atrasada.
4. **Formatos:** JSON para la pantalla, `?format=csv` y `?format=pdf`, con el mecanismo de los reportes. El PDF lleva el
   logo y los datos del taller, los del cliente (documento y dirección), el período y la fecha de emisión, con la leyenda
   "Documento informativo, sin valor fiscal".
5. **Aseguradoras:** el estado de cuenta de un cliente vinculado a una aseguradora funciona igual (FAC-07 ya lo permite).
   Los datos del siniestro y el reparto llegan con ASE-01.
6. **Sin envío por email** en esta entrega (P-4).

## 4. Reglas propuestas: gestiones de cobranza (COB-06)

7. **Una gestión** registra un contacto con el cliente por una deuda: el cliente, la factura (opcional: sin factura, la
   gestión es por la deuda total), la fecha y hora del contacto, el canal, el resultado, la persona contactada (opcional)
   y las notas.
8. **Canal:** `phone` (llamada), `whatsapp`, `email`, `in_person` (en persona) u `other`.
9. **Resultado:** `promise` (promesa de pago), `contacted` (contactado, sin promesa), `no_answer` (no contesta),
   `dispute` (reclama o no reconoce la deuda), `wrong_contact` (dato de contacto erróneo) u `other`.
10. **Promesa:** con el resultado `promise`, el importe y la fecha prometidos son obligatorios. El importe es un entero
    mayor que cero (guaraníes). Con otro resultado, los dos van vacíos (`422 VALIDATION_ERROR`).
11. **Estado de la promesa (P-5), derivado por el backend:**
    * `pending`: la fecha prometida todavía no pasó;
    * `kept` (cumplida): los pagos y retenciones vigentes del cliente (o de la factura, si la gestión tiene una) con fecha
      entre la gestión y la fecha prometida suman al menos el importe prometido;
    * `broken` (incumplida): pasó la fecha y no se cumplió.
12. **Próximo contacto y responsable:** son opcionales. El responsable es un usuario activo con
    `collection-actions.store` y, si no se indica, es quien registra. Sin fecha de próximo contacto no hay seguimiento.
13. **Seguimiento (P-6):** una gestión con próximo contacto queda con el seguimiento `pending`. Pasa a `done` cuando se
    registra una gestión nueva del mismo cliente (se cierran todos sus seguimientos pendientes) o cuando un usuario lo
    marca hecho. Un seguimiento hecho no vuelve a `pending`.
14. **Recordatorio en la bandeja interna:** el comando diario avisa al responsable de cada seguimiento `pending` cuya
    fecha llegó, una sola vez por gestión (`reminded_at`). El aviso lleva el cliente, el saldo a hoy y el enlace a la
    ficha. Tipo nuevo: `collection_follow_up`.
15. **Edición (P-7):** se pueden cambiar las notas, la persona contactada, el próximo contacto, el responsable y marcar el
    seguimiento como hecho. El cliente, la factura, la fecha, el canal, el resultado y la promesa no cambian: si fueron
    un error, se registra otra gestión. Se audita (`Auditable`). No hay baja: la matriz no prevé
    `collection-actions.destroy`.
16. **Factura:** tiene que ser del mismo cliente y estar emitida (`422 VALIDATION_ERROR` en `invoice_id`).
17. **Clientes sin deuda:** se puede registrar una gestión aunque el saldo sea cero (por ejemplo, la confirmación de un
    pago). La pantalla muestra el saldo a hoy para que se vea.
18. **Baja del cliente:** un cliente con gestiones no se puede eliminar. Se suma a la condición de `ClientService::delete`,
    con el mismo `409`.

## 5. Datos

Migraciones de taller desde la `000095`.

### `collection_actions`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `client_id` | FK | Índice con `contacted_at` |
| `invoice_id` | FK, null | |
| `contacted_at` | datetime | Por defecto, ahora; no puede ser futura |
| `channel` | string | Regla 8 |
| `result` | string | Regla 9 |
| `contact_name` | string(120), null | |
| `notes` | text, null | |
| `promised_amount` | decimal(14,2), null | Igual que `payments.amount` |
| `promised_date` | date, null | |
| `next_contact_date` | date, null | |
| `assigned_to` | FK a usuarios, null | Responsable del seguimiento |
| `follow_up_status` | string, null | `pending` o `done`; `null` sin próximo contacto |
| `follow_up_done_at`, `follow_up_done_by` | datetime, FK, null | |
| `reminded_at` | datetime, null | Recordatorio enviado (regla 14) |
| `created_by` | FK | |
| `created_at`, `updated_at` | timestamps | |

Modelo `CollectionAction` con `Auditable`. Enums `CollectionChannel`, `CollectionResult` y `PromiseStatus`. Una migración
de permisos crea `clients.statement` y `collection-actions.index`, `.store` y `.update`, y los da al cajero (el
administrador los tiene todos), como en la `000094`.

## 6. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET clients/{client}/statement` | `clients.statement` | Estado de cuenta (reglas 1 a 3). Filtros `from` y `to`; `?format=csv` y `?format=pdf` |
| `GET collection-actions` | `collection-actions.index` | Paginado. Filtros: cliente, factura, resultado, responsable, estado del seguimiento, estado de la promesa, `follow_up_until` (seguimientos con fecha hasta ese día) y fechas del contacto |
| `GET collection-actions/{id}` | `collection-actions.index` | La gestión con el cliente, la factura, el responsable y el estado de la promesa |
| `POST collection-actions` | `collection-actions.store` | `201`; cierra los seguimientos pendientes del cliente (regla 13) |
| `PATCH collection-actions/{id}` | `collection-actions.update` | `200`; solo los campos de la regla 15, más `follow_up_done: true` |

`GET clients/{client}/collection-actions` no hace falta: es el filtro por cliente del listado.

Sin `error_code` nuevos: los errores son de validación (`422 VALIDATION_ERROR` por campo) o los globales. No cambia
ningún contrato existente, salvo el `409` de la baja del cliente, que suma un caso con el mismo código.

## 7. Interfaz

* **Ficha del cliente** (`/clients/:id`):
  * tarjeta **"Estado de cuenta"** (con `clients.statement`): el resumen (saldo, vencido), el período, la tabla de
    movimientos con su saldo, las facturas pendientes y los botones CSV y PDF (`downloadFile`);
  * tarjeta **"Gestiones de cobranza"** (con `collection-actions.index`): el historial, con el estado de la promesa y el
    seguimiento, y "Registrar gestión" (`FormModal`; los campos de promesa aparecen con el resultado "Promesa de pago").
* **Cobranza** (`/collections`, `collection-actions.index`): la agenda. Arriba, los seguimientos pendientes hasta hoy, con
  el filtro "Míos" (por defecto) o "Todos", y las promesas incumplidas. Debajo, el listado de gestiones con sus filtros.
  Desde cada fila: abrir el cliente, registrar la gestión siguiente y marcar el seguimiento como hecho.
* **Cuentas por cobrar** (reporte): en la tabla de clientes, un enlace a la ficha del cliente.
* **Menú:** "Cobranza", en el grupo de cobros.

## 8. Entregas

Propuesta (P-1):

1. **COB-05:** estado de cuenta (endpoint, PDF, CSV y la tarjeta en la ficha). Se puede usar sola.
2. **COB-06:** gestiones, seguimiento, recordatorio y la pantalla "Cobranza".

Fuera de alcance:

* Envío del estado de cuenta por email (P-4) o por WhatsApp (pendiente sin fase).
* El estado de cuenta y la cobranza por aseguradora (ASE-01 y ASE-02).
* Saldos a favor y anticipos (Fase 2B).
* Gestiones automáticas (por ejemplo, registrar como gestión los avisos de cobro que ya se envían por email).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cómo se entrega? | COB-05 y después COB-06, cada una en su rama (sección 8) | Las dos juntas |
| P-2 | ¿Qué período propone la pantalla del estado de cuenta? | Los últimos 3 meses, con el saldo anterior; editable | Toda la historia del cliente; o el mes en curso |
| P-3 | ¿El estado de cuenta incluye las facturas pendientes con su vencimiento? | Sí, debajo de los movimientos, con el resumen de saldo y vencido arriba | Solo los movimientos, como FAC-07 |
| P-4 | ¿Se envía el estado de cuenta por email al cliente desde el sistema? | No en esta entrega: se descarga el PDF y se envía por fuera | Sí, con un botón "Enviar por email" y su registro en los avisos al cliente |
| P-5 | ¿El sistema marca si una promesa de pago se cumplió? | Sí, derivado de los pagos y retenciones entre la gestión y la fecha prometida (regla 11) | No: solo se muestra la fecha prometida, y la persona decide |
| P-6 | ¿Cuándo se cierra un seguimiento pendiente? | Al registrar otra gestión del mismo cliente, o a mano | Solo a mano |
| P-7 | ¿Qué se puede editar de una gestión? | Notas, contacto, próximo contacto, responsable y el seguimiento; lo demás es fijo (regla 15) | Todo, auditado; o nada (inmutable, como los documentos) |
| P-8 | ¿Quién recibe el recordatorio del seguimiento? | El responsable (o quien registró, si no hay responsable) | Todos los usuarios con `collection-actions.index` |

## 10. Pruebas y documentación

**Backend:**

* COB-05: el saldo final del estado de cuenta coincide con el reporte de cuentas por cobrar del cliente; período con saldo
  anterior; `to` anterior a `from` rechazado; facturas pendientes con su atraso; CSV y PDF; un cliente de aseguradora;
  permisos por rol (administrador y cajero sí, recepcionista `403`).
* COB-06: validación de la promesa según el resultado; factura de otro cliente o en borrador rechazada; responsable sin
  permiso rechazado; estado de la promesa (`pending`, `kept` con pagos parciales que suman, `broken`, un pago anulado no
  cuenta); cierre de seguimientos al registrar otra gestión; edición limitada a los campos permitidos; recordatorio una
  sola vez y al responsable; baja de un cliente con gestiones rechazada; auditoría; permisos por rol. También sobre MySQL.

**Frontend:** Vitest de la tarjeta del estado de cuenta (el request con el período) y del formulario de la gestión (los
campos de promesa según el resultado), ESLint y build. Revisión en el navegador con el administrador y el cajero, y la
recepcionista para el `403`.

**Documentación:** reglas de negocio (secciones nuevas de estado de cuenta y de cobranza), historial, módulos, matriz de
permisos, plan y roadmap. Este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
