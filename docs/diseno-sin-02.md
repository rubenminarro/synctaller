# Diseño de SIN-02: etapas del siniestro

Diseño funcional y de datos de la tarea SIN-02, la segunda de la Fase 4 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 5, Fase 4). Agrega el seguimiento operativo del siniestro: en qué
etapa está, desde cuándo, quién la lleva, qué se espera y cuándo hay que volver a mirarlo. Sigue la decisión D-12 del plan:
las etapas se registran a mano, el sistema sugiere una y señala la diferencia, y la etapa abierta se cierra sola al cerrar o
cancelar el siniestro. La línea de tiempo (SIN-04) usará estos registros.

**Estado:** IMPLEMENTADO el 2026-12-17 (historial 2.179; reglas 6.45). Aprobado por el usuario el 2026-12-17, con las nueve
preguntas de la sección 9 respondidas según la propuesta (historial 2.178).

## 1. Punto de partida

| Tema | Situación en el código (2026-12-17) |
|---|---|
| Estado del siniestro | `open`, `closed` o `cancelled`. `ClaimStatusService` lo cierra al entregar la recepción, lo reabre al anular la entrega y lo cancela con la recepción. `ClaimService::cancel` lo cancela a mano (con motivo) |
| Seguimiento operativo | No existe. Lo más cercano son las alertas de `ClaimSummaryService` (deducible desconocido, OT sin reparto confirmado, porciones sin facturar) |
| Datos que permiten deducir dónde está | El perito (`inspection_scheduled_at`, `inspected_at`), los presupuestos con ítems de la aseguradora y su envío (SIN-01), la autorización vigente (M6), la aceptación del dueño, las OT y su estado, y la entrega |
| Documentos | `claim_documents` (M4): privados, por tipo (`loss_report`, `adjuster_report`, `authorization`, `photo`, …), con baja lógica |
| Pantallas | `ClaimsPage` (`/claims`, listado) y `ClaimDetailPage` (`/claims/:id`: datos, resumen económico y documentos) |
| Permisos | La [matriz](matriz-permisos.md), sección "Fase 4", ya fija `claim-stages.index` (administrador, recepcionista, jefe de taller y cajero) y `claim-stages.store` y `.update` (administrador, recepcionista y jefe de taller). Todavía no existen. El mecánico no ve nada del siniestro |

## 2. Principios

* **La etapa no cambia el estado** (plan, principio 5 de la arquitectura): ninguna etapa abre, cierra ni cancela el
  siniestro, ni bloquea presupuestos, OT, facturas o la entrega.
* **Registro, no flujo:** la etapa la registra una persona (D-12). La sugerencia del sistema solo señala una diferencia.
* **Solo con el siniestro abierto:** un siniestro cerrado o cancelado no tiene etapa abierta.
* **El frontend no calcula:** la etapa sugerida, los atrasos y la duración los da la API.

## 3. Reglas propuestas: etapas

1. **Catálogo fijo (P-2)**, enum `ClaimStage`:

   | Valor | Etapa | Para qué |
   |---|---|---|
   | `inspection` | Inspección del perito | El vehículo espera al perito |
   | `quote` | Presupuesto | El taller arma el presupuesto |
   | `insurer_authorization` | Autorización de la aseguradora | Se espera la respuesta de la aseguradora (inicial o complementario) |
   | `owner_acceptance` | Aceptación del dueño | Se espera que el dueño acepte su parte |
   | `parts` | Espera de repuestos | La reparación espera repuestos |
   | `repair` | Reparación | El vehículo está en reparación |
   | `billing` | Facturación y entrega | Trabajo terminado: falta facturar, cobrar la parte del dueño o entregar |
   | `other` | Otra | Cualquier otra espera, con notas obligatorias |

2. **Una etapa abierta por siniestro:** registrar una etapa nueva cierra la abierta con la fecha de inicio de la nueva
   (`end_reason = next_stage`). También se puede cerrar la abierta sin abrir otra (`end_reason = manual`).
3. **Datos de cada etapa:** la etapa, el inicio (por defecto ahora; no futuro ni anterior al inicio de la etapa abierta ni
   al alta del siniestro), el responsable, las notas, a quién se espera (`waiting_on`, opcional: `insurer`, `adjuster`,
   `owner`, `supplier`, `workshop`, `other`), el próximo seguimiento (fecha, opcional, hoy o después) y los documentos del
   siniestro que la respaldan (P-6). Al cerrar: el fin y quién la cerró.
4. **Responsable:** un usuario no dado de baja con `claim-stages.store`. Si no se indica, quien registra.
5. **Solo con el siniestro abierto:** registrar, editar o cerrar una etapa de un siniestro cerrado o cancelado:
   `422 CLAIM_STAGE_CLAIM_NOT_OPEN`.
6. **Edición (P-5):** de la etapa abierta se pueden cambiar el responsable, las notas, a quién se espera, el próximo
   seguimiento y los documentos. La etapa y el inicio no cambian: si fueron un error, se registra la etapa correcta (y la
   equivocada queda con su duración real). Una etapa cerrada no se modifica (`422 CLAIM_STAGE_CLOSED`). Se audita
   (`Auditable`). No hay baja.
7. **Cierre automático (D-12):** al cerrar el siniestro (entrega de la recepción) o cancelarlo (a mano o con la recepción),
   la etapa abierta se cierra en la misma transacción de `ClaimStatusService` o `ClaimService::cancel`, con
   `end_reason = claim_closed` o `claim_cancelled`.
8. **Reapertura (P-4):** si se anula la entrega y el siniestro vuelve a `open`, la etapa que se cerró con `claim_closed`
   se reabre (fin vacío). Si no había ninguna, el siniestro queda sin etapa.
9. **Siniestros existentes (P-7):** quedan sin etapa. El tablero los muestra como "Sin etapa", con la sugerencia.

## 4. Reglas propuestas: etapa sugerida y tablero

10. **Etapa sugerida (P-3)**, derivada de los datos, la primera regla que se cumple:
    1. hay un presupuesto enviado o aprobado con ítems de la aseguradora y sin autorización vigente →
       `insurer_authorization`;
    2. hay un presupuesto enviado sin aprobar → `owner_acceptance`;
    3. hay un presupuesto aprobado sin OT, o una OT pendiente, en curso o pausada → `repair`;
    4. hay OT y todas están terminadas → `billing`;
    5. ningún presupuesto se envió: sin `inspected_at` → `inspection`; con él → `quote`.

    `parts` y `other` nunca se sugieren. Solo se calcula con el siniestro abierto.
11. **Diferencia:** si la etapa abierta no es la sugerida (o no hay etapa), la API lo marca (`stage_mismatch`) y la pantalla
    muestra "El sistema sugiere: …" con un botón para registrarla. Nunca la cambia sola.
12. **Atraso del seguimiento:** `follow_up_overdue` cuando el próximo seguimiento de la etapa abierta ya pasó. Lo calcula la
    API con la fecha del taller.
13. **Tablero (P-8):** los siniestros abiertos agrupados por etapa abierta (con "Sin etapa" al principio), con la
    aseguradora, el vehículo, el responsable, los días en la etapa, el próximo seguimiento (los atrasados primero) y la
    marca de diferencia. Filtros: "Míos" o "Todos", aseguradora y solo atrasados.
14. **Sin recordatorio en esta entrega (P-9):** el próximo seguimiento se ve en el tablero, sin aviso en la bandeja.

## 5. Datos

Migraciones de taller desde la `000099`.

### `claim_stage_events`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `claim_id` | FK | `restrictOnDelete`; índice con `ended_at` |
| `stage` | string(30) | Regla 1 |
| `started_at` | datetime | Regla 3 |
| `ended_at` | datetime, null | `null` = abierta |
| `end_reason` | string(20), null | `next_stage`, `manual`, `claim_closed`, `claim_cancelled` |
| `assigned_to` | FK a usuarios | Responsable (regla 4) |
| `waiting_on` | string(20), null | Regla 3 |
| `next_follow_up_date` | date, null | Índice |
| `notes` | text, null | Obligatorias con `other` |
| `started_by`, `ended_by` | FK a usuarios, null | `ended_by` vacío en los cierres automáticos |
| `created_at`, `updated_at` | timestamps | |

### `claim_stage_event_documents` (P-6)

| Columna | Tipo | Notas |
|---|---|---|
| `claim_stage_event_id` | FK | `cascadeOnDelete` |
| `claim_document_id` | FK | `restrictOnDelete`; documento del mismo siniestro, no dado de baja |
| | | Único (los dos) |

Modelo `ClaimStageEvent` con `Auditable`. Enums `ClaimStage`, `ClaimStageEndReason` y `ClaimStageWaitingOn`. Una
migración de permisos crea `claim-stages.index`, `.store` y `.update` y los da según la matriz (como la `000097`).

La unicidad de "una etapa abierta por siniestro" se controla en el servicio con bloqueo del siniestro (`lockForUpdate`),
como el resto de los cambios del siniestro.

## 6. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET claims/{claim}/stages` | `claim-stages.index` | Las etapas del siniestro (la abierta primero), la sugerida, `stage_mismatch` y `follow_up_overdue` |
| `POST claims/{claim}/stages` | `claim-stages.store` | `201`; cierra la abierta (regla 2) |
| `PATCH claims/{claim}/stages/{stage}` | `claim-stages.update` | `200`; solo la etapa abierta y los campos de la regla 6 |
| `POST claims/{claim}/stages/{stage}/close` | `claim-stages.update` | `200`; cierre manual |
| `GET claim-stages/board` | `claim-stages.index` | Siniestros abiertos con su etapa abierta, la sugerida y los marcadores. Filtros: `assigned_to`, `insurer_id`, `overdue` |
| `GET claim-stages/assignees` | `claim-stages.store` | Usuarios que pueden ser responsables (como `collection-actions/assignees`) |
| `GET claims`, `GET claims/{id}` | `claims.index`, `.show` | Aditivo: `current_stage` (etapa, inicio, responsable, próximo seguimiento), solo con `claim-stages.index` |

`error_code` nuevos: `CLAIM_STAGE_CLAIM_NOT_OPEN` y `CLAIM_STAGE_CLOSED` (los dos `422`). Los datos inválidos responden
`422 VALIDATION_ERROR` por campo. No cambia ningún contrato existente.

## 7. Interfaz

* **Ficha del siniestro** (`/claims/:id`): tarjeta **"Etapa"** (con `claim-stages.index`): la etapa abierta con su
  responsable, días, a quién se espera y el próximo seguimiento (en rojo si está atrasado); la sugerencia si es distinta;
  los botones "Cambiar etapa", "Editar" y "Cerrar etapa" (con `claim-stages.store` y `.update`, solo con el siniestro
  abierto); y el historial de etapas con su duración. Formularios en `FormModal`; los documentos se eligen entre los del
  siniestro.
* **Tablero** (`/claims/board`, `claim-stages.index`): la sección 4, regla 13, en columnas por etapa (en el móvil, una
  lista agrupada). Desde cada tarjeta se abre el siniestro.
* **Listado de siniestros:** columna "Etapa" con su insignia y el atraso.
* **Menú:** "Tablero de siniestros", debajo de "Siniestros".

## 8. Entregas

Una sola entrega (P-1): datos, API, cierre automático, sugerencia, tablero y pantallas.

Fuera de alcance:

* Recordatorios en la bandeja interna (P-9).
* Etapas posteriores a la entrega (la cobranza a la aseguradora es ASE-02).
* Tiempos promedio por etapa en los reportes (ASE-03 o un reporte aparte).
* La línea de tiempo completa del siniestro (SIN-04).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cómo se entrega? | Todo SIN-02 en una entrega y una rama | Dos: etapas en la ficha primero; tablero después |
| P-2 | ¿Qué etapas hay? | Las ocho de la regla 1, fijas en el código | Un catálogo editable por el taller (ABM) |
| P-3 | ¿El sistema sugiere la etapa? | Sí, con las reglas 10 y 11: solo la señala; la persona decide | No sugerir: solo el registro manual |
| P-4 | ¿Qué pasa al anular la entrega y reabrirse el siniestro? | Se reabre la etapa que se cerró con la entrega | El siniestro queda sin etapa y se registra una nueva |
| P-5 | ¿Qué se puede editar de una etapa? | De la abierta: responsable, notas, a quién se espera, próximo seguimiento y documentos; la etapa y el inicio son fijos; las cerradas no se tocan | Todo, auditado, también las cerradas |
| P-6 | ¿Cómo se adjuntan documentos a una etapa? | Se eligen entre los documentos del siniestro (sin subir archivos nuevos desde la etapa) | Subir archivos propios de la etapa |
| P-7 | ¿Qué pasa con los siniestros abiertos que ya existen? | Quedan "Sin etapa", con la sugerencia, hasta que alguien la registre | Crearles la etapa sugerida al migrar |
| P-8 | ¿Cómo es el tablero? | Columnas por etapa, con "Míos" o "Todos", aseguradora y atrasados | Una lista con filtro por etapa |
| P-9 | ¿Hay recordatorio del próximo seguimiento? | No en esta entrega: se ve en el tablero | Sí, en la bandeja del responsable, como los seguimientos de cobranza (COB-06) |

## 10. Pruebas y documentación

**Backend:** registrar una etapa y cerrar la anterior; cierre manual; inicio futuro o anterior a la etapa abierta rechazado;
`other` sin notas rechazado; responsable sin permiso rechazado; documentos de otro siniestro o dados de baja rechazados;
edición limitada a la etapa abierta y a sus campos; siniestro cerrado o cancelado (`CLAIM_STAGE_CLAIM_NOT_OPEN`); cierre
automático al entregar, al cancelar el siniestro y al cancelar la recepción; reapertura al anular la entrega; ninguna etapa
cambia `claims.status` (aceptación del plan); cada regla de la sugerencia, con un complementario sin autorizar durante la
reparación; atraso del seguimiento; tablero con sus filtros; auditoría; permisos por rol (el mecánico y el depósito no ven
nada; el cajero solo consulta). También sobre MySQL.

**Frontend:** Vitest del formulario de la etapa (el cuerpo del request, las notas obligatorias con "Otra") y de la tarjeta
(la sugerencia y los botones según el permiso), ESLint y build. Revisión en el navegador con el administrador, la
recepcionista, el jefe de taller y el cajero (solo consulta), y el mecánico para el `403`.

**Documentación:** reglas de negocio (sección nueva de etapas del siniestro), historial, módulos, matriz de permisos (los
permisos pasan a existir), plan y roadmap. Este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
