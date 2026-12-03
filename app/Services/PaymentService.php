<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\WorkOrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\GatewayCharge;
use App\Models\Payment;
use App\Models\User;
use App\Models\WorkOrder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Pembayaran oleh Kasir. Input dari browser HANYA biaya jasa dan metode;
 * total sparepart dan total bayar dihitung ulang dari database di dalam transaksi.
 * Satu WO hanya boleh satu pembayaran (dicek di sini + UNIQUE di tabel payments).
 *
 * Non-tunai tidak bisa dicatat manual oleh kasir: harus lewat Midtrans
 * (GatewayPaymentService), dan baru tercatat setelah Midtrans mengonfirmasi lunas.
 */
class PaymentService
{
    public const MAX_SERVICE_FEE = 100_000_000;

    public function __construct(
        protected MechanicService $mechanics,
    ) {}

    public function pay(WorkOrder $workOrder, int $serviceFee, PaymentMethod|string $method, User $by): Payment
    {
        Gate::forUser($by)->authorize('pay', $workOrder);
        $this->ensureValidFee($serviceFee);

        $method = $method instanceof PaymentMethod ? $method : PaymentMethod::tryFrom($method);

        if (! $method) {
            throw new BusinessRuleException('Metode pembayaran tidak dikenal.');
        }

        if ($method === PaymentMethod::NonTunai) {
            throw new BusinessRuleException('Pembayaran non-tunai harus lewat QRIS atau Virtual Account (Midtrans).');
        }

        return $this->store($workOrder, $serviceFee, $method, $by->getKey(), now());
    }

    /**
     * Dipanggil GatewayPaymentService setelah Midtrans mengonfirmasi uang masuk.
     * Nominal memakai angka di tagihan (yang sudah dibayar pelanggan).
     */
    public function recordGatewayPayment(GatewayCharge $charge, CarbonInterface $paidAt): Payment
    {
        return $this->store(
            $charge->workOrder()->firstOrFail(),
            $charge->service_fee,
            PaymentMethod::NonTunai,
            $charge->created_by,
            $paidAt,
            $charge,
        );
    }

    public function ensureValidFee(int $serviceFee): void
    {
        if ($serviceFee < 0) {
            throw new BusinessRuleException('Biaya jasa tidak boleh negatif.');
        }

        if ($serviceFee > self::MAX_SERVICE_FEE) {
            throw new BusinessRuleException('Biaya jasa terlalu besar. Periksa lagi angkanya.');
        }
    }

    protected function store(WorkOrder $workOrder, int $serviceFee, PaymentMethod $method, ?int $cashierId, CarbonInterface $paidAt, ?GatewayCharge $charge = null): Payment
    {
        return NumberGenerator::retry(function () use ($workOrder, $serviceFee, $method, $cashierId, $paidAt, $charge) {
            $workOrder = WorkOrder::query()->whereKey($workOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($workOrder->status === WorkOrderStatus::Dibayar || Payment::query()->where('work_order_id', $workOrder->getKey())->exists()) {
                throw new BusinessRuleException('Work Order ini sudah dibayar.');
            }

            if ($workOrder->status !== WorkOrderStatus::Selesai) {
                throw new BusinessRuleException('Hanya Work Order berstatus Selesai yang bisa dibayar.');
            }

            // Bayar tunai ditolak selama masih ada tagihan QRIS/VA yang menunggu (cegah bayar dobel)
            if (! $charge && $workOrder->gatewayCharges()->pending()->exists()) {
                throw new BusinessRuleException('Masih ada tagihan non-tunai yang menunggu. Batalkan dulu tagihannya sebelum bayar tunai.');
            }

            $sparepartTotal = $charge ? $charge->sparepart_total : (int) $workOrder->items()->sum('subtotal');

            $payment = Payment::create([
                'number' => NumberGenerator::payment($paidAt),
                'work_order_id' => $workOrder->getKey(),
                'cashier_id' => $cashierId,
                'sparepart_total' => $sparepartTotal,
                'service_fee' => $serviceFee,
                'grand_total' => $sparepartTotal + $serviceFee,
                'method' => $method,
                'paid_at' => $paidAt,
            ]);

            $workOrder->status = WorkOrderStatus::Dibayar;
            $workOrder->paid_at = $paidAt;
            $workOrder->save();

            $this->mechanics->refreshStatus($workOrder->mechanic_id);

            return $payment;
        });
    }
}
