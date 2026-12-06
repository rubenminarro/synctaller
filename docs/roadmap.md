# Roadmap

Fuente de verdad del estado de **todas las fases y entregas** del proyecto, de las próximas tareas y de la última
verificación de los tests. Las fases conservan su numeración original y no se renumeran. El detalle técnico de cada
módulo está en [`modulos.md`](modulos.md) y el motivo de cada decisión, en el [historial](historial.md).

**El sistema está publicado desde el 2026-12-01 y atiende al taller piloto `autopora` desde el 2026-12-04:** las
Fases A a D están completas.

## Próximas tareas

Ninguna entrega empieza sin autorización del usuario, y cada una con su plan aprobado antes de implementar.

| Orden | Tarea | Bloqueo |
|---|---|---|
| — | Sin tareas definidas: la próxima la decide el usuario | — |

## Fases

### Módulos base y FASES 9 a 25

| Fase | Contenido | Estado |
|---|---|---|
| Hasta FASE 9 | Autenticación, usuarios, clientes, vehículos, recepción, diagnóstico, presupuestos, OT, respuestas y excepciones | COMPLETADO |
| FASE 9.14 | Auditoría de excepciones y controllers | COMPLETADO |
| FASE 10 | Catálogo de repuestos, categorías y proveedores | COMPLETADO |
| FASE 11 | Inventario | COMPLETADO |
| FASE 12 | Repuestos en la OT | COMPLETADO |
| FASE 13 | Servicios y mano de obra | COMPLETADO |
| FASE 14 | Cierre económico | COMPLETADO |
| FASE 15 | Facturación | COMPLETADO |
| FASE 16 | Pagos | COMPLETADO |
| FASE 17 | Entrega del vehículo | COMPLETADO |
| FASE 18 | Historial del vehículo | COMPLETADO |
| FASE 19 | Mantenimiento preventivo | COMPLETADO |
| FASE 20 | Reportes y dashboard | COMPLETADO |
| FASE 21 | Compras | COMPLETADO |
| FASE 22 | Pagos a proveedores | COMPLETADO |
| FASE 23 | Notificaciones por email y bandeja interna | COMPLETADO |
| FASE 24 | Exportación y comprobantes | COMPLETADO |
| FASE 25 | Auditoría | COMPLETADO |

Entre fases se hicieron además preferencias y logo, datos de ejemplo por escenarios, catálogo de ítems de diagnóstico y
actualizaciones de Laravel y dependencias (historial 2.39 a 2.53, 2.77 y 2.79). El diseño original de estas fases está en
la parte 1 del [historial](historial.md).

### Módulo de aseguradoras

Plan de §9 de la [especificación](especificacion-aseguradoras.html). Detalle por entrega en
[`modulos.md`](modulos.md#aseguradoras-y-siniestros).

| Línea | Entrega | Estado |
|---|---|---|
| E | E0 a E5: correcciones previas | COMPLETADO |
| M | M1 a M9 y P10 | COMPLETADO |
| M | M10: deducible facturado | COMPLETADO, encendido desde el 2026-11-25 con V16 (2.89) |
| M | M11: reportes | COMPLETADO |
| M | M11: avisos a la aseguradora | PENDIENTE (V7) |
| M | M12: retenciones de IVA y renta | COMPLETADO |
| FA | FA0 a FA4, M10 y M12 en el frontend | COMPLETADO |

Las entregas de las respuestas de la contadora (historial 2.83) quedaron completas el 2026-11-25 con V16 y el encendido
de M10 (2.89).

### Línea T: infraestructura SaaS

Operar varios talleres, con una base por taller. Detalle por entrega en [`modulos.md`](modulos.md#infraestructura-saas).

| Entrega | Estado |
|---|---|
| T0: spike | COMPLETADO (2.58 y 2.80) |
| T1: configuración en la base | COMPLETADO |
| T2: central e identificación | COMPLETADO: pasos 1 (central, paquete y modelo `Tenant`) y 2 (identificación por host) el 2026-11-25; paso 3 (preparar el taller, `TenantRuntime`) el 2026-11-26 |
| T3: colas, cache, permisos y scheduler | COMPLETADO: paso 4 (colas por taller, cola y cache en la central) el 2026-11-26 (2.96); paso 5 (scheduler por taller y fallo cerrado) el 2026-11-26 (2.97) |
| T4: storage | COMPLETADO el 2026-11-26 (2.98) |
| Tarea P8: fotos y firmas a privado | COMPLETADO el 2026-11-27, en 3 pasos (2.106) |
| T5: ciclo de vida | COMPLETADO el 2026-11-26, en 5 pasos (2.101 a 2.105): `tenants:migrate`, sin tablas de cola y cache en las bases de taller, alta completa, suspensión y baja, restauración y runbooks |
| T6: primera alta en producción | Pasó a ser la Fase D (taller piloto), abajo |

Los pasos 0 a 7 de la revisión del spike son internos de T2, T3 y T5, no fases nuevas (historial 2.80).

### Producción: Fases A a D

Plan del usuario para pasar del sistema publicado al primer taller. La arquitectura (V9a, 2.109) y la
infraestructura (V9b, 2.111) se decidieron antes; el inventario del servidor está en [`produccion.md`](produccion.md).

| Fase | Contenido | Estado |
|---|---|---|
| Montaje del servidor | Pasos 1 a 6: servidor, acceso, seguridad, DNS, respaldos, correo, PHP, Nginx, MySQL, certificado y despliegue | COMPLETADO el 2026-12-01 (2.113 y 2.114). Publicado en `https://synctaller.com`, sin talleres |
| Fase A | Documentación del servidor y prefijo `synctaller_` obligatorio para las bases | COMPLETADO el 2026-12-01 (2.114 y 2.115) |
| Fase B | Catálogo inicial por taller, separado de la demo (`tenants:seed`, `tenants:create --demo`) | COMPLETADO el 2026-12-02 (2.116), en `main` con la CI en verde |
| Fase C | Requisitos antes del primer taller comercial: C1 a C5 (abajo) | COMPLETADO el 2026-12-02 (C1 a C5), en el repositorio y en el servidor (paso 7 del montaje, 2.122) |
| Fase D | Taller piloto (antes T6): alta del piloto con el catálogo, un taller de pruebas con la demo y una restauración de prueba desde R2 | COMPLETADO el 2026-12-04, en el servidor ([paso 8](produccion.md#paso-8-fase-d-en-el-servidor-hecho)). Desde el 2026-12-02 (2.123): taller de prueba #1 (`prueba.synctaller.com`, demo) y antivirus probado por la aplicación. Primer respaldo nocturno con el taller #1 en R2 el 2026-12-03; su importación falló por las líneas de GTID del dump, corregido en `tenants:backup` (2.124). Restauración de prueba del taller #1 desde R2 hecha el 2026-12-03 (2.125). Alta del piloto, taller #2 (`autopora.synctaller.com`, comercial), hecha el 2026-12-04 (2.126), con su primer login ese mismo día |

### Fase C: requisitos antes del primer taller comercial

Orden y decisiones del usuario del 2026-12-02: C5 primero, después C1 a C4.

| Entrega | Estado |
|---|---|
| C5: límite de intentos del login | COMPLETADO el 2026-12-02 (2.117), en `main` con la CI en verde. En el servidor desde el 2026-12-02 (2.122) |
| C1: re-codificación de las imágenes subidas | COMPLETADO el 2026-12-02 (2.118), en `main` con la CI en verde |
| C2: antivirus para los PDF | COMPLETADO el 2026-12-02 (2.119), en `main` con la CI en verde. ClamAV en el servidor desde el 2026-12-02 (2.122) |
| C3: monitoreo | COMPLETADO el 2026-12-02 (2.120), en `main` con la CI en verde. Activo en el servidor desde el 2026-12-02, con Better Stack (2.122) |
| C4: gráficos | COMPLETADO el 2026-12-02 (2.121): Chart.js 4.6.1 (MIT) en lugar de ApexCharts |

Requisitos que ya se cumplieron antes de la Fase C: fotos y firmas privadas (P8, 2.106) y validación del subdominio en el
alta (deuda #28, 2.110).

## Pendiente sin fase

| Tema | Estado |
|---|---|
| Notificaciones por WhatsApp | PENDIENTE, sin diseño |
| Avisos a la aseguradora (M11) | PENDIENTE, a la espera de V7 |
| Validaciones externas (contador, legal, talleres) | §10 de la [especificación](especificacion-aseguradoras.html) |
| Deuda técnica | [`deuda-tecnica.md`](deuda-tecnica.md) |

## Última verificación

Resultado de cada corrida de los tests: la local de cada entrega y la de la CI sobre `main` después del merge. La fila nueva va arriba de todo.

| Fecha | Backend | Frontend | Notas |
|---|---|---|---|
| 2026-12-06 | 709 tests en verde, 10366 aserciones (antes de la próxima tarea); sobre MySQL 9.7.4, la suite `Feature`: 569 en verde, 9569 aserciones; Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Prefijo de cache en stores ya resueltos, deuda #21 (historial 2.131). Corrida de la CI sobre `main` (`f49b978`), no local |
| 2026-12-05 | Tests puntuales en verde: `tests/Feature/Tenancy` (135, 784 aserciones; con el test nuevo de `SwitchTenantTest`, que falla sin la corrección), `Auth` y `Access` (33, 279 aserciones); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend | Prefijo de cache en stores ya resueltos, deuda #21 (historial 2.131). Corrida local en la rama `fix/deuda-21-prefijo-cache`, sin la suite completa. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-04 | 708 tests en verde, 10363 aserciones (antes de la próxima tarea); sobre MySQL 9.7.4, la suite `Feature`: 569 en verde, 9569 aserciones; Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Disco `local` sin `serve`, deuda #14 (historial 2.130). Corrida de la CI sobre `main` (`445676e`), no local |
| 2026-12-04 | Tests puntuales en verde (165 corridas, 917 aserciones): `tests/Feature/Http` (con `LocalDiskNotServedTest`, 2 nuevos, comprobados con `serve` activo), `Uploads` y `Tenancy`; Pint sin pendientes | ESLint (sin cambios en el frontend) | Disco `local` sin `serve`, deuda #14 (historial 2.130). Corrida local en la rama `fix/deuda-14-disco-local`, sin la suite completa. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-04 | 706 tests en verde, 10358 aserciones (antes de la próxima tarea); sobre MySQL 9.7.4, la suite `Feature`: 567 en verde, 9564 aserciones; Pint sin pendientes | Vitest en verde (71), ESLint y build | Suite del backend sobre MySQL, deuda #29 (historial 2.129). Corrida de la CI sobre `main` (`40764b5`), no local |
| 2026-12-04 | Tests puntuales en verde (46 corridas, 601 aserciones): `DeductibleNetModeTest`, `UserPreferenceTest` y `CatalogSeederTest` sobre MySQL 8.4.3 y sobre SQLite, `HealthCheckTest` y `SwitchTenantTest` sobre SQLite; antes, la suite `Feature` entera sobre MySQL: 564 de 567 en verde y 3 fallas de los tests, las corregidas; Pint sin pendientes | ESLint (sin cambios en el frontend) | Suite del backend sobre MySQL, deuda #29 (historial 2.129). Corrida local en la rama `test/suite-mysql`, sin la suite completa después de las correcciones. Sin revisión en el navegador: no cambió ninguna pantalla |
| 2026-12-04 | 706 tests en verde, 10358 aserciones (antes de la próxima tarea); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Laravel 13.44.1 y Symfony 7.4.24, deuda #30 (historial 2.127). Corrida de la CI sobre `main` (`1b498a6`), no local |
| 2026-12-04 | Tests puntuales en verde (325 corridas, 4142 aserciones): `tests/Feature/Http`, `Uploads`, `Claims`, `Budgets`, `Auth`, `Access`, `Clients`, `Notifications`, `Deliveries` y `Tenancy`; Pint sin pendientes; `composer audit` sin avisos | ESLint (sin cambios en el frontend) | Laravel 13.44.1 y Symfony 7.4.24 (deuda #30, historial 2.127). Corrida local en la rama `fix/seguridad-laravel-symfony`, sin la suite completa. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-03 | 706 tests en verde, 10358 aserciones (antes de la restauración de prueba); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Respaldo sin las líneas de GTID (historial 2.124). Corrida de la CI sobre `main` (`5db6477`), no local |
| 2026-12-03 | Tests puntuales en verde (23 corridas, 123 aserciones): `BackupTenantsCommandTest` (1 nuevo, comprobado quitando su protección) y `RestoreTenantCommandTest`; Pint sin pendientes | ESLint (sin cambios en el frontend) | Respaldo sin las líneas de GTID (historial 2.124). Corrida local en la rama `fix/respaldo-sin-gtid`, sin la suite completa. Error y corrección reproducidos en Docker (`mysql:9.7`) con los permisos de producción, también el filtro para los dumps anteriores. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-02 | Sin corrida: el cambio no tocó el backend (la CI lo omite por rutas) | Vitest en verde (71), ESLint y build | C4, gráficos con Chart.js (historial 2.121). Corrida de la CI sobre `main` (`cd1cd42`), no local. Fase C completa en el repositorio |
| 2026-12-02 | Sin corrida: el cambio no tocó el backend | Vitest (`ChartCanvas.test.tsx`, 7 nuevos, y `src/features/reports`: 10 en verde), ESLint y build; cada protección comprobada quitándola | C4, gráficos con Chart.js (historial 2.121). Corrida local en la rama `feature/c4-chartjs`, sin la suite completa. Revisión en navegador de Ventas, Productividad y Presupuestos con administrador (claro y oscuro), cajero, jefe de taller, recepcionista y mecánico (403), en el entorno aislado (SQLite) |
| 2026-12-02 | 705 tests en verde, 10356 aserciones (antes de C4); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | C3, monitoreo (historial 2.120). Corrida de la CI sobre `main` (`8af83b9`), no local |
| 2026-12-02 | Tests puntuales en verde (160 corridas, 1071 aserciones): `tests/Feature/Monitoring` (16 nuevos), `tests/Feature/Uploads` (1 nuevo en `VirusScannerTest`), `tests/Feature/Http`, `ClaimDocumentTest`, `LoginThrottleTest`, `NotificationReminderTest` y los de `Tenancy` que miran el log; cada protección comprobada quitándola; Pint sin pendientes | ESLint (sin cambios en el frontend) | C3, monitoreo (historial 2.120). Corrida local en la rama `feature/c3-monitoreo`, sin la suite completa. PING probado contra el clamd real en Docker. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-02 | 688 tests en verde, 10291 aserciones (antes de C3); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | C2, antivirus para los PDF (historial 2.119). Corrida de la CI sobre `main` (`48c07fa`), no local |
| 2026-12-02 | Tests puntuales en verde (74 corridas, 1921 aserciones): `tests/Feature/Claims` (con 4 nuevos en `ClaimDocumentTest`) y `tests/Feature/Uploads` (con `VirusScannerTest`, 8 nuevos); cada protección comprobada quitándola; Pint sin pendientes | ESLint (sin cambios en el frontend) | C2, antivirus para los PDF (historial 2.119). Corrida local en la rama `feature/c2-antivirus`, sin la suite completa. Prueba con el clamd real en Docker (historial 2.119). Revisión en navegador de los documentos del siniestro con administrador y recepcionista, en el entorno aislado (SQLite) |
| 2026-12-02 | 676 tests en verde, 10218 aserciones (antes de T6); Pint sin pendientes | Vitest en verde (64), ESLint y build | Unificación de la documentación (PR #67): solo documentación y rutas de docs en comentarios del backend. Corrida de la CI sobre `main` (`ff88ee5`), no local |
| 2026-12-02 | 676 tests en verde, 10218 aserciones (antes de T6); Pint sin pendientes | Vitest en verde (64), ESLint y build | C1, re-codificación de las imágenes subidas (historial 2.118). Corrida de la CI sobre `main` (`1f95e7c`), no local |
| 2026-12-02 | Tests puntuales en verde (183 corridas, 3574 aserciones): `tests/Feature/Uploads` (`ImageSanitizerTest`, 7 nuevos), `Receptions`, `Deliveries`, `Claims`, `Settings`, `Documents`, `Http` y `DatabaseSeederTest`; cada protección comprobada quitándola; Pint sin pendientes | Vitest (`WorkshopSettingsCard.test.tsx`, 4), ESLint y build | C1, re-codificación de las imágenes subidas (historial 2.118). Corrida local en la rama `feature/c1-imagenes`, sin la suite completa. Revisión en navegador de la recepción (foto con EXIF girada) y de la configuración del sistema (favicon solo PNG) con el administrador, en el entorno aislado (SQLite) |
| 2026-12-02 | 664 tests en verde, 10140 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | C5, límite de intentos del login (historial 2.117). Corrida de la CI sobre `main` (`c41d688`), no local |
| 2026-12-02 | Tests puntuales en verde (47 corridas): `tests/Feature/Auth`, `Http` y `Access` (46, 337 aserciones, con `LoginThrottleTest`, 5 nuevos) y `LoginThrottleTenantsTest` (1 nuevo, 7 aserciones); cada protección comprobada quitándola; Pint sin pendientes | ESLint (sin cambios en el frontend) | C5, límite de intentos del login (historial 2.117). Corrida local en la rama `feature/c5-limite-login`, sin la suite completa. Nginx validado con `nginx -t` y 25 pedidos en Docker (`nginx:1.30`). Revisión en navegador del login (bloqueo de `jefetaller1` y entrada de `caja1`), en el entorno aislado (SQLite) |
| 2026-12-02 | 658 tests en verde, 10072 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Fase B, catálogo inicial por taller (historial 2.116). Corrida de la CI sobre `main` (`a8f5ce1`), no local |
| 2026-12-02 | Tests puntuales en verde (143 corridas): `tests/Feature/Seeders` (11, 182 aserciones, con `CatalogSeederTest`, 5 nuevos) y `tests/Feature/Tenancy` (132, con `SeedTenantsCommandTest`, 6 nuevos, y 2 nuevos en `CreateTenantCommandTest`; la carpeta dio 131 en verde y `TenantQueueTablesTest`, ajustado a la `000075`, se repitió en verde: 3, 31 aserciones); Pint sin pendientes | ESLint (sin cambios en el frontend) | Fase B, catálogo inicial por taller (historial 2.116). Corrida local en la rama `feature/catalogo-taller`, sin la suite completa. Las protecciones del registro de claves y del padre borrado, comprobadas quitándolas. Alta, resincronización y rechazo de la demo probados en MySQL con una central y un taller temporales, ya borrados. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-01 | 645 tests en verde, 9997 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Prefijo `synctaller_` en el alta y la restauración (historial 2.115). Corrida de la CI sobre `main` (`816e6cb`), no local |
| 2026-12-01 | Tests puntuales en verde (38 corridas, 244 aserciones): `CreateTenantCommandTest`, `RestoreTenantCommandTest` y `DiscardTenantCommandTest`, con 4 nuevos (los 3 de la regla comprobados con el prefijo vacío); Pint sin pendientes | ESLint (sin cambios en el frontend) | Prefijo `synctaller_` en el alta y la restauración (historial 2.115). Corrida local en la rama `feature/prefijo-base-taller`, sin la suite completa. Sin revisión en navegador: las pantallas no cambian |
| 2026-12-01 | 641 tests en verde, 9983 aserciones (antes de T6); Pint sin pendientes | Vitest en verde (64), ESLint y build | Deuda #24 (historial 2.112). Corrida de la CI sobre `main` (`f07cb70`), no local |
| 2026-12-01 | 639 tests en verde, 9953 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Fase 6 del lado del repositorio (historial 2.113). Corrida de la CI sobre `main` (`4fd7fe9`), no local |
| 2026-12-01 | Tests puntuales en verde: `tests/Feature/Tenancy` (120 corridas, 708 aserciones, con `BackupTenantsCommandTest`, 7 nuevos, cada protección comprobada quitándola); Pint sin pendientes | ESLint (sin cambios en el frontend) | Fase 6 del lado del repositorio (historial 2.113). Corrida local en la rama `feature/despliegue`, sin la suite completa. `deploy.sh`: sintaxis (`bash -n`) y la lógica de releases sobre carpetas de prueba; los archivos del servidor se prueban en la fase 6. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-30 | Tests puntuales en verde: `WorkshopSettingsTest` (16, 149 aserciones; 3 nuevos en lugar de 1, los dos que cubren el cambio comprobados quitando su protección); Pint sin pendientes | Vitest (`src/features/system-settings`, 4), ESLint y build | Deuda #24 (historial 2.112). Corrida local en la rama `fix/deuda-24-configuracion-vacia`, sin la suite completa. Revisión en navegador con administrador y cajero (403), en el entorno aislado (SQLite) |
| 2026-11-30 | 632 tests en verde, 9909 aserciones (antes de T6); Pint sin pendientes | Vitest en verde (64), ESLint y build | V9b, versiones de producción (historial 2.111). Corrida de la CI sobre `main` (`8e98942`), no local |
| 2026-11-30 | 632 tests en verde, 9909 aserciones (antes de T6), con `resend/resend-php` y `league/flysystem-aws-s3-v3` instalados; Pint sin pendientes (PHP 8.3.30 local; la CI corre 8.5) | Vitest en verde (64), ESLint y build, con Node 26.13.1 | V9b, versiones de producción (historial 2.111). Corrida local en la rama `chore/infra-versiones-produccion`, suite completa a pedido del usuario. El job `backend-mysql` (MySQL 9.7) se valida en la CI del PR. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-30 | 632 tests en verde, 9909 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Deuda #28 (historial 2.110). Corrida de la CI sobre `main` (`dd568ce`), no local |
| 2026-11-30 | Tests puntuales en verde: `tests/Feature/Tenancy` (113, 664 aserciones, con 4 nuevos en `CreateTenantCommandTest`, cada protección comprobada quitándola); Pint sin pendientes | ESLint (sin cambios en el frontend) | Deuda #28 (historial 2.110). Corrida local en la rama `fix/deuda-28-subdominio`, sin la suite completa. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-30 | 628 tests en verde, 9866 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Deuda #27 (historial 2.108). Corrida de la CI sobre `main` (`c0afbcd`), no local |
| 2026-11-30 | Tests puntuales en verde (240, 2168 aserciones): `tests/Feature/Http` (con `InvalidUtf8Test`, 7 nuevos: sin el middleware fallan 5), `Receptions`, `Auth`, `Access`, `Deliveries`, `Settings` y `Tenancy`; Pint sin pendientes | ESLint (sin cambios en el frontend) | Deuda #27 (historial 2.108). Corrida local en la rama `fix/deuda-27-utf8`, sin la suite completa. Sin revisión en navegador: el navegador envía UTF-8 y las pantallas no cambian |
| 2026-11-27 | 621 tests en verde, 9831 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Deuda #26 (historial 2.107). Corrida de la CI sobre `main` (`519df5b`), no local |
| 2026-11-27 | Tests puntuales en verde: `tests/Feature/Receptions` (45, 538 aserciones, con 2 nuevos en `ReceptionTest`, cada protección comprobada quitándola); Pint sin pendientes | ESLint (sin cambios en el frontend) | Deuda #26 (historial 2.107). Corrida local en la rama `fix/deuda-26-fotos-recepcion`, sin la suite completa. Sin revisión en navegador: las pantallas y la respuesta no cambian |
| 2026-11-27 | 619 tests en verde, 9822 aserciones (antes de T6); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Tarea P8, paso 3 (historial 2.106). Corrida de la CI sobre `main` (`32bcd98`), no local. P8 completa |
| 2026-11-27 | Tests puntuales en verde: `tests/Feature/Tenancy` (109, 621 aserciones, con `PrivatizeTenantFilesCommandTest`, 6 nuevos, cada protección comprobada quitándola) y `ReceptionTest`, `DiagnosticTest` y `VehicleDeliveryTest` (41, 756 aserciones); Pint sin pendientes | ESLint (sin cambios en el frontend) | Tarea P8, paso 3 (historial 2.106). Corrida local en la rama `feature/p8-paso3-comando`, sin la suite completa. Comando probado en MySQL con el taller #1, solo lectura. Sin revisión en navegador: las pantallas no cambian. P8 completa |
| 2026-11-26 | 613 tests en verde, 9770 aserciones (antes de la tarea P8, paso 3); Pint sin pendientes | Vitest en verde (64), ESLint y build | Tarea P8, paso 2 (historial 2.106). Corrida de la CI sobre `main` (`a1542e9`), no local |
| 2026-11-26 | Tests puntuales en verde (86, 1317 aserciones): `tests/Feature/Receptions` (con 2 nuevos en `ReceptionTest` y 2 en `DiagnosticTest`, cada protección comprobada quitándola), `tests/Feature/Deliveries`, `tests/Feature/Seeders`, `tests/Feature/Access` y `TenantStorageTest`; Pint sin pendientes | Vitest (`PhotoGallery.test.tsx`, 3 nuevos, y `PrivateImage.test.tsx`), ESLint y build | Tarea P8, paso 2 (historial 2.106). Corrida local en la rama `feature/p8-paso2-fotos`, sin la suite completa. Revisión en navegador con administrador, recepcionista, jefe de taller, mecánico y cajero (403), en el entorno aislado (SQLite), ya con el storage aislado (deuda #25 resuelta), repetida al cerrar con los mismos resultados. Deudas #26 y #27 registradas, anteriores a P8 |
| 2026-11-26 | 610 tests en verde, 9688 aserciones (antes de la tarea P8, paso 2); Pint sin pendientes | Vitest en verde (61), ESLint y build | Tarea P8, paso 1 (historial 2.106). Corrida de la CI sobre `main` (`4fa99a5`), no local |
| 2026-11-26 | Tests puntuales en verde (24, 611 aserciones): `tests/Feature/Deliveries` (con 3 nuevos en `VehicleDeliveryTest`, cada protección comprobada quitándola) y `tests/Feature/Documents`; `tests/Feature/Access` (19); Pint sin pendientes | Vitest (`src/components/ui/PrivateImage.test.tsx`, 4 nuevos), ESLint y build | Tarea P8, paso 1 (historial 2.106). Corrida local en la rama `feature/p8-paso1-firma`, sin la suite completa. Revisión en navegador con administrador, recepcionista, cajero y mecánico (403), en el entorno aislado (SQLite) |
| 2026-11-26 | 607 tests en verde, 9573 aserciones (antes de la tarea P8); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T5, paso 5 (historial 2.105). Corrida de la CI sobre `main` (`4543403`), no local. T5 completo |
| 2026-11-26 | Tests puntuales en verde: `tests/Feature/Tenancy` (104, 571 aserciones, con `RestoreTenantCommandTest`, 14 nuevos, cada protección comprobada quitándola); Pint sin pendientes | ESLint (sin cambios en el frontend) | T5, paso 5 (historial 2.105). Corrida local en la rama `feature/t5-paso5-restauracion`, sin la suite completa. Migración central `000005` aplicada en MySQL (`synctaller_central`); restauración probada con un taller temporal y un `mysqldump` importado en otra base (rechazos con código 1, restauración con la `000074` pendiente con código 0, `GET /api/branding` 200 por su host), ya borrados. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 593 tests en verde, 9499 aserciones (antes de T5, paso 5); Pint sin pendientes | Vitest en verde (57), ESLint y build | T5, paso 4 (historial 2.104). Corrida de la CI sobre `main` (`f7025fb`), no local |
| 2026-11-26 | Tests puntuales en verde (107, 784 aserciones): `tests/Feature/Tenancy` (90, con `TenantStatusCommandsTest`, 9 nuevos, y uno nuevo en `IdentifyTenantTest` y en `TenantQueueTest`, cada protección comprobada quitándola) y `tests/Feature/Notifications` (17); Pint sin pendientes | Vitest en verde (`src/services/api.test.ts` y `src/pages/TenantSuspendedPage.test.tsx`, 6 nuevos, comprobados quitando su protección), ESLint y build | T5, paso 4 (historial 2.104). Corrida local en la rama `feature/t5-paso4-suspension`, sin la suite completa. Migración central `000004` aplicada en MySQL (`synctaller_central`); comandos y respuestas `403`/`404` probados con una fila temporal, ya borrada. Revisión en navegador con administrador y cajero, en el entorno aislado (SQLite): pantalla de taller suspendido con sesión y en el login, y la sesión vuelve al reactivar |
| 2026-11-26 | 582 tests en verde, 9417 aserciones (antes de T5, paso 4); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T5, paso 3 (historial 2.103). Corrida de la CI sobre `main` (`ea62bca`), no local |
| 2026-11-26 | Tests puntuales en verde (94, 570 aserciones): `tests/Feature/Tenancy` (79, con `CreateTenantCommandTest`, 10 nuevos, `DiscardTenantCommandTest`, 6 nuevos, y uno nuevo en `IdentifyTenantTest`, cada protección comprobada quitándola), `tests/Feature/Seeders` (6) y `tests/Feature/Auth` (9); Pint sin pendientes | ESLint (sin cambios en el frontend) | T5, paso 3 (historial 2.103). Corrida local en la rama `feature/t5-paso3-alta`, sin la suite completa. Alta y descarte probados en MySQL con un taller temporal, ya borrado (2.103). El entorno local estaba en un estado anterior a T2 y el taller #1 de desarrollo no está registrado (2.103, "Entorno local"). Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 565 tests en verde, 9298 aserciones (antes de T5, paso 3); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T5, paso 2 (historial 2.102). Corrida de la CI sobre `main` (`ff454fe`), no local |
| 2026-11-26 | Tests puntuales en verde (85, 700 aserciones): `tests/Feature/Tenancy` (con `TenantQueueTablesTest`, 3 nuevos, cada protección comprobada quitándola, y `SwitchTenantTest` con la cache en la central), `tests/Feature/Seeders` y `tests/Feature/Notifications`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T5, paso 2 (historial 2.102). Corrida local en la rama `feature/t5-paso2-tablas-sin-uso`, sin la suite completa. En MySQL: `tenants:migrate` con el taller #1 aplicó la `000074` (código 0); las cinco tablas quedaron solo en `synctaller_central` (estaban vacías en `synctaller`) y la segunda corrida no tiene pendientes. La migración rechaza una conexión con la base central. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 562 tests en verde, 9267 aserciones (antes de T5, paso 2); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T5, paso 1 (historial 2.101). Corrida de la CI sobre `main` (`afacc66`), no local |
| 2026-11-26 | Tests puntuales en verde (65, 382 aserciones): `tests/Feature/Tenancy` (con `TenantMigrateCommandTest`, 8 nuevos, cada protección comprobada quitándola) y `tests/Feature/Seeders`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T5, paso 1 (historial 2.101). Corrida local en la rama `feature/t5-paso1-migrate`, sin la suite completa. Migración central aplicada en MySQL (`synctaller_central`); `tenants:migrate` con el taller #1: sin pendientes (código 0), `--failed` sin fallidos (código 0) y `--tenant=99` (código 1). Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 554 tests en verde, 9201 aserciones (antes de T5); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Deuda #23 (historial 2.100). Corrida de la CI sobre `main` (`90f2ec8`), no local |
| 2026-11-26 | Tests puntuales en verde (57 corridas de PHPUnit, 316 aserciones): `tests/Feature/Seeders` (con `SeedingTenantTest`, 5 nuevos, cada uno comprobado contra su protección quitada) y `tests/Feature/Tenancy`; Pint sin pendientes | ESLint (sin cambios en el frontend) | Deuda #23 (historial 2.100). Corrida local en la rama `fix/deuda-23-siembra`, sin la suite completa. Guía nueva probada sobre SQLite temporal: sin taller no siembra y lo indica; con el taller, siembra completa con los archivos en su carpeta, y repetida sin errores. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 549 corridas de PHPUnit en verde (547 métodos de test), 9188 aserciones (antes de T5); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T4 (historial 2.98). Corrida de la CI sobre `main` (`245f274`), no local. T4 completo |
| 2026-11-26 | Tests puntuales en verde (249 corridas de PHPUnit, 3927 aserciones): `tests/Feature/Tenancy` (49 métodos, 51 corridas; los 4 nuevos de `TenantStorageTest`, 6 corridas por su data provider, comprobados contra su protección quitada) y las carpetas `Claims`, `Receptions`, `Deliveries`, `Documents`, `Settings`, `Seeders`, `Http`, `Auth`, `Access` y `Notifications`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T4 (historial 2.98). Corrida local en la rama `feature/t4-storage`, sin la suite completa. Probado con `php artisan serve` sobre la base de desarrollo, solo lectura: `GET /api/branding` 200 en `127.0.0.1` y `404 TENANT_NOT_FOUND` en `localhost`; con el taller #1, la URL pública es `http://127.0.0.1:8000/storage/tenants/1/…`, las raíces `storage/app/public/tenants/1` y `storage/app/tenants/1/private`, y sin taller el disco falla. `route:list --path=storage` sigue mostrando solo las dos rutas `storage/{path}` del disco `local`. Sin revisión en navegador: las pantallas no cambian; el usuario dio la entrega por validada así. Los archivos ya subidos en desarrollo no se conservan y sus carpetas viejas se borraron (2.98) |
| 2026-11-26 | 543 tests en verde, 9173 aserciones (antes de T4); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T3, paso 5 (historial 2.97). Corrida de la CI sobre `main` (`8a45213`), no local. T3 completo |
| 2026-11-26 | Tests puntuales en verde (191, 1827 aserciones): `tests/Feature/Tenancy` (45; las protecciones nuevas de `ReminderCommandTest`, comprobadas quitándolas) y las carpetas `Notifications`, `Settings`, `Http`, `Auth`, `Access`, `Seeders`, `Budgets` y `Receptions`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T3, paso 5 (historial 2.97). Corrida local en la rama `feature/t3-paso5-scheduler`, sin la suite completa; repetida con el mismo resultado después de las correcciones de `validar-docs` (solo documentación y un comentario de código). Contra MySQL: `schedule:list` muestra `notifications:send-reminders --due` cada minuto y `--tenant=999` responde el error esperado (código 1). No se despacharon recordatorios en `synctaller`, para no escribir avisos en la base de desarrollo. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 538 tests en verde, 9135 aserciones (antes de T3, paso 5); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T3, paso 4 (historial 2.96). Corrida de la CI sobre `main` (`5541141`), no local |
| 2026-11-26 | Tests puntuales en verde (186, 1789 aserciones): `tests/Feature/Tenancy` (40; los 10 nuevos y el cambiado de `SwitchTenantTest`, comprobados contra su protección quitada) y las carpetas `Notifications`, `Settings`, `Http`, `Auth`, `Access`, `Seeders`, `Budgets` y `Receptions`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T3, paso 4 (historial 2.96). Corrida local en la rama `feature/t3-paso4-colas`, sin la suite completa. Cola vieja de `synctaller` vaciada con el código de `main` (59 jobs, ninguno fallido) y migración central nueva aplicada en MySQL (`synctaller_central`). Probado con `php artisan serve`: `GET /api/branding` 200 en `127.0.0.1`, `404 TENANT_NOT_FOUND` en `localhost` y login inválido `401`; `queue:work` lee la cola de la central. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-26 | 528 tests en verde, 9085 aserciones (antes de T3); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T2, paso 3 y decisión sobre P9 (historial 2.94 y 2.95). Corrida de la CI sobre `main` (`87fea4e`), no local. T2 completo |
| 2026-11-26 | Tests puntuales en verde: `tests/Feature/Tenancy` (30, 98 aserciones; los 5 nuevos de `TenantRuntimeTest` comprobados contra su protección quitada) y las carpetas `Settings`, `Notifications`, `Http`, `Auth`, `Access` y `Seeders` (84, 925 aserciones); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend | T2, paso 3 (historial 2.95) y decisión sobre P9 (2.94). Corrida local en la rama `feature/t2-paso3-preparar-taller`, sin la suite completa; `Tenancy` y Pint se repitieron después del último cambio de código (un import sin uso y comentarios). Probado con `php artisan serve` sobre la base de desarrollo: `GET /api/branding` 200 en `127.0.0.1`, `404 TENANT_NOT_FOUND` en `localhost` y el login con credenciales inválidas `401`. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-25 | 523 tests en verde, 9070 aserciones (antes de T2, paso 3); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | T2, paso 2 (historial 2.93). Corrida de la CI sobre `main` (`3932a32`), no local. Primera corrida completa con el taller de prueba |
| 2026-11-25 | Tests puntuales en verde (240, 4559 aserciones): `tests/Feature/Tenancy` (25, cada test comprobado contra su protección quitada) y las carpetas `Http`, `Auth`, `Access`, `Seeders`, `Settings`, `Notifications`, `Documents`, `Invoices`, `Claims` y `Receptions`; Pint sin pendientes | ESLint (sin cambios en el frontend) | T2, paso 2 (historial 2.93). Corrida local, sin la suite completa. Taller #1 registrado en `synctaller_central` (`127.0.0.1` → `synctaller`) y probado con `php artisan serve`: `GET /api/branding` 200 en `127.0.0.1` y `404 TENANT_NOT_FOUND` en `localhost` (también el login), `/up` fuera de la identificación y CORS desde el SPA sin cambios. Sin revisión en navegador: las pantallas no cambian |
| 2026-11-25 | 508 tests en verde, 9007 aserciones (antes de T2, paso 2; con Laravel y Symfony ya actualizados); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Deuda #19 (historial 2.92). Corrida de la CI sobre `main` (`11cd48d`), no local |
| 2026-11-25 | Tests puntuales en verde (131, 2087 aserciones): carpetas `Http`, `Auth`, `Access`, `Tenancy`, `Notifications`, `Documents`, `Invoices` y `Settings`; Pint sin pendientes; `composer audit` sin avisos | Sin corrida: el cambio no tocó el frontend | Deuda #19, actualización de dependencias (historial 2.92). Corrida local, sin la suite completa |
| 2026-11-25 | 508 tests en verde, 9007 aserciones (antes de la deuda #19); Pint sin pendientes | Vitest en verde (51), ESLint y build | T2, paso 1 y guía de Postman quitada (historial 2.90 y 2.91). Corrida de la CI sobre `main` (`6b0ef8b`), no local |
| 2026-11-25 | Tests puntuales en verde: `tests/Feature/Tenancy` (10, 20 aserciones, cada test comprobado contra su protección quitada) y las carpetas `Notifications`, `Auth`, `Access`, `Settings` y `Seeders` (78, 902 aserciones); Pint sin pendientes; migración central probada en MySQL (`synctaller_central`) | ESLint (sin cambios en el frontend) | T2, paso 1 (historial 2.90). Corrida local, sin la suite completa. Sin revisión en navegador: la API no cambia |
| 2026-11-25 | 498 tests en verde, 8987 aserciones (antes de T2); Pint sin pendientes | Vitest en verde (51), ESLint y build | V16 y M10 (historial 2.89). Corrida de la CI sobre `main` (`3137016`), no local |
| 2026-11-25 | Tests puntuales en verde (52, 1736 aserciones): `DeductibleNetModeTest`, `AllocationInvoiceTest`, `ClaimTest`, `WorkOrderAllocationTest`, `WorkOrderInsurerFlowTest`, `InsurerReportsTest`, `InsurerTest`, `InsurerAuthorizationTest`, `BudgetItemResponsibilityTest` y `DatabaseSeederTest`; Pint sin pendientes | Vitest en verde (`features/allocations` y `features/claims`, 17), ESLint y build | V16 y encendido de M10 (historial 2.89). Corrida local, sin la suite completa. Revisión en navegador con cajero y recepcionista, en una base temporal |
| 2026-11-25 | 498 tests en verde, 8969 aserciones (antes de V16); Pint sin pendientes | Vitest en verde (51), ESLint y build | Anulación en el mes de emisión, V19 (historial 2.88). Corrida de la CI sobre `main` (`bab2f8a`), no local |
| 2026-11-25 | Tests puntuales en verde (62, 2349 aserciones): carpetas `Invoices` y `Payments`, `DocumentPdfTest`, `AllocationInvoiceTest`, `ClaimTest`, `InsurerReportsTest` y `DatabaseSeederTest`; Pint sin pendientes | Vitest en verde (`features/invoices`, 8), ESLint y build | Anulación solo en el mes de emisión, V19 (historial 2.88). Corrida local, sin la suite completa. Revisión en navegador con cajero y administrador, en una base temporal |
| 2026-11-25 | 496 tests en verde, 8898 aserciones (antes de V19); Pint sin pendientes | Vitest en verde (49), ESLint y build | Ajustes V18, V20 y V15 (historial 2.87). Corrida de la CI sobre `main` (`7081c94`), no local |
| 2026-11-25 | Tests puntuales en verde (19, 604 aserciones): `CreditNoteTest`, `ClaimDocumentTest` y `AllocationInvoiceTest`; Pint sin pendientes | Vitest en verde (`claims/api.test.ts`, 7), ESLint y build | Ajustes V18, V20 y V15 (historial 2.87). Corrida local, sin la suite completa. Revisión en navegador con cajero, recepcionista y jefe de taller, en una base temporal |
| 2026-11-24 | 495 tests en verde, 8888 aserciones (antes de V18, V20 y V15); Pint sin pendientes | Vitest en verde (47), ESLint y build | Datos del cliente en la factura, V10 (historial 2.86). Corrida de la CI sobre `main` (`e2aa4a8`), no local |
| 2026-11-24 | 494 tests en verde, 8848 aserciones (antes de V10); Pint sin pendientes | Sin corrida: el cambio no tocó el frontend (la CI lo omite por rutas) | Recibo completo, V11 (historial 2.85). Corrida de la CI sobre `main` (`02dbd33`), no local |
| 2026-11-24 | 493 tests en verde, 8805 aserciones (antes de V11); Pint sin pendientes | Vitest en verde (46), ESLint y build | M12 (historial 2.84). Corrida de la CI sobre `main` (`d51fddf`), no local |
| 2026-11-24 | 488 tests en verde (línea base), 8560 aserciones; Pint sin pendientes | Vitest en verde (43), ESLint y build | **Baseline** (historial 2.82): después de aplicar Pint a todo el backend. Desde acá, tests puntuales salvo pedido del usuario |
| 2026-11-24 | 488 tests en verde, 8560 aserciones (antes de Pint) | Vitest en verde (43), lint y build | Commit inicial del monorepo |
