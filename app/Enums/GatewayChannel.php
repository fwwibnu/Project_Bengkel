<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Saluran pembayaran non-tunai lewat Midtrans. */
enum GatewayChannel: string implements HasLabel
{
    case Qris = 'qris';
    case Bca = 'bca';
    case Bni = 'bni';
    case Bri = 'bri';

    public function getLabel(): string
    {
        return match ($this) {
            self::Qris => 'QRIS',
            self::Bca => 'VA BCA',
            self::Bni => 'VA BNI',
            self::Bri => 'VA BRI',
        };
    }

    public function isVirtualAccount(): bool
    {
        return $this !== self::Qris;
    }
}
