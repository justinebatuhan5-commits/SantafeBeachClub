<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\Receptionist;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MiddlewareSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrators', 'receptionists'] as $table) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $table) {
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
        }

        Route::middleware(['role:admin'])->get('/api/v1/_test/admin-only', function () {
            return response()->json(['success' => true, 'scope' => 'admin']);
        });

        Route::middleware(['role:admin,receptionist'])->get('/api/v1/_test/staff-only', function () {
            return response()->json(['success' => true, 'scope' => 'staff']);
        });

        Route::middleware(['service.bridge'])->get('/api/v1/_test/bridge-only', function () {
            return response()->json(['success' => true, 'scope' => 'bridge']);
        });
    }

    public function test_require_role_returns_401_when_unauthenticated(): void
    {
        $response = $this->getJson('/api/v1/_test/admin-only');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthenticated access.',
            ]);
    }

    public function test_require_role_returns_403_for_insufficient_role_and_200_for_allowed_roles(): void
    {
        $receptionist = Receptionist::create([
            'username' => 'role_desk',
            'email'    => 'roledesk@santafe.test',
            'password' => Hash::make('Pass123!'),
        ]);

        $admin = Administrator::create([
            'username' => 'role_admin',
            'email'    => 'roleadmin@santafe.test',
            'password' => Hash::make('Pass123!'),
        ]);

        // Receptionist blocked from admin-only route
        $this->actingAs($receptionist)
            ->getJson('/api/v1/_test/admin-only')
            ->assertStatus(403)
            ->assertJson([
                'success'        => false,
                'required_roles' => ['admin'],
            ]);

        // Admin allowed on admin-only route
        $this->actingAs($admin)
            ->getJson('/api/v1/_test/admin-only')
            ->assertOk()
            ->assertJsonPath('scope', 'admin');

        // Both receptionist and admin allowed on multi-role route
        $this->actingAs($receptionist)
            ->getJson('/api/v1/_test/staff-only')
            ->assertOk()
            ->assertJsonPath('scope', 'staff');

        $this->actingAs($admin)
            ->getJson('/api/v1/_test/staff-only')
            ->assertOk()
            ->assertJsonPath('scope', 'staff');
    }

    public function test_verify_service_signature_rejects_missing_or_invalid_credentials_with_401(): void
    {
        config(['services.internal_bridge.secret' => 'test_bridge_secret_2026']);

        $this->getJson('/api/v1/_test/bridge-only')
            ->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthorized service request. Missing or invalid authentication credentials.',
            ]);

        $timestamp = (string) time();
        $this->withHeaders([
            'X-Service-Timestamp' => $timestamp,
            'X-Service-Signature' => 'invalid_hmac_signature',
        ])->getJson('/api/v1/_test/bridge-only')
            ->assertStatus(401)
            ->assertJsonPath('success', false);

        $this->withToken('forged-unverified-token')
            ->getJson('/api/v1/_test/bridge-only')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_verify_service_signature_allows_valid_hmac_signature(): void
    {
        $secret = 'test_bridge_secret_2026';
        config(['services.internal_bridge.secret' => $secret]);

        $timestamp = (string) time();
        $payload = $timestamp . '.GET./api/v1/_test/bridge-only.';
        $signature = hash_hmac('sha256', $payload, $secret);

        $this->withHeaders([
            'X-Service-Timestamp' => $timestamp,
            'X-Service-Signature' => $signature,
        ])->getJson('/api/v1/_test/bridge-only')
            ->assertOk()
            ->assertJsonPath('scope', 'bridge');
    }

    public function test_verify_service_signature_allows_authenticated_sanctum_user(): void
    {
        $admin = Administrator::create([
            'username' => 'bridge_admin',
            'email'    => 'bridge@santafe.test',
            'password' => Hash::make('Pass123!'),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/_test/bridge-only')
            ->assertOk()
            ->assertJsonPath('scope', 'bridge');
    }
}
