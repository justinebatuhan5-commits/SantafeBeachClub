// Local-only browser suite. Requires playwright-core, Chrome, PHP, XAMPP MariaDB and Python with Pillow and pyzbar.
// Run with node tests/booking-browser.cjs. SF_SCREENSHOTS optionally names an output directory.
const { chromium } = require('playwright-core');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const assert = require('node:assert/strict');
const { spawn, execFileSync } = require('node:child_process');
const root = path.resolve(__dirname, '..');
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'sf-fixture-'));
const site = path.join(tmp, 'site');
const data = path.join(tmp, 'data');
const mysql = name => path.join(process.env.SF_MYSQL_BIN || 'C:/xampp/mysql/bin', name + '.exe');
const port = 41000 + Math.floor(Math.random()*5000);
const url = 'http://127.0.0.1:' + (port+5000);
const opts = {cwd:tmp, windowsHide:true, encoding:'utf8'};
const client = ['--no-defaults','--host=127.0.0.1','-uroot','-P'+port];
function sql(input) {
    return execFileSync(mysql('mysql'), [...client,'-N','-B'], {...opts,input}).trim();
}
function query(input) {return sql('USE sf_browser; '+input)}
const wait = ms => new Promise(resolve=>setTimeout(resolve,ms));
const log = path.join(tmp,'php.log');
const save = (name,body) => fs.writeFileSync(path.join(site,name),body);
function stage() {
    for(const name of ['backend','frontend']) {
        fs.cpSync(path.join(root,name),path.join(site,name),{recursive:true,filter:file=>
            fs.statSync(file).isDirectory() ? !/[/\\](storage|uploads|qrcodes|node_modules|vendor|backups)$/i.test(file) :
            /\.(php|js|css|woff2?|ttf|svg)$/i.test(file)
        });
    }
    for (const name of fs.readdirSync(path.join(root,'frontend/assets'))) {
        if (/^(logo|hero-slide-).*\.(jpg|png|webp)$/.test(name)) {
            fs.copyFileSync(path.join(root,'frontend/assets',name),path.join(site,'frontend/assets',name));
        }
    }
    for(const dir of ['icons','images']) {
        const src=path.join(root,'frontend/assets',dir);
        if(fs.existsSync(src))fs.cpSync(src,path.join(site,'frontend/assets',dir),{recursive:true,filter:f=>fs.statSync(f).isDirectory()||/\.(png|jpe?g|webp|ico|avif)$/i.test(f)});
    }
    // No project .env or guest files. Replace only external integrations in this disposable copy.
    save('backend/services/mailer.php', "<?php function sendBookingReceivedEmail(...$args){return ['success'=>true];} function sendBookingConfirmationEmail(...$args){return ['success'=>true];}");
    save('backend/helpers/recaptcha_helper.php', "<?php function recaptcha_site_key(){return '';} function recaptcha_verify(...$args){return ['success'=>true];} define('RECAPTCHA_SITE_KEY','');");
    const otp = 'backend/helpers/otp_helper.php';
    const helper = fs.readFileSync(path.join(site,otp),'utf8');
    const marker = 'function otp_send_email(string $toEmail, string $rawOtp, string $name): array {';
    assert(helper.includes(marker));
    save(otp, helper.replace(marker, marker + " file_put_contents(getenv('SF_OUTBOX'), $rawOtp); return ['success'=>true];"));
    save('backend/services/paymongo.php', `<?php
class PayMongoService {
    static function createCheckoutSession($amount,$description,$id,$guest,$email,$phone,$success,$cancel,$label) {
        $sid='cs_'.bin2hex(random_bytes(8));
        $_SESSION[$sid]=[$id,(int)round(100*$amount),$success,$label];
        return ['success'=>true,'session_id'=>$sid,'checkout_url'=>getenv('PUBLIC_APP_URL').'/provider?sid='.$sid];
    }
    static function retrieveCheckoutSession($sid) {
        if(session_status()!==PHP_SESSION_ACTIVE) session_start();
        [$id,$cents]=$_SESSION[$sid];
        return ['success'=>true,'data'=>['id'=>$sid,'attributes'=>['metadata'=>['booking_id'=>(string)$id],
            'payments'=>[['id'=>'pay_'.substr($sid,3),'attributes'=>['amount'=>$cents,'currency'=>'PHP','status'=>'paid','source'=>['type'=>'gcash']]]]]]];
    }
}
`);
    save('router.php', `<?php
$target=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($target==='/provider') {
    session_start();
    [$id,$cents,$success,$label]=$_SESSION[$_GET['sid']];
    echo '<p>'.htmlspecialchars($label).' '.$cents.'</p><a href="'.htmlspecialchars($success).'">Simulate payment</a>';return;
}
if(preg_match('~^/frontend/(rooms|book|my_booking|balance_payment|payment_success|invoice)(?:[.]php)?$~',$target,$m)){
    $_SERVER['SCRIPT_NAME']='/frontend/'.$m[1].'.php';
    chdir(__DIR__.'/frontend');require $m[1].'.php';return;
}
if(preg_match('~^/backend/api/guest_(lookup|verify_otp)_api.php$~',$target))return false;
if(str_starts_with($target,'/frontend/assets/') && !str_contains($target,'..') && !str_ends_with($target,'.php')) return false;
http_response_code(404);
`);
    save('verify.php', `<?php
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/backend/config/db.php';
require __DIR__.'/backend/helpers/csrf_helper.php';
require __DIR__.'/backend/services/mailer.php';
require __DIR__.'/backend/controllers/payments_controller.php';
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['csrf_token'=>get_csrf_token(),'action'=>'verify_payment','payment_id'=>(int)$argv[1],'payment_method'=>'Bank Deposit'];
sfbc_payments_handle_post($conn);
`);
}
function seed() {
    assert(sql('SELECT @@datadir').includes(path.basename(tmp)));
    sql(fs.readFileSync(path.join(__dirname,'booking-browser.fixture.sql.txt'),'utf8'));
}
async function run() {
    let server, db, browser;
    try {
        stage();
        execFileSync(mysql('mysql_install_db'),['--datadir='+data,'--port='+port],opts);
        db=spawn(mysql('mysqld'),['--no-defaults','--datadir='+data,'--port='+port,'--bind-address=127.0.0.1'],opts);
        await wait(1700);
        assert.equal(db.exitCode,null);
        seed();
        opts.env={...process.env,DB_HOST:'127.0.0.1',DB_NAME:'sf_browser',DB_PORT:String(port),DB_USER:'root',DB_PASS:'',
            PRIVATE_STORAGE_DIR:path.join(tmp,'private'),SF_OUTBOX:path.join(tmp,'outbox'),PUBLIC_APP_URL:url};
        const fd=fs.openSync(log,'w');
        server=spawn('php',['-d','display_errors=0','-d','log_errors=1','-d','allow_url_fopen=0','-d','disable_functions=curl_exec,mail,fsockopen,stream_socket_client','-S',url.slice(7),'router.php'],
            {...opts,cwd:site,stdio:['ignore',fd,fd]});
        fs.closeSync(fd);
        browser=await chromium.launch({headless:true,executablePath:process.env.SF_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
        for(const mobile of [true,false]) for(const late of [false,true]) {
            const ctx=await browser.newContext({viewport:mobile?{width:390,height:844}:{width:1440,height:960},isMobile:mobile,hasTouch:mobile,serviceWorkers:'block'});
            await ctx.addInitScript(()=>{ window.grecaptcha={ready:fn=>fn(),execute:async()=>'local-test'}; });
            await ctx.route('**/*',r=>new URL(r.request().url()).origin===url?r.continue():r.abort());
            try {await journey(ctx,mobile,late)} finally {await ctx.close()}
        }
    } catch(e) {
        if(fs.existsSync(log)) console.error(fs.readFileSync(log,'utf8').split('\n').filter(l=>/error|exception|warning/i.test(l)).slice(-8).join('\n'));
        throw e;
    } finally {
        await browser?.close();
        if(server && server.exitCode===null) {
            const ended=new Promise(resolve=>server.once('close',resolve));
            server.kill();
            await ended;
        }
        if(db && db.exitCode===null) {
            try {execFileSync(mysql('mysqladmin'),[...client,'shutdown'],opts)} catch {db.kill()}
        }
        await wait(300);
        if(path.dirname(tmp)===os.tmpdir() && path.basename(tmp).startsWith('sf-fixture-'))
            await fs.promises.rm(tmp,{recursive:true,force:true,maxRetries:4});
    }
}
const journey = require('./guest-journey.cjs')({url,query,opts,site});
run().catch(e=>{console.error(e.message);process.exitCode=1});
