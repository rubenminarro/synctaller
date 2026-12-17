# Diseño de SIN-01: presupuestos complementarios

Diseño funcional y de datos de la tarea SIN-01, la primera de la Fase 4 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 5, Fase 4). Convierte el presupuesto complementario, que hoy es
solo "otro presupuesto en la misma recepción", en un vínculo explícito con el presupuesto original. Agrega además la fecha
de envío a la aseguradora y el vínculo con el daño adicional encontrado en el diagnóstico. La fecha de envío alimenta
después el tiempo de autorización de ASE-03 (`insurer_sent_at` → `decided_at`).

**Estado:** APROBADO por el usuario el 2026-12-17, con las ocho preguntas de la sección 9 respondidas según la propuesta
(historial 2.176). Implementado el 2026-12-17 (historial 2.177); regla 6.44. IMPLEMENTADO.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-17) |
|---|---|
| Varios presupuestos por recepción | `BudgetService::create` solo exige la recepción abierta (`RECEPTION_CLOSED`). Cada presupuesto aprobado genera su propia OT (`work_orders.budget_id` único). No hay tipo ni vínculo entre presupuestos (especificación de aseguradoras, §5.6) |
| Cobertura de la aseguradora | La autorización (M6) es por presupuesto (`insurer_authorizations.budget_id`) y solo referencia ítems de ese presupuesto. El tope P7 (`INSURER_AUTHORIZATION_EXCEEDS_BUDGET`) manda el exceso a un complementario. El reparto de una OT lee solo la autorización de su presupuesto. El deducible es uno por siniestro, aunque haya varias OT (R7) |
| Fechas del presupuesto | `budgets` guarda solo `approved_at`. El envío al cliente (`POST budgets/{id}/send`) cambia el estado y avisa por email, sin guardar la fecha. No existe la fecha de envío a la aseguradora |
| Siniestro | Uno por recepción (`claims.reception_id`). `ClaimSummaryService::budgets` lista todos los presupuestos no cancelados de la recepción, sin distinguir el original del complementario |
| Diagnóstico | Por recepción (`diagnostics.reception_id`), con ítems (`diagnostic_items`) y fotos privadas por ítem (`diagnostic-items/{id}/photos`). Para enviar un presupuesto, los diagnósticos de la recepción tienen que estar terminados o cancelados (`BUDGET_DIAGNOSTICS_PENDING`). No hay vínculo entre los ítems del presupuesto y los del diagnóstico |
| Pantallas | `ReceptionBudgets` ("Nuevo presupuesto", solo con notas), `BudgetDetailPage`, `ClaimSummaryCard` (tabla de presupuestos del siniestro) y `BudgetsPage` |
| Permisos | `budgets.*` sin cambios. `insurer-authorizations.store` lo tienen el administrador, la recepcionista y el jefe de taller |

## 2. Principios

* **El complementario sigue siendo un presupuesto común:** su propio flujo (`draft → sent → approved`), su propia
  aceptación del cliente, su propia autorización y su propia OT. El vínculo es informativo: no cambia estados, totales,
  autorizaciones, repartos ni el deducible.
* **La cobertura no se arrastra** (§5.6 de la especificación): una autorización del original no cubre ítems del
  complementario.
* **Ningún dato inventado:** lo anterior a SIN-01 queda sin vínculo y sin fecha de envío ("sin dato", nunca cero ni una
  fecha supuesta).

## 3. Reglas propuestas: tipo y vínculo

1. **Tipo** (`kind`): `initial` (inicial) o `supplement` (complementario). Todos los presupuestos existentes quedan
   `initial` y sin padre (P-7).
2. **Padre:** un complementario tiene siempre `parent_budget_id`; uno inicial nunca. El tipo se deriva de eso, pero se
   guarda para filtrar y reportar sin joins.
3. **Qué puede ser padre (P-2 y P-3):** un presupuesto **inicial** de la **misma recepción** en estado **aprobado**. Un
   complementario no puede ser padre: el segundo complementario cuelga también del inicial. Si no se cumple:
   `422 BUDGET_PARENT_INVALID`, con el motivo en `message`.
4. **Sin siniestro también (P-4):** el complementario se puede usar en cualquier recepción, con o sin siniestro. Para un
   cliente particular sirve igual para documentar el trabajo adicional.
5. **Cuándo se elige:** al crear el presupuesto, y se puede cambiar mientras está en borrador (`PATCH budgets/{id}`, que
   ya exige `draft`, `BUDGET_NOT_EDITABLE`). Después de enviarlo, el tipo y el padre quedan fijos (P-8).
6. **Baja del padre:** un presupuesto aprobado no se cancela ni se elimina (reglas vigentes), así que el padre no
   desaparece. La FK es `restrictOnDelete` por las dudas.

## 4. Reglas propuestas: envío a la aseguradora

7. **Qué registra:** la fecha (`insurer_sent_at`, solo fecha, igual que `insurer_authorizations.decided_at`) en que el
   taller envió el presupuesto a la aseguradora, y opcionalmente el medio (`insurer_sent_channel`, con los valores de
   `ClientDecisionChannel`, como el medio de la autorización) y quién lo registró. Vale para el inicial y para el complementario.
8. **Cuándo (P-5):** con el presupuesto `sent` o `approved`, la recepción con un siniestro abierto y al menos un ítem a
   cargo de la aseguradora (las mismas condiciones que ya pide la autorización). La fecha no puede ser futura ni anterior
   a la creación del presupuesto. Si no se cumple: `422 BUDGET_INSURER_SEND_NOT_ALLOWED` (estado, siniestro o ítems) o
   `422 VALIDATION_ERROR` (fecha).
9. **Corrección:** se puede corregir hasta que se registra la primera autorización del presupuesto. Después queda fija
   (`422 BUDGET_INSURER_SEND_NOT_ALLOWED`). Se audita (`Budget` ya es `Auditable`).
10. **No bloquea nada:** registrar una autorización no exige la fecha de envío. Sin ella, ASE-03 muestra "sin dato".
11. **Coherencia con la autorización:** al registrar la fecha de envío, no puede ser posterior al `decided_at` de una
    autorización ya registrada. Como la regla 9 lo impide, no hace falta validar el otro lado: el contrato de
    `insurer-authorizations` no cambia.

## 5. Reglas propuestas: daño adicional del diagnóstico

12. **Vínculo (P-6):** un presupuesto (inicial o complementario) puede señalar los ítems de diagnóstico que lo motivan
    (por ejemplo, el daño oculto encontrado al desarmar). Las fotos se ven a través de esos ítems: no se copian.
13. **Qué ítems:** de diagnósticos de la **misma recepción**, no cancelados. Si no: `422 VALIDATION_ERROR` en
    `diagnostic_item_ids`.
14. **Cuándo:** se eligen al crear y se cambian mientras el presupuesto está en borrador, como el padre (regla 5).
    Opcional: un complementario sin ítems de diagnóstico es válido.
15. **Borrado de un ítem de diagnóstico:** si el ítem se elimina, el vínculo desaparece (cascada en la tabla intermedia);
    el presupuesto no cambia.

## 6. Datos

Migraciones de taller desde la `000098`.

### `budgets` (columnas nuevas)

| Columna | Tipo | Notas |
|---|---|---|
| `kind` | string(20) | `initial` por defecto; enum `BudgetKind` |
| `parent_budget_id` | FK a `budgets`, null | `restrictOnDelete`; índice |
| `insurer_sent_at` | date, null | Regla 7 |
| `insurer_sent_channel` | string(20), null | Valores de `ClientDecisionChannel` |
| `insurer_sent_by` | FK a usuarios, null | `nullOnDelete` |

### `budget_diagnostic_item` (nueva)

| Columna | Tipo | Notas |
|---|---|---|
| `budget_id` | FK | `cascadeOnDelete` |
| `diagnostic_item_id` | FK | `cascadeOnDelete` |
| | | Único (`budget_id`, `diagnostic_item_id`) |

Sin permisos nuevos y sin migración de permisos.

## 7. API

| Método y ruta | Permiso | Cambio |
|---|---|---|
| `POST budgets` | `budgets.store` | Campos opcionales `parent_budget_id` (con él, `kind` = `supplement`) y `diagnostic_item_ids[]` |
| `PATCH budgets/{id}` | `budgets.update` | Los mismos campos, solo en borrador (regla 5) |
| `GET budgets`, `GET budgets/{id}` | `budgets.index`, `.show` | Campos aditivos: `kind`, `parent_budget_id`, `parent` (`id`, `code`, `status`), `supplements` (en el detalle: `id`, `code`, `status`, `total`), `insurer_sent_at`, `insurer_sent_channel`, `insurer_sent_by` y `diagnostic_items` (en el detalle: `id`, `title`, `severity`, `diagnostic_id` y la cantidad de fotos). Filtro nuevo `kind` en el listado |
| `PUT budgets/{id}/insurer-sent` | `insurer-authorizations.store` | Registra o corrige el envío a la aseguradora (reglas 7 a 9). Cuerpo: `sent_at`, `channel` opcional |
| `GET claims/{id}/summary` | `claims.show` | En `budgets.items[]`, aditivos: `kind`, `parent_budget_id`, `parent_code` e `insurer_sent_at` |

`error_code` nuevos: `BUDGET_PARENT_INVALID` y `BUDGET_INSURER_SEND_NOT_ALLOWED` (los dos `422`). Ningún contrato existente
cambia: todos los campos son aditivos y los `error_code` y códigos HTTP vigentes siguen iguales.

## 8. Interfaz

* **Nuevo presupuesto** (`ReceptionBudgets`): un selector "Tipo": "Inicial" (por defecto) o "Complementario de…", con los
  presupuestos iniciales aprobados de la recepción. Si no hay ninguno, la opción no aparece. Un selector múltiple
  opcional "Daño del diagnóstico que lo motiva", con los ítems de diagnóstico de la recepción.
* **Detalle del presupuesto** (`BudgetDetailPage`):
  * insignia "Complementario de BUD-…" (con enlace), o, en un inicial, la lista de sus complementarios;
  * tarjeta "Daño del diagnóstico": los ítems vinculados, con sus fotos (`PhotoGallery`) y enlace al diagnóstico;
  * en la sección de la aseguradora: "Enviado a la aseguradora el …" o el botón "Registrar envío"
    (`FormModal` con fecha, por defecto hoy con `todayInput()`, y medio), con `insurer-authorizations.store`.
* **Resumen del siniestro** (`ClaimSummaryCard`): los complementarios debajo de su inicial, con la marca
  "Complementario", y la fecha de envío a la aseguradora ("—" sin dato).
* **Listado de presupuestos** (`BudgetsPage`): columna o insignia del tipo y filtro por tipo.
* **PDF del presupuesto:** en un complementario, la leyenda "Complementario del presupuesto BUD-…". Sin fotos.

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Cómo se entrega? | Todo SIN-01 en una entrega y una rama | Dos: vínculo y envío primero; fotos del diagnóstico después |
| P-2 | ¿De qué presupuesto puede ser complementario? | De uno aprobado (con su OT) de la misma recepción | De cualquiera no cancelado (también un borrador o enviado) |
| P-3 | ¿Un complementario puede tener su propio complementario? | No: todos cuelgan del inicial (un solo nivel) | Sí, en cadena |
| P-4 | ¿El complementario es solo para siniestros? | No: cualquier recepción, con o sin siniestro | Solo con siniestro abierto |
| P-5 | ¿Cómo se registra el envío a la aseguradora? | A mano, con fecha y medio, con el presupuesto enviado o aprobado; corregible hasta la primera autorización (reglas 7 a 9) | Automático al enviar el presupuesto al cliente (`send`), con la fecha del día |
| P-6 | ¿Cómo se vincula el daño adicional del diagnóstico? | El presupuesto señala los ítems de diagnóstico que lo motivan, y se ven sus fotos | Vincular el diagnóstico entero; o cada ítem del presupuesto con un ítem de diagnóstico |
| P-7 | ¿Qué pasa con los presupuestos que ya existen? | Quedan "inicial", sin padre ni fecha de envío ("sin dato") | Inferir el vínculo: en una recepción con siniestro, los posteriores al primero aprobado pasan a complementarios |
| P-8 | ¿Se puede cambiar el tipo, el padre o los ítems de diagnóstico después de enviarlo? | No: solo en borrador, como el resto del presupuesto | Sí, auditado, mientras no esté aprobado |

## 10. Pruebas y documentación

**Backend:** crear un complementario de un inicial aprobado; rechazar un padre de otra recepción, en borrador, cancelado
o complementario (`BUDGET_PARENT_INVALID`); cambiar el padre solo en borrador; presupuestos existentes como `initial`
después de la migración; envío a la aseguradora con y sin siniestro abierto, sin ítems de la aseguradora, en borrador,
con fecha futura o anterior a la creación, corrección antes y después de la primera autorización; ítems de diagnóstico de
otra recepción o cancelados rechazados; borrado de un ítem de diagnóstico; resumen del siniestro con los campos nuevos;
la autorización, el reparto y el deducible sin cambios con un complementario (regresión); auditoría; permisos por rol
(recepcionista y jefe registran el envío; cajero solo ve; mecánico nada). También sobre MySQL (FK y migración).

**Frontend:** Vitest del formulario de nuevo presupuesto (el cuerpo del request con y sin padre) y del modal de envío;
ESLint y build. Revisión en el navegador con el administrador, la recepcionista y el jefe de taller, y el cajero (sin
"Registrar envío").

**Documentación:** reglas de negocio (presupuestos 6.N y siniestros), historial, módulos, especificación de
aseguradoras (§5.6: deja de ser "más adelante"), plan (estado de SIN-01) y roadmap. Este diseño pasa a "APROBADO" y
después a "IMPLEMENTADO".
