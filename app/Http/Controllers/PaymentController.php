<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\FirestoreService;
use App\Services\MidtransService;
use App\Services\OwnerNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PaymentController
 * ------------------------------------------------------------------
 * Menjembatani halaman pembayaran ACICU dengan Midtrans Snap (QRIS)
 * dan menyinkronkan status pembayaran ke Cloud Firestore.
 *
 * Alur:
 *  1. snapToken()   : browser minta token -> dikembalikan ke Snap.js.
 *  2. notification(): Midtrans memanggil webhook ini saat status berubah.
 *  3. status()      : (opsional) baca status pesanan dari Firestore.
 */
class PaymentController extends Controller
{
    public function __construct(
        private readonly MidtransService $midtrans,
        private readonly FirestoreService $firestore,
        private readonly OwnerNotifier $notifier,
    ) {}

    /**
     * POST /api/orders
     * Buat pesanan baru dari halaman checkout. Server menghasilkan order_code
     * unik yang sulit ditebak, menghitung ulang total dari tabel products,
     * dan menetapkan status awal "baru".
     */
    public function storeOrder(Request $request): JsonResponse
    {
        if (! $this->firestore->isConfigured()) {
            return response()->json(['message' => 'Layanan pemesanan belum dikonfigurasi di server.'], 503);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.id' => ['required', 'string', 'max:64'],
            'items.*.variant' => ['nullable', 'string', 'max:100'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'recipient' => ['required', 'array'],
            'recipient.nama' => ['required', 'string', 'min:1', 'max:100'],
            'recipient.whatsapp' => ['required', 'string', 'regex:/^(0|62|\+62)[0-9\s-]{8,16}$/'],
            'recipient.alamat' => ['required', 'string', 'min:8', 'max:500'],
            'recipient.catatan' => ['nullable', 'string', 'max:300'],
            'delivery' => ['required', 'array'],
            'delivery.tanggal' => ['required', 'date_format:Y-m-d'],
            'delivery.slot' => ['required', 'string', 'max:20'],
        ]);

        try {
            [$lines, $total] = $this->priceOrder(['items' => $validated['items']]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $orderCode = $this->generateOrderCode();
        $now = now()->toIso8601String();
        $collection = (string) config('firebase.orders_collection');

        $document = [
            'orderId' => $orderCode,
            'items' => array_map(static fn (array $l): array => [
                'id' => $l['id'],
                'name' => $l['name'],
                'variant' => $l['variant'],
                'price' => $l['price'],
                'qty' => $l['quantity'],
            ], $lines),
            'subtotal' => $total,
            'ongkir' => 0,
            'total' => $total,
            'recipient' => [
                'nama' => trim((string) $validated['recipient']['nama']),
                'whatsapp' => trim((string) $validated['recipient']['whatsapp']),
                'alamat' => trim((string) $validated['recipient']['alamat']),
                'catatan' => trim((string) ($validated['recipient']['catatan'] ?? '')),
            ],
            'delivery' => [
                'tanggal' => (string) $validated['delivery']['tanggal'],
                'slot' => (string) $validated['delivery']['slot'],
            ],
            'fulfillment' => 'baru',
            'paymentStatus' => 'menunggu',
            'fulfillmentUpdatedAt' => $now,
            'fulfillmentHistory' => [[
                'status' => 'baru',
                'at' => $now,
                'changed_by' => 'customer',
            ]],
            'source' => 'web',
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        try {
            $this->firestore->set($collection, $orderCode, $document);
        } catch (\Throwable $e) {
            Log::error('Firestore simpan pesanan baru gagal', ['order_id' => $orderCode, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Pesanan gagal disimpan. Coba lagi.'], 502);
        }

        Cache::put("order_stream:{$orderCode}", $now, 3600);

        return response()->json($this->publicOrderPayload($orderCode, $document), 201);
    }

    /**
     * POST /acicu/pembayaran/snap
     * Buat Snap token (QRIS). Harga & total DIHITUNG ULANG di server dari
     * tabel products; nilai harga/total dari browser tidak dipercaya.
     */
    public function snapToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
        ]);
        $orderId = $validated['order_id'];

        if (! $this->firestore->isConfigured()) {
            return response()->json(['message' => 'Penyimpanan pesanan (Firebase) belum dikonfigurasi di server.'], 503);
        }

        try {
            $order = $this->firestore->get((string) config('firebase.orders_collection'), $orderId);
        } catch (\Throwable $e) {
            Log::error('Firestore baca pesanan gagal', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Gagal membaca pesanan. Coba lagi.'], 502);
        }

        if (! $order) {
            return response()->json(['message' => 'Pesanan belum tersimpan. Kembali ke formulir dan ulangi pemesanan.'], 404);
        }

        if (($order['paymentStatus'] ?? 'menunggu') === 'berhasil') {
            return response()->json(['message' => 'Pesanan ini sudah dibayar.'], 409);
        }

        try {
            [$lines, $total] = $this->priceOrder($order);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Pakai ulang token yang masih baru agar tombol bayar bisa dibuka lagi.
        $existing = $order['payment']['snapToken'] ?? null;
        $issuedAt = isset($order['payment']['updatedAt']) ? strtotime((string) $order['payment']['updatedAt']) : 0;
        if ($existing && (int) ($order['payment']['amount'] ?? 0) === $total && $issuedAt > time() - 3600) {
            return response()->json(['token' => $existing, 'redirect_url' => null]);
        }

        $recipient = (array) ($order['recipient'] ?? []);

        try {
            $result = $this->midtrans->createSnapToken([
                'order_id' => $orderId,
                'gross_amount' => $total,
                'items' => $this->mapItemDetails($lines),
                'customer' => $this->mapCustomerDetails([
                    'first_name' => $recipient['nama'] ?? null,
                    'phone' => $recipient['whatsapp'] ?? null,
                    'address' => $recipient['alamat'] ?? null,
                ]),
            ]);
        } catch (\Throwable $e) {
            Log::error('Midtrans snapToken gagal', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return response()->json([
                'message' => 'Gagal membuat transaksi pembayaran. Silakan coba lagi atau buat pesanan baru.',
            ], 502);
        }

        $isNew = empty($existing);

        $this->persistPaymentMeta($orderId, [
            'items' => array_map(static fn (array $l): array => [
                'id' => $l['id'], 'name' => $l['name'], 'variant' => $l['variant'],
                'price' => $l['price'], 'qty' => $l['quantity'],
            ], $lines),
            'subtotal' => $total,
            'ongkir' => 0,
            'total' => $total,
            'paymentStatus' => 'menunggu',
            'payment' => [
                'provider' => 'midtrans',
                'method' => 'qris',
                'snapToken' => $result['token'],
                'amount' => $total,
                'updatedAt' => now()->toIso8601String(),
            ],
        ]);

        if ($isNew) {
            $this->notifier->notify(sprintf(
                'Pesanan baru %s dari %s - Rp%s (menunggu pembayaran)',
                $orderId,
                $recipient['nama'] ?? '-',
                number_format($total, 0, ',', '.')
            ));
        }

        return response()->json([
            'token' => $result['token'],
            'redirect_url' => $result['redirect_url'],
        ]);
    }

    /**
     * POST /midtrans/notification
     * Webhook dari Midtrans. Wajib dapat diakses publik (pakai tunnel saat lokal).
     */
    public function notification(Request $request): JsonResponse
    {
        $payload = $request->all();

        if (! $this->isValidSignature($payload)) {
            Log::warning('Midtrans notification: signature tidak valid', $payload);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $orderId = (string) ($payload['order_id'] ?? '');

        if ($orderId !== '') {
            $this->applyTransaction($orderId, $payload);
        }

        return response()->json(['message' => 'OK']);
    }

    /**
     * GET /acicu/status/{order}
     * Baca detail pesanan dari Firestore untuk halaman Status Pesanan customer.
     *
     * Endpoint hanya mengembalikan satu dokumen berdasarkan ID pesanan dan
     * tidak pernah mengembalikan daftar pesanan. Data sensitif internal
     * (token Snap, ID transaksi, dsb.) tidak disertakan.
     */
    public function status(Request $request, string $order): JsonResponse
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $order) || ! $this->firestore->isConfigured()) {
            return response()->json(['message' => 'Pesanan tidak ditemukan'], 404);
        }

        try {
            $data = $this->firestore->get((string) config('firebase.orders_collection'), $order);
        } catch (\Throwable $e) {
            Log::error('Firestore baca status pesanan gagal', [
                'order_id' => $order,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Status pesanan gagal dimuat. Coba lagi.'], 502);
        }

        if (! $data) {
            return response()->json(['message' => 'Pesanan tidak ditemukan'], 404);
        }

        // ID lama berformat PO-1234 mudah ditebak. Untuk pesanan lama itu,
        // cocokkan nomor WhatsApp penerima sebagai bukti kepemilikan.
        // ID acak baru (mis. PO-7F3K9Q2M1Z) tidak memerlukan pemeriksaan ini.
        $phone = $request->header('X-Order-Phone', $request->query('phone'));
        if ($this->isLegacyOrderId($order) && ! $this->phoneMatchesOrder($data, $phone)) {
            return response()->json(['message' => 'Pesanan tidak ditemukan'], 404);
        }

        return response()
            ->json($this->publicOrderPayload($order, $data))
            ->header('Cache-Control', 'no-store, max-age=0');
    }

    /**
     * GET /api/orders/{code}/stream
     * Server-Sent Events (SSE) untuk pembaruan status pesanan secara realtime.
     * Customer hanya berlangganan pada order_code miliknya.
     */
    public function stream(Request $request, string $order): StreamedResponse
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $order) || ! $this->firestore->isConfigured()) {
            abort(404);
        }

        $initial = $this->fetchAuthorizedOrder($request, $order);
        if ($initial === null) {
            abort(404);
        }

        return response()->stream(function () use ($order, $initial): void {
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(false);
            }

            echo "retry: 1500\n\n";
            $lastVersion = (string) Cache::get("order_stream:{$order}", '');
            $payload = $this->publicOrderPayload($order, $initial);
            $lastHash = md5((string) json_encode($payload));

            echo "event: status\n";
            echo 'data: '.json_encode($payload)."\n\n";
            @ob_flush();
            @flush();

            // Windows `php artisan serve` berjalan single-threaded; menahan loop SSE
            // akan memblokir request PATCH admin. Tutup segera agar EventSource
            // reconnect tiap 1.5 detik tanpa memblokir server.
            if (PHP_SAPI === 'cli-server' && PHP_OS_FAMILY === 'Windows') {
                return;
            }

            $startedAt = time();
            $lastKeepalive = $startedAt;

            while (! connection_aborted() && (time() - $startedAt) < 20) {
                usleep(500_000);

                $currentVersion = (string) Cache::get("order_stream:{$order}", '');
                if ($currentVersion !== '' && $currentVersion !== $lastVersion) {
                    $lastVersion = $currentVersion;
                    $fresh = $this->firestore->get((string) config('firebase.orders_collection'), $order);
                    if (is_array($fresh)) {
                        $nextPayload = $this->publicOrderPayload($order, $fresh);
                        $nextHash = md5((string) json_encode($nextPayload));
                        if ($nextHash !== $lastHash) {
                            $lastHash = $nextHash;
                            echo "event: status\n";
                            echo 'data: '.json_encode($nextPayload)."\n\n";
                            @ob_flush();
                            @flush();
                        }
                    }
                } elseif ((time() - $lastKeepalive) >= 10) {
                    $lastKeepalive = time();
                    echo ": keepalive\n\n";
                    @ob_flush();
                    @flush();
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * POST /acicu/pembayaran/verify
     * Verifikasi status langsung ke Midtrans, dipicu browser setelah pembayaran.
     * Berguna sebagai fallback saat webhook belum dapat menjangkau server
     * (mis. server masih diakses lewat IP:port tanpa domain/HTTPS).
     */
    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
        ]);

        $orderId = $validated['order_id'];

        try {
            $transaction = $this->midtrans->getTransactionStatus($orderId);
        } catch (\Throwable $e) {
            Log::error('Midtrans verify gagal', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Gagal memverifikasi status pembayaran.'], 502);
        }

        $status = $this->applyTransaction($orderId, $transaction);

        return response()->json([
            'order_id' => $orderId,
            'paymentStatus' => $status ?? 'menunggu',
        ]);
    }

    /* ==============================================================
     |  Helpers
     * ============================================================== */

    /**
     * Ambil dokumen pesanan jika format valid dan lolos verifikasi kepemilikan.
     *
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizedOrder(Request $request, string $order): ?array
    {
        $data = $this->firestore->get((string) config('firebase.orders_collection'), $order);
        if (! $data) {
            return null;
        }

        // ID lama berformat PO-1234 mudah ditebak; wajib cocokkan nomor WhatsApp.
        $phone = $request->header('X-Order-Phone', $request->query('phone'));
        if ($this->isLegacyOrderId($order) && ! $this->phoneMatchesOrder($data, $phone)) {
            return null;
        }

        return $data;
    }

    /**
     * Generate order_code unik yang sulit ditebak (PO-XXXXXXXXXX).
     */
    private function generateOrderCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $len = strlen($alphabet);
        $code = '';

        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, $len - 1)];
        }

        return 'PO-'.$code;
    }

    /**
     * Bentuk data pesanan yang aman ditampilkan ke customer.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function publicOrderPayload(string $order, array $data): array
    {
        $recipient = is_array($data['recipient'] ?? null) ? $data['recipient'] : [];
        $delivery = is_array($data['delivery'] ?? null) ? $data['delivery'] : [];
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $images = $this->itemImages($items);
        $fulfillment = (string) ($data['fulfillment'] ?? 'baru');
        $paymentStatus = (string) ($data['paymentStatus'] ?? 'menunggu');

        return [
            'order_id' => $order,
            'order_code' => $order,
            'status' => $fulfillment,
            'payment_status' => $paymentStatus === 'berhasil' ? 'lunas' : ($paymentStatus === 'menunggu' ? 'menunggu_pembayaran' : $paymentStatus),
            'items' => array_values(array_map(static function (mixed $item) use ($images): array {
                $item = is_array($item) ? $item : [];
                $slug = (string) ($item['id'] ?? '');

                return [
                    'id' => $slug,
                    'name' => (string) ($item['name'] ?? ''),
                    'variant' => (string) ($item['variant'] ?? ''),
                    'price' => (int) ($item['price'] ?? 0),
                    'qty' => (int) ($item['qty'] ?? 0),
                    'image' => $images[$slug] ?? '',
                ];
            }, $items)),
            'subtotal' => (int) ($data['subtotal'] ?? 0),
            'ongkir' => (int) ($data['ongkir'] ?? 0),
            'total' => (int) ($data['total'] ?? 0),
            'recipient' => [
                'nama' => (string) ($recipient['nama'] ?? ''),
                'whatsapp' => (string) ($recipient['whatsapp'] ?? ''),
                'alamat' => (string) ($recipient['alamat'] ?? ''),
                'catatan' => (string) ($recipient['catatan'] ?? ''),
            ],
            'delivery' => [
                'tanggal' => (string) ($delivery['tanggal'] ?? ''),
                'slot' => (string) ($delivery['slot'] ?? ''),
            ],
            'paymentStatus' => $paymentStatus,
            'fulfillment' => $fulfillment,
            'createdAt' => $this->stringOrNull($data['createdAt'] ?? $data['orderedAt'] ?? null),
            'updatedAt' => $this->stringOrNull($data['_updatedAt'] ?? $data['updatedAt'] ?? null),
            'fulfillmentUpdatedAt' => $this->stringOrNull($data['fulfillmentUpdatedAt'] ?? null),
            'paidAt' => $this->stringOrNull($payment['paidAt'] ?? null),
            'history' => is_array($data['fulfillmentHistory'] ?? null) ? array_values($data['fulfillmentHistory']) : [],
            'timeline' => $this->buildOrderTimeline($data),
        ];
    }

    /**
     * Gambar produk terkini untuk item pesanan (berdasarkan slug).
     * Gambar tidak disimpan di dokumen pesanan, jadi diambil dari katalog.
     *
     * @param  array<int|string, mixed>  $items
     * @return array<string, string>
     */
    private function itemImages(array $items): array
    {
        $slugs = [];

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $slugs[] = $item['id'];
            }
        }

        if ($slugs === []) {
            return [];
        }

        $images = [];

        $products = Product::query()
            ->whereIn('slug', array_values(array_unique($slugs)))
            ->get(['slug', 'image']);

        foreach ($products as $product) {
            $images[(string) $product->slug] = $product->imageUrl();
        }

        return $images;
    }

    /**
     * Susun riwayat status dari data yang benar-benar tersimpan di Firestore.
     * Waktu tahap lama diambil dari fulfillmentHistory (diisi panel admin).
     * Bila riwayat lama belum ada, waktu tidak dikarang.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{key: string, label: string, state: string, at: string|null, note: string|null}>
     */
    private function buildOrderTimeline(array $data): array
    {
        $paymentStatus = (string) ($data['paymentStatus'] ?? 'menunggu');
        $fulfillment = (string) ($data['fulfillment'] ?? 'baru');
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $history = $this->fulfillmentHistory($data);

        $createdAt = $this->stringOrNull($data['createdAt'] ?? $data['orderedAt'] ?? null);
        $currentAt = $this->stringOrNull($data['fulfillmentUpdatedAt'] ?? $data['updatedAt'] ?? null);

        $steps = [[
            'key' => 'dibuat',
            'label' => 'Pesanan dibuat',
            'state' => 'done',
            'at' => $createdAt,
            'note' => null,
        ]];

        if ($paymentStatus === 'berhasil') {
            $steps[] = [
                'key' => 'dibayar',
                'label' => 'Pembayaran diterima',
                'state' => 'done',
                'at' => $this->stringOrNull($payment['paidAt'] ?? null),
                'note' => null,
            ];
        } elseif ($paymentStatus === 'gagal') {
            $steps[] = [
                'key' => 'dibayar',
                'label' => 'Pembayaran gagal',
                'state' => 'failed',
                'at' => $this->stringOrNull($payment['updatedAt'] ?? null),
                'note' => 'Hubungi penjual untuk membuat pesanan baru.',
            ];
        } elseif ($paymentStatus === 'refund') {
            $steps[] = [
                'key' => 'dibayar',
                'label' => 'Pembayaran dikembalikan',
                'state' => 'failed',
                'at' => $this->stringOrNull($payment['updatedAt'] ?? null),
                'note' => 'Dana pesanan telah dikembalikan.',
            ];
        } else {
            $steps[] = [
                'key' => 'dibayar',
                'label' => 'Menunggu pembayaran',
                'state' => 'next',
                'at' => null,
                'note' => null,
            ];
        }

        if ($fulfillment === 'dibatalkan') {
            $steps[] = [
                'key' => 'dibatalkan',
                'label' => 'Pesanan dibatalkan',
                'state' => 'failed',
                'at' => $history['dibatalkan'] ?? $currentAt,
                'note' => 'Pesanan ini dibatalkan oleh penjual.',
            ];

            return $steps;
        }

        $stages = [
            'diproses' => 'Pesanan diproses',
            'dikirim' => 'Pesanan dikirim',
            'selesai' => 'Pesanan selesai',
        ];
        $stageKeys = array_keys($stages);
        $currentIndex = match ($fulfillment) {
            'diproses' => 0,
            'dikirim' => 1,
            'selesai' => 2,
            default => -1,
        };

        foreach ($stageKeys as $index => $key) {
            if ($index <= $currentIndex) {
                $at = $history[$key] ?? ($index === $currentIndex ? $currentAt : null);

                $steps[] = [
                    'key' => $key,
                    'label' => $stages[$key],
                    'state' => 'done',
                    'at' => $at,
                    'note' => $at === null ? 'Waktu perubahan tidak tercatat.' : null,
                ];

                continue;
            }

            $steps[] = [
                'key' => $key,
                'label' => $stages[$key],
                'state' => $paymentStatus === 'berhasil' && $index === $currentIndex + 1
                    ? 'next'
                    : 'pending',
                'at' => null,
                'note' => null,
            ];
        }

        return $steps;
    }

    /**
     * Peta status pengerjaan -> waktu perubahan (ISO 8601).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function fulfillmentHistory(array $data): array
    {
        $history = $data['fulfillmentHistory'] ?? null;

        if (! is_array($history)) {
            return [];
        }

        $map = [];

        foreach ($history as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $status = $entry['status'] ?? null;
            $at = $entry['at'] ?? null;

            if (is_string($status) && is_string($at) && $status !== '' && $at !== '') {
                $map[$status] = $at;
            }
        }

        return $map;
    }

    private function isLegacyOrderId(string $order): bool
    {
        return preg_match('/^PO-\d{1,6}$/i', $order) === 1;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function phoneMatchesOrder(array $data, mixed $provided): bool
    {
        $recipient = is_array($data['recipient'] ?? null) ? $data['recipient'] : [];
        $storedPhone = $recipient['whatsapp'] ?? null;

        $provided = $this->normalizePhone(is_string($provided) ? $provided : null);
        $stored = $this->normalizePhone(is_string($storedPhone) ? $storedPhone : null);

        return $provided !== '' && $stored !== '' && hash_equals($stored, $provided);
    }

    private function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Hitung ulang item & total dari tabel products (sumber harga resmi).
     *
     * @param  array<string, mixed>  $order
     * @return array{0: array<int, array{id: string, name: string, variant: string, price: int, quantity: int}>, 1: int}
     */
    private function priceOrder(array $order): array
    {
        $items = (array) ($order['items'] ?? []);

        if ($items === [] || count($items) > 30) {
            throw new \InvalidArgumentException('Daftar pesanan tidak valid.');
        }

        $lines = [];
        $total = 0;

        foreach ($items as $item) {
            $item = (array) $item;
            $qty = (int) ($item['qty'] ?? 0);

            if ($qty < 1 || $qty > 99) {
                throw new \InvalidArgumentException('Jumlah item tidak valid.');
            }

            $product = Product::active()->where('slug', (string) ($item['id'] ?? ''))->first();

            if (! $product) {
                throw new \InvalidArgumentException('Ada produk yang sudah tidak tersedia. Silakan pesan ulang.');
            }

            $lines[] = [
                'id' => (string) $product->slug,
                'name' => (string) $product->name,
                'variant' => (string) ($item['variant'] ?? ''),
                'price' => (int) $product->price,
                'quantity' => $qty,
            ];
            $total += (int) $product->price * $qty;
        }

        if ($total < 1) {
            throw new \InvalidArgumentException('Total pesanan tidak valid.');
        }

        return [$lines, $total];
    }

    /**
     * Terapkan hasil transaksi Midtrans (webhook / verify) ke pesanan.
     * Aman terhadap: nominal tidak cocok, notifikasi terlambat, dan duplikat.
     *
     * @param  array<string, mixed>  $txn
     * @return string|null status pesanan setelah diproses (null = tidak ditemukan)
     */
    private function applyTransaction(string $orderId, array $txn): ?string
    {
        if (! $this->firestore->isConfigured()) {
            return null;
        }

        try {
            $order = $this->firestore->get((string) config('firebase.orders_collection'), $orderId);
        } catch (\Throwable $e) {
            Log::error('Firestore baca pesanan gagal', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $order) {
            Log::warning('Transaksi untuk pesanan yang tidak dikenal', ['order_id' => $orderId]);

            return null;
        }

        $current = (string) ($order['paymentStatus'] ?? 'menunggu');

        if ((int) round((float) ($txn['gross_amount'] ?? 0)) !== (int) ($order['total'] ?? -1)) {
            Log::warning('Nominal transaksi tidak cocok dengan pesanan', [
                'order_id' => $orderId,
                'midtrans' => $txn['gross_amount'] ?? null,
                'order' => $order['total'] ?? null,
            ]);

            return $current;
        }

        $new = $this->mapTransactionStatus(
            (string) ($txn['transaction_status'] ?? ''),
            (string) ($txn['fraud_status'] ?? '')
        );

        // Jangan menurunkan status: "berhasil" tidak boleh kembali ke menunggu/gagal,
        // dan pesanan yang sudah refund tetap refund.
        if (($current === 'berhasil' && in_array($new, ['menunggu', 'gagal'], true))
            || ($current === 'refund' && $new !== 'refund')) {
            return $current;
        }

        $this->persistPaymentMeta($orderId, [
            'paymentStatus' => $new,
            'payment' => [
                'provider' => 'midtrans',
                'method' => $txn['payment_type'] ?? 'qris',
                'snapToken' => $order['payment']['snapToken'] ?? null,
                'amount' => $order['payment']['amount'] ?? (int) ($order['total'] ?? 0),
                'transactionId' => $txn['transaction_id'] ?? null,
                'transactionStatus' => $txn['transaction_status'] ?? null,
                'fraudStatus' => $txn['fraud_status'] ?? null,
                'grossAmount' => $txn['gross_amount'] ?? null,
                'paidAt' => $new === 'berhasil'
                    ? ($order['payment']['paidAt'] ?? now()->toIso8601String())
                    : ($order['payment']['paidAt'] ?? null),
                'updatedAt' => now()->toIso8601String(),
            ],
        ]);

        if ($new === 'berhasil' && $current !== 'berhasil') {
            $this->notifier->notify(sprintf(
                'Pembayaran masuk: %s - %s - Rp%s',
                $orderId,
                ($order['recipient']['nama'] ?? '-'),
                number_format((int) ($order['total'] ?? 0), 0, ',', '.')
            ));
        }

        return $new;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function mapItemDetails(array $items): array
    {
        return array_map(static function (array $item): array {
            $name = (string) $item['name'];

            if (! empty($item['variant'])) {
                $name .= ' ('.$item['variant'].')';
            }

            return [
                'id' => (string) ($item['id'] ?? $item['name']),
                'name' => mb_substr($name, 0, 50),
                'price' => (int) $item['price'],
                'quantity' => (int) $item['quantity'],
            ];
        }, $items);
    }

    /**
     * @param  array<string, mixed>  $customer
     * @return array<string, mixed>
     */
    private function mapCustomerDetails(array $customer): array
    {
        $details = array_filter([
            'first_name' => $customer['first_name'] ?? null,
            'phone' => $customer['phone'] ?? null,
        ], static fn ($value) => filled($value));

        if (! empty($customer['address'])) {
            $details['billing_address'] = ['address' => $customer['address']];
            $details['shipping_address'] = ['address' => $customer['address']];
        }

        return $details;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isValidSignature(array $payload): bool
    {
        $serverKey = (string) config('midtrans.signature_key');

        if ($serverKey === '' || empty($payload['signature_key'])) {
            return false;
        }

        $expected = hash('sha512', ($payload['order_id'] ?? '')
            .($payload['status_code'] ?? '')
            .($payload['gross_amount'] ?? '')
            .$serverKey);

        return hash_equals($expected, (string) $payload['signature_key']);
    }

    private function mapTransactionStatus(string $transactionStatus, string $fraudStatus): string
    {
        return match ($transactionStatus) {
            'capture' => $fraudStatus === 'challenge' ? 'menunggu' : 'berhasil',
            'settlement' => 'berhasil',
            'pending' => 'menunggu',
            'deny', 'cancel', 'expire', 'failure' => 'gagal',
            'refund', 'partial_refund' => 'refund',
            default => 'menunggu',
        };
    }

    /**
     * Tulis ke Firestore tanpa menggagalkan alur utama bila Firebase belum siap.
     *
     * @param  array<string, mixed>  $data
     */
    private function persistPaymentMeta(string $orderId, array $data): void
    {
        if (! $this->firestore->isConfigured()) {
            return;
        }

        try {
            $this->firestore->update(
                (string) config('firebase.orders_collection'),
                $orderId,
                $data
            );
            Cache::put("order_stream:{$orderId}", now()->toIso8601String(), 3600);
        } catch (\Throwable $e) {
            Log::error('Firestore sync gagal', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
