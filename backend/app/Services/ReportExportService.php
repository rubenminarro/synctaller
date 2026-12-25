<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Exporta los reportes de ReportService a CSV o PDF (FASE 24) sin recalcular:
 * el array del reporte se recorre y se convierte en secciones (un resumen de
 * valores sueltos y una tabla por cada lista de filas).
 */
class ReportExportService
{
    /**
     * Etiquetas en español de las claves de los reportes. Las que no estén
     * se muestran con la clave legible ("invoices_count" → "Invoices count").
     */
    private const LABELS = [
        'totals' => 'Totales',
        'invoices_count' => 'Facturas',
        'total' => 'Total',
        'exempt' => 'Exentas',
        'taxed_5' => 'Gravadas 5%',
        'taxed_10' => 'Gravadas 10%',
        'iva_5' => 'IVA 5%',
        'iva_10' => 'IVA 10%',
        'discount' => 'Descuentos',
        'average_ticket' => 'Ticket promedio',
        'by_period' => 'Por período',
        'period' => 'Período',
        'by_condition' => 'Por condición',
        'condition' => 'Condición',
        'collected' => 'Cobrado',
        'payments_count' => 'Pagos',
        'by_method' => 'Por medio de pago',
        'method' => 'Medio',
        'label' => 'Descripción',
        'cancelled' => 'Anuladas',
        'credit_notes' => 'Notas de crédito',
        'credit_notes_count' => 'Notas de crédito',
        'net_total' => 'Total neto de notas de crédito',
        'withholdings' => 'Retenciones',
        'withholdings_count' => 'Retenciones',
        'vat' => 'IVA',
        'income' => 'Renta',
        'budgets_count' => 'Presupuestos',
        'by_status' => 'Por estado',
        'status' => 'Estado',
        'approval_rate' => 'Tasa de aprobación (%)',
        'work_orders_count' => 'Órdenes de trabajo',
        'sale_labor' => 'Venta mano de obra',
        'sale_parts' => 'Venta repuestos',
        'sale_total' => 'Venta total',
        'cost_parts' => 'Costo repuestos',
        'cost_labor' => 'Costo mano de obra',
        'commission_total' => 'Comisiones',
        'cost_total' => 'Costo total',
        'gross_margin' => 'Margen bruto',
        'margin_percentage' => 'Margen (%)',
        'incomplete_cost_count' => 'OT con costo incompleto',
        'lowest_margin' => 'Menor margen',
        'highest_margin' => 'Mayor margen',
        'work_order_id' => 'ID OT',
        'work_order_code' => 'OT',
        'is_cost_complete' => 'Costo completo',
        'mechanics' => 'Mecánicos',
        'mechanic_id' => 'ID mecánico',
        'employee_code' => 'Legajo',
        'full_name' => 'Nombre',
        'work_orders_as_responsible' => 'OT como responsable',
        'jobs_completed' => 'Trabajos',
        'labor_sale_attributed' => 'Venta atribuida',
        'hours_logged' => 'Horas',
        'labor_cost' => 'Costo de mano de obra',
        'stock_value' => 'Valor del stock',
        'below_minimum' => 'Bajo mínimo',
        'part_id' => 'ID repuesto',
        'part_code' => 'Código',
        'name' => 'Nombre',
        'minimum_stock' => 'Stock mínimo',
        'quantity_on_hand' => 'Existencia',
        'quantity_available' => 'Disponible',
        'top_consumed' => 'Más consumidos',
        'quantity' => 'Cantidad',
        'cost' => 'Costo',
        'movements_by_type' => 'Movimientos por tipo',
        'type' => 'Tipo',
        'movements_count' => 'Movimientos',
        'total_cost' => 'Costo total',
        'new_clients' => 'Clientes nuevos',
        'top_clients' => 'Clientes que más facturan',
        'client_id' => 'ID cliente',
        'receivables' => 'Por cobrar',
        'clients' => 'Clientes',
        'phone' => 'Teléfono',
        'balance' => 'Saldo',
        'oldest_due_date' => 'Vencimiento más antiguo',
        'top_vehicles' => 'Vehículos con más visitas',
        'vehicle_id' => 'ID vehículo',
        'plate' => 'Placa',
        'visits' => 'Visitas',
        // Cuentas por cobrar y siniestros (M11).
        'as_of' => 'Al',
        'by_recipient' => 'Por destinatario',
        'recipient_type' => 'Tipo de destinatario',
        'recipient_label' => 'Destinatario',
        'document_number' => 'Documento',
        'overdue' => 'Vencido',
        'not_overdue' => 'No vencido',
        'days_1_30' => '1 a 30 días',
        'days_31_60' => '31 a 60 días',
        'days_61_90' => '61 a 90 días',
        'days_over_90' => 'Más de 90 días',
        'max_days_overdue' => 'Máximo de días vencido',
        'invoices' => 'Facturas',
        'invoice_id' => 'ID factura',
        // Documentos sin copia del emisor (FAC-01).
        'credit_note_id' => 'ID nota de crédito',
        'customer_name' => 'Cliente',
        'stamp_number' => 'Timbrado',
        'invoice_number' => 'Factura',
        'number' => 'Número',
        'issue_date' => 'Emisión',
        'due_date' => 'Vencimiento',
        'days_overdue' => 'Días vencido',
        'claim_code' => 'Siniestro',
        'paid_total' => 'Cobrado',
        'credited_total' => 'Acreditado',
        'withheld_total' => 'Retenido',
        'withheld' => 'Retenido',
        'claims_count' => 'Siniestros',
        'claims' => 'Siniestros',
        'claim_id' => 'ID siniestro',
        'code' => 'Código',
        'claim_number' => 'Número de siniestro',
        'insurer_name' => 'Aseguradora',
        'loss_date' => 'Fecha del siniestro',
        'deductible_amount' => 'Deducible',
        'budgeted_insurer' => 'Presupuestado a la aseguradora',
        'authorized_total' => 'Autorizado',
        'accepted_owner_amount' => 'Aceptado por el dueño',
        'allocated_insurer' => 'Repartido a la aseguradora',
        'allocated_owner' => 'Repartido al dueño',
        'allocated_workshop' => 'Absorbido por el taller',
        'invoiced_insurer' => 'Facturado neto a la aseguradora',
        'collected_insurer' => 'Cobrado a la aseguradora',
        'balance_insurer' => 'Saldo de la aseguradora',
        'invoiced_customer' => 'Facturado neto al cliente',
        'collected_customer' => 'Cobrado al cliente',
        'balance_customer' => 'Saldo del cliente',
        'alerts_count' => 'Alertas',
        // Acreditación de los cobros (CON-05).
        'id' => 'ID',
        'amount' => 'Importe',
        'count' => 'Cantidad',
        'date' => 'Fecha',
        'reference' => 'Referencia',
        'payer' => 'Pagador',
        'description' => 'Descripción',
        'type_label' => 'Tipo',
        'method_label' => 'Medio',
        'status_label' => 'Estado',
        'age_label' => 'Antigüedad',
        'unsettled_count' => 'Sin acreditar (cantidad)',
        'unsettled_amount' => 'Sin acreditar',
        'awaiting_approval_count' => 'En aprobación (cantidad)',
        'awaiting_approval_amount' => 'En aprobación',
        'rejected_count' => 'Rechazadas a anular (cantidad)',
        'rejected_amount' => 'Rechazadas a anular',
        'unreconciled_count' => 'Sin conciliar (cantidad)',
        'unreconciled_amount' => 'Sin conciliar',
        'unregistered_count' => 'Partidas sin registro (cantidad)',
        'unregistered_amount' => 'Partidas sin registro',
        'unsettled_by_age' => 'Sin acreditar por antigüedad',
        'unsettled_by_method' => 'Sin acreditar por medio',
        'unsettled' => 'Sin acreditar',
        'awaiting_approval' => 'En aprobación',
        'rejected' => 'Rechazadas a anular',
        'unreconciled_by_account' => 'Sin conciliar por cuenta',
        'unreconciled' => 'Acreditado sin conciliar',
        'unregistered_lines' => 'Partidas del extracto sin registro',
        'payment_id' => 'ID cobro',
        'payment_batch_id' => 'ID lote',
        'pending_days' => 'Días pendiente',
        'bank_account_id' => 'ID cuenta',
        'bank_account_name' => 'Cuenta',
        'credited_on' => 'Acreditación',
        'credited_amount' => 'Acreditado',
        'difference_amount' => 'Diferencia',
        'difference_reason' => 'Motivo de la diferencia',
        'requested_at' => 'Pedida el',
        'requested_by' => 'Pedida por',
        'approved_by' => 'Aprobada por',
        'rejected_on' => 'Rechazada el',
        'rejected_by' => 'Rechazada por',
        'rejection_reason' => 'Motivo del rechazo',
        'days_since_rejection' => 'Días desde el rechazo',
        'days_unreconciled' => 'Días sin conciliar',
        'oldest_credited_on' => 'Acreditación más antigua',
        'last_reconciled_until' => 'Conciliada hasta',
        'bank_reconciliation_id' => 'ID conciliación',
        'reconciliation_period' => 'Período de la conciliación',
        'reconciliation_status_label' => 'Estado de la conciliación',
        'statement_date' => 'Fecha en el extracto',
        'card_settlements_count' => 'Liquidaciones',
        'card_settlement_id' => 'ID liquidación',
        'card_settlements' => 'Liquidaciones de tarjeta',
        'by_processor' => 'Por procesadora',
        'processor_name' => 'Procesadora',
        'document_date' => 'Fecha del documento',
        'gross_amount' => 'Bruto',
        'commission_amount' => 'Comisión',
        'commission_vat_amount' => 'IVA de la comisión',
        'vat_withholding_amount' => 'Retención de IVA',
        'income_withholding_amount' => 'Retención de IRE',
        'expected_net_amount' => 'Neto esperado',
        'expected_amount' => 'Esperado',
        'bank_charges' => 'Gastos bancarios',
        'bank_charges_count' => 'Gastos bancarios (cantidad)',
        'bank_charges_by_account' => 'Gastos bancarios por cuenta',
        'bank_charges_detail' => 'Gastos bancarios',
        'settlements_count' => 'Acreditaciones',
        'differences_count' => 'Diferencias',
        'positive_count' => 'De más (cantidad)',
        'positive_amount' => 'De más',
        'negative_count' => 'De menos (cantidad)',
        'negative_amount' => 'De menos',
        'net_amount' => 'Neto',
        'by_type' => 'Por tipo',
        'differences' => 'Diferencias',
        // Reporte de aseguradoras (ASE-03).
        'insurers' => 'Aseguradoras',
        'insurers_count' => 'Aseguradoras',
        'insurer_id' => 'ID aseguradora',
        'insurer_code' => 'Código de la aseguradora',
        'insurer_status' => 'Estado de la aseguradora',
        'payment_term_days' => 'Plazo de pago (días)',
        'open_claims_count' => 'Siniestros abiertos',
        'closed_claims_count' => 'Siniestros cerrados',
        'cancelled_claims_count' => 'Siniestros cancelados',
        'authorized_percentage' => 'Autorizado (%)',
        'authorization_difference' => 'Presupuestado menos autorizado',
        'authorization_measured_count' => 'Presupuestos medidos',
        'authorization_without_data_count' => 'Presupuestos sin dato',
        'authorization_average_days' => 'Autorización: promedio de días',
        'authorization_min_days' => 'Autorización: mínimo de días',
        'authorization_max_days' => 'Autorización: máximo de días',
        'collection_measured_count' => 'Facturas saldadas medidas',
        'collection_average_days' => 'Cobro: promedio de días',
        'unsettled_invoices_count' => 'Facturas con saldo',
        'unsettled_max_days_overdue' => 'Facturas con saldo: máximo de días vencido',
        'rejection_reasons' => 'Motivos de rechazo',
        'rejection_reasons_by_insurer' => 'Motivos de rechazo por aseguradora',
        'reason' => 'Motivo (clave)',
        'reason_label' => 'Motivo',
        'lines_count' => 'Líneas',
        'budgeted_total' => 'Presupuestado (sin IVA)',
        'receivables_as_of_today' => 'Por cobrar a hoy',
        'profitability' => 'Rentabilidad de las OT',
        'without_closing_count' => 'OT sin cierre económico',
    ];

    /** Filas de cada tabla que imprime el PDF (R-5, docs/diseno-r5.md, sección 4). El CSV no tiene límite. */
    private const PDF_ROWS = 250;

    /** Celdas de todas las tablas del PDF: lo que tarda en dibujarse depende de ellas, no solo de las filas. */
    private const PDF_CELLS = 4000;

    public function __construct(
        protected DocumentPdfService $documentPdfService
    ) {}

    /**
     * Secciones del reporte: [{title, columns, rows}]. La primera es el
     * resumen (Concepto / Valor) si el reporte tiene valores sueltos.
     *
     * @return array<int, array{title: string, columns: string[], rows: array<int, array<int, string>>}>
     */
    public function sections(array $report): array
    {
        $summary = [];
        $tables = [];

        // Colecciones y modelos anidados → arrays planos, igual que en la respuesta JSON.
        $report = json_decode(json_encode($report), true);

        $this->walk(array_diff_key($report, ['period' => true]), [], $summary, $tables);

        if ($summary !== []) {
            array_unshift($tables, ['title' => 'Resumen', 'columns' => ['Concepto', 'Valor'], 'rows' => $summary]);
        }

        return $tables;
    }

    /**
     * CSV para Excel: UTF-8 con BOM y separador ";". Cada sección va con su
     * título y una línea en blanco entre secciones.
     *
     * @return array{filename: string, content: string}
     */
    public function csv(string $name, string $title, array $report): array
    {
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, [$title], ';');
        fputcsv($handle, ['Período', $this->periodLabel($report)], ';');

        foreach ($this->sections($report) as $section) {
            fputcsv($handle, [], ';');
            fputcsv($handle, [$section['title']], ';');
            fputcsv($handle, $section['columns'], ';');

            foreach ($section['rows'] as $row) {
                fputcsv($handle, $row, ';');
            }
        }

        rewind($handle);
        $content = "\xEF\xBB\xBF".stream_get_contents($handle);
        fclose($handle);

        return ['filename' => $this->filename($name, $report, 'csv'), 'content' => $content];
    }

    /**
     * @return array{filename: string, content: string}
     */
    public function pdf(string $name, string $title, array $report): array
    {
        return $this->documentPdfService->render('pdf.report', $this->filename($name, $report, 'pdf'), [
            'title' => $title,
            'period' => $this->periodLabel($report),
            'sections' => $this->limitForPdf($this->sections($report)),
        ], 'landscape');
    }

    /**
     * Las primeras filas de cada tabla que entran en el PDF, con el total en `total_rows`. Si entre todas pasan de
     * PDF_CELLS, las tablas chicas van enteras y las largas se reparten el resto en partes iguales.
     *
     * @param  array<int, array{title: string, columns: string[], rows: array<int, array<int, string>>}>  $sections
     * @return array<int, array{title: string, columns: string[], rows: array<int, array<int, string>>, total_rows: int}>
     */
    private function limitForPdf(array $sections): array
    {
        $cells = array_map(fn (array $section) => min(count($section['rows']), self::PDF_ROWS) * count($section['columns']), $sections);
        asort($cells);
        $available = self::PDF_CELLS;
        $pending = count($cells);

        foreach ($cells as $i => $needed) {
            $granted = min($needed, intdiv($available, $pending--));
            $available -= $granted;
            $total = count($sections[$i]['rows']);
            $limit = $total === 0 ? 0 : max(1, intdiv($granted, count($sections[$i]['columns'])));
            $sections[$i] = [...$sections[$i], 'rows' => array_slice($sections[$i]['rows'], 0, $limit), 'total_rows' => $total];
        }

        return $sections;
    }

    /**
     * Valores sueltos → resumen (con el prefijo de su grupo); listas de
     * filas → tabla; grupos anidados → recursión.
     */
    private function walk(array $data, array $path, array &$summary, array &$tables): void
    {
        foreach ($data as $key => $value) {
            $current = [...$path, $this->label((string) $key)];

            if (is_array($value) && array_is_list($value)) {
                if ($value !== [] && is_array($value[0])) {
                    $tables[] = $this->table(implode(' — ', $current), $value);
                } elseif ($value === []) {
                    $tables[] = ['title' => implode(' — ', $current), 'columns' => [], 'rows' => []];
                }

                continue;
            }

            if (is_array($value)) {
                // "totals" agrupa los valores principales: sin prefijo.
                $this->walk($value, $key === 'totals' ? $path : $current, $summary, $tables);

                continue;
            }

            $summary[] = [implode(' — ', $current), $this->value($value)];
        }
    }

    private function table(string $title, array $rows): array
    {
        $keys = array_keys(array_filter($rows[0], fn ($value) => ! is_array($value)));

        return [
            'title' => $title,
            'columns' => array_map(fn ($key) => $this->label((string) $key), $keys),
            'rows' => array_map(
                fn (array $row) => array_map(fn ($key) => $this->value($row[$key] ?? null), $keys),
                $rows
            ),
        ];
    }

    private function label(string $key): string
    {
        return self::LABELS[$key] ?? Str::ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * Números con coma decimal (configuración regional de Excel en español).
     */
    private function value(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Sí' : 'No',
            is_numeric($value) => str_replace('.', ',', (string) $value),
            default => (string) $value,
        };
    }

    private function periodLabel(array $report): string
    {
        $period = $report['period'] ?? null;

        return $period ? "{$period['date_from']} a {$period['date_to']}" : '';
    }

    private function filename(string $name, array $report, string $extension): string
    {
        $period = $report['period'] ?? null;
        $suffix = $period ? "_{$period['date_from']}_{$period['date_to']}" : '';

        return "reporte-{$name}{$suffix}.{$extension}";
    }
}
