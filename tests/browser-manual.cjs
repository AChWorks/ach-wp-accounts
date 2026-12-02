/* Real HTTPS native admin and customer sessions; only synthetic SMS. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.ACH_BROWSER_URL,dir=process.env.ACH_TEST_DIR;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);
const fixture=JSON.parse(fs.readFileSync(path.join(dir,'browser-fixture.json'),'utf8'));
const command=(...args)=>execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-fixture.php'),...args],{encoding:'utf8'});
const lookup=mobile=>JSON.parse(command('manual-fixture','lookup',mobile));
const smsFile=path.join(dir,'browser-otp.json');
const record=()=>fs.existsSync(smsFile)?fs.readFileSync(smsFile,'utf8'):'';
const adminUrl=base+'/wp-admin/admin.php?page=ach-wp-accounts';
const persianDigits=value=>String(value).replace(/\d/g,n=>String.fromCharCode(1776+Number(n)));
async function waitVerified(mobile){
    for(let i=0;i<40;i++){
        const state=lookup(mobile);
        if(state.verified&&Number(state.row.consumed_at)>0)return state;
        await new Promise(resolve=>setTimeout(resolve,250));
    }
    throw new Error('Native customer verification did not complete');
}
(async()=>{
    command('manual-fixture','setup');
    command('english');
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    const adminBrowser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    try{
        const adminContext=await adminBrowser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
        let admin=await adminContext.newPage();
        await admin.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
        await admin.locator('#user_login').fill('fixture_admin');
        await admin.locator('#user_pass').fill('fixture-only-admin-password-123');
        await Promise.all([admin.waitForURL(/\/wp-admin\//),admin.locator('#wp-submit').click()]);
        await admin.goto(adminUrl+'&tab=security');
        const policy=admin.locator('[data-ach-admin-form="manual_policy"]');
        const checkbox=policy.locator('input[type="checkbox"][name="manualVerification"]');
        assert.equal(await checkbox.isChecked(),false);
        await checkbox.check();
        const saved=admin.waitForResponse(response=>response.request().method()==='POST'&&response.url().includes('tab=security'));
        await policy.locator('button[type=submit],input[type=submit]').click();
        assert.equal((await saved).ok(),true);
        await admin.goto(adminUrl+'&tab=security');
        assert.equal(await checkbox.isChecked(),true,'Manual policy was not saved');
        for(const [mobile,delivery,rtl] of [
            ['09352345691','accepted',false],
            ['09352345692','failed',process.env.ACH_TEST_PERSIAN==='1'],
        ]){
            command(rtl?'persian':'english');
            // A new document after changing the site's locale; separate browser processes
            // preserve the two actors without background-frame scheduling interference.
            if(rtl){await admin.close();admin=await adminContext.newPage();}
            command('manual-fixture','sms',delivery);
            const customerContext=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
            const customer=await customerContext.newPage();
            try{
                await customer.goto(fixture.account);
                const root=customer.locator('[data-ach-accounts]').first();
                const q=name=>root.locator('[data-ach-'+name+']');
                await q('mobile').fill(rtl?persianDigits(mobile):mobile);
                await q('submit').click();
                await q('code').waitFor({state:'visible'});
                assert.equal(await q('code').getAttribute('dir'),'ltr');
                const before=lookup(mobile);
                assert.equal(before.row.send_state,delivery);
                assert.equal(before.verified,false);
                const smsBefore=record();
                const url=adminUrl+'&tab=diagnostics&correlation_id='+encodeURIComponent(before.row.id);
                await admin.bringToFront();
                await admin.goto(url);
                const form=admin.locator('form[data-ach-manual-form]');
                const row=admin.locator('tr').filter({has:form});
                const summary=row.locator('summary');
                try{await summary.click({timeout:12000});}catch(error){
                    console.error('Manual disclosure layout:',await summary.evaluate(el=>{const r=el.getBoundingClientRect(),style=getComputedStyle(el);return {rect:{x:r.x,y:r.y,width:r.width,height:r.height},display:style.display,visibility:style.visibility,visibilityState:document.visibilityState,viewport:[innerWidth,innerHeight],scroll:[scrollX,scrollY],direction:document.documentElement.dir};}));
                    await admin.screenshot({path:path.join(process.env.ACH_TEST_DIR,'manual-disclosure-failed.png')}).catch(()=>{});
                    throw error;
                }
                assert.equal(await admin.locator('[data-ach-manual-code]').count(),0);
                assert.ok(await form.isVisible(),'Manual form unavailable');
                assert.ok(!(await row.innerText()).includes(mobile),'History exposed the complete number');
                await form.locator('[name=manual_mobile]').fill(rtl?persianDigits(mobile):mobile);
                await form.locator('input[type=checkbox][name=confirm_ownership]').check();
                const submitted=admin.waitForResponse(response=>response.request().method()==='POST'&&response.url().includes('tab=diagnostics'));
                await form.locator('button[type=submit],input[type=submit]').click();
                const response=await submitted;
                assert.ok(response.ok()&&/no-store/.test(response.headers()['cache-control']||''),'Sensitive response was cacheable');
                const shown=admin.locator('[data-ach-manual-code]');
                await shown.waitFor({state:'visible'});
                const code=(await shown.textContent()).trim();
                assert.match(code,/^\d{6}$/);
                assert.ok(!admin.url().includes(code),'Code appeared in URL');
                assert.deepEqual(lookup(mobile).usage,before.usage,'Manual issuance changed SMS quota');
                assert.equal(record(),smsBefore,'Manual issuance sent another SMS');
                await admin.goto(url);
                assert.equal(await admin.locator('[data-ach-manual-code]').count(),0,'GET disclosed an issued code');
                await customer.bringToFront();
                await q('code').fill(rtl?persianDigits(code):code);
                await q('submit').click();
                const result=await waitVerified(mobile);
                assert.equal(result.row.send_state,delivery,'Provider outcome was rewritten');
                assert.equal(result.row.expires_at,before.row.expires_at,'Manual code reset expiry');
                assert.equal(record(),smsBefore,'Redemption sent another SMS');
                await admin.bringToFront();
                await admin.goto(url);
                assert.equal(await admin.locator('form[data-ach-manual-form]').count(),0,'Consumed request was still issuable');
                assert.equal(await admin.locator('tbody tr').count(),3,'Issuance or verification audit missing');
                if(rtl)assert.equal(await admin.locator('html').getAttribute('dir'),'rtl');
                console.log('PASS: native manual code workflow '+delivery+' '+(rtl?'RTL':'LTR'));
            }finally{await customerContext.close();}
        }
        await adminContext.close();
        console.log('PASS: real native administrator and customer HTTPS browser flow, opt-in, provider acceptance/failure, one-time response, normal verified identity, audit and RTL when supplied');
    }finally{command('english');await Promise.all([browser.close(),adminBrowser.close()]);}
})().catch(error=>{console.error(error);process.exitCode=1;});
