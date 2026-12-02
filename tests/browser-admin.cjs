/* Real isolated HTTPS native admin/browser integration. */
const assert=require('node:assert/strict');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.ACH_BROWSER_URL;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);
const command=(...args)=>execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-fixture.php'),...args.map(String)],{encoding:'utf8'});
const fs=require('node:fs');
const {fieldGeometry}=require('./browser-field-geometry.cjs');
async function capture(page,name,locator=null) {
    await fieldGeometry(page,name);
    if (!process.env.ACH_UI_EVIDENCE_DIR) return;
    fs.mkdirSync(process.env.ACH_UI_EVIDENCE_DIR,{recursive:true});
    const options={path:path.join(process.env.ACH_UI_EVIDENCE_DIR,name+'.jpg'),type:'jpeg',quality:75,animations:'disabled'};
    if(locator)await locator.screenshot(options);
    else await page.screenshot(options);
}
(async()=>{
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    try {
        const adminContext=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
        const admin=await adminContext.newPage();
        await admin.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
        await admin.locator('#user_login').fill('fixture_admin');
        await admin.locator('#user_pass').fill('fixture-only-admin-password-123');
        await admin.locator('#wp-submit').click();
        await admin.waitForURL(/wp-admin/);
        await admin.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts');
        await admin.locator('.ach-accounts-admin').waitFor();
        await admin.evaluate(()=>window.achAdminDocument='same-document');
        await admin.locator('.ach-admin-tabs a[href*="tab=fields"]').click();
        await admin.locator('[data-ach-field-preview]').waitFor({state:'visible'});
        assert.equal(await admin.evaluate(()=>window.achAdminDocument),'same-document');
        await admin.locator('select[name=first_name]').selectOption('required');
        await admin.locator('.ach-admin-tabs a[href*="tab=appearance"]').click();
        await admin.locator('.ach-admin-dirty-dialog').waitFor({state:'visible'});
        await admin.locator('.ach-admin-dirty-dialog button').last().click();
        assert.equal(await admin.locator('select[name=first_name]').inputValue(),'required');
        await admin.locator('.ach-admin-tabs a[href*="tab=appearance"]').click();
        await admin.locator('.ach-admin-dirty-dialog button').first().click();
        await admin.locator('[data-ach-style-preview]').waitFor({state:'visible'});
        assert.equal(await admin.evaluate(()=>window.achAdminDocument),'same-document');
        await admin.locator('.ach-admin-tabs a[href*="tab=fields"]').click();
        await admin.locator('select[name=first_name]').waitFor({state:'visible'});
        assert.equal(await admin.locator('select[name=first_name]').inputValue(),'required');
        await admin.locator('select[name=first_name]').selectOption('off');
        await admin.locator('form[data-ach-admin-form=fields] input[type=submit]').click();
        await admin.waitForFunction(()=>!document.querySelector('.ach-accounts-admin')?.hasAttribute('aria-busy'));
        console.log('PASS: native admin progressive tabs, dirty stay/save navigation and persisted profile-field policy');
        const adminRoot=admin.locator('.ach-accounts-admin');
        const adminForm=action=>admin.locator('form[data-ach-admin-form="'+action+'"]');
        const currentRevision=()=>adminRoot.getAttribute('data-ach-revision');
        const formRevision=action=>adminForm(action).locator('[name=revision]').inputValue();
        const saved=()=>JSON.parse(command('settings-state'));
        await admin.locator('.ach-admin-tabs a[href*="tab=security"]').click();
        await adminForm('security').waitFor();
        const staleRevision=await currentRevision();
        const protection=adminForm('security');
        const verification=adminForm('verification');
        await protection.locator('[name=siteKey]').fill('fixture-draft-site');
        await protection.locator('[name=turnstile_secret]').fill('fixture-unsent-secret');
        await verification.locator('[name=cooldown]').fill('9');
        const external=JSON.parse(command('concurrent-admin')).revision;
        await verification.locator('input[type=submit]').click();
        await admin.waitForFunction(rev=>document.querySelector('.ach-accounts-admin')?.dataset.achRevision===rev,external);
        assert.equal(await formRevision('verification'),staleRevision);
        assert.equal(await formRevision('security'),staleRevision);
        assert.equal(await verification.locator('[name=cooldown]').inputValue(),'9');
        assert.equal(await verification.locator('[name=codeLifetime]').inputValue(),'240','Untouched field copied from stale snapshot');
        assert.equal(await protection.locator('[name=siteKey]').inputValue(),'fixture-draft-site');
        assert.equal(await protection.locator('[name=turnstile_secret]').inputValue(),'fixture-unsent-secret');
        await adminForm('monitoring').locator('input[type=submit]').click();
        await admin.waitForFunction(rev=>document.querySelector('.ach-accounts-admin')?.dataset.achRevision!==rev,external);
        assert.equal(await formRevision('security'),staleRevision);
        assert.equal(await formRevision('verification'),staleRevision);
        const latest=await currentRevision();
        // Stale protection submit must be rejected and submitted credentials
        // must not appear in a returned fragment or be persisted.
        const conflictResponse=admin.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('ach_fragment=1'));
        await protection.locator('input[type=submit]').click();
        const response=await conflictResponse;
        const payload=await response.json();
        assert.equal(payload.data.saved,false);
        assert.ok(!JSON.stringify(payload).includes('fixture-unsent-secret'));
        await admin.waitForFunction(()=>!document.querySelector('.ach-accounts-admin')?.hasAttribute('aria-busy'));
        assert.equal(await protection.locator('[name=turnstile_secret]').inputValue(),'');
        assert.equal(await protection.locator('[name=siteKey]').inputValue(),'fixture-draft-site');
        assert.equal(await formRevision('security'),staleRevision);
        assert.equal(saved().verification.cooldown,7);
        assert.equal(saved().verification.codeLifetime,240);
        assert.equal(saved().template,'fixture-template');
        assert.equal(saved().securitySiteKey,'');
        assert.equal(saved().securityConfigured,false);
        assert.equal(saved().credentialPreserved,true);
        await protection.getByRole('button',{name:'Reload saved settings'}).click();
        await admin.locator('.ach-admin-dirty-dialog button').last().click();
        assert.equal(await protection.locator('[name=siteKey]').inputValue(),'fixture-draft-site');
        await protection.getByRole('button',{name:'Reload saved settings'}).click();
        await admin.locator('.ach-admin-dirty-dialog button').nth(1).click();
        await admin.waitForFunction(rev=>document.querySelector('form[data-ach-admin-form=security] [name=revision]')?.value===rev,latest);
        assert.equal(await protection.locator('[name=siteKey]').inputValue(),'');
        assert.equal(await verification.locator('[name=cooldown]').inputValue(),'7');
        // Same-transition independent draft can safely advance when no
        // intervening write exists; save only intended edits.
        await verification.locator('[name=cooldown]').fill('8');
        await adminForm('monitoring').locator('input[type=submit]').click();
        await admin.waitForFunction(rev=>document.querySelector('.ach-accounts-admin')?.dataset.achRevision!==rev,latest);
        assert.equal(await formRevision('verification'),await currentRevision());
        assert.equal(await verification.locator('[name=cooldown]').inputValue(),'8');
        await verification.locator('input[type=submit]').click();
        await admin.waitForFunction(()=>!document.querySelector('.ach-accounts-admin')?.hasAttribute('aria-busy'));
        assert.equal(saved().verification.cooldown,8);
        assert.equal(saved().credentialPreserved,true);
        console.log('PASS: actual multiple dirty forms, concurrent CAS denial, fresh save, secret protection and explicit discard/reconciliation');

        const media=JSON.parse(command('appearance-media'));
        await admin.locator('.ach-admin-tabs a[href*="tab=appearance"]').click();
        const style=admin.locator('[data-ach-style-preview]');
        const appearance=adminForm('appearance');
        const logo=style.locator('[data-ach-preview-logo]');
        await style.waitFor({state:'visible'});
        await admin.waitForFunction(()=>document.querySelector('[data-ach-preview-logo]')?.naturalWidth>0);
        assert.match(await logo.getAttribute('src'),/fixture-inherited-logo/);
        await appearance.locator('[name=logo_mode]').selectOption('custom');
        await appearance.locator('[name=logo_id]').fill(String(media.logo));
        await appearance.locator('[name=font_id]').fill(String(media.font));
        await admin.waitForFunction(()=>document.querySelector('[data-ach-preview-logo]')?.src.includes('fixture-custom-logo') &&
            document.querySelector('[data-ach-preview-logo]').naturalWidth>0 &&
            getComputedStyle(document.querySelector('[data-ach-style-preview]')).fontFamily.includes('ACHAccountPreview'));
        await appearance.locator('[name=accent]').fill('#abcdef');
        await appearance.locator('[name=background]').fill('#fedcba');
        await appearance.locator('[name=radius]').fill('17');
        assert.equal(await style.locator('[data-ach-preview-primary]').evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(171, 205, 239)');
        assert.equal(await style.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(254, 220, 186)');
        assert.equal(await style.locator('[data-ach-preview-primary]').evaluate(e=>getComputedStyle(e).borderRadius),'17px');
        await capture(admin,'appearance-custom',style);
        await appearance.locator('[data-ach-preview-context]').selectOption('embedded');
        assert.equal(await style.locator('[data-ach-preview-brand]').isVisible(),false);
        assert.notEqual(await style.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(254, 220, 186)');
        await appearance.locator('[data-ach-preview-context]').selectOption('standalone');
        await appearance.locator('[name=logo_id]').fill('999999');
        await appearance.locator('[name=font_id]').fill('999999');
        await admin.waitForFunction(()=>document.querySelector('[data-ach-preview-logo]')?.src.includes('fixture-inherited-logo') &&
            !getComputedStyle(document.querySelector('[data-ach-style-preview]')).fontFamily.includes('ACHAccountPreview'));
        await appearance.locator('[name=logo_mode]').selectOption('name');
        await style.locator('[data-ach-preview-name]').waitFor({state:'visible'});
        await appearance.locator('[name=reset_appearance][type=checkbox]').check();
        await admin.waitForFunction(()=>document.querySelector('[data-ach-preview-logo]')?.src.includes('fixture-inherited-logo') &&
            !getComputedStyle(document.querySelector('[data-ach-style-preview]')).fontFamily.includes('ACHAccountPreview'));
        assert.notEqual(await style.locator('[data-ach-preview-primary]').evaluate(e=>getComputedStyle(e).borderRadius),'17px');
        await appearance.locator('input[type=submit]').click();
        await admin.waitForFunction(()=>!document.querySelector('.ach-accounts-admin')?.hasAttribute('aria-busy'));
        assert.equal(saved().appearance.logo_mode,'inherit');
        assert.equal(saved().appearance.font_id,0);
        assert.equal(saved().appearance.accent,'');
        console.log('PASS: inherited/custom logo and local font, missing attachment fallback, accent/background/radius, embedded context and reset');
        // Native fallback: settings remain usable without the controller.
        const nativeAdminContext=await browser.newContext({ignoreHTTPSErrors:true,javaScriptEnabled:false,viewport:{width:1280,height:900}});
        const nativeAdmin=await nativeAdminContext.newPage();
        await nativeAdmin.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
        await nativeAdmin.locator('#user_login').fill('fixture_admin');
        await nativeAdmin.locator('#user_pass').fill('fixture-only-admin-password-123');
        await nativeAdmin.locator('#wp-submit').click();
        await nativeAdmin.waitForURL(/wp-admin/);
        await nativeAdmin.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts&tab=appearance');
        const nativeAppearance=nativeAdmin.locator('form[data-ach-admin-form=appearance]');
        await nativeAppearance.locator('[name=accent]').fill('#112233');
        await nativeAppearance.locator('input[type=submit]').click();
        await nativeAdmin.waitForURL(/saved=/);
        assert.equal(saved().appearance.accent,'#112233');
        // The JS-disabled page can stall Playwright's animation-frame stability
        // check after navigation. Verify the real pointer target and use native
        // input, not a DOM property assignment or forced action.
        await nativeAdmin.bringToFront();
        const nativeReset=nativeAppearance.locator('[name=reset_appearance][type=checkbox]');
        const rect=await nativeReset.evaluate(el=>{
            el.scrollIntoView({block:'center',inline:'nearest'});
            const b=el.getBoundingClientRect();
            return {x:b.x+b.width/2,y:b.y+b.height/2,w:b.width,h:b.height,hit:document.elementFromPoint(b.x+b.width/2,b.y+b.height/2)===el};
        });
        assert.ok(rect.w>0&&rect.h>0&&rect.hit,'Reset control is not pointer-accessible');
        await nativeAdmin.mouse.click(rect.x,rect.y);
        assert.equal(await nativeReset.isChecked(),true);
        const beforeReset=nativeAdmin.url();
        await nativeAppearance.locator('input[type=submit]').press('Enter');
        await nativeAdmin.waitForURL(url=>url.href!==beforeReset&&url.searchParams.has('saved'));
        assert.equal(saved().appearance.accent,'');
        await nativeAdminContext.close();
        console.log('PASS: native appearance settings save/reset without JavaScript');
        await adminContext.close();
        if (process.env.ACH_TEST_PERSIAN==='1') {
            command('persian');
            try {
                const rtlAdmin=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
                const rtlSettings=await rtlAdmin.newPage();
                await rtlSettings.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
                await rtlSettings.locator('#user_login').fill('fixture_admin');
                await rtlSettings.locator('#user_pass').fill('fixture-only-admin-password-123');
                await rtlSettings.locator('#wp-submit').click();
                await rtlSettings.waitForURL(/wp-admin/);
                await rtlSettings.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts&tab=appearance');
                const rtlPreview=rtlSettings.locator('[data-ach-style-preview]');
                await rtlPreview.waitFor({state:'visible'});
                assert.equal(await rtlSettings.locator('html').getAttribute('dir'),'rtl');
                assert.equal(await rtlPreview.evaluate(e=>getComputedStyle(e).direction),'rtl');
                await rtlSettings.locator('[data-ach-preview-context]').selectOption('embedded');
                assert.equal(await rtlPreview.locator('[data-ach-preview-brand]').isVisible(),false);
                await rtlSettings.locator('[data-ach-preview-width]').selectOption('680');
                assert.equal(await rtlPreview.evaluate(e=>e.scrollWidth<=e.clientWidth),true);
                await rtlAdmin.close();
                console.log('PASS: representative RTL mobile admin appearance preview and responsive embedded state');
            } finally { command('english'); }
        }
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
