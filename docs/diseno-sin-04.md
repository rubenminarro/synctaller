# Diseño de SIN-04: línea de tiempo del siniestro

Diseño funcional y de datos de SIN-04, la cuarta tarea de la Fase 4 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 5, Fase 4). Reúne en una sola vista, en orden cronológico, lo que
pasó con un siniestro: sus etapas (SIN-02), las autorizaciones de la aseguradora (M6 y SIN-03), los documentos (M4), los
repartos (M8 a M10), las facturas y los pagos, más los hitos del propio siniestro. Es solo lectura: no registra nada
nuevo ni cambia ninguna regla.

**Estado:** IMPLEMENTADO el 2026-12-18 (historial 2.183; reglas 6.47). Aprobado por el usuario el 2026-12-18, con las diez
preguntas de la sección 9 respondidas según la propuesta (historial 2.182). Las diferencias con este diseño (campos
`reason`, `automatic` y `voided_label`, la retención sin rótulo de IVA y los pagos enlazados a la factura) están en el
historial 2.183.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-18) |
|---|---|
| Ficha del siniestro | `ClaimDetailPage` con datos, resumen (`ClaimSummaryCard`), etapa (`ClaimStageCard`), requisitos (`ClaimRequirementsCard`) y documentos (`ClaimDocumentsCard`). No hay una vista cronológica |
| Resumen | `ClaimSummaryService` arma bloques según el permiso de quien consulta (`claims.show`, `work-order-allocations.show`, `invoices.show`, `insurer-requirements.index`). Es el modelo a seguir |
| Fechas disponibles | Siniestro: `loss_date`, `created_at`, `inspection_scheduled_at`, `inspected_at`, `closed_at`, `cancelled_at`. Etapas: `started_at`, `ended_at`. Presupuesto: `created_at`, `insurer_sent_at` (fecha), `approved_at`. Autorización: `decided_at` (fecha), `superseded_at`, `invalidated_at`. Documento: `created_at`, `deleted_at` (baja lógica). Marca de requisito: `checked_at`. OT: `started_at`, `completed_at`. Reparto: `confirmed_at`, `superseded_at`. Factura: `issued_at`, `cancelled_at`. Nota de crédito y retención: fecha propia y `cancelled_at`. Pago: `payment_date` (fecha) y `cancelled_at`. Entrega: `delivered_at`, `cancelled_at` |
| Cierre y reapertura | `ClaimStatusService` cierra el siniestro al entregar y lo reabre al anular la entrega, borrando `closed_at`. El historial de cierres sale de las entregas de la recepción (cada una con `delivered_at` y, si se anuló, `cancelled_at`) |
| Lo que no tiene fecha | El rechazo del presupuesto y su envío al cliente no guardan fecha (solo quedan en la auditoría). Volver un requisito a `pending` borra la marca (SIN-03, P-7) |
| Interfaz | Tabler trae el componente `timeline` (`timeline-event`, `timeline-event-icon`, `timeline-event-card`) |
| Permisos | La [matriz](matriz-permisos.md), sección "Fase 4", ya fija que la línea de tiempo usa `claims.show` y muestra cada sección solo con su permiso, como el resumen. El mecánico no ve nada del siniestro |

## 2. Principios

* **Se deriva, no se registra:** la línea de tiempo se arma al consultarla con los datos que ya existen. No hay tabla
  nueva ni escritura en ningún servicio (P-1). Los siniestros anteriores a esta entrega tienen su historia completa.
* **Solo lo que tiene fecha propia:** un hecho sin fecha guardada no se inventa ni se reconstruye desde la auditoría
  (P-2).
* **Cada sección con su permiso:** quien no puede ver las facturas no ve sus eventos. La línea de tiempo no abre ningún
  dato que hoy esté cerrado para ese rol.
* **El frontend no calcula:** el orden, los textos, los importes y la indicación del IVA los da la API.

## 3. Reglas propuestas

1. **Qué entra (P-3):** los eventos de la tabla de la sección 4, de todos los presupuestos, OT y facturas de la recepción
   del siniestro (los mismos que el resumen, complementarios incluidos), más los del propio siniestro.
2. **Los anulados se muestran (P-4):** un documento anulado o sustituido deja dos eventos: el alta y la anulación (o
   sustitución), con el motivo cuando lo hay. El alta se marca como "Anulada" o "Sustituida" para que no se lea como
   vigente.
3. **Cierre y reapertura:** cada entrega de la recepción da el evento "Siniestro cerrado (entrega ENT-…)" en su
   `delivered_at`; si la entrega se anuló, el evento "Siniestro reabierto (entrega anulada)" en su `cancelled_at`. La
   cancelación del siniestro sale de `cancelled_at`, con su motivo.
4. **Fecha y orden:** cada evento tiene `occurred_on` (fecha del taller) y `occurred_at` (fecha y hora, o `null` cuando el
   dato es solo una fecha: autorización, envío a la aseguradora, pago, nota de crédito, retención y fecha del siniestro).
   Se ordena del más reciente al más antiguo (P-5): por fecha y, dentro del mismo día, por la hora o, si no la tiene, por
   el momento en que se registró el dato.
5. **Responsable:** el usuario que registró el hecho, cuando el dato lo guarda (`started_by`, `registered_by`,
   `uploaded_by`, `checked_by`, `confirmed_by`, `issued_by`, `created_by`); si no, `null` ("Automático" en los cierres
   por entrega o cancelación).
6. **Importes (P-6):** los eventos con dinero llevan el importe y si incluye el IVA (`amount_includes_tax`): la
   autorización y el reparto van sin IVA; la factura, la nota de crédito, la retención y el pago, con IVA. La interfaz lo
   rotula en cada evento.
7. **Permisos (matriz, sección "Fase 4"):** la ruta exige `claims.show`. Cada categoría de la sección 4 se incluye solo si
   quien consulta tiene su permiso; la respuesta informa qué categorías se incluyeron (`categories`), para que la
   interfaz no confunda "sin permiso" con "sin eventos". El enlace a cada documento se muestra solo con el permiso de su
   detalle.
8. **Cualquier estado:** la línea de tiempo se consulta con el siniestro abierto, cerrado o cancelado.
9. **Sin paginar (P-7):** un siniestro tiene decenas de eventos. La API los devuelve todos; el filtro por categoría es de
   la interfaz.

## 4. Eventos

| Categoría | Evento | Fecha | Permiso |
|---|---|---|---|
| `claim` | Fecha del siniestro | `loss_date` | `claims.show` |
| `claim` | Siniestro registrado | `created_at` | `claims.show` |
| `claim` | Inspección programada / realizada | `inspection_scheduled_at` / `inspected_at` | `claims.show` |
| `claim` | Siniestro cerrado / reabierto (regla 3) | Entregas: `delivered_at` / `cancelled_at` | `claims.show` |
| `claim` | Siniestro cancelado, con motivo | `cancelled_at` | `claims.show` |
| `stage` | Etapa iniciada / cerrada, con motivo de espera y próximo seguimiento | `started_at` / `ended_at` | `claim-stages.index` |
| `budget` | Presupuesto creado (inicial o complementario) / enviado a la aseguradora / aprobado | `created_at` / `insurer_sent_at` / `approved_at` | `claims.show` (como el bloque del resumen) |
| `authorization` | Autorización registrada (versión, resultado, total autorizado, vigencia y líneas rechazadas o recortadas con su motivo) / sustituida / invalidada | `decided_at` / `superseded_at` / `invalidated_at` | `insurer-authorizations.index` |
| `document` | Documento subido / dado de baja, con motivo | `created_at` / `deleted_at` | `claim-documents.index` |
| `requirement` | Requisito marcado como cumplido o no corresponde | `checked_at` | `insurer-requirements.index` |
| `work_order` | OT iniciada / completada | `started_at` / `completed_at` | `work-orders.show` |
| `allocation` | Reparto confirmado (porciones de la aseguradora, del dueño y del taller) / sustituido | `confirmed_at` / `superseded_at` | `work-order-allocations.show` |
| `invoice` | Factura emitida (destinatario: aseguradora o cliente) / anulada | `issued_at` / `cancelled_at` | `invoices.show` |
| `invoice` | Nota de crédito / retención registrada / anulada | Su fecha / `cancelled_at` | `invoices.show` |
| `payment` | Pago registrado / anulado | `payment_date` / `cancelled_at` | `payments.show` |

Quedan fuera, por no tener fecha propia (P-2): el envío del presupuesto al cliente, su rechazo, las respuestas del
cliente a los extras y los requisitos que volvieron a `pending`. Los borradores de factura y de reparto no son eventos
hasta emitirse o confirmarse.

## 5. Datos

Sin migraciones ni permisos nuevos (P-1). Un servicio `ClaimTimelineService` arma los eventos con una consulta por
categoría (con `with` para evitar consultas por fila) y los ordena. Un enum `ClaimTimelineCategory` da las categorías y sus
permisos.

## 6. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET claims/{claim}/timeline` | `claims.show` | `{ categories, events }` |

Cada evento:

```json
{
  "key": "invoice-12-issued",
  "category": { "value": "invoice", "label": "Facturación" },
  "type": "invoice_issued",
  "title": "Factura 001-001-0000123 emitida",
  "description": "A la aseguradora · OT-000045 · Crédito",
  "occurred_on": "2026-12-10",
  "occurred_at": "2026-12-10T15:32:00-03:00",
  "user_name": "Cajera Uno",
  "amount": "1500000.00",
  "amount_includes_tax": true,
  "voided": false,
  "link": { "kind": "invoice", "id": 12 }
}
```

`voided` marca el alta de un documento anulado o sustituido (regla 2). `link` es `null` cuando quien consulta no tiene el
permiso del detalle. Sin `error_code` nuevos: sin `claims.show` responde `403 FORBIDDEN` y un siniestro inexistente
`404 RESOURCE_NOT_FOUND`. Ningún contrato existente cambia.

## 7. Interfaz

* **Ficha del siniestro:** tarjeta **"Línea de tiempo"** (P-8) al final, con el componente `timeline` de Tabler: un ícono
  y un color por categoría (clases de Tabler, que respetan el tema claro y oscuro), título, descripción, fecha (con hora
  cuando la hay), responsable, importe con la leyenda "con IVA" o "sin IVA" y el enlace al documento.
* **Filtro por categoría:** botones con las categorías que trae `categories`; por defecto, todas.
* **Anulados:** el alta de un documento anulado o sustituido va tachada o atenuada, con la insignia "Anulada" o
  "Sustituida".
* Estados de carga, vacío y error con los componentes de `src/components/ui`.

Una sola entrega (P-9): servicio, ruta y tarjeta.

Fuera de alcance:

* Registrar eventos manuales o comentarios en la línea de tiempo.
* Reconstruir hechos sin fecha desde la auditoría (P-2).
* Exportar la línea de tiempo a PDF o CSV (P-10).
* La regresión de R-1 (SIN-05) y los indicadores de aseguradoras (ASE-03).

## 8. Riesgos

* **Rendimiento:** son unas quince consultas por pedido, acotadas a una recepción. Se prueba la cantidad de consultas
  para que no crezca con la cantidad de eventos.
* **Fechas sin hora:** un pago del día puede quedar antes o después de la factura del mismo día según cuándo se registró.
  Se acepta: la regla 4 lo hace estable.
* **Datos que cambian:** el nombre de un requisito o de un usuario se muestra como está hoy, no como era entonces (igual
  que en la lista de control de SIN-03).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿De dónde salen los eventos? | Se derivan de las tablas existentes al consultar, sin tabla nueva | Una tabla `claim_events` que cada servicio escribe (solo tendría la historia desde esta entrega) |
| P-2 | ¿Qué pasa con los hechos sin fecha propia (rechazo del presupuesto, requisito vuelto a pendiente)? | Quedan fuera | Reconstruirlos desde la auditoría |
| P-3 | ¿Qué eventos entran? | Los de la sección 4: lo que pide el plan (etapas, autorizaciones, documentos, repartos, facturas y pagos) más los hitos del siniestro, los presupuestos, las OT y los requisitos | Solo las seis categorías del plan |
| P-4 | ¿Se muestran los documentos anulados o sustituidos? | Sí: el alta, marcada, y la anulación con su motivo | Ocultarlos y mostrar solo lo vigente |
| P-5 | ¿En qué orden? | Del más reciente al más antiguo | Del más antiguo al más reciente |
| P-6 | ¿Los eventos muestran importes? | Sí, con la indicación del IVA | No: solo el hecho y el enlace al documento |
| P-7 | ¿Se pagina? | No: se devuelven todos | Paginada, de a 50 |
| P-8 | ¿Dónde va? | Tarjeta al final de la ficha del siniestro | Pestaña aparte dentro de la ficha |
| P-9 | ¿Cómo se entrega? | Todo SIN-04 en una entrega y una rama | — |
| P-10 | ¿Se exporta? | No en esta entrega | PDF de la línea de tiempo, para enviar a la aseguradora |

## 10. Pruebas y documentación

**Backend:** cada categoría con sus eventos y fechas; orden con eventos con y sin hora el mismo día; documentos anulados
y sustituidos (alta marcada y anulación con motivo); cierre y reapertura por una entrega anulada y otra vigente;
siniestro cancelado; presupuestos complementarios y facturas a la aseguradora y al cliente; eventos de otra recepción o de
OT canceladas que no corresponden; permisos por rol (cada categoría según su permiso, `categories` y `link` en `null`; el
mecánico y el depósito reciben `403`); la cantidad de consultas no crece con los eventos. También sobre MySQL.

**Frontend:** Vitest de la tarjeta (orden, filtro por categoría, leyenda del IVA, anulados marcados, enlaces según el
permiso), ESLint y build. Revisión en el navegador con el administrador (todo), la recepcionista y el jefe de taller,
el cajero (con facturas y pagos) y el mecánico para el `403`.

**Documentación:** reglas de negocio (sección nueva 6.47), historial (diseño y entrega), módulos, matriz de permisos (la
nota de SIN-04 pasa a "implementado"), plan y roadmap. Este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
