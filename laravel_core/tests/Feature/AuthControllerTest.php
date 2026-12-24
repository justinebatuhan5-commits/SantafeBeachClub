<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\Receptionist;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
    }

    private function createAuthTables(): void
    {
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
    }

    public function test_admin_can_login_and_receives_wildcard_token_abilities(): void
    {
        $admin = Administrator::create([
            'username' => 'admin_user',
            'email'    => 'admin@santafe.test',
            'password' => Hash::make('Secret123!'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'admin_user',
            'password' => 'Secret123!',
            'role'     => 'admin',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Authentication successful.',
                'data'    => [
                    'token_type' => 'Bearer',
                    'user'       => [
                        'id'       => $admin->id,
                        'username' => 'admin_user',
                        'email'    => 'admin@santafe.test',
                        'role'     => 'admin',
                    ],
                ],
            ])
            ->assertJsonStructure([
                'data' => ['token', 'token_type', 'user'],
            ]);

        $tokenRecord = PersonalAccessToken::where('tokenable_id', $admin->id)
            ->where('tokenable_type', Administrator::class)
            ->first();

        $this->assertNotNull($tokenRecord);
        $this->assertSame(['*'], $tokenRecord->abilities);
    }

    public function test_receptionist_can_login_by_email_with_scoped_token_abilities(): void
    {
        $receptionist = Receptionist::create([
            'username' => 'frontdesk1',
            'email'    => 'desk@santafe.test',
            'password' => Hash::make('DeskPass99!'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'desk@santafe.test',
            'password' => 'DeskPass99!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', 'receptionist')
            ->assertJsonPath('data.user.username', 'frontdesk1');

        $tokenRecord = PersonalAccessToken::where('tokenable_id', $receptionist->id)
            ->where('tokenable_type', Receptionist::class)
            ->first();

        $this->assertNotNull($tokenRecord);
        $this->assertSame(
            ['reservations:view', 'reservations:manage', 'accommodations:view'],
            $tokenRecord->abilities
        );
    }

    public function test_login_validates_required_fields_and_role(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'role' => 'superadmin',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['username', 'password', 'role']]);
    }

    public function test_five_failed_login_attempts_trigger_fifteen_minute_lockout(): void
    {
        $admin = Administrator::create([
            'username' => 'lockout_admin',
            'email'    => 'lockout@santafe.test',
            'password' => Hash::make('CorrectPass1!'),
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $res = $this->postJson('/api/v1/auth/login', [
                'username' => 'lockout_admin',
                'password' => 'WrongPass!',
                'role'     => 'admin',
            ]);

            $res->assertStatus(401)
                ->assertJsonPath('success', false);

            $admin->refresh();
            $this->assertSame($attempt, (int) $admin->failed_login_count);
            $this->assertNull($admin->locked_until);
        }

        // 5th failed attempt sets locked_until to ~15 minutes from now
        $fifthRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'lockout_admin',
            'password' => 'WrongPass!',
            'role'     => 'admin',
        ]);

        $fifthRes->assertStatus(401);

        $admin->refresh();
        $this->assertSame(5, (int) $admin->failed_login_count);
        $this->assertNotNull($admin->locked_until);
        $this->assertTrue($admin->locked_until->isFuture());
        $this->assertGreaterThanOrEqual(14, (int) now()->diffInMinutes($admin->locked_until));
        $this->assertLessThanOrEqual(15, (int) now()->diffInMinutes($admin->locked_until));

        // 6th attempt even with the correct password is blocked with 403
        $lockedRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'lockout_admin',
            'password' => 'CorrectPass1!',
            'role'     => 'admin',
        ]);

        $lockedRes->assertStatus(403)
            ->assertJsonPath('success', false);

        // Once lockout expires, valid login succeeds and resets counters
        $this->travel(16)->minutes();

        $unlockedRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'lockout_admin',
            'password' => 'CorrectPass1!',
            'role'     => 'admin',
        ]);

        $unlockedRes->assertOk()
            ->assertJsonPath('success', true);

        $admin->refresh();
        $this->assertSame(0, (int) $admin->failed_login_count);
        $this->assertNull($admin->locked_until);
    }

    public function test_auth_me_returns_authenticated_user_and_rejects_unauthenticated(): void
    {
        $unauth = $this->getJson('/api/v1/auth/me');
        $unauth->assertStatus(401);

        $receptionist = Receptionist::create([
            'username' => 'me_desk',
            'email'    => 'me@santafe.test',
            'password' => Hash::make('Pass123!'),
        ]);

        $token = $receptionist->createToken('SantaFeAPI', ['reservations:view'])->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/v1/auth/me');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data'    => [
                    'id'       => $receptionist->id,
                    'username' => 'me_desk',
                    'email'    => 'me@santafe.test',
                    'role'     => 'receptionist',
                ],
            ]);
    }

    public function test_auth_logout_revokes_current_access_token(): void
    {
        $admin = Administrator::create([
            'username' => 'logout_admin',
            'email'    => 'logout@santafe.test',
            'password' => Hash::make('Pass123!'),
        ]);

        $plainTextToken = $admin->createToken('SantaFeAPI', ['*'])->plainTextToken;

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $response = $this->withToken($plainTextToken)->postJson('/api/v1/auth/logout');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Successfully logged out.',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
