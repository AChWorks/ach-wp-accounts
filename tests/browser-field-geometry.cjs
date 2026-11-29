/* Shared geometry regression for rendered, plugin-owned FormField surfaces. */
const assert=require('node:assert/strict');
async function fieldGeometry(page,label,{required=false,compact=false}={}){
    await page.evaluate(()=>document.fonts.ready);
    const fields=await page.locator('.ach-accounts .ach-field:visible').evaluateAll(nodes=>{
        const rect=e=>{
            const r=e.getBoundingClientRect();
            return {x:r.x,y:r.y,w:r.width,h:r.height,bottom:r.bottom,right:r.right};
        };
        const px=(style,key)=>parseFloat(style[key])||0;
        return nodes.map(node=>{
            const label=node.querySelector('label'),input=node.querySelector('input'),eye=node.querySelector('.ach-field-eye');
            const ls=getComputedStyle(label),is=getComputedStyle(input),ws=getComputedStyle(node);
            const eyeVisible=eye&&eye.getClientRects().length>0;
            return {role:node.dataset.achFieldRole,outer:rect(node),label:rect(label),input:rect(input),
                eye:eyeVisible?rect(eye):null,labelLine:px(ls,'lineHeight'),inputLine:px(is,'lineHeight'),
                font:px(is,'fontSize'),pad:px(ws,'paddingTop')+px(ws,'paddingBottom'),
                border:px(ws,'borderTopWidth')+px(ws,'borderBottomWidth'),
                innerBorder:px(is,'borderTopWidth')+px(is,'borderBottomWidth')+px(is,'borderLeftWidth')+px(is,'borderRightWidth'),
                shadow:is.boxShadow,
                rootFont:px(getComputedStyle(document.documentElement),'fontSize')};
        });
    });
    if(required)assert.ok(fields.length,label+': no visible shared fields');
    for(const f of fields){
        const name=label+' / '+f.role;
        assert.ok(f.label.w>0&&f.label.h>0&&f.input.w>0&&f.input.h>0,name+': empty geometry');
        assert.ok(f.label.bottom<=f.input.y+1,name+': label overlaps value');
        for(const part of [f.label,f.input,f.eye].filter(Boolean)){
            assert.ok(part.x>=f.outer.x-1&&part.right<=f.outer.right+1&&part.y>=f.outer.y-1&&part.bottom<=f.outer.bottom+1,
                name+': child outside field');
        }
        assert.ok(f.input.h>=f.inputLine-1,name+': text line clipped');
        assert.equal(f.innerBorder,0,name+': duplicate input border');
        assert.equal(f.shadow,'none',name+': duplicate input shadow');
        if(f.eye){
            assert.ok(f.eye.w>=43&&f.eye.h>=43,name+': reveal target too small');
            assert.ok(f.eye.right<=f.input.x+1||f.eye.x>=f.input.right-1,name+': eye overlaps editable value');
        }
        if(f.font>=12&&f.font<=20&&f.rootFont>=14&&f.rootFont<=20){
            const oneLine=f.label.h<=f.labelLine+1;
            const allowed=Math.max(compact&&oneLine?58:64,f.label.h+f.inputLine+f.pad+f.border+2);
            assert.ok(f.outer.h>=44&&f.outer.h<=allowed,name+': oversized field '+f.outer.h.toFixed(2)+'px (allowed '+allowed.toFixed(2)+')');
        }
    }
    return fields;
}
module.exports={fieldGeometry};
