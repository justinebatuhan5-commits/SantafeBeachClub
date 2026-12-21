const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');

module.exports=({url,query,opts,site})=> async (ctx,mobile,late)=>{
    const page=await ctx.newPage();
    page.setDefaultTimeout(4500);
    page.on('pageerror',e=>console.error('JS',e.message));
    page.on('dialog',async d=>{console.log('Dialog',d.message());await d.accept()});
    const tag=(mobile?'mobile':'desktop')+'-'+(late?'late':'advance');
    const date=offset=>new Date(Date.now()+8*3600000+offset*86400000).toISOString().slice(0,10);
    const start=late?0:7;
    const email=tag+'@example.test';
    const room=mobile?'4':'5';
    const $=s=>page.locator(s);
    const click=async s=>mobile?$(s).tap():$(s).click();
    const text=()=>page.locator('body').innerText();
    const shot=async name=>{
        if(process.env.SF_SCREENSHOTS) await page.screenshot({path:path.join(process.env.SF_SCREENSHOTS,tag+'-'+name+'.png')});
    };
    async function layout(name) {
        const overflow=await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
        assert(overflow<=1,tag+' '+name+' overflow '+overflow);
        await shot(name);
    }
    async function verifyPass(img) {
        const png=await img.evaluate(el=>el.src.split(',')[1]);
        const decode='import io, sys; from PIL import Image; from pyzbar.pyzbar import decode; print(decode(Image.open(io.BytesIO(sys.stdin.buffer.read())))[0].data.decode())';
        const payload=execFileSync(process.env.SF_PYTHON || 'python',[ '-c',decode ],{...opts,input:Buffer.from(png,'base64')});
        const pass=new URL(payload.trim());
        const [id,token]=query('SELECT id,checkin_token FROM bookings ORDER BY id DESC LIMIT 1').split('	');
        assert.equal(pass.origin,url);
        assert.match(pass.pathname,/^\/frontend\/checkin(?:\.php)?$/);
        assert.equal(pass.searchParams.get('ref'),'REF-'+id.padStart(3,'0'));
        assert(pass.searchParams.get('token')===token);
    }
    async function voucher(confirmed,balance) {
        const link=await $('a[href*="invoice.php"]').first().getAttribute('href');
        const tab=await ctx.newPage();
        await tab.goto(new URL(link,page.url()).href);
        const body=await tab.locator('body').innerText();
        assert.equal(await tab.locator('img.pass-qr-img').count(),Number(confirmed),body.slice(-400));
        if(confirmed)await verifyPass(tab.locator('img.pass-qr-img'));
        assert(body.includes('16,800.00') && (balance ? body.includes(balance) : !body.includes('Balance due')),body.slice(-500));
        await tab.close();
    }
    try {
        console.log(tag,'starting');
        await page.goto(url+'/frontend/rooms?checkin='+date(start)+'&checkout='+date(start+2)+'&guests=2');
        const standard=$('.rate-room-select[data-type=standard_room]');
        const villa=$('.rate-room-select[data-type=beach_villa]');
        await standard.selectOption('1');
        await click('.rate-extra-persons[data-type=standard_room]');
        await $('#extra-rows-standard_room select').first().selectOption('2');
        await villa.selectOption('3');
        assert.equal(await standard.inputValue(),'');
        await click('.rate-extra-persons[data-type=beach_villa]');
        const extras=$('#extra-rows-beach_villa select');
        await extras.first().selectOption('2');
        await villa.selectOption(room);
        assert.equal(await extras.first().inputValue(),'0');
        await extras.first().selectOption('1');
        await extras.last().selectOption('1');
        assert.match(await $('#bs-total').textContent(),/16,800/);
        await layout('rooms');
        await click(mobile?'.mobile-book-bar-btn':'#btn-book-now');
        await $('.bk-room-name').waitFor();
        assert.match(await text(),new RegExp('Room 20'+(mobile?'2':'3')));
        assert.match(await text(),/1 adult, 1 child/);
        assert.match(await text(),/4 guests/i);
        await layout('room');
        await click('#editRoomBtn');
        await click('#applyEditRoom');
        await page.waitForURL(/step=1/);
        assert.match(await text(),/1 adult, 1 child/);
        assert.match(await text(),/16,800.00/);
        await click('.btn-bk-next');
        await $('[name=first_name]').fill('Sample');
        await $('[name=last_name]').fill('Traveler');
        for(const name of ['email','email_confirm'])await $('[name='+name+']').fill(email);
        await $('[name=country]').selectOption({label:'Philippines'});
        await $('[name=phone]').fill('09171234567');
        await layout('details');
        await click('.btn-bk-next');
        await $('#regularPaymentSchedule').waitFor();
        const due=late?'16,800.00':'8,400.00';
        assert((await $('#regularPaymentSchedule').innerText()).includes(due));
        assert.equal(await $('.bk-mobile-amounts').isVisible(),mobile);
        await $('.btn-bk-next').scrollIntoViewIfNeeded();
        await layout('review');
        if(!late){
            await click('#opt-bank .bk-pay-radio');
            await $('#bankReferenceInput').fill('LOCAL'+Date.now());
            await $('input[name=bank_receipt]').setInputFiles({name:'sample.png',mimeType:'image/png',buffer:await page.screenshot()});
        }
        await click('input[type=checkbox]:visible');
        await click('.btn-bk-next');
        await page.waitForURL(late?'**/provider?**':'**/book?success=1**');
        const [id,pid,unit,total,amount,adults,kids,people]=query('SELECT b.id,p.id,b.room_id,b.quoted_total,p.amount,b.extra_adults,b.extra_children,b.guests_count FROM bookings b JOIN payments p ON p.booking_id=b.id ORDER BY b.id DESC LIMIT 1').split('\t');
        assert.equal(people,'4');
        assert.deepEqual([unit,total,amount,adults,kids],[room,'16800.00',late?'16800.00':'8400.00','1','1']);
        console.log(tag,'PASS replacement, exact unit, extras and amount');
        if(late) {
            assert.match(await text(),/Full stay payment.*1680000/);
            await click('a');
            await page.waitForURL('**/payment_success.php?**');
            await click('a[href=my_booking]');
            await $('#booking_ref').fill('REF-'+id.padStart(3,'0'));
        } else {
            assert.match(await text(),/Awaiting verification/i);
            assert.equal(await $('.bk-qr-img').count(),0);
            await voucher(false,'16,800.00');
            await click('a[href^="my_booking?ref="]');
        }
        await $('#email').fill(email);
        await click('#lookupBtn');
        await $('.otp-box-digit').first().waitFor();
        await $('.otp-box-digit').first().click();
        await page.keyboard.type(fs.readFileSync(opts.env.SF_OUTBOX,'utf8'));
        await $('.payment-row').first().waitFor();
        assert.match(await text(),/4 guests/i);
        assert.match(await text(),/Until 11:00 AM/i);
        if(!late) {
            assert.equal(await $('.qr-pass-card').count(),0);
            assert.match(await $('.balance-row').innerText(),/16,800.00/);
            await layout('pending');
            execFileSync('php',[path.join(site,'verify.php'),pid],opts);
            await page.reload();
            assert.match(await $('.balance-row').innerText(),/8,400.00/);
            await voucher(true,'8,400.00');
            await click('a[href^="balance_payment.php"]');
            assert.match(await $('.due').innerText(),/8,400.00/);
            await click('button[type=submit]');
            await page.waitForURL('**/provider?**');
            assert.match(await text(),/840000/);
            await click('a');
            await page.waitForURL('**/payment_success.php?**');
            await click('a[href=my_booking]');
        }
        await $('.qr-pass-card img').first().waitFor();
        await verifyPass($('.qr-pass-card img').first());
        assert.equal(query('SELECT SUM(amount) FROM payments WHERE booking_id='+id+" AND status='verified'"),'16800.00');
        assert.equal(await $('.balance-row.is-settled').count(),1);
        await voucher(true,null);
        await $('.qr-pass-card').evaluate(el=>el.scrollIntoView({block:'center'}));
        await layout('confirmed');
        console.log(tag,'PASS verified totals, portal and voucher QR, zero balance');
    } catch(e){
        console.error(page.url().split('?')[0],(await text()).slice(-670));
        await shot('failed');
        throw e;
    }
};
