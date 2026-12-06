<?php

namespace Tests\Feature\Seeders;

use App\Models\Brand;
use App\Models\CheckListItem;
use App\Models\MaintenancePlan;
use App\Models\PartCategory;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\VehicleModel;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Catálogo inicial (historial 2.116; reglas 6.35): un punto de partida editable. Solo agrega lo que falta y nunca
 * modifica ni borra lo del taller; una clave ya sembrada no vuelve aunque el taller renombre, desactive o borre su
 * registro. Cada test falla si se quita la protección que cubre.
 */
class CatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    /** Lo que trae `database/data/catalog`, por tabla. */
    private const COUNTS = [
        'service_categories' => 5,
        'brands' => 25,
        'vehicle_models' => 250,
        'services' => 17,
        'diagnostic_item_templates' => 43,
        'maintenance_plans' => 3,
        'check_list_items' => 23,
        'check_list_item_service_category' => 23,
        'part_categories' => 9,
    ];

    public function test_it_seeds_the_whole_catalog_once_and_records_each_key(): void
    {
        $this->seed(CatalogSeeder::class);

        $this->assertSame(self::COUNTS, $this->counts());
        $this->assertSame(array_sum(self::COUNTS), DB::table('catalog_seeds')->count());

        // Las relaciones salen de las claves: el plan apunta a su servicio y el ítem del checklist a su categoría.
        $this->assertSame('Cambio de aceite y filtro', MaintenancePlan::where('name', 'Cambio de aceite')->sole()->service->name);
        $this->assertSame(['general'], CheckListItem::where('name', 'Seguro vigente')->sole()->serviceCategories->pluck('code')->all());
        $this->assertSame('Toyota', VehicleModel::where('name', 'Hilux')->sole()->brand->name);

        // Los servicios salen por su Service: con código de la serie y activos.
        $this->assertSame(0, Service::where('code', 'not like', 'SRV-%')->count());
        $this->assertSame(['active'], DB::table('services')->distinct()->pluck('status')->all());

        $this->seed(CatalogSeeder::class);

        $this->assertSame(self::COUNTS, $this->counts(), 'La segunda corrida no agrega nada.');
    }

    public function test_what_the_workshop_renamed_deactivated_or_deleted_does_not_come_back(): void
    {
        $this->seed(CatalogSeeder::class);

        Brand::where('name', 'Toyota')->update(['name' => 'TOYOTA']);
        Service::where('name', 'Cambio de batería')->update(['standard_price' => 65000]);
        Service::where('name', 'Pulido y encerado')->sole()->delete();
        PartCategory::where('name', 'Neumáticos')->delete();
        MaintenancePlan::where('name', 'Rotacion de neumaticos')->delete();
        CheckListItem::where('name', 'Seguro vigente')->sole()->serviceCategories()->detach();

        $this->seed(CatalogSeeder::class);

        // Con lower(): en MySQL (utf8mb4_unicode_ci) `name = 'Toyota'` también encuentra `TOYOTA`.
        $this->assertSame(['TOYOTA'], Brand::whereRaw('lower(name) = ?', ['toyota'])->pluck('name')->all(), 'Renombrada: no se vuelve a crear.');
        $this->assertSame('65000.00', (string) Service::where('name', 'Cambio de batería')->value('standard_price'));
        $this->assertFalse(Service::where('name', 'Pulido y encerado')->exists());
        $this->assertFalse(PartCategory::where('name', 'Neumáticos')->exists(), 'Borrada de verdad: tampoco vuelve.');
        $this->assertFalse(MaintenancePlan::where('name', 'Rotacion de neumaticos')->exists());
        $this->assertSame(0, CheckListItem::where('name', 'Seguro vigente')->sole()->serviceCategories()->count());
    }

    public function test_it_adopts_what_the_workshop_already_had_without_changing_it(): void
    {
        $general = ServiceCategory::create(['code' => 'general', 'name' => 'Varios']);
        $brand = Brand::create(['name' => 'Toyota']);
        $plan = MaintenancePlan::create(['name' => 'Cambio de aceite', 'interval_km' => 7000, 'is_active' => false]);

        $this->seed(CatalogSeeder::class);

        $this->assertSame(self::COUNTS, $this->counts(), 'Adoptados, no duplicados.');
        $this->assertSame('Varios', $general->fresh()->name);
        $this->assertSame(7000, $plan->fresh()->interval_km);
        $this->assertNull($plan->fresh()->service_id);
        $this->assertSame($brand->id, DB::table('catalog_seeds')->where('key', 'brand:toyota')->value('record_id'));
        $this->assertSame(10, $brand->vehicleModels()->count(), 'Los modelos de una marca adoptada se agregan.');
    }

    public function test_a_new_catalog_item_reaches_an_existing_workshop(): void
    {
        $this->seed(CatalogSeeder::class);

        // Como si el ítem se hubiera agregado a los datos después de la primera siembra.
        PartCategory::where('name', 'Filtros')->delete();
        DB::table('catalog_seeds')->where('key', 'part_category:filtros')->delete();

        $this->seed(CatalogSeeder::class);

        $this->assertTrue(PartCategory::where('name', 'Filtros')->exists());
        $this->assertSame(array_sum(self::COUNTS), DB::table('catalog_seeds')->count());
    }

    public function test_a_new_category_link_reaches_an_item_the_workshop_already_has(): void
    {
        $this->seed(CatalogSeeder::class);

        // Como las luces principales, que no tenían categoría y se vincularon a Electricidad (historial 2.132).
        $lights = CheckListItem::where('name', 'Luces principales funcionan')->sole();
        $lights->serviceCategories()->detach();
        DB::table('catalog_seeds')->where('key', 'checklist_link:luces-principales/electrical')->delete();

        $this->seed(CatalogSeeder::class);

        $this->assertSame(['electrical'], $lights->fresh()->serviceCategories->pluck('code')->all());
        $this->assertSame(1, CheckListItem::where('name', 'Luces principales funcionan')->count(), 'El ítem no se duplica.');
    }

    public function test_items_whose_parent_the_workshop_deleted_are_skipped_without_being_recorded(): void
    {
        Brand::create(['name' => 'Toyota'])->delete();

        $this->seed(CatalogSeeder::class);

        $this->assertSame(0, VehicleModel::where('name', 'Hilux')->count());
        $this->assertFalse(DB::table('catalog_seeds')->where('key', 'like', 'vehicle_model:toyota/%')->exists());
        $this->assertSame(240, VehicleModel::count());
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return collect(array_keys(self::COUNTS))->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }
}
