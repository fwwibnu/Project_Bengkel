<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tagihan non-tunai lewat Midtrans (QRIS / Virtual Account).
 * Satu Work Order bisa punya beberapa tagihan (mis. yang lama kedaluwarsa),
 * tapi hanya satu yang berstatus pending. Pembayaran (payments) baru dibuat
 * setelah Midtrans mengonfirmasi uangnya masuk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->string('order_id', 50)->unique();          // ID transaksi yang dikirim ke Midtrans
            $table->string('channel', 10);                       // qris, bca, bni, bri
            $table->unsignedBigInteger('sparepart_total');
            $table->unsignedBigInteger('service_fee');
            $table->unsignedBigInteger('gross_amount');
            $table->string('status', 12)->default('pending');    // pending, settlement, expire, cancel, deny, failure
            $table->string('transaction_id', 64)->nullable();    // ID dari Midtrans
            $table->string('va_number', 40)->nullable();
            $table->text('qr_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['work_order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_charges');
    }
};
