<?php
if (defined('SFBC_STAFF_ASSISTANT_LOADED')) {
    return;
}
define('SFBC_STAFF_ASSISTANT_LOADED', true);

require_once __DIR__ . '/../../backend/helpers/csrf_helper.php';
$sfbc_staff_csrf = get_csrf_token();
$sfbc_staff_is_admin = (($_SESSION['admin_role'] ?? '') === 'admin');
if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['sfbc_staff_ai_session_key'])) {
    $_SESSION['sfbc_staff_ai_session_key'] = bin2hex(random_bytes(8));
}
$sfbc_staff_scope = substr(
    hash(
        'sha256',
        (string)($_SESSION['admin_role'] ?? 'staff') . '|' .
        (string)($_SESSION['admin_username'] ?? '') . '|' .
        (string)($_SESSION['sfbc_staff_ai_session_key'] ?? '')
    ),
    0,
    16
);
$sfbc_staff_script_dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$sfbc_staff_prefix = (strpos($sfbc_staff_script_dir, '/frontend') !== false || is_file('assets/logo.jpg')) ? '' : 'frontend/';
$sfbc_staff_css = $sfbc_staff_prefix . 'assets/css/components/staff-assistant-widget.css?v=' . (int) @filemtime(__DIR__ . '/../assets/css/components/staff-assistant-widget.css');
$sfbc_staff_js  = $sfbc_staff_prefix . 'assets/js/components/staff-assistant-widget.js?v=' . (int) @filemtime(__DIR__ . '/../assets/js/components/staff-assistant-widget.js');
$sfbc_staff_orb_js = $sfbc_staff_prefix . 'assets/js/components/voice-orb-renderer.js?v=' . (int) @filemtime(__DIR__ . '/../assets/js/components/voice-orb-renderer.js');
$sfbc_staff_worklet_url = $sfbc_staff_prefix . 'assets/js/components/voice-audio-worklet.js?v=' . (int) @filemtime(__DIR__ . '/../assets/js/components/voice-audio-worklet.js');
$sfbc_staff_playback_worklet_url = $sfbc_staff_prefix . 'assets/js/components/voice-playback-worklet.js?v=' . (int) @filemtime(__DIR__ . '/../assets/js/components/voice-playback-worklet.js');
$sfbc_staff_config = [
    'csrfToken' => $sfbc_staff_csrf,
    'scope' => $sfbc_staff_scope,
    'isAdmin' => $sfbc_staff_is_admin,
    'voiceWorkletUrl' => $sfbc_staff_worklet_url,
    'voicePlaybackWorkletUrl' => $sfbc_staff_playback_worklet_url,
];
?>
<!-- Santa Fe Beach Club — Read-Only Staff AI Operations Assistant -->
<link rel="stylesheet" href="<?php echo htmlspecialchars($sfbc_staff_css, ENT_QUOTES, 'UTF-8'); ?>">

<div id="sfbcStaffAiWidget">
    <button id="sfbcStaffAiToggle" type="button" onclick="if(window.sfbcStaffAiToggleBox){window.sfbcStaffAiToggleBox();}else{var b=document.getElementById('sfbcStaffAiBox');if(b){b.style.setProperty('display','flex','important');b.classList.add('sfbc-staff-open');}}" aria-label="Toggle Staff AI Assistant" title="Staff AI Assistant (Read-Only)">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="pointer-events:none; display:block;">
            <path d="M12 3L13.95 8.55L19.5 10.5L13.95 12.45L12 18L10.05 12.45L4.5 10.5L10.05 8.55L12 3Z" fill="#38BDF8" stroke="#7DD3FC" stroke-width="1.2" stroke-linejoin="round"/>
            <path d="M18.5 3.5L19.2 5.3L21 6L19.2 6.7L18.5 8.5L17.8 6.7L16 6L17.8 5.3L18.5 3.5Z" fill="#E0F2FE"/>
            <circle cx="6.2" cy="17.8" r="1.4" fill="#7DD3FC"/>
        </svg>
    </button>

    <div id="sfbcStaffAiBox" tabindex="-1">
        <div style="background:linear-gradient(135deg,#0F172A,#1E293B); color:#fff; padding:12px 16px; display:flex; justify-content:space-between; align-items:center; flex-shrink:0;">
            <div>
                <strong style="font-size:13px; display:block;">Staff Operations Assistant</strong>
                <span style="font-size:10.5px; opacity:0.8;">Read-Only · <?php echo $sfbc_staff_is_admin ? 'Administrator' : 'Reception Desk'; ?></span>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <button id="sfbcStaffClearBtn" type="button" onclick="if(window.sfbcStaffClearChat){window.sfbcStaffClearChat();}" aria-label="Clear staff assistant conversation" title="Clear Chat" style="background:rgba(255,255,255,0.14); border:1px solid rgba(255,255,255,0.25); color:#ffffff; font-size:11px; font-weight:600; line-height:1; cursor:pointer; padding:5px 8px; border-radius:6px; display:inline-flex; align-items:center; gap:4px; transition:background 0.15s ease;">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="display:block; pointer-events:none;"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                    <span>Clear</span>
                </button>
                <button id="sfbcStaffExpandBtn" type="button" onclick="window.sfbcStaffToggleExpand()" aria-label="Expand staff assistant window" title="Make Bigger / Expand" style="background:rgba(255,255,255,0.14); border:1px solid rgba(255,255,255,0.25); color:#ffffff; font-size:12px; line-height:1; cursor:pointer; padding:5px 7px; border-radius:6px; display:inline-flex; align-items:center; justify-content:center; transition:background 0.15s ease;">
                    <svg id="sfbcStaffIconExpand" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" style="display:block; pointer-events:none;"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                    <svg id="sfbcStaffIconRestore" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" style="display:none; pointer-events:none;"><polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="14" y1="10" x2="21" y2="3"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                </button>
                <button type="button" onclick="if(window.sfbcStaffAiToggleBox){window.sfbcStaffAiToggleBox(false);}else{var b=document.getElementById('sfbcStaffAiBox');if(b){b.style.setProperty('display','none','important');b.classList.remove('sfbc-staff-open');}}" style="background:none; border:none; color:#94A3B8; font-size:18px; cursor:pointer; padding:2px 6px;">×</button>
            </div>
        </div>

        <div style="padding:8px 10px; background:rgba(148,163,184,0.1); border-bottom:1px solid var(--border,#E2E8F0); display:flex; gap:6px; overflow-x:auto; white-space:nowrap; flex-shrink:0;">
            <button type="button" onclick="sfbcStaffQuickAsk('Show today arrivals and departures')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Today's Desk</button>
            <button type="button" onclick="sfbcStaffQuickAsk('Who is currently checked in?')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">In-House</button>
            <button type="button" onclick="sfbcStaffQuickAsk('What is our occupancy rate today?')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Occupancy</button>
            <button type="button" onclick="sfbcStaffQuickAsk('Show pending payments, refunds, and inquiries')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Pending Queue</button>
            <button type="button" onclick="sfbcStaffQuickAsk('Show live chats, inquiries, and reviews')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Chats &amp; Inquiries</button>
            <button type="button" onclick="sfbcStaffQuickAsk('Show room inventory, rates, and active promotions')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Rooms &amp; Promos</button>
            <?php if ($sfbc_staff_is_admin): ?>
            <button type="button" onclick="sfbcStaffQuickAsk('Show 30 days revenue summary')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">30d Revenue</button>
            <button type="button" onclick="sfbcStaffQuickAsk('Show active sessions and activity logs')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Audit &amp; Sessions</button>
            <?php endif; ?>
            <button type="button" onclick="sfbcStaffQuickAsk('help')" style="padding:4px 9px; border-radius:999px; border:1px solid var(--border,#CBD5E1); background:var(--card-bg,#fff); color:var(--text-main,#1E293B); font-size:11px; cursor:pointer;">Help</button>
        </div>

        <div id="sfbcStaffAiMessages" style="flex:1; padding:12px; overflow-y:auto; display:flex; flex-direction:column; gap:10px; font-size:12.5px;">
            <div id="sfbcStaffGreetingMsg" style="align-self:flex-start; background:rgba(148,163,184,0.12); padding:10px 12px; border-radius:10px; max-width:90%; line-height:1.45;">
                Hello <strong><?php echo htmlspecialchars((string)($_SESSION['admin_username'] ?? 'Staff')); ?></strong>! Ask me about bookings or guests (<code>REF-...</code>), today's arrivals or in-house stays, room occupancy, promotions, live chats, inquiries, reviews, or pending queues — or tap the <strong>Voice Mode</strong> icon to talk and control your dashboard live. <em>(Read-only)</em>
            </div>
        </div>

        <div style="padding:10px; border-top:1px solid var(--border,#E2E8F0); display:flex; gap:6px; align-items:center; flex-shrink:0;">
            <input type="text" id="sfbcStaffAiInput" maxlength="400" placeholder="Ask about bookings, guests, rooms, promos, queues..." style="flex:1; padding:8px 10px; border:1px solid var(--border,#CBD5E1); border-radius:8px; font-size:12.5px; background:var(--card-bg,#fff); color:var(--text-main,#0F172A);" onkeypress="if(event.key==='Enter') sfbcStaffSend();">
            <button type="button" id="sfbcStaffVoiceBtn" aria-label="Start Live Voice Mode (Alt+V)" aria-pressed="false" title="Live Voice AI — Talk naturally &amp; control dashboard (Alt+V)">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" aria-hidden="true"><line x1="6" y1="10" x2="6" y2="14"/><line x1="10" y1="6" x2="10" y2="18"/><line x1="14" y1="8" x2="14" y2="16"/><line x1="18" y1="10.5" x2="18" y2="13.5"/></svg>
            </button>
            <button type="button" onclick="sfbcStaffSend()" style="padding:8px 14px; border-radius:8px; background:#0284C7; color:#fff; border:none; font-weight:700; font-size:12px; cursor:pointer;">Ask</button>
        </div>

        <!-- Inline AI Concierge-Style Live Voice Mode (Gemini Live + Dashboard Controls) -->
        <section id="sfbcStaffVoicePanel" class="sf-staff-voice-panel" aria-labelledby="sfbcStaffVoiceTitle" data-voice-state="idle" hidden>
            <div class="sf-sv-shell">
                <div class="sf-sv-header">
                    <div class="sf-sv-brand">
                        <span class="sf-sv-brand-dot" aria-hidden="true"></span>
                        <h2 id="sfbcStaffVoiceTitle" class="sf-sv-title">Santa Fe Staff Voice</h2>
                    </div>

                    <div class="sf-sv-header-actions">
                        <label class="sf-sv-lang-wrap" title="Choose voice language">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                            <select id="sfbcStaffVoiceLangSelect" aria-label="Staff voice conversation language">
                                <option value="">Auto</option>
                                <option value="English">English</option>
                                <option value="Tagalog">Tagalog</option>
                                <option value="Cebuano / Bisaya">Bisaya</option>
                            </select>
                        </label>
                        <button type="button" id="sfbcStaffVoiceHelpBtn" class="sf-sv-ghost-btn" aria-label="Voice commands help" title="What can I say?">?</button>
                        <button type="button" id="sfbcStaffVoiceTextBtn" class="sf-sv-ghost-btn" aria-label="Switch back to Text Mode" title="Switch to Text Mode">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M6 8h.01"/><path d="M10 8h.01"/><path d="M14 8h.01"/><path d="M18 8h.01"/><path d="M8 16h8"/></svg>
                        </button>
                    </div>
                </div>

                <div id="sfbcStaffVoiceError" class="sf-sv-error" role="alert" hidden>
                    <span id="sfbcStaffVoiceErrorMsg"></span>
                </div>

                <div id="sfbcStaffVoiceConfirm" class="sf-sv-confirm" hidden>
                    <span id="sfbcStaffVoiceConfirmText" class="sf-sv-confirm-text"></span>
                    <div class="sf-sv-confirm-actions">
                        <button type="button" id="sfbcStaffVoiceConfirmNo" class="sf-sv-confirm-no">Cancel</button>
                        <button type="button" id="sfbcStaffVoiceConfirmYes" class="sf-sv-confirm-yes">Confirm</button>
                    </div>
                </div>

                <div id="sfbcStaffVoiceHelp" class="sf-sv-help" hidden>
                    <div class="sf-sv-help-row"><strong>Navigate:</strong> "Open payments", "Go to reservations", "Open activity logs", "Punta sa live support"</div>
                    <div class="sf-sv-help-row"><strong>Search &amp; Filter:</strong> "Search Juan", "Filter pending", "Show last 30 days", "Clear search"</div>
                    <div class="sf-sv-help-row"><strong>Controls:</strong> "Dark mode", "Launch QR scanner", "Export CSV", "Print report", "Scroll down"</div>
                    <div class="sf-sv-help-row"><strong>Ask Data:</strong> "Who is checked in?", "What is our occupancy rate?", "Show today's arrivals"</div>
                </div>

                <div class="sf-sv-stage">
                    <div id="sfbcStaffVoiceTranscriptWrap" class="sf-sv-transcript-wrap is-empty">
                        <div id="sfbcStaffVoiceTranscript" class="sf-sv-transcript" aria-label="Staff live voice transcript" tabindex="0"></div>
                    </div>

                    <div class="sf-sv-orb-cluster">
                        <button type="button" id="sfbcStaffVoiceOrbBtn" class="sf-sv-orb-btn" aria-label="Staff AI Voice Orb — tap to start, send, or interrupt">
                            <canvas id="sfbcStaffVoiceOrbCanvas" width="164" height="164" aria-hidden="true"></canvas>
                        </button>

                        <div id="sfbcStaffVoiceWaveBars" class="sf-sv-wave-bars" aria-hidden="true">
                            <span class="sfbc-wave-bar"></span>
                            <span class="sfbc-wave-bar"></span>
                            <span class="sfbc-wave-bar"></span>
                            <span class="sfbc-wave-bar"></span>
                            <span class="sfbc-wave-bar"></span>
                        </div>

                        <div class="sf-sv-status-group" aria-live="polite" aria-atomic="true">
                            <p id="sfbcStaffVoiceStatusText" class="sf-sv-status-text">Ready to talk</p>
                            <p id="sfbcStaffVoiceStatusSubtext" class="sf-sv-status-subtext">Speak naturally or say a dashboard command</p>
                        </div>

                        <div id="sfbcStaffVoiceLiveCaption" class="sf-sv-live-caption" aria-live="polite"></div>
                    </div>
                </div>

                <div class="sf-sv-footer">
                    <div class="sf-sv-pill-dock" role="group" aria-label="Staff voice controls">
                        <button type="button" id="sfbcStaffVoiceSpeakerBtn" class="sf-sv-pill-circle is-subtle" aria-pressed="false" aria-label="Mute or unmute AI speaker" title="Mute / Unmute AI voice">
                            <svg class="sf-sv-spk-on" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>
                            <svg class="sf-sv-spk-off" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="23" y1="9" x2="17" y2="15"/><line x1="17" y1="9" x2="23" y2="15"/></svg>
                        </button>

                        <input type="text" id="sfbcStaffVoiceTypeInput" class="sf-sv-type-input" placeholder="Type command or question..." autocomplete="off" maxlength="400" aria-label="Type during voice mode">

                        <button type="button" id="sfbcStaffVoiceTypeSendBtn" class="sf-sv-pill-circle is-send" hidden aria-label="Send typed message" title="Send">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/></svg>
                        </button>

                        <button type="button" id="sfbcStaffVoiceStartBtn" class="sf-sv-pill-circle is-mic" aria-label="Start Live Voice" title="Start Live Voice">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" aria-hidden="true"><line x1="6" y1="10" x2="6" y2="14"/><line x1="10" y1="6" x2="10" y2="18"/><line x1="14" y1="8" x2="14" y2="16"/><line x1="18" y1="10.5" x2="18" y2="13.5"/></svg>
                        </button>

                        <button type="button" id="sfbcStaffVoiceMuteBtn" class="sf-sv-pill-circle is-mic" aria-pressed="false" hidden aria-label="Mute or unmute microphone" title="Mute microphone">
                            <svg class="sf-sv-mic-on" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                            <svg class="sf-sv-mic-off" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="2" y1="2" x2="22" y2="22"/><path d="M18.89 13.23A7.12 7.12 0 0 0 19 12v-2"/><path d="M5 10v2a7 7 0 0 0 12 5"/><path d="M15 9.34V5a3 3 0 0 0-5.68-1.33"/><path d="M9 9v3a3 3 0 0 0 5.12 2.12"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                        </button>

                        <button type="button" id="sfbcStaffVoiceEndBtn" class="sf-sv-pill-circle is-end" aria-label="End live voice" title="End voice conversation">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

<script>window.SFBC_STAFF_AI_CONFIG = <?php echo json_encode($sfbc_staff_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script src="<?php echo htmlspecialchars($sfbc_staff_orb_js, ENT_QUOTES, 'UTF-8'); ?>"></script>
<script src="<?php echo htmlspecialchars($sfbc_staff_js, ENT_QUOTES, 'UTF-8'); ?>"></script>
