/* Shared actual-request synchronization for disposable browser fixtures. */
// Hold a real fixture request at the browser boundary. Always release it,
// including assertion failures; the normal server response must still settle.
async function duringRequest(page,predicate,trigger,check) {
    const pattern='**/*';
    let release;
    const gate=new Promise(resolve=>{release=resolve;});
    let matched=false,forwarded;
    const done=new Promise(resolve=>{forwarded=resolve;});
    const handler=async route=>{
        if(matched||!predicate(route.request())){
            await route.continue();
            return;
        }
        matched=true;
        try {
            await gate;
            await route.continue();
        } finally {forwarded();}
    };
    await page.route(pattern,handler);
    try {
        await Promise.all([page.waitForRequest(predicate,{timeout:10000}),trigger()]);
        await check();
    } finally {
        release();
        if(matched)await done;
        await page.unroute(pattern,handler);
    }
}
module.exports={duringRequest};
