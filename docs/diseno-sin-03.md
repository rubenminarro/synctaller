# Diseño de SIN-03: vigencia, motivos de rechazo y requisitos de las aseguradoras

Diseño funcional y de datos de SIN-03, la tercera tarea de la Fase 4 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 5, Fase 4). Completa las autorizaciones de la aseguradora (M6,
reglas 6.25) con tres cosas: hasta cuándo vale una autorización, por qué la aseguradora no cubrió o recortó una línea, y
qué pide cada aseguradora para tramitar un siniestro, como lista de control. Sigue la decisión D-11 del plan: los
requisitos son solo informativos y nunca bloquean. La línea de tiempo (SIN-04) y los indicadores de aseguradoras (ASE-03)
usarán estos datos.

**Estado:** IMPLEMENTADO el 2026-12-17 (historial 2.181; reglas 6.46). Aprobado por el usuario el 2026-12-17, con las once
preguntas de la sección 9 respondidas según la propuesta (historial 2.180).

## 1. Punto de partida

| Tema | Situación en el código (2026-12-17) |
|---|---|
| Autorización | `InsurerAuthorization` (M6): por presupuesto y versión, inmutable, con número, fecha (`decided_at`), medio, perito, notas y `status` (`current`, `superseded`, `invalidated`). Una versión nueva sustituye a la vigente; si sube algún importe exige un documento del siniestro como evidencia |
| Vigencia | No existe. La autorización `current` vale sin límite de tiempo |
| Líneas | `InsurerAuthorizationItem`: `decision` (`authorized`, `partial`, `not_covered`), importes y notas libres (500). No hay un motivo codificado del rechazo o del recorte |
| Uso de la vigente | `WorkOrderService` exige la autorización vigente para crear la OT (`WORK_ORDER_INSURER_AUTHORIZATION_REQUIRED`, salvo excepción interna, M7); `OwnerShareService` toma de ella lo autorizado por línea; `ClaimStageService` la usa en la etapa sugerida; `ClaimSummaryService` la resume |
| Requisitos de la aseguradora | No existen. La ficha (`InsurerDetailPage`) tiene datos, contactos y avisos de cobro (M11) |
| Pantallas | Tarjeta `AuthorizationCard` y `AuthorizationFormModal` en el detalle del presupuesto; ficha del siniestro con resumen, etapa (SIN-02) y documentos |
| Permisos | `insurer-authorizations.index` y `.show` (administrador, recepcionista, jefe de taller y cajero) y `.store` (administrador, recepcionista y jefe de taller). La [matriz](matriz-permisos.md), sección "Fase 4", ya fija `insurer-requirements.index` (los cuatro) y `.store`, `.update` y `.destroy` (administrador y recepcionista). Todavía no existen. El mecánico no ve nada del siniestro |

## 2. Principios

* **Nada bloquea (D-11 y el plan):** la vigencia vencida, un motivo de rechazo y un requisito pendiente se muestran y se
  señalan, pero no impiden crear la OT, repartir, facturar ni entregar. Las reglas actuales de M6 y M7 no cambian.
* **La autorización sigue siendo inmutable:** lo que se registra con ella no se edita después (P-2).
* **Los datos anteriores quedan como están:** sin vigencia ni motivo, mostrados como "Sin dato" y nunca inventados.
* **El frontend no calcula:** el vencimiento, los días que faltan y el avance de la lista los da la API.

## 3. Reglas propuestas: vigencia de la autorización

1. **Fecha de vigencia** (`valid_until`, opcional): el último día en que vale la autorización según la aseguradora. No puede
   ser anterior a `decided_at`.
2. **Plazo por aseguradora (P-3):** cada aseguradora puede tener un plazo habitual en días
   (`authorization_validity_days`, opcional, de 1 a 365), que se edita con `insurers.update`. Al registrar la autorización
   el formulario propone `decided_at` + ese plazo. Se puede cambiar o dejar vacío. La API no completa la fecha por su
   cuenta.
3. **Inmutable (P-2):** la vigencia se informa al registrar y no se edita. Para extenderla, se registra una versión nueva
   con la nueva fecha. Si no sube ningún importe, no hace falta evidencia, como hoy.
4. **Vencida:** una autorización `current` con `valid_until` anterior a hoy (fecha del taller) está vencida (`is_expired`).
   La API informa también `days_to_expiry`. Una `superseded` o `invalidated` no se marca.
5. **Cuándo deja de importar (P-4):** la marca solo se muestra mientras ninguna OT del presupuesto empezó (todas
   pendientes o sin OT). Con el trabajo en curso, la vigencia ya cumplió su función.
6. **Efecto (P-1):** solo se señala. En el detalle del presupuesto va la insignia "Vencida" o "Vence en N días" (a 7 días o
   menos). En el resumen del siniestro va la alerta "La autorización del presupuesto BUD-… venció el …: confirme con la
   aseguradora antes de empezar". En el tablero de etapas (SIN-02), un marcador. Crear la OT con una autorización vencida
   sigue permitido. Sin aviso en la bandeja en esta entrega (P-8).
7. **Etapa sugerida:** no cambia. Una autorización vencida sigue siendo la vigente para la regla 10 de SIN-02.

## 4. Reglas propuestas: motivo por línea

8. **Catálogo fijo (P-5)**, enum `InsurerRejectionReason`:

   | Valor | Motivo |
   |---|---|
   | `not_covered_by_policy` | Fuera de la cobertura de la póliza |
   | `pre_existing_damage` | Daño preexistente |
   | `unrelated_to_claim` | No relacionado con el siniestro |
   | `wear_or_maintenance` | Desgaste o mantenimiento |
   | `repair_instead_of_replace` | Reparar en lugar de reemplazar |
   | `price_adjusted` | Precio o tarifa ajustados por la aseguradora |
   | `quantity_adjusted` | Cantidad o mano de obra reducida |
   | `other` | Otro (las notas de la línea pasan a ser obligatorias) |

9. **Cuándo se pide (P-6):** es obligatorio en las líneas `not_covered` y `partial` de las autorizaciones nuevas, y no
   se acepta en las `authorized`. Si falta: `422 VALIDATION_ERROR` en `items.N.rejection_reason`.
10. **Las anteriores:** las líneas ya registradas quedan sin motivo ("Sin motivo informado").
11. **Uso:** se muestra en la tarjeta de la autorización, junto a la decisión. ASE-03 podrá agrupar por motivo y SIN-04 lo
    mostrará. No altera lo autorizado ni el reparto.

## 5. Reglas propuestas: requisitos por aseguradora

12. **Requisitos de la aseguradora** (`insurer_requirements`): lo que la aseguradora pide para tramitar un siniestro (p.
    ej. "Denuncia policial", "Fotos antes de desarmar", "Factura con número de siniestro"). Cada uno tiene:
    * el nombre (obligatorio, hasta 150 caracteres) y una descripción opcional;
    * la etapa en la que corresponde (opcional, del catálogo `ClaimStage` de SIN-02, sin `other`), que sirve para agrupar y
      ordenar;
    * el orden y si está activo.

    El ABM vive en la ficha de la aseguradora, con `insurer-requirements.*` según la matriz.
13. **Baja:** un requisito sin marcas en ningún siniestro se elimina. Uno con marcas no se elimina
    (`409 INSURER_REQUIREMENT_IN_USE`): se desactiva. Desactivado, deja de aparecer en los siniestros donde no se marcó, y
    sigue apareciendo con su marca donde sí. Se audita (`Auditable`).
14. **Lista de control del siniestro (P-7):** el siniestro muestra los requisitos activos de su aseguradora, más los
    inactivos que ya tienen marca. Cada uno se puede marcar como `done` (cumplido) o `not_applicable` (no corresponde), o
    volver a `pending`. La marca guarda quién, cuándo, notas opcionales y, también opcional, un documento del siniestro
    que lo respalda (del mismo siniestro y no dado de baja). La marca no copia el nombre: si el requisito se renombra, se ve
    el nombre nuevo.
15. **Quién marca (P-9):** con `claims.update` (administrador, recepcionista y jefe de taller).
16. **En qué estado del siniestro (P-10):** se marca con el siniestro abierto o cerrado (los requisitos de facturación
    suelen cumplirse después de la entrega). Con el siniestro cancelado:
    `422 CLAIM_REQUIREMENT_CLAIM_CANCELLED`.
17. **Nunca bloquea (D-11):** el resumen del siniestro informa "Faltan N requisitos de la aseguradora", y la tarjeta los
    lista agrupados por etapa, con los de la etapa abierta (SIN-02) primero. Ninguna operación lo controla.

## 6. Datos

Migraciones de taller desde la `000101`.

### Columnas nuevas

| Tabla | Columna | Tipo | Notas |
|---|---|---|---|
| `insurer_authorizations` | `valid_until` | date, null | Regla 1 |
| `insurer_authorization_items` | `rejection_reason` | string(30), null | Regla 8 |
| `insurers` | `authorization_validity_days` | unsigned smallint, null | Regla 2 |

### `insurer_requirements`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `insurer_id` | FK | `restrictOnDelete`; índice con `is_active` |
| `name` | string(150) | Único por aseguradora (sin distinguir mayúsculas) |
| `description` | string(500), null | |
| `stage` | string(30), null | `ClaimStage` sin `other` |
| `sort_order` | unsigned smallint | Por defecto, al final |
| `is_active` | boolean | Por defecto `true` |
| `created_at`, `updated_at` | timestamps | |

### `claim_requirement_checks`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `claim_id` | FK | `restrictOnDelete` |
| `insurer_requirement_id` | FK | `restrictOnDelete`; único con `claim_id` |
| `status` | string(20) | `done` o `not_applicable`; volver a `pending` borra la fila (P-7) |
| `notes` | string(500), null | |
| `claim_document_id` | FK, null | `restrictOnDelete`; regla 14 |
| `checked_by` | FK a usuarios | |
| `checked_at` | datetime | |
| `created_at`, `updated_at` | timestamps | |

Modelos `InsurerRequirement` y `ClaimRequirementCheck` con `Auditable`, para que volver a `pending` quede en la auditoría
como baja. Enums `InsurerRejectionReason` y `ClaimRequirementStatus`. Una migración de permisos crea
`insurer-requirements.index`, `.store`, `.update` y `.destroy` y los da según la matriz (como la `000100`). Un documento
vinculado a una marca no se da de baja (`CLAIM_DOCUMENT_IN_USE`, como los de una autorización, 6.24).

## 7. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `POST budgets/{budget}/insurer-authorizations` | `insurer-authorizations.store` | Aditivo: acepta `valid_until` y `items.*.rejection_reason` (reglas 1 y 9) |
| `GET budgets/{budget}/insurer-authorizations[/{id}]` | `.index`, `.show` | Aditivo: `valid_until`, `is_expired`, `days_to_expiry` y, por línea, `rejection_reason` (`{ value, label }` o `null`) |
| `GET budgets/{id}` | `budgets.show` | Aditivo en `insurer_authorization`: `valid_until` e `is_expired` |
| `GET`, `PATCH insurers/{id}` | `insurers.show`, `.update` | Aditivo: `authorization_validity_days` |
| `GET insurers/{insurer}/requirements` | `insurer-requirements.index` | Todos, con `is_active` y `in_use` |
| `POST insurers/{insurer}/requirements` | `insurer-requirements.store` | `201` |
| `PATCH insurers/{insurer}/requirements/{requirement}` | `insurer-requirements.update` | Nombre, descripción, etapa, orden y activo |
| `DELETE insurers/{insurer}/requirements/{requirement}` | `insurer-requirements.destroy` | `409 INSURER_REQUIREMENT_IN_USE` si tiene marcas |
| `GET claims/{claim}/requirements` | `insurer-requirements.index` | La lista de control: cada requisito con su marca (o `pending`), agrupable por etapa, y `pending_count` |
| `PUT claims/{claim}/requirements/{requirement}` | `claims.update` | Marca `done`, `not_applicable` o `pending`, con notas y documento |
| `GET claims/{id}/summary` | `claims.show` | Aditivo: las alertas de la regla 6 y de la regla 17 |
| `GET claim-stages/board` | `claim-stages.index` | Aditivo: `authorization_expired` por siniestro |

`error_code` nuevos: `INSURER_REQUIREMENT_IN_USE` (409) y `CLAIM_REQUIREMENT_CLAIM_CANCELLED` (422). Un requisito de
otra aseguradora responde `404 RESOURCE_NOT_FOUND` (rutas anidadas, como los contactos). Los datos inválidos responden
`422 VALIDATION_ERROR` por campo. No cambia ningún contrato existente: todo es aditivo y opcional.

## 8. Interfaz y entregas

* **Formulario de la autorización** (`AuthorizationFormModal`): campo "Vigente hasta" (propuesto con el plazo de la
  aseguradora) y, en cada línea parcial o no cubierta, el selector "Motivo", con las notas obligatorias si es "Otro".
* **Tarjeta de la autorización** (`AuthorizationCard`): la vigencia con su insignia y el motivo de cada línea.
* **Ficha de la aseguradora:** campo "Plazo habitual de la autorización (días)" y tarjeta **"Requisitos"** (con
  `insurer-requirements.index`) con el ABM en `FormModal` y bajas con `DeleteDialog`.
* **Ficha del siniestro:** tarjeta **"Requisitos de la aseguradora"** (con `insurer-requirements.index`): la lista
  agrupada por etapa, con la marca, quién y cuándo, y las notas. Con `claims.update`, los botones "Cumplido", "No
  corresponde" y "Pendiente", más un modal para las notas y el documento.
* **Tablero de etapas:** el marcador "Autorización vencida".

Una sola entrega (P-11): datos, API y pantallas.

Fuera de alcance:

* Avisos en la bandeja por una autorización por vencer o un requisito pendiente (P-8).
* Requisitos que bloqueen una operación (D-11).
* Un catálogo de motivos editable por el taller (P-5).
* Indicadores por motivo de rechazo o tiempos de autorización (ASE-03) y la línea de tiempo (SIN-04).

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Qué pasa si la autorización venció? | Solo se señala (insignia, alerta y marcador). Crear la OT sigue permitido | Bloquear la OT con autorización vencida (`422`), salvo excepción interna (M7) |
| P-2 | ¿La vigencia se puede corregir? | No: se informa al registrar. Para extenderla se registra una versión nueva | Editar solo `valid_until`, auditado, sin versión nueva |
| P-3 | ¿Cada aseguradora tiene un plazo habitual? | Sí, opcional en su ficha, que propone la fecha en el formulario | No: la fecha se carga siempre a mano |
| P-4 | ¿Hasta cuándo importa el vencimiento? | Hasta que empieza alguna OT del presupuesto | Siempre que la autorización siga vigente |
| P-5 | ¿Qué motivos de rechazo hay? | Los ocho de la regla 8, fijos en el código | Un catálogo editable por el taller (ABM) |
| P-6 | ¿El motivo es obligatorio? | Sí, en las líneas no cubiertas y parciales de las autorizaciones nuevas | Opcional |
| P-7 | ¿Cómo se usan los requisitos en el siniestro? | Lista de control con marca por siniestro (cumplido, no corresponde, pendiente), con notas y documento opcional | Solo se muestran como referencia, sin marcar |
| P-8 | ¿Hay avisos en la bandeja? | No en esta entrega: la información se ve en el presupuesto, el siniestro y el tablero | Sí: autorización por vencer al responsable de la etapa o a la recepcionista |
| P-9 | ¿Quién marca los requisitos de un siniestro? | Con `claims.update` (administrador, recepcionista y jefe de taller) | Un permiso nuevo que incluya al cajero, para los requisitos de facturación |
| P-10 | ¿En qué estado del siniestro se marcan? | Abierto o cerrado; cancelado no | Solo abierto, como las etapas |
| P-11 | ¿Cómo se entrega? | Todo SIN-03 en una entrega y una rama | Dos: vigencia y motivos primero; requisitos después |

## 10. Pruebas y documentación

**Backend:** vigencia anterior a la fecha de la autorización rechazada; `is_expired` y `days_to_expiry` con la fecha del
taller; la marca desaparece al empezar una OT y en las versiones sustituidas; crear la OT con una autorización vencida sigue
permitido (aceptación del plan); versión nueva que solo extiende la vigencia, sin evidencia; motivo obligatorio en las
líneas `not_covered` y `partial`, rechazado en las `authorized` y con notas obligatorias si es `other`; las
autorizaciones anteriores sin motivo siguen leyéndose; plazo de la aseguradora (1 a 365); ABM de requisitos con nombre
repetido, etapa inválida, baja con marcas (`INSURER_REQUIREMENT_IN_USE`) y desactivación; lista del siniestro con activos
e inactivos marcados; marcar, volver a pendiente y documento de otro siniestro o dado de baja rechazado; siniestro cancelado
(`CLAIM_REQUIREMENT_CLAIM_CANCELLED`); ningún requisito bloquea la OT, el reparto, la factura ni la entrega; alertas del
resumen; auditoría; permisos por rol (el mecánico y el depósito no ven nada; el cajero solo consulta). También sobre MySQL.

**Frontend:** Vitest del formulario de la autorización (el cuerpo con `valid_until` y los motivos, las notas obligatorias
con "Otro", la fecha propuesta por el plazo) y de la lista de control (los botones según el permiso), ESLint y build.
Revisión en el navegador con el administrador, la recepcionista y el jefe de taller (registrar y marcar), el cajero (solo
consulta) y el mecánico para el `403`.

**Documentación:** reglas de negocio (6.25 y una sección nueva de requisitos de las aseguradoras), historial, módulos,
matriz de permisos (los permisos pasan a existir), plan y roadmap. Este diseño pasa a "APROBADO" y después a
"IMPLEMENTADO".
