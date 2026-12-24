<?php

namespace Tests\Feature;

use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ApiSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        url()->forceRootUrl('http://localhost');
    }

    public function test_protected_routes_reject_unauthenticated_and_forged_bearer_requests(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->getJson('/api/v1/reservations')->assertStatus(401);

        $this->withHeaders([
            'Authorization' => 'Bearer forged_unverified_token',
        ])->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->withHeaders([
            'Authorization' => 'Bearer forged_unverified_token',
        ])->getJson('/api/v1/reservations')->assertStatus(401);
    }

    public function test_protected_routes_reject_hardcoded_internal_service_secret_fallback(): void
    {
        $this->withHeaders([
            'X-Internal-Service-Key' => 'santafe_internal_bridge_secret_key_2026',
        ])->getJson('/api/v1/reservations')->assertStatus(401);
    }

    public function test_service_bridge_accepts_valid_hmac_signature_and_rejects_invalid(): void
    {
        $secret = 'test_hmac_secret_for_bridge_verification';
        config(['services.internal_bridge.secret' => $secret]);

        $timestamp = (string) time();
        $path = '/api/v1/automation';
        $payload = $timestamp . '.GET.' . $path . '.';
        $signature = hash_hmac('sha256', $payload, $secret);

        // Valid HMAC passes middleware (controller may hit DB, so just assert not 401)
        $validResponse = $this->withHeaders([
            'X-Service-Timestamp' => $timestamp,
            'X-Service-Signature' => $signature,
        ])->getJson($path);
        $this->assertNotEquals(401, $validResponse->getStatusCode());

        // Invalid HMAC is rejected with 401
        $this->withHeaders([
            'X-Service-Timestamp' => $timestamp,
            'X-Service-Signature' => 'invalid_signature',
        ])->getJson($path)->assertStatus(401);
    }

    public function test_public_reservation_store_strips_client_controlled_payment_fields(): void
    {
        $mock = Mockery::mock(ReservationService::class);
        $mock->shouldReceive('createReservation')
            ->once()
            ->withArgs(function (array $data): bool {
                $this->assertArrayNotHasKey('payment_status', $data);
                $this->assertArrayNotHasKey('payment_amount', $data);
                $this->assertArrayNotHasKey('transaction_id', $data);
                $this->assertArrayNotHasKey('receipt_url', $data);
                return $data['guest_name'] === 'Jane Doe';
            })
            ->andReturn([
                'success' => true,
                'booking_id' => 1,
                'booking_ref' => 'REF-001',
            ]);

        $this->app->instance(ReservationService::class, $mock);

        $response = $this->postJson('/api/v1/reservations', [
            'room_type_id'   => 1,
            'check_in'       => '2026-12-25',
            'check_out'      => '2026-12-27',
            'guest_name'     => 'Jane Doe',
            'payment_status' => 'Paid',
            'payment_amount' => 9999,
            'transaction_id' => 'FORGED-TXN-123',
            'receipt_url'    => 'https://evil.example/receipt.png',
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);
    }
}
