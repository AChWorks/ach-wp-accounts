/* Actual native Chromium autofill and the two shared admin previews.
 * Full Chromium is intentional: headless shell lacks the Autofill CDP domain.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const {fieldGeometry}=require('./browser-field-geometry.cjs');
const base=process.env.ACH_BROWSER_URL;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);
const fixture=JSON.parse(fs.readFileSync(path.join(process.env.ACH_TEST_DIR,'browser-fixture.json'),'utf8'));
const locale=code=>execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-ux-fixture.php'),'locale',code]);
async function capture(locator,name){
    if(!process.env.ACH_UI_EVIDENCE_DIR)return;
    fs.mkdirSync(process.env.ACH_UI_EVIDENCE_DIR,{recursive:true});
    await locator.screenshot({path:path.join(process.env.ACH_UI_EVIDENCE_DIR,name+'.jpg'),type:'jpeg',quality:75});
}
(async()=>{
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||'chromium'});
    try{
        for(const code of process.env.ACH_TEST_PERSIAN==='1'?['','fa_IR']:['']){
            locale(code);
            const language=code||'en_US';
            const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
            try{
                const page=await context.newPage();
                const url=new URL(fixture.account);url.searchParams.set('ach_accounts_method','mobile');
                await page.goto(url.href);
                const mobile=page.locator('[data-ach-mobile]:visible');
                await mobile.waitFor();
                assert.equal(await mobile.getAttribute('autocomplete'),'tel');
                assert.equal(await mobile.inputValue(),'');
                await fieldGeometry(page,'native mobile empty '+language,{required:true});
                const cdp=await context.newCDPSession(page);
                const {root}=await cdp.send('DOM.getDocument');
                const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:root.nodeId,selector:'[data-ach-mobile]'});
                const {node}=await cdp.send('DOM.describeNode',{nodeId});
                await cdp.send('Autofill.enable');
                await mobile.focus();
                const number='+989125550000';
                await cdp.send('Autofill.trigger',{fieldId:node.backendNodeId,address:{fields:[
                    {name:'NAME_FIRST',value:'Fixture'},{name:'NAME_LAST',value:'Autofill'},
                    {name:'EMAIL_ADDRESS',value:'fixture@example.test'},
                    {name:'PHONE_HOME_WHOLE_NUMBER',value:number},{name:'ADDRESS_HOME_COUNTRY',value:'IR'}
                ]}});
                await mobile.blur();
                assert.equal(await mobile.inputValue(),number);
                assert.equal(await mobile.evaluate(e=>e.matches(':autofill')),true,'Native autofill not observed');
                await fieldGeometry(page,'native mobile autofill '+language,{required:true});
                await capture(page.locator('.ach-auth-shell'),'native-autofill-'+language);
                await mobile.fill('');
                await mobile.blur();
                await fieldGeometry(page,'native mobile cleared '+language,{required:true});
                console.log('PASS: actual Chromium contact autofill and clear '+language);
                await page.setViewportSize({width:1280,height:900});
                await page.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
                await page.locator('#user_login').fill('fixture_admin');
                await page.locator('#user_pass').fill('fixture-only-admin-password-123');
                await page.locator('#wp-submit').click();
                await page.waitForURL(/wp-admin/);
                await page.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts&tab=fields');
                const preview=page.locator('[data-ach-field-preview]');
                const first=preview.locator('[data-ach-preview-field=first_name]');
                const last=preview.locator('[data-ach-preview-field=last_name]');
                await page.locator('select[name=first_name]').selectOption('required');
                await page.locator('select[name=last_name]').selectOption('optional');
                assert.equal(await first.locator('input').isDisabled(),true);
                assert.equal(await last.locator('input').isDisabled(),true);
                assert.ok((await first.locator('label').textContent()).endsWith(' *'));
                assert.ok(!(await last.locator('label').textContent()).endsWith(' *'));
                assert.equal((await fieldGeometry(page,'registration preview '+language,{required:true})).length,2);
                await capture(preview,'registration-preview-'+language);
                await page.locator('select[name=first_name]').selectOption('off');
                assert.equal(await first.isVisible(),false);
                assert.equal((await fieldGeometry(page,'registration preview hidden '+language,{required:true})).length,1);
                // Direct navigation, no settings submission or persistence.
                await page.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts&tab=appearance');
                const appearance=page.locator('[data-ach-style-preview]');
                const input=appearance.locator('.ach-field input');
                assert.equal(await input.isDisabled(),true);
                assert.ok(await input.inputValue());
                const fields=await fieldGeometry(page,'appearance preview '+language,{required:true});
                assert.equal(fields.length,1);
                assert.equal(fields[0].floated,true);
                await capture(appearance,'appearance-prefilled-'+language);
                console.log('PASS: registration preview modes and prefilled disabled appearance preview '+language);
            }finally{await context.close();}
        }
    }finally{locale('');await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
