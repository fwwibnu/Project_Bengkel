{{-- Tagihan non-tunai Midtrans di modal "Lihat tagihan" (Kasir). Data dari GatewayCharge. --}}
@php
    /** @var \App\Models\GatewayCharge|null $charge */
    $F = \App\Support\Format::class;
@endphp

@if (! $charge)
    <p class="bk-muted text-sm">Tagihan tidak ditemukan.</p>
@else
    <div class="flex flex-col gap-4 text-sm">
        <div class="bk-soft flex items-center justify-between gap-3 rounded-2xl px-4 py-3">
            <div>
                <p class="bk-muted text-xs font-semibold">{{ $charge->channel->getLabel() }}</p>
                <p class="text-2xl font-extrabold tracking-tight text-gray-950 tabular-nums">{{ $F::rupiah($charge->gross_amount) }}</p>
            </div>
            <span @class([
                'bk-pill shrink-0',
                'bg-amber-100 text-amber-800' => $charge->isPending(),
                'bg-green-100 text-green-800' => $charge->status === \App\Enums\GatewayStatus::Settlement,
                'bk-soft text-gray-600' => $charge->status->isFinal() && $charge->status !== \App\Enums\GatewayStatus::Settlement,
            ])>{{ $charge->status->getLabel() }}</span>
        </div>

        @if ($charge->channel->isVirtualAccount())
            <div class="rounded-2xl border border-gray-950/10 px-4 py-3" x-data="{ copied: false }">
                <p class="bk-muted text-xs font-semibold">Nomor Virtual Account {{ strtoupper($charge->channel->value) }}</p>
                <div class="mt-1 flex items-center justify-between gap-3">
                    <p class="font-mono text-xl font-bold tracking-wider text-gray-950">{{ $charge->va_number ?? '–' }}</p>
                    @if ($charge->va_number)
                        <button type="button" class="text-xs font-semibold text-primary-600"
                            x-on:click="navigator.clipboard.writeText('{{ $charge->va_number }}'); copied = true; setTimeout(() => copied = false, 1500)"
                            x-text="copied ? 'Tersalin' : 'Salin'"></button>
                    @endif
                </div>
                <p class="bk-muted mt-1 text-xs">Pelanggan transfer lewat m-banking / ATM ke nomor ini sesuai nominal.</p>
            </div>
        @else
            <div class="flex flex-col items-center gap-2 rounded-2xl border border-gray-950/10 px-4 py-4">
                @if ($charge->qr_url)
                    <img src="{{ $charge->qr_url }}" alt="Kode QRIS" class="h-56 w-56 rounded-xl bg-white object-contain p-2">
                    <p class="bk-muted text-center text-xs">Pelanggan scan kode ini pakai aplikasi m-banking atau e-wallet.</p>
                @else
                    <p class="bk-muted">Kode QR belum tersedia.</p>
                @endif
            </div>
        @endif

        <div class="flex items-center justify-between gap-3 text-xs">
            <span class="bk-muted">No. pesanan</span>
            <span class="font-mono text-gray-950">{{ $charge->order_id }}</span>
        </div>
        @if ($charge->expires_at)
            <div class="-mt-2 flex items-center justify-between gap-3 text-xs">
                <span class="bk-muted">Berlaku sampai</span>
                <span class="text-gray-950">{{ $F::tanggalJam($charge->expires_at) }}</span>
            </div>
        @endif

        @if ($sandbox && $charge->isPending())
            <div class="rounded-2xl border border-dashed border-primary-600/30 bg-primary-50/50 px-4 py-3 text-xs" x-data="{ copied: false }">
                <p class="font-semibold text-gray-950">Mode uji coba (Sandbox)</p>
                <p class="bk-muted mt-0.5">
                    Bayar pakai uang bohongan di
                    <a href="https://simulator.sandbox.midtrans.com" target="_blank" rel="noopener" class="font-semibold text-primary-600 underline">Midtrans Simulator</a>.
                    @if ($charge->qr_url)
                        Untuk QRIS, tempel link QR berikut di simulator.
                    @endif
                </p>
                @if ($charge->qr_url)
                    <button type="button" class="mt-1.5 font-semibold text-primary-600"
                        x-on:click="navigator.clipboard.writeText(@js($charge->qr_url)); copied = true; setTimeout(() => copied = false, 1500)"
                        x-text="copied ? 'Link QR tersalin' : 'Salin link QR'"></button>
                @endif
            </div>
        @endif

        <p class="bk-muted text-xs">Setelah pelanggan membayar, klik <b>Cek status pembayaran</b>. Work Order baru jadi Dibayar kalau Midtrans sudah mengonfirmasi uangnya masuk.</p>
    </div>
@endif
