<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\Booking;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReservationApiTest extends TestCase
{
    use RefreshDatabase;

    private RoomType $roomType;
    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createReservationTables();

        Setting::set('deposit_percentage', '50');

        $this->roomType = RoomType::create([
            'name'        => 'beach_villa',
            'total_rooms' => 1,
            'price'       => 3500.00,
        ]);

        $this->room = Room::create([
            'room_number'     => 'BV-101',
            'name'            => 'Beach Villa 101',
            'type'            => 'beach_villa',
            'price_per_night' => 3500.00,
            'capacity'        => 4,
            'status'          => 'ready',
        ]);
    }

    private function createReservationTables(): void
    {
        if (!Schema::hasTable('administrators')) {
            Schema::create('administrators', function (Blueprint $table) {
                $table->id();
                $table->string('username')->unique();
                $table->string('password');
                $table->string('email')->nullable();
                $table->string('profile_photo')->nullable();
                $table->unsignedInteger('failed_login_count')->default(0);
                $table->dateTime('locked_until')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('room_types')) {
            Schema::create('room_types', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->integer('total_rooms')->default(0);
                $table->decimal('price', 10, 2);
                $table->string('image_url')->nullable();
                $table->text('gallery_images')->nullable();
            });
        }

        if (!Schema::hasTable('rooms')) {
            Schema::create('rooms', function (Blueprint $table) {
                $table->id();
                $table->string('room_number');
                $table->string('name');
                $table->string('type');
                $table->decimal('price_per_night', 10, 2)->nullable();
                $table->integer('capacity')->default(2);
                $table->string('status')->default('ready');
            });
        }

        if (!Schema::hasTable('bookings')) {
            Schema::create('bookings', function (Blueprint $table) {
                $table->id();
                $table->string('guest_name');
                $table->string('guest_email')->nullable();
                $table->string('guest_phone')->nullable();
                $table->string('guest_country')->nullable();
                $table->string('guest_type')->nullable();
                $table->date('check_in');
                $table->date('check_out');
                $table->integer('guests_count')->default(1);
                $table->integer('extra_adults')->default(0);
                $table->integer('extra_children')->default(0);
                $table->unsignedBigInteger('room_id')->nullable();
                $table->unsignedBigInteger('room_type_id')->nullable();
                $table->string('accommodation_name')->nullable();
                $table->string('eta')->nullable();
                $table->string('status')->default('Pending');
                $table->dateTime('checked_in_at')->nullable();
                $table->dateTime('checked_out_at')->nullable();
                $table->string('checkin_token')->nullable();
                $table->string('payment_method')->nullable();
                $table->string('cancellation_token')->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->string('cancellation_reason')->nullable();
                $table->text('guest_special_requests')->nullable();
                $table->text('guest_notes')->nullable();
                $table->dateTime('payment_deadline')->nullable();
                $table->string('payment_status')->nullable();
                $table->string('promo_code')->nullable();
                $table->decimal('discount_amount', 10, 2)->default(0);
                $table->dateTime('prearrival_reminder_sent_at')->nullable();
                $table->dateTime('checkout_notified_at')->nullable();
                $table->string('balance_status')->nullable();
                $table->dateTime('balance_due_at')->nullable();
                $table->dateTime('balance_paid_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('payments')) {
            Schema::create('payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('booking_id');
                $table->string('guest_name')->nullable();
                $table->string('guest_email')->nullable();
                $table->decimal('amount', 10, 2);
                $table->string('payment_method')->nullable();
                $table->string('transaction_id')->nullable();
                $table->string('status')->default('pending');
                $table->dateTime('paid_at')->nullable();
                $table->string('receipt_url')->nullable();
                $table->string('purpose')->nullable();
                $table->decimal('amount_tendered', 10, 2)->nullable();
                $table->decimal('change_amount', 10, 2)->nullable();
            });
        }

        if (!Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table) {
                $table->string('setting_key')->primary();
                $table->text('setting_value')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (!Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->text('message');
                $table->string('type')->default('info');
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function test_calculate_endpoint_computes_pricing_and_welcome10_promo(): void
    {
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(7)->toDateString();

        $response = $this->postJson('/api/v1/reservations/calculate', [
            'room_type_id' => $this->roomType->id,
            'check_in'     => $checkIn,
            'check_out'    => $checkOut,
            'extra_adults' => 1,
            'promo_code'   => 'welcome10',
        ]);

        // 2 nights * 3500 = 7000 + (1 * 500 * 2 = 1000) = 8000 subtotal
        // WELCOME10 => 10% discount = 800, total = 7200, deposit (50%) = 3600
        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data'    => [
                    'room_type_id'    => $this->roomType->id,
                    'nights'          => 2,
                    'base_total'      => 7000.0,
                    'extra_adult_fee' => 1000.0,
                    'subtotal'        => 8000.0,
                    'discount_amount' => 800.0,
                    'total_amount'    => 7200.0,
                    'deposit_percent' => 50.0,
                    'deposit_amount'  => 3600.0,
                ],
            ]);
    }

    public function test_calculate_endpoint_returns_422_for_invalid_dates_or_missing_room_type(): void
    {
        $today = now()->toDateString();

        $invalidDateRes = $this->postJson('/api/v1/reservations/calculate', [
            'room_type_id' => $this->roomType->id,
            'check_in'     => $today,
            'check_out'    => $today,
        ]);

        $invalidDateRes->assertStatus(422)
            ->assertJsonValidationErrors(['check_out']);

        $missingTypeRes = $this->postJson('/api/v1/reservations/calculate', [
            'room_type_id' => 99999,
            'check_in'     => now()->addDays(2)->toDateString(),
            'check_out'    => now()->addDays(4)->toDateString(),
        ]);

        $missingTypeRes->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_store_creates_reservation_payment_and_blocks_double_booking(): void
    {
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(12)->toDateString();

        $response = $this->postJson('/api/v1/reservations', [
            'room_type_id'   => $this->roomType->id,
            'check_in'       => $checkIn,
            'check_out'      => $checkOut,
            'guest_name'     => 'Juan Dela Cruz',
            'guest_email'    => 'juan@example.com',
            'guest_phone'    => '09171234567',
            'guests_count'   => 2,
            'payment_method' => 'GCash',
            'payment_amount' => 3150.00,
            'promo_code'     => 'WELCOME10',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('room', 'Beach Villa 101')
            ->assertJsonPath('pricing.discount_amount', 700)
            ->assertJsonPath('pricing.total_amount', 6300)
            ->assertJsonPath('available', 0);

        $this->assertDatabaseHas('bookings', [
            'guest_name'   => 'Juan Dela Cruz',
            'room_id'      => $this->room->id,
            'room_type_id' => $this->roomType->id,
            'promo_code'   => 'WELCOME10',
            'status'       => 'Pending',
        ]);

        $this->assertDatabaseHas('notifications', [
            'title' => 'New Reservation Created',
            'type'  => 'info',
        ]);

        // Second overlapping booking on the same single-unit room type returns 422
        $soldOutRes = $this->postJson('/api/v1/reservations', [
            'room_type_id' => $this->roomType->id,
            'check_in'     => $checkIn,
            'check_out'    => $checkOut,
            'guest_name'   => 'Maria Clara',
        ]);

        $soldOutRes->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('available', 0);
    }

    public function test_store_returns_422_on_validation_errors(): void
    {
        $response = $this->postJson('/api/v1/reservations', [
            'room_type_id' => $this->roomType->id,
            'check_in'     => now()->addDays(3)->toDateString(),
            'check_out'    => now()->addDays(1)->toDateString(),
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['check_out', 'guest_name']);
    }

    public function test_protected_lifecycle_routes_require_auth_and_transition_booking_states(): void
    {
        $booking = Booking::create([
            'room_type_id'       => $this->roomType->id,
            'room_id'            => $this->room->id,
            'accommodation_name' => $this->room->name,
            'guest_name'         => 'Pedro Penduko',
            'guest_email'        => 'pedro@example.com',
            'check_in'           => now()->addDays(1)->toDateString(),
            'check_out'          => now()->addDays(3)->toDateString(),
            'status'             => 'Pending',
        ]);

        // Unauthenticated requests are rejected with 401
        $this->getJson('/api/v1/reservations')->assertStatus(401);
        $this->postJson("/api/v1/reservations/{$booking->id}/confirm")->assertStatus(401);
        $this->postJson("/api/v1/reservations/{$booking->id}/checkin")->assertStatus(401);
        $this->postJson("/api/v1/reservations/{$booking->id}/checkout")->assertStatus(401);
        $this->postJson("/api/v1/reservations/{$booking->id}/cancel")->assertStatus(401);

        $admin = Administrator::create([
            'username' => 'res_admin',
            'email'    => 'resadmin@santafe.test',
            'password' => Hash::make('AdminPass1!'),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reservations?search=Pedro')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.guest_name', 'Pedro Penduko');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/reservations/{$booking->id}/confirm")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('Confirmed', $booking->fresh()->status);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/reservations/{$booking->id}/checkin")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('Checked In', $booking->fresh()->status);
        $this->assertSame('occupied', $this->room->fresh()->status);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/reservations/{$booking->id}/checkout")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('Checked Out', $booking->fresh()->status);
        $this->assertSame('ready', $this->room->fresh()->status);

        // Create another booking to verify cancellation releases room status
        $occupiedBooking = Booking::create([
            'room_type_id'       => $this->roomType->id,
            'room_id'            => $this->room->id,
            'accommodation_name' => $this->room->name,
            'guest_name'         => 'Ana Reyes',
            'check_in'           => now()->addDays(4)->toDateString(),
            'check_out'          => now()->addDays(6)->toDateString(),
            'status'             => 'Checked In',
        ]);
        $this->room->update(['status' => 'occupied']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/reservations/{$occupiedBooking->id}/cancel", [
                'reason' => 'Guest requested cancellation',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('Cancelled', $occupiedBooking->fresh()->status);
        $this->assertSame('Guest requested cancellation', $occupiedBooking->fresh()->cancellation_reason);
        $this->assertSame('ready', $this->room->fresh()->status);
    }
}
