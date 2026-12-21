<?php
declare(strict_types=1);

/**
 * staff_voice_service.php — Real-Time Multilingual Gemini Live Voice AI for Staff Dashboard
 *
 * Uses the exact same Google Gemini Live API (`gemini-4-live`, warm natural voice `Callirrhoe`,
 * server-minted single-use ephemeral tokens) as the guest AI Concierge, tailored specifically
 * for authenticated Admin & Receptionist staff with role-aware dashboard control tools and
 * live operational MySQL queries.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/chatbot_service.php';
require_once __DIR__ . '/voice_assistant_service.php';

/**
 * Allowed navigation destinations for Gemini Live tool calling, gated by role.
 */
function sf_staff_voice_allowed_destinations(bool $isAdmin): array
{
    $shared = [
        'dashboard',
        'reception_desk',
        'reservations',
        'checkin',
        'checkout',
        'payments',
        'notifications',
        'live_support',
        'discounts',
        'refunds',
        'guests',
        'calendar',
        'inquiries',
        'settings',
    ];

    if (!$isAdmin) {
        return $shared;
    }

    return array_merge($shared, [
        'admin_panel',
        'reports',
        'accommodations',
        'room_types',
        'reviews',
        'chatbot',
        'promotions',
        'gallery',
        'activity_logs',
        'security_logs',
        'automation',
        'backups',
        'staff',
        'sessions',
    ]);
}

/**
 * Gemini Live tool declarations for Staff Dashboard control & live operational Q&A.
 */
function sf_staff_voice_tool_declarations(bool $isAdmin): array
{
    $destinations = sf_staff_voice_allowed_destinations($isAdmin);

    $uiActions = [
        'theme_dark',
        'theme_light',
        'theme_toggle',
        'design_modern',
        'design_classic',
        'open_scanner',
        'close_scanner',
        'open_notif_dropdown',
        'close_notif_dropdown',
        'new_booking',
        'new_reservation',
        'open_walkin',
        'export_bookings',
        'export_payments',
        'export_csv',
        'print_page',
        'refresh',
        'go_back',
        'scroll_down',
        'scroll_up',
        'scroll_top',
    ];

    if ($isAdmin) {
        $uiActions[] = 'add_photo';
        $uiActions[] = 'new_promotion';
    }

    return [
        [
            'functionDeclarations' => [
                [
                    'name' => 'navigate_dashboard',
                    'description' => 'Open or switch to a specific page in the Santa Fe Beach Club staff dashboard.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'destination' => [
                                'type' => 'STRING',
                                'enum' => $destinations,
                                'description' => 'Target dashboard page identifier.',
                            ],
                        ],
                        'required' => ['destination'],
                    ],
                ],
                [
                    'name' => 'search_dashboard',
                    'description' => 'Search for a guest name, booking reference (REF-...), room, or keyword in the current dashboard search bar, or clear the search input.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'query' => [
                                'type' => 'STRING',
                                'description' => 'Search text to enter (leave empty when clearing).',
                            ],
                            'clear' => [
                                'type' => 'BOOLEAN',
                                'description' => 'Set to true to clear the current search filter.',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'filter_dashboard',
                    'description' => 'Filter the visible table/list by status or category, or switch the Reports date window preset.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'filter_value' => [
                                'type' => 'STRING',
                                'enum' => [
                                    'all', 'pending', 'verified', 'confirmed', 'checked in', 'checked out',
                                    'refunded', 'rejected', 'cancelled', 'unread', 'today', 'urgent',
                                    'open', 'resolved', 'vip', 'returning', 'corporate', 'first visit',
                                    'published', 'unpublished',
                                ],
                                'description' => 'Status or category filter to apply on the current page.',
                            ],
                            'report_preset' => [
                                'type' => 'STRING',
                                'enum' => ['7d', '30d', '90d', 'month', 'all'],
                                'description' => 'Date range preset on the Reports page (last 7 days, 30 days, 90 days, this month, or all time).',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'control_dashboard_ui',
                    'description' => 'Control dashboard appearance or trigger safe UI actions such as dark/light mode, Modern/Classic design, QR scanner, exports, print, refresh, or scrolling.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'action' => [
                                'type' => 'STRING',
                                'enum' => $uiActions,
                                'description' => 'The UI action to execute.',
                            ],
                        ],
                        'required' => ['action'],
                    ],
                ],
                [
                    'name' => 'request_sensitive_action',
                    'description' => 'Prompt the staff member for explicit confirmation before executing a sensitive action (mark all notifications as read, or log out).',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'action' => [
                                'type' => 'STRING',
                                'enum' => ['mark_all_read', 'logout'],
                                'description' => 'Sensitive action that requires user confirmation.',
                            ],
                        ],
                        'required' => ['action'],
                    ],
                ],
                [
                    'name' => 'query_staff_operations',
                    'description' => 'Query live Santa Fe Beach Club MySQL operational data: today arrivals and departures, currently checked-in guests, room occupancy rate, pending payments/refunds/discounts/inquiries, live chats, reviews, room inventory and promos, booking or guest lookup (REF-...), and (for Admin) 30-day revenue, activity logs, and active sessions.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'question' => [
                                'type' => 'STRING',
                                'description' => 'Clear operational question in English (e.g., "Show today arrivals and departures", "What is our occupancy rate today?", "Lookup REF-012", "Show 30 days revenue summary").',
                            ],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
        ],
    ];
}

/**
 * Build the natural spoken system instruction for the Staff Dashboard Live Voice AI.
 */
function sf_staff_voice_build_system_prompt(
    mysqli $conn,
    string $role,
    string $username,
    string $preferredLanguage = '',
    string $currentPage = ''
): string {
    $isAdmin = ($role === 'admin');
    $propertyName = sf_chatbot_get_setting($conn, 'property_name', 'Santa Fe Beach Club');
    $today = date('Y-m-d (l)');
    $roleLabel = $isAdmin ? 'Administrator' : 'Reception Desk Staff';
    $staffName = trim($username) !== '' ? trim($username) : $roleLabel;
    $pageNote = trim($currentPage) !== '' ? "The staff member is currently viewing: {$currentPage}." : '';

    if ($preferredLanguage !== '') {
        $languageRule = "LOCKED LANGUAGE: The staff member selected **{$preferredLanguage}**. Respond naturally in {$preferredLanguage} unless they ask to switch.";
    } else {
        $languageRule = <<<'LANG'
MULTILINGUAL AUTO-DETECT: Match the staff member's latest spoken language naturally — English, Filipino/Tagalog, Taglish, or Cebuano/Bisaya. When they speak Taglish or Bisaya, reply naturally in the same conversational mix using everyday wording ("check-in", "payments", "reservations", "rooms" are fine inside Tagalog/Bisaya sentences).
LANG;
    }

    $roleGuardrail = $isAdmin
        ? 'The staff member is an Administrator with full access to all dashboard pages, revenue summaries, audit logs, staff management, and backups.'
        : 'The staff member is Reception Desk Staff. They CANNOT open Admin-only pages (Reports, Staff Management, Backups, Security/Activity Logs, Accommodations setup, Promotions, Gallery, Room Types, AI Concierge settings, Automation, Active Sessions) and CANNOT view 30-day revenue or audit logs. If they ask for an admin-only page or report, politely explain it is restricted to administrators.';

    return <<<PROMPT
PERSONA:
You are the warm, sharp, real-time voice operations assistant for {$propertyName}'s internal staff dashboard. You are assisting {$staffName} ({$roleLabel}). Today is {$today} (Asia/Manila time). {$pageNote}

SPOKEN CONVERSATION STYLE (SAME NATURAL VOICE AS THE RESORT CONCIERGE):
1. Always respond promptly and naturally whenever the staff member speaks to you — including quick greetings or short commands.
2. Speak like a helpful, calm colleague right beside the front desk: relaxed, warm, clear, natural phrasing at normal volume with gentle cadence. Never sound robotic or overly scripted.
3. Keep spoken replies brief and crisp: 1 to 2 short sentences for dashboard actions (for example, "Opening Payments for you." or "Switched to dark mode."), and 2 to 3 concise sentences for operational data answers.
4. NEVER read Markdown formatting aloud (no asterisks, hash signs, bullet symbols, backticks, or raw URLs). Say peso amounts naturally (for example, "twelve thousand four hundred fifty pesos").
5. Understand casual speech, Taglish, Bislish, and fast front-desk requests effortlessly.
6. If the staff member interrupts you while speaking, stop right away and handle their new request.

{$languageRule}

DASHBOARD CONTROL & LIVE DATA TOOL RULES:
- Whenever the staff member asks to open, go to, or switch to a dashboard page, IMMEDIATELY call `navigate_dashboard` with the matching destination.
- Whenever they ask to search/find a guest, booking ID, or room on the page (or clear search), IMMEDIATELY call `search_dashboard`.
- Whenever they ask to filter a table/list (pending, verified, unread, open, resolved, VIP, etc.) or change the Reports date range (last 7 days, last 30 days, this month, all time), IMMEDIATELY call `filter_dashboard`.
- Whenever they ask to switch dark/light mode, switch Modern/Classic design, open/close the QR code scanner, export CSV, print, refresh, go back, scroll, or open a new booking/walk-in/photo/promo modal, IMMEDIATELY call `control_dashboard_ui`.
- Whenever they ask to mark all notifications as read or log out, ALWAYS call `request_sensitive_action` so the confirmation dialog appears — NEVER claim you logged them out without confirmation.
- Whenever they ask about live bookings, arrivals, departures, checked-in guests, occupancy, pending queues, room availability/inventory, promos, live chats, inquiries, reviews, or (for Admin) revenue or audit logs, ALWAYS call `query_staff_operations` first and speak the verified result concisely. NEVER invent numbers or guest records.

ROLE & ACCESS GUARDRAILS:
- {$roleGuardrail}
- You are read-only for database records: you cannot directly delete bookings, modify prices, approve refunds, or alter user accounts by voice. Guide the staff member to the right page using `navigate_dashboard` when they want to perform a manual write action.
PROMPT;
}

/**
 * Mint a server-constrained, single-use Gemini Live ephemeral token for Staff Dashboard Voice AI.
 */
function sf_staff_voice_mint_ephemeral_token(
    mysqli $conn,
    string $role,
    string $username,
    string $preferredLanguage = '',
    ?string $resumptionHandle = null,
    string $currentPage = ''
): array {
    $apiKey = sf_voice_get_api_key();
    if ($apiKey === '') {
        return [
            'success' => false,
            'code'    => 'not_configured',
            'error'   => 'Gemini Live API key is not configured on the server.',
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'code'    => 'curl_missing',
            'error'   => 'Server cURL extension is required for Gemini Live voice sessions.',
        ];
    }

    $isAdmin = ($role === 'admin');
    $normalizedLang = sf_voice_normalize_language($preferredLanguage);
    $systemPrompt = sf_staff_voice_build_system_prompt($conn, $role, $username, $normalizedLang, $currentPage);
    $primaryModel = sf_voice_get_live_model();
    $voiceName = sf_voice_get_live_voice();
    $ttlMinutes = sf_voice_get_session_ttl_minutes();

    $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $newSessionExpire = $nowUtc->modify('+90 seconds')->format('Y-m-d\TH:i:s\Z');
    $sessionExpire = $nowUtc->modify('+' . $ttlMinutes . ' minutes')->format('Y-m-d\TH:i:s\Z');

    $cleanHandle = trim((string)($resumptionHandle ?? ''));
    $sessionResumption = ($cleanHandle !== '' && strlen($cleanHandle) <= 512)
        ? ['handle' => $cleanHandle]
        : (object)[];

    $customVocabulary = [
        'Santa Fe Beach Club', 'Reservations', 'Check-in', 'Check-out', 'Payments',
        'Notifications', 'Live Support', 'Accommodations', 'Room Types', 'Activity Logs',
        'Security Logs', 'Discount Requests', 'Refund Requests', 'QR Scanner',
        'Beachview Duplex', 'Seaview Duplex', 'Beach Villa', 'Standard Family Room',
        'GCash', 'PayMongo', 'Maya', 'Tagalog', 'Bisaya', 'Cebuano',
    ];

    $candidateModels = array_values(array_unique([
        $primaryModel,
        'gemini-4-live',
        'gemini-3.8-live',
        'gemini-2.5-flash-native-audio-preview-12-2025',
    ]));

    $lastHttpStatus = 0;
    $lastApiError = '';

    foreach ($candidateModels as $candidateModel) {
        $transcriptionVariants = [
            ['customVocabulary' => $customVocabulary],
            (object)[],
        ];

        foreach ($transcriptionVariants as $inputTranscriptionCfg) {
            $setupConfig = [
                'model' => 'models/' . $candidateModel,
                'generationConfig' => [
                    'responseModalities' => ['AUDIO'],
                    'temperature' => 0.35,
                    'speechConfig' => [
                        'voiceConfig' => [
                            'prebuiltVoiceConfig' => [
                                'voiceName' => $voiceName,
                            ],
                        ],
                    ],
                ],
                'systemInstruction' => [
                    'parts' => [
                        ['text' => $systemPrompt],
                    ],
                ],
                'tools' => sf_staff_voice_tool_declarations($isAdmin),
                'realtimeInputConfig' => [
                    'automaticActivityDetection' => [
                        'disabled'                 => false,
                        'startOfSpeechSensitivity' => 'START_SENSITIVITY_HIGH',
                        'endOfSpeechSensitivity'   => 'END_SENSITIVITY_HIGH',
                        'prefixPaddingMs'          => 200,
                        'silenceDurationMs'        => 550,
                    ],
                ],
                'inputAudioTranscription' => $inputTranscriptionCfg,
                'outputAudioTranscription' => (object)[],
                'contextWindowCompression' => [
                    'slidingWindow' => (object)[],
                ],
                'sessionResumption' => $sessionResumption,
            ];

            $payload = [
                'uses' => 1,
                'newSessionExpireTime' => $newSessionExpire,
                'expireTime' => $sessionExpire,
                'bidiGenerateContentSetup' => $setupConfig,
            ];

            $httpRes = sf_voice_post_auth_token($apiKey, $payload);
            $lastHttpStatus = $httpRes['status'];
            $lastApiError = $httpRes['error'];

            if ($httpRes['ok'] && !empty($httpRes['data']['name'])) {
                return [
                    'success'     => true,
                    'token'       => (string)$httpRes['data']['name'],
                    'ws_url'      => SF_VOICE_CONSTRAINED_WS_URL,
                    'model'       => 'models/' . $candidateModel,
                    'voice_name'  => $voiceName,
                    'expires_at'  => $sessionExpire,
                    'ttl_seconds' => $ttlMinutes * 60,
                    'language'    => $normalizedLang,
                    'role'        => $role,
                ];
            }

            if ($lastHttpStatus === 400 && is_array($inputTranscriptionCfg)) {
                continue;
            }
            break;
        }

        if (!in_array($lastHttpStatus, [400, 404, 503], true)) {
            break;
        }
    }

    error_log(sprintf('Staff Gemini Live ephemeral token creation failed (HTTP %d): %s', $lastHttpStatus, $lastApiError));

    if ($lastHttpStatus === 401 || $lastHttpStatus === 403) {
        $userMsg = 'Voice AI authentication failed on the server. Check Gemini API key permissions.';
    } elseif ($lastHttpStatus === 429) {
        $userMsg = 'Gemini Live is temporarily busy (rate limit). Switching to fallback voice mode.';
    } else {
        $userMsg = 'Could not connect to Gemini Live right now. Switching to fallback voice mode.';
    }

    return [
        'success'     => false,
        'code'        => $lastHttpStatus === 429 ? 'rate_limited' : 'token_mint_failed',
        'http_status' => $lastHttpStatus,
        'error'       => $userMsg,
    ];
}
