<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FirestoreService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * OrderController (Admin)
 * ------------------------------------------------------------------
 * Menampilkan daftar pesanan pre-order yang tersimpan di Cloud
 * Firestore (koleksi "orders"). Pembacaan dilakukan dari sisi server
 * memakai Service Account sehingga tidak memerlukan login Firebase.
 *
 * Bila Firebase belum dikonfigurasi, halaman tetap tampil dengan empty
 * state + pesan jujur (tidak ada data palsu).
 */
class OrderController extends Controller
{
    public function __construct(private readonly FirestoreService $firestore) {}

    public function index(): View
    {
        $orders = [];
        $error = null;

        try {
            if ($issue = $this->firestore->configurationIssue()) {
                $error = 'Panel admin belum bisa membaca Firestore. '.$issue
                    .' Unduh Service Account dari Firebase Console (Project settings → Service accounts → Generate new private key), simpan sebagai storage/app/firebase/service-account.json, lalu jalankan: php artisan acicu:firebase-check';
            } else {
                $orders = $this->firestore->all(
                    (string) config('firebase.orders_collection'),
                    limit: 100,
                    orderBy: 'createdAt',
                    direction: 'DESCENDING',
                );
            }
        } catch (\Throwable $e) {
            $error = 'Gagal memuat data pesanan dari Firestore: '.$e->getMessage();
        }

        return view('admin.orders', [
            'orders' => $orders,
            'error' => $error,
        ]);
    }

    /**
     * POST /admin/pesanan/{order}/status
     * PATCH /api/orders/{code}/status
     * Ubah tahap pengerjaan pesanan (terpisah dari status pembayaran).
     */
    public function updateStatus(Request $request, string $order): RedirectResponse|JsonResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9._-]{1,64}$/', $order) === 1, 404);

        $wantsJson = $request->expectsJson() || $request->is('api/*');
        $rawStatus = $request->input('status', $request->input('fulfillment'));
        $request->merge(['_status' => $rawStatus]);

        $data = $request->validate([
            '_status' => ['required', 'string', Rule::in(self::FULFILLMENT)],
        ]);
        $newStatus = (string) $data['_status'];

        $collection = (string) config('firebase.orders_collection');

        try {
            $existing = $this->firestore->get($collection, $order);
            if ($existing === null) {
                return $wantsJson
                    ? response()->json(['message' => 'Pesanan tidak ditemukan.'], 404)
                    : abort(404);
            }

            $previous = (string) ($existing['fulfillment'] ?? 'baru');
            $changed = $previous !== $newStatus;
            $now = now()->toIso8601String();
            $changedBy = (string) ($request->user()?->email ?? $request->user()?->name ?? 'admin');

            $payload = [
                'fulfillment' => $newStatus,
                'updatedAt' => $now,
            ];

            // Simpan riwayat perubahan agar timeline customer memakai waktu
            // yang benar-benar terjadi (bukan jadwal yang dikarang).
            $history = is_array($existing['fulfillmentHistory'] ?? null)
                ? $existing['fulfillmentHistory']
                : [];

            if ($changed) {
                $history[] = [
                    'status' => $newStatus,
                    'at' => $now,
                    'changed_by' => $changedBy,
                ];

                $payload['fulfillmentUpdatedAt'] = $now;
                $payload['fulfillmentHistory'] = array_slice($history, -20);
            }

            $this->firestore->update($collection, $order, $payload);
            Cache::put("order_stream:{$order}", $now, 3600);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($wantsJson) {
                return response()->json(['message' => 'Gagal mengubah status: '.$e->getMessage()], 500);
            }

            return back()->with('error', 'Gagal mengubah status: '.$e->getMessage());
        }

        if ($wantsJson) {
            return response()->json([
                'ok' => true,
                'order_code' => $order,
                'status' => $newStatus,
                'updated_at' => $payload['updatedAt'],
                'history' => $payload['fulfillmentHistory'] ?? $history,
            ]);
        }

        return back()->with('status', "Status pesanan {$order} diperbarui.");
    }

    /**
     * GET /admin/pesanan/ringkasan
     * Ringkasan 10 pesanan terbaru untuk notifikasi (badge + suara) di panel.
     */
    public function summary(): JsonResponse
    {
        try {
            $orders = $this->firestore->isConfigured()
                ? $this->firestore->all((string) config('firebase.orders_collection'), limit: 10, orderBy: 'createdAt', direction: 'DESCENDING')
                : [];
        } catch (\Throwable $e) {
            return response()->json(['events' => [], 'error' => true]);
        }

        $events = array_map(static fn (array $o): array => [
            'key' => ($o['orderId'] ?? '').':'.($o['paymentStatus'] ?? 'menunggu'),
            'id' => $o['orderId'] ?? '',
            'nama' => $o['recipient']['nama'] ?? '-',
            'total' => (int) ($o['total'] ?? 0),
            'status' => $o['paymentStatus'] ?? 'menunggu',
        ], $orders);

        return response()->json(['events' => $events]);
    }

    public const FULFILLMENT = ['baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan'];
}
