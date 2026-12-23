# Desarrollo

Cómo instalar el proyecto en una computadora y cómo correr los tests.

## Instalación en una computadora nueva

El detalle de cada variable de entorno y los datos de prueba están en el [`README.md`](../README.md) de la raíz y en `backend/.env.example`. Esta parte
separa lo que exige el proyecto de lo que es propio de cada instalación.

### Requisitos del proyecto

Valen en cualquier equipo.

| Requisito | Detalle |
|---|---|
| PHP | 8.5 (la del servidor; `composer.json` pide `^8.5`, historial 2.116) |
| Extensiones de PHP | `pdo_mysql`, `pdo_sqlite` y `sqlite3` (tests), `bcmath`, `mbstring`, `gd` (imágenes en PDF), `zip` (Composer), `fileinfo`, `openssl`, `curl`, `dom` |
| Composer | 2 |
| MySQL | 8, con base en `utf8mb4` |
| Node.js y npm | 22 o superior: el frontend y los scripts de la raíz |
| Git | Acceso al repositorio |

Sin `zip` en el PHP de consola, Composer clona los paquetes uno por uno y la instalación tarda muchísimo.

### Instalación

```bash
git clone https://github.com/rubenminarro/synctaller.git
cd synctaller
npm ci            # concurrently, para los scripts de la raíz
npm run setup     # composer install, npm ci del frontend, copia de los .env y APP_KEY
```

Completar `backend/.env`: conexión a MySQL, `ADMIN_PASSWORD`, `TEST_PASSWORD` y las variables que indica el `README.md`.
**Las contraseñas no van en el repositorio ni en esta documentación.**

Crear la base y sembrarla:

```sql
CREATE DATABASE synctaller CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE synctaller_central CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

```bash
cd backend
php artisan migrate --database=central --path=database/migrations/central   # base central (línea T): primero
php artisan tenants:register "Taller principal" 127.0.0.1 synctaller   # el taller del host de VITE_API_URL
php artisan migrate --seed     # solo sobre una base vacía; siembra en el taller registrado; tarda unos 15 s
php artisan storage:link       # fotos, firmas y logo
cd ..
npm test                       # backend y frontend en verde
npm run dev                    # API en :8000, cola y SPA en :5173
```

`frontend/.env` define `VITE_API_URL` (por defecto `http://127.0.0.1:8000/api`). CORS y Sanctum solo admiten el origen de
`FRONTEND_URL` y `SANCTUM_STATEFUL_DOMAINS` de `backend/.env` (por defecto `http://localhost:5173`).

### Actualizar un equipo ya instalado

```bash
git pull
cd backend && composer install && php artisan migrate
php artisan migrate --database=central --path=database/migrations/central   # crear antes synctaller_central si no existe
php artisan tenants:register "Taller principal" 127.0.0.1 synctaller   # una sola vez, desde T2 paso 2 (falla si ya existe)
php artisan db:seed --class=RolesAndPermissionsSeeder   # si la entrega agregó permisos
cd ../frontend && npm ci
```

**Al pasar a T3, paso 4** (historial 2.96), una sola vez: la cola y la cache pasan de `synctaller` a la central. **Antes**
del `git pull`, con el código anterior, vaciar la cola vieja (`php artisan queue:work --stop-when-empty`): el código
nuevo ya no la lee, y el paquete borraría sus jobs porque no traen taller. Después, el `migrate --database=central` de
arriba crea las tablas nuevas. El historial de `failed_jobs` queda en `synctaller` hasta T5, paso 2.

**Al pasar a T5, paso 2** (historial 2.102): el `migrate` de arriba borra de `synctaller` las tablas `jobs`,
`job_batches`, `failed_jobs`, `cache` y `cache_locks`, que ya viven en la central. Si `failed_jobs` de `synctaller` tiene
filas que interesen, revisarlas **antes** del `git pull`; después ya no están.

| No usar | Motivo |
|---|---|
| `npm install` dentro de `frontend/` | Reescribe `package-lock.json` y separa los equipos: usar `npm ci` |
| `php artisan config:cache` en desarrollo | Los tests correrían contra MySQL y podrían borrar la base |
| `migrate:fresh`, `migrate:refresh`, `db:wipe` | Borran todos los datos |

### Procesos para los avisos

Sin ellos, los avisos quedan `pending` y los recordatorios no se generan.

```bash
php artisan queue:work      # envía los avisos
php artisan schedule:run    # cada minuto
```

En desarrollo, `MAIL_MAILER=log` escribe los emails en `storage/logs/laravel.log`.

### Particularidades de una instalación local

**No son requisitos del proyecto.** Describen los equipos de desarrollo usados hasta ahora, y otro equipo puede ser distinto.

| Tema | Situación conocida |
|---|---|
| Sistema | Windows con Laragon |
| Servidor de la API | `php artisan serve` en `127.0.0.1:8000` (`npm run dev`). Laragon no crea un vhost para `backend/public`; si se usa uno manual, Nginx y no Apache: con Apache, requests concurrentes corrían sin el `.env` (deuda #12) |
| Ruta | `C:\laragon\www\synctaller` |
| OPcache | Activado en una de las notebooks y apagado en la otra. Acelera las respuestas y no afecta a los tests |
| Requests concurrentes | El servidor de `artisan serve` atiende uno por vez; `PHP_CLI_SERVER_WORKERS` en `backend/.env` permite más |
| `pdo_sqlite` deshabilitado | `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit` |
| Scheduler en Windows | Programador de tareas, cada 1 minuto |
| PowerShell 5.1 | No editar archivos con `Get-Content`/`Set-Content`: corrompen UTF-8 |

### Comprobar la instalación

| Comprobación | Resultado esperado |
|---|---|
| `php artisan test` | Todos en verde |
| `php artisan migrate:status` | Todas las migraciones en `Ran` |
| `php artisan migrate:status --database=central --path=database/migrations/central` | Las de `tenants`, la cola y la cache, y el registro de `tenants:migrate` en `Ran` |
| `GET /api/branding` | 200 (`404 TENANT_NOT_FOUND` si falta registrar el taller del host) |
| Login en el frontend | Entra con un usuario sembrado |

## Tests

### Ejecutar

Desde la raíz:

```bash
npm test               # backend y frontend
npm run lint           # Pint (--test) y ESLint
npm run build          # tsc -b y build del frontend
```

Backend, desde `backend/`:

```bash
php artisan test                                  # suite completa, unos 6 minutos
php artisan test tests/Feature/Claims             # una carpeta
php artisan test --filter=test_nombre             # un test
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit   # si pdo_sqlite está deshabilitado
```

**No correr dos ejecuciones a la vez:** comparten `backend/database/testing.sqlite`.

Frontend, desde `frontend/`: `npm test`, `npm run lint` y `npm run build`.

La CI (`.github/workflows/ci.yml`) corre lo mismo en cada push y pull request, por separado para cada app y solo si cambió
su carpeta.

### Cómo está armada la suite

* SQLite en archivo (`database/testing.sqlite`): migra y siembra roles y permisos una vez por ejecución, y cada test corre en una
  transacción.
* Todo test corre en un taller de prueba (`Tests\TestCase`, historial 2.93): registrado en la base central
  (`database/testing-central.sqlite`, migrada una vez por ejecución) con el host de `APP_URL` y activado antes que
  RefreshDatabase. Los tests con varios talleres (`tests/Feature/Tenancy`) usan `Tests\Concerns\UsesTenantDatabases`, con
  una base extra por taller (`database/testing-tenant-{nombre}.sqlite`).
* No necesita red: `phpunit.xml` fija `EMAIL_DNS_CHECK=false`, y `uncompromised()` se simula con `Http::fake`.
* Cola `sync` y mail `array`; `Mail::fake()` para verificar envíos. Para probar el worker (historial 2.96), la cola
  `database` de la central, que comparte la transacción del test, y `queue:work --once` en el mismo proceso
  (`TenantQueueTest`). Si el test guarda en la cache entre talleres, también la cache `database` de la central: la
  `array` se vacía en cada cambio de taller (`ReminderCommandTest`, historial 2.97).

### Cobertura por carpeta

Contado el 2026-12-23: 977 tests (sin el `ExampleTest` de la plantilla, que se quitó al crear el monorepo). Las cifras
son métodos de test: PHPUnit informó 774 corridas para 772 métodos (CI de FAC-02, `a8a67ce`), porque un test con data provider corre una vez por caso
(`TenantStorageTest`, desde T4). La relación con cada módulo está en [Módulos](modulos.md).

| Carpeta | Tests | Carpeta | Tests |
|---|---|---|---|
| `Access` | 26 | `Maintenance` | 7 |
| `Audit` | 8 | `MasterData` | 31 |
| `Auth` | 14 | `Notifications` | 17 |
| `Budgets` | 32 | `Parts` | 30 |
| `Claims` | 94 | `Payments` | 15 |
| `Clients` | 27 | `Preferences` | 7 |
| `Deliveries` | 14 | `Purchases` | 16 |
| `Documents` | 11 | `Receptions` | 48 |
| `Http` | 15 | `Reports` | 19 |
| `Insurers` | 18 | `Roles` | 2 |
| `Inventory` | 25 | `Seeders` | 12 |
| `Invoices` | 84 | `Services` | 23 |
| `Settings` | 35 | `Vehicles` | 6 |
| `WorkOrderParts` | 33 | `WorkOrders` | 19 |
| `Tenancy` | 139 | `Cash` | 18 |
| `Uploads` | 23 | `Monitoring` | 16 |
| `OperationApprovals` | 12 | `Collections` | 12 |
| `PaymentSettlements` | 47 | `BankAccounts` | 7 |
| `ClientCredits` | 8 | `Integrity` | 7 |

### Criterios para tests nuevos

| Regla | Motivo |
|---|---|
| Permisos: probar con un rol propio | El administrador pasa todo por `Gate::before` y un nombre mal escrito no se nota |
| Un test debe fallar sin su corrección | Comprobarlo una vez. Dos tests de horario pasaban también con el error |
| Horarios: simular un instante absoluto en UTC | "Las 22:00" en la zona de la aplicación pasaría también con la zona equivocada |
| Archivos subidos: usar archivos reales | `UploadedFile::fake()` informa el tipo según la extensión |
| Nuevo estado en un enum: agregar su escenario | Y su verificación en `DatabaseSeederTest` |

### Lo que la suite no cubre

| Tema | Cómo se verifica |
|---|---|
| Concurrencia real | Solo en MySQL: `tests/Manual/document_sequence_concurrency.php` (una serie de códigos) y `tests/Manual/billing_concurrency.php` (emisión, pagos, recibos, reparto, caja, acreditación de cobros, liquidaciones de tarjeta, lotes de pago, conciliación contra el extracto y saldos a favor, sobre un taller de demostración propio; la CI lo corre en `backend-mysql`, historial 2.158) |
| Volumen de los reportes de saldos | `tests/Manual/receivables_volume.php`, en MySQL y sobre un taller de demostración propio: carga hasta 50 000 facturas y mide tiempo y memoria de cada endpoint (historial 2.212) |
| Migraciones en MySQL | A mano: los nombres de índices largos no fallan en SQLite |
| Gráficos del frontend | `ChartCanvas.test.tsx` prueba la configuración con Chart.js simulado (jsdom no dibuja en canvas). El dibujo se revisa en un navegador; con Chrome headless, emulando `prefers-reduced-motion: reduce` (historial 2.121) |
| Antivirus real (ClamAV) | La suite usa un `clamd` simulado (`tests/Fixtures/fake-clamd.php`). Con el real: `clamav/clamav` en Docker y el archivo EICAR (historial 2.119) |
| Alertas por Resend y Better Stack | La suite usa el mailer `array` y `Http::fake`. El envío real y los latidos se probaron en el servidor ([producción](produccion.md#paso-7-fase-c-en-el-servidor-hecho)) |
