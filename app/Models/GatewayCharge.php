<?php

namespace App\Models;

use App\Enums\GatewayChannel;
use App\Enums\GatewayStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tagihan non-tunai Midtrans. Dibuat & diubah hanya lewat App\Services\GatewayPaymentService. */
class GatewayCharge extends Model
{
    protected $fillable = [
        'work_order_id',
        'order_id',
        'channel',
        'sparepart_total',
        'service_fee',
        'gross_amount',
        'status',
        'transaction_id',
        'va_number',
        'qr_url',
        'expires_at',
        'settled_at',
        'payment_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'channel' => GatewayChannel::class,
            'status' => GatewayStatus::class,
            'sparepart_total' => 'integer',
            'service_fee' => 'integer',
            'gross_amount' => 'integer',
            'expires_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', GatewayStatus::Pending->value);
    }

    public function isPending(): bool
    {
        return $this->status === GatewayStatus::Pending;
    }
}
