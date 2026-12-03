<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Status tagihan Midtrans, mengikuti transaction_status dari Midtrans. */
enum GatewayStatus: string implements HasLabel, HasColor
{
    case Pending = 'pending';
    case Settlement = 'settlement';
    case Expire = 'expire';
    case Cancel = 'cancel';
    case Deny = 'deny';
    case Failure = 'failure';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu pembayaran',
            self::Settlement => 'Lunas',
            self::Expire => 'Kedaluwarsa',
            self::Cancel => 'Dibatalkan',
            self::Deny => 'Ditolak',
            self::Failure => 'Gagal',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Settlement => 'success',
            default => 'gray',
        };
    }

    /** Tagihan yang sudah berakhir dan tidak akan berubah lagi. */
    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
