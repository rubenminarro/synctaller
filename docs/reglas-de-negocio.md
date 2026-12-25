# Reglas de negocio vigentes

Reglas del dominio que implementa la API, con sus `error_code`. Fuente: los Services y los tests; **si este documento
contradice al código, manda el código** y la discrepancia se registra en [`deuda-tecnica.md`](deuda-tecnica.md).

La numeración `6.N` se conserva: la citan el código, los `CLAUDE.md` y el [historial de decisiones](historial.md).
Cada cambio de regla actualiza este documento en la misma rama.

## 6.1 Clientes, vehículos y datos maestros

* Al eliminar (soft delete) clientes, usuarios, marcas, modelos, vehículos y ítems de checklist se agrega
  `//deleted_<timestamp>` a sus campos únicos para liberarlos.
* Datos maestros ya usados no se eliminan (decisión del 2026-10-22; los documentos viejos deben seguir mostrándolos
  intactos), todos `409`: mecánico con OT, asignaciones o diagnósticos (`MECHANIC_IN_USE`: se pasa a inactivo); vehículo
  con recepciones (`VEHICLE_IN_USE`: si cambió de dueño, se edita su cliente); ítem de checklist usado en recepciones
  (`CHECKLIST_ITEM_IN_USE`: se desactiva con `is_active`, y los inactivos no entran en checklists nuevos); servicio en
  presupuestos o en un plan de mantenimiento (`SERVICE_IN_USE`); cliente con vehículos vigentes, recepciones o facturas
  (`CLIENT_IN_USE`, `ClientService::delete`, decisión del 2026-10-29) o vinculado a una aseguradora vigente
  (`CLIENT_LINKED_TO_INSURER`; primero se da de baja la aseguradora). Un servicio usado en presupuestos no cambia de
  nombre (`SERVICE_NAME_NOT_EDITABLE`, 422); precio, horas, descripción y categoría sí.
* Cliente: `document_number` único (letras, números, guiones), `email` único `email:rfc,dns` (el DNS se omite
  con `EMAIL_DNS_CHECK=false`, ver `config/validation.php`), teléfono `+?[1-9]\d{7,14}`. Documento y email son
  obligatorios también en la base (`NOT NULL`) y el email tiene índice único (D7 y D8, migración `000070`, decisión del
  2026-10-30).
* **Persona o empresa** (`clients.kind`, `ClientKind`: `person|company`; M1, decisión del 2026-10-29). Sin `kind`, el
  alta es la de siempre (persona). Una empresa lleva `business_name` (mismos caracteres que el nombre de la factura) y
  no lleva `first_name`/`last_name` (`prohibited`); una persona, al revés. `address` es opcional para los dos. El tipo
  cambia solo si el cliente no tiene recepciones ni facturas (`CLIENT_KIND_NOT_EDITABLE`, 422); al cambiar, se vacían
  los campos del tipo anterior. La lógica de alta, edición y baja está en `ClientService`.
* **Nombre del cliente:** siempre `Client::display_name` ("nombre apellido" de una persona, idéntico al texto anterior;
  razón social de una empresa), nunca concatenando nombre y apellido. Lo usan la factura (`customer_name`), los PDF, los
  reportes, el mantenimiento, el historial y los Resources de recepción, vehículo, entrega, diagnóstico y avisos (las
  claves no cambiaron). El saludo de los avisos usa `greeting_name`: el nombre de pila de una persona (como antes) o la
  razón social. Las búsquedas de cliente (`search` y los filtros `first_name` y `client_first_name`) también buscan por
  razón social. `GET clients?kind=person|company` filtra por tipo (valor inválido → 422; lo usa el alta de una
  aseguradora para buscar solo empresas). El frontend ya admite empresas (FA0, 2026-10-30).
* **Dígito verificador del RUC (V10, 2026-12-07):** un `document_number` con forma de RUC (dígitos, guion y un dígito,
  `80012345-0`) exige el dígito verificador de la SET (módulo 11, pesos de 2 a 11; `App\Support\Ruc`), en una persona o
  en una empresa; si no coincide, `422 VALIDATION_ERROR` en `document_number` ("El dígito verificador del RUC no es
  correcto."). Se valida en el alta, también la del cliente nuevo de una aseguradora (`client.document_number`), y en la
  edición solo si el documento cambia: un cliente cargado antes de la regla se sigue editando. Los documentos sin esa
  forma (la CI sin guion, códigos con letras) no cambian. El RUC del proveedor, el RUC/CI de la factura y el del taller
  no se validan.
* Vehículo: `plate` obligatoria salvo `no_plate = true` (entonces `chassis` obligatorio); placa y chasis únicos;
  `year` ≤ año actual; color, combustible y transmisión por enum. Rutas anidadas `clients/{client}/vehicles` (index,
  store, show; el `client_id` sale de la URL); editar y eliminar solo en `vehicles/{vehicle}`. La tabla es `vehicles`
  (el vehículo es una entidad propia; su dueño puede cambiar).
* Marca o modelo con vehículos vigentes no se elimina (`BRAND_HAS_VEHICLES`, `VEHICLE_MODEL_HAS_VEHICLES`, 409), ni
  una marca con modelos vigentes (`BRAND_HAS_MODELS`, 409); ver `VehicleCatalogService`. `GET vehicle-models` filtra
  por `brand_id`. El listado de clientes incluye `document_number`.
* Ediciones: los opcionales que el alta acepta como `null` también se pueden vaciar al editar (cliente, vehículo,
  mecánico). `hour_cost` y `commission_percentage` del mecánico son opcionales pero no vacíos (columnas `NOT NULL
  DEFAULT 0`): sin enviarlos quedan en 0; `null` → 422.
* Usuario: contraseña ≥ 12 con mayúsculas, minúsculas, números, símbolos y `uncompromised()`.

## 6.2 Recepción y checklist

* El vehículo debe pertenecer al cliente; no puede haber otra recepción **abierta** del vehículo:
  `ReceptionStatus::openStatuses()` = todo salvo `delivered` y `cancelled` (`pending`, `in_progress`, `repair`,
  `completed`; mismo criterio que "vehículos en taller" del dashboard). Al editar, solo se valida si la recepción
  editada está abierta.
* Al menos una categoría de servicio; el checklist se genera con los ítems de esas categorías (sin repetir).
* Cambiar categorías solo con la recepción `pending` (regenera el checklist).
* Recepción "procesada" (`isProcessed()` = todo salvo `pending`): no se cambian categorías
  (`RECEPTION_CATEGORIES_NOT_EDITABLE`) ni checklist (`RECEPTION_CHECKLIST_NOT_EDITABLE`), no se elimina
  (`RECEPTION_NOT_DELETABLE`); todos `422`.
* Valor del checklist según el tipo del ítem: `boolean` → booleano, `number` → numérico, `text` → `good|bad|na`.
  El estado del checklist se calcula (`pending`, `in_progress`, `completed`).
* **Estado derivado del flujo** (`ReceptionStatusService::sync()`, nunca se asigna a mano salvo entrega y cancelación):
  alguna OT `in_progress|paused` → `repair` ("En reparación"); alguna OT `pending` → `in_progress` ("En proceso");
  OT completadas (resto canceladas) → `completed` ("Terminado"); sin OT vigentes → `in_progress` si tiene presupuesto,
  si no `pending`. Se recalcula al crear/eliminar presupuestos y al crear, iniciar, pausar, reanudar, completar o
  cancelar OT. `delivered` y `cancelled` no se recalculan. La migración 000045 repite la regla en SQL.
* Cancelar (`POST receptions/{reception}/cancel`, motivo obligatorio, permiso `receptions.cancel`): solo sin OT vigentes
  (`RECEPTION_HAS_ACTIVE_WORK_ORDERS`); cerrada → `RECEPTION_NOT_CANCELLABLE`. Guarda `cancelled_at`, `cancelled_by` y
  `cancellation_reason`. Cancela además sus presupuestos `draft|sent` (el aprobado sin OT queda como está).
* Recepción cerrada (`delivered|cancelled`): no admite diagnósticos, presupuestos ni OT nuevos, y nada de lo existente
  se modifica: datos y fotos de la recepción, diagnósticos (con sus ítems y fotos) ni presupuestos (salvo cancelarlos):
  `RECEPTION_CLOSED` (`ReceptionStatusService::ensureEditable()`; decisión del 2026-10-22).
* **Fotos privadas** (P8, paso 2, historial 2.106): en el disco `tenant_private` (`receptions/`), sin URL pública, con
  scoped binding a la recepción. Las sirve `GET receptions/{reception}/photos/{photo}/file` (permiso
  `receptions-photos.index`), en línea y sin cache; las vistas no se auditan. `url` trae la URL de esa ruta (exige el
  token). Sin archivo: `RECEPTION_PHOTO_FILE_NOT_FOUND` (404).
* `approved_by` se eliminó (D3, 2026-10-30): nunca se asignaba; el detalle ya no la trae ni la búsqueda la usa.
* Contrato: fechas `Y-m-d` y `mileage` entero (sin formatear); el detalle trae `check_list` (`id`, `status`) para
  `reception-check-lists/{id}`, y el vehículo con `chassis`, `brand`, `model` y `color` (`value`/`label`).
  `fuel_level` es opcional pero no vacío (`NOT NULL DEFAULT empty`): `null` → 422 en alta y edición.

## 6.3 Diagnóstico

* `mechanic_id` referencia `mechanics` (no `users`). Nace `pending`.
* Ítems con `severity` y `status` por enum; fotos en `diagnostic-items/{id}`; eliminar el ítem elimina sus fotos.
* Fotos de diagnóstico con permisos `diagnostic-item-photos.*`, privadas como las de recepción (P8, paso 2, historial
  2.106): disco `tenant_private`, `GET diagnostic-items/{item}/photos/{photo}/file` (permiso `diagnostic-item-photos.index`)
  y `url` con esa ruta; el recurso ya no expone `path`. Sin archivo: `DIAGNOSTIC_ITEM_PHOTO_FILE_NOT_FOUND` (404).
* Editar vacía `mechanic_id`, `customer_complaint`, `diagnosis` y `recommendation` con `null`. `priority` (diagnóstico)
  y `severity`/`status` (ítem) son opcionales pero no vacíos (columnas `NOT NULL` con default): `null` → 422.
* Diagnóstico `completed|cancelled`: no se agregan, editan ni eliminan ítems ni fotos (`DIAGNOSTIC_NOT_EDITABLE`); el
  diagnóstico sí se edita, y volverlo a `in_progress` permite corregirlos (`DiagnosticService`).
* El listado se ordena por `diagnosed_at` descendente (antes por fecha de carga).
* **Catálogo de ítems de diagnóstico** (`diagnostic-item-templates`, `DIA-000001`; decisión del 2026-10-24): título único
  entre los vigentes, categoría de servicio opcional, severidad sugerida, requiere reparación / reemplazo, tiempo
  estimado y recomendación (sin costo: el precio va en el presupuesto). Estado `active|inactive`
  (`POST …/activate|deactivate`; repetir → `DIAGNOSTIC_ITEM_TEMPLATE_INVALID_STATUS_TRANSITION`, 422). Mismas reglas de
  texto que el ítem del diagnóstico. Permisos `diagnostic-item-templates.index|show` (mecánico) y además
  `store|update|destroy|change-status` (administrador y jefe de taller). El listado filtra por una categoría
  (`category_id`) o por varias (`category_ids=1,3`). Al agregar un ítem al diagnóstico, la pantalla ofrece por defecto
  los de las categorías de la recepción y de General, con la opción de ver todo el catálogo; es solo ayuda: la API
  acepta cualquier ítem vigente, sea de la categoría que sea (decisión del 2026-12-06, historial 2.132).
* **El ítem del diagnóstico se elige siempre del catálogo**, como el repuesto de una línea de compra (decisión del
  2026-10-24): `POST diagnostic-items` exige `diagnostic_item_template_id` (vigente; inactivo →
  `DIAGNOSTIC_ITEM_TEMPLATE_INACTIVE`, 422) y no acepta `title` (`prohibited`): el título es el del catálogo. Los demás
  campos no enviados (o `null`) se **copian** del catálogo y `status` arranca `pending`
  (`DiagnosticItemTemplateService::prepareDiagnosticItem`). Al editar, `title` y `diagnostic_item_template_id` son
  `prohibited`: para cambiar de ítem se elimina y se agrega otro. La columna es `NOT NULL` (migración `000055`, que
  pasó los ítems libres existentes al catálogo).
* Editar o eliminar la entrada del catálogo después no cambia los ítems (guardan su copia, título incluido): conservan
  el vínculo (`template`: `id`, `code`, `title`, `deleted`) y la baja del catálogo es lógica aunque esté en uso (la
  clave foránea es `restrictOnDelete`).

## 6.4 Presupuestos

* Código `BUD-…`. Estados: `draft → sent → approved`; `sent → rejected → draft` (reabrir, borra `approved_at`);
  cancelar desde `draft` o `sent`.
* **Respuesta del cliente** (`budget_client_acceptances`, decisión del 2026-10-28): cada `approve` y `reject` crea una
  fila inmutable (`BUDGET_CLIENT_ACCEPTANCE_IMMUTABLE`, 409) con `kind` (`ClientAcceptanceKind`: `approval|rejection`, y
  `re_acceptance` desde M7, 6.26), quién lo registró (`decided_by`), `decided_at`, `channel` (`ClientDecisionChannel`),
  `contact`, `notes` y `owner_amount` (importe sin IVA a cargo del cliente: en un particular, el subtotal; con líneas
  `insurer`, su parte, 6.26). El body es **opcional** (sin body,
  el contrato es el de siempre; el motivo del rechazo también es opcional). Reabrir no borra el historial. El detalle
  del presupuesto trae `client_acceptances` en orden. Los presupuestos anteriores a E5 no tienen filas. `Budget` usa
  `Auditable`.
* Solo `draft` es editable (cabecera e ítems): `BUDGET_NOT_EDITABLE`. Enviar y aprobar exigen ítems
  (`BUDGET_WITHOUT_ITEMS`). Transición inválida: `BUDGET_NOT_SENDABLE|APPROVABLE|REJECTABLE|CANCELLABLE|REOPENABLE`.
* Enviar exige los diagnósticos de la recepción `completed|cancelled` (`BUDGET_DIAGNOSTICS_PENDING`, con los números
  pendientes); el borrador se arma sin esa condición. Con la recepción cerrada solo se puede cancelar: editar, enviar,
  aprobar, rechazar, reabrir o eliminar → `RECEPTION_CLOSED` (6.2).
* Totales con BCMath (`BudgetService::itemTotal()` y `recalculateBudget()`), redondeo half-up a 2 decimales: ítem =
  cantidad × precio; `subtotal` = suma de ítems; `tax` = subtotal × `config('invoice.default_tax_rate')` (10) / 100;
  precios sin IVA.
* Importes del presupuesto y sus ítems en `decimal(14,2)` (hasta 999.999.999.999,99; `BudgetService::MAX_AMOUNT`);
  `quantity` en `(10,2)`. Topes de validación en `unit_price` y `quantity` (422 `VALIDATION_ERROR`). Si el total del
  ítem o del presupuesto, con el IVA, no entra: `BUDGET_AMOUNT_OUT_OF_RANGE` (422), y el ítem no se guarda (el alta y
  la edición del ítem corren en una transacción con el recálculo).
* Ítems `labor | service | part`. `part_id` solo en `part` (repuesto `inactive` → `PART_NOT_USABLE`; unidades enteras
  → `INVENTORY_FRACTIONAL_QUANTITY_NOT_ALLOWED`). `service_id` solo en `service` (sin `unit_price` toma
  `standard_price`; inactivo → `SERVICE_NOT_USABLE`). `estimated_hours`: service = catálogo × cantidad si no se informa;
  labor opcional; part prohibido.
* **Responsable de la línea** (`budget_items.responsibility`, `BudgetItemResponsibility`: `owner|insurer`; M5, decisiones
  del 2026-10-29):
  * sin enviarlo, la línea queda a cargo del dueño, también si hay siniestro: lo que paga la aseguradora se marca a
    propósito;
  * `insurer` solo si la recepción tiene un siniestro **abierto** (`BUDGET_ITEM_INSURER_WITHOUT_CLAIM`, 422,
    `BudgetService::ensureResponsibilityAllowed`);
  * se edita solo en borrador, como el resto del ítem;
  * al cancelar el siniestro, las líneas `insurer` de los presupuestos **en borrador** vuelven a `owner`. Un presupuesto
    enviado o aprobado no se toca: se rechaza, se reabre y el cliente vuelve a aprobar.

  No cambia totales, IVA, estados, OT ni factura.
* Contrato: el detalle trae cada ítem con `part` / `service` (`id`, `code`, `name`) y la recepción con marca y modelo
  del vehículo. Editar un ítem acepta los mismos caracteres que el alta y vacía `notes` con `null`.
* **Complementarios** (SIN-01): tipo inicial o complementario, padre, daño del diagnóstico y envío a la aseguradora, en
  6.44.

## 6.5 Orden de trabajo

* Nace de un presupuesto `approved` con ítems (`WORK_ORDER_BUDGET_NOT_APPROVED`, `WORK_ORDER_BUDGET_WITHOUT_ITEMS`);
  una por presupuesto (`WORK_ORDER_ALREADY_EXISTS`). Código `OT-000001` (serie con bloqueo, ver sección 3).
* **Con líneas `insurer`** (M7, 6.26; después de las validaciones anteriores): con el siniestro abierto exige la
  autorización vigente (`WORK_ORDER_INSURER_AUTHORIZATION_REQUIRED`, 422) salvo la excepción
  `start_without_authorization` del presupuesto (`internal_exception_id` opcional en `POST work-orders`, que la consume);
  siempre exige que el importe aceptado cubra la parte actual del dueño (`WORK_ORDER_CLIENT_ACCEPTANCE_OUTDATED`, 422:
  se registra una re-aceptación; la excepción no la reemplaza). Una excepción de otro presupuesto o innecesaria →
  `INTERNAL_EXCEPTION_NOT_APPLICABLE` (422); ya usada → `INTERNAL_EXCEPTION_ALREADY_CONSUMED` (409). Iniciar, pausar y
  completar no cambian. Sin líneas `insurer`, nada cambia.
* Un `WorkOrderItem` por `BudgetItem`. `WorkOrderItem` es ejecución, no inventario ni precios (los precios están en
  `BudgetItem`; los repuestos usados en `WorkOrderPart`).
* Estados: `pending → in_progress ⇄ paused`, `in_progress → completed`, `pending → cancelled`. Nunca vuelve atrás.
  No hay estado de entrega: la OT entregada sigue `completed`.
* Editar (`mechanic_id`, `notes`) solo en `pending` (`WORK_ORDER_NOT_EDITABLE`); cambiar el responsable reasigna sus
  trabajos al 100%.
* Cancelar solo en `pending`: cancela ítems y líneas de repuestos abiertas (libera reservas).
* Completar: sin ítems `pending|in_progress` (`WORK_ORDER_HAS_PENDING_ITEMS`), sin repuestos `pending|reserved`
  (`WORK_ORDER_HAS_UNRESOLVED_PARTS`); en la misma transacción congela el cierre económico (6.9) y registra
  mantenimientos (6.13).
* Ítems: iniciar/completar/cancelar solo con la OT `in_progress`; iniciar desde `pending`, completar desde
  `in_progress`, cancelar solo `pending` (cancela sus líneas de repuestos). Permisos `work-order-items.*`. La respuesta
  es la OT completa.
* Contrato: listado y detalle traen la recepción con marca y modelo del vehículo; cada asignación de mecánico trae
  `mechanic.user_id` (el mecánico solo carga sus propias horas).
* El responsable de la OT y el mecánico del diagnóstico se cargan con `withTrashed()`: eliminar un mecánico no borra su
  nombre de la OT, el historial ni el diagnóstico (como ya pasaba con asignaciones y comisiones).

## 6.6 Catálogo de repuestos e inventario

* `Part` (código `REP-…`, SKU único, unidad por enum, estados `active | inactive | discontinued`), `PartCategory`,
  `Supplier` y pivote `part_supplier` (`last_cost` se actualiza con las compras).
* Un depósito (`DEP-01`). `part_stocks` (on_hand, reserved, average_cost) cambia solo por
  `InventoryService::applyMovement()` con `lockForUpdate`.
* Movimientos inmutables (`INVENTORY_MOVEMENT_IMMUTABLE`) con signo; `balance_after` acumulado. Costo promedio
  ponderado (4 decimales) recalculado solo en entradas. Sin stock negativo: salidas contra disponible
  (`INSUFFICIENT_STOCK`). Ajuste = conteo físico (`INVENTORY_NO_DIFFERENCE`, `STOCK_BELOW_RESERVED`).
* Descontinuado: sin entradas (`PART_DISCONTINUED_NO_ENTRY`). `unit|set|kit` sin fracciones. Repuesto con stock no se
  elimina (`PART_HAS_STOCK`). Cantidades de inventario `decimal(12,3)`.
* Entrada manual (`POST inventory/entries`) solo `initial` (una vez por repuesto); las compras entran solo por el
  módulo de compras (6.15).
* Ediciones de repuesto (`sku`, `part_number`, `description`, `brand`), proveedor (`tax_id`, `contact_name`, `phone`,
  `email`, `address`, `notes`) y vínculo repuesto–proveedor (`supplier_part_code`, `last_cost`) aceptan `null` para
  vaciar los opcionales. `minimum_stock` es opcional pero no vacío (`NOT NULL DEFAULT 0`): sin enviarlo queda en 0;
  `null` → 422 en alta y edición.

## 6.7 Repuestos en la OT (`WorkOrderPart`)

* Al crear la OT, una línea por `BudgetItem` `part` con `part_id`; intenta reservar (sin stock queda `pending`).
* Ciclo: `pending → reserved → consumed → returned` (si el neto llega a 0); `pending|reserved → cancelled`.
* Agregar/editar/reservar/cancelar con OT `pending|in_progress|paused`; consumir/devolver solo `in_progress`.
  OT cerrada: `WORK_ORDER_PARTS_NOT_EDITABLE`. Un consumo por línea; lo usado puede diferir de lo reservado.
* `unit_cost` sale del movimiento de consumo; `unit_price` del `BudgetItem` o del `sale_price`. Totales sobre la
  cantidad neta (consumida − devuelta), no se persisten.
* **Extras** (`POST work-orders/{id}/parts`, `work_order_item_id` `null`, decisión del 2026-10-23; resuelve la deuda
  #11). Nacen `awaiting_approval`: no reservan ni se consumen hasta registrar la respuesta del cliente
  (`WORK_ORDER_PART_NOT_APPROVED`).
  * `POST …/parts/{part}/approve` pasa la línea a `pending` e intenta reservar. `POST …/parts/{part}/reject` la deja
    `cancelled`. Ambos con permiso `work-order-parts.approve` (administrador, recepcionista, jefe-taller) y la OT
    `pending|in_progress|paused`.
  * Se guardan `client_decision` (`ClientDecision`), `decided_at`, `decided_by` (quien lo registró),
    `decision_channel` (`ClientDecisionChannel`: `phone|whatsapp|in_person|email|other`, obligatorio),
    `decision_contact` y `decision_notes` (obligatorio al rechazar).
  * Lo aprobado no cambia: cantidad y precio → `WORK_ORDER_PART_APPROVED_NOT_EDITABLE` (las notas sí; para otro
    número se cancela y se carga otro extra). No se consume más de lo aprobado (`WORK_ORDER_PART_EXCEEDS_APPROVED`);
    las líneas presupuestadas sí pueden usar más de lo reservado.
  * `awaiting_approval` está en `openStatuses()`: la OT no se completa (`WORK_ORDER_HAS_UNRESOLVED_PARTS`) y por lo
    tanto no se factura con extras sin respuesta. `WorkOrderPart` usa el trait `Auditable`.
  * El presupuesto complementario (otro presupuesto y otra OT en la misma recepción) sigue disponible.

## 6.8 Servicios, mecánicos y comisiones

* Catálogo `Service` (`SRV-…`, `standard_price`, `estimated_hours` opcional, `active|inactive`); usado no se elimina
  (`SERVICE_IN_USE`).
* Cada ítem `labor|service` nace asignado 100% al responsable. `PUT …/items/{item}/mechanics` reemplaza la asignación:
  sin porcentajes → partes iguales; con porcentajes → todos y suman 100 (`WORK_ORDER_ITEM_SHARES_INVALID`). Solo
  mecánicos `active`; solo `labor|service`; no con OT cerrada o ítem cancelado.
* `commission_percentage` y `hour_cost` se copian al asignar/cargar y se conservan. Comisión = total del ítem (sin IVA)
  × participación × %.
* Horas opcionales (`PATCH …/mechanics/{mechanic}/hours`, OT `in_progress|paused`). Sin horas el costo de mano de obra
  es `null` (desconocido), nunca cero.

## 6.9 Cierre económico

* Al completar la OT se crea `WorkOrderClosing` (inmutable, `WORK_ORDER_CLOSING_IMMUTABLE`) y las
  `WorkOrderCommission` congeladas.
* Venta = labor/service no cancelados + repuestos usados (neto × precio, incluye extras) + repuestos fuera de catálogo.
  Costo = repuestos + mano de obra conocida + comisiones. Si falta algún costo, el margen usa los conocidos e
  `is_cost_complete = false`. Importes sin IVA.
* `economic_summary` solo con `work-orders.view-economics`. Liquidación de comisiones por período
  (`MECHANIC_COMMISSIONS_NOTHING_TO_SETTLE`).

## 6.10 Facturación

* Una factura vigente (`draft|issued`) por OT completada (`WORK_ORDER_ALREADY_INVOICED`, `WORK_ORDER_NOT_INVOICEABLE`).
  Líneas = lo realmente usado; debe coincidir con la venta del cierre (`INVOICE_TOTAL_MISMATCH`).
* Precios con IVA incluido (sistema sin IVA × (100 + tasa) / 100), guaraníes enteros (`config/invoice.php`).
  IVA 10% = total ÷ 11; 5% = total ÷ 21. Descuento solo por línea.
* `draft → issued → cancelled`. Emitir exige RUC/CI y, a crédito, vencimiento ≥ hoy; toma el número del timbrado
  activo y vigente con `lockForUpdate` (`001-001-0000001`); números no se reutilizan. Emitida es inmutable
  (`INVOICE_NOT_EDITABLE`). Con pagos vigentes no se anula (`INVOICE_HAS_PAYMENTS`), ni con notas de crédito
  vigentes (`INVOICE_HAS_CREDIT_NOTES`, 6.28), ni con retenciones vigentes (`INVOICE_HAS_WITHHOLDINGS`, 6.33).
* **Copia del emisor (FAC-01, historial 2.162; N-2, 2.160):** al emitir, la factura copia los datos del taller vigentes
  (`issuer_snapshot`: nombre, razón social, RUC, actividad, dirección, ciudad, teléfono y correo, más
  `establishment_address` y `establishment_city`) y el inicio de vigencia del timbrado (`stamp_valid_from`, junto al número
  y al fin de vigencia). Un cambio posterior en la configuración del taller no la altera. Las emitidas antes no se
  completan (D-06): la API las marca con `issuer_snapshot_available: false` (`null` en borrador) y el reporte de 6.14
  las lista.
* **Establecimientos con dirección propia (FAC-08, historial 2.168; N-2.3, 2.160):** `establishments` (código de 3
  dígitos único, nombre opcional, dirección obligatoria y ciudad opcional), enlazados al timbrado por el código
  (`invoice_stamps.establishment`), sin clave foránea. La casa matriz no se registra: usa el domicilio principal. Al
  emitir, `StampIssuer` busca el establecimiento del timbrado y, si está registrado, la copia guarda su dirección y su
  ciudad; si no, quedan en `null`. El PDF las muestra debajo del domicilio ("Establecimiento 002: …"). El código no se
  edita (`422 VALIDATION_ERROR`) y no hay baja; editar dirección o ciudad no cambia lo emitido. Permisos de los
  timbrados: `invoice-stamps.index` lista, `.store` registra y `.update` edita.
* **Emisión fiscal (FAC-05, historial 2.163):** la numeración y los datos del timbrado los asigna `FiscalIssuer`
  (hoy `StampIssuer`, ligado en `AppServiceProvider`), después de las validaciones de la factura y con la factura ya
  bloqueada: el orden de bloqueo sigue siendo factura → timbrado. `InvoiceService` no conoce el timbrado. Mismos
  mensajes y `error_code` (`INVOICE_STAMP_NOT_AVAILABLE`, `INVOICE_STAMP_REQUIRED`, `INVOICE_STAMP_EXHAUSTED`,
  `INVOICE_NUMBER_CONFLICT`).
* **Numeración entre timbrados (INT-02, mitigación hasta N-1; historial 2.151):** el número de factura es único sin el
  timbrado. Al crear un timbrado activo o reactivar uno, su próximo número debe ser **mayor al último usado** en su
  establecimiento y punto, por cualquier timbrado y contando las facturas anuladas (`INVOICE_STAMP_NUMBER_CONFLICT`,
  409; el mensaje dice el mínimo). Un timbrado inactivo no se controla hasta reactivarlo; el próximo número no se
  edita después del alta (se desactiva el timbrado y se crea otro). Si igual choca al emitir, `INVOICE_NUMBER_CONFLICT`
  (409, nunca 500): la emisión se revierte y el timbrado no avanza.
* **Rango y control del timbrado (FAC-02, historial 2.164; D-04):** número final autorizado (`last_number`), opcional,
  en el alta y en `PATCH invoice-stamps/{id}`: no menor al próximo número del alta ni al último usado
  (`INVOICE_STAMP_INVALID_RANGE`, 422). El rango empieza en `first_number`, el próximo número del alta (en los timbrados
  anteriores, el menor número de sus facturas o su próximo número; migración `000084`). La emisión se corta en el número
  final (`INVOICE_STAMP_EXHAUSTED`; sin él, en 9999999). `InvoiceStampResource` agrega `first_number`, `last_number`,
  `last_used_number`, `available_numbers` y `usage_percent` (los dos últimos en `null` sin número final),
  `days_to_expiry` y `alerts.expiry|usage` según los umbrales del taller (6.32). El aviso interno, en 6.17.
* **Plazo de anulación (V19, 2026-11-25):** una factura emitida se anula solo en el **mes de su emisión**
  (`issue_date`, en la zona de la aplicación, `America/Asuncion`): todavía no se declaró. Después corresponde una nota de
  crédito (6.28): `INVOICE_CANCELLATION_PERIOD_CLOSED`, 422. Sin excepciones por rol y para todas las facturas, también
  las del reparto (6.29). El detalle trae `is_cancellable` (emitida y dentro del mes; los pagos, las notas de crédito y
  las retenciones vigentes bloquean aparte) y el frontend ofrece "Anular" o avisa que corresponde la nota de crédito.
* **Datos del cliente (V10, 2026-11-24):** al crear el borrador, los dos flujos (OT particular y reparto, 6.29) copian
  del cliente nombre, RUC/CI, dirección, teléfono y correo (`customer_name`, `customer_tax_id`, `customer_address`,
  `customer_phone`, `customer_email`); en borrador se editan por `PATCH invoices/{id}` (teléfono y correo con el formato
  del alta de clientes). La factura particular no copiaba la dirección hasta V10. Dirección, teléfono y correo **no
  bloquean** la emisión (decisión del usuario): el detalle trae `customer.missing` con los que faltan
  (`address|phone|email`) y el frontend avisa en el borrador. El RUC/CI sigue bloqueando
  (`INVOICE_CUSTOMER_TAX_ID_REQUIRED`). Las facturas anteriores a V10 quedan sin teléfono ni correo (no se completan).
  El PDF los muestra cuando están.
* La OT de un siniestro que requiere reparto no se factura por `POST work-orders/{id}/invoice`
  (`WORK_ORDER_REQUIRES_ALLOCATION_INVOICING`, 422; 6.27): se factura por responsable desde su reparto (6.29).
* Fuera de alcance hoy: SIFEN y la emisión de notas de crédito (las emitidas fuera se registran, 6.28). El PDF de la
  factura (6.18) es una representación sin valor fiscal.

## 6.11 Pagos

* Solo facturas `issued` (`INVOICE_NOT_PAYABLE`); varios pagos hasta el total (`PAYMENT_EXCEEDS_BALANCE`,
  `INVOICE_ALREADY_PAID`). Monto entero; fecha no futura ni anterior a la emisión.
* Medios `cash|card|transfer|check`; referencia obligatoria salvo efectivo; banco en cheque. Vuelto solo en efectivo
  (`amount_received` ≥ `amount`; se guarda `change_amount`).
* Recibo `REC-000001` solo para facturas a crédito, con la serie `receipt` de `DocumentSequenceService` (INT-03,
  historial 2.149): admite huecos, no reutiliza números (tampoco los de pagos anulados) y un número repetido responde
  `409 DOCUMENT_CODE_CONFLICT`, nunca 500. El pago no se edita: se anula con motivo. Desde CON-02a (6.49), un cobro con
  la acreditación confirmada o esperando la aprobación de su diferencia no se anula → `PAYMENT_SETTLED` (409). Desde
  CON-03 (6.50), el cobro de un lote de pago se anula con el lote → `PAYMENT_IN_BATCH` (409).
* Saldo (total − pagos − notas de crédito vigentes, 6.28 − retenciones vigentes, 6.33) y estado de cobro (`unpaid|partial|paid|credited`) se
  calculan; resumen de caja por medio de pago.
* Contrato: el listado de pagos trae `invoice_number` y `customer_name` de la factura (no en los pagos del detalle de
  la factura).

## 6.12 Entrega del vehículo

* Una entrega vigente por recepción (`DELIVERY_ALREADY_REGISTERED`, 409). Ninguna OT abierta, al menos una completada,
  cada completada con factura emitida y, si es al contado, sin saldo.
* Km final ≥ km de la recepción; conformidad obligatoria; firma opcional (imagen). Comprobante `ENT-000001`.
* **Firma privada** (P8, historial 2.106): se guarda en el disco `tenant_private`, sin URL pública. La sirve
  `GET vehicle-deliveries/{delivery}/signature` (permiso `vehicle-deliveries.show`), en línea y sin cache, y cada vista queda
  en la auditoría (`downloaded`). `signature_url` trae la URL de esa ruta (exige el token) o `null`. Sin firma o sin
  archivo: `DELIVERY_SIGNATURE_NOT_FOUND` (404). El PDF de entrega la incluye sin registrar una vista.
* La recepción pasa a `delivered`; `vehicles.mileage` solo avanza; la OT sigue `completed`. Anular con motivo devuelve
  la recepción a su estado anterior; si eso la reabre y el vehículo ya tiene otra recepción abierta, se rechaza
  (`DELIVERY_VEHICLE_HAS_OPEN_RECEPTION`, 409).
* Contrato: el listado de entregas trae `plate` y `client_name`.
* Con siniestro (6.29): deducible pendiente (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`) y OT con reparto controlada por
  porción y por factura (`DELIVERY_WORK_ORDER_NOT_FULLY_INVOICED`).

## 6.13 Historial y mantenimiento preventivo

* Historial (`vehicles/{vehicle}/history`, `/parts`, `/mileage`): solo lectura, sin tablas propias; costos solo con
  `work-orders.view-economics`. Lecturas de km de recepciones y entregas vigentes, con `decreased` si bajan.
* Planes (`maintenance_plans`) por km y/o días; con seguimiento no se eliminan. Seguimiento por vehículo
  (`vehicle_maintenances`) con intervalos propios opcionales.
* Registro automático al completar una OT con el servicio del plan (fecha de cierre, km de la recepción); manual sin
  fechas anteriores ni km menores al último.
* Km actual estimado por promedio km/día entre lecturas. Estado `unknown|ok|due_soon|overdue` (umbral en
  `config/maintenance.php`); alertas solo de planes activos con registro.

## 6.14 Reportes y dashboard

* Solo lectura, JSON. Período por defecto: mes en curso. Ventas y clientes por fecha de emisión (con IVA);
  rentabilidad y productividad por cierre de la OT (sin IVA).
* Permiso por reporte (`reports.sales|budgets|profitability|productivity|inventory|clients|receivables|claims|insurers|issuer-snapshots|settlements`); el
  dashboard (`dashboard.view`) muestra solo los bloques permitidos. Cuentas por cobrar y siniestros: 6.30. Aseguradoras: 6.56. Pendientes,
  comisiones y diferencias de la acreditación de los cobros: 6.52.
* **Documentos sin copia del emisor** (`GET reports/issuer-snapshots`, permiso `reports.issuer-snapshots`, solo
  administrador; FAC-01, historial 2.162): sin período, lista las facturas emitidas o anuladas y las notas de crédito sin
  copia de los datos del emisor (6.10, 6.28), con sus totales; se exporta con `?format=csv|pdf`.
* **Límite del PDF** (R-5, historial 2.216; `ReportExportService`): cada tabla imprime hasta 250 filas, y entre todas hasta
  4000 celdas (filas × columnas): las tablas chicas van enteras y las largas se reparten el resto. Una tabla recortada lleva
  la leyenda "Se muestran 250 de 444 filas. La lista completa está en el CSV.". Los totales son siempre los de todas las
  filas. La pantalla y el CSV no tienen límite. Los estados de cuenta no se recortan: 6.42 y 6.55.

## 6.15 Compras

* `Purchase` (`COM-000001`) con `PurchaseItem`. Estados `draft → received → cancelled`; el borrador se edita
  (cabecera y líneas) y se elimina (soft delete); recibida es inmutable (`PURCHASE_NOT_EDITABLE`).
* Costos **con IVA incluido** como en la factura del proveedor; tasa por línea 0/5/10 (por defecto
  `invoice.default_tax_rate`). `net_unit_cost` = costo × 100 / (100 + tasa), 4 decimales: es lo que entra al
  inventario. IVA de la compra = total por tasa ÷ 11 / ÷ 21, en guaraníes. Condición `cash|credit` (`InvoiceCondition`);
  sin pagos a proveedores.
* Recibir (`POST purchases/{purchase}/receive`): con líneas (`PURCHASE_WITHOUT_ITEMS`), número y fecha de la factura del
  proveedor (`PURCHASE_DOCUMENT_REQUIRED`; fecha no futura), a crédito con vencimiento ≥ fecha de la factura
  (`PURCHASE_DUE_DATE_INVALID`), proveedor activo (`SUPPLIER_INACTIVE`) y número no repetido para el proveedor entre
  compras recibidas (`PURCHASE_DUPLICATE_DOCUMENT`, 409). Cada línea genera un movimiento `purchase`
  (`InventoryService::registerPurchase()`, referencia `purchase_item`) y crea o actualiza `part_supplier.last_cost`.
* Anular (`POST purchases/{purchase}/cancel`, motivo obligatorio): solo recibidas (`PURCHASE_NOT_CANCELLABLE`); una
  salida `purchase_cancellation` por línea al costo promedio; sin disponible suficiente → `INSUFFICIENT_STOCK`. El
  `last_cost` no se revierte.
* Permisos `purchases.index|show|store|update|destroy|receive|cancel` (las líneas usan `purchases.update`).
* Con pagos a proveedores vigentes no se anula (`PURCHASE_HAS_PAYMENTS`).

## 6.16 Pagos a proveedores

* `SupplierPayment` (`PAG-000001`) contra una compra `received`, contado o crédito (`PURCHASE_NOT_PAYABLE`): un pago,
  una compra; varios pagos hasta el total (`SUPPLIER_PAYMENT_EXCEEDS_BALANCE`, `PURCHASE_ALREADY_PAID`). Monto entero;
  fecha no futura ni anterior a la factura del proveedor (`SUPPLIER_PAYMENT_DATE_BEFORE_DOCUMENT`).
* Medios como en cobros (`PaymentMethod`): referencia obligatoria salvo efectivo, banco en cheque; sin vuelto.
  `supplier_receipt_number` opcional.
* El pago no se edita ni se elimina: se anula con motivo (`SUPPLIER_PAYMENT_NOT_CANCELLABLE`). Orden de bloqueo:
  compra → pago.
* Pagado, saldo y estado de pago (`unpaid|partial|paid`, solo recibidas) se calculan (`Purchase::balance()`).
* Cuentas por pagar (`GET accounts-payable`): a hoy, por proveedor; vence en `due_date` o, al contado, en la fecha de
  la factura; vencida si es anterior a hoy. Egresos por medio de pago en `supplier-payments/summary` (separado de
  `payments/summary`).
* Permisos `supplier-payments.index|show|store|cancel|summary` y `accounts-payable.view`. Fuera de alcance:
  retenciones, notas de crédito del proveedor, anticipos y moneda extranjera.

## 6.17 Notificaciones

* **Avisos al cliente** (`ClientNotification`, solo email: `NotificationChannel::MAIL`):
  * presupuesto enviado: uno en cada envío;
  * vehículo listo: cuando la recepción pasa a `completed`, uno por recepción;
  * factura `issued` a crédito con saldo: uno hasta 3 días antes del vencimiento y, vencida, uno cada 7 días;
  * mantenimiento: uno por vencer y otro vencido, por ciclo.

  Días y hora de la tarea diaria en `config/notifications.php`.
* **Registro y envío:** el aviso se registra dentro de la transacción del evento y se envía por cola con `afterCommit`.
  * Con `clients.notifications_enabled = false` queda `skipped` con el motivo. El control de "sin email" sigue como
    defensa (email vacío), pero desde D8 la base no admite un cliente sin email.
  * El cliente de una aseguradora vigente no recibe estos avisos, aunque tenga la casilla activa: quedan `skipped`
    ("Cliente de una aseguradora: recibe los avisos de cobro de la aseguradora."). Sus facturas llevan los avisos de
    cobro a la aseguradora (6.39).
  * El recordatorio de una factura cuyo RUC/CI (`customer_tax_id`) no es el documento del cliente queda `skipped`
    ("La factura está a nombre de otro destinatario."): no se avisa al dueño de una factura a nombre de otro. Se compara
    sin espacios, en mayúsculas y sin el dígito verificador (CI y RUC de la misma persona coinciden); sin documento del
    cliente, se avisa como siempre. El reenvío manual sigue permitido.
  * Un fallo de envío queda `failed` sin romper la operación que lo originó. No hay reintentos automáticos.
  * El envío corre en el taller que registró el aviso (T3, historial 2.96). Si la base del taller no responde o está en
    mantenimiento, el envío se reintenta solo, con espera, hasta 6 horas desde el registro; si vence, el aviso sigue
    `pending` hasta que la plataforma lo reencola (`queue:retry`). Con el taller suspendido no se envía: queda `failed`
    con el motivo `Taller suspendido.`, sin sumar intento, y se puede reenviar después de reactivar el taller. Con el
    taller dado de baja, lo mismo con el motivo `Taller dado de baja.` (historial 2.104).
  * Los avisos automáticos no se repiten gracias a `dedupe_key` (único).
* **Reenvío** (`POST client-notifications/{id}/resend`): crea otro registro (`resent_from_id`, `created_by`) con el
  contenido actual del documento. Errores:
  * en cola → `CLIENT_NOTIFICATION_PENDING` (409);
  * documento o cliente eliminado → `CLIENT_NOTIFICATION_SUBJECT_UNAVAILABLE`;
  * baja → `CLIENT_NOTIFICATIONS_DISABLED`;
  * sin email → `CLIENT_WITHOUT_EMAIL` (estos tres, 422; el último, defensivo desde D8);
  * aviso de cliente al cliente de una aseguradora vigente → `INSURER_NOTIFICATIONS_DISABLED` (422; los avisos de cobro
    a la aseguradora tienen sus propias reglas de reenvío, 6.39).
* **Avisos internos** (tabla `notifications`, `WorkshopNotification`, tipo `InternalNotificationType`), destinatarios por
  rol en `config/notifications.php`:
  * presupuesto aprobado/rechazado → recepcionista y jefe-taller;
  * OT completada → cajero y recepcionista;
  * repuesto sin stock al reservar → depósito y jefe-taller;
  * repuesto extra pendiente de aprobación del cliente → recepcionista y jefe-taller;
  * cuentas por pagar vencidas → cajero, una vez por día;
  * timbrado por vencer o por agotarse → administrador y cajero (FAC-02, decisión del usuario): uno por timbrado activo
    y por umbral (6.32). La marca del timbrado evita repetirlo; cambiar la vigencia o el número final lo vuelve a habilitar.

  El administrador recibe solo los avisos de timbrado; los demás, si se agrega su rol a la configuración.
* **Tarea diaria:** `notifications:send-reminders` (facturas, mantenimientos, cuentas por pagar y timbrados) se puede correr más de
  una vez por día sin repetir avisos. Despacha a la cola un job por taller activo y sin mantenimiento, o por los de
  `--tenant={id}` (`SendTenantReminders`, desde T3, paso 5; historial 2.97); un taller que falla queda en el log y no
  frena a los demás (6.34).
* **Hora de cada taller** (decisión del usuario, 2.97): el scheduler corre el comando cada minuto con `--due`, que
  despacha cuando ya pasó la hora del taller (`reminders_at`, 6.32) y hoy todavía no se despachó. No exige el minuto
  exacto: si a su hora el taller estaba en mantenimiento, suspendido o con la base caída, o el servidor estaba apagado,
  los recordatorios salen en cuanto se puede ese mismo día. Si se adelanta la hora a una que ya pasó, salen en ese
  momento. El día del último despacho queda en la cache de la central.
* **Permisos:** `client-notifications.index|show|resend`. La bandeja interna `me/notifications` (filtros `unread`,
  `type`; `meta.unread_count`), `PATCH me/notifications/{id}/read` y `POST me/notifications/read-all` no usan permisos;
  un aviso ajeno responde 404.
* El email de "presupuesto enviado" adjunta el PDF del presupuesto (6.18).

## 6.18 Exportación y comprobantes imprimibles

* **PDF** (dompdf, `DocumentPdfService`, vistas en `resources/views/pdf`), con descarga `attachment`:
  * `GET budgets/{budget}/pdf`;
  * `GET invoices/{invoice}/pdf`;
  * `GET payments/{payment}/receipt`: solo pagos con recibo, si no `PAYMENT_WITHOUT_RECEIPT` (422). Declara la factura que
    cancela con su fecha, la condición de la factura y, si sale de un reparto (M9), el siniestro (número y código), la póliza
    y la aseguradora (V11, historial 2.83 y 2.85);
  * `GET vehicle-deliveries/{delivery}/pdf`: con la firma embebida.

  Permisos: el `show` de cada documento. Borradores y anulados se imprimen con marca de agua (`BORRADOR`,
  `RECHAZADO`, `CANCELADO`, `ANULADA`/`ANULADO`).
* **Factura en PDF:** es una representación con la leyenda "no válido como documento fiscal". Con notas de crédito
  registradas, las lista con el saldo (6.28).
* **Datos del taller:** se leen de `config('company')`, con lo guardado en la configuración del taller (`company.*` en
  `system_settings`, 6.32) y, lo que no esté guardado, de las variables `COMPANY_*` del `.env`. Son los vigentes al
  generar el PDF, salvo en la factura emitida: muestra la copia del emisor (6.10, FAC-01). Una emitida o anulada sin
  copia muestra los vigentes con la leyenda "Datos del emisor vigentes al reimprimir…" (D-06b, historial 2.159); el
  borrador, los vigentes sin leyenda. El logo y los demás comprobantes usan siempre los vigentes.
* **Reportes:** el mismo endpoint con `?format=csv|pdf` (mismo permiso `reports.*`). Sin `format` responde el JSON de
  siempre. `ReportExportService` no recalcula: convierte el array del reporte en secciones (resumen + tablas).
  * CSV para Excel en español: BOM, `;`, coma decimal.
  * Una clave nueva en un reporte necesita su etiqueta en `ReportExportService::LABELS`.
* **Formato de presentación:** `App\Support\Format` (`money`, `integer`, `quantity`). Es solo para mostrar: los
  cálculos siguen con BCMath.

## 6.19 Auditoría

* **Registro automático:** los modelos con el trait `App\Traits\Auditable` se registran solos en `audit_logs`
  (`AuditLogger`) en el alta, la modificación (solo los campos cambiados, antes y después), la baja y la restauración,
  con usuario, IP y user agent.
  * Modelos auditados: `Part`, `Service`, `Budget`, `BudgetItem`, `BudgetClientAcceptance`, `PartSupplier`, `Invoice`, `InvoiceItem`, `Payment`,
    `SupplierPayment`, `Purchase`, `PurchaseItem`, `User`, `Role`, `Permission`, `Client`, `Vehicle`, `Mechanic`,
    `InvoiceStamp`, `MaintenancePlan`, `DiagnosticItemTemplate`, `BankAccount` (6.48), `Insurer`, `InsurerContact`, `Claim`, `ClaimDocument` (sin su ruta interna),
    `InsurerAuthorization`, `InsurerAuthorizationItem`, `InternalException`, `WorkOrderAllocation`, `WorkOrderAllocationLine`, `InvoiceCreditNote`, `InvoiceCreditNoteItem`, `PaymentSettlement` (6.49), `PaymentBatch` y `PaymentBatchSettlement` (6.50), `BankReconciliation`, `BankReconciliationItem`, `BankReconciliationUnregisteredLine` y `BankReconciliationDocument` (sin su ruta interna) (6.51).
  * **Un modelo nuevo con precios, dinero, seguridad o datos maestros debe usar el trait.**
  * El stock ya se audita en `inventory_movements`.
* **Exclusiones:** `password`, `remember_token` y `token` se guardan como `********`. Los timestamps no se registran.
  Cada modelo puede excluir campos con `$auditExclude`. Un pivote sin clave propia se identifica con `auditContext()`.
* **Eventos sin modelo propio:** se registran con `AuditLogger::record()`.
  * Descarga de un documento de siniestro (`downloaded`, en `ClaimDocumentService::download`).
  * Login, login fallido y logout, en `AuthController`.
  * `permissions_synced` y `roles_synced`, porque `syncPermissions` y `syncRoles` de Spatie no disparan eventos.
    Cualquier sincronización nueva de roles o permisos debe registrarse igual.
* **Límite:** las actualizaciones masivas por query builder (`DB::table()->update()`, `Model::where()->update()`) no
  se auditan. Usar el modelo cuando el cambio deba quedar registrado.
* **Inmutabilidad:** `audit_logs` no se modifica ni se borra (`AUDIT_LOG_IMMUTABLE`, 409) y no se depura.
* **Consulta:** `GET audit-logs` (filtros `auditable_type`, `auditable_id`, `user_id`, `event`, `date_from`,
  `date_to`) y `GET audit-logs/{id}`. Permisos `audit-logs.index|show`, solo para el administrador.
* **Historial de la factura** (FAC-06, historial 2.166): `GET invoices/{invoice}/history`, permiso `invoices.history`
  (administrador y cajero; la recepcionista ve la factura pero no su historial, 403). Una línea de tiempo con los
  registros de la factura y de lo que cuelga de ella: sus líneas, pagos, notas de crédito con sus líneas y adjuntos
  (incluidas las descargas), retenciones y solicitudes de autorización de SEG-04 sobre cualquiera de ellos. Lo más
  reciente primero, 25 por página (`meta.pagination`; `page` entero desde 1, si no `VALIDATION_ERROR`, 422). Cada
  registro trae `event`, `subject` (tipo, id y nombre del documento), `summary` (resumen en español que arma el
  backend), `changes` (solo en las modificaciones: campo, nombre en español y valores antes y después ya formateados,
  sin los identificadores internos ni la copia del emisor), `user` y `created_at`. Nunca la IP, el navegador ni la
  ruta interna de un archivo: quedan en la auditoría completa. La siembra de datos de ejemplo corre sin eventos de
  modelo, así que esos documentos no tienen historial.

## 6.20 Usuarios y roles

* Un rol por usuario (`role`, por nombre). La baja de usuario es soft delete y libera `name` y `email` (sufijo).
* Nadie puede eliminarse a sí mismo ni cambiarse el propio rol (`USER_SELF_ACTION`, 422); otro administrador sí.
* El rol `administrador` (`Role::ADMINISTRATOR`, del que depende el `Gate::before`) no se elimina ni se renombra ni
  cambia de guard (`ROLE_PROTECTED`, 422); su descripción y permisos sí se editan.
* Un rol con usuarios no se elimina (`ROLE_IN_USE`, 409): primero se les asigna otro.
* Los permisos los define `RolesAndPermissionsSeeder`; el ABM `permissions` existe, pero un permiso nuevo no habilita
  nada por sí solo (el frontend solo los asigna a roles).
* **Registrar no es anular (SEG-02, historial 2.153):** cada anulación financiera exige su `*.cancel` (factura, nota de
  crédito, retención, pago, pago a proveedor y compra), que por defecto solo tiene el administrador; el cajero y el
  depósito registran y no anulan. Detalle por rol en la [matriz de permisos](matriz-permisos.md). La pantalla de roles
  no impide volver a darle una anulación a otro rol (decisión del usuario).
* **Traza de la anulación (SEG-03, historial 2.154):** factura, nota de crédito, retención, pago, pago a proveedor,
  compra, entrega, recepción y siniestro guardan quién anuló (`cancelled_by`), cuándo (`cancelled_at`), el motivo en
  texto (`reason`, obligatorio, 3 a 1000 caracteres) y un motivo tipificado opcional (`reason_code`, devuelto como
  `cancellation_reason_code`): `data_entry_error` (error de carga), `duplicate` (duplicado), `client_request`
  (pedido del cliente), `wrong_data` (datos o monto equivocados) u `other`. Otro valor → `422 VALIDATION_ERROR`. El
  siniestro que se cancela con su recepción hereda su código. Excepciones: el borrador del reparto se borra (la
  auditoría registra quién y cuándo; no tuvo efectos) y la cancelación de presupuesto, OT, ítem y repuesto en OT no
  pide motivo (deuda técnica #31).

## 6.21 Preferencias visuales y logo del sistema

* **Preferencias del usuario** (`user_preferences`, `UserPreferenceService`): ajustes de tema del frontend (Tabler 1.7).
  El catálogo de claves, valores y predeterminados está en `App\Support\UserPreferences`; agregar una opción es
  agregarla ahí (y en el frontend).
  * `GET|PATCH|DELETE me/preferences`, sin permiso: cada usuario, las suyas. `PATCH` parcial con al menos una clave;
    una clave o un valor fuera del catálogo da `422 VALIDATION_ERROR`. `DELETE` restaura los predeterminados.
  * Se guardan solo los valores distintos del predeterminado; la lectura (y `GET /me`) devuelve el juego completo.
  * No se auditan: no son datos de negocio ni de seguridad.
* **Logo del sistema** (`system_settings`, claves `logo_path` y `logo_black_path`, modelo `SystemSetting` auditado;
  `BrandingService`):
  * `GET branding` público (`logo_url`, `logo_black_url`); `POST|DELETE system-settings/logo` con
    `system-settings.update` (solo administrador). PNG o JPG hasta 2 MB, en el disco `public` (`branding/`); cada subida
    cambia la URL y borra los archivos anteriores.
  * Un PNG con transparencia se recorta a su contenido y genera la versión negra (`App\Support\LogoImage`); un JPG o
    un PNG opaco se guarda con su tamaño, re-codificado (6.36), y `logo_black_url` es el mismo logo.
  * PDF: `DocumentPdfService::render()` pasa `logo` (data URI de la versión negra) a todas las vistas. Con logo, la
    cabecera no muestra el nombre del taller (el resto de sus datos y el RUC sí).
  * Emails: la cabecera HTML (`resources/views/vendor/mail/html/header.blade.php`) muestra `cid:logo@synctaller`;
    el mailable debe adjuntarlo con `BrandingService::embedLogo()` (hoy, `ClientNotificationMail`).
* **Favicon** (clave `favicon_path`, independiente del logo): `GET branding` lo informa en `favicon_url`;
  `POST|DELETE system-settings/favicon` con `system-settings.update`. Solo PNG cuadrado (16 a 1024 px), hasta 512 KB,
  re-codificado (6.36; C1, historial 2.118). ICO y SVG se rechazan: el archivo queda público, un SVG podría ejecutar
  código al abrir su URL y GD no re-codifica ninguno de los dos.

## 6.22 Aseguradoras

Entrega M2 de `docs/especificacion-aseguradoras.md` (decisión del 2026-10-29; `InsurerService`).

* **Modelo:** `Insurer` (`ASE-000001`, serie de 3) vinculada a un **cliente empresa**, que es el destinatario de sus
  facturas. Razón social, RUC, email y teléfono se leen del cliente, no se duplican; se editan en el cliente. Propios:
  `status` (`InsurerStatus`: `active|inactive`), `payment_term_days`, `notes` y contactos. Baja lógica. `Auditable`.
* **Alta** (`POST insurers`): con `client_id` de un cliente empresa vigente **o** con `client` (sus datos, validados
  con las reglas de un cliente empresa), uno de los dos.
  * Cliente persona → `INSURER_CLIENT_NOT_COMPANY` (422).
  * Cliente con otra aseguradora vigente → `INSURER_CLIENT_ALREADY_LINKED` (409). Una dada de baja no retiene a su cliente:
    la unicidad se controla en el Service, no en la base.
* **Avisos por email (decisión D):** el cliente creado junto con la aseguradora nace con `notifications_enabled = false`.
  Uno existente conserva su configuración, sin advertencia: desde M11 la casilla no aplica al cliente de una
  aseguradora vigente, que recibe solo los avisos de cobro de la aseguradora (6.39).
* **Estado:** `POST insurers/{id}/activate|deactivate`; repetir → `INSURER_INVALID_STATUS_TRANSITION` (422). Inactiva: sin
  siniestros nuevos (desde M3).
* **Contactos** (`insurers/{insurer}/contacts`, anidado; `InsurerContactRole`: `claims|billing|adjuster_coordination|other`):
  un solo principal, marcar otro desmarca el anterior. `Auditable`.
* **Efecto sobre el cliente:** no se elimina (`CLIENT_LINKED_TO_INSURER`, 409) ni pasa a persona (`CLIENT_KIND_NOT_EDITABLE`).
* **Permisos:** `insurers.index|show` (recepcionista, jefe de taller y cajero) y `insurers.store|update|destroy|change-status`
  (recepcionista). Los contactos se leen con `insurers.show` y se editan con `insurers.update`.
* **Baja:** con siniestros (también cancelados) no se elimina (`INSURER_IN_USE`, 409): se desactiva. La modalidad del
  deducible llega con M10.
* **Plazo habitual de la autorización** (SIN-03, 6.46): `authorization_validity_days` (1 a 365, opcional) con
  `insurers.update`; propone la vigencia al registrar una autorización. También sus requisitos (6.46).

## 6.23 Siniestros

Entrega M3 de `docs/especificacion-aseguradoras.md` (decisiones del 2026-10-29; `ClaimService`).

* **Modelo:** `Claim` (`SIN-000001`) de una recepción y una aseguradora:
  * datos del siniestro: número y póliza (nulos), `claim_type` (`ClaimType`: `own|third_party`), fecha y descripción;
  * asegurado: `insured_*`, con `insured_client_id` si es cliente;
  * perito: `adjuster_*` y fechas de inspección;
  * `deductible_amount` (`decimal(14,2)`: nulo = desconocido, 0 = sin deducible) y `coverage_notes`;
  * `status` (`ClaimStatus`: `open|closed|cancelled`).

  `Auditable`.
* **Alta** (`POST claims`):
  * solo con la recepción abierta (`RECEPTION_CLOSED`) y la aseguradora activa (`INSURER_INACTIVE`, 422);
  * **un siniestro vigente (no cancelado) por recepción** (`RECEPTION_ALREADY_HAS_CLAIM`, 409): uno cancelado queda en el
    historial y se puede abrir otro;
  * el número no se repite en la misma aseguradora entre los no cancelados (`CLAIM_NUMBER_DUPLICATE`, 409);
  * en uno propio, sin datos del asegurado se copian los del cliente de la recepción; en uno de tercero el nombre del
    asegurado es obligatorio.
* **Edición** (`PATCH`): solo `open` (`CLAIM_NOT_EDITABLE`) y con la recepción editable. Recepción, aseguradora y tipo no
  cambian (`prohibited`: se cancela y se registra otro). El deducible no baja de lo asignado en los
  repartos confirmados (`CLAIM_DEDUCTIBLE_BELOW_ALLOCATED`, 422; 6.27) ni cambia con una factura vigente
  a la aseguradora (`CLAIM_DEDUCTIBLE_LOCKED`, 422; 6.29).
* **Cancelación** (`POST claims/{id}/cancel`, motivo obligatorio): solo `open` (`CLAIM_NOT_CANCELLABLE`) y sin lo cubierto ni el
  deducible (`owner_deductible`, V16) en un reparto confirmado (`CLAIM_HAS_INSURER_ALLOCATIONS`, 422; 6.27). Las líneas `insurer` de los presupuestos en borrador
  de la recepción vuelven a `owner` (6.4).
* **Estado sincronizado con la recepción** (`ClaimStatusService`, en la transacción del evento): la entrega lo cierra, la
  anulación de la entrega lo reabre y la cancelación de la recepción lo cancela ("Recepción cancelada: <motivo>").
* **Visibilidad:** el detalle de la recepción trae `claim` (código, número, estado y aseguradora) solo si el usuario tiene
  `claims.show`. El mecánico ve la recepción, pero no pólizas ni datos del asegurado.
* **Permisos:** `claims.index|show` (recepcionista, jefe de taller y cajero) y `claims.store|update|cancel` (recepcionista y
  jefe de taller). También `GET receptions/{reception}/claim` (siniestro vigente, 404 si no tiene).

## 6.24 Documentos de siniestros

Entrega M4 de `docs/especificacion-aseguradoras.md` (decisión E y decisiones del 2026-10-29; `ClaimDocumentService`).

* **Almacenamiento:**
  * disco privado del taller `tenant_private` (`storage/app/tenants/{id}/private`, desde T4; antes `claim_documents`,
    historial 2.98), **sin `serve`** ni URL ni `temporaryUrl`;
  * nombre interno UUID con la extensión según el contenido (`claims/{claim}/{uuid}.ext`: la carpeta la da
    `ClaimDocumentService::directoryFor` y el nombre lo arma `SecureFileStorage`, el servicio común de FAC-04,
    historial 2.161); el nombre original queda como dato;
  * se guardan `mime`, `size` y `sha256` del archivo guardado: una imagen se re-codifica antes (6.36), así que no
    coinciden con los del archivo subido. `path` nunca sale en la API ni en la auditoría.
* **Subida** (`POST claims/{claim}/documents`, multipart: `file`, `type` `ClaimDocumentType`, `notes`). Tipos:
  `loss_report`, `policy`, `contract`, `declarant_id`, `adjuster_report`, `authorization`, `photo` y `other`; el contrato y la
  cédula del declarante se sumaron con V20 (historial 2.87):
  * PDF, JPG, PNG o WEBP, hasta 10 MB (provisorio, V8). SVG, HTML y cualquier otro tipo se rechazan;
  * se validan la extensión, el tipo MIME **real** (por contenido) y que la extensión coincida con el contenido;
  * el PDF pasa por el antivirus antes de guardarse (6.37): infectado → 422 en `file`; antivirus sin respuesta →
    `ANTIVIRUS_UNAVAILABLE` (503);
  * con el siniestro abierto o cerrado; cancelado → `CLAIM_NOT_EDITABLE`.

  En los tests, usar archivos reales (`new UploadedFile($path, $name, null, null, true)`): `UploadedFile::fake()` informa
  el tipo según la extensión del nombre y no prueba nada.
* **Descarga** (`GET claims/{claim}/documents/{document}/download`): solo por la API, resuelta por el registro
  (`scopeBindings`: un documento de otro siniestro → 404). Adjunto con nombre saneado y `X-Content-Type-Options: nosniff`.
  **Cada descarga queda en la auditoría** (`downloaded`).
* **Baja** (`DELETE …/{document}`, motivo obligatorio, solo administrador): lógica, con `deleted_by` y `deletion_reason`.
  El dado de baja responde 404 y ya no se lista; el archivo se conserva. La retención es de 5 años (G10, historial 2.83
  y 2.190); el borrado físico al cumplirse espera su diseño.
* **Permisos:** `claim-documents.index|download` (recepcionista, jefe de taller y cajero), `store` (recepcionista y jefe
  de taller) y `destroy` (solo administrador). Mecánico y depósito sin acceso.
* **Evidencia de una autorización** (M6): el documento vinculado (`insurer_authorization_id` en el Resource) no se da de
  baja (`CLAIM_DOCUMENT_IN_USE`, 409). Tampoco el que respalda un requisito marcado (SIN-03, 6.46).

## 6.25 Autorizaciones de la aseguradora

Entrega M6 de `docs/especificacion-aseguradoras.md` (decisiones del 2026-10-29; `InsurerAuthorizationService`).

* **Modelo:** `InsurerAuthorization` por presupuesto y versión (`version` 1, 2, …), con el siniestro abierto de la
  recepción, `result` (`InsurerAuthorizationResult`: `full|partial|rejected`, calculado), `status`
  (`InsurerAuthorizationStatus`: `current|superseded|invalidated`), número, fecha (`decided_at`, no futura), medio
  (`ClientDecisionChannel`, obligatorio), perito, notas, quién la registró y `authorized_total`. Una línea
  (`InsurerAuthorizationItem`) por cada ítem a cargo de la aseguradora, con `decision`
  (`InsurerAuthorizationDecision`: `authorized|partial|not_covered`), cantidad, precio unitario e importe autorizados y
  una **copia del ítem** (descripción, cantidad y total presupuestados): el ítem puede editarse o borrarse al reabrir
  (la clave foránea queda en `null`). `Auditable`.
* **Registro** (`POST budgets/{budget}/insurer-authorizations`):
  * presupuesto `sent|approved` (`INSURER_AUTHORIZATION_BUDGET_NOT_AUTHORIZABLE`), siniestro abierto en la recepción
    (`BUDGET_WITHOUT_CLAIM`) y líneas `insurer` (`INSURER_AUTHORIZATION_WITHOUT_INSURER_ITEMS`), todos 422;
  * **todas** las líneas `insurer` y solo ellas: falta alguna → `INSURER_AUTHORIZATION_ITEMS_INCOMPLETE`; una del dueño
    o de otro presupuesto → `INSURER_AUTHORIZATION_ITEM_MISMATCH` (422);
  * `authorized` toma cantidad e importe del ítem; `not_covered`, cero; `partial` exige `authorized_total` (> 0) y
    acepta `authorized_quantity` (por defecto, la del ítem). **Tope:** ni más importe ni más cantidad que lo
    presupuestado (`INSURER_AUTHORIZATION_EXCEEDS_BUDGET`, 422, P7): el exceso va en un presupuesto complementario;
  * **importes sin IVA**, como el presupuesto: `amounts_include_tax` es **obligatorio** y, si es `true`, el importe se
    divide por (100 + `invoice.default_tax_rate`) / 100 con BCMath (V2 pendiente: la unidad la elige quien carga).
* **Versiones:** registrar otra sustituye a la vigente (`superseded`, con `superseded_by_id`). Si alguna línea autoriza
  más que en la vigente, `document_ids` es obligatorio (`INSURER_AUTHORIZATION_EVIDENCE_REQUIRED`, 422): documentos del
  mismo siniestro, vigentes y sin vincular (`INSURER_AUTHORIZATION_DOCUMENT_MISMATCH`, 422). Los documentos quedan
  vinculados y ya no se dan de baja (6.24).
* **Invalidación:** reabrir o cancelar el presupuesto y cancelar la recepción (sus presupuestos) invalidan la vigente
  (`invalidated`, con fecha y motivo). Cancelar el siniestro no la toca (como las líneas de un presupuesto enviado,
  6.4). Rechazar el presupuesto tampoco: lo hace la reapertura.
* **Inmutable:** el contenido no cambia y no se borra (`INSURER_AUTHORIZATION_IMMUTABLE`, 409); solo pasa de `current`
  a `superseded` o `invalidated`.
* **Consulta:** `GET budgets/{budget}/insurer-authorizations` (todas las versiones, en orden) y `GET …/{id}` (scoped).
  El detalle del presupuesto trae `insurer_authorization` (la vigente, resumida, o `null`) solo con
  `insurer-authorizations.show`.
* **Permisos:** `insurer-authorizations.index|show` (recepcionista, jefe de taller y cajero) y `store` (recepcionista y
  jefe de taller).
* **Uso:** la OT de un presupuesto con líneas `insurer` exige la autorización vigente (6.5, M7).
* **Vigencia y motivo por línea** (SIN-03, 6.46): `valid_until` opcional y motivo (`rejection_reason`) obligatorio en las
  líneas `partial` y `not_covered` de las autorizaciones nuevas. Solo informan: no cambian lo autorizado ni bloquean la OT.

## 6.26 Excepciones internas y aceptación del dueño en siniestros

Entrega M7 de `docs/especificacion-aseguradoras.md` (decisiones B y C y decisiones del 2026-10-29; `OwnerShareService`,
`InternalExceptionService`).

* **Parte del dueño** (sin IVA, `OwnerShareService`): sus líneas más lo no autorizado de las líneas `insurer`
  (total − autorizado de la versión vigente del siniestro abierto). Sin siniestro abierto, todo es del dueño; **sin
  autorización todavía, las líneas `insurer` quedan pendientes y no se le suman**. Sin líneas `insurer`, es el subtotal
  (particular, como siempre).
* **Aceptación** (`budget_client_acceptances`, 6.4): `approve`, `reject` y la re-aceptación guardan esa parte en
  `owner_amount`, y con siniestro abierto también `insurer_authorization_id` (la vigente) y `deductible_amount` (el del
  siniestro). El Resource muestra esas dos claves solo con `claims.show`. El importe aceptado es el de la última
  aprobación o re-aceptación.
* **Re-aceptación** (`POST budgets/{budget}/client-acceptances`, permiso `budgets.approve`; `channel` obligatorio,
  `contact` y `notes` opcionales): presupuesto `approved` y su OT no cancelada (otro estado, o la OT `cancelled` →
  `BUDGET_NOT_REACCEPTABLE`, 422; recepción cerrada → `RECEPTION_CLOSED`). Con la OT completada también (corrección
  del 2026-10-29 en M8: es la salida del Ejemplo 2 cuando el reparto supera lo aceptado). Kind `re_acceptance`; el importe lo calcula
  el sistema: sin OT, por el presupuesto; con la OT, por la ejecución actual sin los extras (lo resuelto por lo usado,
  lo pendiente por lo previsto). No exige que haya subido y no cambia el estado. `GET` lista todas las respuestas
  (`budgets.show`).
* **Excepciones** (`internal_exceptions`, `POST|GET internal-exceptions`, `GET internal-exceptions/{id}`; body `type`,
  `subject_id`, `amount`, `reason` de 10 a 1000):
  * `start_without_authorization`: sobre un presupuesto `sent|approved`, sin OT, con líneas `insurer`, siniestro abierto
    y **sin** autorización vigente; sin importe (`prohibited`). La consume el alta de la OT;
  * `workshop_absorption`: sobre una OT no cancelada de un siniestro abierto con líneas `insurer`, con importe
    obligatorio (> 0). Se usa en el reparto (M8);
  * sujeto inválido → `INTERNAL_EXCEPTION_SUBJECT_INVALID` (422); otra del mismo tipo sin usar para el mismo sujeto →
    `INTERNAL_EXCEPTION_ALREADY_GRANTED` (409);
  * inmutables (`INTERNAL_EXCEPTION_IMMUTABLE`, 409): solo se registra una vez la operación que la consumió
    (`consumed_at`, `consumed_by`). `Auditable`. **Ninguna sube lo que paga la aseguradora ni lo aceptado por el dueño.**
  * Listado con filtros `type`, `subject_type` (`budget|work_order`), `subject_id` y `consumed` (booleano).
* **Advertencia de B** (`ShowWorkOrderResource.owner_amount_warning`, solo con `claims.show`): con líneas `insurer`, si
  la parte potencial del dueño (ejecución actual + extras aprobados) supera lo aceptado (última aceptación + extras
  aprobados, cantidad × precio) o el deducible del siniestro subió desde la aceptación. Trae `accepted_amount`,
  `potential_amount`, `difference`, `amount_exceeded`, `accepted_deductible`, `current_deductible`,
  `deductible_increased` y `message`; `null` si no hay nada que advertir. Informativa: no bloquea (el control es al
  confirmar el reparto, M8).
* **Advertencia de P5:** el detalle de la OT trae `has_claim` (siniestro abierto en la recepción, sin permiso) y el alta
  de un extra con siniestro abierto responde `meta.warnings` ("Este repuesto quedará a cargo del dueño…"). No cambia
  las reglas del extra (6.7).
* **Permisos:** `internal-exceptions.grant` (jefe de taller) e `internal-exceptions.index|show` (jefe de taller y
  cajero). La recepcionista no otorga ni consulta excepciones.

## 6.27 Reparto económico

Entrega M8 de `docs/especificacion-aseguradoras.md` (§4.5, §5.7, §6.2–6.3; decisiones del 2026-10-29;
`AllocationService`, `WorkOrderSaleBreakdown`).

* **Cuándo:** una OT **requiere reparto** si su presupuesto tiene líneas `insurer` y la recepción un siniestro no
  cancelado (`OwnerShareService::requiresAllocation`; `requires_allocation` en el detalle de la OT). Se reparte con la OT
  `completed` (`WORK_ORDER_NOT_ALLOCATABLE`, 422) y el siniestro abierto (`CLAIM_NOT_EDITABLE`). Una OT particular no
  tiene reparto (`ALLOCATION_NOT_REQUIRED`, 422) y se factura como siempre (R10).
* **Lo vendido por concepto** (`WorkOrderSaleBreakdown`): mano de obra, servicios y repuestos fuera de catálogo por lo
  presupuestado (salvo cancelados), repuestos de catálogo y extras por lo usado. Lo comparten la factura (sus líneas,
  sin cambios: hay un test de igualdad) y el reparto; suma la venta del cierre.
* **Modelo:** `WorkOrderAllocation` (versión por OT; `draft|confirmed|superseded`; `sale_total` de control;
  `deductible_amount`, la parte del deducible asignada a la OT tal como se informa) y sus porciones
  `WorkOrderAllocationLine` (`AllocationPortionType`: `insurer_covered|owner_responsibility|owner_uncovered|workshop_absorbed`;
  concepto, ítem del presupuesto, responsable, línea de autorización, excepción e importe sin IVA > 0; una por concepto y
  tipo). Los dos `Auditable`. Un borrador por OT (`ALLOCATION_DRAFT_EXISTS`, 409); confirmada es inmutable
  (`ALLOCATION_IMMUTABLE`, 409) salvo su sustitución.
* **Generación** (`POST work-orders/{id}/allocations`, a mano): si hay una confirmada, copia sus porciones (corrección);
  si no, propone: por ítem `insurer`, la aseguradora (su cliente empresa) recibe hasta lo autorizado en la versión
  vigente, sumando los conceptos del ítem en orden, y el resto va al dueño como `owner_uncovered`; las líneas del dueño y
  los extras, `owner_responsibility`. Sin autorización, todo al dueño (con advertencia). El deducible sugerido es el
  restante del siniestro (los borradores no lo reservan; nulo si es desconocido).
* **Edición** (`PATCH`): `lines` reemplaza todas las porciones (`source_type`, `source_id`, `portion_type`, `amount`,
  `internal_exception_id` en la absorción); responsable, ítem y línea de autorización se derivan. Concepto ajeno o tipo
  repetido → `ALLOCATION_LINE_MISMATCH` (422). También `deductible_amount` (no vacío) y `notes`. Solo en borrador
  (`ALLOCATION_NOT_EDITABLE`, 422; también para `DELETE`).
* **Vista previa:** el borrador trae `checks` (cada regla con `ok`, mensaje y `error_code`) y todas las versiones
  `summary` (por responsable: `insurer|owner|workshop`; total; deducible y `deductible_fiscal_pending`, calculado =
  deducible > 0 que no se factura: sin la modalidad neta o sin su IVA, 6.31; `deductible_uncollected`, la base del
  deducible que no se cobra por superar lo cubierto, V16; advertencias de autorización faltante o cambiada). También `concepts`: lo vendido por concepto
  (`source_type`/`source_id`, descripción, `is_extra`, `responsibility` del ítem, `coverable` = puede ir a la
  aseguradora por R4, cantidad, precio y `base_total`, lo que debe sumar por R1) y `authorized_total` de su ítem en la
  autorización vigente (por ítem: varios conceptos lo comparten; `null` en extras o sin autorización). Lo usa el editor
  del frontend (FA3).
* **Confirmación** (`POST …/{allocation}/confirm`; bloqueo siniestro → OT → reparto → excepción; el borrador y la versión
  confirmada se bloquean antes de la primera lectura sin bloqueo, SIN-05, historial 2.185), en este orden:
  deducible desconocido (`CLAIM_DEDUCTIBLE_UNKNOWN`); deducible mayor que el aceptado por el dueño
  (`CLAIM_DEDUCTIBLE_NOT_ACCEPTED`); R1 `ALLOCATION_INCOMPLETE`; R2 `ALLOCATION_TOTAL_MISMATCH` (409); R4
  `ALLOCATION_EXTRA_NOT_COVERABLE`; R3 `ALLOCATION_EXCEEDS_AUTHORIZATION` (contra la autorización vigente); R6
  `ALLOCATION_ABSORPTION_NOT_AUTHORIZED` (excepción `workshop_absorption` de esta OT, sin usar, con importe ≥ lo
  absorbido; se consume al confirmar); R5 `ALLOCATION_OWNER_AMOUNT_NOT_ACCEPTED` (lo del dueño ≤ última aceptación +
  extras aprobados, sin tolerancia; se resuelve con re-aceptación, absorción o complementario); R7
  `ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM` (deducibles confirmados del siniestro ≤ el suyo). Todos 422 salvo R2. La versión
  confirmada anterior pasa a `superseded`. Con deducible mayor a 0 se confirma igual: se factura solo con la modalidad neta en vigor y su
  IVA indicado (M10, 6.31); sin ella rige A y no se factura.
* **Efectos:** `POST work-orders/{id}/invoice` rechaza la OT que requiere reparto
  (`WORK_ORDER_REQUIRES_ALLOCATION_INVOICING`, 422; decisión del 2026-10-29: desde M8, para no facturarla entera al
  dueño antes de M9). El siniestro no se cancela con lo cubierto o el deducible en un reparto
  confirmado (`CLAIM_HAS_INSURER_ALLOCATIONS`, 422) ni su deducible baja de lo asignado (`CLAIM_DEDUCTIBLE_BELOW_ALLOCATED`, 422).
  El detalle de la OT trae `allocation` (resumen de la confirmada) con `work-order-allocations.show`.
* **Permisos:** `work-order-allocations.index|show` (recepcionista, jefe de taller y cajero) y
  `store|update|confirm|destroy` (cajero).
* **Facturación:** por responsable desde el reparto confirmado, y la corrección de un reparto facturado
  (`ALLOCATION_HAS_INVOICES`) en 6.29.

## 6.28 Notas de crédito emitidas fuera del sistema

Decisión P10 (historial 2.66 y 2.69; `CreditNoteService`). SyncTaller no emite notas de crédito: registra la emitida en
talonario u otro sistema sobre la factura que corrige.

* **Modelo:** `InvoiceCreditNote` (`number` y `stamp_number` de la nota externa, `issue_date`, `reason`, `status`
  `CreditNoteStatus`: `registered|cancelled`, totales e IVA por tasa como la factura) con una línea
  `InvoiceCreditNoteItem` por línea de factura acreditada: `amount` con IVA (guaraníes enteros) y `base_amount` sin IVA,
  proporcional a la línea (respeta el descuento) o exacta si se acredita todo lo que le queda. Los dos `Auditable`.
* **Registro** (`POST invoices/{invoice}/credit-notes`, permiso `invoice-credit-notes.store`, cajero):
  * solo factura `issued`, también particular (`INVOICE_NOT_CREDITABLE`, 422);
  * por línea y parcial: ninguna línea más de lo que le queda (`CREDIT_NOTE_EXCEEDS_LINE`); línea ajena
    (`CREDIT_NOTE_ITEM_MISMATCH`), todos 422;
  * **sobre lo cobrado** (COB-09, desde el 2026-12-22, 6.53): la nota vale hasta lo que le queda a cada línea aunque la
    factura esté cobrada; lo que supera el saldo nace como **saldo a favor** del cliente en la misma transacción y el
    pago no se toca. `CREDIT_NOTE_EXCEEDS_BALANCE` ya no existe;
  * fecha no futura ni anterior a la emisión (`CREDIT_NOTE_DATE_BEFORE_INVOICE`, 422). V18: emitirla «antes del cierre del
    ejercicio» es una recomendación de la contadora; no se valida ni se avisa (historial 2.87);
  * timbrado (`stamp_number`) **obligatorio** desde V18 (`VALIDATION_ERROR`, 422). Las notas registradas antes pueden
    tenerlo vacío: la columna sigue admitiendo nulo;
  * copia del emisor (FAC-01, historial 2.162; N-2.5): al registrarla guarda RUC y razón social del taller vigentes
    (`issuer_snapshot`). Las registradas antes no se completan: `issuer_snapshot_available: false` y figuran en el
    reporte de 6.14;
  * tipo de motivo (`reason_code`) **obligatorio** desde FAC-03 (historial 2.165; `VALIDATION_ERROR`, 422): `return`,
    `discount`, `price_error`, `service_not_rendered`, `insurer_adjustment` u `other`, además del motivo en texto. Las
    registradas antes quedan en `null`;
  * número (letras, números, guiones, barras y puntos, ≤ 30) único **por timbrado** entre las vigentes, en cualquier
    factura (`CREDIT_NOTE_DUPLICATE_NUMBER`, 409). Una nota anulada libera su número. Una nota sin timbrado (anterior a
    V18) bloquea su número para cualquier timbrado. Dos registros simultáneos los frena el índice único
    `(stamp_number, number, registered_key)`, con el mismo 409 (INT-04, historial 2.150).
* **Inmutable** (`CREDIT_NOTE_IMMUTABLE`, 409). Un registro mal cargado se anula con motivo
  (`POST …/{creditNote}/cancel`, `invoice-credit-notes.cancel`, administrador; repetir → `CREDIT_NOTE_NOT_CANCELLABLE`, 422). No se
  anula la nota de una factura cuyo reparto ya fue sustituido por otra versión (`CREDIT_NOTE_ALLOCATION_SUPERSEDED`,
  409): devolvería facturado neto a la versión vieja y la porción quedaría facturada dos veces (INT-01, historial 2.148).
* **Adjuntos** (FAC-03, historial 2.165; D-05): el PDF, el XML o la foto del documento emitido, en
  `credit_note_documents`. `POST …/{creditNote}/documents` (multipart `file` y `notes` opcional,
  `credit-note-documents.store`, administrador y cajero), `GET …/documents/{document}/download`
  (`credit-note-documents.download`, igual) y `DELETE …/documents/{document}` con `reason` obligatorio
  (`credit-note-documents.destroy`, administrador). Se validan como los documentos de siniestros (6.24): extensión y
  contenido real que coincidan (`pdf`, `xml` con su declaración `<?xml …?>`, `jpg`, `jpeg`, `png`, `webp`), hasta 10 MB,
  imágenes re-codificadas (6.36) y PDF y XML por el antivirus (6.37). Se guardan con `SecureFileStorage` (disco privado
  del taller, nombre UUID, `sha256`) y cada descarga deja un registro `downloaded` en la auditoría; sin archivo,
  `CREDIT_NOTE_DOCUMENT_FILE_MISSING` (404). La baja es lógica: deja de listarse y de descargarse, y el archivo se
  conserva. El plazo es de 5 años (N-3, respondida el 2026-12-18, historial 2.190); el borrado físico al cumplirse espera
  su diseño. Un adjunto de otra nota o dado de baja responde 404. Solo en una nota vigente y sin
  verificar (`CREDIT_NOTE_DOCUMENTS_LOCKED`, 422).
* **Verificación** (FAC-03): `POST …/{creditNote}/verify` (`invoice-credit-notes.verify`, administrador) registra que la
  nota se comparó con el documento emitido (`verified_by`, `verified_at`). Solo una nota vigente y sin verificar
  (`CREDIT_NOTE_NOT_VERIFIABLE`, 422) con al menos un adjunto vigente (`CREDIT_NOTE_DOCUMENT_REQUIRED`, 422). No se
  quita; la nota verificada se puede anular igual. Las anteriores a FAC-03 quedan sin verificar.
* **Efectos:** el saldo de la factura descuenta lo acreditado (pagos, entrega al contado, recordatorios, cuentas por
  cobrar e historial lo toman solos; donde se precarga `paid_total` se precarga `credited_total`). Estado de cobro
  `credited` ("Acreditada") si la factura queda saldada solo con notas, sin pagos; con pagos sigue `paid`. Con notas
  vigentes la factura no se anula (`INVOICE_HAS_CREDIT_NOTES`, 422); la anulación de siempre sigue igual (V19). El
  detalle de la factura agrega `payment_summary.credited_total` y `credit_notes[]`; el PDF, la lista de notas y el
  saldo; el reporte de ventas, el bloque `credit_notes` (por fecha de la nota) y `net_total` (`total` sigue siendo lo
  emitido). No hay aviso al cliente por una nota de crédito.
* **Consulta:** `GET invoices/{invoice}/credit-notes` y `GET …/{creditNote}` (scoped) con `invoices.show`. Cada nota trae
  `reason_code` (`{ value, label }` o `null`), `verified_at`, `verified_by` y sus adjuntos vigentes en `documents[]`
  (metadatos, sin ruta ni URL).
* **M9:** el facturado neto de una porción del reparto es la base de sus líneas de factura menos la acreditada.

## 6.29 Facturas por responsable

Entrega M9 de `docs/especificacion-aseguradoras.md` (§4.6, §7.1; decisiones A y F y decisiones del 2026-10-29;
`InvoiceService::generateForAllocation`, `AllocationBillingService`).

* **Datos:** `invoices.allocation_id` (versión del reparto que factura) e `invoice_items.allocation_line_id` (porción),
  nulos en el flujo particular. El **facturado neto** de una porción es la base de sus líneas en facturas vigentes menos
  la base acreditada por notas de crédito (6.28).
* **Generar** (`POST work-orders/{id}/allocations/{allocation}/invoices`, body `client_id`, permiso `invoices.store`):
  * reparto confirmado (`ALLOCATION_NOT_CONFIRMED`, 422); deducible del siniestro informado e igual a 0 (A: mayor a 0
    → `ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED`, nulo → `CLAIM_DEDUCTIBLE_UNKNOWN`, 422);
  * el cliente con porciones en ese reparto (`ALLOCATION_CLIENT_NOT_RESPONSIBLE`, 422) y algo pendiente
    (`ALLOCATION_NOTHING_TO_INVOICE`, 422); **una vigente por cliente y versión** (`WORK_ORDER_ALREADY_INVOICED`, 409):
    lo acreditado se vuelve a facturar desde una versión nueva del reparto;
  * una línea por porción con algo pendiente: el concepto entero con su cantidad y precio; una parte, con cantidad 1,
    base igual al importe y la cantidad real en la descripción (Ejemplo 5);
  * cabecera con los datos del cliente; la de la aseguradora **a crédito** con vencimiento hoy + `payment_term_days`
    (30 si no tiene), la del dueño **al contado** (editables en borrador como siempre). El taller y el deducible no se
    facturan.
* **Emitir:** con reparto, revalida que siga confirmado (`ALLOCATION_SUPERSEDED`, 409), el deducible (A) y R8 (lo
  facturado por porción ≤ la porción, `INVOICE_EXCEEDS_ALLOCATION`, 409). El PDF de la factura a la aseguradora trae el
  número de siniestro y la póliza.
* **Corregir el reparto** (P6 con P10): la versión confirmada anterior no puede tener facturas vigentes con facturado
  neto (los borradores cuentan): `ALLOCATION_HAS_INVOICES` (409) con `errors.invoices[]` (`invoice_id`, `number`,
  `customer_name`, `status`, `has_payments`, `credited_total`).
* **Entrega** (`VehicleDeliveryService`): con un siniestro abierto de deducible mayor a 0 o nulo, la recepción no se
  entrega (`DELIVERY_CLAIM_DEDUCTIBLE_PENDING`, 422; toda la recepción, también las OT sin reparto). Una OT con reparto
  necesita el confirmado con todas sus porciones (salvo las del taller) facturadas y emitidas
  (`DELIVERY_WORK_ORDER_NOT_FULLY_INVOICED`, 422); contado y crédito por factura (`DELIVERY_INVOICE_NOT_PAID` para la
  del dueño al contado; la de la aseguradora a crédito puede estar impaga). Las OT particulares, como siempre.
* **Siniestro:** con una factura vigente a la aseguradora el deducible no cambia (`CLAIM_DEDUCTIBLE_LOCKED`, 422).
* **Contrato (F):** el detalle de la OT agrega `invoices[]` (vigentes, con destinatario, condición, saldo y estado de
  cobro) e `invoices_count`, solo con `invoices.show`. **`invoice` es una clave heredada:** sigue siendo la última
  factura vigente, y el frontend nuevo usa `invoices[]`. El historial del vehículo agrega `invoices[]` en cada OT y
  `summary.by_recipient` (`owner`/`others`). Las facturas agregan `allocation_id` y `items[].allocation_line_id`; el
  listado filtra por `work_order_id`.

## 6.30 Reportes del módulo de aseguradoras

Entrega M11 de `docs/especificacion-aseguradoras.md` (decisiones del 2026-10-30; `ReportService::receivables`,
`ClaimSummaryService`). Solo lectura, sin tablas nuevas. Los avisos a la aseguradora quedaron fuera de esta entrega y
se hicieron el 2026-12-07, al reabrirse V7 (6.39).

* **Tipo de destinatario** (`InvoiceRecipientType`: `insurer|customer`): `insurer` si el cliente de la factura es el de
  una aseguradora, también dada de baja; si no, `customer`. Las filas traen `recipient_type` y `recipient_label`.
* **Cuentas por cobrar** (`GET reports/receivables`, permiso `reports.receivables`, cajero): a hoy (`as_of`), sin
  período. Facturas `issued` con saldo (`Invoice::balance()`: descuenta pagos y notas de crédito), con IVA. Vence en
  `due_date` (crédito) o en la emisión (contado), como las cuentas por pagar; vencida si es anterior a hoy.
  * `totals` y `by_recipient`: facturas, saldo, `overdue`, `not_overdue` y antigüedad por días de atraso
    (`days_1_30`, `days_31_60`, `days_61_90`, `days_over_90`);
  * `clients`: una fila por cliente con su tipo, saldo, vencido, vencimiento más antiguo y máximo de días;
  * filtros `recipient_type` y `client_id` (con el cliente, también `invoices`: número, OT, siniestro, días, cobrado,
    acreditado y saldo).

  El bloque `receivables.clients` del reporte de clientes agrega `recipient_type` y `recipient_label` (aditivo).
* **Resumen del siniestro** (`GET claims/{claim}/summary`, permiso `claims.show`): sobre todos los presupuestos y OT de
  su recepción (también complementarios). Bloques según permiso (decisión del usuario):
  * `budgets` (con `claims.show`, sin IVA): presupuestos no cancelados con lo de la aseguradora y del dueño, la
    autorización vigente de este siniestro y lo aceptado por el dueño. **Los totales suman solo los aprobados**;
  * `allocations` (con `work-order-allocations.show`, sin IVA): por OT no cancelada, el reparto confirmado de este
    siniestro por responsable (aseguradora, dueño, taller) y el deducible asignado (`deductible_fiscal_pending`);
  * `billing` (con `invoices.show`, con IVA): facturas vigentes de las OT de la recepción por destinatario (la
    aseguradora del siniestro o los demás). Los totales (`net_invoiced` = emitido − acreditado, `collected`, `balance`)
    suman solo las emitidas; los borradores se listan y se cuentan aparte;
  * `alerts`: deducible desconocido o mayor a 0 (siniestro abierto, A), OT completada que requiere reparto sin uno
    confirmado (si ve el reparto) y reparto con porciones sin facturar o emitir (si ve la facturación).

  Los bloques sin IVA y el de IVA no se mezclan.
* **Reporte de siniestros** (`GET reports/claims`, permiso `reports.claims`, cajero): una fila por siniestro con la fecha
  del siniestro en el período (por defecto, el mes en curso), filtros `insurer_id` y `status`; presupuestado a la
  aseguradora, autorizado, aceptado, repartido, facturado neto, cobrado y saldo por destinatario, y cantidad de alertas.
  Muestra todos los bloques: el permiso del reporte alcanza.
* Los dos reportes se exportan con `?format=csv|pdf` (etiquetas en `ReportExportService::LABELS`).

## 6.31 Deducible facturado: modalidad neta

Entrega M10 de `docs/especificacion-aseguradoras.md` (§6.6, Ejemplo 7; decisiones del 2026-10-30;
`AllocationBillingService`, `AllocationService`, `InvoiceService`). Migración `000071`.

* **Interruptor** (`config/insurer.php`, `INSURER_DEDUCTIBLE_NET_MODE`, **encendido por defecto** desde el 2026-11-25,
  historial 2.89): la confirmó la contadora (V21) y V16 ya está implementado. Se conserva para apagarlo sin tocar
  código. Apagado, la modalidad no se puede elegir (422 `VALIDATION_ERROR` en `deductible_billing_mode`) y rige
  la regla A aunque un siniestro la tenga cargada (`AllocationBillingService::netMode`).
* **Modalidad** (`DeductibleBillingMode`: `net_of_deductible`; nula = regla A): en la aseguradora, por defecto
  (`insurers.deductible_billing_mode`), y en el siniestro (`claims.deductible_billing_mode`), que la copia al abrirse si
  no se envía. Las dos se editan; las respuestas traen `deductible_billing_mode` (`value`/`label` o `null`) y los detalles,
  `deductible_net_mode_available` (el interruptor).
* **IVA del deducible** (V15, decisión del usuario: se indica en cada siniestro): `claims.deductible_includes_tax`
  (booleano, nulo = sin indicar). Si lo incluye, la base es importe × 100 / (100 + `invoice.default_tax_rate`) con BCMath
  (`deductibleBase`). Con la modalidad neta y deducible mayor a 0, sin indicarlo no se confirma el reparto, no se factura
  ni se entrega (`CLAIM_DEDUCTIBLE_TAX_UNDEFINED`, 422).
  La API no tiene valor por defecto; el formulario de alta del frontend arranca en «no incluye» (V15, historial 2.87).
* **Reparto:** porción nueva `owner_deductible` (del dueño, `isOwner()`). La propuesta descuenta la base del deducible
  asignado a la OT de lo cubierto por la aseguradora, concepto por concepto en orden, y la pasa al dueño sobre el mismo
  concepto (R1 y R2 no cambian; R3 queda con holgura). Reglas nuevas, en este orden al final de `checks`:
  `deductible_tax` y **R11** (las porciones `owner_deductible` suman la base del deducible de la OT, como máximo lo que
  la aseguradora cubre en ella; sin la modalidad, 0: `ALLOCATION_DEDUCTIBLE_MISMATCH`, 422).
* **Deducible mayor que lo cubierto** (V16, historial 2.89): el dueño paga hasta lo cubierto por la aseguradora en la
  OT (sus porciones más las del deducible) y lo que sobra **no se cobra** ni pasa a otra OT del siniestro (R7 sigue
  contando el deducible asignado entero). La propuesta pasa todo lo cubierto al deducible; sin porciones, la aseguradora
  no es responsable del reparto y no recibe factura (`ALLOCATION_CLIENT_NOT_RESPONSIBLE` si se intenta). El resumen del
  reparto trae `deductible_uncollected` (base que no se cobra; `0.00` si no hay). Con el tope alcanzado, un cambio del
  deducible que lo deje igual o por encima de lo cubierto no pide otra versión del reparto. Ya no existe la regla
  `deductible_covered` ni `ALLOCATION_DEDUCTIBLE_EXCEEDS_COVERED`. R5 no cuenta el deducible (lo controlan el deducible aceptado, R7
  y R11).
* **Facturas:** la de la aseguradora, solo lo cubierto ya neto; la del dueño (**la misma**, al contado, decisión del
  usuario), una línea por porción `owner_deductible`, cantidad 1, «Deducible de siniestro N.º {número}» (o el código
  `SIN-`), al 10 %. Generar y emitir revalidan R11 (`ALLOCATION_DEDUCTIBLE_MISMATCH`: el deducible o la modalidad
  cambiaron después de confirmar → otra versión del reparto).
* **Siniestro:** con una factura vigente a la aseguradora, la modalidad y el IVA del deducible no cambian, como el importe
  (`CLAIM_DEDUCTIBLE_LOCKED`, 422).
* **Entrega:** con la modalidad neta y el IVA indicado, `DELIVERY_CLAIM_DEDUCTIBLE_PENDING` deja de bloquear el deducible
  mayor a 0 y rigen las facturas (6.29). Desconocido sigue bloqueando. El resumen del siniestro (6.30) ajusta sus alertas,
  y `deductible_fiscal_pending` (reparto y resumen) es `false` con el deducible que se factura (corrección del 2026-10-30).
* **Fuera de alcance:** otras modalidades y los datos de ejemplo (decisión del usuario del 2026-11-25: sin escenario de
  la modalidad neta). El documento que respalda la modalidad (V20) se sube como documento del siniestro, con los tipos `contract` y `policy` (6.24).

## 6.32 Configuración del taller

Entrega T1 de `docs/especificacion-aseguradoras.md` (decisiones del 2026-11-01; `WorkshopSettingService`,
`AppSupportWorkshopSettings`). Sin migración: usa `system_settings`. Sirve también sin SaaS.

* **Qué se guarda:** datos del taller (`company.*`), tasa de IVA por defecto, remitente (`mail.from.*`) y los horarios de
  avisos (`notifications.reminders_at`, `invoice_due_soon_days`, `invoice_overdue_repeat_days`) y los umbrales del
  timbrado (`invoice_stamp_alert_days`, 30, e `invoice_stamp_alert_usage_percent`, de 1 a 100, 80; FAC-02, D-04). Solo lo que se cambió: lo
  demás sale del `.env` o del archivo de config.
* **Campos vacíos** (deuda #24, historial 2.112): la actividad, la dirección, la ciudad, el teléfono y el correo del taller
  en `null` (o vacíos) se guardan vacíos, como los deja el alta (`tenants:create`). El nombre, la razón social y el RUC no se
  pueden vaciar (`422 VALIDATION_ERROR`). Cualquier otro campo en `null` borra lo guardado y vuelve al valor de la
  instalación.
* **Cómo se aplica:** sobre `config()`, así que el código sigue leyendo `config()`. Lo aplica `TenantRuntime::ensureReady()`
  (preparar el taller, 6.34; desde T2, paso 3, historial 2.95) en tres caminos: al identificar el taller en cada request,
  en el middleware de cada job (`PrepareTenant`, desde T3, 2.96: un worker vive más que un cambio) y en el comando de
  recordatorios con `--due`, por cada taller (2.97). Cualquier proceso nuevo que lea estos datos fuera de esos caminos
  debe activar el taller y llamar a `ensureReady()`, que sin taller activo falla (TD10). Es un singleton: recuerda el valor original de lo que reemplazó, también entre
  talleres, y lo restaura al olvidar el taller (`RestoreWorkshopSettingsTask`, 2.96).
* **Remitente:** `ClientNotificationMail` lo pone en su `Envelope`, porque el mailer guarda el global al crearse. Un
  mailable nuevo debe hacer lo mismo.
* **API:** `GET|PATCH system-settings/workshop` con `system-settings.update` (solo administrador). `PATCH` parcial con al
  menos un campo; tasa 0, 5 o 10 (422 `VALIDATION_ERROR`). Cada cambio se audita (`SystemSetting`).
* **Tasa de IVA** (decisión del usuario): editable, con aviso. Rige para los cálculos desde que se guarda, también en
  documentos en curso (un presupuesto aprobado se factura con la tasa nueva); lo emitido no cambia. Si la tasa cambió, la
  respuesta trae `meta.warnings`. **Un documento ya calculado nunca muestra la tasa de la configuración:** la factura la
  guarda por línea y el presupuesto, que no la guarda, la deduce de sus importes (`Budget::taxRate`).
* **Hora de los recordatorios:** es la de cada taller. El comando la compara dentro de cada taller, no `routes/console.php`,
  que se evalúa en todo comando y no tiene taller activo (6.17).

## 6.33 Retenciones de IVA y renta

Entrega M12 de `docs/especificacion-aseguradoras.md` (§9, versión 4; respuestas de la contadora del 2026-11-24, V17;
historial 2.83 y 2.84; `InvoiceWithholdingService`). Migración `000072`.

* **Qué es:** la retención de IVA o de renta que un cliente (no solo una aseguradora) practica al pagar una factura a
  crédito, registrada con su comprobante. Cancela parte del saldo **sin movimiento de caja**. El tratamiento contable
  (crédito fiscal) queda fuera de SyncTaller.
* **Modelo:** `InvoiceWithholding` (`tax` `WithholdingTax`: `vat|income`; `amount` en guaraníes enteros, el del
  comprobante; `certificate_number` y `certificate_stamp_number`, número y timbrado del comprobante de la DNIT;
  `withholding_date`; `status` `WithholdingStatus`: `registered|cancelled`), `Auditable`.
* **Registro** (`POST invoices/{invoice}/withholdings`, permiso `invoice-withholdings.store`, cajero):
  * solo factura emitida **a crédito** (`INVOICE_NOT_WITHHOLDABLE`, 422; V17: no hay retención al contado);
  * hasta el saldo (`INVOICE_WITHHOLDING_EXCEEDS_BALANCE`, 422);
  * fecha no futura (422 `VALIDATION_ERROR`) ni anterior a la emisión (`INVOICE_WITHHOLDING_DATE_BEFORE_INVOICE`, 422);
  * número y timbrado obligatorios (letras, números, guiones, barras y puntos, ≤ 30);
  * el mismo comprobante e impuesto dos veces en la misma factura, no (`INVOICE_WITHHOLDING_DUPLICATE`, 409). El mismo
    comprobante sí puede ir en varias facturas (un pago de varias facturas en el mismo acto) y con IVA y renta;
  * el monto mínimo a partir del cual se retiene no se valida: se registra lo que dice el comprobante.
* **Sugerencia:** `payment_summary.vat_withholding_suggestion` en el detalle de la factura es el
  `invoice.vat_withholding_percentage` (30) del IVA de la factura, menos lo ya retenido de IVA, sin superar el saldo,
  redondeado a guaraníes (`Invoice::vatWithholdingSuggestion`); `null` si la factura no admite retenciones. Es solo una
  ayuda: para la renta no hay sugerencia.
* **Inmutable** (`INVOICE_WITHHOLDING_IMMUTABLE`, 409). Un registro mal cargado se anula con motivo
  (`POST …/{withholding}/cancel`, `invoice-withholdings.cancel`, administrador; repetir → `INVOICE_WITHHOLDING_NOT_CANCELLABLE`, 422). La retención de un lote de pago se anula con el lote (`WITHHOLDING_IN_BATCH`, 409; 6.50).
* **Efectos:** el saldo de la factura descuenta lo retenido (pagos, nota de crédito hasta el saldo, recordatorios,
  cuentas por cobrar, historial y resumen del siniestro lo toman solos; donde se precarga `credited_total` se precarga
  `withheld_total`). Estado de cobro: una retención cuenta como un pago (`partial` con saldo, `paid` sin saldo);
  `credited` solo si no hay pagos ni retenciones. Con retenciones vigentes la factura no se anula
  (`INVOICE_HAS_WITHHOLDINGS`, 422). El resumen de caja (`payments/summary`) y lo cobrado del reporte de ventas no las
  suman.
* **Contrato:** el detalle de la factura agrega `payment_summary.withheld_total`, `payment_summary.vat_withholding_suggestion`
  y `withholdings[]`; el reporte de ventas, el bloque `withholdings` (cantidad, total, IVA y renta, por fecha de la
  retención); cuentas por cobrar con `client_id`, `invoices[].withheld_total`; el resumen del siniestro,
  `invoices[].withheld_total` y `withheld` por destinatario y en los totales. El PDF de la factura lista las retenciones
  y el saldo; el recibo, las retenciones de la factura.
* **Consulta:** `GET invoices/{invoice}/withholdings` y `GET …/{withholding}` (scoped) con `invoices.show`.
* **Datos de ejemplo** (`WithholdingSeeder`): la factura de la aseguradora de C05 con su retención de IVA y una de renta
  anulada.

## 6.34 Identificación del taller

Entregas T2, pasos 2 y 3, T3, pasos 4 y 5, T4 y T5, de `docs/especificacion-aseguradoras.md` (§3.2, §3.3, §3.5,
§3.7, §3.8 y §3.9; historial 2.80, 2.93, 2.95, 2.96, 2.97, 2.98, 2.101, 2.102, 2.103, 2.104 y 2.105; middleware `IdentifyTenant`, `TenantRuntime` y el middleware de jobs
`PrepareTenant`).
Usa la tabla `tenants` de la base central (paso 1, 2.90); la cola y la cache, también en la central, se crean con la
migración central `2026_11_26_000001` (2.96). Las bases de taller no tienen esas tablas: las quita la migración de taller
`000074` (T5, paso 2, 2.102), que se niega a correr sobre la base central.

* **Por el host:** todo request a `api/*`, también `POST /login` y `GET /branding`, busca su taller en `tenants.domain` con
  el host del request (en minúsculas y sin puerto) antes de autenticar. No hay cabecera `X-Tenant` (TD8). Quedan fuera
  `/up` y las rutas web.
* **Orden:** buscar el taller; revisar su estado y su mantenimiento sin tocar su base; activarlo y prepararlo
  (`TenantRuntime::ensureReady()`, historial 2.95): comprobar que su base responde y aplicar su configuración (6.32). Un taller suspendido y en
  mantenimiento responde como suspendido.
* **Errores:**

  | Caso | HTTP | `error_code` | Mensaje |
  |---|---|---|---|
  | Ningún taller con ese host, uno en alta (`provisioning`) o uno dado de baja (`cancelled`, TD11) | 404 | `TENANT_NOT_FOUND` | No se encontró el taller. |
  | Taller suspendido | 403 | `TENANT_SUSPENDED` | El taller está suspendido. |
  | Taller en mantenimiento (`tenants.maintenance`) | 503 | `TENANT_MAINTENANCE` | El taller está en mantenimiento. Intente más tarde. |
  | La base del taller no responde o no se puede leer su configuración | 503 | `TENANT_UNAVAILABLE` | El servicio del taller no está disponible. |

  El detalle de una base que no responde o de una configuración ilegible va al log, con el id del taller, y nunca a la
  respuesta. En los dos casos el taller no queda activo.
* **Con el taller activo**, la conexión por defecto es la del taller (`tenant`): modelos, reglas `exists`/`unique` y SQL
  crudo ven solo sus datos. Un token de otro taller no existe en este (401 `UNAUTHENTICATED`) y un id de otro taller
  responde 404.
* **Límite de intentos del login** (C5; historial 2.117; `LoginThrottleService`): por taller, se cuentan solo los
  intentos fallidos de `POST /login`, con dos límites en una ventana de 60 segundos: 5 por correo (sin distinguir
  mayúsculas) e IP, y 20 por IP con cualquier correo. Al llegar a uno, el login responde `429 TOO_MANY_REQUESTS` con
  «Demasiados intentos de inicio de sesión. Intente de nuevo en N segundos.» y la cabecera `Retry-After`, sin probar la
  contraseña (tampoco entra la correcta) hasta que vence la ventana. Un login correcto borra el contador de su correo e
  IP. Las claves llevan el id del taller: bloquear un correo en un taller no lo bloquea en otro. No hay límite por correo
  solo, para que nadie pueda bloquear una cuenta ajena desde otra IP. Los valores salen de `config/auth.php`
  (`LOGIN_MAX_ATTEMPTS`, `LOGIN_MAX_ATTEMPTS_PER_IP`, `LOGIN_DECAY_SECONDS`) y cada bloqueo queda en el log
  (`Login bloqueado por intentos.`). En producción, Nginx corta antes de PHP más de 10 pedidos por minuto por IP a
  `/api/login` (ráfaga de 10), con el mismo `error_code`.
* **Jobs** (desde T3, paso 4; historial 2.96): todo job es del taller. Lleva el id del taller activo al despacharlo y el
  worker lo activa antes de correrlo; despacharlo sin taller activo falla en ese momento. La cola, sus fallidos y la cache
  están en la base central, para todos los talleres. Antes de `handle`, el middleware `PrepareTenant`:
  * taller en mantenimiento, o base que no responde o configuración ilegible → libera el job con espera (30 s, 2, 5 y
    15 min) durante 6 horas desde el despacho; después queda en `failed_jobs` de la central;
  * taller suspendido o dado de baja → descarta el job (un aviso queda `failed` con el motivo, 6.17).
* **Consola y scheduler** (desde T3, paso 5; historial 2.97): `notifications:send-reminders` recorre los talleres y les
  despacha un job a cada uno; con `--due` activa y prepara cada taller para leer su hora (6.17). El scheduler no filtra
  ni consulta nada sin taller activo.
* **Fallo cerrado** (TD10): en producción `DB_DATABASE` va vacío, así que sin taller activo una consulta a la conexión
  por defecto falla. `TenantRuntime::ensureReady()` sin taller activo lanza una excepción. El `.env` de desarrollo
  conserva su base para `migrate`, `db:seed` y `tinker` (decisión del usuario, 2.97).
* **Archivos** (desde T4; historial 2.98; `App\Multitenancy\TenantStorage`): los discos `public` y `tenant_private` toman
  la raíz del taller activo (`storage/app/public/tenants/{id}` y `storage/app/tenants/{id}/private`) y se vuelven a
  resolver en cada cambio de taller. Las rutas guardadas en la base son relativas al disco. Sin taller activo, usarlos
  lanza una excepción (fallo cerrado). La URL pública lleva el host del taller con el esquema y el puerto de `APP_URL`
  (`{esquema}://{dominio}:{puerto}/storage/tenants/{id}/…`).
* **Registro:** `php artisan tenants:register {name} {domain} {database}` crea la fila del taller (activo, sin
  mantenimiento). El dominio es solo el host; dominio y base son únicos. No crea ni migra la base: es el camino de una
  instalación que ya la tiene.
* **Alta** (T5, paso 3; historial 2.103; `App\Console\Commands\CreateTenant`): `php artisan tenants:create {name} {domain}
  {database}` con `--admin-email`, `--admin-username`, `--admin-first-name`, `--admin-last-name`, `--company-name`,
  `--company-legal-name` y `--company-tax-id`, todos obligatorios. Registra el taller en `provisioning`, crea su base
  (MySQL: solo `[a-z0-9_]`, hasta 64; SQLite: una ruta `.sqlite`), la migra, siembra roles y permisos, crea el
  administrador inicial con una contraseña aleatoria que se muestra una sola vez, guarda en `system_settings` el nombre
  comercial, la razón social y el RUC, y vacíos los demás datos de la empresa, comprueba el taller y lo pasa a `active`.
  El dominio tiene que ser `{subdominio}.{TENANT_BASE_DOMAIN}` (`multitenancy.base_domain`), de un solo nivel: el
  subdominio, con letras minúsculas, números y guiones, sin guion en los bordes, hasta 63 caracteres y fuera de
  `multitenancy.reserved_subdomains` (`www`, `api`, `admin` y otros). Sin dominio del sistema configurado, el alta se
  rechaza; un alta en `provisioning` se retoma con su dominio aunque no cumpla la regla (deuda #28, historial 2.110).
  `tenants:register` no aplica esta regla. Nunca se hace sobre una base con tablas, salvo la del mismo taller en alta. Mientras está en `provisioning` el taller
  responde `404 TENANT_NOT_FOUND` y no se migra ni recibe recordatorios. Si falla, queda en `provisioning` con el error en
  `tenants.provisioning_error` y en el log; se retoma con el mismo dominio y la misma base (el administrador ya creado
  conserva su contraseña) o se descarta con `php artisan tenants:discard {id} [--force]`, que borra la base y la fila
  solo de un taller en `provisioning` y nunca la base central ni la de la conexión por defecto. Los dos comandos toman
  el lock `tenants:provision:{dominio}` en la cache de la central.
* **Suspensión, reactivación y baja** (T5, paso 4; historial 2.94 y 2.104; `AppMultitenancyTenantStatusTransition`):

  | Comando | Desde | Hacia |
  |---|---|---|
  | `php artisan tenants:suspend {id}` | `active` | `suspended` |
  | `php artisan tenants:reactivate {id}` | `suspended` | `active` |
  | `php artisan tenants:cancel {id} [--force]` | `active` o `suspended` | `cancelled`, con la fecha en `tenants.cancelled_at` |

  Cada comando relee el estado con la fila bloqueada en la central; desde otro estado, o con un id desconocido, no cambia
  nada y termina con código 1. El cambio queda en el log (`Cambió el estado del taller.` con su `tenant_id`). No tocan el
  mantenimiento, los tokens ni los datos: al reactivar, las sesiones vuelven a funcionar. La suspensión es un bloqueo total
  (`403 TENANT_SUSPENDED` en todas las rutas, también el login y el branding). La baja es final: ningún comando la revierte,
  el taller responde `404 TENANT_NOT_FOUND`, no se migra ni recibe recordatorios y su base se conserva 5 años desde
  `cancelled_at` (su borrado y la exportación asistida son procedimientos operativos, en `docs/produccion.md`). `tenants:cancel` pide
  confirmación salvo con `--force`. El frontend muestra la pantalla de taller suspendido ante cualquier
  `TENANT_SUSPENDED`, sin borrar el token.
* **Restauración** (T5, paso 5; historial 2.105; `App\Console\Commands\RestoreTenant`):
  `php artisan tenants:restore {id} {database} [--force]` pasa un taller activo, suspendido o dado de baja a una base
  restaurada con otro nombre, importada antes según el runbook. No cambia su estado. Rechaza, sin cambiar nada y con
  código 1: un taller en `provisioning` o con la base borrada (`tenants.database_deleted_at`, migración central
  `2026_11_26_000005`), la misma base, la central o la de la conexión por defecto, la de otro taller y una base que no
  existe o está vacía. Si la base actual responde y tiene RUC (`company.tax_id`), el de la restaurada tiene que coincidir.
  Pide confirmación salvo con `--force` (con un taller activo, advierte que se pierde lo guardado después del backup),
  aplica las migraciones que le falten, la prepara con `TenantRuntime::ensureReady()` y exige un usuario `administrador`;
  si algo falla, el puntero no cambia. El cambio toma el lock de `tenants:migrate`, relee la fila bloqueada, borra la
  cache de permisos del taller y queda en el log (`Cambió la base del taller.`). La base anterior no se toca.
* **Migraciones por taller** (T5, paso 1; historial 2.101; `App\Console\Commands\MigrateTenants`):
  `php artisan tenants:migrate [--tenant=*] [--failed]` aplica las migraciones pendientes de `database/migrations` en la
  base de cada taller activo o suspendido, con o sin mantenimiento. Por taller toma un lock en la cache de la central, y
  si ya está tomado lo informa como en curso y no toca esa base. Una base que falta o no responde es una falla: el comando
  no la crea. Mientras migra, el taller sigue atendiendo. Cada corrida queda en `tenant_migration_runs` de la central
  (migración `2026_11_26_000002`). El taller que falla queda en mantenimiento (`503 TENANT_MAINTENANCE`), los demás siguen
  y el comando termina con código 1. `--failed` repite los talleres cuya última corrida falló; cuando una corrida sale bien
  después de una fallida, se quita el mantenimiento que esa puso, pero nunca uno puesto a mano.
* **Siembra de ejemplo** (deuda #23; historial 2.100; `Database\Seeders\SeedingTenant`): `DatabaseSeeder` corre en el
  taller activo. Sin taller activo (`migrate --seed`, `db:seed`), activa el registrado con la base que se siembra (la de la
  conexión por defecto; en SQLite se compara la ruta resuelta) y lo olvida al terminar, también si la siembra falla. Sin
  ese taller, o sin la base central migrada, no siembra nada y el mensaje indica el comando que falta.

## 6.35 Catálogo inicial y datos de ejemplo

Fase B (historial 2.116; `Database\Seeders\CatalogSeeder`, `DemoSeeder` y `App\Console\Commands\SeedTenants`). Usa la
tabla `catalog_seeds` del taller (migración `000075`) y la columna `tenants.is_demo` de la central (migración central
`2026_12_02_000001`). Solo comandos de consola: sin rutas, permisos ni `error_code`.

* **Catálogo inicial:** categorías de servicio, marcas y modelos, servicios con su precio de referencia, plantillas de
  diagnóstico, planes de mantenimiento, ítems del checklist con sus categorías y categorías de repuestos. Los datos están
  en `backend/database/data/catalog`, cada ítem con una clave estable. Es un punto de partida: el taller lo edita como
  cualquier dato propio.
* **Solo agrega:** sembrar el catálogo crea únicamente las claves que el taller todavía no recibió y nunca modifica ni
  borra un registro. Una clave ya sembrada no vuelve aunque el taller haya renombrado, desactivado o borrado su registro.
  Si el taller ya tiene un registro con el mismo nombre, lo adopta tal como está. Un ítem cuyo padre el taller borró (el
  modelo de una marca borrada, por ejemplo) no se siembra y queda pendiente.
* **Alta:** `tenants:create` siembra el catálogo completo después de roles y permisos. Un alta retomada no lo duplica.
* **Resincronización:** `php artisan tenants:seed --catalog [--tenant=*]` lleva a los talleres lo que se haya agregado a
  los datos. Sin `--tenant`, los activos y suspendidos. Un taller que falla no frena a los demás (código 1, detalle en el
  log: `Falló la siembra del taller.`).
* **Demo:** usuarios de cada rol, mecánicos, proveedores, repuestos y stock, compras, clientes, aseguradoras, vehículos,
  el flujo por escenarios, un timbrado ficticio, facturas, cobros y avisos. Nunca en un taller comercial: en producción
  solo se carga en un taller creado con `tenants:create --demo` (`tenants.is_demo`), y `tenants:seed --demo` exige
  `--tenant` y un taller demo en cualquier entorno. Un taller demo no pasa a comercial; un alta retomada con otro tipo se
  rechaza.
* **Usuarios y avisos de la demo:** sus usuarios nuevos reciben una contraseña aleatoria que el comando muestra una vez.
  En producción la demo se siembra sin cola ni correo reales: sus avisos no salen.
* **Desarrollo:** `DatabaseSeeder` (`migrate --seed`, `db:seed`) siembra roles, catálogo y demo, como antes.

## 6.36 Imágenes subidas

C1 de la Fase C (historial 2.118; `App\Support\ImageSanitizer` y el trait `SanitizesImages` de los Form Requests). Primera
parte de la deuda #16: los PDF pasan por el antivirus (6.37).

* **Toda imagen subida se re-codifica** antes de guardarse: fotos de recepción y de diagnóstico (alta y reemplazo), firma
  de la entrega, imágenes de documentos de siniestros, logo y favicon. Se guardan solo los píxeles: se descartan el EXIF
  (con el GPS de las fotos de celular), los comentarios y cualquier contenido escondido detrás de una imagen válida.
* **Qué se acepta:** JPEG, PNG o WEBP de verdad, según el contenido y no la extensión (el favicon, solo PNG; el logo, PNG
  o JPG), de hasta 25 megapíxeles. El tamaño en megapíxeles se mira antes de decodificar.
* **Orientación:** un JPEG con `Orientation` en el EXIF se guarda girado como corresponde.
* **Tamaño:** las fotos de recepción y de diagnóstico se achican a 2560 px de lado (una más chica no se agranda). La
  firma, el logo, el favicon y las imágenes de los documentos conservan su resolución.
* **Formato:** el mismo que se subió: JPEG y WEBP con calidad 85, PNG con su transparencia.
* **Errores:** una imagen que no es del tipo aceptado, que supera los megapíxeles o que no se puede decodificar responde
  `422 VALIDATION_ERROR` en su campo, con el motivo, sin guardar nada. Mensajes: «El archivo no es una imagen JPG, PNG o
  WEBP válida.» (o los tipos del campo), «La imagen es demasiado grande: hasta 25 megapíxeles.» y «La imagen está dañada
  o incompleta y no se puede leer.».
* **Documentos de siniestros:** `size` y `sha256` son los del archivo guardado (el que se descarga), no los del subido.
* **Una subida de imagen nueva** usa `SanitizesImages` en su Form Request y guarda el archivo de `validated()`, nunca el
  de `$request->file()`.

## 6.37 Antivirus de los archivos subidos

C2 de la Fase C (historial 2.119; `App\Support\Antivirus` y el trait `ScansForViruses` de los Form Requests). Cierra la
deuda #16 junto con la re-codificación de imágenes (6.36).

* **Qué se analiza:** todo archivo subido que no es imagen. Hoy, solo el PDF de un documento de siniestro (6.24). Las
  imágenes no se analizan: se re-codifican (6.36) y de ellas quedan solo los píxeles.
* **Cuándo:** al validar el request, después de todas sus reglas y antes de tocar la base o el disco. Un request que ya
  tiene algún error de validación no llega al antivirus.
* **Cómo:** `clamd` (ClamAV) por su socket (`CLAMAV_SOCKET`), con el comando INSTREAM. Tiempos: 2 s para conectar y 30 s
  para la respuesta (`config/antivirus.php`).
* **Archivo infectado:** `422 VALIDATION_ERROR` en su campo, con «El archivo no se aceptó: el antivirus detectó
  contenido malicioso.», sin guardar nada. El log registra un aviso con la firma detectada, el taller, el usuario y el
  nombre del archivo.
* **Antivirus sin respuesta** (sin conexión, tiempo agotado, error de clamd o respuesta desconocida): la subida se
  rechaza con `503 ANTIVIRUS_UNAVAILABLE` y «No se pudo analizar el archivo. Intente de nuevo en unos minutos.» (cierre
  seguro). El motivo técnico va al log como error, nunca a la respuesta.
* **Sin antivirus en desarrollo:** `ANTIVIRUS_DRIVER=none` deja pasar los archivos sin analizar, con un aviso en el log.
  Solo fuera de producción: con `APP_ENV=production`, `none` responde `503 ANTIVIRUS_UNAVAILABLE`. Cualquier otro valor
  usa `clamd`.
* **Archivos anteriores a C2:** no se analizan.
* **Una subida nueva que acepte archivos que no son imagen** usa `ScansForViruses` en su Form Request.

## 6.38 Monitoreo

C3 de la Fase C (historial 2.120; `App\Support\Monitoring` y `config/monitoring.php`).

* **Alertas por correo:** toda línea del log de nivel `error` o más grave manda un correo a `ALERT_MAIL_TO` (canal
  `alerts`, siempre dentro del `stack`). Sin destinatarios no se manda nada. Incluye los 500, los fallos de los comandos
  (respaldo, migración, alta, restauración), la base de un taller que no responde, el antivirus sin respuesta y los
  jobs que fallan.
* **Contenido:** mensaje, nivel, fecha, entorno, cuántas veces ocurrió desde el aviso anterior, origen (método, host y
  ruta del pedido, sin el query, o el comando), el contexto del log (taller, usuario) y la excepción con 10 pasos de la
  traza, sin argumentos. Nada del cuerpo, del query ni de las cabeceras del pedido.
* **Frecuencia:** el mismo error (mismo mensaje y, si hay excepción, misma clase, archivo y línea) manda a lo sumo un
  correo por hora (`ALERT_THROTTLE_SECONDS`), y entre todos los errores, 20 por hora (`ALERT_MAX_PER_HOUR`). Los callados
  se cuentan y salen en el próximo correo de ese error. El conteo va en `storage/framework/monitoring/alerts.json`, no
  en la cache.
* **Envío:** en el momento, sin la cola (la cola está en la base central). Si falla, queda un aviso (`warning`) en el
  log, que no dispara otro correo.
* **Errores de negocio:** una `AppException` con estado menor a 500 (422, 409, 404, 403…) no se informa: no va al log
  como error ni manda alerta. Las de 500 o más (`ANTIVIRUS_UNAVAILABLE`, `TENANT_UNAVAILABLE`, `TENANT_MAINTENANCE`) sí.
* **`/up`:** responde 500 (`{"status":"down"}`) si la base central no responde, si el antivirus no responde (con
  `ANTIVIRUS_DRIVER=clamd`, comando PING; con `none` en producción, siempre) o si el disco de `storage` supera
  `HEALTH_DISK_MAX_USED_PERCENT` (90 %). La respuesta no dice qué falló: el motivo se informa y llega por correo.
* **Latidos** para el servicio externo (Better Stack): el scheduler cada minuto (`HEARTBEAT_SCHEDULER_URL`) y el
  respaldo diario al terminar (`HEARTBEAT_BACKUP_URL`; si falla, la misma URL más `/fail`). Sin URL no se manda nada.
  Si el latido falla, se informa y la tarea sigue.

## 6.39 Avisos de cobro a la aseguradora

Entrega M11 de `docs/especificacion-aseguradoras.md`, al reabrir V7 (decisiones del usuario del 2026-12-07, historial
2.136; `ClientNotificationService`, `NotificationReminderService`, `Insurer::billingRecipient()`).

* **Avisos** (`ClientNotificationType`, solo email): `insurer_invoice_due_soon` (factura por vencer) e
  `insurer_invoice_overdue` (factura vencida). Para las facturas `issued` a crédito con saldo cuyo cliente es el de una
  aseguradora vigente (no eliminada), con los mismos plazos que los de cliente (6.17): uno hasta 3 días antes del
  vencimiento y, vencida, uno cada 7 días. Los registra la tarea diaria en lugar de los de cliente; no se repiten
  (`dedupe_key` propia del tipo). Se registran en `client_notifications`, a nombre del cliente de la aseguradora, y se
  consultan y reenvían como los demás.
* **Activación** (`insurers.notify_invoice_due_soon`, `insurers.notify_invoice_overdue`): una casilla por tipo, apagadas
  al crear la aseguradora (también las existentes antes de M11). Se cambian con `PATCH insurers/{id}` (permiso
  `insurers.update`) y las devuelve `ShowInsurerResource`. La casilla `clients.notifications_enabled` de su cliente no
  interviene.
* **Destinatario** (`billing_recipient` en `ShowInsurerResource`: `name`, `email`, `source` `contact|client`): el
  contacto de rol Facturación con email, el principal primero y después por nombre; si no hay, el email del cliente
  empresa. Se toma al registrar el aviso y queda en `recipient`.
* **Omitidos** (`skipped`, con el motivo; sin envío): aseguradora eliminada ("La aseguradora fue eliminada."), inactiva
  ("La aseguradora está inactiva."), aviso apagado ("La aseguradora no tiene activado este aviso.") o sin email de
  facturación ("La aseguradora no tiene email de facturación."; defensivo: el cliente empresa siempre tiene email, D8).
  Un aviso omitido no se vuelve a registrar en el mismo período aunque después se active la casilla: lo cubre el
  siguiente período o un reenvío.
* **Contenido:** saludo "Estimados, {razón social}", número de factura, vencimiento y saldo. Si la factura sale del
  reparto de un siniestro (M9), también el número del siniestro (o su código `SIN-` si no lo tiene), la póliza, el
  vehículo y el asegurado; el asunto agrega el siniestro. Sin el PDF de la factura.
* **Reenvío:** con la aseguradora eliminada o inactiva, o el aviso apagado → `INSURER_NOTIFICATIONS_DISABLED` (422, con
  el motivo); sin email de facturación → `CLIENT_WITHOUT_EMAIL` (422). Va al destinatario actual.
* **Avisos de cliente:** el cliente de una aseguradora vigente no los recibe (6.17). Eliminada la aseguradora, vuelve a
  recibirlos según su casilla. Una factura a nombre de la aseguradora nunca genera un aviso al dueño del vehículo.
* **Ficha del cliente:** `ShowClientResource` trae `insurer` (`id`, `code`) de su aseguradora vigente, o `null`.

## 6.40 Autorización adicional de operaciones sensibles

Tarea SEG-04 de la línea FCS (D-15 y diseño aprobados por el usuario el 2026-12-14, historial 2.156;
[`diseno-seg-04.md`](diseno-seg-04.md); `OperationPolicyService`, `OperationApprovalService`).

* **Catálogo** (`SensitiveOperation`): `invoice_cancel`, `payment_cancel`, `credit_note_cancel` y
  `withholding_cancel` se configuran desde esta entrega, y `cash_session_difference` (cierre de caja con diferencia,
  6.41) desde COB-04 y `settlement_difference` (acreditar un cobro con diferencia, 6.49) desde CON-02a y `payment_batch_cancel` (anular un lote de pago, 6.50; aprueba `payment-batches.approve-cancel`) desde CON-03, y
  `client_refund` (devolver dinero de un saldo a favor; monto = lo devuelto, fecha = la de la devolución; aprueba
  `client-refunds.approve`) y `client_credit_cancel` ("Dar de baja un saldo a favor"; monto = lo disponible, fecha = la
  del saldo; aprueba `client-credits.approve-cancel`) desde COB-07 (6.53). Desde entonces se configura todo el catálogo:
  `OPERATION_NOT_AVAILABLE` (422) queda para una operación futura que todavía no exista.
* **Política por operación y por taller** (`operation_policies`; `GET operation-policies`, `PATCH
  operation-policies/{operation}`, permisos `operation-policies.index|update`, solo administrador): `mode` `none` (por
  defecto, también sin fila) o `second_user`; `min_amount` (guaraníes enteros, opcional) y `min_age_days` (opcional). PATCH
  parcial; un umbral en `null` se borra. Operación desconocida → 404.
* **Protección:** activar `second_user` exige al menos dos usuarios sin baja que puedan aprobar esa operación (el
  administrador, que tiene todos los permisos, y quien tenga el permiso de aprobación por rol o directo); si no →
  `OPERATION_POLICY_NO_APPROVER` (422).
* **Cuándo se pide aprobación:** con `second_user` y sin umbrales, siempre; con umbrales, si el documento alcanza **alguno**
  (monto ≥ `min_amount` o antigüedad en días ≥ `min_age_days`). Monto: total de la factura o de la nota de crédito, importe
  del pago o de la retención. Fecha: emisión, fecha de pago o fecha de la retención. Una factura solo se anula en su mes
  de emisión (6.28), así que su antigüedad no pasa de 30 días.
* **Pedir** (`POST …/cancel` de factura, pago, nota de crédito y retención, con el mismo cuerpo): primero se comprueban
  las reglas del documento (sus errores de siempre). Con `none` o sin alcanzar un umbral, se anula como antes (`200`).
  Si hace falta aprobación, el documento no cambia y responde `202` con la solicitud (`operation_approvals`: motivo, tipo
  de motivo, monto y fecha del documento). Con una solicitud pendiente para el documento, cualquier nuevo pedido →
  `OPERATION_APPROVAL_PENDING` (409), sea cual sea la política. Sin otro usuario que pueda aprobar (por ejemplo, después
  de dar de baja a un administrador) → `OPERATION_APPROVAL_NO_APPROVER` (409): la anulación nunca se ejecuta sin
  aprobación.
* **Decidir** (`GET operation-approvals` con `status` —por defecto `pending`, `all` para todas—, `operation`,
  `requested_by` y fechas; `GET operation-approvals/{id}`; permisos `operation-approvals.index|show`):
  `POST …/approve` y `POST …/reject` (con `notes` obligatoria, 3 a 1000 caracteres) exigen el permiso de aprobación de
  la operación (`invoices.approve-cancel`, `payments.approve-cancel`, `invoice-credit-notes.approve-cancel`,
  `invoice-withholdings.approve-cancel`, `cash-sessions.approve-difference`, `payment-settlements.approve-difference`; sin él → `FORBIDDEN`, 403). Nadie decide su propia solicitud →
  `OPERATION_APPROVAL_SELF` (403). Aprobar ejecuta la anulación con el motivo del solicitante y vuelve a comprobar las
  reglas del documento: si ya no se puede anular, responde el error del documento y la solicitud sigue pendiente. La
  traza del documento (`cancelled_by`, motivo) queda a nombre del solicitante, con la fecha de la aprobación; la
  solicitud guarda quién decidió y cuándo.
* **Retirar** (`POST …/withdraw`): solo el solicitante (otro → `FORBIDDEN`, 403). Una solicitud aprobada, rechazada o
  retirada no se vuelve a decidir ni a retirar → `OPERATION_APPROVAL_NOT_PENDING` (409). Las solicitudes no vencen;
  volver una operación a `none` no retira las pendientes.
* **Documento:** `ShowInvoiceResource`, `ShowPaymentResource`, `InvoiceCreditNoteResource` e
  `InvoiceWithholdingResource` traen `pending_approval` (`id`, `requested_by`, `requested_at`) o `null`.
* **Avisos de la bandeja interna:** `operation_approval_requested` a los usuarios que pueden aprobar, menos el
  solicitante, y `operation_approval_decided` al solicitante. Van por permiso, no por rol.

## 6.41 Caja por puesto

Tareas COB-01 a COB-04 de la línea FCS, Fase 2A ([`diseno-cob-caja.md`](diseno-cob-caja.md), aprobado por el usuario el
2026-12-16; decisiones D-07a a D-07d y D-16, historial 2.169). Implementado: COB-01 (historial 2.170) y COB-02 a COB-04,
juntas (historial 2.171; `CashSessionService`).

* **Cajas** (`cash_registers`, `CashRegisterService`): nombre (obligatorio, hasta 80 caracteres, único), estado
  (`is_active`, activa por defecto) y usuarios autorizados (`user_ids`, lista de usuarios existentes sin repetir). En la
  edición, `user_ids` reemplaza la lista entera; sin él, la lista no cambia. Los cambios de autorizados quedan en la
  auditoría de la caja (`cash_register`, evento `updated`, con los usuarios antes y después).
* **Operar exige las dos cosas:** el permiso del rol y figurar entre los usuarios autorizados de la caja, también para el
  administrador (matriz de permisos, "Fase 2A"). Sin figurar → `CASH_REGISTER_NOT_AUTHORIZED` (403), aunque tenga el
  permiso.
* **Permisos:** `cash-registers.index` y `.show` (administrador y cajero); `cash-registers.store`, `.update` y `.destroy`
  (solo administrador). Migración `000090` para los talleres existentes. Sesiones: `cash-sessions.index`, `.show`,
  `.open`, `.close` y `cash-movements.store` (administrador y cajero); `cash-movements.cancel` y
  `cash-sessions.approve-difference` (solo administrador). Migración `000094`.
* **Baja:** una caja con sesiones no se elimina (`CASH_REGISTER_IN_USE`, 409): se desactiva. Con una sesión sin cerrar no
  se desactiva (`CASH_REGISTER_HAS_OPEN_SESSION`, 409). `GET cash-registers` trae `current_session` (`id`, `status`,
  `opened_at`, `opened_by`) o `null`.

**Sesiones (COB-02)** (`cash_sessions`; `GET cash-sessions` con `cash_register_id`, `status`, `user_id` —abrió o
cerró— y fechas de apertura; `GET cash-sessions/{id}` con el resumen; `POST cash-sessions`):

* **Apertura:** caja activa (si no, `CASH_REGISTER_INACTIVE`, 422) en la que el usuario está autorizado, con el fondo
  inicial en guaraníes enteros (`opening_amount`, libre; la pantalla sugiere lo contado en el último cierre de esa caja,
  P-3).
* **Una sola sesión sin cerrar por caja** → `CASH_SESSION_ALREADY_OPEN` (409). Lo garantiza además la base: la columna
  `open_register_id` (única) vale el id de la caja mientras la sesión no está cerrada y `null` al cerrarla.
* La sesión es de la caja, no de la persona: la opera cualquier autorizado mientras está abierta. Quién abre y quién
  cierra quedan registrados; cada operación guarda su `created_by`.
* **Estados:** `open` → `closing` (cierre con diferencia pendiente de aprobación) → `closed`. En `closing` no entran
  operaciones ni anulaciones (`CASH_SESSION_NOT_OPEN`, 409). Una sesión cerrada no cambia ni se reabre, y ninguna sesión
  se elimina.
* `GET cash-sessions/current` (sin permiso propio): las sesiones abiertas de las cajas activas en las que el usuario
  está autorizado, y `meta.session_required` (el ajuste de D-07a), para el selector de caja.

**Operaciones (COB-03)**:

* **Qué sesión toma un cobro o un pago a proveedor** (`cash_session_id` opcional en `POST invoices/{id}/payments` y
  `POST purchases/{id}/payments`): con una sesión disponible, esa; con varias y sin `cash_session_id` →
  `CASH_SESSION_AMBIGUOUS` (422). Un `cash_session_id` que no está abierto → `CASH_SESSION_NOT_OPEN` (409); de una caja
  no autorizada → `CASH_REGISTER_NOT_AUTHORIZED` (403); de una caja inactiva → `CASH_REGISTER_INACTIVE` (422). Los otros
  medios también se vinculan a la sesión, para el resumen por medio.
* **Sin sesión disponible (D-07a):** con el ajuste `cash_session_required` apagado (por defecto) la operación queda fuera
  de caja (`cash_session_id` nulo), como antes. Encendido (`PATCH system-settings/workshop`), un cobro o pago en efectivo
  → `CASH_SESSION_REQUIRED` (422); los otros medios nunca exigen sesión. El mismo ajuste vale para cobros y pagos (P-5).
* La sesión se toma por el momento del registro, no por `payment_date`: un cobro en efectivo con fecha pasada entra en
  la sesión abierta (P-8).
* Retenciones y notas de crédito no van a caja.
* **Movimientos manuales** (`cash_movements`; `GET|POST cash-sessions/{id}/movements`, `POST cash-movements/{id}/cancel`):
  ingreso, egreso o retiro, con monto (guaraníes enteros) y descripción (3 a 255 caracteres). Solo con la sesión abierta
  (`CASH_SESSION_NOT_OPEN`, 409). Inmutables: se anulan con motivo (SEG-03) y solo mientras su sesión está abierta (P-4);
  uno ya anulado → `CASH_MOVEMENT_NOT_CANCELLABLE` (422). Después del cierre se corrigen con un movimiento contrario.
* **Anulación de un cobro o de un pago a proveedor** (`cash_session_id` opcional en `POST …/cancel`): si su sesión sigue
  abierta, la anulación queda en esa sesión; si está en `closing` → `CASH_SESSION_NOT_OPEN` (409, P-6); si ya cerró (o el
  pago fue fuera de caja), la anulación toma una sesión como una operación nueva (reglas de arriba) y la cerrada no
  cambia. Con SEG-04, la sesión se resuelve al pedir y se guarda en la solicitud; si al aprobar ya no está abierta →
  `CASH_SESSION_NOT_OPEN` (409) y la solicitud sigue pendiente: se retira y se vuelve a pedir (P-7).
* Cada pago tiene una sesión de registro (`cash_session`) y, si se anula, una de anulación (`cancel_cash_session`), que
  no cambian. Los listados de cobros y de pagos a proveedores filtran por `cash_session_id` (registrados o anulados en la
  sesión).

**Cierre y arqueo (COB-04)** (`POST cash-sessions/{id}/close` con `counted_cash` y `difference_reason`):

* **Efectivo esperado** = fondo inicial + cobros en efectivo de la sesión − cobros en efectivo anulados en la sesión −
  pagos a proveedores en efectivo de la sesión + pagos a proveedores en efectivo anulados en la sesión + ingresos −
  egresos − retiros (los movimientos anulados no cuentan). El vuelto ya está descontado del cobro.
* **Diferencia** = contado − esperado. Con cualquier diferencia, la justificación es obligatoria (`VALIDATION_ERROR` en
  `difference_reason`, D-16).
* **Resumen** (`summary` del detalle, la apertura y el cierre): el esperado y su desglose, cobros y pagos a proveedores
  por medio (cantidad y total, registrados y anulados) y los cheques uno por uno.
* **Cierre con diferencia y SEG-04** (`cash_session_difference`, permiso de aprobación
  `cash-sessions.approve-difference`): si la política lo pide (monto = la diferencia en valor absoluto; fecha = la
  apertura), la sesión pasa a `closing` y responde `202` con la solicitud. Aprobada, queda `closed`; rechazada o retirada,
  vuelve a `open` y se borra el conteo: hay que contar de nuevo. Sin esa política, cierra directo (`200`).
* **Concurrencia:** el documento (factura o compra) se bloquea primero y con la primera consulta de la transacción;
  después el pago, la sesión y la serie de recibos. Abrir bloquea la caja. Cobrar, pagar o registrar un movimiento
  bloquean la sesión y comprueban que siga abierta; cerrar bloquea la sesión y calcula el esperado con ella bloqueada, así
  que un cobro simultáneo entra antes del cierre o se rechaza con `CASH_SESSION_NOT_OPEN`.

## 6.42 Estado de cuenta del cliente

Tarea COB-05 de la línea FCS, Fase 2A ([`diseno-cob-cobranza.md`](diseno-cob-cobranza.md), aprobado por el usuario el
2026-12-17, historial 2.172). Implementado el 2026-12-17 (historial 2.173; `ClientStatementService`).

* **Endpoint:** `GET clients/{client}/statement`, permiso `clients.statement` (administrador y cajero; migración `000095`
  para los talleres existentes). Responde JSON; con `?format=csv` o `?format=pdf`, el archivo
  (`estado-de-cuenta-cliente-{id}[_{desde}_{hasta}].csv|pdf`).
* **Período:** `date_from` y `date_to` opcionales, `AAAA-MM-DD`; `date_to` no puede ser anterior a `date_from`
  (`VALIDATION_ERROR`). Sin fechas, toda la historia. La pantalla propone los últimos 3 meses hasta hoy (P-2).
* **Sin saldos propios:** los movimientos, el saldo anterior, los totales de debe y haber y el saldo final son los de
  `FinancialLedgerQuery` (FAC-07). El resumen (`summary`: saldo, vencido, facturas pendientes, vencimiento más antiguo y
  máximo atraso) y las facturas pendientes (`pending_invoices`) son a hoy (`as_of`) y salen del mismo cálculo que el
  reporte de cuentas por cobrar con el cliente, así que el saldo coincide con ese reporte. Montos con IVA, en guaraníes.
* **Aseguradoras:** el estado de cuenta del cliente de una aseguradora funciona igual; con los datos del siniestro, el de
  la aseguradora (ASE-01, 6.55). Las facturas pendientes traen también `claim_number` (6.55).
* **PDF:** datos del taller y del cliente, período, fecha de emisión, resumen, movimientos con el saldo anterior y los
  totales, facturas pendientes y la leyenda "Documento informativo, sin valor fiscal". No se envía por email desde el
  sistema (P-4). Admite hasta 250 filas entre movimientos y facturas pendientes (R-5, historial 2.216): con más, `422
  VALIDATION_ERROR` en `format`, con un `message` que pide un período más corto o el CSV. No se recorta, porque es un
  documento que se entrega.

## 6.43 Gestiones de cobranza

Tarea COB-06 de la línea FCS, Fase 2A ([`diseno-cob-cobranza.md`](diseno-cob-cobranza.md), reglas 7 a 18, aprobado por
el usuario el 2026-12-17, historial 2.172). Implementado el 2026-12-17 (historial 2.174; `CollectionService`).

* **Gestión:** un contacto con el cliente por una deuda (`collection_actions`): cliente, factura opcional (sin factura,
  la gestión es por la deuda total), fecha y hora del contacto (por defecto ahora; no puede ser futura), canal
  (`phone`, `whatsapp`, `email`, `in_person`, `other`), resultado (`promise`, `contacted`, `no_answer`, `dispute`,
  `wrong_contact`, `other`), persona contactada y notas. Se puede registrar aunque el cliente no deba nada.
* **Factura:** tiene que ser una factura emitida del mismo cliente (`VALIDATION_ERROR` en `invoice_id`).
* **Promesa:** con el resultado `promise`, el importe (entero, mayor que cero) y la fecha prometidos son obligatorios, y
  la fecha no puede ser anterior al contacto; con otro resultado no se aceptan (`VALIDATION_ERROR`).
* **Estado de la promesa, derivado por la API** (`promise_status`, con `promise_paid`): suma los pagos y las retenciones
  registrados (no anulados) del cliente, o solo de la factura si la gestión tiene una, con fecha entre el día del
  contacto y la fecha prometida. `kept` (cumplida) si llegan al importe prometido; si no, `pending` mientras la fecha no
  pasó y `broken` (incumplida) después. El listado filtra por ese mismo cálculo (`promise_status`).
* **Seguimiento:** con `next_contact_date` (hoy o después) la gestión queda con el seguimiento `pending` y un responsable:
  el indicado o, si no, quien registra. El responsable tiene que ser un usuario no dado de baja con
  `collection-actions.store` (`GET collection-actions/assignees` da la lista). Registrar una gestión nueva de un cliente
  pasa a `done` todos sus seguimientos pendientes; también se marca hecho a mano (`follow_up_done: true`). Un seguimiento
  hecho no vuelve a `pending` ni cambia de fecha o responsable.
* **Edición:** solo las notas, la persona contactada, el próximo contacto (vacío quita el seguimiento) y el responsable,
  más marcar el seguimiento hecho. Cliente, factura, fecha, canal, resultado y promesa no se modifican (`prohibited`, con
  `VALIDATION_ERROR`): si fueron un error, se registra otra gestión. Se audita (`collection_action`). No hay baja.
* **Recordatorio:** el comando diario de avisos (`NotificationReminderService`, clave `collection_follow_ups`) deja en la
  bandeja del responsable un aviso `collection_follow_up` por cada seguimiento `pending` cuya fecha llegó, una sola vez
  por gestión (`reminded_at`; una fecha nueva vuelve a habilitarlo). Lleva el cliente, la fecha y el saldo a hoy, y
  enlaza a la ficha del cliente.
* **Agenda:** `follow_up_until` lista los seguimientos `pending` con fecha hasta ese día, por fecha; con `assigned_to`,
  los de un responsable.
* **Permisos:** `collection-actions.index` (listar y ver), `.store` (registrar y la lista de responsables) y `.update`,
  para el administrador y el cajero (migración `000097` para los talleres existentes).
* **Baja del cliente:** un cliente con gestiones no se puede eliminar (`409 CLIENT_IN_USE`, como con vehículos,
  recepciones o facturas).

## 6.44 Presupuestos complementarios

Tarea SIN-01 de la línea FCS, Fase 4 ([`diseno-sin-01.md`](diseno-sin-01.md), reglas 1 a 15, aprobado por el usuario el
2026-12-17, historial 2.176). Implementado el 2026-12-17 (historial 2.177; `BudgetService`).

* **Tipo** (`budgets.kind`, `BudgetKind`: `initial|supplement`): un presupuesto con `parent_budget_id` es complementario;
  sin él, inicial. Los presupuestos anteriores a SIN-01 quedaron `initial`, sin padre ni fecha de envío (migración
  `000098`).
* **Padre:** un presupuesto **inicial aprobado de la misma recepción**. Un solo nivel: un complementario no puede ser
  padre (el siguiente cuelga también del inicial), ni un presupuesto puede ser su propio padre. Si no:
  `BUDGET_PARENT_INVALID` (422, con el motivo en `message`); un id inexistente, `VALIDATION_ERROR` en `parent_budget_id`.
  Vale con o sin siniestro.
* **Cuándo:** en el alta (`POST budgets`) y, mientras está en borrador, en la edición (`PATCH budgets/{id}`;
  `BUDGET_NOT_EDITABLE` después). Con `parent_budget_id: null` vuelve a inicial.
* **El vínculo es informativo:** el complementario tiene su propio flujo, aceptación del cliente, autorización de la
  aseguradora y OT. No cambia estados, totales, autorizaciones, repartos ni el deducible (6.25 a 6.31).
* **Daño del diagnóstico** (`budget_diagnostic_item`): `diagnostic_item_ids` en el alta y en la edición del borrador
  (reemplaza la lista; vacía la quita). Solo ítems de diagnósticos no cancelados de la misma recepción
  (`VALIDATION_ERROR` en `diagnostic_item_ids`). Si el ítem del diagnóstico se elimina, el vínculo desaparece.
* **Envío a la aseguradora** (`PUT budgets/{id}/insurer-sent`, permiso `insurer-authorizations.store`): `sent_at`
  (fecha, obligatoria, no futura ni anterior a la creación del presupuesto) y `channel` opcional (`ClientDecisionChannel`);
  guarda quién lo registró (`insurer_sent_by`). Exige el presupuesto `sent|approved`, la recepción con un siniestro abierto
  y al menos un ítem `insurer`; si no, `BUDGET_INSURER_SEND_NOT_ALLOWED` (422). Se corrige hasta que se registra la
  primera autorización; después, el mismo error. Sin fecha previa se puede registrar con una autorización ya cargada, pero
  no posterior a su `decided_at` (`VALIDATION_ERROR` en `sent_at`). No bloquea nada: la autorización no la exige. Se
  audita como un cambio del presupuesto.
* **Contrato** (aditivo): el presupuesto trae `kind` (`value`, `label`), `parent_budget_id`, `parent` (`id`, `code`,
  `status`), `insurer_sent_at`, `insurer_sent_channel` e `insurer_sent_by`; el detalle suma `supplements` (`id`, `code`,
  `status`, `total`) y `diagnostic_items` (`id`, `diagnostic_id`, `title`, `severity`, `photos_count`). El listado filtra
  por `kind`. El resumen del siniestro (`claims/{id}/summary`) suma en cada presupuesto `kind`, `parent_budget_id`,
  `parent_code` e `insurer_sent_at` (`null` = sin dato). El PDF de un complementario lleva "Complementario del
  presupuesto BUD-…".

## 6.45 Etapas del siniestro

Tarea SIN-02 de la línea FCS, Fase 4 ([`diseno-sin-02.md`](diseno-sin-02.md), reglas 1 a 14, aprobado por el usuario el
2026-12-17, historial 2.178). Implementado el 2026-12-17 (historial 2.179; `ClaimStageService`).

* **No cambian el estado:** ninguna etapa abre, cierra ni cancela el siniestro ni bloquea presupuestos, OT, facturas o la
  entrega. Se registran a mano (D-12).
* **Catálogo fijo** (`ClaimStage`): `inspection`, `quote`, `insurer_authorization`, `owner_acceptance`, `parts`,
  `repair`, `billing` y `other` (con notas obligatorias).
* **Una abierta por siniestro** (`claim_stage_events.ended_at` vacío): registrar una etapa (`POST claims/{claim}/stages`)
  cierra la abierta con el inicio de la nueva (`end_reason = next_stage`); `POST claims/{claim}/stages/{stage}/close` la
  cierra sin abrir otra (`manual`).
* **Datos:** inicio (vacío = ahora; no futuro ni anterior al alta del siniestro ni al inicio de la etapa abierta), responsable
  (un usuario activo con `claim-stages.store`; vacío = quien registra), a quién se espera (`ClaimStageWaitingOn`, opcional),
  próximo seguimiento (fecha, hoy o después), notas y documentos del siniestro no dados de baja. Errores por campo:
  `VALIDATION_ERROR`.
* **Edición** (`PATCH claims/{claim}/stages/{stage}`): solo la etapa abierta y solo responsable, a quién se espera, próximo
  seguimiento, notas y documentos; la etapa y el inicio no cambian. Una etapa cerrada: `CLAIM_STAGE_CLOSED` (422). Se audita.
* **Solo con el siniestro abierto:** registrar, editar o cerrar en un siniestro cerrado o cancelado: `CLAIM_STAGE_CLAIM_NOT_OPEN`
  (422).
* **Cierre automático:** al entregar la recepción (`claim_closed`), al cancelar el siniestro o la recepción
  (`claim_cancelled`), en la misma transacción, sin `ended_by`. Al anular la entrega y reabrirse el siniestro, vuelve a abrirse la
  etapa que se cerró con ella, si no hay otra abierta. Los siniestros anteriores a SIN-02 quedan sin etapa (migración `000099`).
* **Etapa sugerida** (solo con el siniestro abierto), la primera que se cumple: un presupuesto enviado o aprobado con ítems de la
  aseguradora sin autorización vigente → `insurer_authorization`; uno enviado sin aprobar → `owner_acceptance`; uno aprobado sin OT
  o una OT pendiente, en curso o pausada → `repair`; OT no canceladas todas terminadas → `billing`; si no, `inspection` sin
  `inspected_at` y `quote` con él. `parts` y `other` no se sugieren. Solo se marca la diferencia (`stage_mismatch`).
* **Atraso:** `follow_up_overdue` cuando el próximo seguimiento de la etapa abierta es anterior a hoy.
* **Tablero** (`GET claim-stages/board`): siniestros abiertos, "Sin etapa" primero y después por el orden del catálogo; en cada
  etapa, los atrasados primero y luego por próximo seguimiento. Filtros `assigned_to`, `insurer_id` y `overdue`. Sin
  recordatorio en la bandeja (P-9).
* **Permisos:** `claim-stages.index` (administrador, recepcionista, jefe de taller y cajero) para ver etapas y tablero;
  `claim-stages.store` y `.update` (administrador, recepcionista y jefe de taller) para registrar, editar y cerrar, y
  `claim-stages.store` para la lista de responsables (`GET claim-stages/assignees`). En los talleres existentes, migración
  `000100`.
* **Contrato** (aditivo): `GET claims` y `GET claims/{id}` suman `current_stage` (etapa, inicio, responsable, próximo
  seguimiento y atraso) solo con `claim-stages.index`.

## 6.46 Vigencia de la autorización, motivos de rechazo y requisitos de las aseguradoras

Tarea SIN-03 de la línea FCS, Fase 4 ([`diseno-sin-03.md`](diseno-sin-03.md), reglas 1 a 17, aprobado por el usuario el
2026-12-17, historial 2.180). Implementado el 2026-12-17 (historial 2.181; `InsurerAuthorizationService` e
`InsurerRequirementService`). **Nada de esto bloquea una operación** (D-11): solo se informa.

* **Vigencia** (`insurer_authorizations.valid_until`, opcional): el último día en que vale; no anterior a `decided_at`
  (`VALIDATION_ERROR`). Se informa al registrar y no se edita: para extenderla se registra una versión nueva (sin evidencia si no
  sube ningún importe). El formulario la propone con el plazo habitual de la aseguradora (`authorization_validity_days`, 1 a
  365, `insurers.update`; viene también en `GET claims/{id}`, `insurer.authorization_validity_days`).
* **Vencimiento:** lo calcula la API con la fecha del taller y solo mientras la vigencia importa: autorización `current`, con
  fecha y sin OT empezada en su presupuesto (sin OT, o pendiente o cancelada). Campos `is_expired`, `expires_soon` (7 días o
  menos) y `days_to_expiry` (negativo si venció; `null` si no importa) en la autorización; `valid_until` e `is_expired` en
  `insurer_authorization` del presupuesto. Vencida, se señala: alerta del resumen del siniestro ("La autorización del
  presupuesto … venció el …: confirme con la aseguradora antes de empezar") y `authorization_expired` en el tablero de etapas.
  Crear la OT sigue permitido. La etapa sugerida (6.45) no cambia. Sin aviso en la bandeja.
* **Motivo por línea** (`InsurerRejectionReason`): `not_covered_by_policy`, `pre_existing_damage`, `unrelated_to_claim`,
  `wear_or_maintenance`, `repair_instead_of_replace`, `price_adjusted`, `quantity_adjusted` y `other` (con las notas de la
  línea obligatorias). Obligatorio en las líneas `partial` y `not_covered`, prohibido en las `authorized`
  (`VALIDATION_ERROR` en `items.N.rejection_reason`). Las líneas anteriores quedan con `rejection_reason = null`.
* **Requisitos de la aseguradora** (`insurers/{insurer}/requirements`): nombre (único por aseguradora, sin distinguir
  mayúsculas), descripción, etapa (`ClaimStage` sin `other`, opcional), orden (por defecto, al final) y activo. Uno con
  marcas no se elimina (`INSURER_REQUIREMENT_IN_USE`, 409): se desactiva. Se auditan.
* **Lista de control del siniestro** (`GET claims/{claim}/requirements`): los requisitos activos de su aseguradora más los
  inactivos ya marcados; los de la etapa abierta primero, después por etapa (sin etapa al final) y por orden; `pending_count`.
  `PUT claims/{claim}/requirements/{requirement}` marca `done` o `not_applicable` (con notas y un documento del siniestro no
  dado de baja, opcionales) o vuelve a `pending` (borra la marca, que queda en la auditoría). Con el siniestro abierto o
  cerrado; cancelado: `CLAIM_REQUIREMENT_CLAIM_CANCELLED` (422). Un requisito de otra aseguradora, o inactivo sin marca:
  404. El resumen del siniestro avisa "Faltan N requisitos de la aseguradora" con `insurer-requirements.index`.
* **Permisos:** `insurer-requirements.index` (administrador, recepcionista, jefe de taller y cajero) para ver los requisitos y
  la lista; `.store`, `.update` y `.destroy` (administrador y recepcionista) para configurarlos; marcar con `claims.update`
  (administrador, recepcionista y jefe de taller). En los talleres existentes, migración `000102`.
* **Contrato:** aditivo; no cambia ningún campo, permiso, `error_code` ni código HTTP existente.

## 6.47 Línea de tiempo del siniestro

Tarea SIN-04 de la línea FCS, Fase 4 ([`diseno-sin-04.md`](diseno-sin-04.md), reglas 1 a 9, aprobado por el usuario el
2026-12-18, historial 2.182). Implementado el 2026-12-18 (historial 2.183; `ClaimTimelineService`). Solo lectura: no
registra nada ni cambia ninguna regla.

* **Ruta:** `GET claims/{claim}/timeline`, con `claims.show` (sin él, `403 FORBIDDEN`; mecánico y depósito). Responde
  `{ categories, events }` con el siniestro en cualquier estado, sin paginar.
* **Origen:** los eventos se derivan al consultar de los datos existentes; sin tabla ni permisos nuevos. Lo que no tiene
  fecha propia queda fuera (rechazo y envío al cliente del presupuesto, respuestas a los extras, requisitos vueltos a
  pendiente) y no se reconstruye desde la auditoría.
* **Alcance:** los presupuestos (salvo cancelados) y las OT (salvo canceladas) de la recepción del siniestro, como el
  resumen; las autorizaciones, los repartos confirmados, los documentos y las marcas de requisitos del siniestro; las facturas
  emitidas de esas OT (también las anuladas) con sus notas de crédito, retenciones y pagos.
* **Categorías y permisos** (`ClaimTimelineCategory`): `claim` y `budget` con `claims.show`; `stage` con
  `claim-stages.index`; `authorization` con `insurer-authorizations.index`; `document` con `claim-documents.index`;
  `requirement` con `insurer-requirements.index`; `work_order` con `work-orders.show`; `allocation` con
  `work-order-allocations.show`; `invoice` (facturas, notas de crédito y retenciones) con `invoices.show`; `payment` con
  `payments.show`. `categories` lista las incluidas, para no confundir "sin permiso" con "sin eventos".
* **Cierre y reapertura:** cada entrega de la recepción registrada mientras el siniestro estaba vigente da "Siniestro
  cerrado" en `delivered_at`; si se anuló, "Siniestro reabierto" en su `cancelled_at`. Son automáticos (`automatic`), como el
  cierre de una etapa sin `ended_by`.
* **Anulados (P-4):** el alta de un documento anulado, sustituido, invalidado o dado de baja se muestra con `voided` y su
  insignia (`voided_label`: "Anulada", "Anulado", "Sustituida", "Sustituido", "Invalidada", "Dado de baja" o "Entrega
  anulada"), y la anulación es otro evento con su motivo en `reason` («Duplicado · texto»).
* **Orden (regla 4):** del más reciente al más antiguo, por `occurred_on` (fecha del taller) y dentro del día por
  `occurred_at` o, en los eventos que solo tienen fecha (`occurred_at = null`: fecha del siniestro, autorización, envío a la
  aseguradora, nota de crédito, retención y pago), por el momento en que se registró el dato.
* **Importes (P-6):** `amount` con `amount_includes_tax`: sin IVA en la aprobación del presupuesto, la autorización y el
  reparto; con IVA en la factura, la nota de crédito y el pago; `null` (sin rótulo) en la retención, que es impuesto retenido.
* **Enlaces:** `link` (`budget`, `work_order`, `invoice` o `delivery`) solo con el permiso del detalle; las autorizaciones
  llevan al presupuesto, los repartos a la OT y las notas de crédito, retenciones y pagos a la factura.
* **Contrato:** ruta nueva; no cambia ningún campo, permiso, `error_code` ni código HTTP existente.

## 6.48 Cuentas bancarias del taller

Tarea CON-01 de la línea FCS, Fase 3 ([`diseno-con-01.md`](diseno-con-01.md), aprobado por el usuario el 2026-12-18,
historial 2.187). Implementado el 2026-12-18 (historial 2.188; `BankAccountService`).

* **Qué es:** el catálogo de las cuentas del taller (`bank_accounts`) en las que se acreditan los cobros. No tiene saldo
  ni movimientos; la acreditación (CON-02), los lotes (CON-03) y la conciliación (CON-04) la usarán.
* **Datos:** nombre para mostrar (obligatorio, hasta 80 caracteres, único), banco (obligatorio, hasta 100), tipo
  (`account_type`, `BankAccountType`: `checking` "Cuenta corriente" o `savings` "Caja de ahorro"), número (obligatorio,
  hasta 50, solo letras, números, guiones y puntos), titular (opcional, hasta 150; vacío se entiende que es el taller),
  estado (`is_active`, activa por defecto) y notas (opcionales, hasta 1000). Solo guaraníes, sin campo de moneda. Los
  textos de una línea se guardan sin espacios de más.
* **Banco y número únicos** sin distinguir mayúsculas ni espacios de más → `BANK_ACCOUNT_DUPLICATED` (409), también al
  editar. El índice único de la base sobre las dos columnas es la segunda barrera.
* **Inactiva:** sigue visible en lo que ya la usa y, desde CON-02a, no se elige en una acreditación nueva →
  `BANK_ACCOUNT_INACTIVE` (422, 6.49).
* **Baja:** desde CON-02a, una cuenta usada en una acreditación (también anulada) no se elimina →
  `BANK_ACCOUNT_IN_USE` (409): se desactiva en su lugar; desde CON-04, tampoco con una conciliación (6.51). Sin
  acreditaciones ni conciliaciones se puede eliminar.
* **Auditoría:** `BankAccount` usa `Auditable` (`bank_account`: alta, modificación y baja).
* **API:** `GET bank-accounts` (paginado; `search` por nombre, banco o número, `is_active`, `per_page` hasta 100; activas
  primero y después por nombre), `GET bank-accounts/{id}`, `POST bank-accounts` (201), `PATCH bank-accounts/{id}` (todos
  los campos opcionales, pero los obligatorios no se vacían) y `DELETE bank-accounts/{id}`.
* **Permisos:** `bank-accounts.index` y `.show` (administrador y cajero); `bank-accounts.store`, `.update` y `.destroy`
  (solo administrador). Migración `000104` para los talleres existentes.
* **Qué no cambia:** cobros, pagos a proveedores y retenciones. El campo `bank` de los cobros y pagos sigue siendo el banco
  del cheque (texto libre), no una cuenta del taller.

## 6.49 Acreditación de los cobros

Tareas CON-02a y CON-02b de la línea FCS, Fase 3 ([`diseno-con-02.md`](diseno-con-02.md), aprobado por el usuario el
2026-12-18, historial 2.191). CON-02a (transferencias y cheques) implementado el 2026-12-18 (historial 2.192;
`PaymentSettlementService`); CON-02b (procesadoras y liquidaciones de tarjeta) el 2026-12-18 (historial 2.194;
`CardProcessorService`, `CardSettlementService` y `CardSettlementDocumentService`), al final de esta sección.

* **Qué es:** registrar si el dinero de un cobro por transferencia o cheque llegó a una cuenta del taller (6.48), cuándo
  y cuánto (`payment_settlements`). **No cambia** el cobro, su fecha, su importe ni el saldo de la factura.
* **Pendiente** (derivado, sin fila): un cobro `registered` por transferencia, cheque o tarjeta sin acreditación vigente
  (en aprobación, confirmada o rechazada). El efectivo no se acredita (va a la caja). Un cobro anulado deja de estar
  pendiente. Una sola acreditación vigente por cobro: la columna única `open_payment_id` (el cobro mientras está
  vigente, `null` al anularla) lo garantiza en MySQL y en SQLite.
* **Confirmar** (transferencia y cheque): cuenta del taller activa (`BANK_ACCOUNT_INACTIVE`, 422), fecha de acreditación
  no futura ni anterior a la del cobro (`SETTLEMENT_DATE_BEFORE_PAYMENT`, 422), importe acreditado (entero, mayor que 0),
  gastos bancarios (enteros, 0 por defecto) y notas. **Diferencia** = acreditado + gastos − importe del cobro, calculada
  por el backend; si no es 0, el motivo (`difference_reason`) es obligatorio (`VALIDATION_ERROR`).
* **Diferencia y SEG-04** (`settlement_difference`, 6.40; monto = la diferencia en valor absoluto, fecha = la de
  acreditación): si la política lo pide, la acreditación se guarda `awaiting_approval` y responde `202` con la
  solicitud; aprobada pasa a `confirmed`; rechazada o retirada, a `cancelled` y el cobro vuelve a pendientes. Sin esa
  política, queda `confirmed` (`201`). Arranca en `none`.
* **Tarjeta:** no se confirma cobro por cobro (`PAYMENT_NOT_SETTLEABLE`, 422): se acredita con la liquidación de la
  procesadora (CON-02b, abajo). Sí se puede rechazar, cobro por cobro.
* **Rechazar** (el dinero no llegó): motivo obligatorio (3 a 1000 caracteres). El cobro sigue registrado y la factura,
  cobrada, hasta que el administrador anula el cobro; la pantalla lo marca "Cobro a anular". Avisa por la bandeja interna
  (`payment_settlement_rejected`) a los administradores y a quienes tengan `payments.cancel`, menos a quien rechazó.
* **Otros errores:** cobro anulado o en efectivo → `PAYMENT_NOT_SETTLEABLE` (422); cobro con una acreditación vigente →
  `PAYMENT_ALREADY_SETTLED` (409).
* **Anular** una acreditación `confirmed` o `rejected` (solo administrador, con motivo y tipo de motivo): pasa a
  `cancelled` y el cobro vuelve a pendientes. Nada se edita: se anula y se carga de nuevo. En aprobación o ya anulada →
  `SETTLEMENT_NOT_CANCELLABLE` (409). Marcada en una conciliación vigente → `SETTLEMENT_RECONCILED` (409, 6.51).
* **Cobro acreditado:** con la acreditación `confirmed` o `awaiting_approval`, el cobro no se anula →
  `PAYMENT_SETTLED` (409, 6.11); primero se anula la acreditación. Con la acreditación rechazada, sí.
* **Concurrencia:** se bloquea la factura, después el cobro y después la acreditación.
* **Auditoría:** `PaymentSettlement` usa `Auditable` (`payment_settlement`).
* **API:** `GET payment-settlements/pending` (cobros pendientes, los más antiguos primero, con `pending_days`; filtros
  `search`, `method`, fechas del cobro), `GET payment-settlements` (filtros `search`, `method`, `status`,
  `bank_account_id`, fechas de acreditación), `GET payment-settlements/{id}`, `POST payments/{payment}/settlement`
  (201 o 202), `POST payments/{payment}/settlement/reject` (201) y `POST payment-settlements/{id}/cancel`. Los cobros
  (`PaymentResource`, `ShowPaymentResource`, también en el detalle de la factura) traen `settlement` (la vigente) o
  `null`.
* **Permisos:** `payment-settlements.index`, `.show`, `.confirm` y `.reject` (administrador y cajero);
  `payment-settlements.cancel` y `.approve-difference` (solo administrador). Migración `000106` para los talleres
  existentes; la tabla, en `000105`.

**Liquidaciones de tarjeta (CON-02b).**

* **Procesadora** (`card_processors`): nombre (único, hasta 100 caracteres), RUC opcional (con dígito verificador, V10),
  estado y notas. Inactiva, no se elige en liquidaciones nuevas (`CARD_PROCESSOR_INACTIVE`, 422) pero sigue visible en
  las suyas; con liquidaciones (vigentes o anuladas) no se elimina (`CARD_PROCESSOR_IN_USE`, 409).
* **Liquidación** (`card_settlements`): procesadora activa, número de la factura-liquidación (dígitos y guiones, hasta
  20), timbrado, fecha del documento y de acreditación (no futuras; la de acreditación no anterior a ningún cobro,
  `SETTLEMENT_DATE_BEFORE_PAYMENT`), cuenta del taller activa, IVA de la comisión, importe acreditado (el del extracto),
  notas y una línea por cobro con tarjeta (de 1 a 200, sin repetir) con su **comisión** (IVA incluido, obligatoria: 0
  si no hay), su **retención de IVA** y su **retención de IRE** (vacías = 0). Cada cobro entra entero.
* **Montos (Q-4):** guaraníes enteros. Comisión y retenciones ≥ 0 y su suma no supera el importe del cobro; el IVA de la
  comisión no supera la comisión total (`VALIDATION_ERROR`, en `lines.N.commission_amount` y `commission_vat_amount`).
* **Totales:** los calcula el backend: bruto (suma de los cobros), comisión, retenciones, **neto esperado** (bruto −
  comisión − retenciones) y, por línea, el neto. **Diferencia** = acreditado − neto esperado; si no es 0, el motivo es
  obligatorio. `POST card-settlements/preview` devuelve esos cálculos sin guardar (cabecera opcional; la pantalla los
  muestra mientras se carga).
* **Número:** único por procesadora entre las liquidaciones vigentes (`CARD_SETTLEMENT_DUPLICATED`, 409): la columna
  única `open_document_number` (el número mientras está vigente, `null` al anularla). Otra procesadora puede repetirlo y,
  al anular, el número queda libre.
* **Registrar** confirma la acreditación de todos sus cobros: una fila de `payment_settlements` por línea
  (`card_settlement_id`, con su comisión, sus retenciones y el neto como importe acreditado), con la fecha y la cuenta
  de la liquidación. Cobro con acreditación vigente → `PAYMENT_ALREADY_SETTLED` (409); anulado o que no es tarjeta →
  `PAYMENT_NOT_SETTLEABLE` (422). Sin "rechazar" por liquidación: un cobro que la procesadora no pagó se rechaza solo.
* **Diferencia y SEG-04 (Q-1):** la misma política `settlement_difference` (monto = la diferencia en valor absoluto).
  Si la pide, la liquidación y sus líneas quedan `awaiting_approval` y responde `202`; aprobada, pasa a `registered`
  y sus líneas a `confirmed`; rechazada o retirada, todo a `cancelled` y los cobros vuelven a pendientes. Sin
  política, `registered` (`201`).
* **Anular (Q-3)** una liquidación `registered` (solo administrador, con motivo y tipo de motivo): ella y sus líneas
  pasan a `cancelled`, sus cobros vuelven a pendientes y el número queda libre. Una línea no se anula sola
  (`SETTLEMENT_NOT_CANCELLABLE`, 409, también en aprobación o ya anulada). Marcada en una conciliación vigente →
  `SETTLEMENT_RECONCILED` (409, 6.51).
* **Adjunto (Q-2):** la factura-liquidación (PDF, XML, JPG, PNG o WEBP, hasta 10 MB, con antivirus) se sube después de
  registrar, mientras la liquidación no esté anulada (`CARD_SETTLEMENT_DOCUMENTS_LOCKED`, 422), con
  `payment-settlements.confirm`; la baja es lógica, con motivo, y conserva el archivo. Se descarga solo por la API
  (auditada); archivo perdido → `CARD_SETTLEMENT_DOCUMENT_FILE_MISSING` (404).
* **Cuenta bancaria:** usada en una liquidación, no se elimina (`BANK_ACCOUNT_IN_USE`, 409).
* **Concurrencia:** se bloquean las facturas y después los cobros (por id ascendente), la liquidación y sus líneas. La
  vigencia del cobro y del número se comprueba sin bloqueo y la garantizan las columnas únicas (`open_payment_id`,
  `open_document_number`): un `lockForUpdate` sobre filas inexistentes provocaba deadlocks en MySQL (historial 2.194).
* **Auditoría:** `CardProcessor`, `CardSettlement` y `CardSettlementDocument` usan `Auditable`.
* **API:** `card-processors` (`GET`, `POST`, `GET {id}`, `PATCH {id}`, `DELETE {id}`; filtros `search` e
  `is_active`); `GET card-settlements` (filtros `search`, `status`, `card_processor_id` y fechas de acreditación,
  con `lines_count`), `POST card-settlements/preview`, `POST card-settlements` (201 o 202), `GET card-settlements/{id}`
  (con las líneas y sus cobros, y los adjuntos) y `POST card-settlements/{id}/cancel`. Adjuntos:
  `POST card-settlements/{id}/documents`, `GET card-settlements/{id}/documents/{document}/download` y
  `DELETE card-settlements/{id}/documents/{document}`. Las acreditaciones
  (`PaymentSettlementResource`) traen `commission_amount`, `vat_withholding_amount`, `income_withholding_amount` y
  `card_settlement` (`id`, `document_number`, `processor_name`) o `null`.
* **Permisos:** liquidaciones con los de `payment-settlements.*` (consultar con `index` y `show`, registrar y adjuntar
  con `confirm`, anular con `cancel`). Procesadoras: `card-processors.index` y `.show` (administrador y cajero);
  `.store`, `.update` y `.destroy` (solo administrador). Migración `000109` para los talleres existentes; las tablas,
  en `000107` y `000108`.

## 6.50 Lotes de pago

Tarea CON-03 de la línea FCS, Fase 3 ([`diseno-con-03.md`](diseno-con-03.md), aprobado por el usuario el 2026-12-19 con
la opción B, historial 2.195). Implementado el 2026-12-19 (historial 2.196; `PaymentBatchService` y
`PaymentBatchSettlementService`).

* **Qué es:** una transferencia o un cheque de **un pagador** (`client_id`: el cliente o el cliente vinculado de la
  aseguradora) que paga **de 2 a 100 facturas** suyas (de 0 a 100 con el remanente como saldo a favor), con las retenciones que la acompañan. Código interno `LOT-000001`
  (serie `payment_batch`). Datos: pagador, medio (`transfer` o `check`), fecha (no futura), referencia, banco
  (obligatorio en cheque), **importe de la transferencia** y notas.
* **Líneas de cobro:** una por factura (sin repetir), cada una un **cobro común** (6.10) con la fecha, el medio, la
  referencia y el banco del lote, y su recibo `REC-` si la factura es a crédito. Valen sus reglas y sus `error_code`
  (`INVOICE_NOT_PAYABLE`, `PAYMENT_DATE_BEFORE_ISSUE`, …), con la línea en `errors` (`payments.N.…`). Una factura de otro
  pagador → `PAYMENT_BATCH_INVOICE_PAYER` (422). Admite facturas al contado (P-8).
* **Líneas de retención** (opcionales, hasta 100): retenciones comunes (6.33) sobre facturas del lote, con sus reglas
  (solo a crédito, `INVOICE_WITHHOLDING_DUPLICATE` también entre líneas del mismo lote), en `withholdings.N.…`.
* **Imputación completa (opción B):** la suma de los cobros es igual al importe de la transferencia
  (`PAYMENT_BATCH_AMOUNT_MISMATCH`, 422, en `transfer_amount`); las retenciones no suman a la transferencia. Por
  factura, cobro + retenciones del lote no superan su saldo (`PAYMENT_BATCH_EXCEEDS_BALANCE`, 422).
* **Remanente como saldo a favor** (COB-07, desde el 2026-12-22, 6.53): con `credit_remainder: true` la transferencia
  puede traer más que los cobros; la diferencia (`credit_remainder_amount`) nace como saldo a favor del pagador, con el
  lote y en la misma transacción. Con la marca el lote admite una sola factura o ninguna (P-6): una transferencia que no
  se sabe imputar queda entera como saldo a favor. Los cobros nunca superan la transferencia
  (`PAYMENT_BATCH_AMOUNT_MISMATCH`). La vista previa devuelve `credit_remainder_amount` y el detalle, `client_credit`.
  Con su saldo a favor aplicado o devuelto el lote no se anula (`PAYMENT_BATCH_CREDIT_USED`, 409); sin uso, anular el
  lote lo anula. Tampoco se anula si una de sus facturas dio origen a un saldo a favor vigente
  (`INVOICE_HAS_CLIENT_CREDIT`, 409). La acreditación (6.49) sigue siendo por la transferencia entera.
* **Vista previa:** `POST payment-batches/preview` hace las mismas comprobaciones sin guardar y devuelve, por factura,
  saldo, cobro, retenciones y saldo después, y los totales con `difference_amount` (transferencia − cobros). Una
  diferencia no es un error en la vista previa: se muestra.
* **Atomicidad:** todo en una transacción; un error en cualquier línea revierte el lote entero (sin cobros, retenciones
  ni código `LOT-` consumido). **Caja:** la de cualquier cobro que no es en efectivo (COB-03): la sesión abierta del
  usuario o fuera de caja (`cash_session_id` si tiene varias).
* **Concurrencia:** facturas del lote por id ascendente → serie de lotes → cobros → sesión de caja → serie de recibos.
  La serie de lotes va antes de los cobros porque el cobro nace con su lote (historial 2.196).
* **Anular** (solo administrador, `payment-batches.cancel`, con motivo y tipo de motivo, SEG-03): el lote entero, con
  todos sus cobros y retenciones; las facturas recuperan su saldo. Política `payment_batch_cancel` (SEG-04, 6.40; monto
  = el importe de la transferencia, fecha = la del lote), sin política activa al migrar: con política, `202` y la
  solicitud. Ya anulado → `PAYMENT_BATCH_NOT_CANCELLABLE` (422); con la acreditación confirmada o en aprobación →
  `PAYMENT_BATCH_SETTLED` (409): primero se anula la acreditación.
* **Un cobro o una retención de un lote no se anula suelto:** `PAYMENT_IN_BATCH` y `WITHHOLDING_IN_BATCH` (409). Tampoco
  se acredita ni se rechaza suelto: `PAYMENT_IN_BATCH` (422). `GET payment-settlements/pending` no lista los cobros de
  un lote: el lote aparece como una fila con `GET payment-batches?settlement_status=pending`.
* **Acreditación del lote** (`payment_batch_settlements`): una por lote (columna única `open_payment_batch_id`), con las
  reglas de 6.49 aplicadas al lote: cuenta activa, fecha no anterior a la del lote, importe acreditado y gastos;
  **diferencia** = acreditado + gastos − importe de la transferencia, con motivo y la política `settlement_difference`.
  Cada cobro recibe su fila de `payment_settlements` (`payment_batch_settlement_id`), confirmada por su importe y sin
  diferencia, así `PAYMENT_SETTLED` y el estado de acreditación del cobro funcionan como siempre. Ya acreditado →
  `PAYMENT_ALREADY_SETTLED` (409); lote anulado → `PAYMENT_NOT_SETTLEABLE` (422).
* **Rechazar** (la transferencia no llegó): con motivo; el lote sigue registrado hasta que el administrador lo anula
  (`batch_needs_cancel`). Avisa por la bandeja interna (`payment_settlement_rejected`, "Lote de pago no acreditado") a
  los administradores y a quienes tengan `payment-batches.cancel`, menos a quien rechazó.
* **Anular la acreditación** del lote (`confirmed` o `rejected`, solo administrador): ella y sus filas pasan a
  `cancelled` y el lote vuelve a pendientes. La fila de un cobro de un lote no se anula sola
  (`SETTLEMENT_NOT_CANCELLABLE`, 409). Marcada en una conciliación vigente → `SETTLEMENT_RECONCILED` (409, 6.51).
* **Auditoría:** `PaymentBatch` y `PaymentBatchSettlement` usan `Auditable` (`payment_batch`,
  `payment_batch_settlement`).
* **API:** `GET payment-batches` (filtros `search`, `client_id`, `status`, `method`, `settlement_status` —`pending`,
  `awaiting_approval`, `confirmed`, `rejected`— y fechas del lote), `POST payment-batches/preview`,
  `POST payment-batches` (201), `GET payment-batches/{id}` (cobros, retenciones y acreditación),
  `POST payment-batches/{id}/cancel` (200 o 202), `POST payment-batches/{id}/settlement` (201 o 202),
  `POST payment-batches/{id}/settlement/reject` (201) y `POST payment-batch-settlements/{id}/cancel`. Los cobros, las
  retenciones y las acreditaciones traen `payment_batch` (`id`, `code`) o `null`.
* **Permisos:** `payment-batches.index`, `.show` y `.store` (administrador y cajero); `.cancel` y `.approve-cancel`
  (solo administrador). La acreditación usa los `payment-settlements.*`. Migración `000111` para los talleres
  existentes; las tablas, en `000110`.

## 6.51 Conciliación contra el extracto

Tarea CON-04 de la línea FCS, Fase 3 ([`diseno-con-04.md`](diseno-con-04.md), aprobado por el usuario el 2026-12-20,
historial 2.197). Implementado el 2026-12-21 (historial 2.198; `BankReconciliationService` y
`BankReconciliationDocumentService`).

* **Qué es:** la revisión de **una cuenta** del taller contra **un extracto**: cuenta (también inactiva), período (desde
  y hasta, las fechas del extracto; hasta ≥ desde), referencia del extracto (hasta 100 caracteres, opcional) y notas.
  **Sin saldos:** el sistema no registra los débitos de la cuenta, así que compara entradas.
* **Movimientos del sistema:** las entradas vigentes de la cuenta, cada una por su `credited_amount` y su `credited_on`:
  la acreditación suelta `confirmed` (6.49, sin liquidación ni lote), la liquidación de tarjeta `registered` y la
  acreditación de lote `confirmed` (6.50). En aprobación, rechazadas o anuladas no cuentan. Las filas de una liquidación
  o de un lote son su detalle, no movimientos aparte.
* **Abrir:** nace **abierta**. Por cuenta, una sola abierta (columna única `open_bank_account_id`) →
  `BANK_RECONCILIATION_OPEN_EXISTS` (409), y los períodos de las conciliaciones vigentes (abiertas o cerradas) no se
  superponen → `BANK_RECONCILIATION_PERIOD_OVERLAP` (409). Una anulada no cuenta. Puede haber huecos entre períodos.
* **Editar** (abierta): período, referencia y notas. El nuevo fin del período no puede dejar afuera un movimiento ya
  marcado (422 en `period_end`).
* **Marcar** (hasta 100 por pedido, `type` e `id`, con la **fecha en el extracto** opcional, informativa; igual a
  `credited_on` se guarda vacía): movimientos de la cuenta vigentes con `credited_on` dentro del período o **anteriores
  sin conciliar** (arrastre, rotulados "De un período anterior"). Posterior al fin del período, de otra cuenta o no
  vigente → `MOVEMENT_NOT_RECONCILABLE` (422). El importe no admite diferencia: si el extracto muestra otro, la
  acreditación está mal cargada y se anula (C4-D03).
* **Un movimiento, una conciliación vigente:** `MOVEMENT_ALREADY_RECONCILED` (409); la columna única
  `open_movement_key` (`payment_settlement:12`, `card_settlement:3`, `payment_batch_settlement:5`) es la segunda barrera.
  **Desmarcar** borra la marca.
* **Partidas del extracto sin registro:** créditos que el extracto muestra y el sistema no tiene, con fecha, importe
  entero (al menos 1) y descripción. Informativas: no crean cobros ni saldos a favor. Se anotan y se quitan mientras
  está abierta.
* **Totales** (los calcula el backend; guardados al cerrar): conciliado (importe y cantidad), sin conciliar (movimientos
  de la cuenta hasta el fin del período no marcados en ninguna conciliación vigente), partidas sin registro y **total de
  créditos** (conciliado + partidas), para compararlo con el extracto.
* **Cerrar** guarda los totales, quién y cuándo, y no admite más cambios; se puede cerrar con movimientos sin conciliar,
  que pasan a la siguiente conciliación de la cuenta. Cambios sobre una cerrada o anulada →
  `BANK_RECONCILIATION_NOT_OPEN` (409).
* **Anular** (abierta o cerrada, solo administrador, `bank-reconciliations.cancel`, con motivo y tipo de motivo,
  SEG-03, sin política de aprobación): libera todos sus movimientos (`open_movement_key` vacía). Anulada abierta, guarda
  los totales que tenía en ese momento. Ya anulada →
  `BANK_RECONCILIATION_NOT_CANCELLABLE` (409). Nada se reabre: se anula y se hace de nuevo.
* **Una acreditación conciliada no se anula:** la acreditación suelta, la liquidación de tarjeta o la acreditación de
  lote marcada en una conciliación vigente → `SETTLEMENT_RECONCILED` (409): primero se desmarca o se anula la
  conciliación. Los tres recursos traen `reconciliation` (`id`, `status`, período y cuenta) o `null`.
* **Cuenta bancaria:** con una conciliación, también anulada, no se elimina (`BANK_ACCOUNT_IN_USE`, 409, 6.48).
* **Extracto adjunto:** opcional, uno o varios, PDF o imagen hasta 10 MB, sobre `SecureFileStorage` (FAC-03), solo
  mientras está abierta. El archivo que falta en el almacenamiento → `BANK_RECONCILIATION_DOCUMENT_FILE_MISSING` (404).
* **Concurrencia:** cuenta → conciliación → movimiento. Anular un movimiento lo bloquea y lee sus marcas con bloqueo
  compartido (sin bloquear la conciliación): una lectura simple en MySQL veía la foto de la transacción y dejaba anular
  un movimiento marcado al mismo tiempo (historial 2.198).
* **Auditoría:** `BankReconciliation`, sus marcas, sus partidas y sus adjuntos usan `Auditable`: alta, cambios, marcas y
  desmarcas, partidas, adjunto, cierre y anulación.
* **API:** `GET bank-reconciliations` (filtros `bank_account_id`, `status`, `date_from`, `date_to`; `per_page` hasta
  100), `POST bank-reconciliations` (201), `GET|PATCH bank-reconciliations/{id}`, `GET bank-reconciliations/{id}/movements`
  (los marcados aquí y los sin conciliar hasta el fin del período, paginados), `POST bank-reconciliations/{id}/items`,
  `DELETE bank-reconciliations/{id}/items/{item}`, `POST bank-reconciliations/{id}/unregistered-lines`,
  `DELETE bank-reconciliations/{id}/unregistered-lines/{line}`, `POST bank-reconciliations/{id}/documents`,
  `GET bank-reconciliations/{id}/documents/{document}` (descarga), `POST bank-reconciliations/{id}/close` y
  `POST bank-reconciliations/{id}/cancel`. Marcar, desmarcar y las partidas devuelven la conciliación con sus totales.
* **Permisos:** `bank-reconciliations.index` (incluye el detalle y la descarga) y `.store` (abrir, editar, puntear,
  adjuntar y cerrar) para administrador y cajero; `.cancel`, solo administrador. Migración `000113` para los talleres
  existentes; las tablas, en `000112`.

## 6.52 Reportes de pendientes, comisiones y diferencias

Tarea CON-05 de la línea FCS, Fase 3 ([`diseno-con-05.md`](diseno-con-05.md), aprobado por el usuario el 2026-12-21,
historial 2.199). Implementado el 2026-12-21 (historial 2.200; `SettlementReportService`).

* **Qué es:** tres reportes **de solo lectura** sobre lo que registran 6.49 a 6.51. No crean, cambian ni anulan nada y
  no tienen `error_code` propios: un filtro inválido responde `422 VALIDATION_ERROR`. Los totales los calcula el backend
  con BCMath. Lo anulado no cuenta. Se descargan con `?format=csv|pdf`, como los demás reportes (6.14).
* **Pendientes** (`GET reports/settlements/pending`, sin período, al día de hoy): cinco bloques con cantidad e importe.
  * **Sin acreditar:** cobros sueltos pendientes (6.49, los de `GET payment-settlements/pending`) y lotes registrados sin
    acreditación vigente (una fila por lote, por el importe de la transferencia), con los días desde el cobro o el lote,
    la antigüedad en tramos (hasta 7 días, de 8 a 15, de 16 a 30 y más de 30) y los subtotales por medio.
  * **En aprobación:** acreditaciones sueltas, liquidaciones y acreditaciones de lote `awaiting_approval`, con su
    diferencia y quién la pidió.
  * **Rechazadas a anular:** acreditaciones `rejected` cuyo cobro sigue registrado y acreditaciones de lote `rejected`
    cuyo lote sigue registrado, con el motivo, la fecha y quién rechazó.
  * **Acreditado sin conciliar:** los movimientos del sistema de 6.51 sin marca en una conciliación vigente, por cuenta y
    sin el límite de un período, con la fecha de la última conciliación cerrada de la cuenta.
  * **Partidas del extracto sin registro:** las de las conciliaciones vigentes, abiertas y cerradas, con su estado.
  * Filtros: `method` (`transfer`, `check` o `card`; sin acreditar, en aprobación y rechazadas) y `bank_account_id` (lo
    que tiene cuenta).
* **Comisiones y gastos** (`GET reports/settlements/fees`, período `date_from`/`date_to`, por defecto el mes en curso):
  liquidaciones de tarjeta `registered` por la **fecha del documento** (la factura-liquidación), una fila por
  liquidación (procesadora, número, timbrado, fechas, cuenta, cobros, bruto, comisión, IVA de la comisión, retenciones
  de IVA e IRE, neto esperado, acreditado y diferencia) y los subtotales por procesadora; y los **gastos bancarios** de
  las acreditaciones sueltas y de lote `confirmed`, por la fecha de acreditación, con el subtotal por cuenta. Las
  retenciones se informan aparte de la comisión: son un crédito tributario (C3-D02). Filtros: `card_processor_id` y
  `bank_account_id`.
* **Diferencias** (`GET reports/settlements/differences`, mismo período, por la fecha de acreditación): toda acreditación
  suelta, liquidación o acreditación de lote con diferencia distinta de 0, vigente o en aprobación. Las filas de detalle
  de una liquidación o de un lote no se repiten. Por fila: lo esperado (el cobro, el neto esperado o la transferencia),
  lo acreditado, los gastos, la **diferencia con signo** (positiva: llegó de más), el motivo, el estado y, si pasó por
  SEG-04, quién la pidió y quién la aprobó. Totales de más, de menos y neto, y por tipo. Una diferencia en contra no se
  imputa (C4-D02). Filtros: `bank_account_id` y `sign` (`positive` o `negative`).
* **Permisos:** `reports.settlements` (administrador y cajero), los tres reportes y sus descargas. Migración `000114`
  para los talleres existentes. Sin tablas ni columnas nuevas.

## 6.53 Saldos a favor, aplicaciones y devoluciones

Tareas COB-07 y COB-09 de la línea FCS, Fase 2B, entrega 1 ([`diseno-cob-saldos.md`](diseno-cob-saldos.md), aprobado
por el usuario el 2026-12-21, historial 2.201). Implementado el 2026-12-22 (historial 2.202; `ClientCreditService`).
Los anticipos (COB-08) son la entrega 2.

* **Saldo a favor** (`client_credits`, código `SAF-000001`, serie `client_credit`): dinero ya cobrado que el taller le
  debe a un cliente. Nace **solo** de dos orígenes, nunca a mano: lo que una **nota de crédito** supera del saldo de su
  factura (6.28; guarda la nota y la factura de origen) y el **remanente de un lote de pago** (6.50; guarda el lote).
  Titular: el cliente de la factura o el pagador del lote.
* **Saldo de la factura** (`Invoice::balance()`) = total − cobrado − notas de crédito − retenido − **aplicaciones
  recibidas** + **saldos a favor que nacieron de ella**: la factura de origen queda en cero, no negativa. La aplicación
  cuenta como cobrada en el estado de cobro (`partial` o `paid`). Las precargas usan `Invoice::balanceSums()` y el saldo
  es el mismo en factura, cuentas por cobrar, siniestro, entrega, estado de cuenta y recordatorios. El detalle de la
  factura trae `payment_summary.applied_credit_total` y `generated_credit_total`, `credit_applications` y
  `generated_credits`; la nota de crédito, `client_credit`.
* **Disponible** = importe − aplicado − devuelto (registrado o en aprobación) − dado de baja; 0 si está anulado. Estado
  calculado: `available`, `used` (en cero) o `cancelled` (anulado con su origen). **Antigüedad:** días desde la fecha del
  saldo, solo con disponible. Sin alertas automáticas ni vencimiento (P-8).
* **Aplicar** (`POST client-credits/{id}/applications`, código `APL-000001`): a una factura emitida
  (`INVOICE_NOT_PAYABLE`) del mismo cliente (`CLIENT_CREDIT_OTHER_CLIENT`) y, si el saldo tiene OT, de la misma OT
  (`CLIENT_CREDIT_OTHER_OPERATION`, para los anticipos de COB-08); hasta el disponible (`CLIENT_CREDIT_EXCEEDS_AVAILABLE`)
  y hasta el saldo de la factura (`CLIENT_CREDIT_EXCEEDS_BALANCE`); fecha no anterior al saldo ni a la emisión de la
  factura (`CLIENT_CREDIT_DATE_INVALID`); un saldo sin disponible o anulado → `CLIENT_CREDIT_NOT_AVAILABLE`. Todos 422.
  Es una constancia: sin caja, sin recibo y sin acreditación; no figura en el resumen de caja ni en los reportes de
  cobros.
* **Anular una aplicación** (`POST client-credit-applications/{id}/cancel`, solo administrador, motivo SEG-03): el
  importe vuelve al saldo a favor y a la factura. Ya anulada → `CLIENT_CREDIT_APPLICATION_NOT_CANCELLABLE` (422). Una
  factura con aplicaciones vigentes no se anula: `INVOICE_HAS_CREDIT_APPLICATIONS` (422).
* **Devolver** (`POST client-credits/{id}/refunds`, código `DEV-000001`): importe hasta el disponible, medio `cash`,
  `transfer` o `check` (cuenta bancaria activa del taller y referencia, obligatorias en los dos últimos), fecha no futura
  ni anterior al saldo, y motivo. **En efectivo siempre exige una caja abierta del usuario** (`CASH_SESSION_REQUIRED`,
  422), aunque el taller no la exija para cobrar (P-4), y resta del esperado del arqueo (`breakdown.client_refunds`);
  transferencia y cheque se vinculan a la sesión abierta si hay una, sin tocar el efectivo (`client_refunds_by_method`).
  Política `client_refund` (SEG-04): con política, `202` y la devolución en `awaiting_approval`, que **reserva** el
  importe pero no entra a la caja; aprobada pasa a `registered` (con su caja ya cerrada → `CASH_SESSION_NOT_OPEN`, 409)
  y rechazada o retirada, a `rejected`. Guarda quién la autorizó (`approved_by`, o quien la registró sin aprobación) y
  quién la ejecutó.
* **Comprobante** (`GET client-refunds/{id}/pdf`): titular, saldo a favor y su origen, importe, medio, cuenta y
  referencia, motivo, quién autorizó, quién ejecutó y las líneas de firma del taller y del cliente, con marca según el
  estado. No es factura ni nota de crédito.
* **Anular una devolución** (`POST client-refunds/{id}/cancel`, solo administrador, motivo SEG-03): solo `registered`
  (`CLIENT_REFUND_NOT_CANCELLABLE`, 422); el importe vuelve al saldo. En efectivo con su caja cerrada, la contrapartida
  entra en la caja abierta de quien anula (`cancel_cash_session_id`, `breakdown.client_refunds_cancelled`; sin caja →
  `CASH_SESSION_REQUIRED`), como los cobros (6.41).
* **Baja administrativa** (`POST client-credits/{id}/write-off`, solo administrador): da de baja **todo el disponible**
  con un motivo obligatorio (`written_off_amount`, `written_off_by`, `written_off_reason`). Política
  `client_credit_cancel` (SEG-04): con política, `202` y la baja pendiente; la traza queda a nombre de quien la pidió.
  Sin disponible → `CLIENT_CREDIT_NOT_AVAILABLE` (422). No toca la factura de origen y nunca ocurre sola.
* **Anulación del origen:** con aplicaciones o devoluciones vigentes, ni la nota de crédito ni el lote se anulan
  (`CREDIT_NOTE_CREDIT_USED` y `PAYMENT_BATCH_CREDIT_USED`, 409); sin uso, se anulan y su saldo a favor con ellos, en la
  misma transacción. Un cobro, una retención, una aplicación u otra nota de una factura que dio origen a un saldo a favor
  vigente no se anulan (`INVOICE_HAS_CLIENT_CREDIT`, 409): devolverían saldo a una factura cuyo excedente ya es del
  cliente. Primero se anula la nota que lo generó. El saldo a favor no se edita (`CLIENT_CREDIT_NOT_EDITABLE`, 409).
* **Estado de cuenta** (6.42): la aplicación es un haber de la factura que la recibe y el excedente de una nota, un debe
  de la factura de origen ("Excedente … al saldo a favor"), cada uno con su anulación. El resumen trae
  `credit_available` (lo disponible del cliente, aparte de lo que debe), también en el CSV y el PDF.
* **Concurrencia:** aplicar: factura → saldo a favor → serie; devolver: saldo a favor → sesión de caja → serie; anular la
  aplicación: factura → aplicación → saldo a favor; nota de crédito: factura → nota → saldo a favor; lote: facturas →
  serie de lotes → cobros → saldo a favor; anular el lote: facturas → cobros → lote → saldo a favor.
* **Auditoría:** `ClientCredit`, `ClientCreditApplication` y `ClientRefund` usan `Auditable` (`client_credit`,
  `client_credit_application`, `client_refund`).
* **API:** `GET client-credits` (filtros `search`, `client_id`, `origin`, `state` y `min_age_days`; los disponibles y los
  filtrados por antigüedad, del más antiguo al más nuevo), `GET client-credits/{id}` (con aplicaciones y devoluciones),
  `POST client-credits/{id}/applications` (201), `POST client-credits/{id}/refunds` (201 o 202),
  `POST client-credits/{id}/write-off` (200 o 202), `POST client-credit-applications/{id}/cancel`,
  `GET client-refunds/{id}/pdf` y `POST client-refunds/{id}/cancel`.
* **Permisos:** `client-credits.index`, `.show`, `.apply` y `.refund` (administrador y cajero); `client-credits.cancel`
  (anular aplicaciones y devoluciones y dar de baja), `client-credits.approve-cancel` y `client-refunds.approve` (solo
  administrador). Migración `000116` para los talleres existentes; las tablas y `payment_batches.credit_remainder_amount`,
  en `000115`.

## 6.54 Anticipos

Tarea COB-08 de la línea FCS, Fase 2B, entrega 2 ([`diseno-cob-saldos.md`](diseno-cob-saldos.md), reglas 17 a 25; forma
de la factura final confirmada por la contadora, historial 2.203). Implementado el 2026-12-22 (historial 2.204;
`AdvanceInvoiceService`).

* **Factura de anticipo** (`invoices.kind = advance`; `standard` en las demás): cobrar un anticipo hace nacer el IVA, así
  que se documenta con una factura (C1-D01), no con un saldo a favor. Se genera en borrador desde la OT
  (`POST work-orders/{id}/advance-invoices`, permiso `invoices.store`) con cliente, importe **con IVA incluido** (entero),
  tasa de IVA (por defecto `invoice.default_tax_rate`, P-2) y descripción (por defecto "Anticipo OT-…"). Una sola línea,
  con origen en la OT. Condición: a crédito con el plazo de la aseguradora si el cliente es una aseguradora; si no, al
  contado. Después sigue el circuito de cualquier factura: emisión con timbrado, cobro, notas de crédito y anulación. En el
  borrador, cambiar la tasa mantiene el importe con IVA y recalcula la base.
* **Quién puede recibir un anticipo** (`ADVANCE_INVOICE_NOT_ALLOWED`, 422): el dueño de la recepción y, si la OT lleva
  reparto, el cliente de la aseguradora del siniestro y los clientes de las líneas del reparto confirmado. Tampoco en una
  OT cancelada ni para un cliente que ya tiene su factura final vigente en la OT. El detalle de la OT trae
  `advance_clients` (con `invoices.store`; sin los que ya tienen su factura final) y `advance_invoices` (con `invoices.show`, también las anuladas, con
  `deducted_in`).
* **No es la factura de la OT** (regla 18): `WORK_ORDER_ALREADY_INVOICED`, `invoice`, `invoices` e `invoices_count` del
  detalle de la OT y del historial del vehículo, la factura por responsable del reparto y el control de los repartos
  (INT-01) solo miran las facturas `standard`. Sí cuenta para las cuentas por cobrar, el estado de cuenta, el resumen del
  siniestro (`billing.invoices[].kind`) y la **entrega**: una factura de anticipo de contado emitida con saldo la frena
  (`DELIVERY_INVOICE_NOT_PAID`).
* **Factura final por la diferencia** (reglas 19 y 20): al generar la factura de la OT (`POST work-orders/{id}/invoice`)
  o la de un cliente desde el reparto, se agrega una **línea de descuento** por cada factura de anticipo **emitida** de la
  misma OT y el mismo cliente: "Anticipo, factura 001-001-…", cantidad 1, su misma tasa de IVA y, en negativo, su total
  menos sus notas de crédito registradas (`invoice_items.advance_invoice_id`; origen, la factura de anticipo). Un anticipo
  ya acreditado entero no deja línea. `INVOICE_TOTAL_MISMATCH` se controla sobre las líneas de la OT, antes de los
  descuentos. La línea no se edita (`ADVANCE_LINE_NOT_EDITABLE`, 422) y desaparece con el borrador si este se elimina.
  En el siniestro, el anticipo del dueño solo baja de la factura del dueño y el de la aseguradora, de la suya (regla 22).
* **Bloqueos de la factura final:** un anticipo en borrador del cliente → `ADVANCE_INVOICE_DRAFT` (409): se emite o se
  elimina antes (P-3). Si los anticipos superan lo que la factura final tiene **a una misma tasa de IVA** →
  `ADVANCE_EXCEEDS_INVOICE` (422, con el excedente y la tasa en el mensaje): la base gravada de cada tasa no puede quedar
  negativa. Lo que sobra se acredita con una nota de crédito sobre la factura de anticipo (6.28; si estaba cobrada, nace
  un saldo a favor, 6.53).
* **Anticipo descontado** (regla 21): mientras la factura final que lo descuenta esté vigente (borrador o emitida), la
  factura de anticipo no se anula ni recibe notas de crédito, ni se anulan las que ya tenía (`ADVANCE_ALREADY_DEDUCTED`,
  409). Un anticipo emitido con saldo sin cobrar se descuenta igual: lo que falta se sigue debiendo en él (P-3).
* **Saldo a favor de un anticipo:** el que nace de una nota de crédito sobre una factura de anticipo guarda la OT
  (`client_credits.work_order_id`) y solo se aplica a facturas de esa OT (`CLIENT_CREDIT_OTHER_OPERATION`, 6.53). Con la
  OT cancelada, el anticipo no baja de nada: nota de crédito y devolución (regla 23).
* **Lista de anticipos** (`GET advance-invoices`, permiso `invoices.index`; regla 24): filtros `search` (número, cliente,
  RUC/CI u OT), `status`, `client_id`, `work_order_id` y `deducted` (`true` o `false`); cada fila trae `work_order`
  (código y estado), `deducted_in` (factura final vigente e importe descontado) y `age_days` (días desde la emisión, solo
  si está emitida y sin descontar). Sin alertas automáticas (P-8). Nada se da de baja solo.
* **Concurrencia** (regla 25): OT → facturas de anticipo de la OT (por id) → factura final. Emitir o anular una factura
  de anticipo bloquea primero su OT, porque MySQL comprueba la clave foránea de `invoices.work_order_id` al cambiar el
  estado; las guardas leen las líneas de descuento con `sharedLock` y en dos consultas (una subconsulta no hereda el
  bloqueo). Escenario `anticipo` de `tests/Manual/billing_concurrency.php`.
* **Datos:** migración `000117` (`invoices.kind` con el índice `work_order_id, kind`, e `invoice_items.advance_invoice_id`).
  Sin permisos ni series nuevas: la factura de anticipo usa el timbrado y la numeración de las facturas. El PDF es el de
  cualquier factura; la descripción de la línea identifica el anticipo. `InvoiceResource` y `ShowInvoiceResource` traen
  `kind`; `ShowInvoiceResource`, `deducted_in` en una factura de anticipo, y cada línea, `advance_invoice`.

## 6.55 Estado de cuenta y cobranza por aseguradora

Tareas ASE-01 y ASE-02 de la línea FCS, Fase 5 ([`diseno-ase.md`](diseno-ase.md), reglas 1 a 14, aprobado por el usuario
el 2026-12-22, historial 2.205). Implementado el 2026-12-22 (historial 2.206; `InsurerStatementService`).

* **Estado de cuenta** (`GET insurers/{insurer}/statement`, permiso `insurers.statement`, administrador y cajero;
  migración `000118` para los talleres existentes): el del cliente de la aseguradora (6.42), sin saldos propios, con los
  mismos `date_from`, `date_to` y `format` (`ClientStatementRequest`). Agrega `insurer` (`id`, `code`, `status`,
  `payment_term_days` y `billing_recipient`), `summary.payment_term_days`, `summary.aging` (al día, 1 a 30, 31 a 60, 61 a
  90 y más de 90 días de atraso, sobre las facturas pendientes, como `reports/receivables`) y `by_claim` (saldo, vencido y
  máximo atraso por siniestro; las facturas sin siniestro, en una fila con `claim: null` al final).
* **Siniestro por factura:** cada movimiento y cada factura pendiente trae `claim` (`id`, `code`, `claim_number`,
  `policy_number`, `plate` e `insured_name`, el dueño de la recepción) si la factura sale del reparto de un siniestro
  (`invoice.allocation.claim`); si no, `null`.
* **Archivos:** `estado-de-cuenta-aseguradora-{id}[_{desde}_{hasta}].csv|pdf`, con las columnas del siniestro, la
  antigüedad, el saldo por siniestro y la leyenda "Documento informativo, sin valor fiscal". No se envía por email. El PDF
  tiene el límite de 250 filas del estado de cuenta del cliente (6.42), y cuentan también las de "Saldo por siniestro".
* **Aseguradora inactiva:** tiene estado de cuenta. **Eliminada:** `404 RESOURCE_NOT_FOUND`; su cliente conserva el suyo
  (`clients/{id}/statement`).
* **Gestiones de cobranza** (6.43, sin tabla, campo ni permiso nuevos): las de la aseguradora se registran con su cliente.
  `GET collection-actions` acepta `recipient_type` (`customer` o `insurer`; otro valor, `VALIDATION_ERROR`), con el
  criterio de `reports/receivables`: el cliente de una aseguradora, también eliminada. Cada gestión trae
  `client.insurer` (`id`, `code` de la aseguradora vigente, o `null`) e `invoice.claim` (`id`, `code`, `claim_number`,
  `plate`, o `null`). La persona contactada se guarda como texto; la pantalla sugiere los contactos de la aseguradora,
  primero los de Facturación.
* **Recordatorio:** el aviso `collection_follow_up` de una gestión cuyo cliente tiene una aseguradora vigente enlaza a la
  aseguradora (`subject.type = insurer`); eliminada, vuelve a enlazar al cliente.
* **Lotes:** sin cambios en sus reglas (6.50). La ficha de la aseguradora lista los de su cliente y abre el alta con el
  pagador elegido (`/payment-batches/new?client_id=`). Las facturas pendientes de `reports/receivables` con `client_id`
  (y del estado de cuenta del cliente) traen `claim_number`, el número del siniestro que da la aseguradora.

## 6.56 Reporte de aseguradoras

Tarea ASE-03 de la línea FCS, Fase 5 ([`diseno-ase.md`](diseno-ase.md), reglas 15 a 24, aprobado por el usuario el
2026-12-22, historial 2.205). Implementado el 2026-12-23 (historial 2.207; `InsurerReportService`).

* **Endpoint:** `GET reports/insurers`, permiso `reports.insurers` (administrador y cajero; la migración `000118` lo creó
  con ASE-01). `date_from` y `date_to` (por defecto el mes en curso) e `insurer_id` opcional (`InsurersReportRequest`;
  otro valor, `VALIDATION_ERROR`). JSON, `?format=csv` y `?format=pdf` (`reporte-aseguradoras_{desde}_{hasta}`).
* **Universo (P-6):** los siniestros con la fecha del siniestro en el período, los de `reports/claims` sin filtro de
  estado. Una fila por aseguradora con siniestros en el período (`insurers`), también inactiva o eliminada
  (`insurer_status`: "Activa", "Inactiva" o "Eliminada"), y `totals` con `insurers_count`.
* **Volumen y montos:** siniestros en total, abiertos, cerrados y cancelados; los montos suman las filas de
  `reports/claims`, también las de los cancelados, y con el mismo período e `insurer_id` los totales coinciden con ese
  reporte. Sin IVA: presupuestado a la aseguradora y autorizado, `authorized_percentage` (autorizado ÷ presupuestado ×
  100, 2 decimales; `null` si lo presupuestado es cero) y `authorization_difference` (presupuestado − autorizado). Con
  IVA: facturado neto de notas de crédito, cobrado y saldo, solo de los siniestros del período. Lo cobrado es el de
  `reports/claims`: sin las retenciones, que bajan el saldo pero no son cobro.
* **Tiempo de autorización (P-7):** por cada presupuesto no cancelado con líneas a cargo de la aseguradora, los días
  corridos entre `insurer_sent_at` y `decided_at` de la autorización versión 1 del siniestro, de cualquier resultado.
  Sin fecha de envío o sin autorización, cuenta como "sin dato" (`authorization_without_data_count`). Promedio con 1
  decimal, mínimo y máximo; sin ninguno medido, `null`, nunca cero.
* **Días de cobro (P-8):** sobre las facturas emitidas a la aseguradora por los siniestros (las del bloque de facturación
  del resumen del siniestro), las de saldo cero miden los días corridos entre la emisión y la fecha más tardía de sus
  cobros, notas de crédito, retenciones y aplicaciones de saldo vigentes. Promedio con 1 decimal y cantidad medida; el
  plazo de pago de la aseguradora va al lado (`payment_term_days`, `null` el predeterminado). Las que tienen saldo no
  entran: `unsettled_invoices_count` y `unsettled_max_days_overdue` (atraso como en `reports/receivables`).
* **Motivos de rechazo:** las líneas parciales o no cubiertas de las autorizaciones vigentes de los presupuestos no
  cancelados de los siniestros, por motivo (`reason`, `reason_label`, `lines_count` y `budgeted_total`, sin IVA), en
  total (`rejection_reasons`) y por aseguradora (`rejection_reasons_by_insurer`), en el orden del enum. Las anteriores a
  SIN-03, sin motivo, van como "Sin motivo registrado" (`reason: null`), al final.
* **Por cobrar a hoy** (`receivables_as_of_today`): no depende del período. Los totales son los de
  `reports/receivables?recipient_type=insurer`, y cada aseguradora con saldo trae los de su cliente (saldo, vencido,
  tramos de antigüedad y máximo atraso), también si la aseguradora está eliminada. Con `insurer_id`, solo la suya.
* **Rentabilidad (P-9)** (`profitability`), solo con `work-orders.view-economics`; sin el permiso no viene en el JSON,
  el CSV ni el PDF. Sobre las OT no canceladas de las recepciones de los siniestros: venta, costo, margen y porcentaje
  del cierre económico (sin IVA), las OT sin cierre y las de costo incompleto. Es la OT entera, también la porción del
  dueño.
* **Sin siniestros en el período:** totales en cero, listas vacías y promedios y porcentajes en `null`.
* **Pantalla:** pestaña "Aseguradoras" de `/reports`, con el período y el filtro de aseguradora; cada aseguradora vigente
  enlaza a su ficha si se tiene `insurers.show`.

## 6.57 Revisión de integridad de un taller

Tarea VAL-05 de la línea FCS, Fase 6 ([`diseno-val.md`](diseno-val.md), aprobado por el usuario el 2026-12-23,
historial 2.208). Implementado el 2026-12-23 (historial 2.210; `IntegrityCheckService`, comando `integrity:check`). Sin
rutas, permisos ni `error_code`: es un comando de consola.

* **Comando:** `php artisan integrity:check`, sobre cada taller con base (activo, suspendido o dado de baja sin la base
  borrada), o uno con `--tenant=<id>`. Termina con código 1 si hay algún hallazgo, si el taller no existe o si una base
  no se pudo revisar. `claims:check-allocations` sigue igual.
* **Copia (`--database`):** exige `--tenant`. Revisa una copia restaurada del taller en lugar de su base, sin cambiar su
  registro en la central: la copia se activa solo en memoria. La base sigue la convención (`synctaller_`), termina en
  `_val`, existe y tiene tablas, y no es la del taller, la de otro taller, la central ni la de la conexión por defecto.
  El procedimiento está en el runbook de [producción](produccion.md#runbook-procedimientos-operativos), "Revisar la
  integridad de un taller".
* **Solo lectura:** cada taller se revisa en una transacción que siempre se revierte, con el motor en solo lectura
  (MySQL: `SET SESSION TRANSACTION READ ONLY`; SQLite: `query_only`). Una escritura falla.
* **Hallazgos y notas:** un hallazgo es un error de datos; una nota cuenta lo revisado y lo que es esperable o está
  permitido. La salida no lleva nombres de personas: ids, números de documento, fechas e importes.
* **Saldo:** el de cada factura emitida (`Invoice::balance()`) entre 0 y el total; una factura anulada sin cobros, notas
  de crédito, retenciones ni aplicaciones de saldo vigentes; y, por cliente, la suma de los saldos de sus facturas
  emitidas igual al saldo final de su estado de cuenta (`FinancialLedgerQuery`).
* **Reparto:** las invariantes de SIN-05 (`AllocationIntegrityService`), las mismas de `claims:check-allocations`.
* **Efectivo sin sesión:** cobros, pagos a proveedores y devoluciones de saldo a favor vigentes en efectivo, sin sesión
  de caja. Antes de la primera sesión del taller (`cash_sessions.opened_at`), esperables; después, con
  `cash.session_required` apagado, permitidos (D-07a, 6.41) y se informan; registrados desde que se encendió (la última
  modificación del ajuste guardado), hallazgos. El ajuste se lee de la base del taller, no de la configuración activa.
* **Copia del emisor (FAC-01, 6.10):** una factura no borrador o una nota de crédito sin `issuer_snapshot`, con fecha de
  emisión anterior o igual a la del primer documento que la tiene, es esperable (D-06b); posterior, un hallazgo.
