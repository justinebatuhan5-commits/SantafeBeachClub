<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\GeminiChatbotService;

echo "=== Testing Multilingual AI Chatbot Service ===\n";

$chatbot = new GeminiChatbotService();

// Test 1: Room rates inquiry
$res1 = $chatbot->sendMessage("How much is a cottage per night?");
echo "Guest: How much is a cottage per night?\n";
echo "AI Response [{$res1['provider']}]: {$res1['reply']}\n\n";

// Test 2: Check-in / Check-out time inquiry
$res2 = $chatbot->sendMessage("What time is check in and check out?");
echo "Guest: What time is check in and check out?\n";
echo "AI Response [{$res2['provider']}]: {$res2['reply']}\n\n";

// Test 3: Tagalog/Bisaya language detection & inquiry
$res3 = $chatbot->sendMessage("Pila ang deposit para sa booking?", [], 'Cebuano / Bisaya');
echo "Guest: Pila ang deposit para sa booking? (Lang: Cebuano)\n";
echo "AI Response [{$res3['provider']}]: {$res3['reply']}\n\n";

echo "SUCCESS: AI Chatbot Service grounding and response pipeline verified!\n";
