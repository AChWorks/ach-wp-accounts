/* WooCommerce's public Checkout block registry owns the mount location.
 * Only our own controller node moves; native React inputs never move. */
(() => {
    'use strict';
    const register=window.wc?.blocksCheckout?.registerCheckoutBlock;
    const element=window.wp?.element;
    if(typeof register!=='function'||!element)return;
    function Verification() {
        const mount=element.useRef(null);
        element.useLayoutEffect(()=>{
            const holder=document.querySelector('[data-ach-blocks-root]');
            const root=holder?.querySelector('[data-ach-accounts][data-checkout-kind="blocks"]');
            const target=mount.current;
            if(!holder||!root||!target)return;
            target.append(root);
            return ()=>{if(holder.isConnected)holder.append(root);};
        },[]);
        return element.createElement('div',{ref:mount,'data-ach-blocks-anchor':''});
    }
    register({metadata:{name:'ach-wp-accounts/checkout-verification',
        parent:['woocommerce/checkout-fields-block'],attributes:{}},component:Verification});
})();
