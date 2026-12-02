/* Real local WordPress AJAX and UI, synthetic challenge provider and SMS only. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const {fieldGeometry}=require('./browser-field-geometry.cjs');
const base=process.env.ACH_BROWSER_URL, dir=process.env.ACH_TEST_DIR;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);
const fixture=JSON.parse(fs.readFileSync(path.join(dir,'browser-fixture.json'),'utf8'));
const otpFile=path.join(dir,'browser-otp.json');
const command=(...args)=>execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-fixture.php'),...args],{encoding:'utf8'});
const record=()=>fs.existsSync(otpFile)?fs.readFileSync(otpFile,'utf8'):'';
async function capture(root,name){
    if(!process.env.ACH_UI_EVIDENCE_DIR)return;
    fs.mkdirSync(process.env.ACH_UI_EVIDENCE_DIR,{recursive:true});
    await root.screenshot({path:path.join(process.env.ACH_UI_EVIDENCE_DIR,name+'.jpg'),type:'jpeg',quality:70,animations:'disabled'});
}
async function questionLayout(page,root,label,rtl){
    const original=page.viewportSize(),oldFont=await root.evaluate(e=>e.style.fontSize);
    const q=name=>root.locator('[data-ach-'+name+']');
    try{
        for(const [width,font] of [[768,''],[390,''],[320,'24px']]){
            await page.setViewportSize({width,height:850});
            await root.evaluate((e,font)=>e.style.fontSize=font,font);
            await fieldGeometry(page,label+'-'+width,{required:true});
            assert.equal(await root.evaluate(e=>getComputedStyle(e).direction),rtl?'rtl':'ltr');
            assert.ok(await root.evaluate(e=>e.scrollWidth<=e.clientWidth+1),'Question flow overflows');
            assert.ok(await q('challenge-answer').evaluate(e=>e.labels.length===1&&!!document.getElementById(e.getAttribute('aria-describedby'))));
            assert.equal(await q('description').isVisible(),false,'Redundant pre-challenge guidance remains visible');
            assert.equal(await q('challenge-answer').getAttribute('dir'),'ltr');
            await capture(root,label+'-'+width);
        }
    }finally{
        await root.evaluate((e,font)=>e.style.fontSize=font,oldFont);
        await page.setViewportSize(original);
    }
}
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
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    try {
        command('english');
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
        // Local protection must work with all vendor traffic blocked.
        for(const [mode,question,trap,mobile] of [
            ['adaptive','question',false,'09125557884'],
            ['adaptive','question',true,'09125557885'],
            ['emergency','question',false,'09125557886'],
            ['emergency','work-only',false,'09125557887'],
        ]){
            command('security-policy',mode,'offline','local',question);
            const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:320,height:720}});
            let vendor=0;
            try{
                await context.route('https://challenges.cloudflare.com/**',route=>{vendor++;return route.abort();});
                const page=await context.newPage();
                await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]').first(),q=name=>root.locator('[data-ach-'+name+']');
                await q('mobile').fill(mobile);
                if(trap)await q('contact-reference').evaluate(input=>input.value='fixture trap');
                const before=record(),started=Date.now();
                await q('submit').click();
                if(mode==='adaptive'&&!trap){
                    await q('code').waitFor({state:'visible'});
                    assert.equal(await q('challenge').isVisible(),false);
                }else{
                    const answer=q('challenge-answer');
                    if(question==='question'){
                        await answer.waitFor({state:'visible'});
                        assert.equal(record(),before);
                        assert.ok(await q('challenge').evaluate(e=>e.scrollWidth<=e.clientWidth+1),'Local check overflow');
                        if(trap)await questionLayout(page,root,'local-question-en',false);
                        const values=(await q('question-text').innerText()).match(/\d+/g).map(Number);
                        await answer.fill('99');
                        await page.waitForFunction(()=>/Complete the security check|Security check complete/i.test(document.querySelector('[data-ach-status]')?.textContent||''));
                        await q('submit').click();
                        await page.waitForFunction(()=>/answer is incorrect/i.test(document.querySelector('[data-ach-status]')?.textContent||''));
                        assert.equal(record(),before);
                        assert.equal(await answer.getAttribute('aria-invalid'),'true');
                        if(trap)await capture(root,'local-question-error-en');
                        // Native Persian digits are accepted without weakening server verification.
                        await answer.fill(String(values[0]+values[1]).replace(/\d/g,d=>String.fromCharCode(1776+Number(d))));
                        assert.equal(await answer.getAttribute('aria-invalid'),null);
                        await answer.press('Enter'); // keyboard uses the same submit path
                    }
                    await q('code').waitFor({state:'visible'});
                    console.log('Local challenge fixture elapsed ms:',Date.now()-started);
                }
                assert.equal(vendor,0,'Local protection loaded vendor script');
                assert.ok([mobile,'+98'+mobile.slice(1)].includes(JSON.parse(record()).mobile));
            }finally{await context.close();}
        }
        // Actual Classic checkout uses the same local challenge and preserves
        // the native payment gate. No order is created before real OTP proof.
        command('classic');command('security-policy','emergency','offline','local','question');
        const shopperContext=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
        try{
            const shopper=await shopperContext.newPage(),phone='09125557889',email='local-security-checkout@example.invalid';
            await shopper.goto(base+'/?add-to-cart='+fixture.product);
            await shopper.goto(fixture.classic);
            await shopper.locator('#billing_country').selectOption('US');
            await shopper.locator('#billing_state').selectOption('CA');
            for(const [field,value] of Object.entries({first_name:'Fixture',last_name:'Customer',address_1:'123 Main Street',city:'Los Angeles',postcode:'90001',phone,email})){
                await shopper.locator('#billing_'+field).fill(value);
            }
            await shopper.locator('#payment_method_bacs').check();
            await shopper.waitForFunction(()=>!document.querySelector('form.checkout .blockUI'));
            const before=record(),root=shopper.locator('[data-ach-accounts][data-surface="checkout"]'),q=name=>root.locator('[data-ach-'+name+']');
            await shopper.locator('#place_order').click();
            await q('challenge-answer').waitFor();
            assert.equal(record(),before);
            assert.equal(await q('mobile').isVisible(),false,'Duplicate native billing mobile');
            assert.equal(await q('code').isVisible(),false);
            await questionLayout(shopper,root,'local-question-checkout',false);
            const values=(await q('question-text').innerText()).match(/\d+/g).map(Number);
            await q('challenge-answer').fill(String(values[0]+values[1]));
            await shopper.waitForFunction(()=>{const e=document.querySelector('[data-surface="checkout"]');return e?.querySelector('[data-ach-status]')?.textContent===JSON.parse(e.dataset.strings).challenge_required;});
            await q('submit').click();await q('code').waitFor();
            const sms=JSON.parse(record());
            assert.ok([phone,'+98'+phone.slice(1)].includes(sms.mobile));
            assert.ok(!JSON.parse(command('state')).some(order=>order.email===email),'Checkout completed before OTP');
            await q('code').fill(sms.code);await q('submit').click();
            // The native checkout may require a deliberate confirmation if
            // account/cart details changed during authentication.
            await shopper.waitForFunction(()=>location.href.includes('order-received') ||
                /checkout has changed|review your order/i.test(document.querySelector('[data-surface="checkout"] [data-ach-status]')?.textContent||''),{},{timeout:25000});
            if(!shopper.url().includes('order-received'))await shopper.locator('#place_order').click();
            await shopper.waitForURL(/order-received/,{timeout:25000});
            assert.ok(JSON.parse(command('state')).some(order=>order.email===email&&order.customer>0&&order.status==='on-hold'));
            console.log('PASS: local challenge inside native Classic checkout, no premature SMS/order, real OTP and fixture payment');
        }finally{await shopperContext.close();}
        if(process.env.ACH_TEST_PERSIAN==='1'){
            command('persian');command('security-policy','emergency','offline','local','question');
            const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
            try{
                const page=await context.newPage();await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]').first(),q=name=>root.locator('[data-ach-'+name+']');
                assert.equal(await page.locator('html').getAttribute('dir'),'rtl');
                await q('mobile').fill('09125557888');
                const before=record();await q('submit').click();await q('challenge-answer').waitFor();
                assert.match(await q('challenge-answer').evaluate(e=>e.labels[0].textContent),/[؀-ۿ]/);
                assert.equal(record(),before);
                await questionLayout(page,root,'local-question-fa',true);
                const values=(await q('question-text').innerText()).match(/\d+/g).map(Number);
                await q('challenge-answer').fill(String(values[0]+values[1]).replace(/\d/g,d=>String.fromCharCode(1776+Number(d))));
                await page.waitForFunction(()=>{const root=document.querySelector('[data-ach-accounts]');return root?.querySelector('[data-ach-status]')?.textContent===JSON.parse(root.dataset.strings).challenge_required;});
                await q('challenge-answer').press('Enter');await q('code').waitFor({state:'visible'});
                assert.ok(JSON.parse(record()).mobile.endsWith('7888'));
                console.log('PASS: actual Persian RTL local question, shared field geometry at 320/390/768px, keyboard and Persian digits');
            }finally{await context.close();command('english');}
        }
        console.log('PASS: real browser local adaptive/emergency, hidden signal, Persian answer, work-only, no external call or premature SMS');
        console.log('PASS: real browser lazy challenge, synthetic success, outage and no premature SMS');
    } finally {command('security-policy','off','ok');await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
