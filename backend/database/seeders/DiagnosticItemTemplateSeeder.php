<?php

namespace Database\Seeders;

use App\Enums\Severity;
use App\Models\DiagnosticItemTemplate;
use App\Models\ServiceCategory;
use App\Services\DiagnosticItemTemplateService;
use Illuminate\Database\Seeder;

/**
 * Plantilla de diagnóstico inactiva de ejemplo, solo en la demo (historial 2.116): "Carburador" ya no se ofrece en
 * diagnósticos nuevos. Las plantillas del catálogo, que incluyen cada título de DiagnosticItemSeeder, las siembra
 * CatalogSeeder.
 */
class DiagnosticItemTemplateSeeder extends Seeder
{
    public function run(DiagnosticItemTemplateService $templateService): void
    {
        if (DiagnosticItemTemplate::where('title', 'Carburador')->exists()) {
            return;
        }

        $template = $templateService->create([
            'service_category_id' => ServiceCategory::where('code', 'mechanical')->value('id'),
            'title' => 'Carburador',
            'description' => 'Revisar mezcla y ralentí del carburador.',
            'severity' => Severity::MEDIUM->value,
            'requires_repair' => true,
            'requires_replacement' => false,
            'estimated_time' => 120,
            'recommendation' => 'Limpiar y regular el carburador.',
        ]);

        $templateService->deactivate($template);
    }
}
