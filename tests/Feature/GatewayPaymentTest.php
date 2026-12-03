<?php

namespace Tests\Feature;

use App\Enums\GatewayStatus;
use App\Enums\PaymentMethod;
use App\Enums\WorkOrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\Pembayaran;
use App\Models\GatewayCharge;
use App\Models\Payment;
use App\Services\GatewayPaymentService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\CreatesBengkelData;
use Tests\TestCase;

/**
 * Pembayaran non-tunai lewat Midtrans (Http::fake, tidak memanggil Midtrans sungguhan).
 * Inti yang diuji: status Lunas hanya dari jawaban server Midtrans (bukan isi notifikasi
 * atau input kasir), dan nominalnya harus sama dengan tagihan.
 */
class GatewayPaymentTest extends TestCase
{
    use CreatesBengkelData;
    use RefreshDatabase;

    protected const KEY = 'SB-Mid-server-TEST';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.midtrans.server_key' => self::KEY, 'services.midtrans.is_production' => false]);
    }

    protected function gateway(): GatewayPaymentService
    {
        return app(GatewayPaymentService::class);
    }

    /** Respons status Midtrans lengkap dengan tanda tangan yang benar. */
    protected function statusBody(GatewayCharge $charge, string $status, ?int $amount = null, string $code = '200'): array
    {
        $gross = number_format($amount ?? $charge->gross_amount, 2, '.', '');

        return [
            'status_code' => $code,
            'order_id' => $charge->order_id,
            'gross_amount' => $gross,
            'transaction_status' => $status,
            'fraud_status' => 'accept',
            'settlement_time' => now()->format('Y-m-d H:i:s'),
            'signature_key' => hash('sha512', $charge->order_id.$code.$gross.self::KEY),
        ];
    }

    protected function fakeCharge(): void
    {
        Http::fake([
            'api.sandbox.midtrans.com/v2/charge' => function ($request) {
                $d = $request->data();
                $body = [
                    'status_code' => '201',
                    'transaction_id' => 'trx-123',
                    'order_id' => $d['transaction_details']['order_id'],
                    'gross_amount' => number_format($d['transaction_details']['gross_amount'], 2, '.', ''),
                    'transaction_status' => 'pending',
                ];

                if ($d['payment_type'] === 'qris') {
                    $body['actions'] = [['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/trx-123/qr-code']];
                } else {
                    $body['va_numbers'] = [['bank' => $d['bank_transfer']['bank'], 'va_number' => '12345678901']];
                }

                return Http::response($body, 201);
            },
        ]);
    }

    public function test_membuat_tagihan_qris_dengan_total_dari_server(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder($this->sparepart(stock: 5, price: 20_000), 2); // 40.000

        $charge = $this->gateway()->createCharge($order, 60_000, 'qris', $this->kasir());

        $this->assertSame(100_000, $charge->gross_amount);
        $this->assertSame(GatewayStatus::Pending, $charge->status);
        $this->assertStringContainsString('/qr-code', $charge->qr_url);
        $this->assertStringStartsWith($order->number.'-', $charge->order_id);

        // Belum ada pembayaran: WO masih Selesai sampai Midtrans bilang lunas
        $this->assertSame(0, Payment::count());
        $this->assertSame(WorkOrderStatus::Selesai, $order->fresh()->status);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY.':'))
            && $r['transaction_details']['gross_amount'] === 100_000);
    }

    public function test_cek_status_lunas_mencatat_pembayaran_sekali_saja(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder($this->sparepart(stock: 5, price: 20_000), 1);
        $charge = $this->gateway()->createCharge($order, 30_000, 'bca', $this->kasir());
        $this->assertSame('12345678901', $charge->va_number);

        Http::fake(['*/status' => Http::response($this->statusBody($charge, 'settlement'))]);

        $charge = $this->gateway()->refresh($charge);
        $this->gateway()->refresh($charge); // dipanggil lagi: tidak boleh dobel

        $this->assertSame(GatewayStatus::Settlement, $charge->status);
        $this->assertSame(1, Payment::count());

        $payment = Payment::first();
        $this->assertSame(PaymentMethod::NonTunai, $payment->method);
        $this->assertSame(50_000, $payment->grand_total);
        $this->assertSame('Non-tunai · VA BCA', $payment->methodLabel());
        $this->assertSame(WorkOrderStatus::Dibayar, $order->fresh()->status);
    }

    public function test_status_masih_pending_tidak_mengubah_apa_pun(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $charge = $this->gateway()->createCharge($order, 50_000, 'qris', $this->kasir());

        Http::fake(['*/status' => Http::response($this->statusBody($charge, 'pending', code: '201'))]);

        $this->assertTrue($this->gateway()->refresh($charge)->isPending());
        $this->assertSame(0, Payment::count());
    }

    public function test_nominal_dari_midtrans_tidak_cocok_ditolak(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $charge = $this->gateway()->createCharge($order, 50_000, 'qris', $this->kasir());

        Http::fake(['*/status' => Http::response($this->statusBody($charge, 'settlement', amount: 1_000))]);

        try {
            $this->gateway()->refresh($charge);
            $this->fail('Nominal tidak cocok seharusnya ditolak');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Nominal', $e->getMessage());
        }

        $this->assertSame(0, Payment::count());
        $this->assertTrue($charge->fresh()->isPending());
    }

    public function test_tanda_tangan_dari_kunci_lain_tetap_diterima_karena_status_diambil_langsung(): void
    {
        // Server Key baru Midtrans bisa membuat signature_key berbeda; status dari API tetap sah
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $charge = $this->gateway()->createCharge($order, 50_000, 'bca', $this->kasir());

        $body = $this->statusBody($charge, 'settlement');
        $body['signature_key'] = str_repeat('f', 128);
        Http::fake(['*/status' => Http::response($body)]);

        $this->assertSame(GatewayStatus::Settlement, $this->gateway()->refresh($charge)->status);
        $this->assertSame(1, Payment::count());
    }

    public function test_tunai_ditolak_selama_ada_tagihan_dan_non_tunai_manual_ditolak(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $kasir = $this->kasir();

        try {
            app(PaymentService::class)->pay($order, 50_000, 'non_tunai', $kasir);
            $this->fail('Non-tunai manual seharusnya ditolak');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Midtrans', $e->getMessage());
        }

        $this->gateway()->createCharge($order, 50_000, 'qris', $kasir);

        try {
            app(PaymentService::class)->pay($order->fresh(), 50_000, 'tunai', $kasir);
            $this->fail('Bayar tunai saat tagihan menunggu seharusnya ditolak');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('tagihan non-tunai', $e->getMessage());
        }
    }

    public function test_batalkan_tagihan_lalu_bisa_bayar_tunai(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $kasir = $this->kasir();
        $charge = $this->gateway()->createCharge($order, 50_000, 'bni', $kasir);

        // Sebelum dibatalkan masih pending, setelah expire Midtrans bilang expire
        $expired = false;
        Http::fake([
            '*/expire' => function () use (&$expired) {
                $expired = true;

                return Http::response(['status_code' => '407', 'transaction_status' => 'expire']);
            },
            '*/status' => function () use (&$expired, $charge) {
                return Http::response($expired
                    ? $this->statusBody($charge, 'expire', code: '407')
                    : $this->statusBody($charge, 'pending', code: '201'));
            },
        ]);

        $charge = $this->gateway()->cancel($charge, $kasir);
        $this->assertSame(GatewayStatus::Cancel, $charge->status);

        $payment = app(PaymentService::class)->pay($order->fresh(), 50_000, 'tunai', $kasir);
        $this->assertSame(PaymentMethod::Tunai, $payment->method);
    }

    public function test_batalkan_tanpa_izin_expire_memberi_pesan_jelas(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $kasir = $this->kasir();
        $charge = $this->gateway()->createCharge($order, 50_000, 'qris', $kasir);

        Http::fake([
            '*/status' => Http::response($this->statusBody($charge, 'pending', code: '201')),
            '*/expire' => Http::response(['status_code' => '401', 'status_message' => 'Unauthorized'], 401),
        ]);

        try {
            $this->gateway()->cancel($charge, $kasir);
            $this->fail('Seharusnya gagal');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Expire transaction', $e->getMessage());
        }

        $this->assertTrue($charge->fresh()->isPending());
    }

    public function test_batalkan_tagihan_yang_ternyata_sudah_dibayar_dicatat_lunas(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $kasir = $this->kasir();
        $charge = $this->gateway()->createCharge($order, 50_000, 'bca', $kasir);

        Http::fake([
            '*/status' => Http::response($this->statusBody($charge, 'settlement')),
            '*/expire' => Http::response(['status_code' => '500', 'status_message' => 'Sorry. Our system is recovering'], 500),
        ]);

        $charge = $this->gateway()->cancel($charge, $kasir);

        $this->assertSame(GatewayStatus::Settlement, $charge->status);
        $this->assertSame(1, Payment::count());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/expire'));
    }

    public function test_notifikasi_palsu_tidak_bisa_melunasi_tagihan(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();
        $charge = $this->gateway()->createCharge($order, 50_000, 'qris', $this->kasir());

        // Notifikasi bilang "settlement", tapi server Midtrans bilang masih pending → tidak dicatat
        $lunas = false;
        Http::fake(['*/status' => function () use (&$lunas, $charge) { return Http::response($lunas
            ? $this->statusBody($charge, 'settlement')
            : $this->statusBody($charge, 'pending', code: '201')); }]);
        $this->postJson(route('midtrans.notification'), $this->statusBody($charge, 'settlement'))->assertOk();
        $this->assertSame(0, Payment::count());

        // Order yang tidak dikenal ditolak
        $this->postJson(route('midtrans.notification'), ['order_id' => 'WO-NGASAL'])->assertNotFound();

        // Setelah Midtrans benar-benar lunas, notifikasi berikutnya mencatat pembayaran
        $lunas = true;
        $this->postJson(route('midtrans.notification'), ['order_id' => $charge->order_id])->assertOk();

        $this->assertSame(1, Payment::count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/'.$charge->order_id.'/status'));
    }

    public function test_halaman_pembayaran_membuat_tagihan_dan_cek_status(): void
    {
        $this->fakeCharge();
        [$order] = $this->finishedOrder();

        $this->actingAs($this->kasir());

        Livewire::test(Pembayaran::class)
            ->callTableAction('bayar', $order, data: [
                'service_fee' => 50_000,
                'method' => PaymentMethod::NonTunai->value,
                'channel' => 'qris',
            ])
            ->assertHasNoTableActionErrors();

        $charge = GatewayCharge::first();
        $this->assertNotNull($charge);
        $this->assertTrue($charge->isPending());

        Http::fake(['*/status' => Http::response($this->statusBody($charge, 'settlement'))]);

        Livewire::test(Pembayaran::class)
            ->assertSee('Menunggu QRIS')
            ->callTableAction('tagihan', $order->getKey())
            ->assertRedirect(route('nota.show', Payment::first()));

        $this->get(route('nota.show', Payment::first()))->assertSee('Non-tunai · QRIS');
    }
}
