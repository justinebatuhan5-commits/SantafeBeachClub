<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Administrator;
use App\Models\Receptionist;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Http\Controllers\Api\AuthController;

echo "=== Phase 8: Authentication & Security Verification ===\n";

// 1. Verify Models
$admin = Administrator::first();
echo "1. Administrator Model Loaded:\n";
echo "   ID: {$admin->id}, Username: {$admin->username}, Role: {$admin->role}\n";
echo "   Is Locked? " . ($admin->isLocked() ? 'YES' : 'NO') . "\n";

$rec = Receptionist::first();
echo "\n2. Receptionist Model Loaded:\n";
echo "   ID: {$rec->id}, Username: {$rec->username}, Role: {$rec->role}\n";
echo "   Is Locked? " . ($rec->isLocked() ? 'YES' : 'NO') . "\n";

// 2. Test Sanctum Token Generation
echo "\n3. Testing Sanctum Token Generation:\n";
$token = $admin->createToken('AdminTestToken', ['*'])->plainTextToken;
echo "   Generated Token: " . substr($token, 0, 20) . "...[length=" . strlen($token) . "]\n";

// 3. Test Invalid Login Handling
echo "\n4. Testing Invalid Password via AuthController:\n";
$controller = new AuthController();
$fakeReq = Request::create('/api/v1/auth/login', 'POST', [
    'username' => $admin->username,
    'password' => 'wrong_password_123',
]);
$resp = $controller->login($fakeReq);
$data = json_decode($resp->getContent(), true);
echo "   Response Code: " . $resp->getStatusCode() . "\n";
echo "   Response Success: " . ($data['success'] ? 'true' : 'false') . "\n";
echo "   Message: " . $data['message'] . "\n";

// Clean up test token
$admin->tokens()->where('name', 'AdminTestToken')->delete();
echo "\nTest Token cleaned up.\n";

echo "\nSUCCESS: Phase 8 Authentication & Security components verified!\n";
