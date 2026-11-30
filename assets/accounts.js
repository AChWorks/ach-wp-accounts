/* Shared progressive-enhancement form. Credentials and tickets live only in memory. */
(() => {
    'use strict';

    class RequestError extends Error {
        constructor(code, message) {
            super(message);
            this.code = code;
        }
    }

    // Load the vendor script only after the server requires a challenge.
    let turnstileLoading;
    function loadTurnstile() {
        if (window.turnstile?.render) return Promise.resolve(window.turnstile);
        if (!turnstileLoading) {
            turnstileLoading = new Promise((resolve,reject) => {
                const script=document.createElement('script');
                script.src='https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
                script.async=true;
                const fail=()=>{clearTimeout(timer);script.remove();reject(new Error('challenge_unavailable'));};
                const timer=setTimeout(fail,12000);
                script.onerror=fail;
                script.onload=()=>{
                    if(!window.turnstile?.ready){fail();return;}
                    window.turnstile.ready(()=>{clearTimeout(timer);resolve(window.turnstile);});
                };
                document.head.append(script);
            }).catch(error=>{turnstileLoading=null;throw error;});
        }
        return turnstileLoading;
    }

    // Only suspicious flows require work. Bounded batches use native
    // asynchronous SHA-256, yield between batches, and stop on cancellation.
    async function solveLocal(seed,bits,active) {
        const subtle=window.crypto?.subtle;
        if(!subtle||!/^[0-9a-f]{64}$/.test(seed)||!Number.isInteger(bits)||bits<10||bits>18)throw new Error('challenge_unavailable');
        const encoder=new TextEncoder(), bytes=Math.floor(bits/8), rest=bits%8;
        for(let first=0;active();first+=64){
            const hashes=await Promise.all(Array.from({length:64},(_,i)=>subtle.digest('SHA-256',encoder.encode(seed+':'+(first+i)))));
            if(!active())return null;
            for(let i=0;i<hashes.length;i++){
                const digest=new Uint8Array(hashes[i]);
                if(digest.slice(0,bytes).every(v=>v===0)&&(!rest||(digest[bytes]>>(8-rest))===0))return String(first+i);
            }
            // Allow edits, navigation and low-power browsers to remain responsive.
            await new Promise(resolve=>setTimeout(resolve,0));
        }
        return null;
    }

    async function accountRequest(endpoint, context, strings, operation, values = {}) {
        const url = local(endpoint);
        if (!url) throw new RequestError('invalid_context', strings.unavailable);
        const data = new URLSearchParams({ action: 'ach_wp_accounts', operation, context, ...values });
        let response;
        let result;
        try {
            response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: { 'X-ACh-Accounts': '1', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body: data,
            });
            result = await response.json();
        } catch (_) {
            throw new RequestError('network', strings.network);
        }
        if (!result || typeof result !== 'object' || typeof result.success !== 'boolean' ||
            !result.data || typeof result.data !== 'object') {
            throw new RequestError('network', strings.network);
        }
        if (!response.ok || result.success !== true) {
            if (typeof result.data.code !== 'string') throw new RequestError('network', strings.network);
            throw new RequestError(result.data.code, result.data.message || strings.unavailable);
        }
        return result.data;
    }

    // An untyped transport/storage failure can occur after a mutation. Only
    // operation-specific evidence can establish the actual outcome.
    function uncertainResult(error) {
        return ['network','storage_unavailable','authentication_unavailable','request_failed',
            'email_send_failed','password_update_failed'].includes(error.code);
    }

    // A shared presentation contract: uncertainty is not a definite failure,
    // and an accepted request is not proof of its final outcome.
    function setFeedback(node, message, state = 'neutral') {
        node.dataset.feedback = state;
        node.dataset.error = state === 'error' ? '1' : '0';
        if (node.textContent !== message) node.textContent = message;
    }

    function setPasswordVisibility(input, visibility, show) {
        const start = input.selectionStart, end = input.selectionEnd, direction = input.selectionDirection;
        const type = show ? 'text' : 'password';
        const changed = input.type !== type;
        const length = input.value.length;
        input.type = type;
        if (start !== null && end !== null) {
            input.setSelectionRange(start, end, direction || 'none');
            // Chromium can reset a focused password selection on the next
            // rendering frame after a type change. Restore only that reset,
            // without moving focus or retaining the credential in a closure.
            if (changed && (start !== 0 || end !== 0) && document.activeElement === input) {
                requestAnimationFrame(() => {
                    if (document.activeElement === input && input.type === type &&
                        input.value.length === length && input.selectionStart === 0 && input.selectionEnd === 0) {
                        input.setSelectionRange(start, end, direction || 'none');
                    }
                });
            }
        }
        if (visibility) {
            visibility.setAttribute('aria-pressed', String(show));
            const label = show ? visibility.dataset.achHideLabel : visibility.dataset.achShowLabel;
            if (label) visibility.setAttribute('aria-label', label);
        }
    }
    function clearPasswordInput(input, visibility) {
        if (!input) return;
        input.value = '';
        setPasswordVisibility(input, visibility || input.closest('.ach-field')?.querySelector('[data-ach-password-visibility]'), false);
    }
    function prepareVisibility(container) {
        container.querySelectorAll('[data-ach-password-visibility]').forEach(button => { button.hidden = false; });
    }
    const controllers = new WeakMap();
    function initialize(root) {
        if (controllers.has(root)) return;
        const get = (name) => root.querySelector('[data-ach-' + name + ']');
        const strings = JSON.parse(root.dataset.strings);
        const form = get('form');
        const mobile = get('mobile');
        const password = get('password');
        const login = get('login');
        const code = get('code');
        const submit = get('submit');
        const edit = get('edit');
        const resend = get('resend');
        const status = get('status');
        const desc = get('description');
        const current = get('current');
        const surface = root.dataset.surface;
        const initialPurpose=root.dataset.initialPurpose||'login';
        const initialCapabilities=JSON.parse(root.dataset.capabilities||'{}');
        let model = null;
        let purpose = initialPurpose;
        let phase = 'start';
        let ticket = '';
        let challengeToken='', challengeWidget=null, challengeGeneration=0, localChallenge=null;
        let proof = '';
        let profileIntent = '';
        let flowMobile = '';
        let recoveryUncertain = null;
        let uncertaintyMessage = '';
        let disposed = false;
        let masked = '';
        let busy = false;
        let resendAt = 0;
        let expiresAt = 0;
        let timer = null;
        let forceLinkPassword = false;
        const checkout = surface === 'checkout';
        const kind = root.dataset.checkoutKind;
        let pending = null;
        let permit = false;
        let refreshing = false;
        let needsReconcile = false;
        let paymentRevision = 0;
        let pageAuthenticated = document.body.classList.contains('logged-in');
        controllers.set(root,{
            clearCredentials,
            dispose(){disposed=true;stopTimer();clearChallenge();ticket='';proof='';clearCredentials();clearContinuations();}
        });
        const capabilities=()=>model?.capabilities||initialCapabilities;
        // Edit belongs to the current form; cancel/close remains independent.
        function hideForm() {
            clearChallenge();form.hidden=true;
            edit.hidden=true;
        }

        function classicForm() {
            return kind === 'order-pay' ? document.querySelector('form#order_review') : document.querySelector('form.checkout');
        }
        function stores() {
            const wc = window.wc?.wcBlocksData;
            const data = window.wp?.data;
            return wc && data ? { wc, data, cart: data.select(wc.cartStore),
                payment: data.select(wc.paymentStore), checkout: data.select(wc.checkoutStore) } : null;
        }
        function billingField() {
            if (kind==='order-pay') return null;
            const input=kind==='blocks'?document.querySelector('#billing-phone'):
                classicForm()?.querySelector('[name="billing_phone"]');
            return input instanceof HTMLInputElement && !input.matches(':disabled') && !input.readOnly &&
                input.type!=='hidden' && input.getClientRects().length>0 && getComputedStyle(input).visibility==='visible' ? input : null;
        }
        function billingMobile() {
            if (kind === 'order-pay') return '';
            if (kind === 'blocks') {
                return billingField()?.value ?? (stores()?.cart?.getCustomerData()?.billingAddress?.phone || '');
            }
            return classicForm()?.querySelector('[name="billing_phone"]')?.value || '';
        }
        function billingEmail() {
            if (kind === 'order-pay') return '';
            return kind === 'blocks' ? stores()?.cart?.getCustomerData()?.billingAddress?.email || ''
                : classicForm()?.querySelector('[name="billing_email"]')?.value || '';
        }
        // Only compare native identifiers and consent, never raw card details,
        // arbitrary gateway data or provider credentials. Native offline
        // gateways have no extension-owned instrument state.
        const offlineMethods = new Set(['bacs', 'cheque', 'cod']);
        const nativeToken = value => {
            const token = typeof value === 'string' || typeof value === 'number' ? String(value) : '';
            return /^(?:[1-9][0-9]*|new)$/.test(token) ? token : null;
        };
        function formValues(native, accepts) {
            const fields = [];
            for (const field of native.elements) {
                if (!field.name || !accepts(field.name) || field.matches(':disabled') ||
                    ['button', 'submit', 'reset', 'image', 'file'].includes(field.type) ||
                    (['radio', 'checkbox'].includes(field.type) && !field.checked)) continue;
                if (field.multiple && field.options) {
                    for (const option of field.selectedOptions) fields.push([field.name, option.value]);
                } else fields.push([field.name, field.value]);
            }
            return fields;
        }
        function classicPayment(native) {
            const method = formValues(native, key => key === 'payment_method')[0]?.[1] || '';
            const tokenKey = 'wc-' + method + '-payment-token';
            const saveKey = 'wc-' + method + '-new-payment-method';
            const tokens = formValues(native, key => key === tokenKey).map(([, value]) => nativeToken(value));
            const consent = formValues(native, key => key === saveKey).map(([, value]) => value === 'true' ? true : null);
            const selected = [...native.elements].find(field => field.name === 'payment_method' && field.value === method);
            const box = selected?.closest('.wc_payment_method');
            const opaqueControls = box && (box.querySelector('iframe, [contenteditable="true"]') ||
                [...box.querySelectorAll('input,select,textarea')].some(field =>
                    !field.matches(':disabled') && !['payment_method', tokenKey, saveKey].includes(field.name)));
            const saved = tokens.length === 1 && tokens[0] !== null && tokens[0] !== 'new';
            return {
                value: [method, tokens, consent],
                comparable: !!method && !opaqueControls && !tokens.includes(null) && !consent.includes(null) &&
                    (offlineMethods.has(method) || saved)
            };
        }
        function blocksPayment(payment) {
            if (!payment) return { value: null, comparable: false };
            const method = payment.getActivePaymentMethod?.() || '';
            const tokenKey = 'wc-' + method + '-payment-token';
            const saveKey = 'wc-' + method + '-new-payment-method';
            const data = payment.getPaymentMethodData?.();
            const known = new Set(['token', 'payment_method', 'isSavedToken', tokenKey, saveKey]);
            const opaque = !data || typeof data !== 'object' || Object.keys(data).some(key => !known.has(key));
            // The generic Blocks data key "token" may instead belong to a
            // provider. Accept numeric IDs only when WC lists them as saved
            // native instruments for the selected gateway.
            const savedIds = new Set(Object.values(payment.getSavedPaymentMethods?.() || {}).flatMap(methods =>
                Array.isArray(methods) ? methods.filter(entry => entry.method?.gateway === method)
                    .map(entry => String(entry.tokenId)) : []));
            const savedToken = value => {
                const token = nativeToken(value);
                return token === 'new' || savedIds.has(token) ? token : null;
            };
            const active = payment.getActiveSavedToken?.();
            const token = active === '' ? '' : savedToken(active);
            const save = payment.getShouldSavePaymentMethod?.();
            const dataToken = data?.token === undefined ? '' : savedToken(data.token);
            const methodToken = data?.[tokenKey] === undefined ? '' : savedToken(data[tokenKey]);
            const saveData = data?.[saveKey] === undefined ? '' :
                ([true, 'true', false, 'false'].includes(data[saveKey]) ? String(data[saveKey]) : null);
            const savedFlag = data?.isSavedToken === undefined ? '' :
                (typeof data.isSavedToken === 'boolean' ? data.isSavedToken : null);
            const dataMethod = data?.payment_method === undefined ? '' : (data.payment_method === method ? method : null);
            const values = [method, token, typeof save === 'boolean' ? save : null, dataToken, methodToken, saveData, savedFlag, dataMethod];
            const saved = token !== '' && token !== null && token !== 'new';
            return {
                value: values,
                comparable: !!method && !opaque && !values.includes(null) && !payment.isExpressPaymentMethodActive?.() &&
                    !payment.getAvailablePaymentMethods?.()?.[method]?.savedTokenComponent && (offlineMethods.has(method) || saved)
            };
        }
        function snapshot() {
            if (kind === 'blocks') {
                const state = stores();
                if (!state) return null;
                const cart = state.cart.getCartData();
                const payment = blocksPayment(state.payment);
                return { value: JSON.stringify([state.cart.getCustomerData(), cart.totals,
                    cart.items?.map(i => [i.key, i.quantity, i.totals]), cart.coupons, cart.shippingRates,
                    payment.value, state.checkout?.getOrderNotes()]), comparable: payment.comparable };
            }
            const native = classicForm();
            if (!native) return null;
            const payment = classicPayment(native);
            const fields = formValues(native, key =>
                /^(billing_|shipping_|ship_to_different_address|order_comments|terms)/.test(key));
            return { value: JSON.stringify([fields, payment.value,
                native.querySelector('.woocommerce-checkout-review-order-table, .shop_table')?.textContent]),
                comparable: payment.comparable };
        }
        function reveal() {
            root.hidden = false;
            // The shared controller is plugin-owned. Classic uses the
            // native phone hook; Blocks uses its registered sibling mount.
            root.scrollIntoView({ block: 'nearest', behavior: 'auto' });
        }
        function finishPayment(allowed, message = '', verified = false) {
            const action = pending;
            pending = null;
            if (get('recover')) get('recover').hidden = true;
            if (get('reset')) get('reset').hidden = true;
            if (get('profile-link')) get('profile-link').hidden = true;
            if (get('use-account-mobile')) get('use-account-mobile').hidden=true;
            stopTimer();
            ticket = '';proof='';
            clearCredentials();clearContinuations();
            hideForm();
            get('retry').hidden = true;
            if (allowed) root.hidden = true;
            else if (message) {
                if(verified){
                    successState('',{title:strings.profile_saved});
                }else {clearSuccess();desc.hidden=true;current.hidden=true;}
                get('cancel').hidden=false;
                get('cancel').textContent=verified?strings.close:strings.cancel_verification;
                reveal();
                announce(message, verified ? 'neutral' : 'error');
            }
            action?.resolve(allowed);
        }

        async function refreshCheckout(afterProof) {
            let paymentStateKnown = true;
            const mobileValue = billingMobile() || pending?.proofMobile || '';
            const context = await request('checkout_context', { mobile: mobileValue });
            if (!pending || context.user_id !== pending.userId) {
                throw new RequestError('identity_changed', strings.checkout_changed);
            }
            const native = classicForm();
            const field = native?.querySelector('[name="woocommerce-process-checkout-nonce"]');
            if (field) field.value = context.checkout_nonce;
            const payNonce = native?.querySelector('[name="woocommerce-pay-nonce"]');
            if (payNonce) payNonce.value = context.order_pay_nonce;
            const params = window.wc_checkout_params;
            if (params) {
                params.update_order_review_nonce = context.update_order_review_nonce;
                params.apply_coupon_nonce = context.apply_coupon_nonce;
                params.remove_coupon_nonce = context.remove_coupon_nonce;
            }
            const apiFetch = window.wp?.apiFetch;
            if (apiFetch?.nonceMiddleware) apiFetch.nonceMiddleware.nonce = context.rest_nonce;
            if (kind === 'blocks') {
                if (typeof apiFetch?.setNonce !== 'function') throw new Error(strings.checkout_refresh_failed);
                apiFetch.setNonce({ Nonce: context.store_nonce, 'Nonce-Timestamp': context.nonce_timestamp });
                if (afterProof) {
                    const state = stores();
                    if (!state) throw new Error(strings.checkout_refresh_failed);
                    const current = state.cart.getCustomerData();
                    // Use Woo's native Store API recalculation, not a copied totals
                    // implementation; addresses remain in the active store.
                    const response = await apiFetch({ path: '/wc/store/v1/cart/update-customer', method: 'POST',
                        data: { billing_address: current.billingAddress, shipping_address: current.shippingAddress },
                        parse: false });
                    apiFetch.setNonce(response.headers);
                    apiFetch.setCartHash?.(response.headers);
                    const cart = await response.json();
                    const customerId = Number(response.headers.get('User-ID') || context.user_id);
                    if (customerId !== context.user_id) throw new Error(strings.checkout_changed);
                    const checkoutActions = state.data.dispatch(state.wc.checkoutStore);
                    // WC's native response adapter updates its customer id from
                    // the Store API User-ID response header using this action.
                    if (typeof checkoutActions.__internalSetCustomerId !== 'function') throw new Error(strings.checkout_refresh_failed);
                    checkoutActions.__internalSetCustomerId(customerId);
                    await state.data.dispatch(state.wc.cartStore).receiveCart(cart);
                    // Woo's native cart subscription recalculates available
                    // methods asynchronously. Await that same native action
                    // before comparing the selected method/token.
                    const paymentActions = state.data.dispatch(state.wc.paymentStore);
                    if (typeof paymentActions.__internalUpdateAvailablePaymentMethods === 'function') {
                        await paymentActions.__internalUpdateAvailablePaymentMethods();
                    } else paymentStateKnown = false;
                }
            } else if (kind === 'classic' && afterProof) {
                const jq = window.jQuery;
                if (!jq || !params) throw new Error(strings.checkout_refresh_failed);
                await new Promise((resolve, reject) => {
                    const body = jq(document.body);
                    const timeout = window.setTimeout(() => {
                        body.off('updated_checkout.achAccountsRefresh', done);
                        reject(new Error(strings.checkout_refresh_failed));
                    }, 15000);
                    const done = (_event, data) => {
                        window.clearTimeout(timeout);
                        body.off('updated_checkout.achAccountsRefresh', done);
                        if (!data || data.has_errors === true || data.reload || (data.result === 'failure' && !data.messages)) {
                            reject(new Error(strings.checkout_refresh_failed));
                        } else resolve();
                    };
                    body.one('updated_checkout.achAccountsRefresh', done);
                    body.trigger('update_checkout');
                });
                const current = classicForm()?.querySelector('[name="woocommerce-process-checkout-nonce"]');
                if (current) current.value = context.checkout_nonce;
            }
            return paymentStateKnown;
        }

        async function confirmPayment(afterProof) {
            if (!pending || refreshing) return;
            refreshing = true;
            try {
                const observed = await request('status', { mobile: billingMobile() || pending?.proofMobile || '' });
                if (!pending || !observed.authenticated || !observed.qualified ||
                    (pending.userId > 0 && pending.userId !== observed.user_id)) {
                    finishPayment(false, strings.checkout_changed);
                    return;
                }
                pending.userId = observed.user_id;
                needsReconcile = needsReconcile || afterProof || !pageAuthenticated;
                const reconciled = needsReconcile;
                const paymentStateKnown = await refreshCheckout(reconciled);
                needsReconcile = false;
                pageAuthenticated = true;
                if (!pending) return;
                // Compare native choice and consent as well as checkout state.
                // For opaque gateway state, do not replay a pre-authentication
                // payment action across a session/cart refresh. The next
                // deliberate native attempt needs no additional OTP.
                const current = snapshot();
                if (pending.snapshot?.value !== current?.value || pending.mobile !== billingMobile() ||
                    pending.paymentRevision !== paymentRevision ||
                    (reconciled && (!paymentStateKnown || !pending.snapshot?.comparable || !current?.comparable))) {
                    finishPayment(false, strings.checkout_changed, afterProof && pending.mobile===billingMobile());
                } else {
                    finishPayment(true);
                }
            } catch (error) {
                finishPayment(false, strings.checkout_refresh_failed);
            } finally {
                refreshing = false;
            }
        }

        function paymentAttempt() {
            if (pending) return pending.promise;
            if (refreshing) return Promise.resolve(false);
            let resolve;
            const promise = new Promise(done => { resolve = done; });
            get('cancel').hidden=false;
            get('cancel').textContent=strings.cancel_verification;
            const attempt = { promise, resolve, snapshot: snapshot(), mobile: billingMobile(), userId: 0, paymentRevision };
            if (get('profile-link')) get('profile-link').hidden = true;
            if (get('use-account-mobile')) get('use-account-mobile').hidden=true;
            get('retry').hidden = true;
            pending = attempt;
            (async () => {
                try {
                    if (root.dataset.enabled !== '1') throw new Error(strings.unavailable);
                    model = await request('status', { mobile: attempt.mobile });
                    if (pending !== attempt) return;
                    attempt.userId = model.user_id;
                    const native = get('native-link');
                    if (native) native.hidden = model.authenticated;
                    const phone=billingField();
                    // A raw nonempty native value is not necessarily a valid
                    // mobile. Use the same server normalizer as CheckoutGate.
                    // Never overwrite a host-owned noneditable phone or fall
                    // back to an unrelated number while it remains present.
                    if (attempt.mobile !== '' && !model.phone_usable) {
                        finishPayment(false,phone?strings.checkout_mobile_required:strings.checkout_phone_uneditable);
                        phone?.focus();
                        return;
                    }
                    if (model.authenticated && !model.native_session) {
                        finishPayment(false,strings.native_session_required);
                        return;
                    }
                    if (model.qualified) {
                        await confirmPayment(needsReconcile);
                        return;
                    }
                    if(phone && attempt.mobile===''){
                        finishPayment(false,strings.checkout_mobile_required);
                        phone.focus();
                        return;
                    }
                    reveal();
                    if (!model.phone_matches) {
                        finishPayment(false, strings.checkout_mismatch);
                        if (get('profile-link')) get('profile-link').hidden = false;
                        if (get('use-account-mobile') && model.account_mobile && billingField()) get('use-account-mobile').hidden=false;
                        if (!phone && attempt.mobile !== '') announce(strings.checkout_phone_uneditable,'error');
                        return;
                    }
                    mobile.value = attempt.mobile;
                    mode(model.authenticated ? (model.has_mobile ? 'step_up' : 'link') : 'login', { focus: true });
                    if (purpose === 'step_up' || (attempt.mobile && password.dataset.achRequired !== '1')) {
                        lock(true);
                        try { await send(); } catch (error) { failure(error); }
                        finally { lock(false); }
                    }
                } catch (error) {
                    finishPayment(false, error.message || strings.unavailable);
                }
            })();
            return promise;
        }

        function installCheckout() {
            // Observe actual interaction in opaque payment UI without reading
            // its values. Native programmatic updates are compared via state.
            const paymentInput = event => {
                if (pending && event.isTrusted && !root.contains(event.target) && event.target.closest?.(
                    '#payment, .wc-block-checkout__payment-method, .wc-block-checkout__express-payment, .wc-block-components-payment-methods')) {
                    paymentRevision++;
                }
            };
            document.addEventListener('input', paymentInput, true);
            document.addEventListener('change', paymentInput, true);
            get('use-account-mobile')?.addEventListener('click',()=>{
                if(!model?.authenticated||!model.account_mobile||pending||refreshing)return;
                const editable=billingField();
                if(!editable){announce(strings.checkout_phone_uneditable,'error');return;}
                if(kind==='blocks'){
                    const state=stores(),action=state?.data.dispatch(state.wc.cartStore);
                    if(typeof action?.setBillingAddress!=='function'){announce(strings.checkout_mismatch, 'error');return;}
                    action.setBillingAddress({...state.cart.getCustomerData().billingAddress,phone:model.account_mobile});
                }else{
                    editable.value=model.account_mobile;
                    editable.dispatchEvent(new Event('input',{bubbles:true}));
                    editable.dispatchEvent(new Event('change',{bubbles:true}));
                }
                get('use-account-mobile').hidden=true;
                get('profile-link').hidden=true;
                announce(strings.changed_billing);
            });
            get('cancel').addEventListener('click', () => {
                if (busy || refreshing) return;
                finishPayment(false);
                root.hidden = true;
            });
            if (kind === 'blocks') {
                const observer = window.wc?.blocksCheckoutEvents?.checkoutEvents?.onCheckoutValidation;
                if (typeof observer === 'function') {
                    observer(async () => {
                        if (await paymentAttempt()) return { type: 'success' };
                        // WC's validation rejection returns checkout to idle,
                        // but does not end an express attempt. Abort only the
                        // pre-payment express state; never restore opaque
                        // provider data or restart payment on the user's behalf.
                        const state = stores();
                        if (state?.payment?.isExpressPaymentStarted?.()) {
                            const actions = state.data.dispatch(state.wc.paymentStore);
                            if (typeof actions.__internalSetActivePaymentMethod === 'function' &&
                                typeof actions.__internalSetPaymentIdle === 'function') {
                                actions.__internalSetActivePaymentMethod('');
                                actions.__internalSetPaymentIdle();
                            }
                        }
                        return { type: 'error' };
                    }, 1);
                }
                // Unsupported JS adapters still have server enforcement;
                // expose the same verification after a direct button attempt.
                else document.addEventListener('click', event => {
                    if (!event.target.closest?.('.wc-block-components-checkout-place-order-button')) return;
                    if (permit) { permit = false; return; }
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const button = event.target.closest('.wc-block-components-checkout-place-order-button');
                    if (pending) return;
                    paymentAttempt().then(ok => { if (ok) { permit = true; button.click(); permit = false; } });
                }, true);
                return;
            }
            function intercept(event) {
                const native = classicForm();
                if (!native || event.target !== native) return;
                if (permit) return;
                event.preventDefault();
                event.stopImmediatePropagation?.();
                if (pending) return;
                const submitter = event.submitter;
                paymentAttempt().then(ok => {
                    if (!ok || !native.isConnected) return;
                    permit = true;
                    try {
                        if (kind === 'order-pay' || !window.jQuery) {
                            if (submitter && submitter.form === native) native.requestSubmit(submitter);
                            else native.requestSubmit();
                        } else window.jQuery(native).trigger('submit');
                    } finally { permit = false; }
                });
            }
            document.addEventListener('submit', intercept, true);
            const jq = window.jQuery;
            if (kind === 'classic' && jq && classicForm()) {
                // Native address-i18n reorders its form rows on country change.
                // Re-anchor only our own controller after that native operation.
                const anchor=()=>{
                    const row=billingField()?.closest('.form-row');
                    if(row && row.closest('form.checkout')===classicForm() && row.nextElementSibling!==root) row.after(root);
                };
                anchor();
                jq(document.body).on('country_to_state_changing.achAccounts wc_address_i18n_ready.achAccounts updated_checkout.achAccounts',
                    ()=>queueMicrotask(anchor));
                // Woo also exposes programmatic checkout submission through
                // checkout_place_order (e.g. custom payment buttons).
                jq(classicForm()).on('checkout_place_order.achAccounts', () => {
                    if (permit) return true;
                    if (!pending) paymentAttempt().then(ok => {
                        if (!ok) return;
                        permit = true;
                        try { jq(classicForm()).trigger('submit'); } finally { permit = false; }
                    });
                    return false;
                });
            }
        }

        const announce = (message, state = 'neutral') => setFeedback(status, message, state);
        const setField = (field, input, visible, required = visible) => {
            field.hidden = !visible;
            input.disabled = !visible;
            input.required = required && !checkout;
            input.dataset.achRequired = required ? '1' : '0';
        };
        const setTitle = (title) => {
            get('title').textContent = title;
        };
        const safeUrl = (raw) => {
            const url = new URL(raw, window.location.href);
            if (url.origin !== window.location.origin || url.username || url.password) {
                throw new RequestError('invalid_context', strings.unavailable);
            }
            return url;
        };
        function request(operation, values = {}) {
            return accountRequest(root.dataset.endpoint,root.dataset.context,strings,operation,values);
        }

        function updateTimer() {
            const now = Date.now();
            const seconds = Math.max(0, Math.ceil((resendAt - now) / 1000));
            resend.disabled = busy || seconds > 0;
            resend.textContent = strings.resend + (seconds ? ' (' + seconds + ')' : '');
            if (phase === 'code' && expiresAt > 0 && now >= expiresAt) {
                announce(strings.expired, 'error');
                submit.disabled = true;
            } else {
                submit.disabled = busy;
            }
        }

        function lock(value) {
            busy = value;
            root.setAttribute('data-ach-busy',value?'1':'0');
            form.setAttribute('aria-busy', value ? 'true' : 'false');
            // No competing flow transitions while a request is settling.
            for (const name of ['edit','cancel-profile','password-change','toggle-password','change','verify-profile','enroll','recover','retry','success-profile']) {
                const control = get(name);
                if (control) control.disabled = value;
            }
            for (const control of form.querySelectorAll('[data-ach-password-visibility]')) control.disabled = value;
            if (checkout) get('cancel').disabled = value || refreshing;
            mobile.readOnly = value || (checkout && Boolean(billingField() || billingMobile()));
            code.readOnly = value;
            password.readOnly = value;
            login.readOnly = value;
            for(const input of root.querySelectorAll('[data-ach-name],[data-ach-reset-new],[data-ach-reset-confirm]')) input.readOnly=value;
            syncRecoveryControls();
            updateTimer();
            syncPopupDismissal(root);
            if(!value&&phase==='uncertain'&&!get('retry').hidden)get('retry').focus();
        }

        function stopTimer() {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function clearPassword() {
            clearPasswordInput(password,get('toggle-password'));
        }
        function clearCredentials() {
            clearPassword();
            code.value = '';
            const trap=get('contact-reference');if(trap)trap.value='';
            for (const name of ['new-password','confirm-password','reset-new','reset-confirm']) {
                clearPasswordInput(get(name));
            }
        }
        function clearContinuations() {
            get('profile-fields').hidden=true;
            for(const field of root.querySelectorAll('[data-ach-name-field]')){
                field.hidden=true;const input=field.querySelector('input');
                input.disabled=true;input.required=false;input.value='';
            }
            get('reset-fields').hidden=true;
            for(const input of [get('reset-new'),get('reset-confirm')]){
                input.disabled=true;input.required=false;clearPasswordInput(input);
            }
        }
        function externalMethods() {
            return surface==='login' ? root.closest('[data-ach-auth-shell],[data-ach-embedded]')?.querySelector(':scope > .ach-auth-methods') : null;
        }
        function clearSuccess() {
            get('success').hidden=true;
            get('success-continue').hidden=true;
            get('title').hidden=false;desc.hidden=false;
            const methods=externalMethods();if(methods)methods.hidden=false;
        }
        function hideMethods() {
            get('retry').textContent=strings.retry_status;
            for(const name of ['recover','reset','native-link','change','password-change','verify-profile','enroll','cancel-profile','retry']){
                if(get(name))get(name).hidden=true;
            }
        }
        function mode(next, { focus = false, forcePassword = false } = {}) {
            stopTimer();clearChallenge();clearSuccess();clearContinuations();hideMethods();
            purpose = next;
            forceLinkPassword = forcePassword;
            const cap=capabilities();
            if (get('recover')) {
                get('recover').hidden = model.authenticated || !cap.first_link || !['recover','login'].includes(next);
                get('recover').textContent = next === 'recover' ? strings.return_mobile : strings.recover;
                get('reset').hidden = model.authenticated || !(cap.email_reset||cap.mobile_reset) || next==='password_reset';
            }
            if(get('native-link'))get('native-link').hidden=model.authenticated||next!=='login';
            phase = 'start';
            ticket = '';proof='';flowMobile='';uncertaintyMessage='';
            masked = '';
            expiresAt = 0;
            resendAt = 0;
            clearCredentials();
            get('masked').textContent = '';
            get('masked').hidden = true;
            get('password-change').hidden = !(surface === 'profile' && next === 'step_up' && profileIntent==='change');
            get('cancel-profile').hidden=surface!=='profile';
            // An existing native value/field is the single visible source.
            // Only an actually absent editable phone with no usable value
            // needs our small fallback (including order-pay).
            setField(get('mobile-field'), mobile, next !== 'step_up' && !(checkout&&(billingField()||billingMobile())));
            setField(get('login-field'), login, next === 'recover');
            setField(get('password-field'), password, next === 'recover' || (next === 'link' && (forcePassword || !model.can_link)));
            if (next === 'recover' && checkout) login.value = billingEmail();
            setField(get('code-field'), code, false);
            form.hidden = false;
            submit.hidden = false;
            submit.textContent = strings.send;
            edit.hidden = true;
            resend.hidden = true;
            if (surface === 'login') {
                setTitle(next==='recover'?strings.recover_title:next==='password_reset'?strings.reset_title:
                    model.registration_allowed ? strings.register : strings.login);
            }
            desc.textContent = next === 'recover' ? strings.recover_description : next==='password_reset'?strings.reset_phone:next === 'login' ? strings.phone
                : next === 'step_up' ? strings.step
                : next === 'link' && !model.has_mobile && !model.can_link ? strings.link_password_description
                : model.has_mobile ? strings.change : strings.link;
            current.hidden = next !== 'step_up';
            current.querySelector('bdi').textContent = model.masked_mobile || '';
            get('identity-icon').textContent='';
            if(surface==='profile'&&get('recovery'))get('recovery').hidden=true;
            announce('');
            lock(false);
            if (focus) (next==='recover'?login:!password.disabled?password:!mobile.disabled?mobile:submit).focus();
        }

        function codeMode(result) {
            clearChallenge();
            phase = 'code';
            expiresAt = Date.now() + Math.max(0, Number(result.expires_in) || 0) * 1000;
            resendAt = Date.now() + Math.max(0, Number(result.retry_after) || 0) * 1000;
            if (result.state === 'failed' && result.manual_available !== true) phase = 'failed';
            hideMethods();
            if(surface==='profile')get('cancel-profile').hidden=false;
            setField(get('mobile-field'), mobile, false);
            setField(get('password-field'), password, false);
            setField(get('login-field'), login, false);
            clearPassword();
            setField(get('code-field'), code, phase === 'code');
            get('masked').textContent = masked;
            get('masked').hidden = phase !== 'code' || !masked;
            current.hidden = phase !== 'failed' || !masked;
            current.querySelector('bdi').textContent = masked;
            get('identity-icon').textContent = '';
            desc.hidden = result.state !== 'accepted';
            desc.textContent = result.state === 'accepted' ? strings.sent : '';
            submit.hidden = phase === 'failed';
            submit.textContent = checkout ? strings.verify_pay : purpose==='password_reset'?strings.reset_code:strings.continue;
            edit.hidden = purpose === 'step_up';
            resend.hidden = false;
            if (result.state === 'failed') announce(result.manual_available===true?strings.manual_delivery_failed:strings.failed, 'error');
            else if (result.state === 'uncertain') announce(strings.uncertain, 'warning');
            else announce('');
            stopTimer();
            timer = window.setInterval(updateTimer, 1000);
            updateTimer();
            if (phase === 'code') code.focus(); else resend.focus();
        }

        function continuationMode(result) {
            stopTimer();hideMethods();clearContinuations();
            proof=result.proof;phase=result.outcome==='profile_required'?'profile_fields':'reset_fields';
            expiresAt=0;resendAt=0;clearCredentials();
            for(const [name,input] of [['mobile',mobile],['password',password],['login',login],['code',code]])setField(get(name+'-field'),input,false);
            edit.hidden=true;resend.hidden=true;get('masked').hidden=true;current.hidden=true;
            if(phase==='profile_fields'){
                if(!checkout)setTitle(strings.profile_required);
                desc.hidden=!checkout;desc.textContent=checkout?strings.profile_required:'';get('profile-fields').hidden=false;
                for(const node of root.querySelectorAll('[data-ach-name-field]')){
                    const field=result.fields?.[node.dataset.achNameField],input=node.querySelector('input');
                    node.hidden=!field;input.disabled=!field;input.required=field==='required'&&!checkout;
                    input.dataset.achRequired=field==='required'?'1':'0';
                }
                submit.textContent=checkout?strings.verify_pay:strings.continue;
                root.querySelector('[data-ach-name]:not(:disabled)')?.focus();
            }else{
                setTitle(strings.new_password);desc.hidden=true;desc.textContent='';get('reset-fields').hidden=false;
                for(const input of [get('reset-new'),get('reset-confirm')]){input.disabled=false;input.required=true;}
                submit.textContent=strings.new_password;get('reset-new').focus();
            }
            announce('');
        }

        function successState(message, {redirect=false,reset=false,title=strings.success_title}={}) {
            stopTimer();hideMethods();clearContinuations();
            phase='success';ticket='';proof='';clearCredentials();
            hideForm();get('title').hidden=true;desc.hidden=true;current.hidden=true;
            const methods=externalMethods();if(methods)methods.hidden=true;
            if(get('recovery'))get('recovery').hidden=true;
            if(get('cancel'))get('cancel').hidden=true;
            announce('');
            const success=get('success');
            get('success-title').textContent=title;
            get('success-message').textContent=message;
            success.hidden=false;success.focus();
            const link=get('success-continue');
            if(reset){
                // A reset does not sign in. Return to the ordinary login method.
                const loginUrl=safeUrl(root.dataset.loginUrl||root.dataset.return);
                link.href=loginUrl.href;link.textContent=strings.sign_in_again;link.hidden=false;
            }else if(redirect){
                link.href=safeUrl(root.dataset.return).href;link.hidden=false;
                window.location.assign(link.href);
            }
        }

        function clearChallenge() {
            ++challengeGeneration;
            challengeToken='';
            localChallenge=null;
            if(challengeWidget!==null){
                try{window.turnstile?.remove(challengeWidget);}catch(_){}
            }
            challengeWidget=null;
            const panel=get('challenge');
            if(panel){panel.replaceChildren();panel.hidden=true;}
        }

        async function showChallenge(result) {
            clearChallenge();
            const generation=challengeGeneration;
            const currentTicket=ticket;
            submit.textContent=strings.send;
            mobile.readOnly=true;
            setField(get('password-field'),password,false);
            clearPassword();
            edit.hidden=purpose==='step_up';
            announce(strings.challenge_required,'warning');
            const panel=get('challenge');
            if(result.provider==='local'){
                desc.hidden=true;
                panel.hidden=false;
                const state={nonce:null,answer:null,expected:null};
                localChallenge=state;
                if(result.question!==undefined){
                    if(!Array.isArray(result.question)||result.question.length!==2||!result.question.every(n=>Number.isInteger(n)&&n>=2&&n<=9)){
                        clearChallenge();throw new RequestError('challenge_unavailable',strings.challenge_unavailable);
                    }
                    panel.append(get('local-question').content.cloneNode(true));
                    panel.querySelector('[data-ach-question-text]').textContent=result.question.join(' + ')+' = ?';
                    state.expected=String(result.question[0]+result.question[1]);
                    state.answer=panel.querySelector('[data-ach-challenge-answer]');
                    state.answer.addEventListener('input',()=>state.answer.removeAttribute('aria-invalid'));
                    state.answer.focus();
                }
                announce(strings.challenge_work);
                const active=()=>!disposed&&generation===challengeGeneration&&ticket===currentTicket;
                if(!Number.isInteger(result.expires_in)||result.expires_in<=0){
                    clearChallenge();throw new RequestError('invalid_context',strings.challenge_expired);
                }
                const deadline=performance.now()+result.expires_in*1000;
                // Bound work by the existing signed flow lifetime, not a new
                // arbitrary timeout. Editing/dismissal stops all pending work.
                solveLocal(result.seed,result.bits,()=>active()&&performance.now()<deadline).then(nonce=>{
                    if(!active())return;
                    if(nonce===null){
                        clearChallenge();failure(new RequestError('invalid_context',strings.challenge_expired));return;
                    }
                    state.nonce=nonce;
                    announce(state.answer?strings.challenge_required:strings.challenge_complete);
                    // The user already requested a code. Work-only mode
                    // continues automatically without an extra click.
                    if(!state.answer&&!busy)void submitFlow();
                }).catch(()=>{
                    if(active()){clearChallenge();announce(strings.challenge_unavailable,'error');}
                });
                return;
            }
            if(result.provider!=='turnstile'||typeof result.sitekey!=='string'||!result.sitekey||typeof result.binding!=='string'||!result.binding){
                throw new RequestError('challenge_unavailable',strings.challenge_unavailable);
            }
            try {
                const api=await loadTurnstile();
                if(disposed||generation!==challengeGeneration||ticket!==currentTicket)return;
                panel.hidden=false;
                const handle=api.render(panel,{
                    sitekey:result.sitekey,action:'ach_otp',cData:result.binding,
                    theme:'auto',size:panel.clientWidth<300?'compact':'flexible','response-field':false,
                    callback(token){
                        if(generation!==challengeGeneration)return;
                        challengeToken=token;announce(strings.challenge_complete);
                    },
                    'expired-callback'(){
                        if(generation!==challengeGeneration)return;
                        challengeToken='';announce(strings.challenge_required,'warning');
                    },
                    'error-callback'(){
                        if(generation===challengeGeneration){
                            clearChallenge();announce(strings.challenge_unavailable,'error');
                        }
                        return true;
                    },
                    'timeout-callback'(){
                        if(generation===challengeGeneration){
                            clearChallenge();announce(strings.challenge_unavailable,'error');
                        }
                    },
                });
                if(generation===challengeGeneration){challengeWidget=handle;}else{api.remove(handle);}
            } catch(_) {
                clearChallenge();
                throw new RequestError('challenge_unavailable',strings.challenge_unavailable);
            }
        }

        async function send() {
            // A lost HTTP response is not evidence of failed delivery. Keep the
            // ticket and retry that exact issue request, never silently resend.
            if (ticket === '') {
                const entered = checkout && (billingField()||billingMobile()) ? billingMobile() : mobile.value;
                if(checkout&&billingField()&&!entered.trim()){
                    billingField()?.focus();
                    throw new RequestError('invalid_mobile',strings.checkout_mobile_required);
                }
                flowMobile = purpose==='step_up' && !checkout ? '' : entered;
                if (checkout && pending) pending.proofMobile = entered;
                const started = await request('start', { purpose, mobile: entered, password: password.value,
                    login: purpose === 'recover' ? login.value : '', contact_email: checkout ? billingEmail() : '',
                    contact_reference:get('contact-reference')?.value||'' });
                if(typeof started.ticket!=='string'||!started.ticket||typeof started.masked_mobile!=='string'){
                    throw new RequestError('network',strings.network);
                }
                ticket = started.ticket;
                masked = started.masked_mobile;
                clearPassword();
                phase = 'issue';
            }
            if(localChallenge){
                if(localChallenge.nonce===null){announce(strings.challenge_work);return;}
                const answer=(localChallenge.answer?.value||'').trim().replace(/[۰-۹٠-٩]/g,c=>String(c.charCodeAt(0)-(c.charCodeAt(0)>=1776?1776:1632)));
                if(localChallenge.answer&&!/^[0-9]{1,2}$/.test(answer)){
                    localChallenge.answer.setAttribute('aria-invalid','true');localChallenge.answer.focus();announce(strings.challenge_answer_required,'error');return;
                }
                if(localChallenge.answer&&String(Number(answer))!==localChallenge.expected){
                    localChallenge.answer.setAttribute('aria-invalid','true');localChallenge.answer.focus();announce(strings.challenge_wrong_answer,'error');return;
                }
                challengeToken='local:'+localChallenge.nonce+':'+(localChallenge.answer?String(Number(answer)):'');
            }
            if(challengeWidget!==null&&!challengeToken){
                announce(strings.challenge_required,'warning');return;
            }
            // Never reuse a redeemed token. A lost response first reconciles
            // the same ticket; if no send was reserved, a fresh widget follows.
            const token=challengeToken;
            clearChallenge();
            const result=await request('issue',{ticket,...(token?{challenge_token:token}:{})});
            if(result.state==='challenge_required'){await showChallenge(result);return;}
            if(!['accepted','failed','uncertain'].includes(result.state))throw new RequestError('network',strings.network);
            codeMode(result);
        }

        function failure(error) {
            if (phase === 'issue') {
                // Every issue retry is bound to the original signed ticket.
                // Storage errors or lost responses are not evidence of no send.
                submit.textContent = strings.retry;
                mobile.readOnly = true;
                setField(get('password-field'), password, false);
                clearPassword();
                edit.hidden = purpose === 'step_up';
                if(uncertainResult(error)){
                    announce(strings.issue_uncertain,'warning');
                    return;
                }
            }
            if (phase==='start' && uncertainResult(error)) {
                clearCredentials();
                // Start creates a ticket only, never sends a code. A missing
                // ticket cannot be reused; the user may deliberately restart.
                announce(strings.start_uncertain,'warning');
                return;
            }
            if (checkout && phase==='start' && ['invalid_input','invalid_mobile'].includes(error.code)) {
                const field=billingField();
                if (!field && billingMobile() !== '') {
                    finishPayment(false,strings.checkout_phone_uneditable);
                    return;
                }
                field?.focus();
            }
            if(error.code==='registration_pending'){
                uncertainCompletion(error.message||strings.completion_uncertain);
                return;
            }
            if (error.code === 'existing_account_required' && capabilities().first_link) {
                mode('recover', { focus: true });
                announce(error.message, 'error');
                return;
            }
            if (error.code === 'identity_changed' || error.code === 'invalid_context' || (['profile_fields','reset_fields'].includes(phase)&&error.code==='invalid_proof')) {
                ticket = '';proof='';
                clearChallenge();clearCredentials();
                get('retry').hidden = false;
                submit.hidden = true;
                resend.hidden = true;
            }
            announce(error.message || strings.unavailable, 'error');
        }

        async function completeOutcome(result, observed = null) {
            if(disposed)return;
            const outcomes={login:['authenticated','profile_required'],recover:['authenticated'],
                link:['linked'],step_up:['verified'],password_reset:['password_required','password_reset']};
            if(!outcomes[purpose]?.includes(result.outcome)){
                throw new RequestError('network',strings.network);
            }
            if(result.outcome==='profile_required'||result.outcome==='password_required'){
                if(typeof result.proof!=='string'||!result.proof)throw new RequestError('network',strings.network);
                continuationMode(result);return;
            }
            if(result.outcome==='password_reset'){
                successState('',{reset:true,title:strings.reset_done});return;
            }
            if(surface==='profile'){
                if(['change','enroll'].includes(profileIntent) && purpose==='step_up'){
                    model=observed||await request('status');
                    if(!model.native_session||!model.recent_proof)throw new RequestError('identity_changed',strings.unavailable);
                    if(profileIntent==='change'){mode('link',{focus:true});return;}
                    profileIntent='';profileView(true);get('recovery').open=true;get('recovery').querySelector('summary').focus();return;
                }
                profileIntent='';successState('',{title:strings.profile_saved});return;
            }
            if(checkout){
                successState('',{title:strings.profile_saved});
                await confirmPayment(true);
            }else successState('',{redirect:true,title:strings.sign_in_success});
        }
        async function reconcileCompletion() {
            // A lost completion response is not proof of success. Observe the
            // same mobile and native session; a fresh step-up additionally
            // needs a newly available recent proof, not an old broad one.
            const observed=await request('status',{mobile:flowMobile});
            if(!observed.authenticated||!observed.native_session||!observed.qualified||
                !observed.mobile_verified||!observed.phone_matches||!observed.recent_proof)return false;
            if(purpose==='password_reset')return false;
            if(purpose==='step_up' && model.recent_proof!==false)return false;
            if(['login','recover'].includes(purpose) && model.authenticated)return false;
            if(checkout && pending?.userId>0 && pending.userId!==observed.user_id)return false;
            const outcome=purpose==='step_up'?'verified':purpose==='link'?'linked':'authenticated';
            await completeOutcome({outcome},observed);
            return true;
        }

        function uncertainCompletion(message) {
            stopTimer();clearCredentials();clearContinuations();
            ticket='';proof='';phase='uncertain';uncertaintyMessage=message;
            hideForm();desc.hidden=true;current.hidden=true;
            hideMethods();
            if(surface==='profile')get('cancel-profile').hidden=false;
            get('retry').textContent=checkout?strings.continue_checkout:strings.review_status;
            get('retry').hidden=false;
            announce(message,'warning');
            get('retry').focus();
        }

        async function submitFlow(event) {
            event?.preventDefault();
            if (busy || disposed || root.closest('[data-ach-auth-shell],[data-ach-embedded]')?.getAttribute('aria-busy')==='true' || ['failed','success','uncertain'].includes(phase) || (checkout && !pending)) return;
            if (checkout) {
                for (const input of [mobile,login,password,code,...root.querySelectorAll('[data-ach-name]')]) {
                    if (!input.disabled && input.dataset.achRequired === '1' && !input.value.trim()) {
                        input.focus();announce(strings.required, 'error');return;
                    }
                }
            }
            lock(true);
            try {
                if (phase === 'code') {
                    await completeOutcome(await request('complete', {ticket,code:code.value}));return;
                }
                if(phase==='profile_fields'){
                    const names=Object.fromEntries([...root.querySelectorAll('[data-ach-name]:not(:disabled)')].map(input=>[input.dataset.achName,input.value]));
                    await completeOutcome(await request('continue_registration',{ticket,proof,...names}));return;
                }
                if(phase==='reset_fields'){
                    const next=get('reset-new'),confirm=get('reset-confirm');
                    if(next.value!==confirm.value)throw new RequestError('password_mismatch',strings.password_mismatch);
                    await completeOutcome(await request('reset_password',{ticket,proof,new_password:next.value,confirmation:confirm.value}));return;
                }
                await send();
            } catch (error) {
                if (['code','profile_fields'].includes(phase) && uncertainResult(error)) {
                    clearCredentials();
                    try { if(await reconcileCompletion())return; }
                    catch (_) { /* No blind resend or mutation retry. */ }
                    uncertainCompletion(strings.completion_uncertain);return;
                }
                if(phase==='reset_fields'&&uncertainResult(error)){
                    uncertainCompletion(strings.reset_uncertain);return;
                }
                failure(error);
            } finally {
                lock(false);
                if (phase === 'issue') mobile.readOnly = true;
            }
        }

        async function repeat() {
            if (busy || Date.now() < resendAt) return;
            // A deliberate resend creates a fresh ticket. Native password
            // authority may be required again; do not retain it in the DOM.
            mode(purpose, { focus: true, forcePassword: forceLinkPassword });
            if (purpose === 'recover' || (purpose === 'link' && (forceLinkPassword || !model.can_link))) return;
            lock(true);
            try {
                await send();
            } catch (error) {
                failure(error);
            } finally {
                lock(false);
                if (phase === 'issue') mobile.readOnly = true;
            }
        }

        function syncRecoveryControls() {
            const recovery=get('recovery');
            if(!recovery)return;
            for(const button of recovery.querySelectorAll('button[type="submit"]'))button.disabled=busy||Boolean(recoveryUncertain);
            for(const input of recovery.querySelectorAll('input'))input.readOnly=busy||Boolean(recoveryUncertain);
            for(const eye of recovery.querySelectorAll('[data-ach-password-visibility]'))eye.disabled=busy||Boolean(recoveryUncertain);
        }

        function configureRecovery(reconciled = false) {
            const recovery = get('recovery');
            if(!recovery)return;
            if(!model.authenticated||!model.managed_account){
                recovery.hidden=true;
                if(recoveryUncertain && reconciled){announce(recoveryUncertain.message,recoveryUncertain.state||'warning');recoveryUncertain=null;}
                syncRecoveryControls();
                return;
            }
            const cap=capabilities();
            const nativeEmail = document.querySelector('form.woocommerce-EditAccountForm #account_email');
            if (nativeEmail) {
                nativeEmail.readOnly = true;
                nativeEmail.required = false;
                nativeEmail.removeAttribute('aria-required');
                const marker = nativeEmail.closest('p')?.querySelector('.required');
                if (marker) marker.hidden = true;
                nativeEmail.title = strings.manage_email;
            }
            recovery.hidden = !model.recent_proof || !(cap.email_enrollment||cap.password_enrollment);
            get('recovery-email').hidden=!cap.email_enrollment;
            get('recovery-password').hidden=!cap.password_enrollment;
            get('enroll').hidden=Boolean(model.recent_proof)||!model.has_mobile||!(cap.email_enrollment||cap.password_enrollment);
            if(!recoveryUncertain || recoveryUncertain.operation!=='recovery_email')get('email').value=model.recovery_email||'';
            else get('email').value=recoveryUncertain.email;
            get('username').textContent = model.native_username || '';
            if(recoveryUncertain && !reconciled){
                get('retry').textContent=strings.review_status;
                get('retry').hidden=false;
            }
            if(reconciled && recoveryUncertain){
                // A status refresh establishes account state, not whether
                // mail arrived or which password was saved. Keep the warning
                // and permit only a new deliberate user action.
                if(recovery.hidden)announce(recoveryUncertain.message,recoveryUncertain.state||'warning');
                recoveryUncertain=null;
            }
            syncRecoveryControls();
        }

        async function recoverySubmit(event, operation) {
            event.preventDefault();
            const target = event.currentTarget;
            const button = target.querySelector('button[type="submit"]');
            if (button.disabled || busy || recoveryUncertain) return;
            const output = get('recovery-status');
            setFeedback(output, '');
            lock(true);
            target.setAttribute('aria-busy', 'true');
            try {
                let values;
                if (operation === 'recovery_email') {
                    values = { email: get('email').value };
                } else {
                    const next = get('new-password');
                    const confirm = get('confirm-password');
                    if (next.value !== confirm.value) {
                        throw new RequestError('password_mismatch', strings.password_mismatch);
                    }
                    values = { new_password: next.value, confirmation: confirm.value };
                }
                const result = await request(operation, values);
                const outcomes=operation==='recovery_email'?['already_confirmed','confirmation_requested']:['password_saved'];
                if(!outcomes.includes(result.outcome))throw new RequestError('network',strings.network);
                const confirmed = result.outcome === 'already_confirmed' || operation === 'recovery_password';
                setFeedback(output, result.outcome === 'already_confirmed' ? strings.email_confirmed
                    : operation === 'recovery_email' ? strings.email_requested : strings.password_saved,
                    confirmed ? 'success' : 'neutral');
                if (operation === 'recovery_password') {
                    clearPasswordInput(get('new-password'));
                    clearPasswordInput(get('confirm-password'));
                    if (result.session_qualified === false) {
                        recoveryUncertain={operation,email:get('email').value,message:strings.password_saved,state:'success'};
                        get('retry').textContent=strings.review_status;
                        get('retry').hidden=false;
                    }
                }
            } catch (error) {
                if(uncertainResult(error)){
                    clearCredentials();
                    const message=operation==='recovery_email'?strings.email_uncertain:strings.password_enrollment_uncertain;
                    recoveryUncertain={operation,email:get('email').value,message};
                    setFeedback(output,message,'warning');
                    get('retry').textContent=strings.review_status;
                    get('retry').hidden=false;
                }else setFeedback(output,error.message||strings.unavailable,'error');
            } finally {
                lock(false);
                target.setAttribute('aria-busy', 'false');
            }
        }

        function profileView(reconciled = false) {
            clearSuccess();clearContinuations();hideMethods();stopTimer();
            phase='profile';ticket='';proof='';uncertaintyMessage='';clearCredentials();hideForm();
            desc.textContent=model.has_mobile?(model.mobile_verified?strings.verified:strings.unverified):strings.no_mobile;
            current.hidden=!model.has_mobile;
            current.querySelector('bdi').textContent=model.masked_mobile||'';
            const icon=get('identity-icon');
            icon.textContent=model.mobile_verified?'✓':model.has_mobile?'!':'';
            icon.dataset.verified=model.mobile_verified?'1':'0';
            get('change').hidden=!model.has_mobile;
            get('verify-profile').hidden=Boolean(model.has_mobile&&model.mobile_verified);
            get('verify-profile').textContent=model.has_mobile?strings.verify_mobile:strings.add_mobile;
            announce('');configureRecovery(reconciled);
        }
        async function load() {
            if (root.dataset.enabled !== '1'||disposed) return;
            const reviewing=phase==='uncertain'||Boolean(recoveryUncertain);
            get('retry').hidden = true;
            clearSuccess();submit.hidden = false;
            if(surface!=='login'||phase==='uncertain')hideForm();
            if(phase==='uncertain')desc.hidden=true;
            if(reviewing)lock(true);
            submit.disabled=true;
            // The embedded shell may be visible before its status arrives.
            // Do not offer a transition which has no initialized model yet.
            const recover=get('recover');
            if(recover)recover.disabled=true;
            announce(reviewing?strings.checking:'');
            // Standalone guest document is emitted server-side, noncacheable,
            // and already has effective public method policy. No status
            // round trip is needed before rendering/using its initial form.
            if(surface==='login'&&root.closest('[data-ach-auth-shell]')&&!model){
                model={authenticated:false,registration_allowed:initialCapabilities.mobile_registration,capabilities:initialCapabilities};
                mode(initialPurpose);return;
            }
            try {
                model = await request('status');
                if(disposed)return;
                if (model.authenticated) {
                    const native = get('native-link');if(native)native.hidden=true;
                    if(surface==='login'){hideForm();hideMethods();desc.hidden=false;desc.textContent=strings.signed_in;return;}
                    if(surface==='profile'){profileView(true);return;}
                } else if (surface !== 'profile') mode(initialPurpose);
                else if(recoveryUncertain||phase==='uncertain'){
                    get('recovery').hidden=true;
                    // Re-enter the native account page; it owns the sign-in
                    // flow when the current session has actually ended.
                    window.location.reload();
                }
            } catch (error) {
                announce(uncertaintyMessage||recoveryUncertain?.message||error.message||strings.unavailable,
                    uncertaintyMessage||recoveryUncertain?'warning':'error');
                get('retry').hidden = false;
            } finally {
                if(reviewing)lock(false);
            }
        }

        if (checkout) {
            submit.addEventListener('click', submitFlow);
            form.addEventListener('keydown', event => {
                if (event.key === 'Enter' && event.target instanceof HTMLInputElement) submitFlow(event);
            });
        } else form.addEventListener('submit', submitFlow);
        edit.addEventListener('click', () => {
            mode(purpose, { focus: true, forcePassword: forceLinkPassword });
        });
        resend.addEventListener('click', repeat);
        get('recover')?.addEventListener('click', () => {
            if (busy || refreshing || !model || !capabilities().first_link || (checkout && !pending)) return;
            mode(purpose === 'recover' ? 'login' : 'recover', { focus: true });
        });
        get('change').addEventListener('click',()=>{
            profileIntent='change';
            mode(model.can_link?'link':'step_up',{focus:true});
        });
        get('verify-profile').addEventListener('click',()=>{profileIntent='';mode(model.has_mobile?'step_up':'link',{focus:true});});
        get('cancel-profile').addEventListener('click',async()=>{
            if(busy||disposed)return;
            const target=profileIntent==='enroll'?'enroll':profileIntent==='change'?'change':'verify-profile';
            profileIntent='';
            if(phase==='uncertain'){
                // Dismissing a dispatched operation is not a rollback.
                // Keep the unresolved presentation until native status is
                // observed; never restore the pre-operation profile model.
                await load();
                if(disposed||phase!=='profile')return;
            }else profileView();
            const control=get(target);
            if(control&&!control.hidden)control.focus();
            else if(!get('change').hidden)get('change').focus();
        });
        get('enroll')?.addEventListener('click',()=>{profileIntent='enroll';mode('step_up',{focus:true});});
        get('success-profile')?.addEventListener('click',()=>load());
        get('password-change').addEventListener('click', () => mode('link', { focus: true, forcePassword: true }));
        get('retry').addEventListener('click', () => {
            if (checkout) {
                if(phase==='uncertain'){finishPayment(false);root.hidden=true;}
                else finishPayment(false, strings.checkout_changed);
            } else if(phase==='uncertain'||recoveryUncertain)load();
            else if(surface==='login'&&model&&!model.authenticated)mode(initialPurpose,{focus:true});
            else load();
        });
        if (get('recovery')) {
            get('recovery-email').addEventListener('submit', event => recoverySubmit(event, 'recovery_email'));
            get('recovery-password').addEventListener('submit', event => recoverySubmit(event, 'recovery_password'));
        }
        if (checkout) installCheckout();
        else load();
    }

    // Ordinary method navigation uses the actual server-rendered shell.
    // Native extension-owned forms can keep their ordinary POST/navigation.
    let sequence=0;
    const navigations=new WeakSet();
    const drafts=new WeakMap();
    const shellSelector='[data-ach-auth-shell],[data-ach-embedded]';
    function local(raw){
        const url=new URL(raw,location.href);
        return url.origin===location.origin&&!url.username&&!url.password?url:null;
    }
    function shellFor(node){return node.closest(shellSelector);}
    function shellBusy(shell){
        return Boolean(shell&&(navigations.has(shell)||shell.querySelector('[data-ach-busy="1"]')));
    }
    function syncPopupDismissal(node){
        const popup=node.closest('.ach-accounts-popup');
        if(popup)popup.querySelector('[data-ach-popup-close]').disabled=shellBusy(popup.querySelector('[data-ach-embedded]'));
    }
    function clearNativeCredentials(form){
        for(const input of form.querySelectorAll('input[type="password"],input[autocomplete="current-password"],input[autocomplete="new-password"]')){
            clearPasswordInput(input);
        }
        for(const toggle of form.querySelectorAll('[data-ach-password-visibility]')){
            const input=document.getElementById(toggle.dataset.achPasswordVisibility);
            if(input&&form.contains(input))clearPasswordInput(input,toggle);
        }
    }
    function clearShellCredentials(shell){
        for(const root of shell.querySelectorAll('[data-ach-accounts]'))controllers.get(root)?.clearCredentials();
        for(const form of shell.querySelectorAll('form[data-ach-native-method]'))clearNativeCredentials(form);
    }
    function shellMessage(shell,message,state='neutral'){
        let notice=shell.querySelector('[data-ach-navigation-status]');
        if(!notice){
            notice=document.createElement('p');notice.dataset.achNavigationStatus='1';
            notice.setAttribute('role','status');notice.className='ach-auth-progress';
            const brand=shell.querySelector(':scope > .ach-auth-brand');
            if(brand)brand.after(notice);else shell.prepend(notice);
        }
        setFeedback(notice,message,state);
        notice.hidden=!message;
    }
    function shellStrings(shell){
        try{return {...JSON.parse(shell.dataset.achStrings||'{}'),...JSON.parse(shell.querySelector('[data-ach-accounts]')?.dataset.strings||'{}')};}
        catch(_){return {};}
    }
    function preserveDraft(shell){
        const previous=drafts.get(shell)||{};
        const mobile=shell.querySelector('[data-ach-mobile]'),login=shell.querySelector('[data-ach-login],input[autocomplete="username"]');
        if(mobile)previous.mobile=mobile.value;
        if(login&&!login.disabled)previous.login=login.value;
        return previous;
    }
    function replaceIds(node){
        const map=new Map(),prefix='ach-embedded-'+(++sequence)+'-';
        for(const field of node.querySelectorAll('[id]')){map.set(field.id,prefix+field.id);field.id=prefix+field.id;}
        for(const field of node.querySelectorAll('[for],[aria-labelledby],[aria-describedby],[aria-controls],[data-ach-password-visibility]')){
            for(const attr of ['for','aria-labelledby','aria-describedby','aria-controls','data-ach-password-visibility']){
                if(field.hasAttribute(attr))field.setAttribute(attr,field.getAttribute(attr).split(/\s+/).map(x=>map.get(x)||x).join(' '));
            }
        }
    }
    function initializeWithin(shell){
        shell.querySelectorAll('[data-ach-accounts]').forEach(initialize);
    }
    function installShell(shell,parsed,draft){
        const embedded=shell.hasAttribute('data-ach-embedded');
        for(const root of shell.querySelectorAll('[data-ach-accounts]'))controllers.get(root)?.dispose();
        const replacement=document.importNode(parsed,true);
        if(embedded){
            replacement.querySelector('.ach-auth-brand')?.remove();
            replacement.querySelector('.ach-auth-legal')?.remove();
            // Retain the original container and unique IDs. Do not import
            // executable scripts or a second native document.
            replaceIds(replacement);
            shell.replaceChildren(...replacement.childNodes);
            shell.dataset.achStrings=replacement.dataset.achStrings||'{}';
            shell.dataset.achReturn=replacement.dataset.achReturn||'';
            shell.dataset.achContext=replacement.dataset.achContext||'';
            shell.dataset.achEndpoint=replacement.dataset.achEndpoint||'';
        }else{
            shell.replaceWith(replacement);shell=replacement;
        }
        drafts.set(shell,draft);
        initializeWithin(shell);
        prepareVisibility(shell);
        const mobile=shell.querySelector('[data-ach-mobile]'),login=shell.querySelector('[data-ach-login],input[autocomplete="username"]');
        if(mobile&&draft.mobile)mobile.value=draft.mobile;
        if(login&&draft.login&&!login.value)login.value=draft.login;
        shell.querySelector('.ach-accounts')?.classList.add('ach-method-enter');
        const title=shell.querySelector('h2');
        if(title){title.tabIndex=-1;title.focus({preventScroll:true});}
        return shell;
    }
    function showNativeSuccess(shell, destination, strings) {
        clearShellCredentials(shell);
        for(const root of shell.querySelectorAll('[data-ach-accounts]'))controllers.get(root)?.dispose();
        const panel=document.createElement('section');
        panel.className='ach-accounts';
        const status=document.createElement('div');
        status.dataset.achSuccess='';status.setAttribute('role','status');status.setAttribute('aria-live','polite');
        status.tabIndex=-1;
        const mark=document.createElement('span');mark.className='ach-success-mark';
        mark.setAttribute('aria-hidden','true');mark.textContent='✓';
        const title=document.createElement('strong');title.textContent=strings.signed_in;
        const action=document.createElement('div');action.className='wp-block-button ach-primary-wrap';
        const link=document.createElement('a');link.className='wp-block-button__link wp-element-button ach-accounts-primary';
        link.href=destination.href;link.textContent=strings.success_continue;
        action.append(link);status.append(mark,title,action);panel.append(status);
        const brand=shell.querySelector('.ach-auth-brand');
        if(brand)shell.replaceChildren(brand,panel);else shell.replaceChildren(panel);
        status.focus({preventScroll:true});
    }

    async function navigateShell(shell,raw,{body=null,push=true,form=null}={}){
        const url=local(raw);
        if(!url||shellBusy(shell))return;
        const draft=preserveDraft(shell),strings=shellStrings(shell),embedded=shell.hasAttribute('data-ach-embedded');
        const original=shell;
        navigations.add(shell);shell.setAttribute('aria-busy','true');syncPopupDismissal(shell);
        shellMessage(shell,body?'':(strings.checking||'…'));
        if(form){
            form.setAttribute('aria-busy','true');
            form.querySelectorAll('button[type="submit"]').forEach(button=>{button.disabled=true;});
        }
        try{
            const response=await fetch(url,{method:body?'POST':'GET',body,credentials:'same-origin',cache:'no-store'});
            const destination=local(response.url);
            if(!response.ok||!destination)throw Error();
            const doc=new DOMParser().parseFromString(await response.text(),'text/html');
            const parsed=doc.querySelector('[data-ach-auth-shell]');
            if(!parsed){
                // A redirect can be a native extension challenge. Announce
                // successful sign-in only for the expected destination plus
                // a separately observed valid native browser session.
                if(body&&form?.dataset.achNativeMethod==='password'&&response.redirected&&
                    shell.dataset.achReturn&&local(shell.dataset.achReturn)?.href===destination.href&&
                    shell.dataset.achEndpoint&&shell.dataset.achContext){
                    try {
                        const observed=await accountRequest(shell.dataset.achEndpoint,shell.dataset.achContext,strings,'status');
                        if(observed.native_session===true)showNativeSuccess(shell,destination,strings);
                    } catch (_) { /* Native navigation remains authoritative. */ }
                }
                // Navigate by GET only; no synthetic wait or POST replay.
                window.location.assign(destination.href);return;
            }
            // If a native extension emitted scripts/extra interactive form
            // controls, preserve its actual document rather than injecting
            // executable code or silently bypassing its validation.
            if(parsed.querySelector('script,iframe,object,embed')||[...parsed.querySelectorAll('form[data-ach-native-method]')].some(form=>!simpleNativeForm(form))){
                if(!body){window.location.assign(destination.href);return;}
                throw Error();
            }
            shell=installShell(shell,parsed,draft);
            if(!embedded&&push)history.pushState({achAuth:true},'',destination.href);
        }catch(_){
            // An uncertain native POST is not retried. Offer a deliberate
            // safe GET to reconcile session or return to the form.
            shellMessage(shell,body?(strings.native_uncertain||strings.network):(strings.network||'…'),body?'warning':'error');
            // Do not offer another native POST from a stale uncertain form.
            if(body&&form)form.hidden=true;
            const notice=shell.querySelector('[data-ach-navigation-status]');
            if(notice){
                const link=document.createElement('a');link.className='ach-accounts-native';
                link.href=body?(shell.dataset.achReturn||url.href):url.href;
                if(local(link.href)){link.textContent=strings.retry_status||'↻';notice.append(' ',link);}
            }
        }finally{
            navigations.delete(original);shell.removeAttribute('aria-busy');syncPopupDismissal(shell);
            if(form){
                form.removeAttribute('aria-busy');
                form.querySelectorAll('button[type="submit"]').forEach(button=>{button.disabled=false;});
            }
        }
    }
    function simpleNativeForm(form){
        if(form.dataset.achAsync==='0'||form.querySelector('iframe,script,object,embed,[contenteditable]'))return false;
        const supported=new Set(['username','password','rememberme','email','woocommerce-login-nonce','woocommerce-register-nonce',
            '_wp_http_referer','redirect','login','register','log','pwd','user_login','user_email','_ach_nonce','ach_accounts_native_form','wp-submit']);
        return [...form.elements].every(field=>!field.name||supported.has(field.name));
    }
    function boot() {
        prepareVisibility(document);
        document.querySelectorAll('[data-ach-accounts]').forEach(initialize);
        document.querySelectorAll('.ach-accounts-popup').forEach((wrapper) => {
            const dialog = wrapper.querySelector('dialog');
            const open = wrapper.querySelector('[data-ach-popup-open]');
            const close = wrapper.querySelector('[data-ach-popup-close]');
            const shell=wrapper.querySelector('[data-ach-embedded]');
            const modal=typeof dialog.showModal==='function';
            if(!modal)dialog.setAttribute('data-ach-popup-fallback','');
            let previous=null;
            let presented=false;
            const isOpen=()=>dialog.hasAttribute('open');
            const dismissed=()=>{
                // The close event is queued by native dialogs. Do not let an
                // earlier dismissal clear or refocus a newly opened popup.
                if(!presented||isOpen())return;
                presented=false;
                clearShellCredentials(shell);
                previous?.focus();
                previous=null;
            };
            const dismiss=()=>{
                // Closing a presentation is not a rollback of a dispatched
                // account operation. Keep the popup visible while it settles.
                if(!isOpen()||shellBusy(shell))return;
                if(modal&&typeof dialog.close==='function')dialog.close();
                else dialog.removeAttribute('open');
                // Clear secrets immediately. Keep safe drafts and the same
                // live challenge/continuation, subject to server expiry.
                dismissed();
            };
            open.addEventListener('click', () => {
                if(isOpen())return;
                previous=document.activeElement;
                presented=true;
                if(modal)dialog.showModal();
                else dialog.setAttribute('open','');
                syncPopupDismissal(shell);
                if(!modal)close.focus();
            });
            close.addEventListener('click',dismiss);
            dialog.addEventListener('cancel',event=>{
                event.preventDefault();dismiss();
            });
            dialog.addEventListener('keydown',event=>{
                if(event.key==='Escape'&&!modal){
                    event.preventDefault();dismiss();
                }
            });
            dialog.addEventListener('close',dismissed);
        });
        // Pointer activation must not blur the active password field before
        // its selection is read. Keyboard activation retains button focus.
        document.addEventListener('mousedown',event=>{
            const button=event.target.closest('[data-ach-password-visibility]');
            if(button && event.button===0 && !button.disabled &&
                document.activeElement===document.getElementById(button.dataset.achPasswordVisibility)) {
                event.preventDefault();
            }
        });
        document.addEventListener('click',event=>{
            const visibility=event.target.closest('[data-ach-password-visibility]');
            if(visibility){
                const input=document.getElementById(visibility.dataset.achPasswordVisibility);
                if(input&&!input.disabled&&!visibility.disabled) setPasswordVisibility(input,visibility,input.type==='password');
                return;
            }
            const link=event.target.closest('a[data-ach-method],a[data-ach-reset],a[data-ach-native-link]');
            if(!link||event.defaultPrevented||event.button!==0||event.metaKey||event.ctrlKey||event.altKey||event.shiftKey||
                link.target==='_blank'||!local(link.href))return;
            const shell=shellFor(link);
            if(!shell)return;
            event.preventDefault();navigateShell(shell,link.href);
        });
        document.addEventListener('submit',event=>{
            const form=event.target;
            if(event.defaultPrevented||!form.matches('form[data-ach-native-method]')||!simpleNativeForm(form))return;
            const shell=shellFor(form);
            if(!shell||!local(form.action))return;
            event.preventDefault();
            if(shellBusy(shell))return;
            const body=new FormData(form);
            if(event.submitter?.name)body.append(event.submitter.name,event.submitter.value);
            // Do not retain passwords in a draft, history, or cached HTML.
            clearNativeCredentials(form);
            navigateShell(shell,form.action,{body,form});
        });
        const standalone=document.querySelector('[data-ach-auth-shell]');
        if(standalone){
            history.replaceState({achAuth:true},'',location.href);
            window.addEventListener('popstate',event=>{
                const shell=document.querySelector('[data-ach-auth-shell]');
                if(shell&&event.state?.achAuth)navigateShell(shell,location.href,{push:false});
            });
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
