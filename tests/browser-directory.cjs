/* Real isolated HTTPS native admin/browser integration. */
const assert=require('node:assert/strict');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.ACH_BROWSER_URL;
assert.match(base,/^https:\/\/127\.0\.0\.1:\d+$/);

(async()=>{
    const browser=await chromium.launch({headless:true,channel:process.env.ACH_BROWSER_CHANNEL||undefined});
    try {
        execFileSync(process.env.PHP_BIN||'php',[path.join(__dirname,'browser-directory-fixture.php')]);
        const adminContext=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
        const admin=await adminContext.newPage();
        await admin.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/'));
        await admin.locator('#user_login').fill('fixture_admin');
        await admin.locator('#user_pass').fill('fixture-only-admin-password-123');
        await admin.locator('#wp-submit').click();
        await admin.waitForURL(/wp-admin/);
        await admin.goto(base+'/wp-admin/users.php?s='+encodeURIComponent('۰۹۱۲۵۵۵۷۸۷۱'));
        await admin.locator('th#ach_accounts_mobile').waitFor({state:'visible'});
        assert.equal(await admin.locator('tbody .column-ach_accounts_mobile').count(),1);
        assert.match(await admin.locator('tbody .column-ach_accounts_mobile').innerText(),/09125557871/);
        assert.match(await admin.locator('tbody .column-ach_accounts_verified').innerText(),/Verified/);
        console.log('PASS: actual native WordPress users-list mobile columns and Persian-digit search');
        await admin.goto(base+'/wp-admin/admin.php?page=wc-admin&path=%2Fcustomers');
        await admin.getByText('Mobile verification',{exact:true}).first().waitFor({state:'visible',timeout:30000});
        await admin.locator('table tbody bdi').filter({hasText:/^09125557871$/}).first().waitFor({state:'visible',timeout:30000});
        await admin.locator('table tbody bdi').filter({hasText:/^09125557872$/}).first().waitFor({state:'visible',timeout:30000});
        // Woo's native search placeholder only appears after focus. Use
        // the native combobox and select its actual free-text option.
        const search = admin.locator('.woocommerce-report-table .woocommerce-search input[role="combobox"]').first();
        await search.click();
        await search.fill('۰۹۱۲۵۵۵۷۸۷۱');
        const freeText = admin.getByText(/All customers with names that include/).first();
        await freeText.waitFor({state:'visible',timeout:15000});
        await freeText.click();
        await admin.waitForFunction(()=>document.querySelector('table tbody')?.innerText.includes('09125557871') &&
            !document.querySelector('table tbody')?.innerText.includes('09125557872'),{},{timeout:15000});
        console.log('PASS: actual WooCommerce Customers native table and mobile search UI');
        await adminContext.close();
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
