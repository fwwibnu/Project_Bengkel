<?php

namespace App\Services\Midtrans;

use App\Exceptions\BusinessRuleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Pemanggil Midtrans Core API (tanpa library tambahan, cukup HTTP client Laravel).
 * Server Key dikirim lewat Basic Auth: base64("SERVER_KEY:").
 */
class MidtransClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.midtrans.server_key'));
    }

    public function isProduction(): bool
    {
        return (bool) config('services.midtrans.is_production');
    }

    public function baseUrl(): string
    {
        return $this->isProduction() ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
    }

    /** POST /v2/charge → membuat tagihan QRIS / VA. */
    public function charge(array $payload): array
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/v2/charge', $payload), [200, 201]);
    }

    /** GET /v2/{order_id}/status → status terbaru langsung dari Midtrans. */
    public function status(string $orderId): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('/v2/'.rawurlencode($orderId).'/status'), [200, 201, 407]);
    }

    /**
     * POST /v2/{order_id}/expire → mematikan tagihan QRIS / VA yang belum dibayar.
     * Untuk transaksi pending, Midtrans memakai Expire (bukan Cancel). Sukses = 407.
     * Server Key butuh izin "Expire transaction: Write".
     */
    public function expire(string $orderId): array
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/v2/'.rawurlencode($orderId).'/expire'), [200, 202, 407], 'Expire transaction');
    }

    /**
     * @param  array<int, int>  $okCodes  status_code Midtrans yang dianggap berhasil
     * @param  string|null  $permission  nama izin Server Key yang dibutuhkan (untuk pesan error)
     */
    protected function send(callable $call, array $okCodes, ?string $permission = null): array
    {
        if (! $this->isConfigured()) {
            throw new BusinessRuleException('Midtrans belum diatur. Isi MIDTRANS_SERVER_KEY di file .env.');
        }

        try {
            /** @var Response $response */
            $response = $call(
                Http::baseUrl($this->baseUrl())
                    ->withBasicAuth((string) config('services.midtrans.server_key'), '')
                    ->acceptJson()
                    ->asJson()
                    ->timeout(20)
            );
        } catch (ConnectionException) {
            throw new BusinessRuleException('Tidak bisa terhubung ke Midtrans. Periksa koneksi internet lalu coba lagi.');
        }

        $data = $response->json() ?? [];
        $code = (int) ($data['status_code'] ?? $response->status());

        if ($response->serverError() || ! in_array($code, $okCodes, true)) {
            $message = $data['status_message'] ?? 'Permintaan ke Midtrans gagal.';
            if (in_array($code, [401, 403], true)) {
                $message = $permission
                    ? 'Server Key belum punya izin "'.$permission.': Write". Atur di dashboard Midtrans → Settings → Access Keys.'
                    : 'Server Key Midtrans ditolak. Periksa MIDTRANS_SERVER_KEY di .env.';
            }

            throw new BusinessRuleException('Midtrans: '.$message);
        }

        return $data;
    }
}
