/* Shared rendered-state regression for plugin-owned FormField surfaces. */
const assert=require('node:assert/strict');
async function fieldGeometry(page,label,{required=false,compact=false}={}){
    await page.evaluate(()=>document.fonts.ready);
    const fields=await page.locator('.ach-accounts .ach-field:visible').evaluateAll(nodes=>{
        const rect=e=>{
            const r=e.getBoundingClientRect();
            return {x:r.x,y:r.y,w:r.width,h:r.height,bottom:r.bottom,right:r.right};
        };
        const px=(style,key)=>parseFloat(style[key])||0;
        // Resolve computed colors, including color-mix and alpha, to sRGB.
        // Composite the real ancestor backgrounds rather than assuming white.
        const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
        const ctx=canvas.getContext('2d',{willReadFrequently:true});
        const rgba=color=>{ctx.clearRect(0,0,1,1);ctx.fillStyle=color;ctx.fillRect(0,0,1,1);return [...ctx.getImageData(0,0,1,1).data];};
        const over=(top,bottom)=>top.slice(0,3).map((v,i)=>v*top[3]/255+bottom[i]*(1-top[3]/255));
        const surface=node=>{
            const stack=[];for(let e=node;e;e=e.parentElement)stack.unshift(rgba(getComputedStyle(e).backgroundColor));
            return stack.reduce((bg,color)=>over(color,bg),[255,255,255]);
        };
        const lum=rgb=>rgb.slice(0,3).map(v=>v/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4)
            .reduce((n,v,i)=>n+v*[.2126,.7152,.0722][i],0);
        const contrast=(color,bg)=>{
            const a=lum(over(rgba(color),bg)),b=lum(bg);return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);
        };
        return nodes.map(node=>{
            const legend=node.querySelector('legend'),label=node.querySelector('label'),input=node.querySelector('input'),eye=node.querySelector('.ach-field-eye');
            const ls=getComputedStyle(label),is=getComputedStyle(input),ws=getComputedStyle(node);
            const outer=rect(node),lr=rect(label),ir=rect(input);
            const eyeVisible=eye&&eye.getClientRects().length>0;
            // The legend straddles the painted outline; the fieldset rect
            // itself includes the space above that line.
            const floated=getComputedStyle(legend).display!=='contents';
            const outlineTop=floated?lr.y+lr.h/2:outer.y;
            const outline={...outer,y:outlineTop,h:outer.bottom-outlineTop};
            return {role:node.dataset.achFieldRole,outer:outline,fieldset:outer,slot:rect(node.parentElement),label:lr,input:ir,
                eye:eyeVisible?rect(eye):null,labelLine:px(ls,'lineHeight'),inputLine:px(is,'lineHeight'),
                font:px(is,'fontSize'),labelFont:px(ls,'fontSize'),direction:ws.direction,labelDirection:ls.direction,
                align:is.textAlign,inputDirection:input.getAttribute('dir'),associated:label.control===input&&input.labels.length===1,
                floated,expectedFloat:input.value!==''||node.contains(document.activeElement),focused:node.contains(document.activeElement),
                labelText:label.textContent.trim(),placeholder:input.getAttribute('placeholder'),disabled:input.disabled,
                border:px(ws,'borderTopWidth'),style:ws.borderTopStyle,
                focusContrast:contrast(ws.borderTopColor,surface(node)),
                eyeFocus:eyeVisible&&eye===document.activeElement&&eye.matches(':focus-visible')?{
                    style:getComputedStyle(eye).outlineStyle,width:px(getComputedStyle(eye),'outlineWidth'),
                    contrast:contrast(getComputedStyle(eye).outlineColor,surface(eye))
                }:null,innerBorder:px(is,'borderTopWidth')+px(is,'borderBottomWidth')+px(is,'borderLeftWidth')+px(is,'borderRightWidth'),
                shadow:is.boxShadow,innerOutline:is.outlineStyle,innerOutlineWidth:px(is,'outlineWidth'),inputFocused:input===document.activeElement,rootFont:px(getComputedStyle(document.documentElement),'fontSize')};
        });
    });
    const center=r=>r.y+r.h/2;
    const separated=(a,b)=>a.right<=b.x+1||b.right<=a.x+1||a.bottom<=b.y+1||b.bottom<=a.y+1;
    if(required)assert.ok(fields.length,label+': no visible shared fields');
    for(const f of fields){
        const name=label+' / '+f.role;
        assert.ok(f.label.w>0&&f.label.h>0&&f.input.w>0&&f.input.h>0,name+': empty geometry');
        assert.ok(f.associated&&f.labelText&&f.placeholder===' ',name+': lost native accessible label or duplicate placeholder');
        assert.equal(f.floated,f.expectedFloat,name+': incorrect floating state');
        assert.equal(f.labelDirection,f.direction,name+': label does not follow surrounding direction');
        assert.equal(f.style,'solid',name+': missing outline');
        if(f.focused)assert.ok(f.border>=2&&f.focusContrast>=3,name+': missing/low-contrast field focus '+f.focusContrast);
        if(f.eyeFocus)assert.ok(f.eyeFocus.style==='solid'&&f.eyeFocus.width>=2&&f.eyeFocus.contrast>=3,
            name+': invisible independent reveal focus '+JSON.stringify(f.eyeFocus));
        if(['mobile','email'].includes(f.role)){
            assert.equal(f.inputDirection,'ltr',name+': incorrect input direction');
            assert.equal(f.align,'left',name+': incorrect value alignment');
        }
        if(f.role==='code'){
            assert.equal(f.inputDirection,'ltr',name+': incorrect code direction');
            assert.equal(f.align,'center',name+': incorrect code alignment');
        }
        for(const part of [f.label,f.input,f.eye].filter(Boolean)){
            assert.ok(part.x>=f.fieldset.x-1&&part.right<=f.fieldset.right+1&&part.y>=f.fieldset.y-1&&part.bottom<=f.fieldset.bottom+1,
                name+': child outside allocated field');
        }
        const oneLine=f.label.h<=f.labelLine+1;
        if(f.floated){
            assert.ok(Math.abs(f.label.y-f.fieldset.y)<=2,name+': label not at upper notch');
            assert.ok(f.labelFont<f.font,name+': floating label not reduced');
            const textTop=center(f.input)-f.inputLine/2;
            assert.ok(f.label.bottom<=textTop+1,name+': floating label overlaps value');
        }else{
            assert.ok(Math.abs(f.labelFont-f.font)<=1,name+': empty label is not normal size');
            assert.ok(Math.abs(center(f.label)-center(f.input))<=2,name+': empty label not vertically centered');
            assert.ok(f.direction==='rtl'?Math.abs(f.label.right-f.input.right)<=2:Math.abs(f.label.x-f.input.x)<=2,
                name+': empty label not aligned to logical start');
        }
        // Wrapped legends grow rather than forcing long translations into the
        // text line. Ordinary one-line fields retain a centered value.
        if(oneLine)assert.ok(Math.abs(center(f.input)-center(f.outer))<=3,name+': value not centered');
        assert.ok(f.input.h>=f.inputLine-1,name+': text line clipped');
        assert.equal(f.innerBorder,0,name+': duplicate input border');
        assert.equal(f.shadow,'none',name+': duplicate input shadow');
        assert.equal(f.innerOutline,'none',name+': duplicate input outline');
        if(f.inputFocused)assert.equal(f.innerOutlineWidth,0,name+': duplicate focused input outline width');
        if(f.eye){
            assert.ok(f.eye.w>=43&&f.eye.h>=43,name+': reveal target too small');
            assert.ok(separated(f.eye,f.input)&&separated(f.eye,f.label),name+': eye overlaps label/value');
            assert.ok(Math.abs(center(f.eye)-center(f.input))<=2,name+': eye not centered beside value');
        }
        if(oneLine&&f.font>=12&&f.font<=20&&f.rootFont>=14&&f.rootFont<=20){
            const allowed=compact?58:64;
            assert.ok(f.outer.h>=44&&f.outer.h<=allowed,name+': oversized field '+f.outer.h.toFixed(2)+'px (allowed '+allowed.toFixed(2)+')');
        }
    }
    return fields;
}
module.exports={fieldGeometry};
