<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Pembayaran Work Order. Dibuat hanya lewat App\Services\PaymentService. */
class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'number',
        'work_order_id',
        'cashier_id',
        'sparepart_total',
        'service_fee',
        'grand_total',
        'method',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'sparepart_total' => 'integer',
            'service_fee' => 'integer',
            'grand_total' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    /** Tagihan Midtrans yang menghasilkan pembayaran ini (hanya untuk non-tunai). */
    public function gatewayCharge(): HasOne
    {
        return $this->hasOne(GatewayCharge::class);
    }

    /** Label metode untuk nota/riwayat, mis. "Non-tunai · QRIS". */
    public function methodLabel(): string
    {
        $channel = $this->gatewayCharge?->channel?->getLabel();

        return $this->method->getLabel().($channel ? ' · '.$channel : '');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id')->withTrashed();
    }
}
