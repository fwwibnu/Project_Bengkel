<?php

namespace App\Services;

use App\Enums\GatewayChannel;
use App\Enums\GatewayStatus;
use App\Enums\WorkOrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\GatewayCharge;
use App\Models\Payment;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Midtrans\MidtransClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Pembayaran non-tunai lewat Midtrans (QRIS / Virtual Account).
 *
 * Alurnya:
 * 1. Kasir membuat tagihan → Midtrans memberi kode QR / nomor VA (status pending).
 * 2. Pelanggan membayar.
 * 3. Status Lunas HANYA berasal dari Midtrans: sistem sendiri yang menanyakan status
 *    ke server Midtrans (HTTPS + Server Key), tidak pernah diisi manual oleh kasir
 *    dan tidak pernah percaya data yang dikirim pihak lain. Nominal dicek dulu.
 * 4. Setelah lunas, pembayaran dicatat lewat PaymentService (WO → Dibayar, nota siap).
 */
class GatewayPaymentService
{
    public function __construct(
        protected MidtransClient $midtrans,
        protected PaymentService $payments,
    ) {}

    /** Langkah 1: buat tagihan QRIS / VA untuk Work Order yang sudah Selesai. */
    public function createCharge(WorkOrder $workOrder, int $serviceFee, GatewayChannel|string $channel, User $by): GatewayCharge
    {
        Gate::forUser($by)->authorize('pay', $workOrder);
        $this->payments->ensureValidFee($serviceFee);

        $channel = $channel instanceof GatewayChannel ? $channel : GatewayChannel::tryFrom($channel);
        if (! $channel) {
            throw new BusinessRuleException('Pilih QRIS atau bank Virtual Account.');
        }

        if (! $this->midtrans->isConfigured()) {
            throw new BusinessRuleException('Midtrans belum diatur. Isi MIDTRANS_SERVER_KEY di file .env.');
        }

        // Simpan tagihan dulu (terkunci), baru panggil Midtrans
        $charge = DB::transaction(function () use ($workOrder, $serviceFee, $channel, $by) {
            $workOrder = WorkOrder::query()->whereKey($workOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($workOrder->status === WorkOrderStatus::Dibayar || Payment::query()->where('work_order_id', $workOrder->getKey())->exists()) {
                throw new BusinessRuleException('Work Order ini sudah dibayar.');
            }

            if ($workOrder->status !== WorkOrderStatus::Selesai) {
                throw new BusinessRuleException('Hanya Work Order berstatus Selesai yang bisa dibayar.');
            }

            if ($workOrder->gatewayCharges()->pending()->exists()) {
                throw new BusinessRuleException('Masih ada tagihan non-tunai yang menunggu. Cek status atau batalkan dulu.');
            }

            $sparepartTotal = (int) $workOrder->items()->sum('subtotal');
            $gross = $sparepartTotal + $serviceFee;

            if ($gross < 1) {
                throw new BusinessRuleException('Total Rp 0 tidak bisa dibayar non-tunai.');
            }

            return GatewayCharge::create([
                'work_order_id' => $workOrder->getKey(),
                'order_id' => $workOrder->number.'-'.Str::upper(Str::random(5)),
                'channel' => $channel,
                'sparepart_total' => $sparepartTotal,
                'service_fee' => $serviceFee,
                'gross_amount' => $gross,
                'status' => GatewayStatus::Pending,
                'created_by' => $by->getKey(),
            ]);
        });

        try {
            $response = $this->midtrans->charge($this->chargePayload($charge->load('workOrder.customer')));
        } catch (BusinessRuleException $e) {
            $charge->update(['status' => GatewayStatus::Failure]);

            throw $e;
        }

        if ((int) round((float) ($response['gross_amount'] ?? 0)) !== $charge->gross_amount) {
            $charge->update(['status' => GatewayStatus::Failure]);

            throw new BusinessRuleException('Nominal dari Midtrans tidak cocok. Tagihan dibatalkan.');
        }

        $charge->update([
            'transaction_id' => $response['transaction_id'] ?? null,
            'va_number' => $response['va_numbers'][0]['va_number'] ?? null,
            'qr_url' => collect($response['actions'] ?? [])->firstWhere('name', 'generate-qr-code')['url'] ?? null,
            'expires_at' => isset($response['expiry_time'])
                ? Carbon::parse($response['expiry_time'], 'Asia/Jakarta')
                : now()->addMinutes($this->expiryMinutes()),
        ]);

        return $charge->fresh();
    }

    /**
     * Langkah 3: tanya status terbaru ke Midtrans lalu terapkan.
     * Dipakai tombol "Cek status pembayaran" dan notifikasi dari Midtrans.
     */
    public function refresh(GatewayCharge $charge): GatewayCharge
    {
        if (! $charge->isPending()) {
            return $charge;
        }

        $data = $this->midtrans->status($charge->order_id);

        // Midtrans menjawab 404 kalau transaksi tidak ada (mis. gagal dibuat)
        if ((int) ($data['status_code'] ?? 0) === 404) {
            return $charge;
        }

        return $this->apply($charge, $data);
    }

    /**
     * Batalkan tagihan yang belum dibayar (mis. pelanggan pindah ke tunai).
     * Status dicek dulu: kalau ternyata sudah dibayar, tagihan dicatat Lunas, bukan dibatalkan.
     */
    public function cancel(GatewayCharge $charge, User $by): GatewayCharge
    {
        Gate::forUser($by)->authorize('pay', $charge->workOrder);

        if (! $charge->isPending()) {
            throw new BusinessRuleException('Tagihan ini sudah tidak menunggu pembayaran.');
        }

        $charge = $this->refresh($charge);

        if (! $charge->isPending()) {
            return $charge; // sudah lunas / kedaluwarsa di Midtrans
        }

        try {
            $this->midtrans->expire($charge->order_id);
        } catch (BusinessRuleException $e) {
            // Midtrans menolak → cek sekali lagi, mungkin baru saja dibayar
            $charge = $this->refresh($charge);

            if ($charge->isPending()) {
                throw $e;
            }

            return $charge;
        }

        // Ambil status terbaru dari Midtrans; kalau sudah mati, catat sebagai dibatalkan kasir
        $charge = $this->refresh($charge);

        if (in_array($charge->status, [GatewayStatus::Pending, GatewayStatus::Expire], true)) {
            $charge->update(['status' => GatewayStatus::Cancel]);
        }

        return $charge->fresh();
    }

    /**
     * Terapkan status ke tagihan. $data HARUS hasil panggilan status() ke server Midtrans
     * (bukan isi notifikasi atau input browser), karena itulah sumber yang bisa dipercaya.
     */
    protected function apply(GatewayCharge $charge, array $data): GatewayCharge
    {
        if (($data['order_id'] ?? null) !== $charge->order_id) {
            throw new BusinessRuleException('Data Midtrans tidak cocok dengan tagihan ini.');
        }

        if ((int) round((float) ($data['gross_amount'] ?? -1)) !== $charge->gross_amount) {
            throw new BusinessRuleException('Nominal pembayaran dari Midtrans tidak cocok dengan tagihan.');
        }

        $status = $data['transaction_status'] ?? 'pending';
        $fraud = $data['fraud_status'] ?? 'accept';

        if (in_array($status, ['settlement', 'capture'], true) && $fraud === 'accept') {
            return $this->settle($charge, $data);
        }

        $final = match ($status) {
            'expire' => GatewayStatus::Expire,
            'cancel' => GatewayStatus::Cancel,
            'deny' => GatewayStatus::Deny,
            'failure' => GatewayStatus::Failure,
            default => null,
        };

        if ($final) {
            $charge->update(['status' => $final]);
        }

        return $charge->fresh();
    }

    /** Uang sudah masuk menurut Midtrans → catat pembayaran (sekali saja). */
    protected function settle(GatewayCharge $charge, array $data): GatewayCharge
    {
        return DB::transaction(function () use ($charge, $data) {
            $charge = GatewayCharge::query()->whereKey($charge->getKey())->lockForUpdate()->firstOrFail();

            if ($charge->payment_id) {
                return $charge;
            }

            $paidAt = isset($data['settlement_time'])
                ? Carbon::parse($data['settlement_time'], 'Asia/Jakarta')
                : now();

            $payment = $this->payments->recordGatewayPayment($charge, $paidAt);

            $charge->update([
                'status' => GatewayStatus::Settlement,
                'settled_at' => $paidAt,
                'payment_id' => $payment->getKey(),
            ]);

            return $charge->fresh();
        });
    }

    protected function chargePayload(GatewayCharge $charge): array
    {
        $payload = [
            'transaction_details' => [
                'order_id' => $charge->order_id,
                'gross_amount' => $charge->gross_amount,
            ],
            'customer_details' => [
                'first_name' => Str::limit((string) $charge->workOrder?->customer?->name, 50, ''),
            ],
            'custom_expiry' => [
                'expiry_duration' => $this->expiryMinutes(),
                'unit' => 'minute',
            ],
        ];

        if ($charge->channel === GatewayChannel::Qris) {
            return $payload + ['payment_type' => 'qris', 'qris' => ['acquirer' => 'gopay']];
        }

        return $payload + ['payment_type' => 'bank_transfer', 'bank_transfer' => ['bank' => $charge->channel->value]];
    }

    protected function expiryMinutes(): int
    {
        return max(5, (int) config('services.midtrans.expiry_minutes', 60));
    }
}
