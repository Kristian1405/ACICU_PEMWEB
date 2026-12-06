<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FirestoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class PaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_snap_rejects_malformed_order_id(): void
    {
        $this->postJson('/acicu/pembayaran/snap', ['order_id' => '../../x'])
            ->assertStatus(422);
    }

    public function test_snap_ignores_client_amounts_and_needs_server_side_order(): void
    {
        // Tanpa Firebase terkonfigurasi, server menolak (tidak mempercayai harga dari klien).
        $this->postJson('/acicu/pembayaran/snap', ['order_id' => 'PO-1234', 'gross_amount' => 1])
            ->assertStatus(503);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $this->postJson('/midtrans/notification', [
            'order_id' => 'PO-1234',
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'signature_key' => 'palsu',
            'transaction_status' => 'settlement',
        ])->assertStatus(403);
    }

    public function test_status_endpoint_hides_unknown_orders(): void
    {
        $this->getJson('/acicu/status/PO-9999')->assertStatus(404);
    }

    public function test_legacy_numeric_order_ids_require_matching_whatsapp(): void
    {
        $order = [
            'orderId' => 'PO-1234',
            'items' => [],
            'total' => 10000,
            'recipient' => [
                'nama' => 'Siti',
                'whatsapp' => '08123456789',
            ],
            'paymentStatus' => 'berhasil',
            'fulfillment' => 'selesai',
        ];

        $this->mock(FirestoreService::class, function (MockInterface $mock) use ($order): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('get')->andReturn($order);
        });

        $this->getJson('/acicu/status/PO-1234')->assertStatus(404);

        $this->getJson('/acicu/status/PO-1234', ['X-Order-Phone' => '+62 812-3456-789'])
            ->assertOk()
            ->assertJsonPath('order_id', 'PO-1234');
    }

    public function test_customer_status_page_no_longer_shows_simulation_labels(): void
    {
        $this->get('/acicu/status')
            ->assertOk()
            ->assertSee('Status Pesanan')
            ->assertDontSee('DATA SIMULASI')
            ->assertDontSee('ID Pesanan (Simulasi)')
            ->assertDontSee('Jadwal Rencana Simulasi');
    }

    public function test_status_endpoint_returns_actual_order_without_internal_payment_data(): void
    {
        $order = [
            'orderId' => 'PO-TEST123456',
            'items' => [[
                'id' => 'es-pisang',
                'name' => 'Es Pisang',
                'variant' => 'Cokelat',
                'price' => 15000,
                'qty' => 2,
            ]],
            'subtotal' => 30000,
            'ongkir' => 0,
            'total' => 30000,
            'recipient' => [
                'nama' => 'Siti',
                'whatsapp' => '08123456789',
                'alamat' => 'Jl. Mawar 1',
                'catatan' => 'Pedas',
            ],
            'delivery' => ['tanggal' => '2026-12-07', 'slot' => '11:00'],
            'paymentStatus' => 'berhasil',
            'fulfillment' => 'diproses',
            'createdAt' => '2026-12-06T10:00:00+07:00',
            'updatedAt' => '2026-12-06T10:30:00+07:00',
            'fulfillmentUpdatedAt' => '2026-12-06T10:30:00+07:00',
            'fulfillmentHistory' => [
                ['status' => 'diproses', 'at' => '2026-12-06T10:30:00+07:00'],
            ],
            'payment' => [
                'snapToken' => 'secret-snap-token',
                'transactionId' => 'secret-transaction-id',
                'paidAt' => '2026-12-06T10:15:00+07:00',
            ],
        ];

        $this->mock(FirestoreService::class, function (MockInterface $mock) use ($order): void {
            $mock->shouldReceive('isConfigured')->once()->andReturn(true);
            $mock->shouldReceive('get')
                ->once()
                ->with((string) config('firebase.orders_collection'), 'PO-TEST123456')
                ->andReturn($order);
        });

        $response = $this->getJson('/acicu/status/PO-TEST123456');

        $response->assertOk()
            ->assertJsonPath('order_id', 'PO-TEST123456')
            ->assertJsonPath('recipient.nama', 'Siti')
            ->assertJsonPath('total', 30000)
            ->assertJsonPath('paymentStatus', 'berhasil')
            ->assertJsonPath('fulfillment', 'diproses')
            ->assertJsonPath('timeline.0.key', 'dibuat')
            ->assertJsonPath('timeline.2.key', 'diproses')
            ->assertJsonPath('timeline.2.state', 'done')
            ->assertJsonPath('timeline.2.at', '2026-12-06T10:30:00+07:00')
            ->assertJsonPath('timeline.3.state', 'next');

        $body = (array) $response->json();
        $this->assertArrayNotHasKey('payment', $body);
        $this->assertStringNotContainsString('secret-snap-token', (string) $response->getContent());
        $this->assertStringNotContainsString('secret-transaction-id', (string) $response->getContent());
    }

    public function test_listed_admin_only_when_allowlist_is_set(): void
    {
        config(['acicu.admin_emails' => ['pemilik@acicu.test']]);

        $this->actingAs(User::factory()->create())
            ->get('/admin/dashboard')
            ->assertForbidden();
    }

    public function test_non_admin_cannot_log_in_to_admin_panel(): void
    {
        config(['acicu.admin_emails' => ['pemilik@acicu.test']]);
        $user = User::factory()->create();

        $this->from('/admin/login')
            ->post('/admin/login', ['username' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('username');

        $this->assertGuest();
    }
}
