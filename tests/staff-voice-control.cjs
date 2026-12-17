'use strict';

const assert = require('node:assert/strict');
const {
    parseVoiceCommand,
    resolveDestinationUrl,
    sanitizeForSpeech
} = require('../frontend/assets/js/components/staff-voice-control.js');

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log(`  PASS  ${name}`);
}

console.log('Running Staff Voice AI Controller unit tests...');

// 1. Navigation (English + Tagalog/Taglish + Role-aware URLs)
test('Admin navigation: English & Tagalog routes', () => {
    assert.equal(parseVoiceCommand('open payments', { isAdmin: true }).url, 'payments');
    assert.equal(parseVoiceCommand('buksan ang reservations', { isAdmin: true }).url, 'admin_reservations');
    assert.equal(parseVoiceCommand('go to activity logs', { isAdmin: true }).url, 'admin_logs?tab=activity');
    assert.equal(parseVoiceCommand('open security logs', { isAdmin: true }).url, 'admin_logs?tab=security');
    assert.equal(parseVoiceCommand('punta sa live support', { isAdmin: true }).url, 'admin_live_support');
    assert.equal(parseVoiceCommand('open room types', { isAdmin: true }).url, 'admin_room_types');
    assert.equal(parseVoiceCommand('open accommodations', { isAdmin: true }).url, 'accommodations');
    assert.equal(parseVoiceCommand('switch to reception', { isAdmin: true }).url, 'dashboard');
    assert.equal(parseVoiceCommand('switch to admin', { isAdmin: true }).url, 'admin_dashboard');
});

test('Receptionist role gating: adminOnly routes denied, desk routes mapped', () => {
    assert.equal(parseVoiceCommand('open staff management', { isAdmin: false }).type, 'denied');
    assert.equal(parseVoiceCommand('open backups', { isAdmin: false }).type, 'denied');
    assert.equal(parseVoiceCommand('open reports', { isAdmin: false }).type, 'denied');
    assert.equal(parseVoiceCommand('open security logs', { isAdmin: false }).type, 'denied');
    assert.equal(parseVoiceCommand('switch to admin', { isAdmin: false }).type, 'denied');

    const res = parseVoiceCommand('open reservations', { isAdmin: false });
    assert.equal(res.type, 'navigate');
    assert.equal(res.url, 'reservations');

    const out = parseVoiceCommand('go to check out', { isAdmin: false });
    assert.equal(out.type, 'navigate');
    assert.equal(out.url, 'checkout');

    const notif = parseVoiceCommand('open notifications', { isAdmin: false });
    assert.equal(notif.type, 'navigate');
    assert.equal(notif.url, 'notifications');
});

// 2. Search & Clear
test('Search and clear commands (English + Tagalog)', () => {
    const s1 = parseVoiceCommand('search Juan Dela Cruz', { isAdmin: true });
    assert.equal(s1.type, 'search');
    assert.equal(s1.query, 'Juan Dela Cruz');

    const s2 = parseVoiceCommand('hanapin si Maria.', { isAdmin: true });
    assert.equal(s2.type, 'search');
    assert.equal(s2.query, 'Maria');

    const s3 = parseVoiceCommand('find REF-004', { isAdmin: true });
    assert.equal(s3.type, 'search');
    assert.equal(s3.query, 'REF-004');

    const clr = parseVoiceCommand('clear search', { isAdmin: true });
    assert.equal(clr.type, 'search_clear');
});

// 3. Filters & Report Presets
test('Status filters and report date range presets', () => {
    assert.deepEqual(
        { type: parseVoiceCommand('filter pending').type, value: parseVoiceCommand('filter pending').value },
        { type: 'filter', value: 'pending' }
    );
    assert.deepEqual(
        { type: parseVoiceCommand('show unread notifications').type, value: parseVoiceCommand('show unread notifications').value },
        { type: 'filter', value: 'unread' }
    );
    assert.deepEqual(
        { type: parseVoiceCommand('filter canceled bookings').type, value: parseVoiceCommand('filter canceled bookings').value },
        { type: 'filter', value: 'cancelled' }
    );

    assert.equal(parseVoiceCommand('show last 7 days').preset, '7d');
    assert.equal(parseVoiceCommand('show last 30 days').preset, '30d');
    assert.equal(parseVoiceCommand('last 90 days').preset, '90d');
    assert.equal(parseVoiceCommand('this month').preset, 'month');
    assert.equal(parseVoiceCommand('all time').preset, 'all');
});

// 4. UI Actions
test('Theme, design, scanner, export, print, scroll, and help actions', () => {
    assert.equal(parseVoiceCommand('dark mode').action, 'theme_dark');
    assert.equal(parseVoiceCommand('light mode').action, 'theme_light');
    assert.equal(parseVoiceCommand('toggle theme').action, 'theme_toggle');
    assert.equal(parseVoiceCommand('modern design').action, 'design_modern');
    assert.equal(parseVoiceCommand('classic design').action, 'design_classic');
    assert.equal(parseVoiceCommand('launch QR scanner').action, 'open_scanner');
    assert.equal(parseVoiceCommand('close scanner').action, 'close_scanner');
    assert.equal(parseVoiceCommand('open staff assistant').action, 'open_assistant');
    assert.equal(parseVoiceCommand('close staff assistant').action, 'close_assistant');
    assert.equal(parseVoiceCommand('export bookings csv').action, 'export_bookings');
    assert.equal(parseVoiceCommand('export payments').action, 'export_payments');
    assert.equal(parseVoiceCommand('export csv').action, 'export_csv');
    assert.equal(parseVoiceCommand('print report').action, 'print_page');
    assert.equal(parseVoiceCommand('scroll down').action, 'scroll_down');
    assert.equal(parseVoiceCommand('scroll to top').action, 'scroll_top');
    assert.equal(parseVoiceCommand('help').action, 'show_help');
    assert.equal(parseVoiceCommand('tulong').action, 'show_help');
});

// 5. Confirmation-gated actions & pending confirmation flow
test('Confirmation-gated actions require confirm/cancel', () => {
    const readAll = parseVoiceCommand('mark all notifications read');
    assert.equal(readAll.type, 'confirm_required');
    assert.equal(readAll.action, 'mark_all_read');

    const logout = parseVoiceCommand('log out');
    assert.equal(logout.type, 'confirm_required');
    assert.equal(logout.action, 'logout');

    const logoutTl = parseVoiceCommand('mag logout');
    assert.equal(logoutTl.type, 'confirm_required');
    assert.equal(logoutTl.action, 'logout');

    assert.equal(parseVoiceCommand('confirm', { pendingConfirmation: true }).type, 'confirm_yes');
    assert.equal(parseVoiceCommand('oo', { pendingConfirmation: true }).type, 'confirm_yes');
    assert.equal(parseVoiceCommand('cancel', { pendingConfirmation: true }).type, 'confirm_no');
    assert.equal(parseVoiceCommand('hindi', { pendingConfirmation: true }).type, 'confirm_no');
});

// 6. Staff AI Assistant Q&A Fallback
test('Operational Q&A falls back to Staff AI Assistant', () => {
    const q1 = parseVoiceCommand('what is our occupancy rate today?');
    assert.equal(q1.type, 'assistant_query');
    assert.equal(q1.query, 'what is our occupancy rate today?');

    const q2 = parseVoiceCommand('who is currently checked in?');
    assert.equal(q2.type, 'assistant_query');

    const q3 = parseVoiceCommand('show 30 days revenue summary');
    assert.equal(q3.type, 'assistant_query');

    assert.equal(parseVoiceCommand('   ').type, 'noop');
});

// 7. Speech sanitization
test('sanitizeForSpeech strips markdown, formats peso, and truncates cleanly', () => {
    const cleaned = sanitizeForSpeech('**Revenue**: [Report](https://example.com) earned `₱12,450` today!');
    assert.equal(cleaned, 'Revenue : Report earned pesos 12,450 today!');

    const longSentence = 'First summary sentence is clear and helpful. ' +
        'Second summary sentence adds more operational context for the staff desk. ' +
        'Third summary sentence pushes the total length way beyond two hundred and sixty characters so that the speech sanitizer trims cleanly right at a sentence boundary without reading a giant wall of text aloud to the desk.';
    const trimmed = sanitizeForSpeech(longSentence);
    assert.ok(trimmed.length <= 263, `Expected trimmed length <= 263, got ${trimmed.length}`);
    assert.ok(trimmed.endsWith('.') || trimmed.endsWith('...'));
});

// 8. Gemini Live navigate_dashboard tool destination resolver
test('resolveDestinationUrl enforces role-aware Admin vs Reception routing', () => {
    assert.equal(resolveDestinationUrl('payments', true).url, 'payments');
    assert.equal(resolveDestinationUrl('reservations', true).url, 'admin_reservations');
    assert.equal(resolveDestinationUrl('reservations', false).url, 'reservations');
    assert.equal(resolveDestinationUrl('security_logs', true).url, 'admin_logs?tab=security');
    assert.equal(resolveDestinationUrl('security_logs', false).denied, true);
    assert.equal(resolveDestinationUrl('reports', false).denied, true);
    assert.equal(resolveDestinationUrl('staff', false).denied, true);
    assert.equal(resolveDestinationUrl('reception_desk', true).url, 'dashboard');
    assert.equal(resolveDestinationUrl('admin_panel', false).denied, true);
    assert.equal(resolveDestinationUrl('nonexistent_page', true).ok, false);
});

console.log(`\nAll ${passed} Staff Voice AI Controller tests passed.`);
