// node tests/guest-refund-e2e.cjs <fresh sf-fixture- MariaDB port> [viewport width] [paymongo|gcash|gcash-mail-failure|reject|cancel-approval]
// Requires PHP, Playwright and Chrome. All servers bind only to loopback.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { execFileSync, spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const http = require('node:http');
const { once } = require('node:events');
const { tmpdir } = require('node:os');

const root = path.resolve(__dirname, '..');
const port = Number(process.argv[2]);
const rejectReceipt = process.argv[4] === 'gcash-mail-failure';
const rejectDecisionMail = process.argv[4] === 'reject-mail-failure';
const manual = process.argv[4] === 'gcash' || rejectReceipt;
assert(Number.isInteger(port) && port > 0 && port <= 65535);
const host = '127.0.0.1';
const inbox = [];
// Each admin action must retrieve exactly the expected provider refund.
let expectedRefund;
let providerCalls = 0;
const provider = http.createServer((req, res) => {
    providerCalls++;
    const reply = expectedRefund;
    if (!reply || req.method !== 'GET' || req.url !== '/v1/refunds/' + reply.id) {
        res.writeHead(400).end('Unexpected fixture request');
        return;
    }
    expectedRefund = null;
    res.writeHead(reply.httpStatus || 200, {'Content-Type':'application/json'});
    res.end(JSON.stringify({data:{id:reply.id, attributes:reply.attributes}}));
});
const smtp = net.createServer(socket => {
    let buffer = '', data = false;
    const reply = text => socket.write(text + '\r\n');
    reply('220 fixture ESMTP');
    socket.on('data', chunk => {
        buffer += chunk;
        while (buffer.includes('\r\n')) {
            if (data) {
                const end = buffer.indexOf('\r\n.\r\n');
                if (end < 0) return;
                const message = buffer.slice(0, end);
                const reject = (rejectReceipt && message.includes('GCash-Refund-Receipt-'))
                    || (rejectDecisionMail && message.includes('Fixture decision after review'));
                if (!reject) inbox.push(message);
                buffer = buffer.slice(end + 5);
                data = false;
                reply(reject ? '550 Fixture message refused' : '250 Captured');
                continue;
            }
            const line = buffer.slice(0, buffer.indexOf('\r\n'));
            buffer = buffer.slice(line.length + 2);
            if (line === 'DATA') {
                data = true;
                reply('354 Send message');
            } else if (line === 'QUIT') {
                return socket.end('221 Bye\r\n');
            } else reply('250 OK');
        }
    });
});
const captcha = http.createServer(async (req, res) => {
    let body = '';
    for await (const chunk of req) body += chunk;
    res.end(JSON.stringify({ success: true, score: 1, action: new URLSearchParams(body).get('response') }));
});
async function listen(server) {
    server.listen(0, host);
    await once(server, 'listening');
    return server.address().port;
}

// Keep PHP sessions, logs and test transport configuration outside the working tree.
const dir = fs.mkdtempSync(path.join(tmpdir(), 'sf-guest-'));
const app = path.join(dir, 'app');
const sessionArgs = ['-d', 'session.save_path=.'];
function fixture(...args) {
    return execFileSync('php', [...sessionArgs, path.join(__dirname, 'guest-refund-fixture.php'), String(port), ...args],
        { cwd: dir, encoding: 'utf8' });
}
async function testAdmin({browser, page, origin, localOnly, checkTracking}) {
    const admin = await browser.newPage({viewport:page.viewportSize()});
    admin.setDefaultTimeout(15000);
    admin.on('pageerror', e => console.error(e.message));
    await admin.route('**/*', localOnly);
    await admin.context().addCookies([{name:'PHPSESSID', value:fixture('staff').trim(), url:origin}]);
    const queue = origin + '/frontend/admin_refunds?status=';
    async function confirmAction(button, action) {
        await admin.bringToFront();
        const response = admin.waitForResponse(r => r.url().endsWith('?action=' + action));
        await admin.click('[data-action="' + button + '"]');
        await admin.click('.site-dialog-ok');
        const result = await (await response).json();
        assert(result.success, result.message);
        if (action === 'complete' && rejectReceipt) {
            assert.equal(result.receipt_emailed, false);
            await admin.getByText(/Do not send another transfer/).waitFor();
            await admin.click('.site-dialog-ok');
        }
        if (action === 'complete') await admin.waitForURL(queue + 'completed');
        else await admin.waitForEvent('load');
    }
    async function status(label) {
        await page.reload();
        await checkTracking();
        assert.equal(await page.innerText('#refund .status-badge'), label);
        if (label !== 'Refund sent') assert(!(await page.innerText('#refund')).includes('Refund sent'));
    }
    function emailLink(name) {
        const url = inbox.at(-1).match(/https?:\/\/[^\s"'<>]+\?token=[a-f0-9]{64}/)?.[0];
        assert(url && url.startsWith(origin + '/frontend/' + name + '.php?token='), 'Missing local ' + name + ' link');
        return url;
    }
    await admin.goto(queue + 'requested');
    async function checkDeclined(reason, count) {
        assert.equal(inbox.length, count);
        if (!rejectDecisionMail) {
            assert(inbox.at(-1).includes(reason) && inbox.at(-1).includes('guest@example.test'));
            assert(inbox.at(-1).includes(count === 6 ? 'No refund was sent.' : 'Your refund request was not approved.'));
        }
        await admin.click('.filter-tab[href="?status=rejected"]');
        await admin.waitForURL(queue + 'rejected');
        assert.equal(await admin.locator('.refund-card').count(), 1);
        assert.equal(await admin.locator('.refund-card [data-action]:not([data-action=view-details])').count(), 0);
        await status('Not approved');
        assert((await page.innerText('#refund')).includes(reason));
        const csrf_token = JSON.parse(await admin.textContent('#adminRefundsPageData')).csrfToken;
        for (const action of ['approve','reject','cancel_approval','process_paymongo','sync_paymongo','retry_paymongo','generate_link','complete']) {
            const api = ['generate_link','complete'].includes(action) ? 'manual_refund' : 'refund_request';
            const response = await admin.request.post(origin + '/backend/api/' + api + '_api.php?action=' + action, {
                multipart: {csrf_token, request_id:'1', item_id:'1', paymongo_refund_id:'ref_blocked',
                    reason, rejection_reason:reason, transfer_reference:'MOCK-501',
                    receipt:{name:'test.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64')}}
            });
            assert.equal((await response.json()).success, false, action);
        }
        assert.equal(providerCalls, 0);
        assert.equal(inbox.length, count);
        fixture('declined');
        console.log('PASS decision email, rejected queue, replay and payout prevention');
        const outstanding = await page.locator('#refund .payment-row').filter({hasText:'Outstanding Refund'}).locator('strong').innerText();
        assert.equal(outstanding.replace(/[^0-9.]/g,''), '0.00');
        console.log('PASS guest decision and zero outstanding');
    }
    if (process.argv[4] === 'reject' || rejectDecisionMail) {
        const reason = 'Fixture decision after review';
        await admin.click('[data-action=open-reject-modal]');
        await admin.fill('#rejectionReason', reason);
        const response = admin.waitForResponse(r => r.url().endsWith('?action=reject'));
        await admin.click('#rejectBtn');
        const result = await (await response).json();
        assert(result.success, result.message);
        assert.equal(result.guest_notified, !rejectDecisionMail);
        if (rejectDecisionMail) {
            await admin.getByText(/guest email could not be sent/).waitFor();
            await admin.click('.site-dialog-ok');
            console.log('PASS refused decision email warns staff');
        }
        await admin.waitForEvent('load');
        return checkDeclined(reason, rejectDecisionMail ? 4 : 5);
    }
    await confirmAction('approve-refund', 'approve');
    await status('Approved, awaiting payout');
    assert.equal(inbox.length, 5);
    console.log('PASS staff approval and notice');
    await admin.click('.filter-tab[href="?status=approved"]');
    await admin.waitForURL(queue + 'approved');
    if (process.argv[4] === 'cancel-approval') {
        await confirmAction('cancel-approval','cancel_approval');
        return checkDeclined('Refund approval cancelled by management before payment processing.', 6);
    }
    if (!manual) return testPayMongo({admin, queue, status, page});
    await confirmAction('send-manual-link', 'generate_link');
    await status('Action needed');
    const original = emailLink('refund_details');
    await admin.goto(queue + 'awaiting_guest_details');
    await confirmAction('send-manual-link', 'generate_link');
    const link = emailLink('refund_details');
    const guest = await page.context().newPage();
    guest.setDefaultTimeout(5000);
    await guest.route('**/*', localOnly);
    await guest.goto(original);
    assert.equal(await guest.locator('#sendOtpBtn').count(), 0);
    await guest.goto(link);
    assert.equal(guest.url(), origin + '/frontend/refund_details.php');
    assert.equal(await guest.locator('#detailsForm').count(), 0);
    console.log('PASS secure link rotation and clean redirect');
    async function guestAction(action, run, success = true) {
        const response = guest.waitForResponse(r => r.url().endsWith('?action=' + action));
        await run();
        const result = await (await response).json();
        assert.equal(result.success, success, result.message);
    }
    await guestAction('send_otp', () => guest.click('#sendOtpBtn'));
    const code = inbox.at(-1).match(/refund verification code for REF-501 is (\d{6})/i)?.[1];
    assert(code, 'Missing refund OTP');
    await guestAction('verify_otp', () => guest.fill('#otp', '000000'), false);
    assert.equal(await guest.locator('#detailsForm').count(), 0);
    await guestAction('verify_otp', () => guest.fill('#otp', code));
    await guest.waitForSelector('#detailsForm');
    const other = await browser.newPage();
    await other.route('**/*', localOnly);
    await other.goto(link);
    assert.equal(await other.locator('#detailsForm').count(), 0, 'OTP verification must stay in its browser session');
    assert(!(await other.innerText('body')).includes('Fixture Guest'));
    const form = await other.locator('#refundDetailsCard').evaluate(el => ({
        csrf_token: el.dataset.csrf, token: el.dataset.token,
        gcash_account_name:'Fixture Guest', gcash_mobile:'09000000001', ownership_confirmed:'1',
    }));
    const denied = await other.request.post(origin + '/backend/api/manual_refund_api.php?action=guest_submit', {form});
    assert.equal((await denied.json()).success, false);
    await other.close();
    console.log('PASS wrong and valid refund OTP, session isolation');
    await guest.fill('#accountName','Fixture Guest');
    await guest.fill('#mobile','09000000001');
    await guest.check('[name=ownership_confirmed]');
    await guestAction('guest_submit', () => guest.click('#submitBtn'));
    await guest.getByRole('link', { name:'Track refund' }).click();
    await guest.waitForURL(origin + '/frontend/my_booking#refund');
    assert.equal(await guest.innerText('#refund .status-badge'), 'Approved, awaiting payout');
    await status('Approved, awaiting payout');
    assert((await page.innerText('#refund')).includes('GCash Details Received'));
    assert(!(await page.content()).includes('09000000001'));
    await guest.goto(link);
    assert.equal(await guest.locator('#detailsForm, #sendOtpBtn').count(), 0);
    console.log('PASS single-use details and masked tracking');
    await admin.goto(queue + 'details_submitted');
    await admin.click('[data-action=open-manual-modal]');
    await admin.fill('#manualTransferReference', 'MOCK-501');
    const receipt = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64');
    await admin.setInputFiles('#manualReceipt', {name:'fixture.png',mimeType:'image/png',buffer:receipt});
    await confirmAction('complete-manual-refund', 'complete');
    await status('Refund sent');
    assert((await page.innerText('#refund')).includes('Check your GCash account'));
    if (rejectReceipt) {
        assert.equal(inbox.length, 9);
        console.log('PASS SMTP failure warns staff and leaves payout recorded');
        return;
    }
    const confirmation = emailLink('refund_confirmation');
    assert(inbox.at(-1).includes('GCash-Refund-Receipt-REF-501.png'));
    assert(inbox.at(-1).replace(/\r?\n/g,'').includes(receipt.toString('base64')));
    console.log('PASS mock transfer, receipt attachment and sent status');
    await guest.goto(confirmation);
    assert.equal(guest.url(), origin + '/frontend/refund_confirmation.php');
    assert((await guest.innerText('body')).includes('MOCK-501'));
    await guest.click('button[type=submit]');
    await guest.waitForSelector('.notice.success');
    await guest.getByRole('link', { name:'Track refund' }).click();
    await guest.waitForURL(origin + '/frontend/my_booking#refund');
    assert((await guest.innerText('#refund')).includes('GCash receipt confirmed'));
    await guest.goto(confirmation);
    await guest.waitForSelector('.notice.error');
    await status('Refund sent');
    fixture('confirmed');
    assert.equal(inbox.length, 10);
    assert(inbox.every(m => m.includes('guest@example.test')));
    console.log('PASS single-use confirmation, staff notification, two refunded payments and private receipt');
}

async function testPayMongo({admin, queue, status, page}) {
    async function tab(name) {
        await admin.click('.filter-tab[href="?status=' + name + '"]');
        await admin.waitForURL(queue + name);
    }
    const rows = admin.locator('.refund-item-row');
    assert.equal(await rows.count(), 2);
    async function verify(action, index, id, state, options = {}) {
        await admin.bringToFront();
        const button = rows.nth(index).locator('[data-action="' + action + '-paymongo"]');
        const item = await button.getAttribute('data-item-id');
        expectedRefund = { id, httpStatus:options.httpStatus, attributes:{
            payment_id: index ? 'pay_balance' : 'pay_down', amount: index ? 300000 : 200000,
            currency:'PHP', status:state, ...options.attributes,
        }};
        const response = admin.waitForResponse(r => r.url().endsWith('?action=' + action + '_paymongo'));
        await button.click();
        if (action === 'process') {
            await admin.fill('#paymongoRefundId', id);
            await admin.click('#verifyPayMongoRefundBtn');
        }
        await admin.click('.site-dialog-ok');
        const result = await (await response).json();
        assert(!expectedRefund, 'The expected provider refund was not queried: ' + id);
        if (options.reject) {
            assert(!result.success && result.message.includes('do not match'), result.message);
            await admin.reload();
            return;
        }
        assert(result.success || result.data?.reconciliation_required, result.message);
        if (result.data.item_id) assert.equal(String(result.data.item_id), item);
        console.log(action, state, result.message);
        await admin.waitForEvent('load');
        return result;
    }
    function checkPayments(first, second, paid) {
        const db = JSON.parse(fixture('inspect'));
        assert.deepEqual(db.payments, [first, second]);
        assert.equal(Number(db.totals.refunded_amount), paid);
        assert.equal(Number(db.totals.outstanding_amount), 5000-paid);
    }
    await verify('process', 0, 'ref_mismatch', 'succeeded', {attributes:{amount:1}, reject:true});
    checkPayments('verified', 'verified', 0);
    assert.equal(inbox.length, 5);
    const timeout = await verify('process', 0, 'ref_first', 'unavailable', {httpStatus:503});
    assert(timeout.data.reconciliation_required);
    assert(inbox.at(-1).includes('processing delay'));
    await tab('processing');
    assert.equal(await rows.first().locator('[data-action=process-paymongo]').count(), 0);
    await verify('sync', 0, 'ref_first', 'pending');
    await status('Processing');
    checkPayments('verified','verified',0);
    assert(inbox.at(-1).includes('PHP 2,000.00') && inbox.at(-1).includes('is now processing'));
    await verify('sync', 0, 'ref_first', 'pending');
    assert.equal(inbox.length, 7, 'Repeated pending check must not duplicate mail');
    await verify('sync', 0, 'ref_first', 'failed');
    await status('Delayed / failed');
    assert(inbox.at(-1).includes('processing delay'));
    await tab('failed');
    const unlock = await verify('retry', 0, 'ref_first', 'failed');
    assert(unlock.data.can_retry);
    assert.equal(inbox.length, 8);
    await verify('process', 0, 'ref_replacement', 'succeeded');
    await status('Partially Refunded');
    checkPayments('refunded','verified',2000);
    assert(inbox.at(-1).includes('partial refund of PHP 2,000.00'));
    await tab('partially_refunded');
    assert(!(await admin.innerText('.refund-card')).includes('ref_first'));
    assert((await rows.first().innerText()).includes('ref_replacement'));
    assert.equal(await rows.first().locator('button').count(), 0);
    const failed = await verify('process', 1, 'ref_second', 'failed');
    await status('Partially Refunded');
    assert((await page.innerText('#refund')).includes('remaining refund is delayed'));
    checkPayments('refunded','verified',2000);
    assert(!failed.message.includes('succeeded'), 'Failed balance reported as successful');
    assert(inbox.at(-1).includes('PHP 3,000.00') && inbox.at(-1).includes('processing delay'));
    const blocked = await verify('retry', 1, 'ref_second', 'pending');
    assert.equal(blocked.data.can_retry, false);
    assert.equal(await rows.last().locator('[data-action=process-paymongo]').count(), 0);
    assert(inbox.at(-1).includes('PHP 3,000.00') && inbox.at(-1).includes('is now processing'));
    checkPayments('refunded','verified',2000);
    await verify('sync', 1, 'ref_second', 'failed');
    const recovered = await verify('retry', 1, 'ref_second', 'succeeded');
    assert.equal(recovered.data.can_retry, false);
    await status('Refund sent');
    await tab('completed');
    assert.equal(await rows.count(), 2);
    assert.equal(await rows.locator('button').count(), 0);
    checkPayments('refunded','refunded',5000);
    assert.equal(inbox.filter(m => m.includes('Refund Processed') && m.includes('5,000.00')).length, 1);
    assert.equal(inbox.filter(m => m.includes('a partial refund of PHP')).length, 1);
    assert.equal(inbox.length, 12);
    assert(inbox.every(m => m.includes('guest@example.test')));
    console.log('PASS admin PayMongo lifecycle, payment totals, tracking and captured emails');
}

async function main() {
    fixture('seed', manual ? 'gcash' : 'card');
    for (const folder of ['backend/api', 'backend/config', 'backend/helpers', 'backend/services',
        'backend/controllers', 'backend/libs', 'frontend/assets/css', 'frontend/assets/js',
        'frontend/partials', 'frontend/views/my_booking', 'frontend/views/refund_request',
        'frontend/views/refund_details', 'frontend/views/refund_confirmation', 'frontend/views/admin_refunds',
        'frontend/refund_details.php', 'frontend/refund_confirmation.php', 'frontend/admin_refunds.php',
        'frontend/my_booking.php', 'frontend/refund_request_form.php', 'frontend/cancel_booking.php']) {
        fs.cpSync(path.join(root, folder), path.join(app, folder), {
            recursive: true,
            filter: file => fs.statSync(file).isDirectory() || /\.(php|css|js)$/.test(file),
        });
    }
    const smtpPort = await listen(smtp);
    const providerPort = await listen(provider);
    // Redirect only the temporary PHP copy. Exercise the real cURL adapter with a fake key.
    const adapter = path.join(app, 'backend/services/paymongo.php');
    const source = fs.readFileSync(adapter, 'utf8');
    const local = source.replace('https://api.paymongo.com/v1', 'http://127.0.0.1:' + providerPort + '/v1');
    assert(local !== source && !local.includes('api.paymongo.com'));
    fs.writeFileSync(adapter, local);
    const captchaPort = await listen(captcha);
    const probe = net.createServer();
    const webPort = await listen(probe);
    probe.close();
    const origin = 'http://' + host + ':' + webPort;
    fs.writeFileSync(path.join(app, 'router.php'), `<?php
define('RECAPTCHA_VERIFY_URL', 'http://127.0.0.1:${captchaPort}/verify');
define('MAIL_WEBHOOK_URL', ' ');
function sf_create_mailer(...$args) {
    $mail = new PHPMailer\\PHPMailer\\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = '127.0.0.1';
    $mail->Port = ${smtpPort};
    $mail->CharSet = 'UTF-8';
    $mail->setFrom('club@example.test', 'Fixture');
    return $mail;
}
$page = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($page, ['/frontend/my_booking','/frontend/refund_request_form','/frontend/cancel_booking','/frontend/admin_refunds'], true)) {
    require __DIR__ . $page . '.php';
} elseif (in_array($page, ['/frontend/refund_details.php','/frontend/refund_confirmation.php','/backend/api/manual_refund_api.php','/backend/api/guest_lookup_api.php','/backend/api/guest_verify_otp_api.php','/backend/api/refund_request_api.php'], true)) {
    require __DIR__ . $page;
} else {
    http_response_code(404);
}`);
    const server = spawn('php', ['-d', 'session.save_path=..', '-d', 'disable_functions=mail', '-S', host + ':' + webPort, 'router.php'], {
        cwd: app, windowsHide: true, env: { ...process.env, DB_HOST: host, DB_PORT: String(port), DB_NAME: 'sf_guest_e2e',
            PUBLIC_APP_URL: origin, PRIVATE_STORAGE_DIR: path.join(dir, 'private'), PRIVATE_STORAGE_DOCUMENT_ROOT: app,
            PAYMONGO_SECRET_KEY: 'sk_test_localfixture', NO_PROXY: '127.0.0.1', no_proxy: '127.0.0.1',
            DB_USER: 'root', DB_PASS: '', GMAIL_USER: 'club@example.test', GMAIL_APP_PASSWORD: 'fixture', MAIL_WEBHOOK_URL: '' }
    });
    let browser;
    try {
        browser = await chromium.launch({ channel: 'chrome', headless: true });
        const context = await browser.newContext({ viewport: { width: Number(process.argv[3] || 390), height: 844 } });
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => console.error(e.message));
        page.on('response', res => { if (res.status() >= 400) console.log(res.status(), new URL(res.url()).pathname); });
        const localOnly = route => {
            const url = new URL(route.request().url());
            if (url.hostname === 'www.google.com' && url.pathname === '/recaptcha/api.js') {
                return route.fulfill({ contentType: 'application/javascript',
                    body: 'window.grecaptcha={ready:fn=>fn(),execute:async(key,{action})=>action}' });
            }
            if (url.origin !== origin) return route.abort();
            if (url.pathname.startsWith('/frontend/assets/')) {
                const file = path.join(root, url.pathname);
                return /\.(css|js)$/.test(file) && fs.existsSync(file) ? route.fulfill({ path: file }) : route.abort();
            }
            return route.continue();
        };
        await page.route('**/*', localOnly);
        async function verify(checkWrongCode = false) {
            const count = inbox.length;
            await page.fill('#email', 'guest@example.test');
            await page.fill('#booking_ref', 'REF-501');
            const lookup = page.waitForResponse(r => r.url().endsWith('guest_lookup_api.php'));
            await page.click('#lookupBtn');
            assert((await (await lookup).json()).success);
            assert.equal(inbox.length, count + 1);
            const code = inbox.at(-1).match(/verification code is: (\d{6})/i);
            assert(code, 'Missing OTP in captured email');
            if (checkWrongCode) {
                const invalid = page.waitForResponse(r => r.url().endsWith('guest_verify_otp_api.php'));
                await page.locator('.otp-box-digit').first().focus();
                await page.keyboard.type(code[1].slice(0, 5) + ((Number(code[1][5]) + 1) % 10));
                assert.equal((await (await invalid).json()).success, false);
                await page.getByText(/Invalid code/).waitFor();
                assert.equal(await page.locator('#refund, .portal-grid').count(), 0);
                for (const box of await page.locator('.otp-box-digit').all()) await box.fill('');
            }
            const verified = page.waitForResponse(r => r.url().endsWith('guest_verify_otp_api.php'));
            await page.locator('.otp-box-digit').first().focus();
            await page.keyboard.type(code[1]);
            assert((await verified).ok());
            await page.waitForSelector('.portal-grid');
        }
        await page.goto(origin + '/frontend/my_booking');
        await verify();
        console.log('PASS lookup and inbox OTP');
        await page.getByText('Review cancellation', { exact: true }).click();
        await page.waitForSelector('#reason');
        const review = await page.innerText('body');
        for (const text of ['2,000.00','3,000.00','5,000.00','Deductions','Expected refund method']) assert(review.toLowerCase().includes(text.toLowerCase()), text);
        await page.fill('#reason', 'Fixture change of plans');
        if (manual) await page.selectOption('#preferredRefundMethod', 'manual_gcash');
        await page.getByRole('button', {name:'Cancel booking & request refund'}).click();
        const track = page.getByRole('link', {name:'Track refund'});
        assert.equal(await track.getAttribute('href'), 'my_booking#refund');
        assert.equal(inbox.length, 3);
        assert(inbox[1].includes('REF-501') && inbox[1].includes('has been cancelled'));
        assert(inbox[2].includes('5,000.00') && inbox[2].includes('REF-501'));
        assert(inbox.every(message => message.includes('guest@example.test')));
        console.log('PASS combined confirmation and two captured messages');
        const session = (await page.context().cookies()).find(c => c.name === 'PHPSESSID');
        fixture('expire', session.value);
        await track.click();
        await page.waitForURL(origin + '/frontend/my_booking#refund');
        await page.waitForSelector('#lookupForm');
        assert.equal(page.url(), origin + '/frontend/my_booking#refund');
        assert(!/Fixture Guest|Fixture Villa|Under review|5,000\.00|guest@example\.test|REF-501/.test(await page.content()));
        const hidden = await page.request.get(origin + '/backend/api/refund_request_api.php?action=get_request&request_id=1');
        assert.equal(hidden.status(), 401);
        await verify(true);
        assert.equal(page.url(), origin + '/frontend/my_booking#refund');
        async function checkTracking() {
            await page.waitForLoadState('load');
            // Check after native scroll restoration, not just the initial fragment jump.
            await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
            assert(await page.evaluate(() => {
                const heading = document.querySelector('#refundSummaryHeading').getBoundingClientRect();
                return document.activeElement.id === 'refund' && heading.top >= 0 && heading.bottom < innerHeight;
            }), 'Refund heading should be visible and the section focused');
        }
        await checkTracking();
        assert.equal(await page.innerText('#refund .status-badge'), 'Under review');
        console.log('PASS expired session, no details, invalid OTP rejected, second inbox OTP and focused refund section');
        await testAdmin({browser, page, origin, localOnly, checkTracking});
        const delivered = inbox.length;
        await page.goto(origin + '/frontend/refund_request_form');
        await page.getByRole('link', {name:'Track refund'}).click();
        await page.waitForURL(origin + '/frontend/my_booking#refund');
        await checkTracking();
        assert.equal(inbox.length, delivered);
        console.log('PASS tracking with an active session, no new OTP');
        const log = fs.readFileSync(path.join(app, 'backend/logs/app_errors.log'), 'utf8');
        assert(!/\[(ERROR|EXCEPTION|WARNING)\]/i.test(log), 'Unexpected PHP diagnostics');
    } catch (error) {
        const log = path.join(app, 'backend/logs/app_errors.log');
        if (fs.existsSync(log)) console.error(fs.readFileSync(log,'utf8').split('\n').filter(l => /exception|warning|fatal|error/i.test(l)).slice(-5));
        throw error;
    } finally {
        await browser?.close();
        server.kill();
        if (server.exitCode === null && server.signalCode === null) await once(server, 'exit');
    }
}
main().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => {
    smtp.close();
    provider.close();
    captcha.close();
    if (path.dirname(dir) === path.resolve(tmpdir()) && path.basename(dir).startsWith('sf-guest-')) {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
