<?php
declare(strict_types=1);

/**
 * CLI Verification Suite for Santa Fe Beach Club Real-Time AI Voice Assistant Backend.
 *
 * Tests:
 *  1. Live MySQL grounded voice system prompt (rates, policies, directions, no-pool guardrail, language lock)
 *  2. All 7 allowlisted read-only resort tools & room card generation
 *  3. Disallowed tool rejection
 *  4. OTP privacy gate on lookup_verified_booking
 *  5. RA 10173 PII masking on log_turn
 *  6. Optional live Gemini v1beta/auth_tokens ephemeral token minting (--live-token)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/services/voice_assistant_service.php';

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== Santa Fe Beach Club Voice Assistant Backend Verification ===\n";

// 1. System Prompt Grounding (Auto-detect & Locked Language)
$promptAuto = sf_voice_build_system_prompt($conn, '');
assert_true(str_contains($promptAuto, 'Santa Fe Beach Club'), 'System prompt includes property name from DB');
assert_true(str_contains($promptAuto, 'Beachview Duplex') && str_contains($promptAuto, 'Beach Villa'), 'System prompt includes live accommodation catalog');
assert_true(str_contains($promptAuto, 'does NOT have a swimming pool'), 'System prompt includes explicit no-swimming-pool guardrail');
assert_true(str_contains($promptAuto, 'MULTILINGUAL AUTO-DETECT'), 'Auto-detect mode enables multilingual directive');
assert_true(str_contains($promptAuto, 'Cebuano/Bisaya'), 'System prompt explicitly lists Cebuano/Bisaya support');

$promptCeb = sf_voice_build_system_prompt($conn, 'Cebuano / Bisaya');
assert_true(str_contains($promptCeb, 'LOCKED GUEST LANGUAGE') && str_contains($promptCeb, 'Cebuano / Bisaya'), 'Manual language selection locks guest language in prompt');

// 2. Language normalization
assert_true(sf_voice_normalize_language('bisaya') === 'Cebuano / Bisaya', 'Language normalizer maps bisaya -> Cebuano / Bisaya');
assert_true(sf_voice_normalize_language('filipino') === 'Tagalog', 'Language normalizer maps filipino -> Tagalog');
assert_true(sf_voice_normalize_language('auto') === '', 'Language normalizer maps auto -> empty (Auto-Detect)');
assert_true(sf_voice_normalize_language('Klingon') === '', 'Language normalizer safely rejects unsupported language names');

// 3. Disallowed tool rejection
$blocked = sf_voice_execute_tool($conn, 'drop_all_bookings', []);
assert_true(empty($blocked['success']), 'Disallowed tool name is rejected');

// 4. Real MySQL read-only tools
$cin = date('Y-m-d', strtotime('+14 days'));
$cout = date('Y-m-d', strtotime('+16 days'));

$avail = sf_voice_execute_tool($conn, 'check_availability', ['check_in' => $cin, 'check_out' => $cout, 'guests' => 4]);
assert_true(!empty($avail['success']) && !empty($avail['result']['success']), 'check_availability queries live MySQL inventory');
assert_true(!empty($avail['result']['rooms']) && count($avail['result']['rooms']) >= 5, 'check_availability returns live room catalog');

$est = sf_voice_execute_tool($conn, 'estimate_price', ['room_type' => 'beach_villa', 'check_in' => $cin, 'check_out' => $cout, 'guests' => 5]);
assert_true(!empty($est['success']) && !empty($est['result']['success']), 'estimate_price computes verified stay pricing');
assert_true((float)($est['result']['extra_person_total'] ?? 0) === 1000.0, 'estimate_price charges Beach Villa extra adult ONCE per stay (PHP 1,000)');
assert_true((float)($est['result']['deposit_required_now'] ?? 0) > 0, 'estimate_price computes 50% deposit');

$cancel = sf_voice_execute_tool($conn, 'get_cancellation_policy', ['check_in' => $cin, 'check_out' => $cout]);
assert_true(!empty($cancel['success']) && !empty($cancel['result']['success']) && !empty($cancel['result']['deadline_formatted']), 'get_cancellation_policy computes exact deadline');

$promo = sf_voice_execute_tool($conn, 'validate_promo', ['code' => '']);
assert_true(!empty($promo['success']) && isset($promo['result']['active_promotions']), 'validate_promo lists active promotions from DB');

$details = sf_voice_execute_tool($conn, 'get_room_details', ['room_type' => 'seaview_duplex']);
assert_true(!empty($details['success']) && ($details['result']['room']['slug'] ?? '') === 'seaview_duplex', 'get_room_details returns exact room metadata');

$rec = sf_voice_execute_tool($conn, 'recommend_accommodation', ['guests' => 5, 'preference' => 'family']);
assert_true(!empty($rec['success']) && !empty($rec['result']['success']), 'recommend_accommodation returns group-fitting options');

// 5. Privacy gate on personal booking lookup
$booking = sf_voice_execute_tool($conn, 'lookup_verified_booking', []);
assert_true(!empty($booking['success']) && ($booking['result']['verified'] ?? true) === false && !empty($booking['result']['requires_otp']), 'lookup_verified_booking blocks unverified booking access (requires OTP)');

// 6. PII masking on voice transcript logging
$logRes = sf_voice_log_turn($conn, 'user', 'My email is guest.test@example.com and phone is 09171234567', 'English');
assert_true(!empty($logRes['success']), 'log_turn stores voice transcript');
assert_true(!str_contains((string)($logRes['masked_content'] ?? ''), 'guest.test@example.com'), 'log_turn masks guest email address (RA 10173)');
assert_true(!str_contains((string)($logRes['masked_content'] ?? ''), '09171234567'), 'log_turn masks Philippine mobile number (RA 10173)');

// Clean up test conversation rows created during CLI verification
if (!empty($logRes['conversation_id']) && sf_chatbot_tables_ready($conn)) {
    $cid = (int)$logRes['conversation_id'];
    $conn->query("DELETE FROM chatbot_messages WHERE conversation_id = {$cid}");
    $conn->query("DELETE FROM chatbot_conversations WHERE id = {$cid}");
}

// 7. Optional live Gemini v1beta/auth_tokens minting check
if (in_array('--live-token', $argv, true)) {
    echo "--- Testing live Gemini v1beta/auth_tokens ephemeral token minting ---\n";
    $mint = sf_voice_mint_ephemeral_token($conn, 'Cebuano / Bisaya', null);
    if (!empty($mint['success'])) {
        $tok = (string)($mint['token'] ?? '');
        assert_true(str_starts_with($tok, 'auth_tokens/'), 'Minted real short-lived ephemeral token (prefix auth_tokens/)');
        assert_true(!empty($mint['model']) && str_starts_with((string)$mint['model'], 'models/'), 'Resolved valid Live API model: ' . ($mint['model'] ?? ''));
        assert_true(($mint['ws_url'] ?? '') === SF_VOICE_CONSTRAINED_WS_URL, 'Uses BidiGenerateContentConstrained WebSocket endpoint');
        // Clean up test conversation created by mint
        if (!empty($mint['conversation_id']) && sf_chatbot_tables_ready($conn)) {
            $mcid = (int)$mint['conversation_id'];
            $conn->query("DELETE FROM chatbot_messages WHERE conversation_id = {$mcid}");
            $conn->query("DELETE FROM chatbot_conversations WHERE id = {$mcid}");
        }
    } else {
        assert_true(false, 'Live ephemeral token minting failed (HTTP ' . ($mint['http_status'] ?? 0) . '): ' . ($mint['error'] ?? 'unknown'));
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
