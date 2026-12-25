# Diseño de la Fase 6: validación integral (VAL-01 a VAL-07)

Diseño de la Fase 6 de la línea FCS ([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 6): la validación
de las Fases 0 a 5 en conjunto, antes de dar la línea por cerrada. No agrega funciones, tablas, permisos ni `error_code`:
agrega pruebas, un comando de solo lectura y un script de volumen, y corre lo que ya existe con más alcance.

**Estado:** APROBADO por el usuario el 2026-12-23, con las ocho preguntas de la sección 9 respondidas según la propuesta
(historial 2.208). Entrega 1 (VAL-03 y VAL-04) implementada el 2026-12-23 (historial 2.209), con dos ajustes al diseño:
el 403 se prueba sin resolver los modelos de la ruta, en lugar de armar un documento por ruta, y así se extiende a todas
las rutas; y el aislamiento de los avisos corre con la cola `database` y un worker, no con `sync`. Entrega 2 (VAL-05,
`integrity:check`) implementada el 2026-12-23 (historial 2.210; reglas 6.57), sin dos comparaciones del saldo que no
podían fallar (contra `balanceSums` y contra `reports/receivables`); corrida en el servidor el 2026-12-23 sin hallazgos,
sobre copias del piloto y del taller de prueba (historial 2.211). Entrega 3 (VAL-06, script y mediciones) hecha el
2026-12-23 (historial 2.212): el piloto no tiene facturas, así que el volumen de P-5 y P-6 pasó a ser fijo (50 000
facturas, con escalones de 5000 y 15 000), y R-5 no cumple el umbral; su corrección tiene [diseño propio](diseno-r5.md), aprobado ese día (P-7, historial 2.213)
e implementado en tres entregas, la última el 2026-12-25 (historial 2.214 a 2.216): todos los endpoints medidos cumplen.

**Aceptación del plan:** todo en verde, sin cambios en los `error_code` ni en los códigos HTTP existentes.

## 1. Punto de partida

| VAL | Qué pide el plan | Situación en el código (2026-12-23) |
|---|---|---|
| VAL-01 | Suite completa en SQLite y MySQL | La CI ya la corre en cada push y pull request: el job `backend` corre todo sobre SQLite (las suites `Feature` y `SQLite` de `phpunit.xml`); el job `backend-tests-mysql` corre la suite `Feature` sobre `mysql:9.7`, la versión de producción. La suite `SQLite` (`tests/Feature/Tenancy` y `SeedingTenantTest`) no corre sobre MySQL porque crea bases como archivos; el alta de un taller en MySQL la cubre el job de humo `backend-mysql` (deuda #29, historial 2.129). Última corrida: 963 tests, 21 817 aserciones (`e14f70e`) |
| VAL-02 | Concurrencia en MySQL: emisión, recibos, sesión única por caja, cierre contra pago, lotes, aplicación de saldos, reparto contra facturación, anulación de notas de crédito | `tests/Manual/billing_concurrency.php` tiene 15 escenarios (`emision`, `pagos`, `recibos`, `responsable`, `reparto`, `apertura`, `cierre`, `nota`, `deducible`, `acreditacion`, `liquidacion`, `lote`, `conciliacion`, `saldo`, `anticipo`) y después de cada ronda corre las invariantes del reparto (`AllocationIntegrityService`). La CI lo corre con `todos 8 2` (8 procesos, 2 rondas) en el job `backend-mysql`. Cada entrega lo corrió localmente sobre MySQL 8.4.3 con sus escenarios |
| VAL-03 | Permisos por endpoint contra SEG-01: nadie anula con solo el permiso de registro; nadie aprueba su propia solicitud | 386 de las 400 rutas de `/api` tienen `permission:` (Spatie). Las 14 restantes son públicas (`login`, `branding`), del propio usuario (`me/*`, `logout`, `cash-sessions/current`) o `operation-approvals/{id}/approve|reject|withdraw`, que validan el permiso de la operación en el servicio. `WorkshopRolesTest` comprueba que ningún rol del taller reciba un `*.cancel` financiero y hace pruebas puntuales por rol; no hay una comprobación ruta por ruta contra la [matriz](matriz-permisos.md). `OPERATION_APPROVAL_SELF` se prueba en 2 de las 9 operaciones sensibles (`SensitiveOperation`) |
| VAL-04 | Aislamiento entre talleres: avisos de timbrado y cobranza por taller (suite `Tenancy`) | `ReminderCommandTest` prueba que el comando despacha un job por taller activo y que cada uno corre en su taller, pero con el trabajo reemplazado. Los avisos reales (`NotificationReminderService`: timbrados, facturas por vencer y vencidas de clientes y aseguradoras, seguimientos de cobranza) se prueban en un solo taller (`NotificationReminderTest`, `InsurerCollectionTest`, `InvoiceStampUsageTest`) |
| VAL-05 | Integridad sobre una copia del piloto en una base temporal: fórmula del saldo, porciones facturadas de más, pagos en efectivo sin sesión, documentos sin copia del emisor | `claims:check-allocations` (SIN-05) revisa las porciones facturadas de más, de solo lectura; se corrió en el servidor el 2026-12-18 sin hallazgos. `GET reports/issuer-snapshots` lista los documentos sin copia del emisor. No hay revisión de la fórmula del saldo ni de los cobros en efectivo sin sesión. El runbook de [producción](produccion.md#runbook-procedimientos-operativos), "Restaurar un taller", restaura un respaldo en una base con otro nombre |
| VAL-06 | R-5 con volumen realista | `ReportService::receivables` carga en memoria todas las facturas emitidas con sus pagos, notas, retenciones y saldos a favor, y calcula el saldo de cada una. Lo usan `reports/receivables`, el estado de cuenta del cliente (`ClientStatementService`), el de la aseguradora y `reports/insurers`, que además lo llama una vez por aseguradora. El tablero repite el patrón en `ReportService::receivablesTotal`. No hay datos de volumen ni mediciones |
| VAL-07 | `/revisar-navegador` con cada rol involucrado | Cada entrega revisó sus pantallas. Nunca se recorrieron juntas todas las pantallas financieras y de siniestros |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan, Fase 6 | Aceptación: todo en verde, sin cambios en `error_code` ni códigos HTTP | Ninguna entrega de la fase cambia contratos. Un hallazgo que exija cambiarlos se consulta aparte (regla 2) |
| Plan, regla 1 | `Invoice::balance()` es la única fórmula del saldo | VAL-05 la usa como referencia y compara contra ella lo que la reutiliza |
| Matriz (D-13) | Solo el administrador anula; nadie aprueba su propia solicitud | VAL-03 la toma como la verdad esperada |
| D-07a | Con `cash_session_required` apagado, un cobro en efectivo sin sesión es válido | VAL-05 informa esos cobros, no los cuenta como error (P-4) |
| D-06b | Un documento sin copia del emisor muestra los datos actuales con una leyenda | VAL-05 espera que solo los anteriores a FAC-01 no tengan copia |
| CLAUDE.md, entorno | Nada de datos sobre la base `synctaller`; las revisiones que guardan datos, en una base temporal que se borra al terminar | VAL-02, VAL-06 y VAL-07 corren sobre bases temporales; VAL-05, sobre una copia que se borra al terminar |

## 3. Reglas generales

1. **La fase valida, no corrige en silencio.** Cada hallazgo se registra con su evidencia. Un error de código se corrige
   en su propia rama `fix/…`, con autorización, y su test de regresión. Lo que no se corrige pasa a la deuda técnica.
2. **Sin cambios de contrato.** Si una corrección necesitara cambiar un `error_code`, un código HTTP o un permiso, se
   consulta antes, como una decisión de negocio.
3. **La evidencia queda en el roadmap.** Cada VAL deja su fila en "Última verificación", con los números de la corrida.
4. **Lo que se agrega queda como regresión.** Los tests nuevos entran en la suite y la CI los corre en cada push.

## 4. Validaciones propuestas

### VAL-01: suite completa en SQLite y MySQL

1. **Evidencia:** la corrida de la CI sobre el commit de `main` que cierra la fase, con sus tres jobs del backend en
   verde: `backend` (SQLite, todo), `backend-tests-mysql` (MySQL 9.7, `Feature`) y `backend-mysql` (alta de un taller y
   concurrencia). Corre en el motor de producción. La corrida local usa MySQL 8.4.3 y no agrega cobertura (P-1).
2. **Sin cambios a la división de suites:** la suite `SQLite` sigue solo sobre SQLite (historial 2.129).
3. **Va al final:** VAL-01 se registra después de las demás entregas, porque cada una agrega tests.

### VAL-02: concurrencia en MySQL

1. **Cobertura del plan contra los escenarios:**

   | Pide el plan | Escenario |
   |---|---|
   | Emisión | `emision` |
   | Recibos | `recibos`, `pagos` |
   | Sesión única por caja | `apertura` |
   | Cierre contra pago | `cierre` |
   | Lotes | `lote` |
   | Aplicación de saldos | `saldo` |
   | Reparto contra facturación | `reparto`, `responsable`, `deducible` |
   | Anulación de notas de crédito | `nota` |

   Además corren `acreditacion`, `liquidacion`, `conciliacion` y `anticipo`, de las Fases 2B y 3.
2. **Hueco a revisar al implementar:** que `saldo` cubra también la devolución en efectivo contra el cierre de la sesión
   (COB-07: saldo a favor → sesión de caja). Si no la cubre, se agrega al escenario; no hace falta uno nuevo.
3. **Corrida extendida:** `todos 8 10` (8 procesos, 10 rondas) sobre MySQL 8.4.3 local, en un taller de demostración con
   base temporal que se borra al terminar. La CI sigue con `todos 8 2` sobre MySQL 9.7, como regresión.
4. **Sin cambios al script** salvo el punto 2 y los hallazgos.

### VAL-03: permisos por endpoint contra la matriz

Un test nuevo, `tests/Feature/Access/EndpointPermissionTest.php`, con la matriz como dato:

1. **Matriz como dato:** `tests/Fixtures/permission-matrix.php` transcribe la [matriz](matriz-permisos.md) (secciones 1
   y 3): por permiso financiero o de siniestros, los roles que lo reciben. El test exige que
   `RolesAndPermissionsSeeder::workshopRoles()` asigne exactamente eso. Si cambia la matriz, cambian el documento y el
   archivo, en la misma rama.
2. **Toda ruta tiene permiso:** recorre las rutas de `/api` y exige un `permission:` en cada una, salvo una lista cerrada
   con las 14 de hoy, cada una con su motivo. Una ruta nueva sin permiso hace fallar el test.
3. **El permiso existe:** el nombre de cada `permission:` existe en el seeder. Con el administrador no se nota (pasa todo
   por `Gate::before`), por eso no alcanza con probarlo a él.
4. **Registrar no es anular:** cada ruta de anulación financiera (`*/cancel` con un `*.cancel` en la matriz) responde
   `403 FORBIDDEN` al rol que registra el documento y `403` a los demás roles del taller. Se arma un documento real por
   ruta, porque con un id inexistente la ruta respondería 404 antes de mirar el permiso.
5. **Nadie aprueba su propia solicitud:** para cada una de las 9 operaciones de `SensitiveOperation`, con la política
   que pide aprobación, el que la solicitó recibe `403 OPERATION_APPROVAL_SELF` al aprobarla y al rechazarla, aunque sea
   administrador (`OperationApprovalService::lockPendingForDecision`). Otro usuario con el permiso `approve-*` la decide.
6. **Tabla ruta por rol:** la combinación de los puntos 1 y 2 da, para cada ruta, qué roles pasan. El test no la escribe
   en un archivo; si se quiere como anexo de la matriz, es P-2.

### VAL-04: aislamiento de los avisos entre talleres

Un test nuevo en `tests/Feature/Tenancy` (suite `SQLite`), con dos talleres reales (`UsesTenantDatabases`) y el job
`SendTenantReminders` sin reemplazar:

1. **Timbrado:** un timbrado por vencer solo en el taller A. Solo los usuarios de A reciben el aviso interno y solo se
   marca `expiry_alerted_at` en A.
2. **Cobranza:** una factura vencida de una aseguradora y un seguimiento de cobranza agendado para hoy solo en el taller
   B. El email sale al cliente de B, con los datos del emisor de B, y el aviso interno va solo a los usuarios de B.
3. **Mismos ids en los dos talleres:** los documentos de A y B se crean con los mismos ids, para que un aviso que leyera
   la base equivocada se note.
4. **Un taller con error no frena al otro:** ya lo prueba `ReminderCommandTest`; no se repite.

### VAL-05: integridad sobre una copia del piloto

1. **Comando nuevo, de solo lectura:** `integrity:check {--tenant=} {--database=}`. Reúne las cuatro revisiones e imprime
   los hallazgos por revisión; sale con 1 si hay alguno. No escribe nada, y `claims:check-allocations` sigue igual.
2. **Fórmula del saldo:** por cada factura emitida, compara `balance()` contra el saldo con las sumas precargadas
   (`Invoice::balanceSums`), que es lo que usan los listados; el saldo no puede ser negativo ni mayor que el total más
   los saldos a favor generados; `paymentStatus()` es coherente con el saldo. Por cliente, compara la suma de los saldos
   contra `reports/receivables` y contra el saldo final de su estado de cuenta (`FinancialLedgerQuery`). Una factura
   anulada con cobros, retenciones o aplicaciones vigentes también es un hallazgo.
3. **Porciones facturadas de más:** `AllocationIntegrityService::findings()`, lo mismo que `claims:check-allocations`.
4. **Cobros en efectivo sin sesión:** cobros, pagos a proveedores y devoluciones en efectivo vigentes sin
   `cash_session_id`, separados en anteriores a COB-02 (esperables), posteriores con `cash_session_required` apagado
   (válidos por D-07a: se informan) y posteriores con el ajuste encendido (hallazgo) (P-4).
5. **Documentos sin copia del emisor:** la consulta de `reports/issuer-snapshots`, separada en anteriores al despliegue
   de FAC-01 (esperables, D-06b) y posteriores (hallazgo).
6. **Dónde corre (P-3):** en el servidor, sobre una copia del piloto restaurada desde el respaldo de la noche en una base
   temporal (`synctaller_<taller>_val`), con el procedimiento "Restaurar un taller" del runbook pero sin pasar el taller
   a esa base. `--database` usa la configuración del taller y apunta la conexión a esa base: solo acepta un nombre con
   el prefijo `synctaller_` y el sufijo `_val`. Al terminar se borra la base. Los datos personales no salen del
   servidor.
7. **Requiere despliegue:** el comando llega al servidor con el despliegue normal. Lo corre el usuario y comparte la
   salida, que no trae datos personales: solo ids, códigos de documento e importes.

### VAL-06: R-5 con volumen realista

1. **Script de volumen:** `tests/Manual/receivables_volume.php <base> <escala>`. Llena un taller de demostración con base
   temporal en MySQL 8.4.3 local, con inserciones directas por lotes: es carga, no un seeder, y pasar por los servicios
   tardaría horas. El volumen sale de multiplicar el del piloto (P-5). Se niega a correr sobre una base que no sea de
   demostración, como `billing_concurrency.php`.
2. **Qué mide:** tiempo y memoria pico (`memory_get_peak_usage`) de `reports/receivables` (JSON, CSV y PDF), el estado
   de cuenta de un cliente con muchas facturas, el estado de cuenta de una aseguradora, `reports/insurers` y el tablero
   (`receivablesTotal`).
3. **Umbral (P-6):** cada uno en menos de 3 segundos y con menos de 128 MB de memoria pico, con 10 veces el volumen
   actual del piloto.
4. **Si no lo cumple:** la corrección (el saldo calculado con las sumas precargadas o en SQL, sin cargar las relaciones,
   y `reports/insurers` sin llamar al reporte una vez por aseguradora) es una entrega aparte, con su diseño y sin cambiar
   la respuesta: los mismos números, comprobados contra la versión anterior con los mismos datos (P-7).

### VAL-07: revisión en el navegador

1. **Pantallas:** las de las Fases 0 a 5: facturas y facturas de anticipo (con el detalle), cobros, resumen de caja,
   cajas y sesiones, timbrados, cuentas bancarias, procesadoras, acreditaciones, lotes de pago, conciliaciones, saldos a
   favor, cobranza, autorizaciones y políticas, la ficha del cliente (estado de cuenta), la de la aseguradora (cuenta),
   los siniestros (lista, tablero y detalle con etapas, requisitos y línea de tiempo) y los reportes nuevos (pendientes de
   acreditación, aseguradoras y documentos sin copia del emisor).
2. **Roles:** administrador, cajero, recepcionista y jefe de taller, según los permisos de cada pantalla; depósito y
   mecánico, para el 403 en las que no les corresponden.
3. **Cómo:** con `/revisar-navegador`, en tandas por módulo, sobre su entorno aislado (SQLite temporal que se borra al
   terminar). Un flujo por pantalla: listar, ver el detalle y una operación de registro; una anulación con el
   administrador.

## 5. Datos, API y permisos

* **Base de datos:** ninguna tabla ni columna nueva. Sin migraciones.
* **API:** ninguna ruta nueva ni cambio de contrato.
* **Permisos:** ninguno nuevo. La matriz no cambia; VAL-03 la verifica.
* **Comandos:** `integrity:check`, de solo lectura (VAL-05).
* **Interfaz:** sin cambios.

## 6. Entregas

| # | Contenido | Rama | Por qué en este orden |
|---|---|---|---|
| 1 | VAL-03 y VAL-04: los dos tests nuevos | `test/val-03-04-permisos-y-avisos` | Solo tests: si encuentran algo, la corrección entra antes de las demás corridas |
| 2 | VAL-05: `integrity:check`, con sus tests sobre datos armados con cada hallazgo | `feature/val-05-integridad` | Necesita un despliegue antes de correr sobre la copia del piloto |
| 3 | VAL-06: script de volumen y mediciones (y, si hace falta, el diseño de la corrección de R-5) | `test/val-06-volumen` | Independiente; una corrección de R-5 va antes del cierre |
| 4 | VAL-02 extendida, VAL-07 y VAL-01: las corridas de cierre | `docs/val-cierre` | Con todo lo anterior en `main`: la CI sobre ese commit es la evidencia final |

La fase cierra con la entrega 4 y el resultado de VAL-05 en el servidor.

## 7. Riesgos

| Riesgo | Mitigación |
|---|---|
| La copia del piloto expone datos personales | Se restaura y se revisa en el servidor; la salida solo trae ids, códigos e importes; la base se borra al terminar |
| El comando de VAL-05 escribe por error | Sin escritura en el código, y un test que lo corre dentro de una transacción y comprueba que no cambió ninguna tabla |
| VAL-03 duplica la matriz en un archivo | El test falla si el seeder y el archivo difieren; documento y archivo cambian en la misma rama |
| La corrida extendida de VAL-02 tarda | Es local y manual; la CI mantiene `todos 8 2` |
| Un hallazgo de VAL-05 en datos del piloto | No se corrige en la base: se informa al usuario y se decide caso por caso, como R-1 en SIN-05 |

## 8. Fuera de alcance

* La deuda #31 (anulaciones del taller sin traza) y #33 (numeración con `max() + 1` de entregas y pagos a
  proveedores): no son financieras de FCS o no están en el plan (P-8).
* El borrado físico de los adjuntos de FAC-03 a los 5 años, la regla definitiva de INT-02 (espera N-1) y las
  notificaciones por WhatsApp.
* Pruebas de carga del servidor (requests concurrentes contra Nginx y PHP-FPM): VAL-06 mide consultas, no la
  infraestructura.

## 9. Preguntas para el usuario

| # | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿La CI sobre `main` alcanza como evidencia de VAL-01, o se pide además una corrida local completa? | Alcanza: corre en MySQL 9.7, como producción | Corrida local completa en SQLite y en MySQL 8.4.3 (unos 15 minutos) |
| P-2 | ¿Se agrega a la matriz un anexo con la tabla ruta por rol? | No: el test la garantiza y el anexo quedaría viejo con cada ruta nueva | Anexo generado por un comando, actualizado en cada entrega |
| P-3 | ¿Dónde corre VAL-05? | En el servidor, sobre una copia restaurada en una base temporal que se borra al terminar | Directamente sobre la base del piloto, de solo lectura, como `claims:check-allocations` el 2026-12-18; o una copia en la máquina local (los datos personales salen del servidor) |
| P-4 | ¿Un cobro en efectivo sin sesión posterior a COB-02, con `cash_session_required` apagado, es un hallazgo? | No: se informa aparte, porque D-07a lo permite | Hallazgo, y se propone encender el ajuste en el piloto |
| P-5 | ¿Cuál es el volumen actual del piloto (clientes, facturas emitidas, cobros, aseguradoras)? | Lo cuenta el usuario en el servidor con una consulta de solo lectura que se prepara junto con la entrega 3 | Fijar un volumen sin mirar el piloto: 5 000 clientes, 50 000 facturas y 30 aseguradoras |
| P-6 | ¿El umbral de VAL-06 es 3 segundos y 128 MB con 10 veces el volumen del piloto? | Sí | Otro umbral o multiplicador |
| P-7 | Si R-5 no cumple el umbral, ¿la corrección entra en la Fase 6? | Sí, como entrega aparte con su diseño, antes del cierre | Se registra en la deuda técnica y la fase cierra igual |
| P-8 | ¿VAL-02 incluye la deuda #33 (numeración de entregas y pagos a proveedores)? | No: está fuera del plan y sigue en la deuda | Escenarios nuevos y corrección dentro de la fase |

## 10. Pruebas y documentación

* **Entrega 1:** los dos tests nuevos. Cada comprobación se prueba quitándola: una ruta sin permiso, un rol con un
  `*.cancel` y un aviso que lee la base del otro taller tienen que hacer fallar el test.
* **Entrega 2:** tests de `integrity:check` con datos armados para cada revisión (sin hallazgos, con hallazgos y con los
  casos esperables), el de solo lectura y su prueba en MySQL 8.4.3.
* **Entrega 3:** el script y una tabla con las mediciones en el historial.
* **Por entrega:** reglas de negocio (solo `integrity:check`), una sección del historial, el estado en el
  [plan](plan-facturacion-cobros-siniestros.md) y el [roadmap](roadmap.md), y la fila de "Última verificación".
