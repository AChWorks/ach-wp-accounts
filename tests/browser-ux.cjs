/* Interactive UX checks in the disposable HTTPS WordPress fixture. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
const {fieldGeometry}=require('./browser-field-geometry.cjs');
const {duringRequest}=require('./browser-interaction.cjs');
const base = process.env.ACH_BROWSER_URL;
const dir = process.env.ACH_TEST_DIR;
assert.match(base, /^https:\/\/127\.0\.0\.1:\d+$/);
const command = (...args) => execFileSync(process.env.PHP_BIN || 'php',
    [path.join(__dirname,'browser-ux-fixture.php'),...args.map(String)], {encoding:'utf8'});
const fixture = JSON.parse(command('prepare'));
const phone = n => fixture.phones[n-1];
const q = (root,name) => root.locator('[data-ach-'+name+']');
const failures = [];
const probeFilter=process.env.ACH_BROWSER_UX_FILTER||'';
let selectedProbes=0;
async function screenshot(page,name) {
    if(!name.startsWith('failure-'))await fieldGeometry(page,name);
    if (!process.env.ACH_UI_EVIDENCE_DIR) return;
    fs.mkdirSync(process.env.ACH_UI_EVIDENCE_DIR,{recursive:true});
    await page.screenshot({path:path.join(process.env.ACH_UI_EVIDENCE_DIR,name+'.jpg'),type:'jpeg',quality:65});
}
async function fits(page) {
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'Horizontal page overflow');
}
// Native themes may animate color, outline width and other interaction
// properties. Sample the settled state, without relaxing any assertions.
async function settleActionTransitions(element) {
    await element.evaluate(async e=>{
        getComputedStyle(e).outlineWidth;
        await Promise.all(e.getAnimations().filter(a=>a instanceof CSSTransition).map(a=>a.finished.catch(()=>{})));
    });
}
// Measure the real navigational/submit elements. Temporary text and width
// stress only their presentation; never replace navigation or submit semantics.
async function primaryGeometry(element,label,{explicit=false,multiline=false,busy=false}={}){
    await element.evaluate(()=>document.fonts.ready);
    await settleActionTransitions(element);
    const m=await element.evaluate(e=>{
        const s=getComputedStyle(e),r=e.getBoundingClientRect(),range=document.createRange();
        range.selectNodeContents(e);
        const text=range.getBoundingClientRect();
        const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
        const ctx=canvas.getContext('2d',{willReadFrequently:true});
        const rgb=color=>{ctx.clearRect(0,0,1,1);ctx.fillStyle=color;ctx.fillRect(0,0,1,1);return [...ctx.getImageData(0,0,1,1).data];};
        const lum=color=>rgb(color).slice(0,3).map(v=>v/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4)
            .reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0);
        const a=lum(s.color),b=lum(s.backgroundColor),pseudo=getComputedStyle(e,'::before');
        return {display:s.display,align:s.alignItems,justify:s.justifyContent,decoration:s.textDecorationLine,
            font:s.fontFamily,line:s.lineHeight,radius:s.borderRadius,color:rgb(s.color).join(','),background:rgb(s.backgroundColor).join(','),
            contrast:(Math.max(a,b)+.05)/(Math.min(a,b)+.05),filter:s.filter,opacity:s.opacity,
            border:s.borderStyle,borderColor:s.borderTopColor,shadow:s.boxShadow,
            width:r.width,height:r.height,lines:range.getClientRects().length,
            centerError:Math.abs((text.top+text.bottom-r.top-r.bottom)/2),
            fits:text.left>=r.left-1&&text.right<=r.right+1&&text.top>=r.top-1&&text.bottom<=r.bottom+1&&e.scrollWidth<=e.clientWidth+1,
            disabled:e.matches(':disabled'),spinner:pseudo.content!=='none'&&parseFloat(pseudo.width)>0,
            keyboard:e.matches(':focus-visible'),hovered:e.matches(':hover'),active:e.matches(':active'),outline:s.outlineStyle,outlineWidth:parseFloat(s.outlineWidth)};
    });
    assert.equal(m.display,'flex',label);
    assert.equal(m.align,'center',label);assert.equal(m.justify,'center',label);
    assert.equal(m.decoration,'none',label);
    assert.ok(m.height>=44&&m.fits&&m.centerError<=4,label+': geometry '+JSON.stringify(m));
    if(multiline)assert.ok(m.lines>1,label+': multiline case did not wrap');
    assert.ok(m.contrast>=4.5,label+': unreadable primary '+JSON.stringify(m));
    if(explicit){
        assert.equal(m.background,'255,255,255,255',label+': explicit palette lost');
        assert.equal(m.color,'0,0,0,255',label+': explicit foreground lost');
        assert.equal(m.radius,'17px',label+': explicit radius lost');
        assert.match(m.font,/ACHAccountLocal/,label+': explicit font lost');
        assert.equal(m.opacity,'1',label);assert.equal(m.filter,'none',label);
    }
    if(busy){
        assert.ok(m.disabled&&m.spinner,label+': loading indicator/lock missing');
        if(explicit)assert.equal(m.border,'dashed',label+': disabled state not differentiated');
    }
    return m;
}
async function primaryStates(page,element,locale,explicit){
    await element.waitFor();
    const before=await element.evaluate(e=>({text:e.textContent,width:e.style.inlineSize}));
    const result={};
    try{
        for(const multi of [false,true]){
            await element.evaluate((e,{multi,rtl})=>{
                e.style.inlineSize='220px';
                e.textContent=multi?(rtl?'ادامه دهید و تأیید شماره موبایل حساب کاربری خود را تکمیل کنید':'Continue and complete verification of your account mobile number'):(rtl?'ادامه':'Continue');
            },{multi,rtl:Boolean(locale)});
            await page.mouse.move(0,0);
            const normal=await primaryGeometry(element,'rest',{explicit,multiline:multi});
            await element.hover();
            const hover=await primaryGeometry(element,'hover',{explicit,multiline:multi});
            assert.ok(hover.hovered,'Hover state not observed');
            if(explicit)assert.notEqual(hover.borderColor,normal.borderColor,'Explicit hover lacks state differentiation');
            const box=await element.boundingBox();
            await page.mouse.move(box.x+box.width/2,box.y+box.height/2);
            await page.mouse.down();
            let active;
            try{
                active=await primaryGeometry(element,'active',{explicit,multiline:multi});
                assert.ok(active.active,'Active state not observed');
                if(explicit)assert.match(active.shadow,/inset/,'Explicit active state lacks feedback');
            }
            finally{await page.mouse.move(0,0);await page.mouse.up();}
            await page.keyboard.press('Tab');await element.focus();
            const keyboard=await primaryGeometry(element,'keyboard',{explicit,multiline:multi});
            assert.ok(keyboard.keyboard&&keyboard.outline==='solid'&&keyboard.outlineWidth>=2,'Primary keyboard focus lost');
            for(const state of [hover,active,keyboard]){
                assert.ok(Math.abs(normal.height-state.height)<=1,'Primary height shifted during interaction');
            }
            result[multi?'multi':'single']={normal,hover,active,keyboard};
            await element.evaluate(e=>e.blur());
        }
    }finally{await element.evaluate((e,before)=>{e.textContent=before.text;e.style.inlineSize=before.width;},before);}
    return result;
}
// Observe the actual success panel in the old document. A held navigation
// makes Playwright locators wait for the very navigation under test. Store
// only nonsecret DOM facts in this disposable same-origin browser session;
// never add a delay to the application's redirect or intercept its outcome.
async function observeLoginSuccess(page) {
    await page.evaluate(() => {
        const key='ach-fixture-login-success';
        sessionStorage.removeItem(key);
        const visible=node=>!!(node && node.getClientRects().length && getComputedStyle(node).visibility==='visible');
        const observer=new MutationObserver(()=>{
            const success=document.querySelector('[data-ach-success]');
            if(!visible(success))return;
            const title=success.querySelector('strong');
            const snapshot={title:title?.textContent||'',
                formVisible:visible(document.querySelector('[data-ach-accounts] [data-ach-form]')),
                methodsVisible:visible(document.querySelector('.ach-auth-methods')),
                codeCleared:!(document.querySelector('[data-ach-code]')?.value),
                nativeFormPresent:!!document.querySelector('form[data-ach-native-method=password]'),
                action:success.querySelector('a')?.textContent,primary:success.querySelector('a')?.classList.contains('ach-accounts-primary')};
            sessionStorage.setItem(key,JSON.stringify(snapshot));
            observer.disconnect();
        });
        observer.observe(document.body,{childList:true,subtree:true,attributes:true,characterData:true});
    });
}
async function loginSuccessObservation(page) {
    await page.locator('.woocommerce-MyAccount-navigation').waitFor();
    const state=await page.evaluate(()=>{
        const key='ach-fixture-login-success', raw=sessionStorage.getItem(key);
        sessionStorage.removeItem(key);return raw?JSON.parse(raw):null;
    });
    assert.ok(state,'No visible success panel observed before the actual redirect');
    assert.equal(state.title,'Sign-in successful.');
    assert.equal(state.action,'Continue');
    assert.equal(state.primary,true);
    return state;
}
// Exercise the real shared form and script with an inert, local response
// model. These are presentation checks, not authentication/mutation tests.
// No AJAX request is forwarded and only operation counts are retained.
async function stateView(page,surface,responses) {
    const url=base+'/fixture-state-view';
    const html=command('state-form',surface);
    await page.route(url,route=>route.fulfill({contentType:'text/html',body:'<!doctype html><html><body>'+html+'</body></html>'}));
    await page.goto(url);
    await page.evaluate(responses=>{
        window.fixtureStateCalls={};
        window.fetch=async (_url,options)=>{
            const operation=options.body.get('operation');
            const count=(window.fixtureStateCalls[operation]||0)+1;
            window.fixtureStateCalls[operation]=count;
            const sequence=responses[operation]||['unavailable'];
            const response=sequence[Math.min(count-1,sequence.length-1)];
            if(response==='unavailable')throw new Error('Synthetic response unavailable');
            return {ok:!response.error,json:async()=>response.error?
                {success:false,data:{code:response.error,message:'Synthetic unconfirmed outcome'}}:
                {success:true,data:response}};
        };
    },responses);
    await page.addScriptTag({path:path.join(__dirname,'../assets/accounts.js')});
    return page.locator('[data-ach-accounts]');
}
const presentationCapabilities={mobile_registration:true,first_link:true,email_reset:true,mobile_reset:true,
    email_enrollment:true,password_enrollment:true};
const presentationProfile={authenticated:true,native_session:true,qualified:true,recent_proof:true,
    can_link:true,phone_matches:true,mobile_verified:true,has_mobile:true,managed_account:true,
    masked_mobile:'+98 912 *** 0100',native_username:'fixture-display',recovery_email:'',
    capabilities:presentationCapabilities};
async function visibleInertField(field){
    const eye=field.locator('..').locator('[data-ach-password-visibility]');
    await field.fill('presentation-only sample text');
    await eye.click();
    assert.equal(await field.getAttribute('type'),'text');
    return eye;
}
async function emptyMaskedField(field,eye){
    assert.equal(await field.inputValue(),'');
    assert.equal(await field.getAttribute('type'),'password');
    assert.equal(await eye.getAttribute('aria-pressed'),'false');
}
async function probe(browser,label,fn) {
    if(probeFilter&&!label.includes(probeFilter))return;
    selectedProbes++;
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:390,height:844}});
    const page=await context.newPage();
    const exceptions=[];
    page.on('pageerror',e=>exceptions.push(e.message));
    try {
        await fn(page);
        assert.deepEqual(exceptions,[],'Browser exceptions');
        console.log('PASS: '+label);
    } catch(error) {
        failures.push(label+': '+error.message);
        console.error('FAIL: '+label+': '+error.message);
        await screenshot(page,'failure-'+label.replace(/\W+/g,'-')).catch(()=>{});
    } finally { await context.close(); }
}
async function assertPopupBusy(page,dialog) {
    const close=q(dialog,'popup-close');
    assert.equal(await close.isDisabled(),true,'Close remains actionable during settling request');
    const box=await close.boundingBox();
    assert.ok(box,'Close control is not visible');
    await page.mouse.click(box.x+box.width/2,box.y+box.height/2);
    assert.equal(await dialog.isVisible(),true,'Pointer dismissed a pending flow');
    await page.keyboard.press('Escape');
    assert.equal(await dialog.isVisible(),true,'Escape dismissed a pending flow');
}
async function profile(page) {
    const url=new URL(fixture.account);
    url.searchParams.set('ach_accounts_method','password');
    await page.goto(url.href);
    const form=page.locator('form[data-ach-native-method=password]');
    await form.locator('[name=username]').fill(fixture.login);
    await form.locator('[name=password]').fill(fixture.password);
    await form.locator('button[type=submit]').click();
    await page.locator('.woocommerce-MyAccount-navigation').waitFor({state:'visible'});
    await page.goto(fixture.profile);
    const root=page.locator('[data-surface=profile]');
    await q(root,'change').waitFor({state:'visible'});
    return root;
}
async function changeWithPassword(root) {
    await q(root,'change').click();
    await q(root,'password-change').click();
    await q(root,'password').waitFor({state:'visible'});
}
(async()=>{
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    try {
        await probe(browser,'cancel profile change restores verified identity and focus',async page=>{
            const root=await profile(page);
            const group=root.locator('.ach-profile-identity');
            assert.equal(await group.locator('[data-ach-current]').isVisible(),true);
            assert.equal(await group.locator('[data-ach-change].ach-accounts-secondary').isVisible(),true);
            await screenshot(page,'profile-verified');
            await fits(page);
            await changeWithPassword(root);
            await q(root,'mobile').fill(phone(2));
            await q(root,'password').fill(fixture.password);
            await q(root,'toggle-password').click();
            await q(root,'cancel-profile').click();
            assert.equal(await q(root,'form').isVisible(),false);
            assert.ok((await q(root,'password').inputValue())==='','Cancelled form retains credential');
            assert.equal(await q(root,'password').getAttribute('type'),'password');
            assert.equal(await q(root,'toggle-password').getAttribute('aria-pressed'),'false');
            assert.equal(await q(root,'change').evaluate(e=>e===document.activeElement),true,'Focus lost on cancel');
            await changeWithPassword(root);
            assert.ok((await q(root,'password').inputValue())==='','Reopened form retains credential');
            assert.equal(await q(root,'toggle-password').getAttribute('aria-pressed'),'false');
        });

        await probe(browser,'multiple embeds and popup close restore independent drafts',async page=>{
            await page.goto(fixture.shortcode);
            const embeds=page.locator('[data-ach-embedded]');
            assert.equal(await embeds.count(),3);
            const first=embeds.nth(0),last=embeds.nth(2);
            await q(first,'mobile').waitFor();
            await fieldGeometry(page,'empty embedded login',{required:true});
            await q(last,'mobile').fill(phone(3));
            await q(first,'mobile').fill(phone(4));
            const open=page.locator('[data-ach-popup-open]');
            await open.click();
            await page.locator('dialog[open]').waitFor();
            await screenshot(page,'popup-mobile');
            await fits(page);
            await page.keyboard.press('Escape');
            await page.locator('dialog').waitFor({state:'hidden'});
            assert.equal(await open.evaluate(e=>e===document.activeElement),true,'Popup focus not restored');
            const switchPassword=async()=> {
                await first.locator('a[data-ach-native-link],a[data-ach-method]').filter({hasText:'Sign in with password'}).first().click();
                await first.locator('form[data-ach-native-method=password]').waitFor();
            };
            const switchMobile=async()=>{
                await first.locator('a[data-ach-method]').filter({hasText:'Sign in with mobile'}).click();
                await q(first,'mobile').waitFor();
            };
            await switchPassword();
            assert.equal(await q(last,'mobile').inputValue(),phone(3));
            await switchMobile();
            assert.equal(await q(first,'mobile').inputValue(),phone(4));
            await fieldGeometry(page,'restored embedded value',{required:true});
            await q(first,'mobile').fill('');
            await switchPassword();
            await switchMobile();
            assert.equal(await q(first,'mobile').inputValue(),'','Cleared mobile draft resurrected');
            await fieldGeometry(page,'cleared embedded value',{required:true});
            const ids=await embeds.evaluateAll(items=>items.flatMap(e=>[...e.querySelectorAll('[id]')].map(n=>n.id)));
            assert.equal(new Set(ids).size,ids.length,'Duplicate embedded control IDs');
            await fits(page);
        });

        await probe(browser,'popup dismissal clears shared and native passwords while preserving safe drafts',async page=>{
            await page.goto(fixture.shortcode);
            const open=page.locator('[data-ach-popup-open]');
            const dialog=page.locator('dialog');
            const close=q(dialog,'popup-close');
            const root=q(dialog,'accounts');
            const sibling=page.locator('[data-ach-embedded]').first();
            await q(sibling,'mobile').fill(phone(3));
            const openPopup=async()=>{await open.click();await dialog.waitFor();};
            const closePopup=async escape=>{
                if(escape)await page.keyboard.press('Escape');else await close.click();
                await dialog.waitFor({state:'hidden'});
                assert.ok(await open.evaluate(e=>e===document.activeElement),'Popup focus not restored');
            };
            await openPopup();
            await q(root,'recover').click();
            await q(root,'login').fill(fixture.login);
            await q(root,'mobile').fill(phone(7));
            await q(root,'password').fill(fixture.password);
            await q(root,'toggle-password').click();
            assert.equal(await q(root,'password').getAttribute('type'),'text');
            await closePopup(false);
            assert.ok(await q(root,'password').inputValue()==='','Dismissed linking password remains');
            await openPopup();
            assert.equal(await q(root,'password').getAttribute('type'),'password');
            assert.equal(await q(root,'toggle-password').getAttribute('aria-pressed'),'false');
            assert.equal(await q(root,'mobile').inputValue(),phone(7));
            assert.equal(await q(root,'login').inputValue(),fixture.login);
            await q(root,'password').fill(fixture.password);
            await q(root,'toggle-password').click();
            await closePopup(true);
            await openPopup();
            assert.ok(await q(root,'password').inputValue()==='','Escape retains linking password');
            assert.equal(await q(root,'password').getAttribute('type'),'password');
            await q(root,'login').fill('');
            await q(root,'mobile').fill('');
            await closePopup(false);
            await openPopup();
            assert.equal(await q(root,'login').inputValue(),'');
            assert.equal(await q(root,'mobile').inputValue(),'');
            await q(root,'recover').click();
            await dialog.locator('a[data-ach-native-link],a[data-ach-method]').filter({hasText:'Sign in with password'}).first().click();
            const native=dialog.locator('form[data-ach-native-method=password]');
            await native.waitFor();
            const credential=native.locator('[autocomplete=current-password]');
            const visibility=q(native,'password-visibility');
            await native.locator('[autocomplete=username]').fill(fixture.login);
            for(const escape of [false,true]){
                await credential.fill(fixture.password);
                await visibility.click();
                assert.equal(await credential.getAttribute('type'),'text');
                await closePopup(escape);
                assert.ok(await credential.inputValue()==='','Dismissed native password remains');
                await openPopup();
                assert.equal(await credential.getAttribute('type'),'password');
                assert.equal(await visibility.getAttribute('aria-pressed'),'false');
                assert.equal(await native.locator('[autocomplete=username]').inputValue(),fixture.login);
            }
            await native.locator('[autocomplete=username]').fill('');
            await closePopup(false);
            await openPopup();
            assert.equal(await native.locator('[autocomplete=username]').inputValue(),'');
            await closePopup(true);
            assert.equal(await q(sibling,'mobile').inputValue(),phone(3));
        });

        await probe(browser,'popup native navigation and login settle before dismissal',async page=>{
            await page.goto(fixture.shortcode);
            const dialog=page.locator('dialog');
            const open=page.locator('[data-ach-popup-open]');
            await open.click();
            const nativeLink=dialog.locator('a[data-ach-native-link],a[data-ach-method]').filter({hasText:'Sign in with password'}).first();
            const nativeRequest=req=>new URL(req.url()).searchParams.get('ach_accounts_method')==='password';
            await duringRequest(page,req=>req.method()==='GET'&&nativeRequest(req),()=>nativeLink.click(),async()=>{
                await assertPopupBusy(page,dialog);
                await screenshot(page,'popup-method-loading');
            });
            const form=dialog.locator('form[data-ach-native-method=password]');
            await form.waitFor();
            await form.locator('[name=username]').fill(fixture.login);
            await form.locator('[name=password]').fill('fixture-wrong-password');
            await q(form,'password-visibility').click();
            await duringRequest(page,req=>req.method()==='POST'&&nativeRequest(req),()=>form.locator('button[type=submit]').click(),()=>assertPopupBusy(page,dialog));
            await dialog.getByText('Invalid credentials.',{exact:true}).waitFor();
            await q(dialog,'popup-close').click();
            await dialog.waitFor({state:'hidden'});
            assert.ok(await open.evaluate(e=>e===document.activeElement),'Popup focus not restored after rejected login');
            await open.click();
            assert.ok(await form.locator('[name=password]').inputValue()==='','Submitted credential retained');
            await form.locator('[name=username]').fill(fixture.login);
            await form.locator('[name=password]').fill(fixture.password);
            await duringRequest(page,req=>req.method()==='POST'&&nativeRequest(req),()=>form.locator('button[type=submit]').click(),()=>assertPopupBusy(page,dialog));
            await page.waitForFunction(()=>document.body.classList.contains('logged-in'));
        });

        await probe(browser,'popup pending OTP issue and completion keep the interaction visible',async page=>{
            await page.goto(fixture.shortcode);
            const dialog=page.locator('dialog');
            const root=q(dialog,'accounts');
            const open=page.locator('[data-ach-popup-open]');
            const operation=req=>new URLSearchParams(req.postData()||'').get('operation');
            let issues=0,completions=0;
            page.on('request',req=>{
                if(operation(req)==='issue')issues++;
                if(operation(req)==='complete')completions++;
            });
            await open.click();
            await q(root,'mobile').fill(phone(9));
            await duringRequest(page,req=>operation(req)==='issue',()=>q(root,'submit').click(),async()=>{
                await assertPopupBusy(page,dialog);
                await screenshot(page,'popup-otp-loading');
            });
            await q(root,'code').waitFor();
            await q(dialog,'popup-close').click();
            await dialog.waitFor({state:'hidden'});
            await open.click();
            assert.equal(issues,1);
            const record=JSON.parse(fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8'));
            assert.ok([phone(9),'+98'+phone(9).slice(1)].includes(record.mobile),'Unexpected fixture delivery');
            await q(root,'code').fill(record.code);
            await duringRequest(page,req=>operation(req)==='complete',()=>q(root,'submit').click(),()=>assertPopupBusy(page,dialog));
            await page.waitForFunction(()=>document.body.classList.contains('logged-in'));
            assert.equal(issues,1,'Unexpected resend');
            assert.equal(completions,1,'Unexpected completion replay');
        });

        await probe(browser,'nonmodal fallback Close and Escape clear credentials',async page=>{
            await page.addInitScript(()=>{
                Object.defineProperty(HTMLDialogElement.prototype,'showModal',{value:undefined,configurable:true});
                Object.defineProperty(HTMLDialogElement.prototype,'close',{value:undefined,configurable:true});
            });
            await page.goto(fixture.shortcode);
            const open=page.locator('[data-ach-popup-open]');
            const dialog=page.locator('dialog');
            const root=q(dialog,'accounts');
            await open.click();
            assert.equal(await dialog.getAttribute('data-ach-popup-fallback'),'');
            assert.equal(await dialog.evaluate(e=>getComputedStyle(e).position),'relative');
            assert.ok(await q(dialog,'popup-close').evaluate(e=>e===document.activeElement),'Fallback did not receive focus');
            await fits(page);
            await q(root,'recover').click();
            await q(root,'login').fill(fixture.login);
            for(const escape of [false,true]){
                await q(root,'password').fill(fixture.password);
                await q(root,'toggle-password').click();
                if(escape)await page.keyboard.press('Escape');else await q(dialog,'popup-close').click();
                await dialog.waitFor({state:'hidden',timeout:3000});
                assert.ok(await q(root,'password').inputValue()==='','Fallback retained password');
                assert.ok(await open.evaluate(e=>e===document.activeElement),'Fallback focus not restored');
                await open.click();
                assert.equal(await q(root,'password').getAttribute('type'),'password');
                assert.equal(await q(root,'toggle-password').getAttribute('aria-pressed'),'false');
                assert.equal(await q(root,'login').inputValue(),fixture.login);
            }
        });

        await probe(browser,'popup resumes the same OTP and reset continuation without retaining secrets or resending',async page=>{
            await page.goto(fixture.shortcode);
            const open=page.locator('[data-ach-popup-open]');
            const dialog=page.locator('dialog');
            const root=q(dialog,'accounts');
            let issues=0;
            page.on('request',req=>{
                if(new URLSearchParams(req.postData()||'').get('operation')==='issue')issues++;
            });
            const codeFor=mobile=>{
                const record=JSON.parse(fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8'));
                assert.ok([mobile,'+98'+mobile.slice(1)].includes(record.mobile),'Unexpected fixture delivery');
                return record.code;
            };
            await open.click();
            await q(root,'mobile').fill(phone(1));
            await q(root,'submit').click();
            await q(root,'code').waitFor();
            const code=codeFor(phone(1));
            await q(root,'code').fill(code);
            await page.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden'});
            assert.ok(await q(root,'code').inputValue()==='','Dismissed OTP remains');
            await open.click();
            assert.equal(await q(root,'code').isVisible(),true);
            assert.equal(issues,1,'Popup dismissal resent OTP');
            await q(dialog,'popup-close').click();
            await dialog.waitFor({state:'hidden'});
            // Expiry continues while the presentation is closed. Reopening
            // must not extend the challenge or issue another code.
            await page.waitForFunction(()=>document.querySelector('dialog [data-ach-status]')?.textContent.includes('The code has expired'),{},{timeout:30000});
            await open.click();
            assert.equal(await q(root,'submit').isDisabled(),true);
            assert.equal(await q(root,'resend').isEnabled(),true);
            assert.equal(issues,1,'Expired hidden challenge was silently resent');
            // A password reset has its own purpose.
            await q(root,'edit').click();
            await q(root,'reset').click();
            await dialog.locator('[data-initial-purpose=password_reset]').waitFor();
            assert.equal(await dialog.getByText('Reset by email',{exact:true}).isVisible(),true);
            await q(root,'mobile').fill(phone(1));
            await q(root,'submit').click();
            await q(root,'code').waitFor();
            await q(root,'code').fill(codeFor(phone(1)));
            await q(root,'submit').click();
            await q(root,'reset-new').waitFor();
            const next='fixture-only-popup-reset-value-456';
            await q(root,'reset-new').fill(next);
            await q(root,'reset-confirm').fill(next);
            await q(dialog,'popup-close').click();
            await dialog.waitFor({state:'hidden'});
            assert.ok(await q(root,'reset-new').inputValue()==='','Dismissed new password remains');
            assert.ok(await q(root,'reset-confirm').inputValue()==='','Dismissed confirmation remains');
            await open.click();
            assert.equal(await q(root,'reset-new').isVisible(),true,'Valid continuation discarded');
            assert.equal(issues,2,'Popup reset continuation triggered another send');
            await q(root,'reset-new').fill(next);
            await q(root,'reset-confirm').fill(next);
            await duringRequest(page,req=>new URLSearchParams(req.postData()||'').get('operation')==='reset_password',
                ()=>q(root,'submit').click(),()=>assertPopupBusy(page,dialog));
            await q(root,'success').waitFor();
            assert.equal(issues,2);
            assert.match(await q(root,'success-title').innerText(),/password was reset/);
        });

        await probe(browser,'delivery failure and explicit resend preserve the mobile entry',async page=>{
            try {
                command('sms','failed');
                await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]');
                await q(root,'mobile').fill(phone(5));
                await q(root,'submit').click();
                await q(root,'status').filter({hasText:'The code could not be sent'}).waitFor();
                assert.equal(await q(root,'status').getAttribute('data-feedback'),'error');
                assert.equal(await q(root,'status').getAttribute('data-error'),'1');
                assert.equal(await q(root,'description').isVisible(),false);
                assert.equal(await q(root,'current').isVisible(),true);
                assert.equal(await q(root,'code').isVisible(),false);
                await screenshot(page,'delivery-failed');
                command('sms','accepted');
                await q(root,'resend').click();
                await q(root,'code').waitFor({state:'visible'});
                await screenshot(page,'delivery-code');
                await q(root,'edit').click();
                assert.equal(await q(root,'mobile').inputValue(),phone(5));
                assert.equal(await q(root,'mobile').evaluate(e=>e===document.activeElement),true);
            } finally { command('sms','accepted'); }
        });

        await probe(browser,'uncertain delivery remains actionable and expiry disables verification',async page=>{
            try {
                command('sms','uncertain');
                await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]');
                await q(root,'mobile').fill(phone(6));
                await q(root,'submit').click();
                await q(root,'status').filter({hasText:'The message may have been sent'}).waitFor();
                assert.equal(await q(root,'status').getAttribute('data-feedback'),'warning');
                assert.equal(await q(root,'status').getAttribute('data-error'),'0');
                assert.equal(await q(root,'description').isVisible(),false);
                await q(root,'code').waitFor({state:'visible'});
                await screenshot(page,'delivery-uncertain');
                await q(root,'status').filter({hasText:'The code has expired'}).waitFor({timeout:30000});
                assert.equal(await q(root,'status').getAttribute('data-feedback'),'error');
                assert.equal(await q(root,'submit').isDisabled(),true);
                assert.equal(await q(root,'resend').isEnabled(),true);
                await screenshot(page,'delivery-expired');
            } finally { command('sms','accepted'); }
        });

        await probe(browser,'invalid phone, lost issue response, exact retry and OTP success feedback',async page=>{
            await page.goto(fixture.account);
            const root=page.locator('[data-ach-accounts]');
            await q(root,'mobile').fill('invalid');
            await q(root,'submit').click();
            await q(root,'status').filter({hasText:/mobile/i}).waitFor();
            assert.equal(await q(root,'status').getAttribute('data-feedback'),'error');
            await screenshot(page,'invalid-mobile');
            await q(root,'mobile').fill(phone(10));
            let lost=false;
            const handler=async route=>{
                if(!lost&&new URLSearchParams(route.request().postData()||'').get('operation')==='issue'){
                    lost=true;
                    const response=await route.fetch();
                    assert.equal(response.ok(),true);
                    await route.abort('failed');
                }else await route.continue();
            };
            await page.route('**/admin-ajax.php',handler);
            await q(root,'submit').click();
            await q(root,'status').filter({hasText:'The request result is uncertain.'}).waitFor();
            assert.equal(await q(root,'status').getAttribute('data-feedback'),'warning');
            assert.equal(await q(root,'submit').innerText(),'Retry request');
            assert.equal(await q(root,'mobile').inputValue(),phone(10));
            assert.equal(await q(root,'mobile').evaluate(e=>e.readOnly),true);
            await screenshot(page,'issue-response-lost');
            await page.unroute('**/admin-ajax.php',handler);
            const record=fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8');
            await q(root,'submit').click();
            await q(root,'code').waitFor();
            assert.equal(fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8'),record,'Exact issue retry generated another code');
            await q(root,'code').fill(JSON.parse(record).code);
            await observeLoginSuccess(page);
            await q(root,'submit').click();
            const observed=await loginSuccessObservation(page);
            assert.equal(observed.formVisible,false);
            assert.equal(observed.methodsVisible,false);
            assert.equal(observed.codeCleared,true);
        });

        await probe(browser,'profile first binding needs no repeated password; established replacement needs existing proof',async page=>{
            const account=JSON.parse(command('unbound-profile-fixture'));
            const passwordUrl=new URL(fixture.account);passwordUrl.searchParams.set('ach_accounts_method','password');
            async function openProfile(){
                await page.goto(passwordUrl.href);
                const form=page.locator('form[data-ach-native-method=password]');
                await form.locator('[name=username]').fill(account.login);
                await form.locator('[name=password]').fill(account.password);
                await form.locator('button[type=submit]').click();
                await page.locator('.woocommerce-MyAccount-navigation').waitFor();
                await page.goto(fixture.profile);
                return page.locator('[data-surface=profile]');
            }
            async function completeCode(root,number,stage){
                // Observe the real issue result, not only the visibility of
                // the next field. Keep diagnostic output free of OTP/tickets.
                const [response]=await Promise.all([
                    page.waitForResponse(response=>{
                        const request=response.request();
                        const params=new URLSearchParams(request.postData()||'');
                        return request.method()==='POST' && params.get('action')==='ach_wp_accounts' &&
                            params.get('operation')==='issue';
                    }),
                    q(root,'submit').click(),
                ]).catch(error=>{throw new Error(stage+': issue response missing: '+error.message);});
                const issued=await response.json();
                assert.equal(issued.success,true,stage+': issue HTTP '+response.status()+' '+(issued.success?'':issued.data?.code||'unknown'));
                assert.equal(issued.data.state,'accepted',stage+': synthetic SMS not accepted');
                assert.ok(Number.isInteger(issued.data.retry_after)&&issued.data.retry_after>=0,stage+': invalid cooldown response');
                // This is the existing server-provided resend deadline,
                // shared by all purposes for the same normalized mobile.
                const readyAt=Date.now()+issued.data.retry_after*1000;
                await q(root,'code').waitFor();
                const record=JSON.parse(fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8'));
                assert.ok([number,'+98'+number.slice(1)].includes(record.mobile),stage+': wrong synthetic mobile proof destination');
                await q(root,'code').fill(record.code);
                await q(root,'submit').click();
                return readyAt;
            }
            let root=await openProfile();
            await q(root,'verify-profile').click();
            assert.equal(await q(root,'password').isVisible(),false);
            await q(root,'mobile').fill(phone(11));
            await screenshot(page,'profile-first-bind');
            const readyAt=await completeCode(root,phone(11),'first binding');
            await q(root,'success').waitFor();
            assert.equal(await q(root,'success-title').innerText(),'Mobile number verified.');
            await screenshot(page,'profile-first-bind-success');
            await page.context().clearCookies();
            root=await openProfile();
            await q(root,'change').click();
            assert.equal(await q(root,'mobile').isVisible(),false,'Replacement should first verify the existing number');
            assert.equal(await q(root,'password').isVisible(),false,'Default replacement should use existing mobile proof');
            // Native logout/login can finish before the first SMS cooldown.
            // Wait only for the remaining real deadline; never retry a
            // rejected issue or weaken the verification policy.
            await page.waitForFunction(at=>Date.now()>=at,readyAt);
            await completeCode(root,phone(11),'existing identity proof');
            await q(root,'mobile').waitFor({state:'visible'});
            assert.equal(await q(root,'password').isVisible(),false);
            await q(root,'mobile').fill(phone(13));
            await screenshot(page,'profile-replacement-after-proof');
            await completeCode(root,phone(13),'replacement identity');
            await q(root,'success').waitFor();
            assert.ok(await q(root,'success-profile').evaluate(e=>e.classList.contains('ach-accounts-secondary')));
            await q(root,'success-profile').click();
            await q(root,'change').waitFor();
            assert.ok((await q(root,'current').innerText()).includes(phone(13).slice(-4)));
        });

        await probe(browser,'presentation-only unknown start clears and masks sensitive input without issuing',async page=>{
            const guest={authenticated:false,registration_allowed:true,capabilities:presentationCapabilities};
            const root=await stateView(page,'login',{status:[guest],start:['unavailable']});
            await q(root,'recover').click();
            await q(root,'mobile').fill('09120000100');
            await q(root,'login').fill('fixture-display');
            const field=q(root,'password'),eye=await visibleInertField(field);
            await q(root,'submit').click();
            await q(root,'status').filter({hasText:'The request result is uncertain.'}).waitFor();
            await emptyMaskedField(field,eye);
            assert.equal(await q(root,'status').getAttribute('data-feedback'),'warning');
            assert.equal(await q(root,'mobile').inputValue(),'09120000100');
            assert.equal(await q(root,'login').inputValue(),'fixture-display');
            assert.equal(await page.evaluate(()=>window.fixtureStateCalls.issue||0),0);
        });

        for(const response of ['unavailable',{error:'password_update_failed'}]){
            await probe(browser,'presentation-only unknown password enrollment '+JSON.stringify(response),async page=>{
                const root=await stateView(page,'profile',{status:[presentationProfile],recovery_password:[response]});
                await q(root,'recovery').locator('summary').click();
                const first=q(root,'new-password'),second=q(root,'confirm-password');
                const firstEye=await visibleInertField(first),secondEye=await visibleInertField(second);
                const button=q(root,'recovery-password').locator('button[type=submit]');
                await button.click();
                await q(root,'recovery-status').filter({hasText:'The password change could not be confirmed'}).waitFor();
                assert.equal(await q(root,'recovery-status').getAttribute('data-feedback'),'warning');
                await emptyMaskedField(first,firstEye);await emptyMaskedField(second,secondEye);
                assert.equal(await button.isDisabled(),true);
                await q(root,'retry').click();
                await page.waitForFunction(()=>!document.querySelector('[data-ach-recovery-password] button[type=submit]').disabled);
                assert.equal(await page.evaluate(()=>window.fixtureStateCalls.recovery_password),1);
            });
        }

        for(const response of ['unavailable',{error:'email_send_failed'}]){
            await probe(browser,'presentation-only unconfirmed email '+JSON.stringify(response),async page=>{
                const root=await stateView(page,'profile',{status:[presentationProfile],recovery_email:[response]});
                await q(root,'recovery').locator('summary').click();
                const email=q(root,'email'),button=q(root,'recovery-email').locator('button[type=submit]');
                await email.fill('presentation@example.invalid');
                await button.click();
                await q(root,'recovery-status').filter({hasText:'Delivery could not be confirmed'}).waitFor();
                assert.equal(await q(root,'recovery-status').getAttribute('data-feedback'),'warning');
                assert.equal(await button.isDisabled(),true);
                await q(root,'retry').click();
                await page.waitForFunction(()=>!document.querySelector('[data-ach-recovery-email] button[type=submit]').disabled);
                assert.equal(await email.inputValue(),'presentation@example.invalid');
                assert.equal(await page.evaluate(()=>window.fixtureStateCalls.recovery_email),1);
            });
        }

        for(const observed of ['unavailable','old','recent']){
            await probe(browser,'presentation-only step-up reconciliation '+observed,async page=>{
                const old={...presentationProfile,recent_proof:false,can_link:false};
                const next=observed==='recent'?presentationProfile:observed==='old'?old:'unavailable';
                const root=await stateView(page,'profile',{
                    status:[old,next],start:[{ticket:'inert-fixture-ticket',masked_mobile:old.masked_mobile}],
                    issue:[{state:'accepted',expires_in:60,retry_after:2}],complete:['unavailable']
                });
                await q(root,'change').click();
                await q(root,'submit').click();
                await q(root,'code').waitFor();
                await q(root,'code').fill('000000');
                await q(root,'submit').click();
                if(observed==='recent'){
                    await q(root,'mobile').waitFor({state:'visible'});
                    assert.equal(await q(root,'password').isVisible(),false);
                }else{
                    await q(root,'status').filter({hasText:'The verification result could not be confirmed'}).waitFor();
                    assert.equal(await q(root,'form').isVisible(),false);
                    assert.equal(await q(root,'success').isVisible(),false);
                    assert.equal(await q(root,'status').getAttribute('data-feedback'),'warning');
                }
                assert.equal(await q(root,'code').inputValue(),'');
                assert.equal(await page.evaluate(()=>window.fixtureStateCalls.complete),1);
                assert.equal(await page.evaluate(()=>window.fixtureStateCalls.issue),1);
            });
        }

        for(const initial of [true,false]){
            for(const unavailable of [false,true]){
                const label=(initial?'initial binding':'replacement')+(unavailable?' unavailable then current status':' current status');
                await probe(browser,'presentation-only uncertain profile cancellation '+label,async page=>{
                    const old=initial?{...presentationProfile,has_mobile:false,mobile_verified:false,
                        qualified:false,recent_proof:false,masked_mobile:''}:
                        {...presentationProfile,recent_proof:false,can_link:false};
                    const observed={...presentationProfile,masked_mobile:'+98 912 *** 0200'};
                    const responses=[old,'unavailable',...(unavailable?['unavailable']:[]),observed];
                    const root=await stateView(page,'profile',{
                        status:responses,
                        start:[{ticket:'inert-fixture-ticket',masked_mobile:observed.masked_mobile}],
                        issue:[{state:'accepted',expires_in:60,retry_after:2}],complete:['unavailable']
                    });
                    let eye;
                    const field=q(root,'password');
                    if(initial)await q(root,'verify-profile').click();
                    else{
                        await q(root,'change').click();
                        await q(root,'password-change').click();
                        eye=await visibleInertField(field);
                    }
                    await q(root,'mobile').fill('09120000200');
                    await q(root,'submit').click();
                    await q(root,'code').waitFor();
                    await q(root,'code').fill('000000');
                    await q(root,'submit').click();
                    const status=q(root,'status'),cancel=q(root,'cancel-profile'),retry=q(root,'retry');
                    const assertUnresolved=async()=>{
                        await status.filter({hasText:'The verification result could not be confirmed'}).waitFor();
                        assert.equal(await status.getAttribute('data-feedback'),'warning');
                        for(const name of ['current','description','form','change','verify-profile','recovery','enroll','success']){
                            assert.equal(await q(root,name).isVisible(),false,'Unresolved profile exposed '+name);
                        }
                        assert.equal(await retry.isVisible(),true);
                        assert.equal(await retry.isEnabled(),true);
                        assert.equal(await retry.evaluate(e=>e===document.activeElement),true);
                    };
                    await assertUnresolved();
                    await cancel.click();
                    // Await the read-only status refresh and settled UI.
                    await page.waitForFunction(()=>window.fixtureStateCalls.status===3&&
                        document.querySelector('[data-ach-accounts]').dataset.achBusy==='0');
                    if(unavailable){
                        await assertUnresolved();
                        await retry.click();
                        await page.waitForFunction(()=>window.fixtureStateCalls.status===4&&
                            document.querySelector('[data-ach-accounts]').dataset.achBusy==='0');
                    }
                    await q(root,'current').waitFor({state:'visible'});
                    assert.equal(await q(root,'current').locator('bdi').textContent(),observed.masked_mobile);
                    assert.equal(await q(root,'identity-icon').getAttribute('data-verified'),'1');
                    assert.equal(await q(root,'change').isVisible(),true);
                    assert.equal(await status.textContent(),'');
                    assert.equal(await retry.isVisible(),false);
                    assert.equal(await cancel.isVisible(),false);
                    if(!unavailable)assert.equal(await q(root,'change').evaluate(e=>e===document.activeElement),true);
                    assert.equal(await q(root,'code').inputValue(),'');
                    assert.equal(await field.inputValue(),'');
                    assert.equal(await field.getAttribute('type'),'password');
                    if(eye)await emptyMaskedField(field,eye);
                    assert.deepEqual(await page.evaluate(()=>window.fixtureStateCalls),
                        {status:unavailable?4:3,start:1,issue:1,complete:1});
                });
            }
        }

        // Controlled font scale on the real native guest document. A wide
        // layout separates ordinary density from translated label wrapping.
        for(const locale of process.env.ACH_TEST_PERSIAN==='1'?['','fa_IR']:['']){
            command('locale',locale);
            try{
                await probe(browser,'owned link states and native typography '+(locale||'en_US'),async page=>{
                    const language=locale||'en_US';
                    const wcUrl=new URL(fixture.account);wcUrl.searchParams.set('ach_accounts_method','password');
                    const wpUrl=new URL(base+'/wp-login.php');wpUrl.searchParams.set('ach_accounts_method','password');
                    const style=element=>element.evaluate(e=>{
                        const s=getComputedStyle(e);
                        const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
                        const c=canvas.getContext('2d');c.fillStyle=s.color;c.fillRect(0,0,1,1);
                        return {font:s.fontFamily,color:[...c.getImageData(0,0,1,1).data].slice(0,3).join(','),decoration:s.textDecorationLine,outline:s.outlineStyle,
                            outlineWidth:parseFloat(s.outlineWidth),visible:e.matches(':focus-visible')};
                    });
                    command('typography','on');
                    try {
                        for(const [kind,url] of [['wc',wcUrl],['wp',wpUrl]]){
                            await page.goto(url.href);
                            const shell=page.locator('.ach-auth-shell');
                            await shell.waitFor();
                            const anchor=shell.locator('a.ach-accounts-native[data-ach-method]');
                            const method=shell.locator('.ach-auth-methods a').first();
                            const field=shell.locator('form input[autocomplete=username]');
                            const primary=shell.locator('form .ach-accounts-primary');
                            assert.match((await style(shell)).font,/monospace/);
                            for(const control of [anchor,method,field,primary])assert.equal((await style(control)).font,(await style(shell)).font,'Missing shared font inheritance');
                            // A pointer can remain over the same link coordinates
                            // after navigation to the next document. Explicitly
                            // establish the resting state before sampling it.
                            await page.mouse.move(0,0);
                            await settleActionTransitions(anchor);
                            assert.equal(await anchor.evaluate(e=>e.matches(':hover')),false);
                            const normal=await style(anchor);
                            assert.equal(normal.decoration,'none');
                            await anchor.hover();
                            await settleActionTransitions(anchor);
                            assert.equal(await anchor.evaluate(e=>e.matches(':hover')),true);
                            const hover=await style(anchor);
                            assert.equal(hover.decoration,'none');
                            assert.notEqual(normal.color,hover.color,'No hover color change');
                            const rgb=v=>v.match(/\d+(?:\.\d+)?/g).slice(0,3).map(Number);
                            const a=rgb(normal.color),b=rgb(hover.color);
                            assert.ok(a.reduce((sum,x,i)=>sum+Math.abs(x-b[i]),0)>45,'Hover color is imperceptibly close to resting text');
                            await screenshot(page,'actions-'+kind+'-'+language+'-hover');
                            // Real keyboard navigation. A pointer-focused link must
                            // have no outline; keyboard focus retains its own ring.
                            await page.mouse.move(1,1);
                            await page.keyboard.press('Tab');
                            for(let i=0;i<18&&!await anchor.evaluate(e=>e===document.activeElement);i++)await page.keyboard.press('Tab');
                            assert.equal(await anchor.evaluate(e=>e===document.activeElement),true,'Keyboard could not reach link');
                            await settleActionTransitions(anchor);
                            const keyboard=await style(anchor);
                            assert.equal(keyboard.visible,true);
                            assert.ok(keyboard.outline!=='none'&&keyboard.outlineWidth>=2);
                            assert.equal(keyboard.decoration,'none');
                            await screenshot(page,'actions-'+kind+'-'+language+'-keyboard');
                            // Test a new pointer focus from a different element.
                            // Native focus-visible may retain an existing keyboard ring.
                            await field.focus();
                            const box=await anchor.boundingBox();
                            await page.mouse.move(box.x+box.width/2,box.y+box.height/2);
                            await page.mouse.down();
                            try{
                                await settleActionTransitions(anchor);
                                assert.equal((await style(anchor)).outline,'none','Pointer has a redundant focus outline');
                                await screenshot(page,'actions-'+kind+'-'+language+'-pointer');
                            }finally{await page.mouse.up();}
                            await page.locator('form[data-ach-native-method=reset-email], [data-initial-purpose=password_reset]').first().waitFor();
                        }
                    }finally{command('typography','off');}
                });
                await probe(browser,'navigation recovery link '+(locale||'en_US'),async page=>{
                    // A failed method GET and an inert, intercepted native form
                    // response exercise the actual controller without sending
                    // credentials or repeating a mutation on the fixture server.
                    const language=locale||'en_US';
                    for(const kind of ['standalone','popup']){
                        const popup=kind==='popup';
                        let shell,trigger,target,expected;
                        if(popup){
                            await page.goto(fixture.shortcode);
                            await page.locator('[data-ach-popup-open]').click();
                            shell=page.locator('dialog [data-ach-embedded]');
                            await shell.locator('a[data-ach-native-link]').click();
                            const form=shell.locator('form[data-ach-native-method=password]');
                            await form.waitFor();
                            target=await form.evaluate(e=>e.action);
                            expected=await shell.evaluate(e=>e.dataset.achReturn);
                            await form.locator('[autocomplete=username]').fill('inert-fixture-input');
                            await form.locator('[autocomplete=current-password]').fill('inert-fixture-value');
                            trigger=form.locator('button[type=submit]');
                        }else{
                            const url=new URL(base+'/wp-login.php');url.searchParams.set('ach_accounts_method','password');
                            await page.goto(url.href);
                            shell=page.locator('[data-ach-auth-shell]');
                            trigger=shell.locator('a[data-ach-method].ach-accounts-native');
                            target=expected=await trigger.evaluate(e=>e.href);
                        }
                        const attempts=[],navigations=[];
                        // Intercept the controlled failure, never forward it.
                        // Observe the actual fallback at the request boundary
                        // even when it returns to the current host document.
                        await page.route(url=>url.origin===base,async route=>{
                            const req=route.request();
                            if(req.isNavigationRequest())navigations.push({url:req.url(),method:req.method()});
                            const nativePost=req.method()==='POST'&&new URL(req.url()).searchParams.has('ach_accounts_method');
                            if(!nativePost&&(req.url()!==target||(req.method()==='GET'&&req.isNavigationRequest())))return route.continue();
                            attempts.push(req.method());
                            await route.fulfill({status:503,contentType:'text/plain',body:'Controlled fixture response'});
                        });
                        try{
                            await trigger.click();
                            const notice=q(shell,'navigation-status');
                            const link=notice.locator('a');
                            await link.waitFor({state:'visible'});
                            assert.equal(await notice.getAttribute('role'),'status');
                            assert.equal(await notice.getAttribute('data-feedback'),popup?'warning':'error');
                            assert.equal(await link.innerText(),locale?'تلاش مجدد':'Try again');
                            assert.ok(await link.evaluate(e=>e.classList.contains('ach-accounts-native')&&
                                !e.hasAttribute('data-ach-method')&&!e.hasAttribute('data-ach-native-link')&&!e.hasAttribute('data-ach-reset')));
                            assert.equal(await link.evaluate(e=>e.href),expected);
                            assert.equal(new URL(expected).origin,base);
                            if(popup){
                                assert.equal(await shell.locator('form[data-ach-native-method=password]').isVisible(),false);
                            }
                            assert.deepEqual(attempts,[popup?'POST':'GET']);
                            const appearance=()=>link.evaluate(e=>{
                                const style=getComputedStyle(e);
                                const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
                                const ctx=canvas.getContext('2d');
                                const rgb=v=>{ctx.clearRect(0,0,1,1);ctx.fillStyle=v;ctx.fillRect(0,0,1,1);return [...ctx.getImageData(0,0,1,1).data].slice(0,3);};
                                const luminance=v=>v.map(n=>n/255).map(n=>n<=.04045?n/12.92:((n+.055)/1.055)**2.4).reduce((a,n,i)=>a+n*[.2126,.7152,.0722][i],0);
                                const color=rgb(style.color),bg=rgb(getComputedStyle(e.parentElement).backgroundColor);
                                const a=luminance(color),b=luminance(bg);
                                return {color,contrast:(Math.max(a,b)+.05)/(Math.min(a,b)+.05),weight:Number(style.fontWeight),
                                    display:style.display,decoration:style.textDecorationLine,outline:style.outlineStyle,
                                    outlineWidth:parseFloat(style.outlineWidth),shadow:style.boxShadow,
                                    keyboard:e.matches(':focus-visible'),hover:e.matches(':hover'),active:e.matches(':active')};
                            });
                            const readable=state=>{
                                assert.equal(state.decoration,'none');
                                assert.ok(state.contrast>=4.5,'Unreadable feedback action: '+JSON.stringify(state));
                            };
                            await page.mouse.move(0,0);await settleActionTransitions(link);
                            const resting=await appearance();readable(resting);
                            assert.equal(resting.hover,false);
                            assert.equal(resting.display,'block');assert.ok(resting.weight>=600);
                            await link.hover();await settleActionTransitions(link);
                            const hover=await appearance();readable(hover);
                            assert.equal(hover.hover,true);
                            assert.ok(resting.color.reduce((n,c,i)=>n+Math.abs(c-hover.color[i]),0)>45,'No distinct hover color');
                            await screenshot(page,'navigation-'+kind+'-'+language+'-hover');
                            await page.mouse.move(0,0);
                            for(let i=0;i<30&&!await link.evaluate(e=>e===document.activeElement);i++)await page.keyboard.press('Tab');
                            assert.equal(await link.evaluate(e=>e===document.activeElement),true,'Recovery link not keyboard reachable');
                            await settleActionTransitions(link);
                            const keyboard=await appearance();readable(keyboard);
                            assert.equal(keyboard.keyboard,true);
                            assert.equal(keyboard.outline,'solid');assert.ok(keyboard.outlineWidth>=2);
                            await screenshot(page,'navigation-'+kind+'-'+language+'-keyboard');
                            // Change focus before testing a fresh pointer activation.
                            await page.keyboard.press('Shift+Tab');
                            assert.equal(await link.evaluate(e=>e===document.activeElement),false);
                            await link.hover();await settleActionTransitions(link);
                            await page.mouse.down();
                            try{
                                await settleActionTransitions(link);
                                const active=await appearance();readable(active);
                                assert.equal(active.active,true);
                                assert.notDeepEqual(active.color,hover.color,'No distinct active treatment');
                                assert.equal(active.outline,'none');assert.equal(active.shadow,'none');
                                assert.deepEqual(attempts,[popup?'POST':'GET'],'Unexpected automatic request replay');
                                await screenshot(page,'navigation-'+kind+'-'+language+'-pointer');
                            }catch(error){
                                await page.mouse.move(0,0);await page.mouse.up();throw error;
                            }
                            assert.deepEqual(navigations,[],'Unexpected automatic navigation');
                            // Both actions must reach a fresh document. The
                            // standalone route requires an observed GET; returning
                            // to the existing popup host may load a new document
                            // without an observable network navigation event.
                            const before=await page.evaluate(()=>performance.timeOrigin);
                            await page.mouse.up();
                            await page.waitForFunction(old=>performance.timeOrigin!==old,before);
                            if(!popup||navigations.length)assert.deepEqual(navigations[0],{url:expected,method:'GET'});
                            assert.ok(navigations.every(r=>r.method==='GET'),'Unexpected native POST during recovery');
                            if(popup){
                                await page.waitForURL(expected);
                                await page.locator('dialog').waitFor({state:'hidden'});
                                assert.equal(await page.locator('[data-ach-navigation-status]').count(),0,'Stale uncertain status survived host return');
                            }
                            assert.deepEqual(attempts,[popup?'POST':'GET'],'Unexpected replay on recovery navigation');
                        }finally{await page.unrouteAll({behavior:'wait'});}
                    }
                });
                await probe(browser,'shared primary action geometry and isolated host focus '+(locale||'en_US'),async page=>{
                    const url=new URL(fixture.account);url.searchParams.set('ach_accounts_method','password');
                    await page.goto(url.href);
                    const root=page.locator('.ach-accounts').first();
                    const form=root.locator('form[data-ach-native-method=password]');
                    const primary=form.locator('.ach-accounts-primary');
                    const identifier=form.locator('[name=username]'),password=form.locator('[name=password]');
                    // Representative host rule: preserve the host's own input ring,
                    // even when the site declares it important and loads it late.
                    await page.addStyleTag({content:'input:focus-visible{outline:3px solid blue!important;outline-offset:-3px!important}'});
                    await form.locator('.ach-field label').first().click();
                    assert.equal(await identifier.evaluate(e=>e===document.activeElement),true);
                    await fieldGeometry(page,'host outline pointer',{required:true});
                    await page.keyboard.press('Tab');
                    assert.equal(await password.evaluate(e=>e===document.activeElement),true);
                    await fieldGeometry(page,'host outline keyboard',{required:true});
                    await password.focus();
                    await fieldGeometry(page,'host outline programmatic',{required:true});
                    // Compare the same native primary styling on the two semantic
                    // elements, without changing the application's navigation.
                    const geometry=await primary.evaluate(e=>{
                        const anchor=document.createElement('a');
                        anchor.className=e.className;anchor.href='#fixture';
                        anchor.textContent=e.textContent;e.after(anchor);
                        const measure=node=>{
                            const style=getComputedStyle(node),rect=node.getBoundingClientRect();
                            const range=document.createRange();range.selectNodeContents(node);
                            const text=range.getBoundingClientRect();
                            return {display:style.display,align:style.alignItems,justify:style.justifyContent,
                                height:rect.height,centerError:Math.abs((text.top+text.bottom-rect.top-rect.bottom)/2),
                                line:style.lineHeight,font:style.fontFamily,background:style.backgroundColor,
                                color:style.color,radius:style.borderRadius,decoration:style.textDecorationLine};
                        };
                        const values=[measure(e),measure(anchor)];anchor.remove();return values;
                    });
                    for(const g of geometry){
                        assert.equal(g.display,'flex');assert.equal(g.align,'center');assert.equal(g.justify,'center');
                        assert.ok(g.height>=44&&g.centerError<=3,'Primary text not vertically centered: '+JSON.stringify(g));
                        assert.equal(g.decoration,'none');
                    }
                    const [button,anchor]=geometry;
                    for(const key of ['line','font','background','color','radius'])assert.equal(anchor[key],button[key],'Different primary '+key);
                    assert.ok(Math.abs(anchor.height-button.height)<=1,'Different primary height');
                    await screenshot(page,'shared-controls-'+(locale||'en_US'));
                    // Native input remains outside the plugin component.
                    const native=await page.evaluate(()=>{
                        const field=document.createElement('input');document.body.append(field);
                        field.focus();const style=getComputedStyle(field);
                        const result={outline:style.outlineStyle,width:style.outlineWidth};field.remove();return result;
                    });
                    assert.equal(native.outline,'solid');assert.equal(native.width,'3px');
                    // An embedded theme can supply white button text without
                    // an accent token. Verify the visible ring on the actual
                    // host surface, rather than just checking outline width.
                    await page.goto(fixture.shortcode);
                    const embedded=page.locator('.ach-accounts .ach-accounts-primary:visible:enabled').first();
                    await embedded.waitFor();
                    await page.keyboard.press('Tab');
                    await embedded.focus();
                    await settleActionTransitions(embedded);
                    const ring=await embedded.evaluate(e=>{
                        const style=getComputedStyle(e);
                        let parent=e.parentElement,background='rgb(255, 255, 255)';
                        while(parent){
                            const color=getComputedStyle(parent).backgroundColor;
                            if(/^rgb\(/.test(color)){background=color;break;}
                            parent=parent.parentElement;
                        }
                        const luminance=color=>{
                            const rgb=color.match(/[\d.]+/g).slice(0,3).map(n=>{
                                const c=Number(n)/255;
                                return c<=.04045?c/12.92:((c+.055)/1.055)**2.4;
                            });
                            return .2126*rgb[0]+.7152*rgb[1]+.0722*rgb[2];
                        };
                        const a=luminance(style.outlineColor),b=luminance(background);
                        return {focused:e===document.activeElement,keyboard:e.matches(':focus-visible'),
                            width:parseFloat(style.outlineWidth),style:style.outlineStyle,
                            color:style.outlineColor,background,contrast:(Math.max(a,b)+.05)/(Math.min(a,b)+.05)};
                    });
                    assert.ok(ring.focused&&ring.keyboard&&ring.width>=2&&ring.style==='solid'&&ring.contrast>=3,
                        'Invisible embedded primary focus: '+JSON.stringify(ring));
                    await screenshot(page,'embedded-primary-keyboard-'+(locale||'en_US'));
                });
                await probe(browser,'runtime appearance focus and real primary states '+(locale||'en_US'),async page=>{
                    const url=new URL(fixture.account);url.searchParams.set('ach_accounts_method','password');
                    try{
                        for(const appearance of ['inherit','light','dark']){
                            command('appearance',appearance);
                            for(const embedded of [false,true]){
                                await page.goto(embedded?fixture.shortcode:url.href);
                                let container=page.locator('.ach-auth-shell');
                                if(embedded){
                                    container=page.locator('[data-ach-embedded]').first();
                                    await container.locator('a[data-ach-native-link],a[data-ach-method]').filter({hasText:locale?/ورود با رمز عبور/:/Sign in with password/}).first().click();
                                }
                                const form=container.locator('form[data-ach-native-method=password]');
                                await form.waitFor();
                                const root=form.locator('xpath=ancestor::section[contains(@class,"ach-accounts")][1]');
                                const identifier=form.locator('[name=username]'),password=form.locator('[name=password]');
                                const eye=form.locator('[data-ach-password-visibility]');
                                if(appearance!=='inherit'){
                                    assert.match(await root.evaluate(e=>getComputedStyle(e).fontFamily),/ACHAccountLocal/);
                                    assert.equal(await root.evaluate(e=>getComputedStyle(e).getPropertyValue('--ach-accent').trim()),'#ffffff');
                                    assert.equal(await form.locator('.ach-field').first().evaluate(e=>getComputedStyle(e).borderRadius),'17px');
                                    await page.evaluate(()=>document.fonts.ready);
                                    assert.ok(await page.evaluate(()=>[...document.fonts].some(f=>f.family==='ACHAccountLocal'&&f.status==='loaded')),'Local font not loaded');
                                }
                                if(appearance==='dark')assert.equal(await root.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(23, 23, 23)');
                                await page.addStyleTag({content:'input:focus-visible{outline:3px solid blue!important;outline-offset:-3px!important}'});
                                await form.locator('.ach-field label').first().click();
                                await fieldGeometry(page,'appearance pointer '+appearance,{required:true});
                                await page.keyboard.press('Tab');
                                assert.equal(await password.evaluate(e=>e===document.activeElement),true);
                                await fieldGeometry(page,'appearance keyboard '+appearance,{required:true});
                                await page.keyboard.press('Tab');
                                assert.equal(await eye.evaluate(e=>e===document.activeElement),true);
                                await fieldGeometry(page,'appearance reveal '+appearance,{required:true});
                                await password.focus();
                                await fieldGeometry(page,'appearance programmatic '+appearance,{required:true});
                                await screenshot(page,'runtime-focus-'+appearance+'-'+(embedded?'embedded':'standalone')+'-'+(locale||'en_US'));
                            }
                        }
                        // Real password-reset flow provides the actual primary
                        // submit and actual success anchor in both palette modes.
                        for(const [appearance,embedded] of [['inherit',false],['light',false],['inherit',true],['light',true]]){
                            command('appearance',appearance);
                            await page.goto(embedded?fixture.shortcode:fixture.account);
                            const container=embedded?page.locator('[data-ach-embedded]').first():page.locator('.ach-auth-shell');
                            const initial=container.locator('[data-ach-accounts][data-surface=login]');
                            await q(initial,'reset').click();
                            const root=container.locator('[data-ach-accounts][data-initial-purpose=password_reset]');
                            await q(root,'mobile').waitFor();
                            const explicit=appearance==='light',name=appearance+'-'+(embedded?'embedded':'standalone')+'-'+(locale||'en_US');
                            // Reproduce the applicable host specificity even if a
                            // particular theme configuration does not emit it.
                            if(explicit)await page.addStyleTag({content:'body .ach-accounts .wp-block-button button.wp-element-button:hover,body .ach-accounts .wp-block-button a.wp-element-button:hover,body .ach-accounts .wp-block-button button.wp-element-button:active,body .ach-accounts .wp-block-button a.wp-element-button:active{background-color:#0077cc;color:white;border-radius:0}'});
                            await q(root,'mobile').fill(phone(1));
                            const submit=q(root,'submit');
                            const button=await primaryStates(page,submit,locale,explicit);
                            await duringRequest(page,req=>new URLSearchParams(req.postData()||'').get('operation')==='issue',
                                ()=>submit.click(),async()=>{
                                    await primaryGeometry(submit,'real pending send',{explicit,busy:true});
                                    const prior=await submit.evaluate(e=>({text:e.textContent,width:e.style.inlineSize}));
                                    try{
                                        await submit.evaluate((e,rtl)=>{
                                            e.style.inlineSize='220px';e.textContent=rtl?'در حال ارسال کد تأیید شماره موبایل حساب کاربری':'Sending the mobile account verification code';
                                        },Boolean(locale));
                                        await primaryGeometry(submit,'multiline pending send',{explicit,busy:true,multiline:true});
                                        await screenshot(page,'primary-loading-'+name);
                                    }finally{await submit.evaluate((e,prior)=>{e.textContent=prior.text;e.style.inlineSize=prior.width;},prior);}

                                });
                            await q(root,'code').waitFor();
                            const record=JSON.parse(fs.readFileSync(path.join(dir,'browser-otp.json'),'utf8'));
                            assert.ok([phone(1),'+98'+phone(1).slice(1)].includes(record.mobile));
                            await q(root,'code').fill(record.code);
                            await submit.click();
                            await q(root,'reset-new').waitFor();
                            const next='fixture-appearance-reset-password-456';
                            await q(root,'reset-new').fill(next);
                            await q(root,'reset-confirm').fill(next);
                            await submit.click();
                            const success=q(root,'success-continue');
                            await success.waitFor();
                            assert.equal(await success.evaluate(e=>e.tagName),'A');
                            const anchor=await primaryStates(page,success,locale,explicit);
                            for(const shape of ['single','multi'])for(const state of ['normal','hover','active','keyboard']){
                                const a=anchor[shape][state],b=button[shape][state];
                                for(const key of ['font','line','radius','color','background'])assert.equal(a[key],b[key],shape+' '+state+' primary parity '+key);
                                assert.ok(Math.abs(a.height-b.height)<=1,shape+' '+state+' primary height mismatch');
                            }
                            await screenshot(page,'actual-success-'+name);
                            const href=await success.evaluate(e=>e.href);
                            await success.click();
                            await page.waitForURL(u=>u.href===href);
                            await q(page.locator('.ach-auth-shell [data-ach-accounts][data-surface=login]'),'mobile').waitFor();
                        }
                    }finally{command('appearance','inherit');}
                });
                await probe(browser,'compact native fields and intrinsic growth '+(locale||'en_US'),async page=>{
                    const url=new URL(fixture.account);url.searchParams.set('ach_accounts_method','password');
                    await page.setViewportSize({width:1100,height:900});
                    await page.goto(url.href);
                    const form=page.locator('form[data-ach-native-method=password]');
                    await form.locator('.ach-field-eye').waitFor({state:'visible'});
                    for(const size of [16,18]){
                        await page.evaluate(size=>{
                            document.documentElement.style.fontSize=size+'px';
                            document.querySelector('.ach-auth-shell').style.fontSize=size+'px';
                        },size);
                        const fields=await fieldGeometry(page,'native password '+size,{required:true,compact:true});
                        assert.equal(fields.length,2);
                        assert.ok(Math.abs(fields[0].outer.h-fields[1].outer.h)<=1,'Normal password and identifier heights differ');
                        console.log('Field geometry '+(locale||'en_US')+' '+size+'px: '+fields.map(f=>f.role+'='+f.outer.h.toFixed(2)).join(', '));
                        await screenshot(page,'compact-'+(locale||'en_US')+'-'+size);
                    }
                    const identifier=form.locator('[name=username]'),password=form.locator('[name=password]');
                    const eye=q(form,'password-visibility');
                    const prefix='floating-'+(locale||'en_US');
                    await page.setViewportSize({width:390,height:844});
                    await screenshot(page,prefix+'-empty');
                    await form.locator('.ach-field label').first().click();
                    assert.equal(await identifier.evaluate(e=>e===document.activeElement),true);
                    await screenshot(page,prefix+'-focused');
                    // No event dispatch or JS mirror: a programmatic value
                    // must immediately keep the native label at the notch.
                    await identifier.evaluate(e=>{e.value='fixture@example.test';e.blur();});
                    await screenshot(page,prefix+'-filled');
                    await password.focus();
                    await password.fill('fixture-only-password');
                    await eye.click();
                    assert.equal(await password.getAttribute('type'),'text');
                    await screenshot(page,prefix+'-revealed');
                    await eye.click();
                    assert.equal(await password.getAttribute('type'),'password');
                    await form.evaluate(e=>{document.activeElement.blur();e.reset();});
                    assert.equal(await identifier.inputValue(),'');
                    assert.equal(await password.inputValue(),'');
                    await screenshot(page,prefix+'-cleared');
                    await page.context().grantPermissions(['clipboard-read','clipboard-write']);
                    await page.evaluate(()=>navigator.clipboard.writeText('fixture-pasted'));
                    await identifier.focus();
                    await identifier.press('Control+v');
                    assert.equal(await identifier.inputValue(),'fixture-pasted');
                    await identifier.blur();
                    await fieldGeometry(page,prefix+'-paste',{required:true});
                    await form.evaluate(e=>e.reset());
                    await identifier.focus();
                    await page.setViewportSize({width:320,height:844});
                    await page.evaluate(()=>{
                        document.documentElement.style.fontSize='28px';
                        document.querySelector('.ach-auth-shell').style.fontSize='28px';
                    });
                    await fieldGeometry(page,'enlarged native fields focused',{required:true});
                    await fits(page);
                    await screenshot(page,prefix+'-large-focused');
                    await identifier.blur();
                    await fieldGeometry(page,'enlarged native fields empty',{required:true});
                    await fits(page);
                    await screenshot(page,prefix+'-large-empty');
                    await identifier.evaluate(e=>{e.value='fixture@example.test';});
                    await screenshot(page,prefix+'-large-filled');
                });
            }finally{command('locale','');}
        }

        await probe(browser,'native mobile password alias and accessible in-field visibility',async page=>{
            const aliasMobile=phone(12);
            const alias=JSON.parse(command('password-alias-fixture',aliasMobile));
            const url=new URL(fixture.account);url.searchParams.set('ach_accounts_method','password');
            await page.goto(url.href);
            const form=page.locator('form[data-ach-native-method=password]');
            const identifier=form.locator('[name=username]'),password=form.locator('[name=password]');
            const eye=q(form,'password-visibility');
            assert.equal(await identifier.getAttribute('dir'),'auto');
            assert.equal(await form.locator('.ach-field label').first().textContent(),'Email, username or mobile number');
            await identifier.fill(aliasMobile.replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]));
            await password.fill(alias.password);
            await password.evaluate(e=>{e.focus();e.setSelectionRange(3,6);});
            assert.deepEqual(await password.evaluate(e=>[e.selectionStart,e.selectionEnd]),[3,6]);
            await eye.click();
            assert.equal(await eye.getAttribute('aria-pressed'),'true');
            assert.equal(await eye.getAttribute('aria-label'),'Hide password');
            assert.equal(await password.getAttribute('type'),'text');
            await page.waitForFunction(()=> {
                const input=document.querySelector('form[data-ach-native-method=password] [autocomplete=current-password]');
                return input?.selectionStart===3 && input.selectionEnd===6;
            });
            assert.deepEqual(await password.evaluate(e=>[e.selectionStart,e.selectionEnd]),[3,6]);
            await eye.click();
            assert.equal(await eye.getAttribute('aria-label'),'Show password');
            await eye.focus();
            await eye.press('Enter');
            assert.equal(await password.getAttribute('type'),'text','Keyboard reveal failed');
            assert.equal(await eye.evaluate(e=>e===document.activeElement),true,'Keyboard focus lost');
            await eye.press('Space');
            assert.equal(await password.getAttribute('type'),'password','Keyboard conceal failed');
            await password.fill('');
            await screenshot(page,'native-password-filled');
            await password.fill(alias.password);
            await observeLoginSuccess(page);
            await form.locator('button[type=submit]').click();
            const observed=await loginSuccessObservation(page);
            assert.equal(observed.nativeFormPresent,false,'Stale native credential form retained');
            await page.goto(fixture.profile);
            assert.equal(await page.locator('[name=account_email]').inputValue(),alias.email,'Wrong native account signed in');
        });

        await probe(browser,'recovery methods follow the configured policies',async page=>{
            try {
                command('policy','all-recovery-off');
                await page.goto(fixture.account);
                const root=page.locator('[data-ach-accounts]');
                assert.equal(await q(root,'reset').isVisible(),false);
                assert.equal(await q(root,'recover').isVisible(),false);
                command('policy','mobile-only-reset');
                await page.reload();
                await q(root,'reset').click();
                await page.locator('[data-initial-purpose=password_reset]').waitFor({state:'visible'});
                await screenshot(page,'mobile-reset');
                command('policy','email-only-reset');
                await page.goto(fixture.account);
                await q(root,'reset').click();
                await page.locator('[data-ach-auth-shell]').getByText('Reset password by email',{exact:true}).waitFor();
                await screenshot(page,'email-reset');
            } finally { command('policy','restore'); }
        });

        await probe(browser,'admin native and effective registration state groups reflow in both directions',async page=>{
            command('registration-summary','mixed');
            try {
                await page.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
                await page.locator('#user_login').fill('fixture_admin');
                await page.locator('#user_pass').fill('fixture-only-admin-password-123');
                await page.locator('#wp-submit').click();
                await page.waitForURL(/wp-admin/);
                for(const locale of (process.env.ACH_TEST_PERSIAN==='1'?['','fa_IR']:[''])){
                    command('locale',locale);
                    for(const width of [1280,768,390,320]){
                        await page.setViewportSize({width,height:900});
                        await page.goto(base+'/wp-admin/admin.php?page=ach-wp-accounts');
                        const summary=page.locator('[data-ach-registration-status]');
                        await summary.waitFor({state:'visible'});
                        const groups=summary.locator('[data-ach-registration-group]');
                        assert.equal(await groups.count(),2);
                        assert.deepEqual(await groups.nth(0).locator('dd').evaluateAll(a=>a.map(e=>e.dataset.state)),['disabled','enabled','enabled']);
                        assert.deepEqual(await groups.nth(1).locator('dd').evaluateAll(a=>a.map(e=>e.dataset.state)),['disabled','enabled','enabled','disabled']);
                        const layout=await summary.evaluate(e=>{
                            const groups=[...e.querySelectorAll('[data-ach-registration-group]')];
                            return {direction:getComputedStyle(e).direction,
                                fits:e.scrollWidth<=e.clientWidth+1 && groups.every(g=>g.scrollWidth<=g.clientWidth+1),
                                sideBySide:Math.abs(groups[0].getBoundingClientRect().top-groups[1].getBoundingClientRect().top)<2,
                                pairs:[...e.querySelectorAll('dl > div')].every(row=>{
                                    const [dt,dd]=row.children,a=dt.getBoundingClientRect(),b=dd.getBoundingClientRect();
                                    return Math.abs(a.top-b.top)<2 && (a.right<=b.left+1 || b.right<=a.left+1);
                                })};
                        });
                        assert.equal(layout.direction,locale?'rtl':'ltr');
                        assert.ok(layout.fits&&layout.pairs,'Registration state row overflow or label/state overlap');
                        if(width===1280)assert.ok(layout.sideBySide,'Desktop groups should be adjacent');
                        if(width<=390)assert.ok(!layout.sideBySide,'Mobile groups should stack');
                        if(process.env.ACH_UI_EVIDENCE_DIR&&[1280,390,320].includes(width)){
                            fs.mkdirSync(process.env.ACH_UI_EVIDENCE_DIR,{recursive:true});
                            await summary.screenshot({path:path.join(process.env.ACH_UI_EVIDENCE_DIR,'registration-'+(locale?'rtl':'ltr')+'-'+width+'.jpg'),type:'jpeg',quality:75});
                        }
                    }
                }
            } finally {
                command('locale','');
                command('registration-summary','restore');
            }
        });

        if(process.env.ACH_TEST_PERSIAN==='1'){
            command('locale','fa_IR');
            try {
                await probe(browser,'Persian login on narrow phone, tablet and desktop',async page=>{
                    for(const width of [320,390,768,1280]){
                        await page.setViewportSize({width,height:844});
                        await page.goto(fixture.account);
                        await page.locator('[data-ach-mobile]').waitFor();
                        assert.equal(await page.locator('html').getAttribute('dir'),'rtl');
                        assert.equal(await page.locator('[data-ach-mobile]').getAttribute('dir'),'ltr');
                        assert.equal(await page.locator('[data-ach-mobile]').evaluate(e=>getComputedStyle(e).textAlign),'left');
                        assert.equal(await page.locator('.ach-field[data-ach-field-role=mobile] label').evaluate(e=>getComputedStyle(e).direction),'rtl');
                        await fits(page);
                        await screenshot(page,'rtl-'+width);
                    }
                });
            } finally { command('locale',''); }
        }
        assert.ok(selectedProbes>0,'No UX probes selected');
        if(failures.length)throw new Error(failures.join('\n'));
    } finally { await browser.close(); }
})().catch(e=>{console.error(e.message);process.exitCode=1;});
