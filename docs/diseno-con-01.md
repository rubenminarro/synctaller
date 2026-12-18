# Diseño de CON-01: cuentas bancarias del taller

Diseño funcional y de datos de CON-01, la primera tarea de la Fase 3 de la línea FCS
([plan](plan-facturacion-cobros-siniestros.md), sección 4, Fase 3: "CON-01: cuentas bancarias del taller"). Es el
catálogo sobre el que se apoyan las tareas siguientes: la acreditación (CON-02) guarda en qué cuenta entró un cobro, el
lote de pago (CON-03) y la conciliación contra el extracto (CON-04) trabajan sobre una cuenta.

**Estado:** IMPLEMENTADO. Aprobado por el usuario el 2026-12-18, con las seis preguntas de la sección 9 respondidas según
la propuesta (historial 2.187), e implementado el mismo día (historial 2.188). Las reglas vigentes están en
[reglas de negocio](reglas-de-negocio.md), 6.48.

La Fase 3 depende de C-3 (comisiones de tarjeta) y C-4 (diferencias entre lo cobrado y lo acreditado), que según el plan
(sección 6.3) bloquean solo CON-02. Las dos están, junto con C-1 y C-2, en el cuestionario para la contadora
armado el 2026-12-18 (historial 2.187). CON-01 no depende de sus respuestas.

## 1. Punto de partida

| Tema | Situación en el código (2026-12-18) |
|---|---|
| Datos bancarios | No hay ninguna cuenta del taller en la base: ni tabla ni ajuste en `WorkshopSettings` |
| Cobros | `payments` guarda `reference` (voucher, operación o número de cheque, obligatoria salvo efectivo) y `bank` (obligatorio solo en cheque). `bank` es el banco del cheque que entrega el cliente, no una cuenta del taller |
| Pagos a proveedores | `supplier_payments` tiene los mismos `reference` y `bank`, con la misma validación. No dice de qué cuenta del taller sale una transferencia o un cheque |
| Retenciones | `invoice_withholdings`, sin datos bancarios |
| Permisos | La [matriz](matriz-permisos.md), sección "Fase 3", ya fija `bank-accounts.index` y `.show` (administrador y cajero) y `bank-accounts.store`, `.update` y `.destroy` (solo administrador). Ninguno existe todavía |
| Catálogo parecido | Las cajas (COB-01, reglas 6.41): nombre único, activa o inactiva, auditadas, baja solo sin uso (`CASH_REGISTER_IN_USE`) |

## 2. Decisiones ya tomadas

| Origen | Decisión | Cómo entra en este diseño |
|---|---|---|
| Plan, Fase 3 | La acreditación (CON-02) guarda la cuenta en la que entró el dinero; el lote (CON-03) y la conciliación (CON-04) también usan cuentas | CON-01 crea solo el catálogo; las columnas que lo usan llegan con cada tarea |
| D-13, matriz "Fase 3" | Ver: administrador y cajero. Configurar: solo administrador | Se crean los cinco permisos `bank-accounts.*` con ese reparto |
| Convención del sistema | Montos en guaraníes, sin moneda extranjera ("Varias monedas" quedó fuera de alcance en el [diseño de la caja](diseno-cob-caja.md)) | Las cuentas son en guaraníes (P-5) |
| Documentos | Ningún dato que ya quedó en un documento se reescribe | Cambiar o desactivar una cuenta no cambia nada de lo registrado antes |

## 3. Reglas propuestas

1. Una cuenta tiene un **nombre** para mostrar (único, p. ej. "Itaú corriente"), **banco**, **tipo** (`checking`,
   cuenta corriente, o `savings`, caja de ahorro), **número**, **titular** opcional, **estado** (activa o inactiva) y
   **notas** opcionales (P-4).
2. El par banco y número es único (`409 BANK_ACCOUNT_DUPLICATED`), comparado sin mayúsculas ni espacios de más.
3. Una cuenta **inactiva** no se puede elegir en operaciones nuevas (desde CON-02) y sigue visible en lo que ya la usa.
4. **Baja:** se permite solo si nadie la usa. En CON-01 nada la usa todavía, así que siempre se puede dar de baja; desde
   CON-02, una cuenta usada responde `409 BANK_ACCOUNT_IN_USE` y se desactiva en su lugar (igual que las cajas).
5. Los cambios (alta, edición, desactivación y baja) quedan en la auditoría.
6. La cuenta **no tiene saldo** en el sistema: no se calcula ni se carga. Lo que pasa en el banco se compara con el
   extracto en CON-04.
7. **Qué no cambia:** cobros, pagos a proveedores y retenciones siguen igual. `bank` de los cobros y pagos sigue siendo
   el banco del cheque, texto libre (P-2 y P-3).

## 4. Datos

Migración de taller `000103` (tabla) y `000104` (permisos, como `000102`).

### `bank_accounts`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `name` | string(80) | Único |
| `bank_name` | string(100) | Mismo patrón de caracteres que `bank` en los pagos |
| `account_type` | string | `checking` o `savings` (enum `BankAccountType`) |
| `account_number` | string(50) | Letras, números, guiones y puntos. Único junto con `bank_name` |
| `holder_name` | string(150), null | Si falta, se entiende que es el taller |
| `is_active` | boolean | Por defecto `true` |
| `notes` | text, null | Hasta 1000 caracteres |
| `created_at`, `updated_at` | timestamps | |

El modelo `BankAccount` usa `Auditable`. La unicidad de banco y número se controla en el servicio con la comparación
normalizada (regla 2) y, además, con un índice único sobre las dos columnas.

## 5. API

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET bank-accounts` | `bank-accounts.index` | Paginada; filtros `search` (nombre, banco o número) e `is_active` |
| `GET bank-accounts/{id}` | `bank-accounts.show` | La cuenta |
| `POST bank-accounts` | `bank-accounts.store` | `201`; cuerpo `name`, `bank_name`, `account_type`, `account_number`, `holder_name`, `is_active`, `notes` |
| `PATCH bank-accounts/{id}` | `bank-accounts.update` | `200`; los mismos campos, todos opcionales |
| `DELETE bank-accounts/{id}` | `bank-accounts.destroy` | `200` |

`BankAccountResource`: los campos de la tabla; el frontend traduce `account_type` con su mapa del enum. `error_code` nuevos: `BANK_ACCOUNT_DUPLICATED` (409) ahora y `BANK_ACCOUNT_IN_USE` (409) desde CON-02. Sin
cambios en contratos ni códigos existentes.

## 6. Interfaz

* **Cuentas bancarias** (`/bank-accounts`, `bank-accounts.index`): `DataTable` con nombre, banco, tipo, número, titular y
  estado; búsqueda y filtro por estado. Alta, edición y baja en `FormModal` y `DeleteDialog`, solo con los permisos de
  configurar. El cajero la ve en modo consulta.
* **Menú:** "Cuentas bancarias", junto a "Cajas", en el grupo de cobros.

## 7. Entregas

Propuesta (P-1): CON-01 sola, ahora. Es chica (una tabla, un ABM y una pantalla) y deja listo el catálogo para cuando
lleguen C-3 y C-4. Mientras tanto no cambia nada para el usuario más allá de poder cargar las cuentas.

## 8. Fuera de alcance

* Acreditaciones (CON-02), lotes (CON-03), conciliación (CON-04) y reportes (CON-05), con diseño propio.
* Procesadoras de tarjeta como entidad: si hace falta, se decide en CON-02 con la respuesta a C-3.
* Saldo de la cuenta, movimientos bancarios e importación de extractos.
* Cuentas en moneda extranjera.
* Datos bancarios de clientes, aseguradoras o proveedores.
* Mostrar las cuentas del taller en facturas, PDF o avisos al cliente (por ejemplo, "transferir a…").

## 9. Preguntas para el usuario

| N.º | Pregunta | Propuesta | Alternativa |
|---|---|---|---|
| P-1 | ¿Se implementa CON-01 ahora, aunque hasta CON-02 solo sirva para cargar las cuentas? | Sí, sola (sección 7) | Esperar y entregarla junto con CON-02, cuando lleguen C-3 y C-4 |
| P-2 | ¿El cobro por transferencia o tarjeta pide ya en qué cuenta del taller entra? | No: la cuenta la registra la acreditación (CON-02), como dice el plan | Campo opcional `bank_account_id` en el cobro desde CON-01 |
| P-3 | ¿El pago a proveedor por transferencia o cheque registra de qué cuenta del taller sale? | No, fuera de la Fase 3: el plan concilia cobros, no pagos | Campo opcional `bank_account_id` en el pago a proveedor |
| P-4 | ¿Qué datos son obligatorios? | Nombre, banco, tipo y número; titular y notas opcionales | También el titular |
| P-5 | ¿Moneda? | Solo guaraníes, sin campo de moneda | Campo de moneda informativo, sin efecto en los montos |
| P-6 | ¿El orden de la Fase 3 sigue el plan? | Sí: CON-01 → CON-02 → CON-03 → CON-04 → CON-05; CON-02 espera C-3 y C-4 | Adelantar el diseño de CON-03 (lotes), que según la sección 6.3 del plan no depende de C-3 ni C-4, aunque usa la acreditación si se hace después de CON-02 |

## 10. Pruebas y documentación

**Backend:** alta, edición, desactivación y baja; nombre único; banco y número únicos con la comparación normalizada;
validaciones (tipo fuera del enum, caracteres no permitidos, largos); auditoría de cada cambio; permisos por rol según la
matriz (administrador todo, cajero solo consulta, el resto 403).

**Frontend:** Vitest del formulario (cuerpo del request y errores `422` por campo), ESLint y build. Revisión en el
navegador con el administrador (alta, edición, baja), el cajero (solo consulta, sin botones) y un rol sin permiso (403).

**Documentación:** reglas de negocio (sección nueva 6.48), historial (una sección por la aprobación y otra por la
implementación), matriz de permisos ("existen desde CON-01"), módulos, plan (sección 7) y roadmap; este diseño pasa a
"APROBADO" y después a "IMPLEMENTADO".
