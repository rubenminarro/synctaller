<?php

namespace Database\Seeders;

use App\Models\Service;
use App\Models\ServiceCategory;
use App\Services\ServiceCatalogService;
use Illuminate\Database\Seeder;

/**
 * Servicio inactivo de ejemplo, solo en la demo (historial 2.116): "Lavado de motor" no se ofrece en los presupuestos.
 * Los servicios del catálogo los siembra CatalogSeeder.
 */
class ServiceSeeder extends Seeder
{
    public function run(ServiceCatalogService $serviceCatalogService): void
    {
        if (Service::withTrashed()->where('name', 'Lavado de motor')->exists()) {
            return;
        }

        $category = ServiceCategory::where('code', 'general')->firstOrFail();

        $service = $serviceCatalogService->create([
            'service_category_id' => $category->id,
            'name' => 'Lavado de motor',
            'standard_price' => 70000,
            'estimated_hours' => 1,
        ]);

        $serviceCatalogService->deactivate($service);
    }
}
