<?php

namespace App\Models;

use App\Enums\ClientNotificationType;
use App\Enums\DeductibleBillingMode;
use App\Enums\InsurerContactRole;
use App\Enums\InsurerStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Aseguradora: datos propios (contactos, plazo de pago, estado) vinculados 1:1
 * a un cliente empresa, que es el destinatario de sus facturas.
 */
class Insurer extends Model
{
    use Auditable, SoftDeletes;

    protected $fillable = [
        'client_id',
        'code',
        'status',
        'payment_term_days',
        'authorization_validity_days',
        'deductible_billing_mode',
        'notify_invoice_due_soon',
        'notify_invoice_overdue',
        'notes',
        'created_by',
    ];

    protected $attributes = [
        'status' => 'active',
        'notify_invoice_due_soon' => false,
        'notify_invoice_overdue' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => InsurerStatus::class,
            'payment_term_days' => 'integer',
            'authorization_validity_days' => 'integer',
            'deductible_billing_mode' => DeductibleBillingMode::class,
            'notify_invoice_due_soon' => 'boolean',
            'notify_invoice_overdue' => 'boolean',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(InsurerContact::class)->orderByDesc('is_primary')->orderBy('name');
    }

    /**
     * Requisitos para tramitar un siniestro (SIN-03), en su orden.
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(InsurerRequirement::class)->orderBy('sort_order')->orderBy('id');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * Si la aseguradora tiene activado un aviso de cobro (M11, reglas 6.39).
     */
    public function notifies(ClientNotificationType $type): bool
    {
        return match ($type) {
            ClientNotificationType::INSURER_INVOICE_DUE_SOON => $this->notify_invoice_due_soon,
            ClientNotificationType::INSURER_INVOICE_OVERDUE => $this->notify_invoice_overdue,
            default => false,
        };
    }

    /**
     * Destinatario de los avisos de cobro: el contacto de Facturación con email (el principal primero, después por
     * nombre) y, si no hay, el email del cliente empresa. Null si no hay ninguno.
     *
     * @return array{name: string, email: string, source: string}|null
     */
    public function billingRecipient(): ?array
    {
        $contact = $this->contacts
            ->first(fn (InsurerContact $contact) => $contact->role === InsurerContactRole::BILLING && filled($contact->email));

        if ($contact !== null) {
            return ['name' => $contact->name, 'email' => $contact->email, 'source' => 'contact'];
        }

        $client = $this->client;

        return filled($client?->email)
            ? ['name' => $client->display_name, 'email' => $client->email, 'source' => 'client']
            : null;
    }
}
