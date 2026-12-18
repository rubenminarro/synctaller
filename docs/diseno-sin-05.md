# Diseño de SIN-05: regresión de R-1 y concurrencia del reparto

Diseño de SIN-05, la quinta y última tarea de la Fase 4 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 5, Fase 4: "SIN-05: no reintroducir R-1: regresión de doble
facturación de una porción y concurrencia del reparto en MySQL"). R-1 ya está corregido (INT-01, historial 2.148): esta
tarea **no cambia reglas de negocio**. Comprueba que lo que vino después (SEG-04, las Fases 1 y 2A y SIN-01 a SIN-04) no
abrió otro camino para facturar dos veces una porción del reparto, y deja esa comprobación como regresión permanente.

**Estado:** APROBADO por el usuario el 2026-12-18, con las ocho preguntas de la sección 8 respondidas según la propuesta
(historial 2.184). En la implementación, el escenario `nota` encontró R-1 abierto en concurrencia y el usuario decidió
corregirlo dentro de SIN-05 (historial 2.185); el escenario `deducible` usa un deducible común en lugar de la modalidad neta.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-18) |
|---|---|
| R-1 | Anular la nota de crédito de una factura cuyo reparto está sustituido devolvía facturado neto a la versión vieja. Desde INT-01, `CreditNoteService::cancel` bloquea factura → nota → reparto y responde `409 CREDIT_NOTE_ALLOCATION_SUPERSEDED`. Lo prueba `AllocationInvoiceTest::test_a_credit_note_of_a_superseded_allocation_is_not_cancelled`, en un solo proceso |
| Confirmar otra versión | `AllocationService::confirm` bloquea siniestro → OT → borrador → versión confirmada y rechaza con `409 ALLOCATION_HAS_INVOICES` si la anterior tiene facturado neto (`pendingInvoices`) |
| Facturar por responsable | `InvoiceService` bloquea siniestro → OT → reparto; un cliente tiene como máximo una factura vigente (borrador o emitida, aunque esté acreditada) por versión (`WORK_ORDER_ALREADY_INVOICED`). Al emitir, `ensureIssuable` controla que ninguna porción quede facturada por más de su importe (R8) |
| Deducible entre varias OT | Con los complementarios (SIN-01), un siniestro puede tener varias OT, cada una con su reparto. La confirmación controla con el siniestro bloqueado que la suma de los deducibles confirmados no supere el del siniestro (`ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM`). Probado en secuencia en `WorkOrderAllocationTest::test_the_deductible_layer`, no en concurrencia |
| Anulación con aprobación (SEG-04) | Con la política `second_user`, la anulación de la nota queda como solicitud y se ejecuta al aprobarla, volviendo a llamar a `CreditNoteService::cancel`: el control de INT-01 se repite. **No hay un test** del caso en que el reparto se sustituye entre la solicitud y la aprobación |
| Concurrencia (INT-05) | `tests/Manual/billing_concurrency.php` corre contra MySQL, también en la CI (`backend-mysql`, 8 procesos y 2 rondas). El escenario `reparto` enfrenta "confirmar la versión nueva" con "facturar la vigente". **No hay escenario** para "anular la nota de crédito" contra "confirmar la versión nueva" (la carrera exacta de R-1) ni para el deducible de varias OT |
| Invariantes | Cada test y cada escenario comprueba lo suyo por separado. El escenario `reparto` cuenta las facturas vigentes de las versiones sustituidas, lo que no sirve cuando la factura existe pero está acreditada entera (P6 con P10) |
| Datos anteriores a INT-01 | El piloto está en el servidor desde el 2026-12-07 e INT-01 llegó el 2026-12-11. No se comprobó si en esos días quedó alguna porción facturada dos veces (la corrección de esos casos es D-01b, pendiente) |

## 2. Principios

* **Sin cambios de reglas ni de contrato:** si una prueba encuentra un defecto, se informa y se corrige en una tarea aparte,
  con su autorización. SIN-05 solo agrega pruebas y una verificación de solo lectura.
* **Un solo lugar para las invariantes:** lo que significa "una porción facturada dos veces" se escribe una vez y lo usan
  los tests, el script de concurrencia y la verificación de los datos existentes.
* **Sobre MySQL:** la concurrencia se prueba contra MySQL con procesos separados, como INT-05; la suite de PHPUnit corre en un
  solo proceso y no prueba bloqueos.

## 3. Invariantes del reparto

Un servicio de solo lectura, `AllocationIntegrityService` (P-3), comprueba en la base del taller:

| N.º | Invariante | Por qué |
|---|---|---|
| I-1 | Una OT tiene como máximo una versión confirmada y un borrador | Dos versiones confirmadas facturarían lo mismo dos veces |
| I-2 | Ninguna versión sustituida tiene facturado neto: sus facturas vigentes están acreditadas enteras (`pendingInvoices` vacío) | R-1 |
| I-3 | Ninguna porción de un reparto está facturada, neta de notas de crédito, por más de su importe | R8 |
| I-4 | Un cliente tiene como máximo una factura vigente por versión del reparto | `WORK_ORDER_ALREADY_INVOICED` |
| I-5 | La suma de los deducibles de los repartos confirmados de un siniestro no supera el deducible del siniestro | `ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM`, con varias OT (SIN-01) |

Devuelve una lista de hallazgos (invariante, siniestro, OT, versión, factura y detalle) y no modifica nada.

## 4. Pruebas

### PHPUnit (`tests/Feature/Claims/AllocationIntegrityTest.php`)

1. **Ciclo completo con las invariantes en cada paso:** reparto confirmado, facturas a la aseguradora y al dueño,
   emisión, nota de crédito, nueva versión, nueva facturación, anulación de factura y de pago. Después de cada paso, el
   servicio no informa nada.
2. **R-1 con aprobación (SEG-04, P-4):** política `second_user` en `credit_note_cancel`. Se pide anular la nota (202); se
   confirma otra versión del reparto; al aprobar, `409 CREDIT_NOTE_ALLOCATION_SUPERSEDED`, la solicitud sigue pendiente y la
   nota, registrada, como pasa hoy con cualquier aprobación que ya no se puede ejecutar.
3. **Deducible con un complementario (SIN-01):** dos OT del mismo siniestro, en modalidad neta; la primera toma el
   deducible entero y la segunda no puede tomarlo (`ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM`); I-5 se cumple.
4. **El servicio detecta cada invariante rota:** se arma el dato roto directamente en la base (por ejemplo, la nota anulada a
   mano con el reparto sustituido, como antes de INT-01) y el servicio lo informa. Sin esto, una verificación que nunca
   encuentra nada no prueba nada.

### Script de concurrencia (`tests/Manual/billing_concurrency.php`, P-2)

| Escenario | Qué hace | Resultado esperado |
|---|---|---|
| `nota` (nuevo) | Versión confirmada con su factura emitida y acreditada entera, más un borrador listo. La mitad de los procesos anula la nota de crédito y la otra mitad confirma el borrador, con la ventaja de 50 ms alternada por ronda, como `reparto` | Gana un solo lado: o la nota anulada y la versión vigente sin cambios (el resto, `ALLOCATION_HAS_INVOICES` o `CREDIT_NOTE_NOT_CANCELLABLE`), o la versión nueva confirmada y la nota registrada (el resto, `CREDIT_NOTE_ALLOCATION_SUPERSEDED` o `ALLOCATION_NOT_EDITABLE`). Ningún 500 ni deadlock |
| `deducible` (nuevo, P-5) | Un siniestro con deducible en modalidad neta y dos OT (inicial y complementario), cada una con un borrador que toma el deducible entero. Todos confirman a la vez | Se confirma un solo borrador con deducible; el otro, `ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM` |
| Todos | Al final de cada ronda, además de sus comprobaciones propias, el script corre `AllocationIntegrityService` sobre el taller de demostración | Sin hallazgos |

El escenario `reparto` pasa a usar I-2 en lugar de contar facturas vigentes. Los datos del escenario `deducible` los arma el
script con los servicios (presupuesto complementario, OT y reparto), como INT-05 arma los suyos.

### Verificación de los datos existentes (P-6)

Un comando de solo lectura, `claims:check-allocations [--tenant=]`, corre `AllocationIntegrityService` en cada taller (o en
uno) e informa los hallazgos; con alguno, termina con código 1. **No corrige nada** (P-7): qué hacer con un caso encontrado
lo decide el usuario (D-01b). Se corre una vez en el servidor, sobre el piloto, para saber si R-1 llegó a ocurrir entre el
2026-12-07 y el 2026-12-11.

## 5. Datos y API

Sin migraciones, rutas, permisos ni `error_code` nuevos. Ningún contrato cambia. Archivos nuevos: el servicio, el comando, el
test y los dos escenarios del script.

## 6. CI

Los escenarios nuevos entran solos en el paso existente del job `backend-mysql` (el script corre `todos`). Suman unos 30 s por
corrida. El comando no corre en la CI: su prueba es el test 4.

## 7. Fuera de alcance

* Corregir datos rotos encontrados en el piloto (D-01b).
* Cambiar qué pasa con una solicitud de anulación que ya no se puede ejecutar (hoy queda pendiente hasta que se rechaza).
* La concurrencia de caja, lotes y aplicación de saldos (VAL-02).
* Correr el comando periódicamente (cron) o mostrar los hallazgos en la interfaz.

## 8. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Qué cubre SIN-05? | Tests de PHPUnit, dos escenarios nuevos de concurrencia y una verificación de los datos existentes | Solo los escenarios de concurrencia |
| P-2 | ¿El escenario de la carrera exacta de R-1 (anular la nota contra confirmar la versión nueva) entra? | Sí, `nota` | No: INT-05 ya prueba confirmar contra facturar |
| P-3 | ¿Las invariantes se centralizan en un servicio? | Sí, `AllocationIntegrityService`, usado por los tests, el script y el comando | Cada test y escenario comprueba lo suyo, como hoy |
| P-4 | ¿Se prueba R-1 con la aprobación de un segundo usuario (SEG-04)? | Sí: la aprobación se rechaza con el 409 y la solicitud queda pendiente | No: ya lo cubre el test de INT-01 |
| P-5 | ¿El deducible repartido entre varias OT (SIN-01) se prueba en concurrencia? | Sí, escenario `deducible` | Solo en PHPUnit, en secuencia; la concurrencia queda para VAL-02 |
| P-6 | ¿Se agrega el comando para revisar los datos existentes? | Sí, `claims:check-allocations`, de solo lectura | No |
| P-7 | Si el comando encuentra algo en el piloto, ¿qué se hace? | Solo se informa; la corrección se decide aparte (D-01b) | Corregirlo en esta misma tarea |
| P-8 | ¿Cómo se entrega? | Una entrega y una rama; con SIN-05, la Fase 4 queda completa | — |

## 9. Documentación

Historial (diseño y entrega), deuda técnica si aparece un defecto, `desarrollo.md` (el script y el comando), módulos, plan
y roadmap (Fase 4 completa). Las reglas de negocio no cambian; la 6.29 (facturas por responsable) suma una referencia a la
verificación. Este diseño pasa a "APROBADO" y después a "IMPLEMENTADO".
