<?php

namespace Tests\Feature\Admin;

use App\Services\FirestoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class AdminOrderStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_change_writes_timestamp_and_history_for_customer_timeline(): void
    {
        $order = [
            'orderId' => 'PO-TEST123456',
            'items' => [],
            'total' => 10000,
            'recipient' => ['nama' => 'Siti'],
            'paymentStatus' => 'berhasil',
            'fulfillment' => 'baru',
        ];

        $captured = null;

        $this->mock(FirestoreService::class, function (MockInterface $mock) use ($order, &$captured): void {
            $mock->shouldReceive('get')
                ->once()
                ->with((string) config('firebase.orders_collection'), 'PO-TEST123456')
                ->andReturn($order);

            $mock->shouldReceive('update')
                ->once()
                ->withArgs(function (string $collection, string $id, array $payload) use (&$captured): bool {
                    $captured = $payload;

                    return $collection === (string) config('firebase.orders_collection')
                        && $id === 'PO-TEST123456';
                })
                ->andReturn([]);
        });

        $this->actingAs($this->adminUser())
            ->from('/admin/pesanan')
            ->post('/admin/pesanan/PO-TEST123456/status', ['fulfillment' => 'diproses'])
            ->assertRedirect('/admin/pesanan')
            ->assertSessionHas('status');

        $this->assertIsArray($captured);
        $this->assertSame('diproses', $captured['fulfillment'] ?? null);
        $this->assertNotEmpty($captured['fulfillmentUpdatedAt'] ?? null);
        $this->assertSame('diproses', $captured['fulfillmentHistory'][0]['status'] ?? null);
        $this->assertNotEmpty($captured['fulfillmentHistory'][0]['at'] ?? null);
    }

    public function test_same_status_does_not_duplicate_history(): void
    {
        $order = [
            'orderId' => 'PO-TEST123456',
            'items' => [],
            'total' => 10000,
            'recipient' => ['nama' => 'Siti'],
            'paymentStatus' => 'berhasil',
            'fulfillment' => 'diproses',
            'fulfillmentHistory' => [
                ['status' => 'diproses', 'at' => '2026-12-06T10:00:00+07:00'],
            ],
        ];

        $captured = null;

        $this->mock(FirestoreService::class, function (MockInterface $mock) use ($order, &$captured): void {
            $mock->shouldReceive('get')->once()->andReturn($order);
            $mock->shouldReceive('update')
                ->once()
                ->withArgs(function (string $collection, string $id, array $payload) use (&$captured): bool {
                    $captured = $payload;

                    return true;
                })
                ->andReturn([]);
        });

        $this->actingAs($this->adminUser())
            ->post('/admin/pesanan/PO-TEST123456/status', ['fulfillment' => 'diproses'])
            ->assertRedirect();

        $this->assertIsArray($captured);
        $this->assertArrayNotHasKey('fulfillmentHistory', $captured);
        $this->assertArrayNotHasKey('fulfillmentUpdatedAt', $captured);
    }
}
