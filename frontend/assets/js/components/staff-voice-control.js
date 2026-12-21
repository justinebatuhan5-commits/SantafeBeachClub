/**
 * staff-voice-control.js — Real-Time Multilingual Staff Voice AI Dashboard Controller
 *
 * Powered by the exact same Google Gemini Live API (`gemini-4-live`, natural human voice
 * `Callirrhoe`, 16kHz AudioWorklet mic capture, 24kHz gapless ring-buffered AudioWorklet
 * playback, and animated Silk Flow `SfbcVoiceOrb`) as the Santa Fe Beach Club AI Concierge,
 * enhanced with role-aware dashboard control tools and live operational MySQL queries.
 *
 * Security & Safety:
 *  - Server-minted, single-use, configuration-locked ephemeral tokens (`GEMINI_API_KEY` never touches JS).
 *  - Strictly authenticated staff endpoints (`auth_check.php`, RBAC, CSRF, rate-limited).
 *  - Role permissions (Admin vs. Receptionist) enforced on both server tool declarations and client routing.
 *  - Sensitive actions (`mark_all_read`, `logout`) always require explicit on-screen confirmation.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        const api = factory();
        root.SFBCStaffVoice = api;
        if (typeof document !== 'undefined') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', api.init, { once: true });
            } else {
                api.init();
            }
        }
    }
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    const STORAGE_LANG = 'sfbc_staff_voice_live_lang';
    const STORAGE_RESUME = 'sfbc_staff_voice_resume';

    /**
     * Role-aware route catalog shared by both Gemini Live `navigate_dashboard` tool
     * and the deterministic `parseVoiceCommand` parser.
     */
    const NAV_ROUTES = [
        { key: 'dashboard', adminUrl: 'admin_dashboard', deskUrl: 'dashboard', label: 'Dashboard', patterns: [/\b(dashboard|home|overview|console)\b/i] },
        { key: 'reception_desk', adminUrl: 'dashboard', deskUrl: 'dashboard', label: 'Reception Desk', patterns: [/\b(reception\s+desk|front\s+desk\s+dashboard)\b/i] },
        { key: 'admin_panel', adminUrl: 'admin_dashboard', deskUrl: null, adminOnly: true, label: 'Admin Dashboard', patterns: [/\b(admin\s+panel|admin\s+dashboard)\b/i] },
        { key: 'reservations', adminUrl: 'admin_reservations', deskUrl: 'reservations', label: 'Reservations', patterns: [/\b(reservations?|bookings?)\b/i] },
        { key: 'checkin', adminUrl: 'admin_checkin', deskUrl: 'admin_checkin', label: 'Check-in / Arrivals', patterns: [/\b(check[\s-]?in|arrivals?|front[\s-]?desk\s+arrivals?)\b/i] },
        { key: 'checkout', adminUrl: 'admin_checkout', deskUrl: 'checkout', label: 'Check-out / Departures', patterns: [/\b(check[\s-]?out|departures?)\b/i] },
        { key: 'payments', adminUrl: 'payments', deskUrl: 'payments', label: 'Payments', patterns: [/\b(payments?|billing|bills?|invoices?|bayad)\b/i] },
        { key: 'notifications', adminUrl: 'admin_notifications', deskUrl: 'notifications', label: 'Notifications', patterns: [/\b(notifications?|alerts?|broadcasts?)\b/i] },
        { key: 'live_support', adminUrl: 'admin_live_support', deskUrl: 'admin_live_support', label: 'Live Support Chats', patterns: [/\b(live\s+support|live\s+chats?|support\s+chats?|chat\s+queue)\b/i] },
        { key: 'reports', adminUrl: 'admin_reports', deskUrl: null, adminOnly: true, label: 'Reports & Analytics', patterns: [/\b(reports?|analytics|financial\s+reports?)\b/i] },
        { key: 'discounts', adminUrl: 'discount_requests.php', deskUrl: 'discount_requests.php', label: 'Discount Requests', patterns: [/\b(discounts?|discount\s+requests?|senior|pwd)\b/i] },
        { key: 'refunds', adminUrl: 'admin_refunds', deskUrl: 'admin_refunds', label: 'Refund Requests', patterns: [/\b(refunds?|refund\s+requests?)\b/i] },
        { key: 'guests', adminUrl: 'guests', deskUrl: 'guests', label: 'Guests Directory', patterns: [/\b(guests?|customers?|guest\s+directory|bisita)\b/i] },
        { key: 'room_types', adminUrl: 'admin_room_types', deskUrl: null, adminOnly: true, label: 'Room Types & Photos', patterns: [/\b(room\s+types?)\b/i] },
        { key: 'accommodations', adminUrl: 'accommodations', deskUrl: null, adminOnly: true, label: 'Accommodations', patterns: [/\b(accommodations?|rooms?|room\s+status|kwarto)\b/i] },
        { key: 'calendar', adminUrl: 'admin_calendar', deskUrl: 'admin_calendar', label: 'Availability Calendar', patterns: [/\b(calendar|availability|schedule|kalendaryo)\b/i] },
        { key: 'reviews', adminUrl: 'admin_reviews', deskUrl: null, adminOnly: true, label: 'Guest Reviews', patterns: [/\b(reviews?|feedback|ratings?)\b/i] },
        { key: 'inquiries', adminUrl: 'admin_inquiries', deskUrl: 'admin_inquiries', label: 'Guest Inquiries', patterns: [/\b(inquiries|inquiry|messages?)\b/i] },
        { key: 'chatbot', adminUrl: 'admin_chatbot', deskUrl: null, adminOnly: true, label: 'AI Concierge', patterns: [/\b(ai\s+concierge|chatbot|knowledge\s+base)\b/i] },
        { key: 'promotions', adminUrl: 'admin_promotions', deskUrl: null, adminOnly: true, label: 'Promotions & Coupons', patterns: [/\b(promotions?|promos?|coupons?)\b/i] },
        { key: 'gallery', adminUrl: 'admin_gallery', deskUrl: null, adminOnly: true, label: 'Gallery', patterns: [/\b(gallery|photos?)\b/i] },
        { key: 'security_logs', adminUrl: 'admin_logs?tab=security', deskUrl: null, adminOnly: true, label: 'Security Logs', patterns: [/\b(security\s+logs?|threat\s+monitoring|security\s+audit)\b/i] },
        { key: 'activity_logs', adminUrl: 'admin_logs?tab=activity', deskUrl: null, adminOnly: true, label: 'Activity Logs', patterns: [/\b(activity\s+logs?|audit\s+logs?|logs?)\b/i] },
        { key: 'automation', adminUrl: 'admin_automation', deskUrl: null, adminOnly: true, label: 'Automation & Scheduler', patterns: [/\b(automation|scheduler)\b/i] },
        { key: 'backups', adminUrl: 'admin_backups', deskUrl: null, adminOnly: true, label: 'Database Backups', patterns: [/\b(backups?|database\s+backups?)\b/i] },
        { key: 'staff', adminUrl: 'admin_staff', deskUrl: null, adminOnly: true, label: 'Staff Management', patterns: [/\b(staff|staff\s+management|accounts?|team)\b/i] },
        { key: 'sessions', adminUrl: 'admin_sessions', deskUrl: null, adminOnly: true, label: 'Active Sessions', patterns: [/\b(sessions?|active\s+sessions?)\b/i] },
        { key: 'settings', adminUrl: 'settings', deskUrl: 'settings', label: 'Settings', patterns: [/\b(settings?|profile|preferences?)\b/i] }
    ];

    /**
     * Resolve a Gemini Live `navigate_dashboard` destination key with strict role gating.
     *
     * @param {string} destination
     * @param {boolean} isAdmin
     * @returns {{ ok: boolean, url?: string, label?: string, denied?: boolean, error?: string }}
     */
    function resolveDestinationUrl(destination, isAdmin) {
        const key = String(destination || '').trim().toLowerCase();
        const route = NAV_ROUTES.find(r => r.key === key);
        if (!route) {
            return { ok: false, error: 'Unknown dashboard destination: ' + destination };
        }
        if (route.adminOnly && !isAdmin) {
            return {
                ok: false,
                denied: true,
                label: route.label,
                error: route.label + ' is restricted to administrators.'
            };
        }
        const url = isAdmin ? route.adminUrl : (route.deskUrl || route.adminUrl);
        return { ok: true, url: url, label: route.label };
    }

    /**
     * Strips markdown, links, and code markers so transcripts & spoken replies stay clean.
     */
    function sanitizeForSpeech(text) {
        if (!text) return '';
        let out = String(text)
            .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
            .replace(/[`*_~#>]+/g, ' ')
            .replace(/₱\s*/g, 'pesos ')
            .replace(/\s+/g, ' ')
            .trim();
        if (out.length > 260) {
            const cut = out.slice(0, 260);
            const lastStop = Math.max(cut.lastIndexOf('. '), cut.lastIndexOf('! '), cut.lastIndexOf('? '));
            out = lastStop > 90 ? cut.slice(0, lastStop + 1) : (cut.replace(/\s+\S*$/, '') + '...');
        }
        return out;
    }

    /**
     * Pure deterministic intent parser (unit-testable in Node.js without DOM;
     * also used as an instant fallback if Gemini Live is temporarily unavailable).
     */
    function parseVoiceCommand(rawTranscript, context) {
        const ctx = context || {};
        const isAdmin = ctx.isAdmin !== false;
        const text = String(rawTranscript || '').trim().replace(/\s+/g, ' ');
        const lower = text.toLowerCase();

        if (!text) {
            return { type: 'noop' };
        }

        if (ctx.pendingConfirmation) {
            if (/^(confirm|yes|yeah|yep|proceed|go ahead|do it|ok|okay|oo|sige|tuloy)$/i.test(lower)) {
                return { type: 'confirm_yes' };
            }
            if (/^(cancel|no|nope|stop|abort|never\s*mind|hindi|wag|huwag)$/i.test(lower)) {
                return { type: 'confirm_no' };
            }
        }

        if (/^(voice\s+)?help$|\b(what\s+can\s+i\s+say|voice\s+commands?|show\s+commands?|tulong)\b/i.test(lower)) {
            return { type: 'ui', action: 'show_help', reply: 'Showing available voice commands.' };
        }

        if (/\b(mark\s+all(\s+notifications?)?(\s+as)?\s+read|read\s+all\s+notifications?)\b/i.test(lower)) {
            return {
                type: 'confirm_required',
                action: 'mark_all_read',
                prompt: 'Mark all notifications as read?',
                reply: 'Confirm to mark all notifications as read, or say cancel.'
            };
        }
        if (/\b(log\s*out|sign\s*out|mag[\s-]?log\s*out)\b/i.test(lower)) {
            return {
                type: 'confirm_required',
                action: 'logout',
                prompt: 'Log out of your account?',
                reply: 'Confirm to log out, or say cancel.'
            };
        }

        if (/\b(dark\s*mode|night\s*mode|enable\s+dark|switch\s+to\s+dark)\b/i.test(lower)) {
            return { type: 'ui', action: 'theme_dark', reply: 'Switched to dark mode.' };
        }
        if (/\b(light\s*mode|day\s*mode|enable\s+light|switch\s+to\s+light)\b/i.test(lower)) {
            return { type: 'ui', action: 'theme_light', reply: 'Switched to light mode.' };
        }
        if (/\b(toggle\s+theme|switch\s+theme|change\s+theme)\b/i.test(lower)) {
            return { type: 'ui', action: 'theme_toggle', reply: 'Toggled color theme.' };
        }
        if (/\b(modern\s+(design|mode|layout|theme)|switch\s+to\s+modern)\b/i.test(lower)) {
            return { type: 'ui', action: 'design_modern', reply: 'Switched to Modern design.' };
        }
        if (/\b(classic\s+(design|mode|layout|theme)|switch\s+to\s+classic)\b/i.test(lower)) {
            return { type: 'ui', action: 'design_classic', reply: 'Switched to Classic design.' };
        }

        if (/\b(close|stop|exit|isara)\s+(the\s+)?(qr|scanner|camera)\b/i.test(lower)) {
            return { type: 'ui', action: 'close_scanner', reply: 'Closing QR scanner.' };
        }
        if (/\b(launch|open|start|buksan|mag[\s-]?scan)\s+(the\s+)?(qr(\s+code)?(\s+scanner)?|scanner)\b|\bscan\s+qr\b/i.test(lower)) {
            return { type: 'ui', action: 'open_scanner', reply: 'Launching QR code scanner.' };
        }
        if (/\b(close|hide|isara)\s+(the\s+)?(staff\s+)?(ai\s+)?assistant\b/i.test(lower)) {
            return { type: 'ui', action: 'close_assistant', reply: 'Closing Staff AI Assistant.' };
        }
        if (/\b(open|show|buksan)\s+(the\s+)?(staff\s+)?(ai\s+)?assistant\b/i.test(lower)) {
            return { type: 'ui', action: 'open_assistant', reply: 'Opening Staff AI Assistant.' };
        }
        if (/\b(open|show)\s+(the\s+)?notification\s+(menu|dropdown|bell)\b/i.test(lower)) {
            return { type: 'ui', action: 'open_notif_dropdown', reply: 'Opening notifications menu.' };
        }
        if (/\b(close|hide)\s+(the\s+)?notification\s+(menu|dropdown)\b/i.test(lower)) {
            return { type: 'ui', action: 'close_notif_dropdown', reply: 'Closed notifications menu.' };
        }
        if (/\b(new\s+booking|create\s+booking|add\s+booking)\b/i.test(lower)) {
            return { type: 'ui', action: 'new_booking', reply: 'Opening new booking.' };
        }
        if (/\b(new\s+reservation|create\s+reservation)\b/i.test(lower)) {
            return { type: 'ui', action: 'new_reservation', reply: 'Opening new reservation.' };
        }
        if (/\b(walk[\s-]?in|express\s+walk[\s-]?in)\b/i.test(lower)) {
            return { type: 'ui', action: 'open_walkin', reply: 'Opening express walk-in check-in.' };
        }
        if (/\b(add\s+photo|upload\s+photo)\b/i.test(lower)) {
            return { type: 'ui', action: 'add_photo', reply: 'Opening add photo dialog.' };
        }
        if (/\b(new\s+promotion|add\s+promotion|create\s+promotion)\b/i.test(lower)) {
            return { type: 'ui', action: 'new_promotion', reply: 'Opening new promotion dialog.' };
        }

        if (/\b(export\s+bookings?(\s+csv)?)\b/i.test(lower)) {
            return { type: 'ui', action: 'export_bookings', reply: 'Exporting bookings CSV.' };
        }
        if (/\b(export\s+payments?(\s+csv)?)\b/i.test(lower)) {
            return { type: 'ui', action: 'export_payments', reply: 'Exporting payments CSV.' };
        }
        if (/\b(export\s+csv|download\s+csv)\b/i.test(lower)) {
            return { type: 'ui', action: 'export_csv', reply: 'Exporting CSV.' };
        }
        if (/\b(print(\s+report|\s+page)?)\b/i.test(lower)) {
            return { type: 'ui', action: 'print_page', reply: 'Opening print dialog.' };
        }
        if (/\b(refresh(\s+page)?|reload(\s+page)?)\b/i.test(lower)) {
            return { type: 'ui', action: 'refresh', reply: 'Refreshing page.' };
        }
        if (/^(go\s+back|back|balik)$/i.test(lower)) {
            return { type: 'ui', action: 'go_back', reply: 'Going back.' };
        }
        if (/\b(scroll\s+down|baba)\b/i.test(lower)) {
            return { type: 'ui', action: 'scroll_down', reply: 'Scrolling down.' };
        }
        if (/\b(scroll\s+up|taas)\b/i.test(lower)) {
            return { type: 'ui', action: 'scroll_up', reply: 'Scrolling up.' };
        }
        if (/\b(scroll\s+to\s+top|back\s+to\s+top|top\s+of\s+page)\b/i.test(lower)) {
            return { type: 'ui', action: 'scroll_top', reply: 'Back to top.' };
        }

        if (/^(clear|reset|erase)\s+(the\s+)?search$/i.test(lower)) {
            return { type: 'search_clear', reply: 'Cleared search.' };
        }
        const searchMatch = text.match(/^(?:search(?:\s+for)?|find|look\s*up|hanapin(?:\s+si|\s+ang)?|maghanap(?:\s+ng)?)\s+(.+)$/i);
        if (searchMatch && searchMatch[1]) {
            const q = searchMatch[1].trim().replace(/[.?!]+$/, '');
            if (q && !/^(today|our|how|who|what|why|when)\b/i.test(q)) {
                return { type: 'search', query: q, reply: 'Searching for ' + q + '.' };
            }
        }

        if (/\b(last\s+7\s+days?|past\s+7\s+days?|this\s+week)\b/i.test(lower) && !/\b(revenue|how\s+much|how\s+many|what)\b/i.test(lower)) {
            return { type: 'report_preset', preset: '7d', reply: 'Showing last 7 days.' };
        }
        if (/\b(last\s+30\s+days?|past\s+30\s+days?)\b/i.test(lower) && !/\b(revenue|how\s+much|how\s+many|what)\b/i.test(lower)) {
            return { type: 'report_preset', preset: '30d', reply: 'Showing last 30 days.' };
        }
        if (/\b(last\s+90\s+days?|past\s+90\s+days?)\b/i.test(lower) && !/\b(revenue|how\s+much|how\s+many|what)\b/i.test(lower)) {
            return { type: 'report_preset', preset: '90d', reply: 'Showing last 90 days.' };
        }
        if (/^(?:show\s+|filter\s+)?this\s+month$/i.test(lower)) {
            return { type: 'report_preset', preset: 'month', reply: 'Showing this month.' };
        }
        if (/^(?:show\s+|filter\s+)?all\s+time$/i.test(lower)) {
            return { type: 'report_preset', preset: 'all', reply: 'Showing all time.' };
        }

        const filterMatch = lower.match(/^(?:filter(?:\s+by)?|show(?:\s+only)?|view)\s+(all|pending|verified|confirmed|checked\s+in|checked\s+out|refunded|rejected|cancelled|canceled|unread|today|urgent|alerts?|open|active|resolved|done|vip|returning|corporate|first\s+visit|published|unpublished)(?:\s+(?:payments?|bills?|bookings?|reservations?|notifications?|chats?|inquiries|guests?|reviews?|items?))?$/i);
        if (filterMatch && filterMatch[1]) {
            const rawFilter = filterMatch[1].toLowerCase().replace(/\s+/g, ' ').replace('canceled', 'cancelled');
            return { type: 'filter', value: rawFilter, reply: 'Filtering by ' + rawFilter + '.' };
        }

        if (/\b(switch\s+to\s+reception|reception\s+desk|front\s+desk\s+dashboard)\b/i.test(lower)) {
            return { type: 'navigate', url: 'dashboard', label: 'Reception Desk', reply: 'Switching to Reception Desk.' };
        }
        if (/\b(switch\s+to\s+admin|admin\s+panel|admin\s+dashboard)\b/i.test(lower)) {
            if (!isAdmin) {
                return { type: 'denied', reply: 'Admin panel is restricted to administrators.' };
            }
            return { type: 'navigate', url: 'admin_dashboard', label: 'Admin Dashboard', reply: 'Opening Admin Dashboard.' };
        }

        const isNavIntent = /^(?:open|go\s+to|navigate\s+to|switch\s+to|take\s+me\s+to|view|buksan(?:\s+ang)?|punta(?:\s+sa)?|lipat(?:\s+sa)?)\b/i.test(lower)
            || /^show\s+(?:me\s+)?(?:the\s+)?(?:dashboard|reservations?|check[\s-]?in|check[\s-]?out|arrivals?|departures?|payments?|notifications?|live\s+support|reports?|discounts?|refunds?|guests?|accommodations?|rooms?|calendar|reviews?|inquiries|ai\s+concierge|chatbot|promotions?|gallery|room\s+types?|security\s+logs?|activity\s+logs?|logs?|automation|backups?|staff|sessions?|settings?)$/i.test(lower);

        if (isNavIntent) {
            for (let i = 0; i < NAV_ROUTES.length; i++) {
                const route = NAV_ROUTES[i];
                if (route.patterns.some(re => re.test(lower))) {
                    if (route.adminOnly && !isAdmin) {
                        return { type: 'denied', reply: route.label + ' is only available to administrators.' };
                    }
                    const url = isAdmin ? route.adminUrl : (route.deskUrl || route.adminUrl);
                    return { type: 'navigate', url: url, label: route.label, reply: 'Opening ' + route.label + '.' };
                }
            }
        }

        return { type: 'assistant_query', query: text };
    }

    // ─── Binary Audio Helpers (matching AI Concierge 16kHz / 24kHz PCM pipeline) ──
    function arrayBufferToBase64(buffer) {
        const bytes = new Uint8Array(buffer);
        const chunkSize = 0x8000;
        let binary = '';
        for (let i = 0; i < bytes.length; i += chunkSize) {
            binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunkSize));
        }
        return btoa(binary);
    }

    function base64ToInt16Array(base64) {
        const binary = atob(base64);
        const len = binary.length;
        const bytes = new Uint8Array(len);
        for (let i = 0; i < len; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return new Int16Array(bytes.buffer, bytes.byteOffset, Math.floor(bytes.byteLength / 2));
    }

    function resolveStaffVoiceApiUrl() {
        const path = (typeof window !== 'undefined' && window.location && window.location.pathname) ? window.location.pathname : '';
        return path.indexOf('/frontend/') !== -1
            ? '../backend/api/staff_voice_api.php'
            : 'backend/api/staff_voice_api.php';
    }

    // ─── DOM Action Helpers (used by Gemini Live tools) ──────────────────────
    function getIsAdmin() {
        const cfg = (typeof window !== 'undefined' && window.SFBC_STAFF_AI_CONFIG) || {};
        if (typeof cfg.isAdmin === 'boolean') return cfg.isAdmin;
        if (typeof window !== 'undefined' && window.SFBC_SIDEBAR_CONFIG && typeof window.SFBC_SIDEBAR_CONFIG.isAdmin === 'boolean') {
            return window.SFBC_SIDEBAR_CONFIG.isAdmin;
        }
        const header = typeof document !== 'undefined' ? document.querySelector('header.page-header') : null;
        return header ? header.getAttribute('data-role') === 'admin' : false;
    }

    function findActiveSearchInput() {
        const selectors = [
            '#paymentSearch',
            '#reservationSearch',
            '#checkoutSearch',
            '#guestSearch',
            '#notifSearchInput',
            '[data-chat-search]',
            '#dashboardSearch',
            '#adminGlobalSearch'
        ];
        for (const sel of selectors) {
            const el = document.querySelector(sel);
            if (el && el.offsetParent !== null) return el;
        }
        return document.getElementById('adminGlobalSearch');
    }

    function applyPageFilter(value) {
        const payPill = document.querySelector(`.pay-status-pill[data-status-pill="${value === 'all' ? '' : value}"]`);
        if (payPill) { payPill.click(); return true; }

        const notifMap = { all: 'all', today: 'today', unread: 'unread', urgent: 'urgent', alert: 'urgent', alerts: 'urgent', updates: 'updates' };
        if (notifMap[value]) {
            const nPill = document.querySelector(`.notif-filter-pill[data-notif-filter="${notifMap[value]}"]`);
            if (nPill) { nPill.click(); return true; }
        }

        const chatMap = { all: 'all', open: 'open', active: 'open', resolved: 'resolved', done: 'resolved' };
        if (chatMap[value]) {
            const cBtn = document.querySelector(`.sf-filter-btn[data-ticket-filter="${chatMap[value]}"]`);
            if (cBtn) { cBtn.click(); return true; }
        }

        const guestMap = { all: 'all', vip: 'VIP Member', returning: 'Returning Guest', corporate: 'Corporate', 'first visit': 'First Visit' };
        if (guestMap[value]) {
            const gBtn = document.querySelector(`.filter-tab[data-filter="${guestMap[value]}"]`);
            if (gBtn) { gBtn.click(); return true; }
        }

        if (value === 'published' || value === 'unpublished') {
            const rTab = document.querySelector(`.review-tab[href*="tab=${value}"]`);
            if (rTab) { window.location.href = rTab.href; return true; }
        }

        const resSelect = document.querySelector('.res-status-select');
        if (resSelect) {
            const target = value === 'all' ? '' : value;
            const opt = Array.from(resSelect.options).find(o => o.value.toLowerCase() === target);
            if (opt) {
                resSelect.value = opt.value;
                resSelect.dispatchEvent(new Event('change', { bubbles: true }));
                return true;
            }
        }
        return false;
    }

    function executeUiAction(action) {
        switch (action) {
            case 'theme_dark':
            case 'theme_light':
            case 'theme_toggle': {
                const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
                const shouldToggle = action === 'theme_toggle'
                    || (action === 'theme_dark' && !isDark)
                    || (action === 'theme_light' && isDark);
                if (shouldToggle) {
                    const btn = document.querySelector('.dark-mode-btn');
                    if (btn) btn.click();
                }
                return { ok: true, message: action === 'theme_dark' ? 'Switched to dark mode.' : (action === 'theme_light' ? 'Switched to light mode.' : 'Toggled theme.') };
            }
            case 'design_modern':
            case 'design_classic': {
                const targetDesign = action === 'design_modern' ? 'modern' : 'classic';
                if (typeof window.sfbcSetWorkspaceDesign === 'function') {
                    const applied = window.sfbcSetWorkspaceDesign(targetDesign);
                    return { ok: true, message: 'Switched to ' + applied + ' design.' };
                }
                const choice = document.getElementById('workspaceDesign');
                if (choice) {
                    choice.value = targetDesign;
                    choice.dispatchEvent(new Event('change', { bubbles: true }));
                    return { ok: true, message: 'Switched to ' + choice.value + ' design.' };
                }
                return { ok: false, message: 'Design switcher is unavailable on this page.' };
            }
            case 'open_scanner':
                if (typeof window.launchDesktopScanner === 'function') {
                    window.launchDesktopScanner();
                    return { ok: true, message: 'Launched QR code scanner.' };
                }
                return { ok: false, message: 'QR scanner is not available on this page.' };
            case 'close_scanner':
                if (typeof window.closeQrScanner === 'function') {
                    window.closeQrScanner();
                    return { ok: true, message: 'Closed QR code scanner.' };
                }
                return { ok: true, message: 'Scanner closed.' };
            case 'open_notif_dropdown': {
                const m = document.getElementById('headerNotifMenu');
                if (m) m.classList.add('open');
                return { ok: true, message: 'Opened notifications menu.' };
            }
            case 'close_notif_dropdown': {
                const m = document.getElementById('headerNotifMenu');
                if (m) m.classList.remove('open');
                return { ok: true, message: 'Closed notifications menu.' };
            }
            case 'new_booking': {
                const btn = document.querySelector('.res-inline-new-btn, .res-header-new-btn, a[href="book"]');
                if (btn) btn.click();
                else window.open('book', '_blank', 'noopener');
                return { ok: true, message: 'Opened new booking.' };
            }
            case 'new_reservation': {
                const btn = document.querySelector('[data-action="open-reservation-modal"]');
                if (btn) { btn.click(); return { ok: true, message: 'Opened new reservation modal.' }; }
                window.location.href = getIsAdmin() ? 'admin_reservations' : 'dashboard';
                return { ok: true, message: 'Navigating to reservations.' };
            }
            case 'open_walkin': {
                const btn = document.querySelector('[data-action="open-walkin"]');
                if (btn) { btn.click(); return { ok: true, message: 'Opened express walk-in check-in.' }; }
                window.location.href = 'admin_checkin';
                return { ok: true, message: 'Opening Check-in page.' };
            }
            case 'add_photo': {
                if (!getIsAdmin()) return { ok: false, message: 'Gallery management is restricted to administrators.' };
                const btn = document.querySelector('[data-open-gallery-modal]');
                if (btn) { btn.click(); return { ok: true, message: 'Opened add photo dialog.' }; }
                window.location.href = 'admin_gallery';
                return { ok: true, message: 'Opening Gallery.' };
            }
            case 'new_promotion': {
                if (!getIsAdmin()) return { ok: false, message: 'Promotions are restricted to administrators.' };
                const btn = document.querySelector('[data-open-promo-modal]');
                if (btn) { btn.click(); return { ok: true, message: 'Opened new promotion dialog.' }; }
                window.location.href = 'admin_promotions';
                return { ok: true, message: 'Opening Promotions.' };
            }
            case 'export_bookings': {
                const link = document.getElementById('exportBookingsCsvLink');
                if (link) { link.click(); return { ok: true, message: 'Exported bookings CSV.' }; }
                return { ok: false, message: 'Open the Reports page first to export bookings CSV.' };
            }
            case 'export_payments': {
                const link = document.getElementById('exportPaymentsCsvLink') || document.querySelector('.payments-inline-export-btn');
                if (link) { link.click(); return { ok: true, message: 'Exported payments CSV.' }; }
                return { ok: false, message: 'Open Payments or Reports to export payments CSV.' };
            }
            case 'export_csv': {
                const btn = document.querySelector('#exportCsvBtn, .payments-inline-export-btn, .logs-export-btn, #exportBookingsCsvLink');
                if (btn) { btn.click(); return { ok: true, message: 'Exported CSV.' }; }
                return { ok: false, message: 'No CSV export button is available on this page.' };
            }
            case 'print_page':
                setTimeout(() => window.print(), 300);
                return { ok: true, message: 'Opened print dialog.' };
            case 'refresh':
                setTimeout(() => window.location.reload(), 350);
                return { ok: true, message: 'Refreshing page.' };
            case 'go_back':
                setTimeout(() => window.history.back(), 350);
                return { ok: true, message: 'Going back.' };
            case 'scroll_down':
            case 'scroll_up':
            case 'scroll_top': {
                const container = document.querySelector(
                    '.notif-card-list, .payments-ledger-card .table-responsive, .sf-desk-list, .sf-management .table-responsive'
                );
                const target = (container && container.scrollHeight > container.clientHeight) ? container : window;
                if (action === 'scroll_top') {
                    target.scrollTo({ top: 0, behavior: 'smooth' });
                } else {
                    target.scrollBy({ top: action === 'scroll_down' ? 420 : -420, behavior: 'smooth' });
                }
                return { ok: true, message: 'Scrolled.' };
            }
            default:
                return { ok: false, message: 'Unsupported UI action.' };
        }
    }

    // ─── Gemini Live Staff Voice Controller (Exact AI Concierge Audio Pipeline) ──
    class StaffLiveVoiceController {
        constructor() {
            this.panel = null;
            this.pill = null;
            this.pillEls = {};
            this.orb = null;
            this.els = {};

            this.mode = 'compact'; // 'compact' (voice-only pill, no chat box) | 'panel' (inside #sfbcStaffAiBox)
            this.state = 'idle'; // idle | connecting | listening | processing | speaking | muted | error
            this.isOpen = false;
            this.isConnected = false;
            this.isSetupComplete = false;
            this.isMicMuted = false;
            this.isSpeakerMuted = false;
            this.selectedLanguage = '';

            // WebSocket & session state
            this.ws = null;
            this.setupTimeoutTimer = null;
            this.resumptionHandle = null;
            this.intentionalClose = false;
            this.muteIdleTimer = null;
            this.pausedDueToMuteTimeout = false;
            this.pendingToolIds = new Set();
            this.cancelledToolIds = new Set();

            // Navigation & confirmation state
            this.pendingNavUrl = null;
            this.pendingNavTimer = null;
            this.pendingConfirmAction = null;
            this.confirmTimer = null;

            // Web Audio Capture (16kHz PCM)
            this.mediaStream = null;
            this.captureCtx = null;
            this.captureSource = null;
            this.captureAnalyser = null;
            this.captureWorklet = null;
            this.captureScriptNode = null;
            this.captureSilentGain = null;

            // Web Audio Playback (24kHz Gapless Native AudioBufferSourceNode + HTMLAudio WAV fallback)
            this.playbackCtx = null;
            this.playbackGain = null;
            this.playbackTone = null;
            this.playbackAnalyser = null;
            this.playbackWorklet = null;
            this.isWorkletPlaying = false;
            this.activeAudioSources = new Set();
            this.nextPlayTime = 0;
            this.playbackEndTimer = null;
            this.playbackLoggedThisTurn = false;
            this.useHtmlAudioFallback = false;
            this.clockWatchdogTimer = null;
            this.pendingTurnPcmChunks = [];
            this.activeHtmlAudio = null;
            this.activeHtmlAudioUrl = null;
            this.meterRafId = null;
            this.bargeInFrames = 0;

            // Transcript buffers
            this.currentUserTranscript = '';
            this.currentModelTranscript = '';
            this.activeUserBubble = null;
            this.activeModelBubble = null;

            // Adaptive Hybrid VAD (same tuning as AI Concierge)
            this.vadNoiseFloor = 0.025;
            this.vadUserSpeaking = false;
            this.vadSpeechFrames = 0;
            this.vadSpeechMs = 0;
            this.vadSilenceMs = 0;
            this.vadPeakLevel = 0;
            this.vadMinDuringSpeech = 1;
            this.vadAwaitingResponse = false;
            this.vadResponseTimeout = null;
        }

        init() {
            this.panel = document.getElementById('sfbcStaffVoicePanel');
            const headerBtn = document.getElementById('headerVoiceBtn');
            const staffBtn = document.getElementById('sfbcStaffVoiceBtn');

            const supported = this.isSupported();
            if (!supported) {
                if (headerBtn) headerBtn.hidden = true;
                if (staffBtn) staffBtn.hidden = true;
                return;
            }

            if (headerBtn) {
                headerBtn.hidden = false;
                headerBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    this.toggleCompactVoice();
                });
            }

            if (staffBtn) {
                staffBtn.hidden = false;
                staffBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    this.openPanel(true);
                });
            }

            this._buildCompactPill();

            if (!this.panel) return;

            this.els = {
                orbCanvas: document.getElementById('sfbcStaffVoiceOrbCanvas'),
                orbBtn: document.getElementById('sfbcStaffVoiceOrbBtn'),
                waveBars: document.getElementById('sfbcStaffVoiceWaveBars'),
                statusText: document.getElementById('sfbcStaffVoiceStatusText'),
                statusSubtext: document.getElementById('sfbcStaffVoiceStatusSubtext'),
                liveCaption: document.getElementById('sfbcStaffVoiceLiveCaption'),
                transcriptWrap: document.getElementById('sfbcStaffVoiceTranscriptWrap'),
                transcriptBox: document.getElementById('sfbcStaffVoiceTranscript'),
                errorBanner: document.getElementById('sfbcStaffVoiceError'),
                errorMsg: document.getElementById('sfbcStaffVoiceErrorMsg'),
                confirmBox: document.getElementById('sfbcStaffVoiceConfirm'),
                confirmText: document.getElementById('sfbcStaffVoiceConfirmText'),
                confirmYes: document.getElementById('sfbcStaffVoiceConfirmYes'),
                confirmNo: document.getElementById('sfbcStaffVoiceConfirmNo'),
                helpBox: document.getElementById('sfbcStaffVoiceHelp'),
                helpBtn: document.getElementById('sfbcStaffVoiceHelpBtn'),
                langSelect: document.getElementById('sfbcStaffVoiceLangSelect'),
                textBtn: document.getElementById('sfbcStaffVoiceTextBtn'),
                speakerBtn: document.getElementById('sfbcStaffVoiceSpeakerBtn'),
                typeInput: document.getElementById('sfbcStaffVoiceTypeInput'),
                typeSendBtn: document.getElementById('sfbcStaffVoiceTypeSendBtn'),
                startBtn: document.getElementById('sfbcStaffVoiceStartBtn'),
                muteBtn: document.getElementById('sfbcStaffVoiceMuteBtn'),
                endBtn: document.getElementById('sfbcStaffVoiceEndBtn'),
            };

            if (window.SfbcVoiceOrb && this.els.orbCanvas) {
                this.orb = new window.SfbcVoiceOrb(this.els.orbCanvas, this.els.waveBars);
            }

            try {
                const savedLang = sessionStorage.getItem(STORAGE_LANG);
                if (savedLang !== null && this.els.langSelect) {
                    this.els.langSelect.value = savedLang;
                    this.selectedLanguage = this.els.langSelect.value;
                }
            } catch {}

            this._bindEvents();
            this._updateControls();

            // Only restore panel UI if the previous voice session was opened inside the full chat panel
            try {
                const rawResume = sessionStorage.getItem(STORAGE_RESUME);
                if (rawResume) {
                    sessionStorage.removeItem(STORAGE_RESUME);
                    const info = JSON.parse(rawResume);
                    if (info && info.mode === 'panel' && info.ts && (Date.now() - Number(info.ts)) < 12000) {
                        this.openPanel(false);
                        this._setState('idle', 'Arrived! Tap orb to keep talking', 'Tap the orb to resume voice');
                    }
                }
            } catch {}
        }

        _buildCompactPill() {
            if (this.pill || typeof document === 'undefined') return;
            const el = document.createElement('div');
            el.id = 'sfbcStaffVoicePill';
            el.className = 'sf-sv-pill';
            el.setAttribute('role', 'status');
            el.setAttribute('aria-live', 'polite');
            el.setAttribute('data-voice-state', 'idle');
            el.hidden = true;
            el.innerHTML = `
                <div class="sf-sv-pill-main">
                    <button type="button" class="sf-sv-pill-orb" id="sfbcSvPillOrb" title="Tap to interrupt or send" aria-label="Voice status">
                        <span class="sf-sv-pill-dot" aria-hidden="true"></span>
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>
                    </button>
                    <div class="sf-sv-pill-copy">
                        <span class="sf-sv-pill-status" id="sfbcSvPillStatus">Ready</span>
                        <span class="sf-sv-pill-caption" id="sfbcSvPillCaption">Speak a dashboard command…</span>
                    </div>
                    <div class="sf-sv-pill-actions">
                        <button type="button" class="sf-sv-pill-btn" id="sfbcSvPillMute" aria-pressed="false" aria-label="Mute microphone" title="Mute / Unmute mic">
                            <svg class="sf-sv-mic-on" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                            <svg class="sf-sv-mic-off" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="2" y1="2" x2="22" y2="22"/><path d="M18.89 13.23A7.12 7.12 0 0 0 19 12v-2"/><path d="M5 10v2a7 7 0 0 0 12 5"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                        </button>
                        <button type="button" class="sf-sv-pill-btn is-stop" id="sfbcSvPillClose" aria-label="Stop voice" title="Stop voice (Esc)">&times;</button>
                    </div>
                </div>
                <div class="sf-sv-pill-confirm" id="sfbcSvPillConfirm" hidden>
                    <span class="sf-sv-pill-confirm-text" id="sfbcSvPillConfirmText"></span>
                    <div class="sf-sv-pill-confirm-btns">
                        <button type="button" class="sf-sv-confirm-no" id="sfbcSvPillConfirmNo">Cancel</button>
                        <button type="button" class="sf-sv-confirm-yes" id="sfbcSvPillConfirmYes">Confirm</button>
                    </div>
                </div>
            `;
            document.body.appendChild(el);
            this.pill = el;
            this.pillEls = {
                orb: el.querySelector('#sfbcSvPillOrb'),
                status: el.querySelector('#sfbcSvPillStatus'),
                caption: el.querySelector('#sfbcSvPillCaption'),
                mute: el.querySelector('#sfbcSvPillMute'),
                close: el.querySelector('#sfbcSvPillClose'),
                confirmBox: el.querySelector('#sfbcSvPillConfirm'),
                confirmText: el.querySelector('#sfbcSvPillConfirmText'),
                confirmYes: el.querySelector('#sfbcSvPillConfirmYes'),
                confirmNo: el.querySelector('#sfbcSvPillConfirmNo'),
            };

            this.pillEls.orb.addEventListener('click', () => {
                if (!this.isConnected && this.state !== 'connecting') {
                    this.startConversation();
                } else if (this.state === 'speaking') {
                    this.interruptPlayback(true);
                } else if (this.isMicMuted) {
                    this.toggleMicMute(false);
                } else if (this.state === 'listening') {
                    this._flushSpeechTurnToModel(true);
                }
            });
            this.pillEls.mute.addEventListener('click', () => this.toggleMicMute());
            this.pillEls.close.addEventListener('click', () => this.stopCompactVoice());
            this.pillEls.confirmYes.addEventListener('click', () => this._executeConfirmedAction());
            this.pillEls.confirmNo.addEventListener('click', () => {
                this._clearConfirmation();
                if (this.pillEls.caption) this.pillEls.caption.textContent = 'Action cancelled.';
            });
        }

        isSupported() {
            return typeof window !== 'undefined'
                && Boolean(window.WebSocket)
                && Boolean(navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function');
        }

        _bindEvents() {
            document.addEventListener('pointerdown', () => {
                if (this.playbackCtx && this.playbackCtx.state === 'suspended') {
                    this.playbackCtx.resume().then(() => {
                        if (this.playbackCtx && this.playbackCtx.state === 'running') {
                            this._hideError();
                        }
                    }).catch(() => {});
                }
            }, { passive: true });

            document.addEventListener('keydown', (e) => {
                if (e.altKey && !e.ctrlKey && !e.metaKey && e.key.toLowerCase() === 'v') {
                    e.preventDefault();
                    this.toggleCompactVoice();
                    return;
                }
                if (e.key === 'Escape') {
                    if (this.isOpen) {
                        this.closePanel(true);
                    } else if (this.pill && !this.pill.hidden) {
                        this.stopCompactVoice();
                    }
                }
            });

            window.addEventListener('resize', () => {
                if (this.isOpen && this.orb) this.orb.resize();
            });

            window.addEventListener('pagehide', () => {
                this._cleanupSession(true);
            });

            if (this.els.orbBtn) {
                this.els.orbBtn.addEventListener('click', () => {
                    if (!this.isConnected && this.state !== 'connecting') {
                        this.startConversation();
                    } else if (this.state === 'speaking') {
                        this.interruptPlayback(true);
                    } else if (this.isMicMuted) {
                        this.toggleMicMute(false);
                    } else if (this.state === 'listening') {
                        this._flushSpeechTurnToModel(true);
                    }
                });
            }

            if (this.els.startBtn) {
                this.els.startBtn.addEventListener('click', () => this.startConversation());
            }

            if (this.els.muteBtn) {
                this.els.muteBtn.addEventListener('click', () => this.toggleMicMute());
            }

            if (this.els.endBtn) {
                this.els.endBtn.addEventListener('click', () => {
                    if (this.isConnected || this.state === 'connecting') {
                        this.endConversation();
                    } else {
                        this.closePanel(true);
                    }
                });
            }

            if (this.els.textBtn) {
                this.els.textBtn.addEventListener('click', () => this.closePanel(true));
            }

            if (this.els.helpBtn) {
                this.els.helpBtn.addEventListener('click', () => {
                    if (this.els.helpBox) this.els.helpBox.hidden = !this.els.helpBox.hidden;
                });
            }

            if (this.els.speakerBtn) {
                this.els.speakerBtn.addEventListener('click', () => {
                    this.isSpeakerMuted = !this.isSpeakerMuted;
                    this._applySpeakerGain();
                    this._updateControls();
                });
            }

            if (this.els.langSelect) {
                this.els.langSelect.addEventListener('change', () => {
                    this.selectedLanguage = this.els.langSelect.value || '';
                    try { sessionStorage.setItem(STORAGE_LANG, this.selectedLanguage); } catch {}
                    if (this.isConnected) {
                        this._cleanupSession(false);
                        this.startConversation(false);
                    }
                });
            }

            if (this.els.typeInput) {
                const syncSend = () => {
                    if (this.els.typeSendBtn) {
                        this.els.typeSendBtn.hidden = !this.els.typeInput.value.trim();
                    }
                };
                this.els.typeInput.addEventListener('input', syncSend);
                this.els.typeInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' && !e.shiftKey) {
                        e.preventDefault();
                        this.sendTypedMessage();
                    }
                });
            }

            if (this.els.typeSendBtn) {
                this.els.typeSendBtn.addEventListener('click', () => this.sendTypedMessage());
            }

            if (this.els.confirmYes) {
                this.els.confirmYes.addEventListener('click', () => this._executeConfirmedAction());
            }

            if (this.els.confirmNo) {
                this.els.confirmNo.addEventListener('click', () => {
                    this._clearConfirmation();
                    this._appendSystemNotice('Action cancelled.');
                });
            }
        }

        toggleCompactVoice() {
            if (this.isConnected || this.state === 'connecting') {
                this.stopCompactVoice();
                return;
            }
            this.mode = 'compact';
            this.isOpen = false;
            if (this.panel) this.panel.hidden = true;
            if (this.orb) this.orb.stop();
            this._buildCompactPill();
            if (this.pill) this.pill.hidden = false;
            this._hideError();
            this.startConversation();
        }

        stopCompactVoice() {
            this._finalizeUserTranscript();
            this._finalizeModelTranscript();
            this._updateLiveCaption('');
            this._clearConfirmation();
            this._cleanupSession(true);
            if (this.pill) this.pill.hidden = true;
            this._setState('idle', 'Ready', 'Speak a dashboard command…');
        }

        toggleFromTrigger() {
            this.toggleCompactVoice();
        }

        openPanel(autoStart) {
            if (!this.panel) return;
            this.mode = 'panel';
            if (this.pill) this.pill.hidden = true;
            if (typeof window.sfbcStaffAiToggleBox === 'function') {
                window.sfbcStaffAiToggleBox(true);
            } else {
                const box = document.getElementById('sfbcStaffAiBox');
                if (box) {
                    box.style.setProperty('display', 'flex', 'important');
                    box.classList.add('sfbc-staff-open');
                }
            }
            this.isOpen = true;
            this.panel.hidden = false;
            this._hideError();
            if (this.orb) {
                this.orb.resize();
                this.orb.start();
            }
            if (autoStart && !this.isConnected && this.state !== 'connecting') {
                this.startConversation();
            }
        }

        closePanel(stopSession) {
            if (stopSession) {
                this._cleanupSession(true);
            }
            this.isOpen = false;
            if (this.panel) this.panel.hidden = true;
            if (this.orb) this.orb.stop();
            this._clearConfirmation();
            this._syncTriggerVisuals(false);
        }

        endConversation() {
            this._finalizeUserTranscript();
            this._finalizeModelTranscript();
            this._updateLiveCaption('');
            this._cleanupSession(true);
            this._setState('idle', 'Voice ended', 'Tap the orb to talk again, or tap × for Text Mode');
        }

        async startConversation(isResume) {
            if (!this.panel && !this.pill) return;
            this._hideError();
            this._clearPendingNavigation();

            if (!this.isSupported()) {
                this._setState('error', 'Microphone unavailable', 'Requires HTTPS or localhost in a modern browser.');
                this._showError('Microphone access requires HTTPS or localhost in a modern browser.');
                return;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Preparing microphone...');

            try {
                await this._ensureAudioPipelines();
            } catch (err) {
                this._handleMicError(err);
                return;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Authorizing Gemini Live voice...');

            let sessionData;
            try {
                sessionData = await this._requestEphemeralSession(isResume ? this.resumptionHandle : null);
            } catch (err) {
                this._cleanupAudioOnly();
                this._setState('error', 'Connection failed', 'Could not reach Staff Voice API.');
                this._showError((err && err.message) || 'Could not start Staff Voice right now.');
                return;
            }

            if (!sessionData || !sessionData.success || !sessionData.token) {
                this._cleanupAudioOnly();
                this._setState('error', 'Voice service unavailable', 'Switch to Text Mode or retry.');
                this._showError((sessionData && sessionData.error) || 'Staff Voice could not initialize.');
                return;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Opening live Gemini audio stream...');

            const wsUrl = `${sessionData.ws_url}?access_token=${encodeURIComponent(sessionData.token)}`;
            this.intentionalClose = false;
            this.isSetupComplete = false;
            this.pausedDueToMuteTimeout = false;
            this._clearSetupTimeout();

            this.setupTimeoutTimer = setTimeout(() => {
                if (!this.isSetupComplete && this.state === 'connecting') {
                    this._cleanupSession(false);
                    this._setState('error', 'Connection timed out', 'Could not connect to Gemini Live');
                    this._showError('Voice connection timed out. Check your internet connection and tap the orb to retry.');
                }
            }, 14000);

            try {
                this.ws = new WebSocket(wsUrl);
                this.ws.binaryType = 'arraybuffer';
            } catch {
                this._clearSetupTimeout();
                this._cleanupAudioOnly();
                this._setState('error', 'WebSocket blocked', 'Browser could not open live voice connection.');
                this._showError('Could not open real-time WebSocket connection.');
                return;
            }

            this.ws.onopen = () => {
                this.isConnected = true;
                this._sendWsJson({
                    setup: {
                        model: sessionData.model || 'models/gemini-4-live',
                    },
                });
            };

            this.ws.onmessage = (event) => {
                try {
                    let text;
                    if (typeof event.data === 'string') {
                        text = event.data;
                    } else if (event.data instanceof ArrayBuffer) {
                        text = new TextDecoder('utf-8').decode(event.data);
                    } else {
                        return;
                    }
                    const payload = JSON.parse(text);
                    this._handleServerMessage(payload);
                } catch {}
            };

            this.ws.onerror = () => {
                this._clearSetupTimeout();
                if (!this.intentionalClose) {
                    this._setState('error', 'Connection interrupted', 'Network error on live voice stream.');
                }
            };

            this.ws.onclose = (closeEvent) => {
                this._clearSetupTimeout();
                const code = closeEvent ? closeEvent.code : 1000;
                const wasIntentional = this.intentionalClose;
                const wasMutedPause = this.pausedDueToMuteTimeout;
                this.isConnected = false;
                this.isSetupComplete = false;
                this.ws = null;
                this._syncTriggerVisuals(false);

                if (wasIntentional || wasMutedPause) return;

                if (code === 1008) {
                    this._cleanupAudioOnly();
                    this._setState('idle', 'Paused due to inactivity', 'Tap the orb to resume talking');
                    this._appendSystemNotice('Voice paused after inactivity. Tap the orb to continue.');
                    return;
                }

                if (this.resumptionHandle && this.isOpen && code !== 1000) {
                    this._appendSystemNotice('Reconnecting live voice...');
                    this.startConversation(true);
                    return;
                }

                this._cleanupAudioOnly();
                this._setState('idle', 'Disconnected', 'Tap the orb to reconnect');
                if (code !== 1000) {
                    this._showError('Voice connection closed (code ' + code + '). Tap the orb to reconnect.');
                }
            };
        }

        async _requestEphemeralSession(resumptionHandle) {
            const cfg = window.SFBC_STAFF_AI_CONFIG || {};
            const csrf = cfg.csrfToken || '';
            const currentPage = (document.title || window.location.pathname || '').slice(0, 100);
            const res = await fetch(resolveStaffVoiceApiUrl(), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf,
                },
                body: JSON.stringify({
                    action: 'start_session',
                    csrf_token: csrf,
                    language: this.selectedLanguage || '',
                    resumption_handle: resumptionHandle || null,
                    current_page: currentPage,
                }),
            });
            let data = null;
            try { data = await res.json(); } catch {}
            if (!res.ok) {
                throw new Error((data && data.error) || ('HTTP ' + res.status));
            }
            return data;
        }

        _handleServerMessage(msg) {
            if (msg.setupComplete !== undefined) {
                this._clearSetupTimeout();
                this.isSetupComplete = true;
                this._resetVadState();
                this.isMicMuted = false;
                this._setWorkletMuted(false);
                this._startAudioMeterLoop();
                this._syncTriggerVisuals(true);
                this._setState(
                    'listening',
                    'Listening...',
                    this.selectedLanguage
                        ? 'Speaking in ' + this.selectedLanguage + ' · Say a command or question'
                        : 'Talk naturally in English, Tagalog, or Bisaya'
                );
                return;
            }

            if (msg.sessionResumptionUpdate && msg.sessionResumptionUpdate.newHandle) {
                this.resumptionHandle = String(msg.sessionResumptionUpdate.newHandle);
            }

            if (msg.goAway && this.resumptionHandle) {
                this._appendSystemNotice('Refreshing voice connection seamlessly...');
                this._cleanupWebSocketOnly();
                this.startConversation(true);
                return;
            }

            if (msg.toolCallCancellation && Array.isArray(msg.toolCallCancellation.ids)) {
                msg.toolCallCancellation.ids.forEach((id) => {
                    this.cancelledToolIds.add(String(id));
                    this.pendingToolIds.delete(String(id));
                });
            }

            if (msg.toolCall && Array.isArray(msg.toolCall.functionCalls)) {
                this._clearVadResponseTimeout();
                this.vadAwaitingResponse = false;
                this._handleToolCalls(msg.toolCall.functionCalls);
            }

            if (msg.serverContent) {
                const sc = msg.serverContent;

                if (sc.interrupted === true) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this.interruptPlayback(false);
                    this._finalizeModelTranscript();
                    if (!this.isMicMuted) {
                        this._setState('listening', 'Listening...', 'Interrupted — go ahead, I am listening');
                    }
                }

                if (sc.interimInputTranscription && sc.interimInputTranscription.text) {
                    const interimText = String(sc.interimInputTranscription.text).trim();
                    this._updateLiveCaption('You: ' + sc.interimInputTranscription.text);
                    if (interimText && this.state === 'listening' && !this.vadAwaitingResponse) {
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = Math.max(this.vadSpeechMs, 300);
                        this.vadSilenceMs = 0;
                        if (this.els.statusText) this.els.statusText.textContent = 'Hearing you...';
                        if (this.pillEls.status) this.pillEls.status.textContent = 'Hearing you...';
                    }
                }

                if (sc.inputTranscription && sc.inputTranscription.text) {
                    const chunk = String(sc.inputTranscription.text).trim();
                    this._appendUserTranscriptChunk(sc.inputTranscription.text);
                    if (chunk && this.state === 'listening' && !this.vadAwaitingResponse) {
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = Math.max(this.vadSpeechMs, 300);
                        this.vadSilenceMs = 0;
                        if (this.els.statusText) this.els.statusText.textContent = 'Hearing you...';
                        if (this.pillEls.status) this.pillEls.status.textContent = 'Hearing you...';
                    }
                }

                if (sc.outputTranscription && sc.outputTranscription.text) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    this._appendModelTranscriptChunk(sc.outputTranscription.text);
                }

                if (sc.modelTurn && Array.isArray(sc.modelTurn.parts)) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    for (const part of sc.modelTurn.parts) {
                        if (part.inlineData && part.inlineData.data) {
                            const mime = String(part.inlineData.mimeType || '');
                            if (mime === '' || mime.indexOf('audio/pcm') === 0) {
                                this._enqueuePcm24kAudio(part.inlineData.data);
                            }
                        }
                    }
                }

                if (sc.turnComplete === true || sc.interactionStatus === 'IDLE') {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    this._finalizeModelTranscript();
                    if (this.useHtmlAudioFallback) {
                        if (!this.activeHtmlAudio && this.pendingTurnPcmChunks.length > 0) {
                            this._playPendingChunksViaHtmlAudio();
                        } else if (!this.activeHtmlAudio) {
                            this._onPlaybackDrained();
                        }
                    } else if (this.playbackWorklet && this.playbackWorklet.port) {
                        try { this.playbackWorklet.port.postMessage({ type: 'flush' }); } catch {}
                    } else {
                        this._scheduleReturnToListeningAfterPlayback();
                    }
                }
            }
        }

        async _handleToolCalls(functionCalls) {
            if (!functionCalls.length) return;
            this._setState('processing', 'Working on it...', 'Executing dashboard action');

            const responses = [];
            for (const call of functionCalls) {
                const callId = String(call.id || '');
                const name = String(call.name || '');
                const args = (call.args && typeof call.args === 'object') ? call.args : {};

                if (callId) this.pendingToolIds.add(callId);

                try {
                    const result = await this._dispatchDashboardTool(name, args);
                    if (callId && this.cancelledToolIds.has(callId)) {
                        this.cancelledToolIds.delete(callId);
                        continue;
                    }
                    responses.push({
                        id: callId,
                        name: name,
                        response: { result: result },
                    });
                } catch (err) {
                    if (callId && this.cancelledToolIds.has(callId)) {
                        this.cancelledToolIds.delete(callId);
                        continue;
                    }
                    responses.push({
                        id: callId,
                        name: name,
                        response: { error: (err && err.message) || 'Action failed.' },
                    });
                } finally {
                    if (callId) this.pendingToolIds.delete(callId);
                }
            }

            if (responses.length > 0 && this.ws && this.ws.readyState === WebSocket.OPEN) {
                this._sendWsJson({
                    toolResponse: { functionResponses: responses },
                });
            }
        }

        async _dispatchDashboardTool(name, args) {
            const isAdmin = getIsAdmin();

            if (name === 'navigate_dashboard') {
                const resolved = resolveDestinationUrl(args.destination, isAdmin);
                if (!resolved.ok) {
                    this._appendSystemNotice(resolved.error || 'Restricted destination.');
                    return resolved;
                }
                this._appendSystemNotice('Opening ' + resolved.label + '…');
                this._queueSmoothNavigation(resolved.url);
                return { ok: true, destination: args.destination, label: resolved.label, status: 'Navigating now.' };
            }

            if (name === 'search_dashboard') {
                const input = findActiveSearchInput();
                if (!input) {
                    return { ok: false, message: 'No search box is visible on this page.' };
                }
                if (args.clear === true || !String(args.query || '').trim()) {
                    input.value = '';
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    this._appendSystemNotice('Cleared search filter.');
                    return { ok: true, message: 'Search cleared.' };
                }
                const q = String(args.query).trim();
                input.focus();
                input.value = q;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                this._appendSystemNotice('Searched: "' + q + '"');
                return { ok: true, query: q, message: 'Filtered search by ' + q + '.' };
            }

            if (name === 'filter_dashboard') {
                if (args.report_preset) {
                    const btn = document.querySelector(`.filter-preset-btn[data-range-preset="${args.report_preset}"]`);
                    if (btn) {
                        btn.click();
                        this._appendSystemNotice('Report range: ' + args.report_preset);
                        return { ok: true, preset: args.report_preset, message: 'Updated report date range.' };
                    }
                    return { ok: false, message: 'Open the Reports page first to change date presets.' };
                }
                if (args.filter_value) {
                    const ok = applyPageFilter(String(args.filter_value).toLowerCase());
                    if (ok) {
                        this._appendSystemNotice('Filtered by: ' + args.filter_value);
                        return { ok: true, filter: args.filter_value, message: 'Applied ' + args.filter_value + ' filter.' };
                    }
                    return { ok: false, message: 'No "' + args.filter_value + '" filter control is on this page.' };
                }
                return { ok: false, message: 'No filter value or report preset provided.' };
            }

            if (name === 'control_dashboard_ui') {
                const res = executeUiAction(String(args.action || ''));
                if (res.ok && res.message) {
                    this._appendSystemNotice(res.message);
                }
                return res;
            }

            if (name === 'request_sensitive_action') {
                const action = String(args.action || '');
                if (action !== 'mark_all_read' && action !== 'logout') {
                    return { ok: false, message: 'Unknown sensitive action.' };
                }
                const prompt = action === 'logout'
                    ? 'Log out of your account?'
                    : 'Mark all notifications as read?';
                this._requestConfirmation(action, prompt);
                return { ok: true, awaiting_confirmation: true, prompt: prompt };
            }

            if (name === 'query_staff_operations') {
                const question = String(args.question || '').trim();
                if (!question) return { ok: false, message: 'Empty operational question.' };
                const cfg = window.SFBC_STAFF_AI_CONFIG || {};
                const csrf = cfg.csrfToken || '';
                const res = await fetch(resolveStaffVoiceApiUrl(), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrf,
                    },
                    body: JSON.stringify({
                        action: 'query_operations',
                        csrf_token: csrf,
                        question: question,
                    }),
                });
                const data = await res.json();
                return {
                    ok: Boolean(data && data.success),
                    answer: sanitizeForSpeech((data && data.reply) || 'No operational data found.'),
                    raw_answer: (data && data.reply) || '',
                };
            }

            return { ok: false, message: 'Unknown tool: ' + name };
        }

        _queueSmoothNavigation(url) {
            this._clearPendingNavigation();
            this.pendingNavUrl = url;
            try {
                sessionStorage.setItem(STORAGE_RESUME, JSON.stringify({
                    ts: Date.now(),
                    lang: this.selectedLanguage || '',
                    mode: this.mode || 'compact',
                }));
            } catch {}
            // Navigate as soon as Gemini finishes speaking its brief confirmation, or within 2.4s max
            this.pendingNavTimer = setTimeout(() => {
                this._commitPendingNavigation();
            }, 2400);
        }

        _commitPendingNavigation() {
            if (!this.pendingNavUrl) return;
            const target = this.pendingNavUrl;
            this._clearPendingNavigation();
            this._cleanupSession(true);
            window.location.href = target;
        }

        _clearPendingNavigation() {
            this.pendingNavUrl = null;
            if (this.pendingNavTimer) {
                clearTimeout(this.pendingNavTimer);
                this.pendingNavTimer = null;
            }
        }

        _requestConfirmation(action, prompt) {
            this._clearConfirmation();
            this.pendingConfirmAction = action;
            if (this.els.confirmText) this.els.confirmText.textContent = prompt;
            if (this.els.confirmBox) this.els.confirmBox.hidden = false;
            if (this.pillEls.confirmText) this.pillEls.confirmText.textContent = prompt;
            if (this.pillEls.confirmBox) this.pillEls.confirmBox.hidden = false;
            this.confirmTimer = setTimeout(() => {
                this._clearConfirmation();
                this._appendSystemNotice('Confirmation timed out.');
            }, 12000);
        }

        _clearConfirmation() {
            this.pendingConfirmAction = null;
            if (this.confirmTimer) {
                clearTimeout(this.confirmTimer);
                this.confirmTimer = null;
            }
            if (this.els.confirmBox) this.els.confirmBox.hidden = true;
            if (this.pillEls.confirmBox) this.pillEls.confirmBox.hidden = true;
        }

        _executeConfirmedAction() {
            const action = this.pendingConfirmAction;
            this._clearConfirmation();
            if (action === 'mark_all_read') {
                if (typeof window.markAllNotifsRead === 'function') {
                    window.markAllNotifsRead({ stopPropagation: function () {} });
                    this._appendSystemNotice('Marked all notifications as read.');
                } else {
                    const form = document.querySelector('form input[name="action"][value="mark_all_read"]')?.closest('form');
                    if (form) form.submit();
                }
                return;
            }
            if (action === 'logout') {
                this._cleanupSession(true);
                window.location.href = 'logout';
            }
        }

        sendTypedMessage() {
            if (!this.els.typeInput) return;
            const text = String(this.els.typeInput.value || '').trim();
            if (!text) return;
            this.els.typeInput.value = '';
            if (this.els.typeSendBtn) this.els.typeSendBtn.hidden = true;

            if (this.isConnected && this.isSetupComplete && this.ws && this.ws.readyState === WebSocket.OPEN) {
                this._appendUserBubbleImmediate(text);
                this._sendWsJson({
                    clientContent: {
                        turns: [{ role: 'user', parts: [{ text: text }] }],
                        turnComplete: true,
                    },
                });
                this._setState('processing', 'Thinking...', 'Processing your request');
            } else {
                // Offline instant fallback for typed commands
                const cmd = parseVoiceCommand(text, { isAdmin: getIsAdmin() });
                this._appendUserBubbleImmediate(text);
                if (cmd.type === 'navigate') {
                    this._appendSystemNotice(cmd.reply);
                    window.location.href = cmd.url;
                } else if (cmd.type === 'ui') {
                    const res = executeUiAction(cmd.action);
                    this._appendSystemNotice(res.message || cmd.reply);
                } else if (cmd.type === 'search') {
                    const input = findActiveSearchInput();
                    if (input) {
                        input.value = cmd.query;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                        this._appendSystemNotice('Searched: "' + cmd.query + '"');
                    }
                } else if (cmd.type === 'filter') {
                    applyPageFilter(cmd.value);
                    this._appendSystemNotice(cmd.reply);
                } else if (cmd.type === 'assistant_query' && typeof window.sfbcStaffAsk === 'function') {
                    this.closePanel(false);
                    window.sfbcStaffAsk(cmd.query, { openBox: true });
                }
            }
        }

        // ─── Web Audio Capture & 24kHz Gapless Playback Pipeline ─────────────
        _primePlaybackContextSync() {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            if (!this.playbackCtx || this.playbackCtx.state === 'closed') {
                try {
                    // Use the hardware's native sample rate (voice-playback-worklet.js and
                    // AudioBufferSourceNode both resample 24kHz PCM cleanly). Forcing 24000 Hz
                    // on Windows WASAPI/Bluetooth devices while mic capture is active can produce silence.
                    this.playbackCtx = new AudioCtx({ latencyHint: 'playback' });
                } catch {
                    this.playbackCtx = new AudioCtx();
                }
            }
            if (this.playbackCtx.state === 'suspended') {
                this.playbackCtx.resume().catch(() => {});
            }
        }

        async _ensureAudioPipelines() {
            const cfg = window.SFBC_STAFF_AI_CONFIG || {};
            const workletUrl = cfg.voiceWorkletUrl || 'assets/js/components/voice-audio-worklet.js';

            if (!this.mediaStream) {
                this.mediaStream = await navigator.mediaDevices.getUserMedia({
                    audio: {
                        echoCancellation: true,
                        noiseSuppression: true,
                        autoGainControl: true,
                        channelCount: 1,
                    },
                    video: false,
                });
            }

            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!this.captureCtx || this.captureCtx.state === 'closed') {
                this.captureCtx = new AudioCtx();
            }
            if (this.captureCtx.state === 'suspended') {
                await this.captureCtx.resume();
            }

            this.captureSource = this.captureCtx.createMediaStreamSource(this.mediaStream);
            this.captureAnalyser = this.captureCtx.createAnalyser();
            this.captureAnalyser.fftSize = 256;
            this.captureAnalyser.smoothingTimeConstant = 0.72;
            this.captureSource.connect(this.captureAnalyser);

            this.captureSilentGain = this.captureCtx.createGain();
            this.captureSilentGain.gain.value = 0;
            this.captureSilentGain.connect(this.captureCtx.destination);

            let workletLoaded = false;
            if (this.captureCtx.audioWorklet && typeof this.captureCtx.audioWorklet.addModule === 'function') {
                try {
                    await this.captureCtx.audioWorklet.addModule(workletUrl);
                    this.captureWorklet = new AudioWorkletNode(this.captureCtx, 'sfbc-pcm-capture-processor', {
                        processorOptions: {
                            targetSampleRate: 16000,
                            chunkSamples: 1600,
                        },
                    });
                    this.captureWorklet.port.onmessage = (e) => {
                        const data = e.data || {};
                        if (data.type === 'pcm' && data.pcmBuffer) {
                            this._sendMicPcmChunk(data.pcmBuffer, Number(data.rms) || 0);
                        }
                    };
                    this.captureAnalyser.connect(this.captureWorklet);
                    this.captureWorklet.connect(this.captureSilentGain);
                    workletLoaded = true;
                } catch {
                    workletLoaded = false;
                }
            }

            if (!workletLoaded) {
                const ratio = this.captureCtx.sampleRate / 16000;
                this.captureScriptNode = this.captureCtx.createScriptProcessor(4096, 1, 1);
                this.captureScriptNode.onaudioprocess = (ev) => {
                    if (this.isMicMuted || !this.isSetupComplete) return;
                    const input = ev.inputBuffer.getChannelData(0);
                    const outLen = Math.floor(input.length / ratio);
                    const pcm = new Int16Array(outLen);
                    let sumSq = 0;
                    for (let i = 0; i < outLen; i++) {
                        const s = input[Math.min(input.length - 1, Math.floor(i * ratio))] || 0;
                        sumSq += s * s;
                        const c = s < -1 ? -1 : (s > 1 ? 1 : s);
                        pcm[i] = c < 0 ? c * 0x8000 : c * 0x7FFF;
                    }
                    const rms = outLen > 0 ? Math.min(1, Math.sqrt(sumSq / outLen) * 3.2) : 0;
                    this._sendMicPcmChunk(pcm.buffer, rms);
                };
                this.captureAnalyser.connect(this.captureScriptNode);
                this.captureScriptNode.connect(this.captureSilentGain);
            }

            // Share the single active AudioContext created AFTER getUserMedia() for both capture
            // and playback. On Windows WASAPI / Bluetooth headsets, opening a second AudioContext
            // (or opening one before getUserMedia switches the audio profile) frequently results in
            // silent output even while state === 'running'.
            this.playbackCtx = this.captureCtx;
            this.playbackGain = null;
            this.playbackTone = null;
            this.playbackAnalyser = null;
            this.useHtmlAudioFallback = false;
            this._ensurePlaybackGraph();
        }

        _ensurePlaybackGraph() {
            if (!this.playbackCtx || this.playbackGain) return;
            this.playbackGain = this.playbackCtx.createGain();
            this.playbackGain.gain.value = this.isSpeakerMuted ? 0 : 0.94;
            this.playbackAnalyser = this.playbackCtx.createAnalyser();
            this.playbackAnalyser.fftSize = 256;
            this.playbackAnalyser.smoothingTimeConstant = 0.68;

            // Subtle upper-midrange warmth EQ
            this.playbackTone = this.playbackCtx.createBiquadFilter();
            this.playbackTone.type = 'peaking';
            this.playbackTone.frequency.value = 2100;
            this.playbackTone.Q.value = 1.4;
            this.playbackTone.gain.value = -2;
            this.playbackGain.connect(this.playbackTone);
            this.playbackTone.connect(this.playbackAnalyser);
            this.playbackAnalyser.connect(this.playbackCtx.destination);
            this._applySpeakerGain();
        }

        _sendMicPcmChunk(arrayBuffer, rms) {
            if (!this.isConnected || !this.isSetupComplete || this.isMicMuted) return;
            if (!this.ws || this.ws.readyState !== WebSocket.OPEN) return;

            const level = Number(rms) || 0;
            const speechStartThresh = Math.max(0.025, this.vadNoiseFloor * 2.0 + 0.012);
            const speechHoldThresh = Math.max(0.016, this.vadNoiseFloor * 1.4 + 0.008);

            if (this.vadAwaitingResponse) {
                if (level > speechStartThresh * 1.35) {
                    this.vadSpeechFrames += 1;
                    if (this.vadSpeechFrames >= 2) {
                        this._clearVadResponseTimeout();
                        this.vadAwaitingResponse = false;
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = 200;
                        this.vadSilenceMs = 0;
                        this.vadPeakLevel = level;
                        this.vadMinDuringSpeech = level;
                        this._setState('listening', 'Hearing you...', 'Pause when done, or tap the orb');
                    } else {
                        return;
                    }
                } else {
                    this.vadSpeechFrames = 0;
                    return;
                }
            }

            // Smart Echo Gate while AI speaks (prevents laptop speaker self-interruption)
            if (this.state === 'speaking' || this.activeAudioSources.size > 0) {
                const bargeInThresh = Math.max(0.15, this.vadNoiseFloor * 3.0 + 0.065);
                if (level > bargeInThresh) {
                    this.bargeInFrames += 1;
                    if (this.bargeInFrames < 2) return;
                } else {
                    this.bargeInFrames = 0;
                    return;
                }
            } else {
                this.bargeInFrames = 0;
            }

            const base64 = arrayBufferToBase64(arrayBuffer);
            this._sendWsJson({
                realtimeInput: {
                    audio: {
                        mimeType: 'audio/pcm;rate=16000',
                        data: base64,
                    },
                },
            });

            if (this.state === 'listening') {
                if (!this.vadUserSpeaking) {
                    if (level > speechStartThresh) {
                        this.vadSpeechFrames += 1;
                        if (this.vadSpeechFrames >= 2) {
                            this.vadUserSpeaking = true;
                            this.vadSpeechMs = 200;
                            this.vadSilenceMs = 0;
                            this.vadPeakLevel = level;
                            this.vadMinDuringSpeech = level;
                            if (this.els.statusText) this.els.statusText.textContent = 'Hearing you...';
                        if (this.pillEls.status) this.pillEls.status.textContent = 'Hearing you...';
                            if (this.els.statusSubtext) this.els.statusSubtext.textContent = 'Pause when done, or tap the orb to send';
                        }
                    } else {
                        this.vadSpeechFrames = 0;
                        const alpha = level < this.vadNoiseFloor ? 0.22 : 0.08;
                        this.vadNoiseFloor = Math.max(0.006, Math.min(0.22, this.vadNoiseFloor * (1 - alpha) + level * alpha));
                    }
                } else {
                    this.vadPeakLevel = Math.max(this.vadPeakLevel, level);
                    this.vadMinDuringSpeech = Math.min(this.vadMinDuringSpeech, level);
                    const dynamicHoldThresh = Math.max(speechHoldThresh, this.vadPeakLevel * 0.36);

                    if (level > dynamicHoldThresh) {
                        this.vadSpeechMs += 100;
                        this.vadSilenceMs = 0;
                        if (this.vadSpeechMs >= 1600 && this.vadPeakLevel < Math.max(0.14, this.vadMinDuringSpeech * 1.32)) {
                            this.vadNoiseFloor = Math.max(this.vadNoiseFloor, Math.min(0.22, level));
                            this._resetVadUtterance();
                            if (this.els.statusText) this.els.statusText.textContent = 'Listening...';
                        }
                    } else {
                        this.vadSilenceMs += 100;
                        if (this.vadSpeechMs >= 300 && this.vadSilenceMs >= 800) {
                            this._flushSpeechTurnToModel(false);
                        } else if (this.vadSpeechMs < 300 && this.vadSilenceMs >= 400) {
                            this._resetVadUtterance();
                        }
                    }
                }
            }
        }

        _flushSpeechTurnToModel(isManualTap) {
            if (!this.isConnected || !this.isSetupComplete || !this.ws || this.ws.readyState !== WebSocket.OPEN) return;
            this._sendWsJson({ realtimeInput: { audioStreamEnd: true } });
            this._resetVadUtterance();
            this.vadAwaitingResponse = true;
            this._setState('processing', 'Thinking...', isManualTap ? 'Processing what you said...' : 'Preparing response...');

            this._clearVadResponseTimeout();
            this.vadResponseTimeout = setTimeout(() => {
                this.vadResponseTimeout = null;
                if (this.vadAwaitingResponse && this.isConnected && this.pendingToolIds.size === 0 && !this.isWorkletPlaying && this.activeAudioSources.size === 0) {
                    this.vadAwaitingResponse = false;
                    if (!this.isMicMuted) {
                        this._setState('listening', 'Listening...', 'Ready — speak clearly or closer to your mic');
                    }
                }
            }, 7000);
        }

        _enqueuePcm24kAudio(base64Pcm) {
            if (!this.playbackCtx || this.playbackCtx.state === 'closed') {
                this._primePlaybackContextSync();
            }
            if (!this.playbackCtx) return;
            this._ensurePlaybackGraph();
            if (!this.playbackGain) return;

            if (this.playbackCtx.state === 'suspended') {
                this.playbackCtx.resume().catch(() => {});
            }

            const int16 = base64ToInt16Array(base64Pcm);
            if (int16.length === 0) return;

            if (this.playbackEndTimer) {
                clearTimeout(this.playbackEndTimer);
                this.playbackEndTimer = null;
            }

            if (this.state !== 'speaking') {
                this.playbackLoggedThisTurn = false;
                this.pendingTurnPcmChunks = [];
                this._setState('speaking', 'Speaking...', 'Speak up or tap the orb to interrupt');
            }

            // Buffer a copy of this turn's PCM so if Web Audio clock stalls we can seamlessly
            // play it through a standard HTML5 <audio> WAV element.
            this.pendingTurnPcmChunks.push(int16);

            if (!this.playbackLoggedThisTurn) {
                this.playbackLoggedThisTurn = true;
                try {
                    console.info('[SFBC Staff Voice] Playing 24kHz audio', {
                        ctxState: this.playbackCtx.state,
                        sampleRate: this.playbackCtx.sampleRate,
                        currentTime: this.playbackCtx.currentTime,
                        samples: int16.length,
                        muted: this.isSpeakerMuted,
                        sharedCtx: this.playbackCtx === this.captureCtx,
                    });
                } catch {}
                if (this.playbackCtx.state === 'suspended') {
                    this._showError('Browser paused audio output. Tap the orb or anywhere on the panel to enable sound.');
                }

                // Watchdog: if AudioContext.currentTime does not advance within 350ms,
                // automatically switch to HTML5 <audio> WAV playback.
                if (!this.useHtmlAudioFallback && !this.clockWatchdogTimer) {
                    const startClock = this.playbackCtx.currentTime;
                    this.clockWatchdogTimer = setTimeout(() => {
                        this.clockWatchdogTimer = null;
                        if (this.playbackCtx && this.playbackCtx.currentTime <= startClock + 0.005 && this.pendingTurnPcmChunks.length > 0) {
                            this.useHtmlAudioFallback = true;
                            for (const src of this.activeAudioSources) {
                                try { src.stop(); } catch {}
                                try { src.disconnect(); } catch {}
                            }
                            this.activeAudioSources.clear();
                            this._playPendingChunksViaHtmlAudio();
                        }
                    }, 350);
                }
            }

            if (this.useHtmlAudioFallback) {
                return;
            }

            // Use native Web Audio AudioBufferSourceNode directly on the shared post-mic AudioContext
            this._playPcmViaBufferSource(int16);
        }

        _encodePcm24kToWavBlob(chunks) {
            let totalSamples = 0;
            for (const c of chunks) totalSamples += c.length;
            const dataBytes = totalSamples * 2;
            const buf = new ArrayBuffer(44 + dataBytes);
            const view = new DataView(buf);
            const writeStr = (off, s) => { for (let i = 0; i < s.length; i++) view.setUint8(off + i, s.charCodeAt(i)); };
            writeStr(0, 'RIFF');
            view.setUint32(4, 36 + dataBytes, true);
            writeStr(8, 'WAVE');
            writeStr(12, 'fmt ');
            view.setUint32(16, 16, true);
            view.setUint16(20, 1, true); // PCM
            view.setUint16(22, 1, true); // Mono
            view.setUint32(24, 24000, true); // 24kHz
            view.setUint32(28, 24000 * 2, true);
            view.setUint16(32, 2, true);
            view.setUint16(34, 16, true);
            writeStr(36, 'data');
            view.setUint32(40, dataBytes, true);
            const out = new Int16Array(buf, 44, totalSamples);
            let offset = 0;
            for (const c of chunks) {
                out.set(c, offset);
                offset += c.length;
            }
            return new Blob([buf], { type: 'audio/wav' });
        }

        _playPendingChunksViaHtmlAudio() {
            if (!this.pendingTurnPcmChunks.length || this.isSpeakerMuted) return;
            const chunks = this.pendingTurnPcmChunks.slice();
            this.pendingTurnPcmChunks = [];
            this._stopHtmlAudioFallback();
            const blob = this._encodePcm24kToWavBlob(chunks);
            const url = URL.createObjectURL(blob);
            const audio = new Audio(url);
            audio.volume = 0.94;
            this.activeHtmlAudio = audio;
            this.activeHtmlAudioUrl = url;
            audio.onended = () => {
                this._stopHtmlAudioFallback();
                if (this.pendingTurnPcmChunks.length > 0) {
                    this._playPendingChunksViaHtmlAudio();
                } else {
                    this._onPlaybackDrained();
                }
            };
            audio.play().catch(() => {});
        }

        _stopHtmlAudioFallback() {
            if (this.activeHtmlAudio) {
                try { this.activeHtmlAudio.pause(); } catch {}
                this.activeHtmlAudio = null;
            }
            if (this.activeHtmlAudioUrl) {
                try { URL.revokeObjectURL(this.activeHtmlAudioUrl); } catch {}
                this.activeHtmlAudioUrl = null;
            }
        }

        _playPcmViaBufferSource(int16) {
            if (!this.playbackCtx || !this.playbackGain || !int16 || int16.length === 0) return;
            if (this.playbackCtx.state === 'suspended') {
                this.playbackCtx.resume().catch(() => {});
            }
            const float32 = new Float32Array(int16.length);
            for (let i = 0; i < int16.length; i++) {
                float32[i] = int16[i] / 32768;
            }
            const audioBuffer = this.playbackCtx.createBuffer(1, float32.length, 24000);
            audioBuffer.copyToChannel(float32, 0);

            const src = this.playbackCtx.createBufferSource();
            src.buffer = audioBuffer;
            src.connect(this.playbackGain);

            const now = this.playbackCtx.currentTime;
            if (this.nextPlayTime <= now + 0.01) {
                this.nextPlayTime = now + 0.12;
            }
            src.start(this.nextPlayTime);
            this.nextPlayTime += audioBuffer.duration;
            this.activeAudioSources.add(src);

            src.onended = () => {
                this.activeAudioSources.delete(src);
                if (this.activeAudioSources.size === 0 && this.state === 'speaking' && this.isConnected) {
                    this._scheduleReturnToListeningAfterPlayback();
                }
            };
        }

        _onPlaybackDrained() {
            if (this.pendingNavUrl) {
                this._commitPendingNavigation();
                return;
            }
            if (!this.isConnected) return;
            if (this.pendingToolIds.size === 0 && !this.isWorkletPlaying && this.activeAudioSources.size === 0) {
                this._resetVadUtterance();
                this.bargeInFrames = 0;
                if (this.isMicMuted) {
                    this._setState('muted', 'Microphone muted', 'Tap Unmute to speak');
                } else if (this.state === 'speaking' || this.state === 'processing') {
                    this._setState('listening', 'Listening...', 'Say a command or ask about resort operations');
                }
            }
        }

        _scheduleReturnToListeningAfterPlayback() {
            if (this.playbackEndTimer) clearTimeout(this.playbackEndTimer);
            const remainingMs = this.playbackCtx
                ? Math.max(80, Math.round((this.nextPlayTime - this.playbackCtx.currentTime) * 1000) + 120)
                : 150;
            this.playbackEndTimer = setTimeout(() => {
                this.playbackEndTimer = null;
                this._onPlaybackDrained();
            }, remainingMs);
        }

        interruptPlayback(notifyUser) {
            this.isWorkletPlaying = false;
            this.bargeInFrames = 0;
            this.pendingTurnPcmChunks = [];
            if (this.clockWatchdogTimer) {
                clearTimeout(this.clockWatchdogTimer);
                this.clockWatchdogTimer = null;
            }
            this._stopHtmlAudioFallback();
            if (this.playbackWorklet && this.playbackWorklet.port) {
                try { this.playbackWorklet.port.postMessage({ type: 'clear' }); } catch {}
            }
            for (const src of this.activeAudioSources) {
                try { src.stop(); } catch {}
                try { src.disconnect(); } catch {}
            }
            this.activeAudioSources.clear();
            this.nextPlayTime = 0;
            if (this.playbackEndTimer) {
                clearTimeout(this.playbackEndTimer);
                this.playbackEndTimer = null;
            }
            if (notifyUser && this.isConnected) {
                this._setState(
                    this.isMicMuted ? 'muted' : 'listening',
                    this.isMicMuted ? 'Microphone muted' : 'Listening...',
                    this.isMicMuted ? 'Tap Unmute to speak' : 'Go ahead, I am listening'
                );
            }
        }

        toggleMicMute(forceState) {
            const nextMuted = typeof forceState === 'boolean' ? forceState : !this.isMicMuted;
            this.isMicMuted = nextMuted;
            this._setWorkletMuted(nextMuted);

            if (nextMuted) {
                this._clearVadResponseTimeout();
                this.vadAwaitingResponse = false;
                this._resetVadUtterance();
                if (this.ws && this.ws.readyState === WebSocket.OPEN && this.isSetupComplete) {
                    this._sendWsJson({ realtimeInput: { audioStreamEnd: true } });
                }
                if (this.state === 'listening') {
                    this._setState('muted', 'Microphone muted', 'Tap Unmute when ready to speak');
                }
                this._clearMuteIdleTimer();
                this.muteIdleTimer = setTimeout(() => {
                    if (this.isMicMuted && this.isConnected) {
                        this.pausedDueToMuteTimeout = true;
                        this._cleanupWebSocketOnly();
                        this._setState('muted', 'Paused while muted', 'Tap Unmute to reconnect');
                    }
                }, 95000);
            } else {
                this._clearMuteIdleTimer();
                if (this.pausedDueToMuteTimeout || !this.isConnected) {
                    this.pausedDueToMuteTimeout = false;
                    this.startConversation(Boolean(this.resumptionHandle));
                    return;
                }
                if (this.state === 'muted') {
                    this._setState('listening', 'Listening...', 'Talk naturally anytime');
                }
            }
            this._updateControls();
        }

        _startAudioMeterLoop() {
            this._stopAudioMeterLoop();
            const freqData = new Uint8Array(128);
            const tick = () => {
                if (!this.isConnected) return;
                const analyser = (this.state === 'speaking' && this.playbackAnalyser)
                    ? this.playbackAnalyser
                    : (!this.isMicMuted ? this.captureAnalyser : null);

                if (analyser && this.orb) {
                    analyser.getByteFrequencyData(freqData);
                    let sum = 0;
                    for (let i = 2; i < 48; i++) sum += freqData[i];
                    const level = Math.min(1, (sum / (46 * 255)) * 2.4);
                    const bands = [
                        Math.min(1, (freqData[3] + freqData[5]) / 360),
                        Math.min(1, (freqData[8] + freqData[11]) / 340),
                        Math.min(1, (freqData[15] + freqData[19]) / 320),
                        Math.min(1, (freqData[24] + freqData[30]) / 320),
                        Math.min(1, (freqData[34] + freqData[42]) / 340),
                    ];
                    this.orb.setAudioMetrics(level, bands);
                } else if (this.orb) {
                    this.orb.setAudioMetrics(0, [0, 0, 0, 0, 0]);
                }
                this.meterRafId = requestAnimationFrame(tick);
            };
            this.meterRafId = requestAnimationFrame(tick);
        }

        _stopAudioMeterLoop() {
            if (this.meterRafId) {
                cancelAnimationFrame(this.meterRafId);
                this.meterRafId = null;
            }
        }

        _applySpeakerGain() {
            if (this.playbackGain && this.playbackCtx) {
                const target = this.isSpeakerMuted ? 0 : 0.94;
                if (this.playbackCtx.state !== 'running') {
                    this.playbackGain.gain.value = target;
                    return;
                }
                try {
                    this.playbackGain.gain.setTargetAtTime(target, this.playbackCtx.currentTime, 0.02);
                } catch {
                    this.playbackGain.gain.value = target;
                }
            }
        }

        _setWorkletMuted(muted) {
            if (this.captureWorklet && this.captureWorklet.port) {
                try { this.captureWorklet.port.postMessage({ type: 'mute', value: Boolean(muted), muted: Boolean(muted) }); } catch {}
            }
        }

        _sendWsJson(obj) {
            if (!this.ws || this.ws.readyState !== WebSocket.OPEN) return;
            try { this.ws.send(JSON.stringify(obj)); } catch {}
        }

        _resetVadState() {
            this._clearVadResponseTimeout();
            this.vadNoiseFloor = 0.025;
            this._resetVadUtterance();
            this.vadAwaitingResponse = false;
        }

        _resetVadUtterance() {
            this.vadUserSpeaking = false;
            this.vadSpeechFrames = 0;
            this.vadSpeechMs = 0;
            this.vadSilenceMs = 0;
            this.vadPeakLevel = 0;
            this.vadMinDuringSpeech = 1;
        }

        _clearVadResponseTimeout() {
            if (this.vadResponseTimeout) {
                clearTimeout(this.vadResponseTimeout);
                this.vadResponseTimeout = null;
            }
        }

        _clearSetupTimeout() {
            if (this.setupTimeoutTimer) {
                clearTimeout(this.setupTimeoutTimer);
                this.setupTimeoutTimer = null;
            }
        }

        _clearMuteIdleTimer() {
            if (this.muteIdleTimer) {
                clearTimeout(this.muteIdleTimer);
                this.muteIdleTimer = null;
            }
        }

        _cleanupWebSocketOnly() {
            this._clearSetupTimeout();
            this._clearVadResponseTimeout();
            this.intentionalClose = true;
            this.isConnected = false;
            this.isSetupComplete = false;
            if (this.ws) {
                try { this.ws.close(1000, 'closing'); } catch {}
                this.ws = null;
            }
        }

        _cleanupAudioOnly() {
            this._stopAudioMeterLoop();
            this.interruptPlayback(false);
            if (this.captureWorklet) {
                try { this.captureWorklet.disconnect(); } catch {}
                this.captureWorklet = null;
            }
            if (this.captureScriptNode) {
                try { this.captureScriptNode.disconnect(); } catch {}
                this.captureScriptNode = null;
            }
            if (this.captureSource) {
                try { this.captureSource.disconnect(); } catch {}
                this.captureSource = null;
            }
            const sameCtx = this.playbackCtx && this.playbackCtx === this.captureCtx;
            if (this.captureCtx) {
                try { this.captureCtx.close(); } catch {}
                this.captureCtx = null;
            }
            if (this.mediaStream) {
                this.mediaStream.getTracks().forEach(t => { try { t.stop(); } catch {} });
                this.mediaStream = null;
            }
            if (this.playbackWorklet) {
                try { this.playbackWorklet.disconnect(); } catch {}
                this.playbackWorklet = null;
            }
            if (this.playbackCtx) {
                if (!sameCtx) {
                    try { this.playbackCtx.close(); } catch {}
                }
                this.playbackCtx = null;
                this.playbackGain = null;
                this.playbackTone = null;
                this.playbackAnalyser = null;
            }
        }

        _cleanupSession(resetResumeHandle) {
            this._clearMuteIdleTimer();
            this._cleanupWebSocketOnly();
            this._cleanupAudioOnly();
            if (resetResumeHandle) this.resumptionHandle = null;
            this._syncTriggerVisuals(false);
            this._updateControls();
        }

        // ─── UI State & Transcript Helpers ───────────────────────────────────
        _setState(state, status, subtext) {
            this.state = state;
            if (this.panel) this.panel.setAttribute('data-voice-state', state);
            if (this.pill) this.pill.setAttribute('data-voice-state', state);
            if (this.els.statusText && status !== undefined) this.els.statusText.textContent = status;
            if (this.els.statusSubtext && subtext !== undefined) this.els.statusSubtext.textContent = subtext;
            if (this.pillEls.status && status !== undefined) this.pillEls.status.textContent = status;
            if (this.pillEls.caption && subtext !== undefined && (state === 'connecting' || state === 'listening' || state === 'processing' || state === 'idle' || state === 'muted' || state === 'error')) {
                this.pillEls.caption.textContent = subtext;
            }
            if (this.orb && this.isOpen) this.orb.setState(state);
            this._updateControls();
        }

        _updateControls() {
            const active = this.isConnected || this.state === 'connecting';
            if (this.els.startBtn) this.els.startBtn.hidden = active;
            if (this.els.muteBtn) {
                this.els.muteBtn.hidden = !active;
                this.els.muteBtn.setAttribute('aria-pressed', String(this.isMicMuted));
                this.els.muteBtn.title = this.isMicMuted ? 'Unmute microphone' : 'Mute microphone';
            }
            if (this.pillEls.mute) {
                this.pillEls.mute.hidden = !active;
                this.pillEls.mute.setAttribute('aria-pressed', String(this.isMicMuted));
                this.pillEls.mute.title = this.isMicMuted ? 'Unmute microphone' : 'Mute microphone';
            }
            if (this.els.speakerBtn) {
                this.els.speakerBtn.setAttribute('aria-pressed', String(this.isSpeakerMuted));
                this.els.speakerBtn.title = this.isSpeakerMuted ? 'Unmute AI voice' : 'Mute AI voice';
            }
        }

        _syncTriggerVisuals(active) {
            document.querySelectorAll('#headerVoiceBtn, #sfbcStaffVoiceBtn').forEach(btn => {
                btn.classList.toggle('is-listening', active);
                btn.setAttribute('aria-pressed', String(active));
            });
        }

        _showError(msg) {
            if (this.els.errorMsg) this.els.errorMsg.textContent = msg;
            if (this.els.errorBanner) this.els.errorBanner.hidden = false;
            if (this.pillEls.caption) this.pillEls.caption.textContent = msg;
        }

        _hideError() {
            if (this.els.errorBanner) this.els.errorBanner.hidden = true;
        }

        _handleMicError(err) {
            this._cleanupAudioOnly();
            const name = err && err.name ? err.name : '';
            if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                this._setState('error', 'Microphone blocked', 'Allow microphone permission in your browser.');
                this._showError('Microphone access was blocked. Allow mic permission in your browser address bar and tap the orb again.');
            } else if (name === 'NotFoundError') {
                this._setState('error', 'No microphone found', 'Connect a microphone and try again.');
                this._showError('No microphone detected on this device.');
            } else {
                this._setState('error', 'Audio error', 'Could not start microphone.');
                this._showError('Could not initialize microphone audio.');
            }
        }

        _updateLiveCaption(text) {
            if (this.els.liveCaption) this.els.liveCaption.textContent = text || '';
            if (this.pillEls.caption && text) this.pillEls.caption.textContent = text;
        }

        _ensureTranscriptVisible() {
            if (this.els.transcriptWrap) this.els.transcriptWrap.classList.remove('is-empty');
        }

        _scrollTranscript() {
            if (this.els.transcriptBox) {
                this.els.transcriptBox.scrollTop = this.els.transcriptBox.scrollHeight;
            }
        }

        _appendUserTranscriptChunk(chunk) {
            if (!this.els.transcriptBox) return;
            this._ensureTranscriptVisible();
            this.currentUserTranscript += chunk;
            if (!this.activeUserBubble) {
                const el = document.createElement('div');
                el.className = 'sf-sv-bubble is-user';
                this.els.transcriptBox.appendChild(el);
                this.activeUserBubble = el;
            }
            this.activeUserBubble.textContent = this.currentUserTranscript.trim();
            this._updateLiveCaption('You: ' + this.currentUserTranscript.trim());
            this._scrollTranscript();
        }

        _appendUserBubbleImmediate(text) {
            if (!this.els.transcriptBox) return;
            this._finalizeUserTranscript();
            this._ensureTranscriptVisible();
            const el = document.createElement('div');
            el.className = 'sf-sv-bubble is-user';
            el.textContent = text;
            this.els.transcriptBox.appendChild(el);
            this._scrollTranscript();
        }

        _finalizeUserTranscript() {
            this.currentUserTranscript = '';
            this.activeUserBubble = null;
        }

        _appendModelTranscriptChunk(chunk) {
            if (!this.els.transcriptBox) return;
            this._ensureTranscriptVisible();
            this.currentModelTranscript += chunk;
            if (!this.activeModelBubble) {
                const el = document.createElement('div');
                el.className = 'sf-sv-bubble is-model';
                this.els.transcriptBox.appendChild(el);
                this.activeModelBubble = el;
            }
            const clean = this.currentModelTranscript.trim();
            this.activeModelBubble.textContent = clean;
            this._updateLiveCaption(clean);
            this._scrollTranscript();
        }

        _finalizeModelTranscript() {
            this.currentModelTranscript = '';
            this.activeModelBubble = null;
        }

        _appendSystemNotice(text) {
            if (this.pillEls.caption && text && this.mode === 'compact') {
                this.pillEls.caption.textContent = text;
            }
            if (!this.els.transcriptBox || !text) return;
            this._ensureTranscriptVisible();
            const el = document.createElement('div');
            el.className = 'sf-sv-bubble is-system';
            el.textContent = text;
            this.els.transcriptBox.appendChild(el);
            this._scrollTranscript();
        }
    }

    let controller = null;
    let initialized = false;

    function init() {
        if (initialized || typeof document === 'undefined') return;
        initialized = true;
        controller = new StaffLiveVoiceController();
        controller.init();
    }

    return {
        init,
        isSupported: () => (controller ? controller.isSupported() : false),
        parseVoiceCommand,
        resolveDestinationUrl,
        sanitizeForSpeech,
        openVoiceMode: (autoStart) => controller && controller.openPanel(autoStart !== false),
        closeVoiceMode: () => controller && controller.closePanel(true),
        toggleListening: () => controller && controller.toggleFromTrigger(),
    };
});
