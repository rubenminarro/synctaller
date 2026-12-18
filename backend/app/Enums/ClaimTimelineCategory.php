<?php

namespace App\Enums;

/**
 * Categorías de la línea de tiempo del siniestro (SIN-04, reglas 6.47), cada una con el permiso que la muestra.
 */
enum ClaimTimelineCategory: string
{
    case CLAIM = 'claim';
    case STAGE = 'stage';
    case BUDGET = 'budget';
    case AUTHORIZATION = 'authorization';
    case DOCUMENT = 'document';
    case REQUIREMENT = 'requirement';
    case WORK_ORDER = 'work_order';
    case ALLOCATION = 'allocation';
    case INVOICE = 'invoice';
    case PAYMENT = 'payment';

    public function label(): string
    {
        return match ($this) {
            self::CLAIM => 'Siniestro',
            self::STAGE => 'Etapas',
            self::BUDGET => 'Presupuestos',
            self::AUTHORIZATION => 'Autorizaciones',
            self::DOCUMENT => 'Documentos',
            self::REQUIREMENT => 'Requisitos',
            self::WORK_ORDER => 'Órdenes de trabajo',
            self::ALLOCATION => 'Repartos',
            self::INVOICE => 'Facturación',
            self::PAYMENT => 'Pagos',
        };
    }

    /**
     * El permiso que muestra la categoría. Los presupuestos van con `claims.show`, como en el resumen del siniestro.
     */
    public function permission(): string
    {
        return match ($this) {
            self::CLAIM, self::BUDGET => 'claims.show',
            self::STAGE => 'claim-stages.index',
            self::AUTHORIZATION => 'insurer-authorizations.index',
            self::DOCUMENT => 'claim-documents.index',
            self::REQUIREMENT => 'insurer-requirements.index',
            self::WORK_ORDER => 'work-orders.show',
            self::ALLOCATION => 'work-order-allocations.show',
            self::INVOICE => 'invoices.show',
            self::PAYMENT => 'payments.show',
        };
    }
}
