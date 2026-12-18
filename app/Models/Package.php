<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Paquete recibido en el almacén y facturado al cliente. */
#[Fillable([
    'user_id',
    'registered_by',
    'prealert_id',
    'tracking_number',
    'request_number',
    'courier',
    'store',
    'description',
    'weight_lb',
    'exact_weight',
    'price_per_pound',
    'total',
    'cost',
    'exchange_rate',
    'voided_at',
    'voided_by',
    'void_reason',
    'collected_by',
    'payment_method',
    'payment_reference',
    'original_total',
    'price_note',
    'price_adjusted_by',
    'price_adjusted_at',
    'status',
    'received_at',
    'processed_at',
    'delivered_at',
    'delivered_to_name',
    'delivered_to_identification',
    'signature_path',
])]
class Package extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'voided_at' => 'datetime',
            'weight_lb' => 'float',
            'exact_weight' => 'boolean',
            'price_per_pound' => 'float',
            'total' => 'float',
            'original_total' => 'float',
            'price_adjusted_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * Paquetes que el almacén todavía no pesó ni cobró.
     *
     * Llegaron a Miami y el cliente ya lo sabe, pero no son una venta: no
     * tienen peso ni monto, así que no entran en finanzas.
     *
     * @param  Builder<Package>  $query
     */
    public function scopeUnprocessed($query): void
    {
        $query->whereNull('processed_at');
    }

    /** @param  Builder<Package>  $query */
    public function scopeProcessed($query): void
    {
        $query->whereNotNull('processed_at');
    }

    /**
     * Lo que sí es una venta.
     *
     * Un paquete anulado no se le cobra a nadie, así que no suma en ningún
     * total ni se cuenta en ninguna estadística: para la plata, no existe.
     *
     * @param  Builder<Package>  $query
     */
    public function scopeNotVoided($query): void
    {
        $query->whereNull('voided_at');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /** @return HasMany<PackagePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(PackagePhoto::class)->oldest();
    }

    /**
     * El último reporte de pago del cliente, si lo hay.
     *
     * Solo interesa el más reciente: un reporte rechazado se reemplaza por
     * otro, y arrastrar el historial a la pantalla no ayuda a nadie.
     *
     * @return HasMany<PaymentReport, $this>
     */
    public function paymentReports(): HasMany
    {
        return $this->hasMany(PaymentReport::class)->latest('id');
    }

    /** @return HasMany<PackageEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PackageEvent::class)->oldest();
    }

    /** @return BelongsTo<User, $this> */
    public function priceAdjustedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'price_adjusted_by');
    }

    /**
     * Quién anuló la venta.
     *
     * @return BelongsTo<User, $this>
     */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * Quién lo mandó al basurero.
     *
     * @return BelongsTo<User, $this>
     */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /** @return BelongsTo<Prealert, $this> */
    public function prealert(): BelongsTo
    {
        return $this->belongsTo(Prealert::class);
    }
}
