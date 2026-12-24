# Documentación de SyncTaller

Documentación del producto, compartida por `backend/` y `frontend/`. Para instalar y levantar el proyecto, empezar por el
[`README.md`](../README.md) de la raíz.

## Documentos

Cada dato vive en un solo documento. Los demás enlazan, no copian. Si un documento contradice al código, manda el código:
la discrepancia se registra en la [deuda técnica](deuda-tecnica.md).

| Documento | Qué tiene |
|---|---|
| [`roadmap.md`](roadmap.md) | **Todas las fases y entregas** con su estado, las próximas tareas y la última verificación de los tests |
| [`modulos.md`](modulos.md) | Estado y detalle de cada módulo: objetivo, reglas, dependencias y tests |
| [`reglas-de-negocio.md`](reglas-de-negocio.md) | Reglas vigentes de la API, con sus `error_code` (numeración 6.N) |
| [`historial.md`](historial.md) | Qué se decidió y por qué (secciones 2.N), con el índice de las series de decisiones |
| [`deuda-tecnica.md`](deuda-tecnica.md) | Deudas y discrepancias, abiertas y resueltas |
| [`proyecto.md`](proyecto.md) | Qué es SyncTaller, la regla de oro del diseño, la arquitectura y las tecnologías |
| [`desarrollo.md`](desarrollo.md) | Instalación en una computadora nueva y tests |
| [`produccion.md`](produccion.md) | Arquitectura de producción, publicación, runbook e inventario del servidor |
| [`especificacion-aseguradoras.md`](especificacion-aseguradoras.md) | Diseño del módulo de aseguradoras y de la línea SaaS, con las validaciones externas (§9 y §10). Cerrado el 2026-12-18: es registro y no se actualiza |
| [`plan-facturacion-cobros-siniestros.md`](plan-facturacion-cobros-siniestros.md) | Plan de la línea FCS: auditoría del 2026-12-11, fases 0 a 6, tareas y decisiones pendientes |
| [`matriz-permisos.md`](matriz-permisos.md) | Matriz de permisos financieros y de siniestros por rol, actual y de las Fases 1 a 5 (SEG-01, D-13) |
| [`diseno-seg-04.md`](diseno-seg-04.md) | Diseño de SEG-04: autorización adicional de operaciones sensibles (catálogo, políticas, solicitudes y bandeja) |
| [`diseno-fac-08.md`](diseno-fac-08.md) | Diseño de FAC-08: establecimientos con dirección propia (datos, copia del emisor, PDF y pantalla) |
| [`diseno-cob-caja.md`](diseno-cob-caja.md) | Diseño de COB-01 a COB-04: caja por puesto, sesiones, operaciones y cierre con arqueo |
| [`diseno-cob-cobranza.md`](diseno-cob-cobranza.md) | Diseño de COB-05 y COB-06: estado de cuenta del cliente y gestiones de cobranza |
| [`diseno-sin-01.md`](diseno-sin-01.md) | Diseño de SIN-01: presupuestos complementarios, envío a la aseguradora y daño del diagnóstico |
| [`diseno-sin-02.md`](diseno-sin-02.md) | Diseño de SIN-02: etapas del siniestro, etapa sugerida y tablero |
| [`diseno-sin-03.md`](diseno-sin-03.md) | Diseño de SIN-03: vigencia de las autorizaciones, motivo de rechazo por línea y requisitos de las aseguradoras |
| [`diseno-sin-04.md`](diseno-sin-04.md) | Diseño de SIN-04: línea de tiempo del siniestro |
| [`diseno-sin-05.md`](diseno-sin-05.md) | Diseño de SIN-05: regresión de R-1 y concurrencia del reparto |
| [`diseno-con-01.md`](diseno-con-01.md) | Diseño de CON-01: cuentas bancarias del taller |
| [`diseno-con-02.md`](diseno-con-02.md) | Diseño de CON-02: acreditación de los cobros y liquidaciones de tarjeta |
| [`diseno-con-03.md`](diseno-con-03.md) | Diseño de CON-03: lotes de pago de varias facturas y su acreditación |
| [`diseno-con-04.md`](diseno-con-04.md) | Diseño de CON-04: conciliación manual de las cuentas del taller contra el extracto |
| [`diseno-con-05.md`](diseno-con-05.md) | Diseño de CON-05: reportes de pendientes, comisiones y diferencias |
| [`diseno-cob-saldos.md`](diseno-cob-saldos.md) | Diseño de COB-07 a COB-09 (Fase 2B): saldos a favor, anticipos y notas de crédito sobre lo cobrado |
| [`diseno-ase.md`](diseno-ase.md) | Diseño de ASE-01 a ASE-03 (Fase 5): estado de cuenta, cobranza y reporte de aseguradoras |
| [`diseno-val.md`](diseno-val.md) | Diseño de VAL-01 a VAL-07 (Fase 6): validación integral de la línea FCS |
| [`diseno-r5.md`](diseno-r5.md) | Diseño de la corrección de R-5 (Fase 6): volumen de los reportes de saldos y de aseguradoras |

Fuera de `docs/`: las convenciones del backend y del frontend están en `backend/CLAUDE.md` y `frontend/CLAUDE.md`, y el
contrato de la API es el código (`backend/routes/api.php`, los Form Requests y los Resources, con el formato común de
`backend/CLAUDE.md`).

## Qué actualizar en cada cambio

| Cambio | Documentos |
|---|---|
| Terminar una entrega | [`roadmap.md`](roadmap.md) (estado de la fase y **Última verificación**) y, si cambió un módulo, [`modulos.md`](modulos.md) |
| Empezar una fase nueva | [`roadmap.md`](roadmap.md), con la aprobación del usuario |
| Tomar una decisión | Una sección nueva `2.N` en la parte 2 del [historial](historial.md) (frontend: parte 3) |
| Cambiar una regla de negocio | [`reglas-de-negocio.md`](reglas-de-negocio.md) |
| Cambiar la instalación o el entorno | [`README.md`](../README.md) de la raíz y [`desarrollo.md`](desarrollo.md) |
| Cambiar algo del servidor | [`produccion.md`](produccion.md) |

El historial de decisiones es registro: lo que dice era cierto cuando se escribió y no se corrige para reflejar el estado
actual. Solo crece.
