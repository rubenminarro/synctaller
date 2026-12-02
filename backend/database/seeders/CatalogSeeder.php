<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\CheckListItem;
use App\Models\DiagnosticItemTemplate;
use App\Models\MaintenancePlan;
use App\Models\PartCategory;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\VehicleModel;
use App\Services\DiagnosticItemTemplateService;
use App\Services\ServiceCatalogService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo inicial del taller (historial 2.116; reglas 6.35): marcas y modelos, categorías de servicio, servicios,
 * plantillas de diagnóstico, planes de mantenimiento, checklist de recepción y categorías de repuestos. Los datos están
 * versionados en `database/data/catalog`, cada ítem con una clave estable.
 *
 * Es un punto de partida editable: solo agrega lo que falta y nunca modifica ni borra lo del taller. La tabla
 * `catalog_seeds` registra cada clave ya sembrada; una clave registrada no se vuelve a crear aunque el taller haya
 * renombrado, desactivado o borrado el registro. Si la clave es nueva pero el taller ya tiene un registro con el mismo
 * nombre (lo cargó a mano), se adopta ese registro sin tocarlo. Un ítem cuyo padre no está disponible (la marca de un
 * modelo, por ejemplo, borrada por el taller) se omite sin registrarse.
 *
 * Corre en el alta (`tenants:create`), en la resincronización (`tenants:seed --catalog`) y en `DatabaseSeeder`.
 */
class CatalogSeeder extends Seeder
{
    /** @var array<string, int|null> clave => id del registro sembrado o adoptado */
    private array $seeded = [];

    private int $created = 0;

    private int $adopted = 0;

    public function run(ServiceCatalogService $services, DiagnosticItemTemplateService $templates): void
    {
        DB::transaction(function () use ($services, $templates) {
            $this->seeded = DB::table('catalog_seeds')->pluck('record_id', 'key')->all();

            $this->serviceCategories();
            $this->vehicles();
            $this->services($services);
            $this->diagnosticTemplates($templates);
            $this->maintenancePlans();
            $this->checkList();
            $this->partCategories();
        });
    }

    /**
     * @return array{created: int, adopted: int}
     */
    public function summary(): array
    {
        return ['created' => $this->created, 'adopted' => $this->adopted];
    }

    public static function data(string $name): array
    {
        return require database_path("data/catalog/{$name}.php");
    }

    private function serviceCategories(): void
    {
        foreach (self::data('service_categories') as $code => $name) {
            $this->seed("service_category:{$code}", 'service_categories',
                fn () => ServiceCategory::withTrashed()->where('code', $code)->value('id'),
                fn () => ServiceCategory::create(['code' => $code, 'name' => $name])->id);
        }
    }

    private function vehicles(): void
    {
        $models = self::data('vehicle_models');

        foreach (self::data('brands') as $brandKey => $brandName) {
            $this->seed("brand:{$brandKey}", 'brands',
                fn () => Brand::withTrashed()->where('name', $brandName)->value('id'),
                fn () => Brand::create(['name' => $brandName])->id);

            $brandId = $this->available("brand:{$brandKey}", Brand::class);

            foreach ($models[$brandKey] ?? [] as $modelKey => $modelName) {
                if ($brandId === null) {
                    continue;
                }

                // El nombre del modelo es único en toda la tabla, no solo en la marca.
                $this->seed("vehicle_model:{$brandKey}/{$modelKey}", 'vehicle_models',
                    fn () => VehicleModel::withTrashed()->where('name', $modelName)->value('id'),
                    fn () => VehicleModel::create(['brand_id' => $brandId, 'name' => $modelName])->id);
            }
        }
    }

    private function services(ServiceCatalogService $services): void
    {
        foreach (self::data('services') as $key => [$category, $name, $price, $hours]) {
            $categoryId = $this->available("service_category:{$category}", ServiceCategory::class);

            if ($categoryId === null) {
                continue;
            }

            $this->seed("service:{$key}", 'services',
                fn () => Service::withTrashed()->where('name', $name)->value('id'),
                fn () => $services->create([
                    'service_category_id' => $categoryId,
                    'name' => $name,
                    'standard_price' => $price,
                    'estimated_hours' => $hours,
                ])->id);
        }
    }

    private function diagnosticTemplates(DiagnosticItemTemplateService $templates): void
    {
        foreach (self::data('diagnostic_item_templates') as $key => [$category, $title, $description, $severity, $repair, $replacement, $minutes, $recommendation]) {
            $this->seed("diagnostic_template:{$key}", 'diagnostic_item_templates',
                fn () => DiagnosticItemTemplate::withTrashed()->where('title', $title)->value('id'),
                fn () => $templates->create([
                    // Sin la categoría (el taller la borró), la plantilla queda general.
                    'service_category_id' => $this->available("service_category:{$category}", ServiceCategory::class),
                    'title' => $title,
                    'description' => $description,
                    'severity' => $severity,
                    'requires_repair' => $repair,
                    'requires_replacement' => $replacement,
                    'estimated_time' => $minutes,
                    'recommendation' => $recommendation,
                ])->id);
        }
    }

    private function maintenancePlans(): void
    {
        foreach (self::data('maintenance_plans') as $key => [$name, $service, $km, $days, $description]) {
            $this->seed("maintenance_plan:{$key}", 'maintenance_plans',
                fn () => MaintenancePlan::where('name', $name)->value('id'),
                fn () => MaintenancePlan::create([
                    'name' => $name,
                    'description' => $description,
                    // Sin el servicio (el taller lo borró), el plan queda sin servicio asociado: la columna lo admite.
                    'service_id' => $this->available("service:{$service}", Service::class),
                    'interval_km' => $km,
                    'interval_days' => $days,
                    'is_active' => true,
                ])->id);
        }
    }

    private function checkList(): void
    {
        foreach (self::data('check_list_items') as $key => [$name, $type, $required, $categories]) {
            $this->seed("checklist_item:{$key}", 'check_list_items',
                fn () => CheckListItem::withTrashed()->where('name', $name)->value('id'),
                fn () => CheckListItem::create(['name' => $name, 'type' => $type, 'required' => $required, 'is_active' => true])->id);

            $itemId = $this->available("checklist_item:{$key}", CheckListItem::class);

            foreach ($categories as $category) {
                $categoryId = $this->available("service_category:{$category}", ServiceCategory::class);

                if ($itemId === null || $categoryId === null) {
                    continue;
                }

                $link = ['check_list_item_id' => $itemId, 'service_category_id' => $categoryId];

                $this->seed("checklist_link:{$key}/{$category}", 'check_list_item_service_category',
                    fn () => DB::table('check_list_item_service_category')->where($link)->value('id'),
                    fn () => DB::table('check_list_item_service_category')->insertGetId($link + ['created_at' => now(), 'updated_at' => now()]));
            }
        }
    }

    private function partCategories(): void
    {
        foreach (self::data('part_categories') as $key => [$name, $description]) {
            $this->seed("part_category:{$key}", 'part_categories',
                fn () => PartCategory::where('name', $name)->value('id'),
                fn () => PartCategory::create(['name' => $name, 'description' => $description, 'is_active' => true])->id);
        }
    }

    /**
     * Siembra un ítem si su clave no está registrada: adopta el registro existente que devuelve `$find` o crea uno con
     * `$create`, y registra la clave.
     *
     * @param  Closure(): (int|null)  $find
     * @param  Closure(): int  $create
     */
    private function seed(string $key, string $table, Closure $find, Closure $create): void
    {
        if (array_key_exists($key, $this->seeded)) {
            return;
        }

        $id = $find();

        if ($id !== null) {
            $this->adopted++;
        } else {
            $id = $create();
            $this->created++;
        }

        DB::table('catalog_seeds')->insert(['key' => $key, 'table' => $table, 'record_id' => $id, 'seeded_at' => now()]);
        $this->seeded[$key] = (int) $id;
    }

    /**
     * El id del registro de una clave sembrada, si sigue en el taller sin borrar; si no, `null`.
     *
     * @param  class-string<Model>  $model
     */
    private function available(string $key, string $model): ?int
    {
        $id = $this->seeded[$key] ?? null;

        return $id !== null && $model::whereKey($id)->exists() ? $id : null;
    }
}
