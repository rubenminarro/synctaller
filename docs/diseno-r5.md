# Diseño de la corrección de R-5: volumen de los reportes de saldos

Diseño de la corrección que dejó pendiente VAL-06 ([diseño de la Fase 6](diseno-val.md), sección 4 y P-7): que los
reportes que calculan saldos no carguen en memoria todas las facturas emitidas, y que el reporte de aseguradoras no
consulte siniestro por siniestro. **Los números y el contrato de la API no cambian**; lo único que cambiaría a la vista es
el PDF de los listados muy largos (P-3).

**Estado:** APROBADO por el usuario el 2026-12-23, con las cinco preguntas de la sección 9 respondidas según la propuesta
(historial 2.213). Entrega 1 (saldos y estados de cuenta) implementada el 2026-12-24 (historial 2.214), con un agregado
decidido por el usuario: los filtros por fecha del reporte de ventas y del resumen de caja, que usa el tablero y la sección 8 dejaba
fuera de alcance. Entrega 2 (siniestros y aseguradoras) implementada el 2026-12-24 (historial 2.215), con métodos aparte para la lectura en
lote en lugar del punto 11, por decisión del usuario; `reports/insurers` quedó en el límite de los 3 segundos. Entrega 3 (límite del PDF, mediciones finales y cierre) implementada el
2026-12-25 (historial 2.216), con cuatro cambios aprobados por el usuario ese día: además de las 250 filas por tabla, un tope de 4000 celdas
por documento (punto 14); en el estado de cuenta de la aseguradora cuentan también las filas de "Saldo por siniestro" (punto 15); el
`422` lleva un mensaje propio, porque la descarga no muestra los errores por campo; y los motivos de rechazo y la rentabilidad de
`reports/insurers` se leen en lote. **R-5 corregido:** los 13 endpoints medidos cumplen su umbral.

## 1. Punto de partida

Medido con 50 000 facturas, 1225 con saldo (historial 2.212, más lo relevado para este diseño el 2026-12-23):

| Lugar | Qué hace hoy | Medición |
|---|---|---|
| `ReportService::receivables` (`reports/receivables`) | Carga todas las facturas emitidas con ocho relaciones y descarta después las que no tienen saldo | 75,2 s, 978 MB |
| `ReportService::receivablesTotal` (tablero) | Lo mismo, para un solo total | 52,5 s, 662 MB (el tablero entero) |
| `ReportService::clients` (`reports/clients`) | **Repite el patrón** en su bloque `receivables`. VAL-06 no lo midió: se encontró en este relevamiento | 28,0 s, 686 MB |
| `InsurerReportService::receivables` (`reports/insurers`) | Llama a `receivables` una vez en total y otra por cada aseguradora con saldo | Parte de 110,3 s y 982 MB |
| `ClaimSummaryService::report` (`reports/claims` y `reports/insurers`) | Resume cada siniestro por separado: unas 23 consultas cada uno | 4,4 s y 3215 consultas con 140 siniestros |
| `InsurerReportService`, días de cobro y de autorización | Vuelve a pedir el resumen de cada siniestro y consulta presupuestos y autorizaciones de a uno | La otra mitad de las 6494 consultas |
| `FinancialLedgerQuery` (estados de cuenta) | Arma como modelos todos los movimientos de la historia del cliente, aunque se pida un mes | 3,8 s, 96 MB (3750 facturas, 12 395 movimientos), igual con un mes que con todo |
| `InsurerStatementService::claimsByInvoice` | Carga el siniestro de todas las facturas de la aseguradora, no solo de las que muestra | 1,4 s, 98 MB |
| PDF de los reportes (dompdf) | Dibuja una fila por cliente, siniestro o movimiento | Sección 4 |

`CollectionService::clientBalance` y el aviso diario de vencidas (`NotificationReminderService::invoiceReminders`) también
recorren facturas sin saldo. No fallan el umbral (uno es de un solo cliente y el otro corre en la cola), pero pasan a usar
la misma consulta (P-5).

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan, principio 1 | `Invoice::balance()` es la única fórmula del saldo | El SQL solo elige qué facturas traer; el saldo que se muestra y se suma lo sigue dando `balance()` |
| VAL, P-6 | Menos de 3 segundos y de 128 MB por endpoint | Es la meta de JSON y CSV. Para el PDF no es alcanzable: P-2 |
| VAL, P-7 | Entrega aparte, con su diseño, sin cambiar la respuesta | Los mismos números, comprobados contra la versión anterior (sección 7) |
| VAL, regla 2 | Sin cambios de `error_code`, códigos HTTP ni permisos | Se mantiene. El límite del PDF usa el `422 VALIDATION_ERROR` que ya existe |
| Usuario, 2026-12-23 | La corrección incluye el reporte de aseguradoras | Sección 3.3 |

## 3. Corrección propuesta

### 3.1 Facturas con saldo en una sola consulta

1. **Un scope nuevo en `Invoice`**, junto a `balance()` y `balanceSums()`: facturas emitidas con saldo mayor que cero, con
   las cinco sumas ya calculadas en las columnas que `balance()` reconoce (`paid_total`, `credited_total`,
   `withheld_total`, `applied_credit_total`, `generated_credit_total`). Acepta un cliente.
2. **Sumas agrupadas por factura** (`LEFT JOIN` de cada tabla agrupada), no una subconsulta por fila: el filtro tarda 0,6 s
   contra 1,4 s. Con un cliente, cada suma se limita a sus facturas.
3. **El filtro compara el saldo redondeado a 2 decimales**, porque SQLite (los tests) suma en punto flotante. Después se
   mantiene el filtro actual con BCMath, sobre las pocas facturas que llegan.
4. **Lo usan** `receivables`, `receivablesTotal`, `clients`, la gestión de cobranza y el aviso de vencidas (P-5). El resto del código de esos reportes no cambia.
5. **Un test compara la consulta con `balance()`** en cada caso: cobro parcial y anulado, nota de crédito, retención,
   saldo a favor aplicado y generado, factura saldada, anulada y en borrador. Si alguien suma un documento nuevo a la
   fórmula y olvida la consulta, el test falla.

Prototipo con las 50 000 facturas: 1,0 s, 42 MB y 5 consultas, con las mismas 1225 facturas y el mismo saldo
(1 557 162 542) que `reports/receivables`. Para la aseguradora más grande, 0,25 s y 30 MB.

**Diferencia posible:** el total del tablero hoy resta un saldo negativo si lo hubiera; con el cambio, no lo cuenta, como ya
hacen los reportes. Un saldo negativo es un error de datos que `integrity:check` informa, y en el servidor no había ninguno.

### 3.2 Estados de cuenta

6. **`FinancialLedgerQuery` arma los movimientos con filas simples** (solo las columnas que usa), sin modelos: 0,3 s y
   48 MB contra 3,8 s y 96 MB, con los mismos 12 395 movimientos y saldo final. El orden, los textos y el saldo
   acumulado no cambian.
7. **`claimsByInvoice` busca solo las facturas que se muestran:** las de los movimientos del período y las pendientes.
8. **Un caso sigue sin garantía:** la historia completa de una aseguradora muy grande, sin fechas. La pantalla abre con un
   período; pedir todo es una elección del usuario. Se mide igual y se informa.

### 3.3 Reportes de siniestros y de aseguradoras

9. **`ClaimSummaryService::report` precarga una vez** los presupuestos, las autorizaciones, las aceptaciones, las OT, los
   repartos y las facturas de todos los siniestros del período, y arma cada fila con lo precargado. Traer esos datos de una
   vez tarda 0,5 s y 22 consultas, contra 3215.
10. **Un solo código para el detalle y el reporte:** `summary()` de un siniestro pasa a ser el mismo armado con un lote de
    uno. No se escribe una segunda versión del cálculo.
11. **Las consultas de otros servicios por siniestro** (`hasInsurerItems`, `lastAcceptance`, `expiredForClaims`,
    `isFullyInvoiced`) usan lo precargado cuando está. Los demás lugares que las llaman no cambian.
12. **`InsurerReportService` reutiliza** las facturas del primer resumen en lugar de pedirlo de nuevo, y trae
    presupuestos y autorizaciones en lote.
13. **El bloque "por cobrar a hoy" sale de una sola lectura** de las facturas con saldo, agrupada por aseguradora.

Meta: que la cantidad de consultas de los dos reportes no dependa de la cantidad de siniestros. Un test lo comprueba:
el mismo número de consultas con 2 siniestros que con 6.

## 4. PDF de los listados largos

Dibujar la tabla cuesta más que calcularla, y crece más que la cantidad de filas:

| Filas | Tiempo solo de dibujo | Memoria |
|---|---|---|
| 100 | 2,1 s | 68 MB |
| 250 | 3,2 s | 112 MB |
| 500 | 8,2 a 11,8 s | 206 MB |
| 1000 | 30,8 s | 470 MB (en producción, error: el límite es 256 MB) |

* La plantilla no es la causa: partir la tabla en tramos o quitar los bordes baja la memoria un tercio y casi no cambia el
  tiempo.
* También afecta a los estados de cuenta: el PDF de un mes de la aseguradora más grande (89 movimientos y 90 facturas
  pendientes) tarda 5 s de dibujo, y el de un año no terminó en 60 s.
* Las cuentas por cobrar de la prueba tienen 444 clientes con saldo.

**Decidido (P-2 y P-3):** un umbral propio para el PDF, de 10 segundos y 200 MB, y un máximo de 250 filas:

14. **En los reportes**, cada tabla imprime sus primeras 250 filas, con una leyenda visible: "Se muestran 250 de 444 filas. La
    lista completa está en el CSV". Los totales son siempre los de todas las filas. En cuentas por cobrar, las primeras son
    las de mayor saldo.
15. **En los estados de cuenta no se recorta**, porque es un documento que se entrega y tiene que estar completo: con más de
    250 filas entre movimientos y pendientes, responde `422 VALIDATION_ERROR` en `format`, con un mensaje que pide un
    período más corto o el CSV.
16. **El CSV y la pantalla no tienen límite.**

## 5. Datos, API y permisos

* **Base de datos:** sin tablas, columnas ni índices nuevos. Los índices `(invoice_id, status)` de cada documento ya existen.
* **API:** mismas rutas, campos, orden y valores en JSON y CSV. Solo cambian (P-3) la leyenda en el PDF de los reportes y
  el `422` en el PDF de los estados de cuenta.
* **Permisos y `error_code`:** ninguno nuevo.
* **Interfaz:** sin pantallas nuevas. Se comprueba que el mensaje del `422` se vea al descargar el PDF.
* **Despliegue:** el habitual, sin migraciones.

## 6. Entregas

| # | Contenido | Rama | Por qué en este orden |
|---|---|---|---|
| 1 | Facturas con saldo (3.1) y estados de cuenta (3.2) | `fix/r5-saldos` | Corrige lo que puede dejar sin respuesta al tablero y a cuentas por cobrar |
| 2 | Siniestros y aseguradoras (3.3) | `fix/r5-aseguradoras` | Usa la consulta de la entrega 1 |
| 3 | Límite del PDF (sección 4), mediciones finales y cierre de R-5 | `fix/r5-pdf` | Se mide todo junto, con el código definitivo |

Después siguen las corridas de cierre de la Fase 6 (VAL-02, VAL-07 y VAL-01).

## 7. Pruebas

* **Mismos números:** antes de cambiar cada servicio se guarda la respuesta JSON y CSV de la versión de `main` sobre la base de
  volumen, y se compara con la nueva: tienen que ser idénticas. Es una comprobación manual, en base temporal.
* **Tests nuevos:** los de los puntos 5 y 13, el libro de movimientos con cada tipo de documento y su anulación, y el límite del PDF.
* **Tests existentes, sin modificarlos:** `ReportTest`, `ReportExportTest`, `InsurerReportsTest`, `InsurerReportTest`,
  `InsurerStatementTest`, `ClientStatementTest` y los de `integrity:check`, en SQLite y, los de saldos, también en MySQL 8.4.3.
* **Volumen:** `receivables_volume.php` suma `reports/clients`, `reports/claims` y el PDF de los estados de cuenta, y sus
  siniestros del mes pasan a estar abiertos y con presupuesto, autorización y líneas de la aseguradora. Es el límite que VAL-06 dejó
  anotado: con datos reales el reporte de aseguradoras tarda más que lo medido.
* **Navegador:** tablero, reportes de clientes, cuentas por cobrar, siniestros y aseguradoras, y los dos estados de cuenta, con
  administrador y cajero.

## 8. Riesgos y fuera de alcance

| Riesgo | Mitigación |
|---|---|
| La fórmula del saldo queda también escrita en SQL | Solo filtra, vive junto a `balance()` y un test las compara caso por caso (punto 5) |
| El resumen de siniestros cambia un número al precargar | Un solo código para uno y para muchos (punto 10), y la comparación con `main` |
| Los siniestros con más datos no llegan a los 3 segundos | Se mide con el script ampliado; si no cumple, se informa antes de cerrar |
| Los tiempos son de una notebook local | La memoria y la cantidad de consultas no dependen de la máquina, y son las que dejan de responder en producción |

Fuera de alcance: guardar el saldo en la factura (una columna que mantener en cada cobro y anulación, contra el principio 2
del plan), cachear reportes, generar el PDF en segundo plano, cambiar de librería de PDF, paginar los reportes y los
bloques del tablero ajenos a los saldos, que tardan 1,5 s en total.

## 9. Preguntas para el usuario

| # | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿`reports/clients` entra en la corrección, aunque VAL-06 no lo midió? | Sí: es el mismo problema y usa la misma consulta | Registrarlo en la deuda técnica |
| P-2 | ¿Qué umbral se le pide al PDF? | 10 segundos y 200 MB, con hasta 250 filas | El mismo de los demás (3 segundos): obligaría a un máximo de unas 100 filas |
| P-3 | ¿Qué pasa con un PDF de más de 250 filas? | Los reportes imprimen las primeras 250 con una leyenda; los estados de cuenta piden acortar el período o usar el CSV | Rechazar también el PDF de los reportes; o no poner límite y aceptar que uno muy largo falle |
| P-4 | ¿La corrección va en tres entregas? | Sí: cada una se revisa y se compara por separado | Una sola, con un solo pull request más grande |
| P-5 | ¿El saldo de la gestión de cobranza y el aviso diario de vencidas pasan a la misma consulta? | Sí, en la entrega 1: es un cambio chico y deja un solo criterio | Dejarlos como están, porque hoy no fallan |

## 10. Documentación

Por entrega: una sección del historial, el estado en el [plan](plan-facturacion-cobros-siniestros.md) (R-5) y en el
[roadmap](roadmap.md), y su fila en "Última verificación". Con la entrega 3, el límite del PDF en las
[reglas de negocio](reglas-de-negocio.md) (6.14 y las de los estados de cuenta) y la tabla final de mediciones.
