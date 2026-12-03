<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Models\GatewayCharge;
use App\Services\GatewayPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notifikasi (webhook) dari Midtrans saat status transaksi berubah.
 * Isi notifikasi TIDAK dipercaya sama sekali: yang dipakai hanya order_id,
 * lalu status diambil ulang langsung dari server Midtrans (HTTPS + Server Key)
 * sebelum pembayaran dicatat. Notifikasi palsu tidak bisa membuat tagihan lunas.
 *
 * Catatan: di laptop (localhost) Midtrans tidak bisa mengirim notifikasi ke sini,
 * jadi kasir memakai tombol "Cek status pembayaran". Hasilnya sama.
 */
class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request, GatewayPaymentService $gateway): JsonResponse
    {
        $orderId = (string) $request->json('order_id', '');

        $charge = $orderId !== '' ? GatewayCharge::query()->where('order_id', $orderId)->first() : null;

        if (! $charge) {
            return response()->json(['message' => 'Unknown order'], 404);
        }

        try {
            $gateway->refresh($charge);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'OK']);
    }
}
