# Diseño de FAC-08: establecimientos con dirección propia

Diseño funcional y de datos de la tarea FAC-08 de la Fase 1 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4). Parte de la validación normativa N-2.3, respondida por la
contadora el 2026-12-15 (historial 2.160), y de la copia de los datos del emisor de FAC-01 (historial 2.162).

**Estado:** APROBADO por el usuario el 2026-12-16, con las seis preguntas de la sección 8 respondidas según la propuesta.
Implementado el 2026-12-16 (historial 2.168). Diferencias con este diseño: el PDF arma la línea del establecimiento en el
encabezado común (`pdf/layout.blade.php`), que solo la muestra cuando la copia trae la dirección; la auditoría suma la
etiqueta "Establecimiento".

## 1. Punto de partida

| Tema | Situación en el código (2026-12-16) |
|---|---|
| Establecimiento | Solo existe como código de 3 dígitos en `invoice_stamps.establishment`, junto al punto de expedición. No tiene nombre ni dirección |
| Domicilio del taller | Uno solo, en la configuración del taller (`company.address` y `company.city`, pantalla "Configuración del sistema"). El PDF lo muestra en el encabezado |
| Copia del emisor | `IssuerSnapshot::forInvoice()` copia al emitir las claves del taller y `establishment_address`, siempre `null` (FAC-01 la dejó preparada para esta tarea) |
| Emisión | `InvoiceService::issue` delega número y timbrado en `FiscalIssuer` (`StampIssuer`) y no conoce `InvoiceStamp` (FAC-05). `FiscalAssignment` devuelve número, columnas fiscales y el mensaje del choque de número |
| PDF de la factura | Encabezado con los datos del taller (de la copia o, sin copia, los vigentes con la leyenda de D-06b); el recuadro muestra timbrado, fin de vigencia y número. No muestra ninguna dirección de establecimiento |
| Permisos | `invoice-stamps.index` (administrador y cajero); `invoice-stamps.store` y `.update` (solo administrador) |
| Nota de crédito | Copia solo RUC y razón social (N-2.5). No cambia con esta tarea |

## 2. Lo que pide N-2.3

La factura identifica el establecimiento desde donde se expide (ya lo hace: es el primer bloque del número,
`002-001-0000001`) y, **si es distinto de la casa matriz, su dirección**. La dirección se conserva como estaba al emitir,
igual que el resto de los datos del emisor (N-2.2).

## 3. Reglas propuestas

1. **Registro de establecimientos:** cada taller puede registrar sus establecimientos con código (3 dígitos, único),
   nombre (opcional, p. ej. "Sucursal San Lorenzo"), dirección (obligatoria) y ciudad (opcional).
2. **Casa matriz:** es el domicilio principal de la configuración del taller. No hace falta registrarla. Un
   establecimiento sin registro se considera en el domicilio principal (P-2).
3. **Qué copia la factura al emitir:** si el establecimiento de su timbrado está registrado, `establishment_address` y
   `establishment_city` con sus datos. Si no lo está, quedan en `null`, como hoy.
4. **Inmutabilidad:** editar el establecimiento después no cambia las facturas emitidas, que muestran su copia. Las
   emitidas antes de FAC-08 no se completan (D-06).
5. **Código fijo:** el código no se edita después del alta, porque el timbrado y las facturas lo referencian por ese
   valor. Nombre, dirección y ciudad sí se editan (P-6).
6. **Sin baja:** un establecimiento registrado no se elimina, como los demás datos maestros que usan los documentos
   (reglas, "Datos maestros ya usados no se eliminan"). Si cerró, deja de tener timbrado activo (P-6).
7. **El timbrado no exige el registro:** se puede dar de alta un timbrado para un establecimiento sin registrar, como
   hoy. Los talleres que hoy facturan con un único establecimiento no tienen que hacer nada.

## 4. Datos

### Tabla nueva `establishments` (migración de taller `000088`)

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `code` | char(3) | Único. Mismo formato que `invoice_stamps.establishment` |
| `name` | string(120), null | Para la pantalla; el PDF no lo muestra |
| `address` | string(255) | Obligatoria |
| `city` | string(120), null | |
| `created_at`, `updated_at` | timestamps | |

El modelo `Establishment` usa `Auditable`, como `InvoiceStamp`. La relación con el timbrado es **por código**
(`invoice_stamps.establishment = establishments.code`), sin clave foránea: no hay que migrar los timbrados existentes ni
cambiar su contrato (P-1).

### Copia del emisor

`issuer_snapshot` de la factura suma una clave, `establishment_city`, junto a la `establishment_address` que ya existe.
Las copias anteriores no la tienen: `forInvoicePdf` ya completa con `null` las claves faltantes (P-3).

## 5. Flujo de la emisión

1. `StampIssuer::assign` bloquea el timbrado (como hoy) y busca el establecimiento por código, sin bloquearlo: un
   cambio de dirección simultáneo no es un problema de concurrencia, la factura copia el valor leído.
2. `FiscalAssignment` suma una propiedad, `establishment` (`array{address, city}|null`).
3. `InvoiceService::issue` la pasa a `IssuerSnapshot::forInvoice($fiscal->establishment)`. Sigue sin conocer
   `InvoiceStamp` ni `Establishment` (aceptación de FAC-05).
4. Orden de bloqueo sin cambios: factura → timbrado (INT-05).

## 6. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET establishments` | `invoice-stamps.index` | Lista completa, sin paginar (un taller tiene pocos) |
| `POST establishments` | `invoice-stamps.store` | `201` con el establecimiento |
| `PATCH establishments/{establishment}` | `invoice-stamps.update` | `200`; `code` no se acepta (P-6) |

Validación (`422 VALIDATION_ERROR`, mensajes en español): `code` obligatorio, `digits:3`, único; `address` obligatoria,
hasta 255; `name` y `city` opcionales, hasta 120. Sin `error_code` nuevos.

Campos aditivos:

* `InvoiceStampResource`: `establishment_detail` (`{ id, name, address, city }` o `null` si el código no está
  registrado), con los datos vigentes.
* `ShowInvoiceResource`: `issuer` ya expone la copia; trae además `establishment_city`.

Sin cambios en rutas existentes, códigos HTTP ni `error_code`.

## 7. PDF e interfaz

* **PDF de la factura:** con `establishment_address` en la copia, debajo del domicilio principal una línea
  "Establecimiento 002: <dirección> – <ciudad>" (el código sale del número de la factura). Sin ella, el PDF queda igual
  que hoy. El borrador no tiene timbrado asignado, así que no la muestra. Los demás comprobantes no cambian.
* **Pantalla de timbrados (`/invoice-stamps`):** una tarjeta "Establecimientos" encima de la tabla, con la lista (código,
  nombre, dirección y ciudad) y alta y edición en `FormModal`. Una nota explica que la casa matriz no se registra. Los
  botones solo se muestran con `invoice-stamps.store` o `.update`; el cajero ve la lista. En la tabla de timbrados, el
  nombre del establecimiento junto al código, cuando está registrado (P-5).
* Detalle de la factura: sin cambios. La dirección del establecimiento se ve en el PDF.

## 8. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Dónde se guarda la dirección? | Tabla `establishments` propia, enlazada al timbrado por código | Columnas en `invoice_stamps`: se repetiría en cada timbrado y punto de expedición, y se perdería al registrar el timbrado siguiente |
| P-2 | ¿Cómo se distingue la casa matriz? | No se registra: un establecimiento sin registro usa el domicilio principal y la factura no copia dirección propia | Marca `is_headquarters` en el registro. Agrega una regla más (una sola casa matriz) sin cambiar lo que imprime la factura |
| P-3 | ¿La copia incluye la ciudad del establecimiento? | Sí, `establishment_city`: N-2.1 pide la ciudad expresa y una sucursal puede estar en otra | Solo la dirección, con la ciudad escrita dentro |
| P-4 | ¿Qué permisos? | Los de timbrados (`invoice-stamps.index`, `.store` y `.update`): mismo dueño y sin migración de permisos | Permisos propios `establishments.*`, con su migración y una fila en la matriz de permisos |
| P-5 | ¿Dónde se gestionan? | Tarjeta dentro de la pantalla de timbrados | Pantalla propia con su ítem en el menú |
| P-6 | ¿Edición y baja? | Código fijo; nombre, dirección y ciudad editables; sin baja | Permitir la baja mientras ningún timbrado use el código |

## 9. Fuera de alcance

* Datos propios por punto de expedición.
* Tipo de timbrado (tradicional o electrónico) y SIFEN (N-4).
* Copiar la dirección del establecimiento en la nota de crédito (N-2.5 pide solo RUC y razón social).
* Completar las facturas emitidas antes (D-06).

## 10. Pruebas y documentación

**Backend:** `EstablishmentTest` (alta, edición, código único y fijo, validaciones, `403` para recepcionista,
mecánico, jefe de taller y depósito, y cajero sin alta ni edición). `IssuerSnapshotTest` suma: la factura de un
establecimiento registrado copia dirección y ciudad; sin registro, `null`; editar el establecimiento después no cambia la
copia ni el PDF; el PDF muestra la línea solo con copia. `FiscalIssuerTest` sigue comprobando que `InvoiceService` no
menciona `InvoiceStamp`. La migración se prueba también sobre MySQL 8.4.3 local, en una base temporal.

**Frontend:** Vitest de la tarjeta (lista, alta y edición, botones según el permiso), ESLint y build. Revisión en el
navegador con el administrador (registrar un establecimiento, emitir y ver el PDF) y el cajero (solo lectura).

**Documentación:** reglas 6.10, historial 2.168, sección 7 del plan, roadmap y módulos. Este diseño pasa a "APROBADO" y
después a "Implementado", con las diferencias que haya.
