/* Real local WordPress AJAX and UI, synthetic challenge provider and SMS only. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.ACH_BROWSER_URL, dir=process.env.ACH_TEST_DIR;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);
const fixture=JSON.parse(fs.readFileSync(path.join(dir,'browser-fixture.json'),'utf8'));
const otpFile=path.join(dir,'browser-otp.json');
const command=(...args)=>execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-fixture.php'),...args],{encoding:'utf8'});
const record=()=>fs.existsSync(otpFile)?fs.readFileSync(otpFile,'utf8'):'';
const mock=()=>{
    let sequence=0; const panels=new Map();
    window.turnstile={ready(cb){cb()},render(panel,options){
        const id=String(++sequence);panels.set(id,panel);
        const b=document.createElement('button');b.type='button';b.textContent='Fixture security check';
        b.dataset.fixtureSolve='1';b.addEventListener('click',()=>options.callback('fixture-token-'+options.cData));
        panel.append(b);return id;
    },remove(id){panels.get(id)?.replaceChildren();panels.delete(id);}};
};
(async()=>{
    const browser=await chromium.launch({headless:true});
    try {
        for(const [mode,vendor,mobile] of [['off','ok','09125557881'],['emergency','ok','09125557882'],['emergency','offline','09125557883']]){
            command('security-policy',mode,vendor);
            const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
            let scripts=0;
            try {
                await context.route('https://challenges.cloudflare.com/**',async route=>{
                    if(route.request().url()==='https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'){
                        scripts++;await route.fulfill({contentType:'application/javascript',body:'('+mock.toString()+')();'});
                    }else await route.abort();
                });
                const page=await context.newPage();await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]').first();
                const q=name=>root.locator('[data-ach-'+name+']');
                await q('mobile').fill(mobile);
                const before=record();
                await q('submit').click();
                if(mode==='off'){
                    await q('code').waitFor({state:'visible'});
                    assert.equal(scripts,0,'Ordinary traffic contacted external challenge service');
                }else{
                    await q('challenge').locator('[data-fixture-solve]').waitFor();
                    assert.equal(record(),before,'SMS sent before required challenge');
                    assert.equal(scripts,1);
                    assert.ok(await q('challenge').evaluate(e=>e.scrollWidth<=e.clientWidth+1),'Challenge overflow');
                    await q('challenge').locator('[data-fixture-solve]').click();
                    await q('submit').click();
                    if(vendor==='offline'){
                        await page.waitForFunction(()=>/temporarily unavailable/i.test(document.querySelector('[data-ach-status]')?.textContent||''));
                        assert.equal(record(),before,'Provider outage bypassed challenge');
                        assert.equal(await q('code').isVisible(),false);
                        continue;
                    }
                    await q('code').waitFor({state:'visible'});
                }
                assert.ok([mobile,'+98'+mobile.slice(1)].includes(JSON.parse(record()).mobile));
                assert.equal(await q('challenge').isVisible(),false);
            } finally {await context.close();}
        }
        console.log('PASS: real browser lazy challenge, synthetic success, outage and no premature SMS');
    } finally {command('security-policy','off','ok');await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
