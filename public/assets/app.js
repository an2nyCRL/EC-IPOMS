import {mountAuth,takeAccountLink,mountAccount,mountStaff,promptReauthentication} from './auth-v064.js?v=0.7.10';
import {mountInventory} from './inventory-v064.js?v=0.7.10';
import {mountReports} from './reports-v064.js?v=0.7.8';
import {mountPaymentSettings,openPaymentQr} from './payment-qr-v064.js?v=0.7.8';
import {mountTables,flavorPickerMarkup,bindFlavorPicker,readFlavorChoices,validFlavorChoices,regularKitchenMarkup} from './service-v064.js?v=0.7.8';
let accountLinkToken=takeAccountLink();
/* EC-IPOMS client: no credentials or access roles in browser storage. Server checks every action. */
const root = document.querySelector('#app'), modal = document.querySelector('#modal');
let state = {
    csrf: '', user: null, scope: null
}, page = 'dashboard', cache = {}, cart = [], query = '', category = 'All', flow = {};
// Request/session coordination. Nothing in this state is persisted to browser storage.
let viewEpoch = 0, authEpoch = 0, pendingWrites = 0, serverOffset = 0, mutationEpoch = 0;
const viewReads = new Set();
let cartSaving = false, cartAttempt = null, cartOpen = false;
const MAX_CART_LINE_QUANTITY = 1000;
let cartTableId=0,cartVisitId=0,cartFirstFlavors=[],cartServiceNote='';
let menuFilters = {subcategory:'All',group:'All',temperature:'All',serving:'All'};
let inventoryTab='stock', inventoryQuery='', inventoryStatus='active', catalogTab='items', catalogQuery='';
let lastHumanAt = Date.now(), lastHeartbeatAt = Date.now(), checkingSession = false;
let sessionCheckAt = Date.now();
const browsing = {
    orders: {
        page: 0, id: '', status: '', from: '', to: ''
    },
    sessions: { page: 0, view: 'active' },
    initial: { page: 0, view: 'initial' },
    refills: { page: 0, view: 'active' },
    penalties: { page: 0, view: 'active' },
    adjustments: { page: 0, view: 'active' },
    approvals: { page: 0, view: 'active' }, days: { page: 0 }, stock: { page: 0 }, receipts: { page: 0 }, usage: { page: 0 }, movements: { page: 0 }, counts: { page: 0 }, logins: { page: 0 }, audit: { page: 0 }
};
function staleResponse() {
    return Object.assign(new Error('Superseded request.'), { code: 'STALE_RESPONSE' });
}
function isAccessError(error) {
    return ['LOGIN_REQUIRED', 'ACCESS_REVOKED', 'SESSION_EXPIRED', 'TERMINAL_REQUIRED'].includes(error.code);
}
function startView() {
    viewEpoch++;
    for (const c of viewReads)
        c.abort();
    viewReads.clear();
    return viewEpoch;
}
function parseServerTime(value) {
    return Date.parse(/(?:Z|[+-]\d\d:\d\d)$/.test(value || '') ? value : String(value).replace(' ', 'T') + 'Z');
}
function lockWorkspace(message = 'Sign in again.', showLogin = true) {
    authEpoch++;
    startView();
    for (const d of $$('dialog[open]'))
        d.close();
    modal.innerHTML = '';
    state = {
        csrf: state.csrf, environment: state.environment, terminal: state.terminal, demo_owner_showcase: state.demo_owner_showcase, user: null, scope: null
    };
    cache = {};
    flow = {};
    cart = [];
    cartTableId=0;cartVisitId=0;cartFirstFlavors=[];cartServiceNote='';
    cartSaving = false;
    cartAttempt = null;
    cartOpen = false;
    Object.values(browsing).forEach(x => {
        x.page = 0;
    });
    browsing.orders = {
        page: 0, id: '', status: '', from: '', to: ''
    };
    page = 'dashboard';
    if (!showLogin)
        authFrame('Securing this register.', 'Please wait while the server closes this session.', '<p role="status">Confirming sign-out…</p>');
    else if (state.terminal) terminalLogin().catch(handleError); else authLogin();
    toast(message, true);
}
function pageData(value) {
    // Accept legacy captured array responses; current paged routes provide explicit metadata.
    return Array.isArray(value) ? {
        items: value, page: 0, page_size: value.length || 50, total: value.length, has_more: false
    } : value;
}
function queryString(filters) {
    return new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '' && v !== undefined)).toString();
}
function pager(data, scope) {
    const p = pageData(data), first = p.items.length ? p.page * p.page_size + 1 : 0, last = p.items.length ? p.page * p.page_size + p.items.length : 0;
    return `<div class="pager" aria-label="${esc(scope)} pages"><span role="status">${first}–${last} of ${p.total} records</span><div class="actions"><button data-act="page-back" data-id="${esc(scope)}" ${p.page <= 0 ? 'disabled' : ''}>Previous</button><button data-act="page-next" data-id="${esc(scope)}" ${!p.has_more ? 'disabled' : ''}>Next</button></div></div>`;
}
function queueTabs(scope, current) {
    return `<div class="tabs" aria-label="${esc(scope)} view">${[['active', 'Unfinished work'], ['history', 'Finished history']].map(([v, t]) => `<button data-act="queue-view" data-id="${scope}:${v}" aria-pressed="${v === current}" class="${v === current ? 'active' : ''}">${t}</button>`).join('')}</div>`;
}
function closeNavigation() {
    const sidebar = $('.sidebar');
    if (!sidebar)
        return;
    sidebar.classList.remove('open');
    $('#nav-backdrop')?.classList.add('hidden');
    $('.mobile-nav')?.setAttribute('aria-expanded', 'false');
    if (window.matchMedia('(max-width:900px)').matches)
        $('.workspace')?.removeAttribute('inert');
    $('.mobile-nav')?.focus();
}
function openNavigation() {
    const sidebar = $('.sidebar');
    if (!sidebar)
        return;
    sidebar.classList.add('open');
    $('#nav-backdrop')?.classList.remove('hidden');
    $('.mobile-nav')?.setAttribute('aria-expanded', 'true');
    if (window.matchMedia('(max-width:900px)').matches)
        $('.workspace')?.setAttribute('inert', '');
    $('.nav-close')?.focus();
}
function closeDialog() {
    if (modal.dataset.busy === 'true') {
        toast('Wait for the current operation to finish.', true);
        return;
    }
    if (modal.dataset.uncertain === 'true' && !confirm('This operation may already be saved. Close this form and check its saved record before starting another attempt?'))
        return;
    modal.close();
    modal.innerHTML = '';
}
// A second native dialog preserves the transaction draft below it. Successful reauth
// NEVER replays the business operation; the operator reviews and confirms again.
let freshPromise = null;
async function ensureFreshFactor() {
    return promptReauthentication({api,onVerified:()=>{}});
}
function centsFromText(value) {
    const text = String(value).trim();
    if (!/^\d+(?:\.\d{1,2})?$/.test(text))
        return null;
    const [whole, part = ''] = text.split('.');
    const amount = Number(whole) * 100 + Number(part.padEnd(2, '0'));
    return Number.isSafeInteger(amount) ? amount : null;
}
function describePayload(value) {
    const names = {
        menu_item_id: 'Menu item', source_id: 'Menu item / flavor', inventory_id: 'Inventory item', quantity: 'Quantity', method: 'Payment method', amount: 'Amount (PHP)', role_id: 'Assigned role', target_id: 'Record', kind: 'Adjustment type', quantity_per_unit: 'Base units per item', status: 'Status', confirm: 'Confirmed'
    };
    const describe = v => Array.isArray(v) ? (v.length ? `<ol class="change-items">${v.map(x => `<li>${describe(x)}</li>`).join('')}</ol>` : '<span class="muted">None</span>') : v && typeof v === 'object' ? `<dl class="change-list">${Object.entries(v).map(([key, val]) => `<div><dt>${esc(names[key] || key.replaceAll('_', ' '))}</dt><dd>${describe(val)}</dd></div>`).join('')}</dl>` : v === null || v === '' ? '<span class="muted">Not provided</span>' : esc(typeof v === 'boolean' ? (v ? 'Yes' : 'No') : v);
    return describe(value);
}
const $ = (s, el = document) => el.querySelector(s), $$ = (s, el = document) => [...el.querySelectorAll(s)];
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
}[c]));
const money = n => new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(n || 0) / 100);
const stock = n => (Number(n || 0) / 10000).toLocaleString('en-PH', { maximumFractionDigits: 4 });
const fixed = n => (Number(n || 0) / 100).toFixed(2), key = () => Array.from(crypto.getRandomValues(new Uint8Array(24)), b => b.toString(16).padStart(2, '0')).join('');
const today = () => new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit'
}).format(new Date());
const date = v => v ? new Date(String(v).replace(' ', 'T') + 'Z').toLocaleString('en-PH', {
    month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Manila'
}) : 'Not yet';
function statusLabel(value) {
    const labels={pending:'Pending',paid:'Paid',cancelled:'Cancelled',pending_kitchen:'Waiting for kitchen',in_progress:'Preparing',ready:'Ready to serve',served:'Served',completed:'Completed',active:'Active',available:'Available',unavailable:'Unavailable',inactive:'Inactive',not_started:'Waiting for first serving',awaiting_diners:'Waiting for first serving',ended:'Ended',expired:'Time ended',released:'Released',waiting:'Waiting for first serving',pending_approval:'Awaiting approval',reconciliation_required:'Needs payment review',approved:'Approved',rejected:'Rejected',settling:'Being settled',settled:'Settled',failed:'Failed',draft:'Draft',open:'Open',closed:'Closed',saving:'Saving',checking:'Checking saved order',unsaved:'Unsaved',confirmed:'Confirmed',cash:'Cash',gcash:'GCash',card:'Card'};
    if(labels[value])return labels[value];
    const text=String(value||'').replaceAll('_',' ');return text?text[0].toUpperCase()+text.slice(1):'—';
}
const badge = v => `<span class="badge ${esc(v)}">${esc(statusLabel(v))}</span>`;
function actionLabel(value) {
    return ({'order.edit':'Edit order','order.cancel':'Cancel order','payment.tender':'Correct payment method','payment.refund':'Refund payment','payment.edit':'Correct payment details','discount.identity':'Review discount evidence','penalty.void':'Void leftover charge','day.close':'Close business day','catalog.menu':'Change menu item','catalog.discount':'Change discount','inventory.adjust':'Correct inventory'})[value]||statusLabel(String(value||'').replaceAll('.',' '));
}

const icon = name => `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${({
    dashboard: 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z', pos: 'M3 5h18v12H3zM8 21h8M12 17v4M7 9h3M14 9h3M7 13h10', orders: 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 7h6M9 11h6M9 15h4', sessions: 'M3 6h18v12H3zM6 18v3M18 18v3M6 6V3M18 6V3M8 10h8M12 8v6', kitchen: 'M4 20h16M7 16V9M17 16V9M5 9a4 4 0 0 1 2-7 5 5 0 0 1 10 0 4 4 0 0 1 2 7z', penalties: 'M12 3 2 21h20zM12 9v5M12 17v1', tables: 'M3 6h18v11H3zM6 17v4M18 17v4M8 6V3M16 6V3M8 11h8M12 8v6', inventory: 'M3 7 12 2l9 5v11l-9 5-9-5zM3 7l9 5 9-5M12 12v11M7 4l10 5', approvals: 'M12 2 3 6v6c0 5 9 10 9 10s9-5 9-10V6zM8 12l3 3 5-6', reports: 'M4 21V9M10 21V3M16 21v-9M22 21H2', users: 'M8 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M1 21v-3a7 7 0 0 1 14 0v3M17 4a4 4 0 0 1 0 7M17 14a6 6 0 0 1 6 6', account: 'M12 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6M5 20a7 7 0 0 1 14 0M3 22h18', catalog: 'M4 4h16v16H4zM4 9h16M9 9v11', adjustments: 'M4 7h16M4 12h16M4 17h16M8 3v18M16 3v18', billing: 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 7h6M9 11h6M9 15h3', paymentSettings: 'M3 3h6v6H3zM15 3h6v6h-6zM3 15h6v6H3zM15 15h2v2h-2zM19 19h2v2h-2zM19 13h2M13 19v2M13 13h2', security: 'M7 10V7a5 5 0 0 1 10 0v3M5 10h14v12H5zM12 14v4'
})[name] || 'M4 4h16v16H4z'}"/></svg>`;
function toast(text, error = false) {
    const t = $('#toast');
    t.textContent = text;
    t.className = error ? 'error' : '';
    t.style.display = 'block';
    clearTimeout(toast.timer);
    toast.timer = setTimeout(() => t.style.display = 'none', error ? 9000 : 4500);
}
async function api(path, body, options = {}) {
    const epoch = authEpoch, navigation = viewEpoch;
    const mutation = body !== undefined;
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), options.timeout ?? 20000);
    if (!mutation && !options.background)
        viewReads.add(controller);
    if (mutation) {pendingWrites++;mutationEpoch++;}
    try {
        const response = await fetch('/api' + path, {
            method: mutation ? 'POST' : 'GET', credentials: 'same-origin', signal: controller.signal,
            headers: mutation ? { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf } : {},
            body: mutation ? JSON.stringify(body) : undefined
        });
        const obj = await response.json();
        // A response from a former login must never repopulate the current user's state.
        if (epoch !== authEpoch)
            throw staleResponse();
        if (!mutation && !options.background && navigation !== viewEpoch)
            throw staleResponse();
        if (!obj.ok) {
            const error = new Error(obj.error?.message || 'Request failed.');
            error.code = obj.error?.code;
            error.status = response.status;
            error.fields=obj.error?.details?.fields||{};
            error.uncertain = mutation && response.status >= 500;
            if (isAccessError(error) && !options.deferAccessFailure)
                lockWorkspace('Your session ended or your access changed. Sign in again.');
            throw error;
        }
        if (!mutation && !options.background && navigation !== viewEpoch)
            throw staleResponse();
        if (obj.data?.csrf)
            state.csrf = obj.data.csrf;
        if (obj.data?.server_time)
            serverOffset = parseServerTime(obj.data.server_time) - Date.now();
        if (path === '/state' && obj.data?.session)
            state.session = obj.data.session;
        else if (!options.background && !path.includes('poll=1') && path !== '/state' && ['normal','pos'].includes(state.scope) && state.session) {
            state.session.idle_until = new Date(Date.now() + serverOffset + (state.scope === 'pos' ? 120000 : 900000)).toISOString();
        }
        if (obj.data?.logout)
            lockWorkspace('Your security details changed. Sign in again.', !options.deferLogout);
        return obj.data;
    }
    catch (error) {
        if (epoch !== authEpoch && !isAccessError(error))
            throw staleResponse();
        if (error.code === 'STALE_RESPONSE')
            throw error;
        if (error.name === 'AbortError' && navigation !== viewEpoch && !mutation)
            throw staleResponse();
        if (!error.status && !error.code) {
            error.uncertain = mutation;
            error.message = mutation
                ? 'The response was interrupted. The operation may have been saved. Check saved state before retrying.'
                : 'Unable to load the records. Check the local connection and try again.';
        }
        throw error;
    }
    finally {
        clearTimeout(timer);
        viewReads.delete(controller);
        if (mutation)
            pendingWrites--;
    }
}
async function boot() {
    // Receipt credentials stay in a fragment only until this page starts. Remove
    // them before any request, including malformed/expired-code failure paths.
    if (location.hash.startsWith('#receipt/')) {
        const encoded = location.hash.slice(9);
        history.replaceState(null, '', location.pathname);
        let token;
        try { token=decodeURIComponent(encoded); }
        catch { receiptAccessFailure({code:'RECEIPT_INVALID'}); return; }
        await receiptToken(token);
        return;
    }
    if (location.pathname.replace(/\/$/, '') === '/receipt') {
        receiptEntry();
        return;
    }
    try {
        state = await api('/state');
        if(accountLinkToken){const token=accountLinkToken;accountLinkToken=null;await mountAuth({root,api,state,token,onAuthenticated:afterSignIn});return;}
        if (['normal','pos'].includes(state.scope))
            await renderPage();
        else if (['onboarding', 'factor_enrollment', 'assisted_enrollment'].includes(state.scope))
            await enrollment();
        else if (state.scope === 'preauth')
            authMfa();
        else if (state.terminal)
            await terminalLogin();
        else
            authLogin();
    }
    catch (e) {
        setup(e);
    }
}
function setup(e) {
    root.innerHTML = `<div class="auth"><aside class="auth-aside"><div class="wordmark"><span class="emblem">e</span><strong>Eclissi Cafe</strong></div><div><h1>A considered space.<br>A connected service.</h1><p>Your local POS workspace keeps orders, kitchen service and accountability together.</p></div><small>EC-IPOMS / installation</small></aside><main class="auth-main"><section class="auth-box"><div class="eyebrow">SERVER SETUP</div><h1>Let’s connect your workspace.</h1><p>${esc(e.message)}</p><div class="notice">Open <strong>START_HERE.md</strong> in the project on your laptop. Check the existing private configuration and install the locked dependencies. Follow the upgrade guide for an existing database; initialize only a genuinely new installation.</div><p class="mono">php bin/console.php doctor</p><button class="primary" data-act="boot">Check again</button><p class="hint">No database, email or owner credentials are pre-filled. This screen does not provide an installation bypass.</p></section></main></div>`;
}
function authFrame(title, subtitle, body, steps = 0) {
    root.innerHTML = `<div class="auth"><aside class="auth-aside"><div class="wordmark"><span class="emblem">e</span><div><strong>Eclissi</strong><small>CAFE &amp; KITCHEN</small></div></div><div><div class="eyebrow">OPERATIONS, TOGETHER</div><h1>Good service<br>starts here.</h1><p>A focused workspace for the front counter, kitchen and everyone keeping the cafe running.</p></div><small>EC-IPOMS &nbsp; / &nbsp; Private staff access</small></aside><main class="auth-main"><section class="auth-box"><span class="emblem">e</span>${steps ? `<div class="progress">${[1, 2, 3, 4].map(n => `<span class="${n <= steps ? 'done' : ''}"></span>`).join('')}</div>` : ''}<h1>${esc(title)}</h1><p>${esc(subtitle)}</p>${body}</section></main></div>`;
}
const field = (name, label, type = 'text', value = '', extra = '') => `<div class="field"><label for="f-${esc(name)}">${esc(label)}</label><div class="${type==='password'?'password-control':'input-control'}"><input id="f-${esc(name)}" name="${esc(name)}" type="${type}" value="${esc(value)}" ${extra}>${type==='password'?`<button type="button" data-password-toggle="f-${esc(name)}" aria-label="Show password" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button>`:''}</div></div>`;
const select = (name, label, items, value = '', extra = '') => `<div class="field"><label for="f-${esc(name)}">${esc(label)}</label><select id="f-${esc(name)}" name="${esc(name)}" ${extra}>${items.map(x => {
    let [v, t] = Array.isArray(x) ? x : [x, statusLabel(x)];
    return `<option value="${esc(v)}" ${String(v) === String(value) ? 'selected' : ''}>${esc(t)}</option>`;
}).join('')}</select></div>`;
const check = (name, label) => `<label class="check"><input type="checkbox" name="${esc(name)}"><span>${esc(label)}</span></label>`;
const form = (name, body, button = 'Continue') => `<form novalidate data-form="${name}">${body}<p class="error-text form-error" role="alert" tabindex="-1"></p><button class="primary" type="submit">${button}</button></form>`;
const dataOf = form => {
    const d = Object.fromEntries(new FormData(form));
    $$('input[type=checkbox][name]', form).forEach(x => d[x.name] = x.checked);
    return d;
};
function authLogin() {
    startView();flow={};
    return mountAuth({root,api,state,onAuthenticated:afterSignIn,onTerminal:()=>terminalLogin()}).catch(setup);
}
async function afterSignIn(result={}) {
    authEpoch++;startView();cache={};cart=[];cartAttempt=null;cartFirstFlavors=[];cartTableId=0;cartVisitId=0;page='dashboard';notifyAccessChange();await boot();
    if(state.scope==='normal'&&Number(state.user?.is_owner)===1&&result?.classroom_inventory?.status==='pending'&&typeof result.classroom_inventory.message==='string')toast(result.classroom_inventory.message,true);
}
function authMfa() {
    authFrame('One more check.', 'Business Owners confirm an enrolled hardware key before entering the owner workspace.', form('login-mfa', field('code', 'Authenticator code', 'text', '', 'inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" class="code-input"'), 'Verify and enter') + `<button data-act="login-hardware">Use my owner hardware key</button><button class="quiet" data-act="logout">Back to sign in</button>`);
    if (state.user?.is_owner || flow.factor_kind === 'webauthn')
        $('form[data-form=login-mfa]').classList.add('hidden');
}
function authRegister() {return mountAuth({root,api,state,mode:'register',onAuthenticated:afterSignIn}).catch(setup);}
function emailStep() {
    authFrame('Check your email.', 'Enter the eight-digit code on this screen. Codes expire after ten minutes; five failed checks require a new request.', form('verify-email', field('code', 'Verification code', 'text', '', 'required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{8}" maxlength="8" class="code-input"'), 'Verify email') + `<button class="quiet" data-act="resend-email">Request another code</button><p class="hint">Request ${esc(flow.challenge_id || '')}</p>`, 2);
}
function passwordStep() {
    const reset = flow.kind === 'password_reset', assisted = flow.kind === 'assisted_recovery';
    const staffRegistration = !reset && !assisted && !flow.is_owner;
    const pinFields = staffRegistration ? field('pin', 'Choose your personal six-digit PIN', 'password', '', 'required inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="new-password"') + field('pin_confirmation', 'Confirm your PIN', 'password', '', 'required inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="new-password"') + '<p class="hint">Use a PIN that is not a repeated digit or a simple sequence. Never share it.</p>' : '';
    const subtitle = reset ? 'Verify your email and choose a new password. Business Owners must also use their existing hardware key. A reset disables your old staff PIN.' : assisted ? 'Finish the approved recovery with your own password. Set a new PIN from My account after signing in.' : flow.is_owner ? 'Choose your own password, then enroll your primary and spare owner hardware keys.' : 'Choose a password of 6–15 characters and a personal PIN. Your approved employee account will be ready when this step is saved.';
    authFrame(reset ? 'Choose a new password.' : 'Make this account yours.', subtitle, form('set-password', field('password', 'New password', 'password', '', 'required data-password-policy="6-15" autocomplete="new-password"') + field('confirmation', 'Confirm password', 'password', '', 'required data-password-policy="6-15" autocomplete="new-password"') + pinFields + (reset ? check('hardware', 'I am a Business Owner — verify with my enrolled hardware key') : '')), 3);
}
function authForgot() {return mountAuth({root,api,state,mode:'forgot',onAuthenticated:afterSignIn}).catch(setup);}
function authAssisted() {
    flow = { kind: 'assisted_recovery' };
    authFrame('Approved recovery.', 'Use this only after two owners have reviewed your case and the 24-hour notification hold has elapsed.', form('assisted-request', field('case_id', 'Approved recovery case number', 'number', '', 'required min="1"'), 'Request verification') + `<button class="quiet" data-act="login">Back to sign in</button>`);
}
async function enrollment() {
    state = await api('/state');
    const owner = Number(state.user?.is_owner) === 1, hardware = owner || state.scope === 'factor_enrollment';
    authFrame(hardware ? 'Enroll your hardware keys.' : 'Complete legacy enrollment.', owner ? 'Register your primary and separately stored spare hardware keys. Owner activation requires the protected ownership procedure.' : hardware ? 'Register two eligible primary and spare hardware keys. You remain a Lead Operator; preparing keys does not grant ownership.' : 'Continue your earlier restricted setup. New employee invitations use email, password and PIN.', `<div class="stack">${hardware ? '' : '<button class="primary" data-act="enroll-totp">Set up authenticator app</button>'}<button data-act="enroll-hardware">Add hardware key</button><button data-act="enroll-finish">Finish enrollment</button><button class="quiet" data-act="logout">Sign out</button></div><div id="enroll-details" class="subsection"></div>`, 4);
}
async function beginTotp() {
    const r = await api('/auth/totp-start', {});
    flow.authenticator_id = r.authenticator_id;
    $('#enroll-details').innerHTML = `<div class="notice">Enter this setup key manually in your authenticator app. Never share it.</div><p class="mono">${esc(r.secret)}</p>${form('totp-confirm', field('code', 'Code from your authenticator', 'text', '', 'required inputmode="numeric" pattern="[0-9]{6}" maxlength="6"'), 'Confirm authenticator')}`;
}
const toBytes = s => Uint8Array.from(atob(s.replaceAll('-', '+').replaceAll('_', '/')), c => c.charCodeAt(0));
const to64 = b => b ? btoa(String.fromCharCode(...new Uint8Array(b))).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '') : null;
async function webProof(purpose = 'reauth', create = false, resetProof = null) {
    if (!window.PublicKeyCredential)
        throw new Error('This browser cannot use WebAuthn. Use a supported browser on the configured HTTPS origin.');
    const r = await api('/auth/webauthn-options', {
        kind: create ? 'create' : 'get', purpose, ...(resetProof ? { reset_proof: resetProof } : {})
    });
    const o = r.publicKey;
    o.challenge = toBytes(o.challenge);
    if (o.user)
        o.user.id = toBytes(o.user.id);
    for (const k of ['allowCredentials', 'excludeCredentials'])
        if (o[k])
            o[k] = o[k].map(x => ({ ...x, id: toBytes(x.id) }));
    const c = create ? await navigator.credentials.create({ publicKey: o }) : await navigator.credentials.get({ publicKey: o });
    if (!c)
        throw new Error('Authenticator operation cancelled.');
    const response = { clientDataJSON: to64(c.response.clientDataJSON) };
    if (create) {
        response.attestationObject = to64(c.response.attestationObject);
        response.transports = c.response.getTransports?.() || [];
    }
    else {
        response.authenticatorData = to64(c.response.authenticatorData);
        response.signature = to64(c.response.signature);
        response.userHandle = to64(c.response.userHandle);
    }
    return { challenge_id: r.challenge_id, credential: {
            id: c.id, rawId: to64(c.rawId), type: c.type, response, clientExtensionResults: c.getClientExtensionResults()
        } };
}
let dialogReturnFocus=null;
function dialog(title, body, onSubmit = null, button = 'Save') {
    if(!modal.open)dialogReturnFocus=document.activeElement;
    const epoch = authEpoch;
    const readOnly = typeof onSubmit !== 'function';
    modal.dataset.busy = 'false';
    modal.dataset.uncertain = 'false';
    modal.dataset.readonly = String(readOnly);
    modal.setAttribute('aria-labelledby', 'dialog-title');
    modal.innerHTML = `<form id="dialog-form" novalidate><div class="modal-head"><h2 id="dialog-title">${esc(title)}</h2>${readOnly?'':'<button type="button" class="quiet" data-act="close-modal" aria-label="Close dialog">×</button>'}</div><div class="modal-body">${body}<p class="error-text form-error" role="alert" tabindex="-1"></p></div><div class="modal-actions">${readOnly?'<button type="button" class="primary" data-act="close-modal">Close</button>':`<button type="button" data-act="close-modal">Cancel</button><button type="submit" class="primary">${esc(button)}</button>`}</div></form>`;
    if (!modal.open)
        modal.showModal();
    const f = $('#dialog-form'), submit = $('button[type=submit]', f);
    const first=$$('input:not([type=hidden]),select,textarea,button', $('.modal-body', f)).find(x=>!x.disabled&&!x.closest('[hidden],.hidden')&&!x.closest('details:not([open])'));
    if(first)first.focus();else{$('#dialog-title',f).tabIndex=-1;$('#dialog-title',f).focus();}
    f.addEventListener('submit', async (e) => {
        e.preventDefault();
        if(!validateForm(f))return;
        if (readOnly)
            return;
        if (modal.dataset.busy === 'true')
            return;
        const submitted = dataOf(f);
        const buttons = $$('button', f).map(element => ({element, disabled:element.disabled}));
        const bodyElement = $('.modal-body', f);
        let errorFocus = null;
        modal.dataset.busy = 'true';
        f.setAttribute('aria-busy', 'true');
        bodyElement.inert = true;
        buttons.forEach(({element}) => element.disabled = true);
        $('.form-error', f).textContent = '';
        try {
            await onSubmit(submitted, f);
            if (epoch === authEpoch && modal.open && $('#dialog-form') === f) {
                modal.dataset.uncertain = 'false';
                modal.close();
                modal.innerHTML = '';
            }
        }
        catch (error) {
            if (epoch !== authEpoch || error.code === 'STALE_RESPONSE')
                return;
            if (isAccessError(error)) {
                lockWorkspace();
                return;
            }
            if (error.status === 428) {
                $$('input[type=password],input[autocomplete=one-time-code]', f).forEach(x => x.value = '');
                $('.form-error', f).textContent = 'Verification is required. Your draft has not been submitted by this attempt.';
                const verified = await ensureFreshFactor();
                if (epoch === authEpoch && f.isConnected)
                    $('.form-error', f).textContent = verified ? 'Identity verified. Review the values and confirm again.' : 'Verification cancelled. No automatic retry was made.';
            }
            else {
                if (error.uncertain)
                    modal.dataset.uncertain = 'true';
                $('.form-error', f).textContent = error.message;
                for (const [name, message] of Object.entries(error.fields || {})) {
                    const input = [...f.elements].find(element => element.name === name);
                    if (input && typeof message === 'string' && input.type !== 'hidden') {setFieldError(input, message); errorFocus ||= input;}
                }
            }
            errorFocus ||= error.focusTarget || $('[aria-invalid=true]', f) || $('.form-error', f);
        }
        finally {
            if ($('#dialog-form') === f) {
                modal.dataset.busy = 'false';
                f.removeAttribute('aria-busy');
                bodyElement.inert = false;
                buttons.forEach(({element, disabled}) => element.disabled = element.dataset.preserveDisabled === 'true' || disabled);
                if(errorFocus){for(let details=errorFocus.closest('details');details;details=details.parentElement?.closest('details'))details.open=true;errorFocus.focus();}
            }
        }
    });
}
function factorFields() {return '';}
async function factorFrom(d, purpose) {
    if(!(await ensureFreshFactor()))throw new Error('Password confirmation cancelled.');return {};
}
function reauth() {
    return ensureFreshFactor();
}
function title(name, desc = '', actions = '') {
    return `<div class="page-title"><div><h1>${esc(name)}</h1><p>${esc(desc)}</p></div><div class="actions">${actions}</div></div>`;
}
const btn = (label, act, id = '', className = 'small') => `<button type="button" class="${className}" data-act="${esc(act)}" data-id="${esc(id)}">${esc(label)}</button>`;
function table(headers, rows, empty = 'No records yet.') {
    const labels=headers.map(h=>h||'Actions');
    return rows.length ? `<div class="table-wrap" role="region" aria-label="${esc(labels.filter(h=>h!=='Actions').slice(0,3).join(', '))} records" tabindex="0"><table><thead><tr>${labels.map(h=>`<th scope="col">${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map(r=>`<tr>${r.map((c,i)=>`<td data-label="${esc(labels[i]||'Details')}">${c}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : `<div class="empty">${esc(empty)}</div>`;
}

function can(...roles) {
    if(!state.user)return false;
    const role=state.user.role;
    if(role==='owner')return true;
    if(role==='lead')return roles.some(r=>['lead','cashier','kitchen','inventory','inventory_viewer'].includes(r));
    if(role==='inventory')return roles.some(r=>['inventory','inventory_viewer'].includes(r));
    return roles.includes(role);
}
function hasCapability(capability) {return (state.user?.capabilities||[]).includes(capability);}
function profileLabel(user=state.user) {return user?.profile_label||({owner:'Business Owner',lead:'Lead Operator',cashier:'Cashier',kitchen:'Kitchen Staff',inventory:'Inventory Staff',inventory_viewer:'Inventory Viewer'})[user?.role]||'Staff';}
function starterLabel(value) {
    if (state.environment !== 'development') return value;
    const labels = {
        'Demonstration ingredients': 'Ingredients',
        'Defense sample ingredients': 'Ingredients',
        'Pitchers - defense sample': 'Pitchers',
        'DEMO cooked rice': 'Cooked rice',
        'DEMO prepared iced tea': 'Prepared iced tea',
        'DEMO plain fries': 'Plain fries',
        'DEMO cheese seasoning': 'Cheese seasoning',
        'DEMO sour cream seasoning': 'Sour cream seasoning',
        'DEMO BBQ seasoning': 'BBQ seasoning',
        'DEMO 180 g cooked rice': '180 g cooked rice',
        'DEMO 250 mL iced tea': '250 mL iced tea',
        'DEMO 100 g fries + 5 g selected seasoning': '100 g fries + 5 g selected seasoning',
        'Demo employee promotion': 'Employee promotion'
    };
    return Object.prototype.hasOwnProperty.call(labels,value) ? labels[value] : value;
}
function staffDisplayName(user) {
    const name = user?.full_name || '';
    if (state.environment !== 'development') return name;
    if (name === 'DEMO Business Owner (simulation)' && state.demo_owner_showcase && user.username === 'demoowner') return 'Business Owner';
    for (const number of [1,2]) {
        if (name === `Employee${number} Demonstration` && (!user.username || user.username === `employee${number}`)) return `Employee ${number}`;
    }
    return name;
}
function ownerSecurity() {
    dialog('Owner account security', '<div class="account-security-note"><strong>Authentication status</strong><p>Owner authentication is simulated in this installation. No hardware-key verification has been performed.</p></div><p>Protected ownership changes still require independently enrolled owner security keys. Review this status before using the installation for café operations.</p>',null);
}
function shell() {
    const isPos = state.scope === 'pos';
    const nav = [['dashboard','Overview',true],['pos','Point of sale',hasCapability('orders')],['orders','Order history',hasCapability('orders')],['tables','Tables & dining',hasCapability('sessions')],['kitchen','Kitchen queue',hasCapability('kitchen')],['inventory','Inventory',hasCapability('inventory.read')],['catalog','Menu',hasCapability('catalog')],['penalties','Leftover charges',hasCapability('payments')],['approvals','Approvals',can('owner','lead','cashier')],['reports',can('owner','lead')?'Reports & closing':'Inventory reports',hasCapability('reports')],['adjustments','Payment corrections',!isPos&&can('owner')],['users','Staff access',hasCapability('staff')],['billing','Receipt settings',hasCapability('settings')&&!isPos],['paymentSettings','GCash QR',hasCapability('settings')&&!isPos],['account','My account',!isPos]];
    root.innerHTML = `<a class="skip-link" href="#content">Skip to main content</a><div class="shell"><aside class="sidebar" id="navigation" aria-label="Main navigation"><button class="quiet nav-close" data-act="nav-close" aria-label="Close navigation">× Close</button><div class="wordmark"><span class="emblem">e</span><div><strong>Eclissi</strong><small>CAFE &amp; KITCHEN</small></div></div><nav class="nav" aria-label="Workspace sections">${nav.filter(n => n[2]).map(([id, label]) => `<button data-page="${id}" ${page === id || (page==='sessions'&&id==='tables') ? 'aria-current="page"' : ''} class="${page === id || (page==='sessions'&&id==='tables') ? 'active' : ''}">${icon(id)}${label}</button>`).join('')}</nav><div class="sidebar-bottom"><div class="identity"><strong>${esc(staffDisplayName(state.user))}</strong><small>${profileLabel()}</small></div><button data-act="logout">${isPos ? "Lock / switch staff" : "Sign out"}</button>${isPos ? '<button data-act="backoffice">Account sign-in</button>' : ""}</div></aside><button id="nav-backdrop" class="nav-backdrop hidden" data-act="nav-close" aria-label="Close navigation"></button><div class="workspace"><header class="topbar"><button class="quiet mobile-nav" data-act="nav" aria-label="Open navigation" aria-controls="navigation" aria-expanded="false">☰</button><div class="breadcrumb">Cafe operations &nbsp; / &nbsp; <strong>${esc(page==='sessions'?'Unli diners':nav.find(x => x[0] === page)?.[1] || 'Workspace')}</strong></div><div class="top-meta"><span class="date">${esc(new Date().toLocaleDateString('en-PH', {
        month: 'short', day: 'numeric', year: 'numeric', timeZone: 'Asia/Manila'
    }))}</span>${isPos ? '<button class="small" data-act="logout">Lock / switch staff</button>' : ''}</div></header><main class="content" id="content" tabindex="-1"><div class="card empty">Loading saved records...</div></main></div></div>`;
}
async function renderPage() {
    if (!state.user || !['normal','pos'].includes(state.scope)) {
        authLogin();
        return;
    }
    if (state.scope === 'pos' && !['dashboard','pos','orders','tables','sessions','kitchen','penalties','inventory','catalog','approvals','reports'].includes(page)) page = 'dashboard';
    const pageCaps={pos:'orders',orders:'orders',tables:'sessions',sessions:state.user.role==='kitchen'?'kitchen':'sessions',kitchen:'kitchen',inventory:'inventory.read',catalog:'catalog',penalties:'payments',reports:'reports',users:'staff',security:'settings',billing:'settings',paymentSettings:'settings',account:'account'};
    if(pageCaps[page]&&!hasCapability(pageCaps[page]))page='dashboard';
    startView();
    const epoch = viewEpoch, auth = authEpoch;
    shell();
    try {
        const screens = {
            dashboard, pos, orders, tables, sessions, kitchen, penalties, inventory, catalog, adjustments, approvals, reports, users, account, security, terminals, billing, paymentSettings
        };
        await (screens[page] || dashboard)();
    }
    catch (error) {
        if (error.code === 'STALE_RESPONSE' || epoch !== viewEpoch || auth !== authEpoch)
            return;
        const content = $('#content');
        if (content)
            content.innerHTML = title('Unable to load this view') + `<div class="notice error">${esc(error.message)}</div>${btn('Reload', 'refresh')}`;
        handleError(error);
    }
}
function handleError(error) {
    if (error.code === 'STALE_RESPONSE' || error.name === 'AbortError')
        return;
    if (isAccessError(error)) {
        if (state.user)
            lockWorkspace();
        return;
    }
    toast(error.message, true);
    if (error.status === 428 && state.scope === 'normal')
        ensureFreshFactor();
}
async function dashboard() {
    const d=await api('/dashboard');cache.dashboard=d;
    const stats=[];
    if(hasCapability('orders'))stats.push(['Unpaid orders',d.pending_orders||0,'Ready to review']);
    if(hasCapability('sessions')||hasCapability('kitchen'))stats.push(['Unli groups',d.active_sessions||0,'Active dining'],['Refills waiting',d.pending_refills||0,'Kitchen service']);
    if(d.sales_today!==undefined)stats.push(['Food sales',money(d.sales_today),'Paid orders today']);
    if(hasCapability('inventory.read'))stats.push(['Low stock',d.low_stock||0,'Review reorder needs']);
    const shortcuts=[['pos','New order','orders','Food, drinks and dining packages'],['tables','Tables & dining','sessions','Current visits and unli groups'],['kitchen','Kitchen queue','kitchen','Prepare first servings and refills'],['inventory','Inventory','inventory.read','Stock levels, batches and expiry'],['reports',can('owner','lead')?'Reports & closing':'Inventory reports','reports',can('owner','lead')?'Review sales and the business day':'Review stock movements and expiry'],['users','Review staff access','staff','Registrations, roles and owner access']].filter(x=>hasCapability(x[2]));
    $('#content').innerHTML=title('Overview','Your café, at a glance.')+`<div class="stats">${stats.map(x=>`<div class="stat"><label>${esc(x[0])}</label><strong>${esc(x[1])}</strong><small>${esc(x[2])}</small></div>`).join('')}</div><section class="card workspace-shortcuts"><div class="section-intro"><h2>${esc(profileLabel())} workspace</h2><p class="muted">Signed in as ${esc(staffDisplayName(state.user))}. Actions are recorded under your account.</p></div><div class="shortcut-grid">${shortcuts.map(x=>`<button class="workspace-shortcut" data-page="${x[0]}"><span><strong>${esc(x[1])}</strong><small>${esc(x[3])}</small></span><span class="shortcut-arrow" aria-hidden="true">→</span></button>`).join('')}</div></section>${hasCapability('closing')?`<section class="card business-day-card"><div><h2>Business day</h2>${d.business_day?`<div class="actions"><strong>${esc(d.business_day.business_date)}</strong>${badge(d.business_day.status)}</div>`:'<p class="muted">Open today’s business day before accepting payments.</p>'}</div><button data-page="reports">${d.business_day?'Review closing':'Open business day'}</button></section>`:''}`;
}
async function pos() {
    cache.menu = await api('/menu');
    renderPos();
}
function renderPos() {
    const content=$('#content');if(!content)return;
    const active=document.activeElement, focused=content.contains(active)?{
        id:active.id,act:active.dataset.act,record:active.dataset.id,category:active.dataset.category,
        filter:active.dataset.menuFilter,inCart:!!active.closest('#pos-cart'),
        line:[...content.querySelectorAll('.cart-line')].indexOf(active.closest('.cart-line'))
    }:null;
    const all = cache.menu.items.filter(x => x.available_for_sale !== false && x.status === 'available');
    const topCategory=x=>x.section||x.category_path?.[0]||x.category;
    if(category!=='All'&&!all.some(x=>topCategory(x)===category))category='All';
    const inCategory=all.filter(x=>category==='All'||topCategory(x)===category);
    const subs=[...new Set(inCategory.map(x=>x.subcategory).filter(Boolean))];
    if(category==='All'||!subs.includes(menuFilters.subcategory))menuFilters.subcategory='All';
    const scoped=inCategory.filter(x=>menuFilters.subcategory==='All'||x.subcategory===menuFilters.subcategory);
    const groups=category==='Food'?[...new Set(scoped.map(x=>x.menu_group).filter(Boolean))]:[];
    const temperatures=category==='Drinks'?[...new Set(scoped.map(x=>x.temperature).filter(x=>['hot','cold'].includes(x)))]:[];
    const servings=category==='Drinks'?[...new Set(scoped.map(x=>x.serving).filter(x=>['solo','pitcher'].includes(x)))]:[];
    if(groups.length<2||!groups.includes(menuFilters.group))menuFilters.group='All';
    if(temperatures.length<2||!temperatures.includes(menuFilters.temperature))menuFilters.temperature='All';
    if(servings.length<2||!servings.includes(menuFilters.serving))menuFilters.serving='All';
    const filtered=scoped.filter(x=>(menuFilters.group==='All'||x.menu_group===menuFilters.group)
        &&(menuFilters.temperature==='All'||x.temperature===menuFilters.temperature)
        &&(menuFilters.serving==='All'||x.serving===menuFilters.serving)
        &&[x.name,x.subcategory,x.menu_group,...(x.category_path||[])].join(' ').toLowerCase().includes(query.toLowerCase()));
    const locked = cartSaving || Boolean(cartAttempt?.uncertain), count = cart.reduce((n,x)=>n+x.quantity,0), subtotal = cart.reduce((n,x)=>n+x.quantity*x.price,0);
    const filter=(name,label,choices)=>`<label class="menu-filter">${esc(label)}<select data-menu-filter="${name}" aria-label="${esc(label)}">${choices.map(([v,l])=>`<option value="${esc(v)}" ${menuFilters[name]===v?'selected':''}>${esc(l)}</option>`).join('')}</select></label>`;
    content.innerHTML = title('Point of sale','Choose items, select the table and review the order.')+`
    <div class="pos-grid"><section class="menu-pane" ${cartOpen?'inert':''}>
      <div class="toolbar"><input id="menu-search" placeholder="Search food, drinks or packages" value="${esc(query)}" aria-label="Search menu"></div>
      <div class="tabs" aria-label="Menu categories">${['All',...new Set(all.map(topCategory))].map(x=>`<button class="${category===x?'active':''}" data-category="${esc(x)}" aria-pressed="${category===x}">${esc(x)}</button>`).join('')}</div>
      ${category!=='All'?`<div class="menu-filters">${subs.length>1?filter('subcategory',category==='Food'?'Food category':'Drink category',[['All','All categories'],...subs.map(x=>[x,starterLabel(x)])]):''}${groups.length>1?filter('group','Meal size',[['All','All sizes'],...groups.map(x=>[x,x])]):''}${temperatures.length>1?filter('temperature','Temperature',[['All','Hot & cold'],...temperatures.map(x=>[x,x==='hot'?'Hot':'Cold'])]):''}${servings.length>1?filter('serving','Serving',[['All','All servings'],...servings.map(x=>[x,x==='pitcher'?'Pitcher':'Solo'])]):''}</div>`:''}
      <p class="hint menu-result-count">${filtered.length} available menu variant${filtered.length===1?'':'s'}</p>
      <div class="menu-grid">${filtered.map(x=>`<button class="menu-item" data-act="cart-add" data-id="${x.id}" aria-label="Add ${esc(x.name)}" ${locked||(!x.flavor_family&&cart.some(line=>Number(line.id)===Number(x.id)&&line.quantity>=MAX_CART_LINE_QUANTITY))?'disabled':''}><div class="menu-art" aria-hidden="true">${Number(x.is_unli)?'w':topCategory(x)==='Drinks'?'c':'e'}</div><div class="menu-info"><small>${esc(starterLabel(x.subcategory||x.category))}</small><strong>${esc(x.name)}</strong><span class="menu-variant">${[x.temperature&&x.temperature!=='unspecified'?x.temperature:'',x.serving&&x.serving!=='unspecified'?x.serving:'',x.flavor_family?'Choose a flavor':''].filter(Boolean).map(esc).join(' · ')}</span><p class="menu-description">${esc(x.description||'')}</p>${x.size_label?`<span class="menu-size">${esc(x.size_label)}</span>`:''}<div class="menu-bottom"><span>${money(x.price)}</span><span class="add-mark" aria-hidden="true">+</span></div></div></button>`).join('')||'<div class="empty">No available items match these filters. Try All or clear the search.</div>'}</div>
    </section><aside class="card cart ${cartOpen?'open':''}" id="pos-cart" role="${cartOpen?'dialog':'region'}" ${cartOpen?'aria-modal="true"':''} aria-label="Current order">
      <div class="cart-head"><h2>Current order</h2>${badge(cartSaving?'saving':cartAttempt?.uncertain?'checking':'unsaved')}<button class="quiet cart-close" data-act="cart-close" aria-label="Close cart">×</button></div>
      <div class="cart-lines">${cart.length?cart.map(x=>`<div class="cart-line"><div class="cart-line-title"><strong>${esc(x.name)}</strong><strong>${money(x.price*x.quantity)}</strong></div>${x.option_label?`<p class="hint">Flavor: ${esc(x.option_label)}</p>`:''}${x.quantity>=MAX_CART_LINE_QUANTITY?'<p class="hint">Limit reached: 1,000 items for this menu and flavor.</p>':''}<div class="cart-line-meta"><span class="hint">${money(x.price)} each</span><div class="quantity"><button data-act="cart-minus" data-id="${esc(x.cart_key)}" aria-label="Decrease ${esc(x.name)} quantity" ${locked?'disabled':''}>−</button><span aria-label="${esc(x.name)} quantity">${x.quantity}</span><button data-act="cart-plus" data-id="${esc(x.cart_key)}" aria-label="Increase ${esc(x.name)} quantity" ${locked||x.quantity>=MAX_CART_LINE_QUANTITY?'disabled':''}>+</button></div></div></div>`).join(''):'<div class="empty">Choose an item to begin.</div>'}</div>
      <div class="cart-footer">${cartServiceMarkup()}<div class="total-line"><span>Items</span><span>${count}</span></div><div class="total-line final"><span>Subtotal</span><span>${money(subtotal)}</span></div>
      ${cartAttempt?.uncertain?'<div class="notice" role="status">The previous response was interrupted. Check its saved result or retry this same request.</div>':'<p class="hint">Review the order, then collect payment.</p>'}
      <button class="primary" data-act="cart-save" ${!cart.length||cartSaving?'disabled':''}>${cartSaving?'Saving…':cartAttempt?.uncertain?'Check / retry order':'Save order & review'}</button><button class="quiet" data-act="cart-clear" ${locked||!cart.length?'disabled':''}>Clear unsaved order</button></div>
    </aside></div><button class="cart-backdrop ${cartOpen?'':'hidden'}" data-act="cart-close" aria-label="Close current order"></button><div class="mobile-cart-bar" ${cartOpen?'inert':''}><span><strong>${count} item${count===1?'':'s'}</strong> · ${money(subtotal)}</span><button class="primary" data-act="cart-open" aria-controls="pos-cart" aria-expanded="${cartOpen}">View order</button></div>`;
    const drawerOpen=cartOpen&&matchMedia('(max-width:600px)').matches;
    $('.topbar')?.toggleAttribute('inert',drawerOpen);
    $('.sidebar')?.toggleAttribute('inert',drawerOpen);
    if(focused){
        const controls=$$('button,input,select,textarea',content);
        let replacement=controls.find(x=>!x.disabled&&!x.closest('[hidden],.hidden')&&
            (focused.id?x.id===focused.id:focused.act?x.dataset.act===focused.act&&x.dataset.id===focused.record:
                focused.category!==undefined?x.dataset.category===focused.category:
                    focused.filter!==undefined&&x.dataset.menuFilter===focused.filter));
        if(replacement?.classList.contains('cart-close')&&!drawerOpen)replacement=null;
        if(!replacement&&focused.inCart){
            const lines=$$('.cart-line',content),line=lines[Math.min(Math.max(0,focused.line),lines.length-1)];
            replacement=line?.querySelector('button:not([disabled])')||
                (drawerOpen?$('.cart-close',content):$('#menu-search',content));
        }
        if(!replacement&&focused.act==='cart-add')replacement=$('#menu-search',content);
        replacement?.focus({preventScroll:true});
    }
}
async function addCartItem(id) {
    if(!cartMutable())return;
    const item=cache.menu.items.find(x=>Number(x.id)===Number(id));if(!item)return;
    const add=(options={},label='')=>{
        if(!cartMutable())return;
        const cart_key=String(item.id)+':'+(options.flavor_id||0);
        const line=cart.find(x=>x.cart_key===cart_key);
        if(line&&line.quantity>=MAX_CART_LINE_QUANTITY){toast('Each menu and flavor line can contain at most 1,000 items.',true);return;}
        if(line){line.quantity++;if(Number(line.student_rate))line.options.student_verified=false;}else cart.push({...item,cart_key,options,option_label:label,quantity:1});
        cartAttempt=null;renderPos();
    };
    if(!item.flavor_family){add();return;}
    const flavors=(await api('/flavors')).filter(x=>x.status==='available'&&(item.flavor_family==='fries'?x.family==='fries':['wing','heat'].includes(x.family||'wing')));
    if(!cartMutable())return;
    if(!flavors.length)throw new Error('No available flavors for this item. Ask the Lead Operator to review availability.');
    dialog('Choose a flavor',`<p><strong>${esc(starterLabel(item.name))}</strong> · ${money(item.price)}</p>`+select('flavor_id','One flavor per item',flavors.map(x=>[x.id,(x.family==='heat'?'Extreme Heat · ':'')+x.name])),async d=>{
        const f=flavors.find(x=>Number(x.id)===Number(d.flavor_id));
        if(!f)throw new Error('Choose an available flavor.');add({flavor_id:Number(f.id)},f.name);
    },'Add to order');
}
async function orders() {
    const data = pageData(await api('/orders?' + queryString(browsing.orders)));
    cache.orders = data.items;
    cache.orders_page = data;
    const b = browsing.orders;
    $('#content').innerHTML = title('Order history', 'Search and browse saved orders.', can('cashier') ? btn('New order', 'new-order', '', 'primary') : '') + `<section class="card"><form id="order-filters" class="toolbar history-filters" novalidate>${field('order_search', 'Order number', 'number', b.id, 'min="1"')}${select('order_status', 'Status', [['', 'All statuses'], ['pending', 'Pending'], ['paid', 'Paid'], ['cancelled', 'Cancelled']], b.status)}${field('order_from', 'From business date', 'date', b.from)}${field('order_to', 'To business date', 'date', b.to)}<button type="submit" data-act="order-search">Search</button><button type="button" class="quiet" data-act="order-reset">Clear filters</button></form><div id="order-results">${orderRows(data.items)}</div>${pager(data, 'orders')}</section>`;
}
function orderRows(rows) {
    return table(['Order', 'Created', 'Employee', 'Order total', 'Status', ''], rows.map(x => [`<strong>#${x.id}</strong>`, esc(date(x.created_at)), esc(x.cashier || x.full_name || x.cashier_name || ''), money(x.total_amount), badge(x.status), btn('Open', 'order-open', x.id)]));
}

async function orderDetail(id) {
    startView();
    const r=await api('/order?id='+id);cache.order=r;
    const o=r.order||r, lines=r.items||[], pending=o.status==='pending', cancelled=o.status==='cancelled';
    const summary=(o.billing_profile?.document_kind||r.billing_profile?.document_kind)==='customer_summary'||state.document_kind==='customer_summary';
    const paymentStep=pending?(r.billing_profile_changed?`<p class="notice">These unpaid totals use an older billing profile. Review them before collecting payment.</p>${r.can_refresh_totals?btn('Refresh unpaid totals','order-refresh-totals',o.id,'primary'):'<p class="hint">An existing discount needs a fresh eligibility review. Request an order edit, then reapply the eligible discount.</p>'}`:btn('Proceed to payment','checkout',o.id,'primary')):'';
    const pendingActions=pending?`<div class="order-payment-step">${paymentStep}${lines.some(x=>Number(x.is_unli))?btn('First serving flavors','order-first-flavors',o.id):''}</div><section class="order-adjustments"><h3>Before collecting payment</h3><div class="stack">${btn('Apply an eligible discount','discount',o.id)}${!summary?btn('Business buyer details (optional)','buyer-details',o.id):''}${btn('Request order edit','order-edit',o.id)}</div></section><div class="order-cancel-action">${btn('Cancel order','order-cancel',o.id,'danger')}</div>`:'';
    const paidActions=r.payment?`<div class="order-payment-step">${btn('View payment summary','invoice-retry',r.payment.id,'primary')}${can('owner')&&state.scope==='normal'&&!Number(r.payment.refund_guard)?btn('Correct payment method','tender-correction',r.payment.id):''}</div>`:'';
    $('#content').innerHTML=title('Order #'+o.id,cancelled?'Cancelled order retained for reference.':'Saved items, payment and customer copy.',btn('Back to orders','go-orders'))+`<div class="two-col order-layout"><section class="card"><div class="card-header"><h2>Order details</h2>${badge(o.status)}</div><dl class="record-summary"><div><dt>Recorded by</dt><dd>${esc(o.created_by_name||'Not recorded')}</dd></div><div><dt>Created</dt><dd>${esc(date(o.created_at))}</dd></div><div><dt>Service</dt><dd>${r.table_visit?'Table '+esc(r.table_visit.table_number):'Takeaway'}</dd></div></dl>${table(['Item','Qty','Unit price','Amount'],lines.map(x=>[esc(x.name)+(x.options?.option_label?'<span class="sub">'+esc(x.options.option_label)+'</span>':''),esc(x.quantity),money(x.unit_price),money(x.line_total)]))}<div class="subsection"><div class="total-line"><span>Subtotal</span><strong>${money(o.subtotal)}</strong></div><div class="total-line"><span>Discount</span><strong>${money(o.discount_amount)}</strong></div><div class="total-line final"><span>${cancelled?'Original order total':pending?'Amount due':'Order total'}</span><strong>${money(o.total_amount)}</strong></div></div></section><section class="card order-action-card"><h2>${pending?'Review & pay':cancelled&&!r.payment?'Cancelled order':'Payment & customer copy'}</h2>${pendingActions}${paidActions}${cancelled&&!r.payment?'<p class="notice">This order is closed. No payment is recorded and there is nothing to collect.</p>':''}${r.payment?`<div class="notice success">Payment #${r.payment.id}: ${money(r.payment.settled_amount)} via ${esc(statusLabel(r.payment.method))}.</div><dl class="record-summary"><div><dt>Collected by</dt><dd>${esc(r.payment.collected_by_name||'Not recorded')}</dd></div><div><dt>Payment recorded</dt><dd>${esc(date(r.payment.created_at))}</dd></div></dl><p class="hint">Open or download this saved copy whenever needed. It does not record another sale.</p>`:''}</section></div>`;
}
async function checkout(id, target = 'order') {
    const record = await api(target === 'order' ? '/order?id=' + id : '/penalty?id=' + id);
    const o = target === 'order' ? record.order : record.penalty;
    const lines = target === 'order' ? record.items : [];
    const due = Number(target === 'order' ? o.total_amount : o.penalty_amount);
    const unli = lines.some(x => Number(x.is_unli));
    if (unli) {
        const diners=lines.filter(x=>Number(x.is_unli)).reduce((n,x)=>n+Number(x.quantity),0);
        if(!validFlavorChoices(record.service_plan?.first_flavors||[],diners)){
            await actions['order-first-flavors'](id);
            toast('Choose two 3-piece flavors per diner before collecting payment.');
            return;
        }
        cache.menu = await api('/menu');
    }
    const qr=await api('/payment-qr');
    const submission = key();
    let attempted = null, uncertain = false;
    const body = `<div class="notice success">Amount due: <strong id="payment-due">${money(due)}</strong>. ${target === 'penalty' ? 'Separate penalty collection, not another food sale.' : ''}</div>
        ${select('method', 'Payment method', [['cash', 'Cash'], ['gcash', 'GCash'], ['card', 'Card']])}
        <div id="gcash-qr-panel" class="gcash-checkout hidden">${qr.configured?`<strong>Scan to pay with GCash</strong><img src="${esc(qr.image_data_url)}" alt="GCash Receive Money QR for ${esc(qr.recipient_name || 'the café receiving account')}"><button type="button" class="quiet" data-payment-qr-expand>Enlarge QR</button><p>Recipient: <strong>${esc(qr.recipient_name || 'Check the name in your payment app')}</strong></p><p>Amount: <strong>${money(due)}</strong></p>`:'<p>The owner has not uploaded the GCash Receive Money QR yet. Ask the owner to add it in GCash QR settings.</p>'}<p class="hint">Confirm the name and amount in GCash before paying.</p></div>
        ${field('amount', 'Cash received', 'text', fixed(due), 'required inputmode="decimal" autocomplete="off"')}
        <div id="change-preview" class="payment-preview" role="status" aria-live="polite"></div>
        ${record.table_visit?`<div class="notice">Table ${esc(record.table_visit.table_number)} · Added to the current visit<input type="hidden" name="table_id" value="${record.table_visit.table_id}"></div>`:unli ? select('table_id', 'Dining table', cache.menu.tables.filter(t => ['available','occupied'].includes(t.status)).map(t => [t.id, 'Table ' + t.table_number + (Number(t.active_session_count||t.session_count||0) ? ' · '+(t.active_session_count||t.session_count)+' current group(s)' : t.status==='occupied'?' · occupied':'' )])) : ''}
        <section id="noncash-proof" class="notice hidden" aria-label="Merchant verification">
          ${field('merchant_reference', 'GCash / card transaction reference', 'text', '', 'maxlength="100"')}
          ${check('merchant_verified', 'I checked the receiving account and confirmed the exact payment and reference.')}
        </section><p class="hint">Review the amount, method and change before confirming. After an uncertain response, this same form checks the saved result before a retry.</p>`;
    dialog(target === 'order' ? 'Collect payment - Order #' + id : 'Collect penalty #' + id, body, async (d) => {
        if (uncertain) {
            const saved = await api('/payments/status', { submission_key: submission });
            if (saved.found) {
                await paymentComplete(saved);
                return;
            }
            // A not-yet-visible commit is still protected by the same persisted key.
        }
        const payload = attempted || {
            ...d, target, id: Number(id), version: Number(o.record_version), submission_key: submission, ...(unli ? { table_id: Number(d.table_id) } : {})
        };
        const tender = centsFromText(payload.amount);
        if (tender === null || tender < due || (payload.method !== 'cash' && tender !== due))
            throw new Error(payload.method === 'cash' ? 'Enter enough cash to cover the amount due.' : 'Verified noncash amount must equal the exact amount due.');
        if (payload.method !== 'cash' && (!payload.merchant_reference || !payload.merchant_verified))
            throw new Error('Merchant reference and verification are required.');
        try {
            const result = await api('/payments', payload);
            await paymentComplete(result);
        }
        catch (error) {
            if (error.uncertain) {
                attempted = payload;
                uncertain = true;
                lockPaymentInputs();
            }
            else if (!isAccessError(error) && error.code !== 'STALE_RESPONSE' && error.code !== 'REAUTH_REQUIRED' && !uncertain) {
                attempted = null;
            }
            throw error;
        }
    }, 'Confirm payment');
    const f = $('form', modal);
    $('[data-payment-qr-expand]', f)?.addEventListener('click', event => {event.preventDefault(); event.stopPropagation(); openPaymentQr(qr, money(due), esc, event.currentTarget);});
    let lastPaymentMethod='cash',cashTender=fixed(due);
    const preview = () => {
        if (!f.isConnected)
            return;
        const method = $('[name=method]', f).value, amount=$('[name=amount]',f);
        if(method!==lastPaymentMethod){if(lastPaymentMethod==='cash')cashTender=amount.value;amount.value=method==='cash'?cashTender:fixed(due);lastPaymentMethod=method;}
        amount.readOnly=method!=='cash';
        $('label[for=f-amount]',f).textContent=method==='cash'?'Cash received':'Amount to collect';
        const tender=centsFromText(amount.value);
        const noncash = method !== 'cash', proof = $('#noncash-proof', f);
        proof.classList.toggle('hidden', !noncash);
        $('#gcash-qr-panel',f).classList.toggle('hidden',method!=='gcash');
        $('[name=merchant_reference]', f).required = noncash;
        $('[name=merchant_verified]', f).required = noncash;
        const box = $('#change-preview', f);
        const bad = tender === null || tender < due || (noncash && tender !== due);
        box.classList.toggle('shortfall', bad);
        box.textContent = tender === null ? 'Enter a valid amount with at most two decimal places.' : noncash ? (tender === due ? 'Amount to verify in the receiving account: ' + money(due) : 'Noncash amount must be exactly ' + money(due)) : tender < due ? 'Still needed: ' + money(due - tender) : 'Change to give: ' + money(tender - due);
    };
    function lockPaymentInputs() {
        if (!f.isConnected)
            return;
        $$('input,select', f).forEach(x => x.disabled = true);
        $('button[type=submit]', f).textContent = 'Check saved payment / retry same';
    }
    f.addEventListener('input', preview);
    f.addEventListener('change', preview);
    preview();
}
async function discountDialog(id) {
    const [r,menu,guide]=await Promise.all([api('/order?id='+id),api('/menu'),api('/billing/verification-guide')]);cache.menu=menu;
    const options=menu.discounts.filter(x=>x.status==='active');if(!options.length)throw new Error('No active discount definition is configured.');
    dialog('Discount and identity check',select('discount_id','Discount',options.map(x=>[x.id,x.name]))+'<p class="hint">Allocate only this beneficiary’s purchased portion. The eligible discount is calculated automatically. Student and statutory benefits are compared, not stacked.</p>'+r.items.map(x=>field('alloc_'+x.id,x.name+' — purchased '+x.quantity,'text','0','inputmode="decimal"')).join('')+
      `<section id="statutory-evidence"><h3>Check the customer’s evidence</h3><p class="hint">Inspect the accepted document and its holder. Official links open separately and receive no ID details from this POS. A registry miss or outage is inconclusive.</p><div id="verification-links"></div>${select('document_type','Presented document',[])}${field('cardholder_name','Beneficiary name')}${field('id_number','Document / ID number')}${field('issuing_office','Issuing office')}${field('beneficiary_tin','Beneficiary TIN, if supplied')}${check('physically_verified','I inspected the presented original or accepted digital evidence.')}${check('holder_matches_document','The holder matches the presented document details.')}${check('document_details_checked','I checked the issuer, required details and eligibility.')}${select('registry_check','Official check result — recorded by staff',[['not_checked','No online / issuer check performed'],['operator_matched','Official check matched the presented details'],['no_match','No record found — inconclusive'],['unavailable','Official service unavailable — inconclusive'],['mismatch','Official response differs — needs owner review']])}${select('registry_source','Official source used',[['none','None']])}${field('registry_reference','Check reference / source details, if any','text','','maxlength="120"')}${select('authenticity_concern','Concern requiring independent review',[['none','No unresolved concern'],['details_mismatch','Details do not match'],['unreadable','Required details are unreadable'],['suspected_alteration','Possible alteration needs review'],['other','Another concern needs review']])}${field('review_note','Concern / follow-up note','text','','maxlength="300"')}<p class="hint">A questionable document is referred for independent owner review. The system does not certify government IDs. Do not upload ID images, diagnoses, or registry credentials.</p>${check('signature_collected','A beneficiary signature was collected in the required supporting record, if applicable.')}</section>`,async d=>{
        const discount=options.find(x=>Number(x.id)===Number(d.discount_id)),special=['senior','pwd'].includes(discount.kind);
        if(special&&['operator_matched','mismatch'].includes(d.registry_check)&&d.registry_source==='none')throw Object.assign(new Error('Choose the official source used for this check.'),{fields:{registry_source:'Select the source you checked, or correct the check result.'}});
        const allocations=r.items.map(x=>({order_item_id:Number(x.id),quantity:d['alloc_'+x.id]})).filter(x=>Number(x.quantity)>0);
        const concern=d.authenticity_concern!=='none'?d.authenticity_concern:(!d.holder_matches_document||!d.document_details_checked?'details_mismatch':'none');
        const proof=special?{checklist_version:2,beneficiary_type:discount.kind,document_type:d.document_type,cardholder_name:d.cardholder_name,id_number:d.id_number,issuing_office:d.issuing_office,physically_verified:!!d.physically_verified,holder_matches_document:!!d.holder_matches_document,document_details_checked:!!d.document_details_checked,signature_collected:!!d.signature_collected,tin:d.beneficiary_tin,registry_check:d.registry_check,registry_source:d.registry_source,registry_reference:d.registry_reference,authenticity_concern:concern,review_note:d.review_note}:{};
        const data={order_id:Number(id),version:Number(r.order.record_version),discount_id:Number(d.discount_id),allocations,proof};
        const review=special&&(concern!=='none'||d.registry_check==='mismatch');
        if(review){const result=await api('/orders/discount-review',data);toast(result.message||'Identity concern saved for an independent owner. Order total has not changed.');page='approvals';await renderPage();}
        else {await api('/orders/discount',data);toast('Evidence recorded and eligible discount calculated.');await orderDetail(id);}
    },'Calculate / submit review');
    let previousDiscountKind=null;
    const update=()=>{
        const kind=options.find(x=>Number(x.id)===Number($('[name=discount_id]',modal).value))?.kind,special=['senior','pwd'].includes(kind);$('#statutory-evidence',modal).classList.toggle('hidden',!special);
        if(previousDiscountKind!==null&&kind!==previousDiscountKind){
            ['id_number','issuing_office','registry_reference','review_note'].forEach(n=>$('[name='+n+']',modal).value='');
            ['physically_verified','holder_matches_document','document_details_checked','signature_collected'].forEach(n=>$('[name='+n+']',modal).checked=false);
            $('[name=registry_check]',modal).value='not_checked';$('[name=authenticity_concern]',modal).value='none';
        }
        previousDiscountKind=kind;
        if(special){
            const docs=kind==='senior'?[['osca_id','OSCA Senior Citizen ID'],['digital_senior_id','Digital National Senior Citizen ID'],['philippine_passport','Philippine passport'],['government_id','Accepted government ID with age / citizenship']]:[['pwd_id','PWD ID'],['unified_pwd_id','Unified PWD ID'],['ncda_id','NCDA ID'],['philippine_passport','Philippine passport — apparent disability under RR 5-2017']];
            $('[name=document_type]',modal).innerHTML=docs.map(([v,l])=>`<option value="${v}">${esc(l)}</option>`).join('');
            const sources=guide.sources.filter(x=>x.benefits.includes(kind));$('[name=registry_source]',modal).innerHTML='<option value="none">None</option>'+sources.map(x=>`<option value="${esc(x.id)}">${esc(x.name)}</option>`).join('');
            $('#verification-links',modal).innerHTML='<details><summary>Official checking options</summary>'+sources.filter(x=>x.url).map(x=>`<p><a href="${esc(x.url)}" target="_blank" rel="noopener noreferrer">${esc(x.name)}</a><br><small>${esc(x.scope)}</small></p>`).join('')+'</details>';
        }
        ['cardholder_name','id_number','issuing_office','physically_verified'].forEach(n=>$('[name='+n+']',modal).required=special);
    };
    $('[name=discount_id]',modal).addEventListener('change',update);update();
}

async function buyerDialog(id) {
    const r=await api('/order?id='+id),b=r.buyer||{};
    dialog('Invoice buyer details',`<p>Order #${id}. Add these before payment if the buyer needs a named invoice. Business purchases require the registered name, TIN and address.</p>`+field('name','Buyer name','text',b.name||'','maxlength="150"')+field('tin','Buyer TIN','text',b.tin||'','maxlength="32"')+field('address','Buyer address','text',b.address||'','maxlength="500"')+check('business_purchase','This is a business purchase requiring buyer particulars.')+check('withholding_agent','The buyer declares that withholding tax applies to this payment.')+'<p class="hint">A declared withholding transaction cannot use ordinary checkout. Refer it to the café’s approved accounting process before collecting payment.</p>',async d=>{
        await api('/orders/buyer',{order_id:Number(id),version:Number(r.order.record_version),buyer:{name:d.name,tin:d.tin,address:d.address,business_purchase:d.business_purchase,withholding_agent:d.withholding_agent}});await orderDetail(id);toast('Buyer details saved for this order.');
    },'Save buyer details');
    $('[name=business_purchase]',modal).checked=Boolean(b.business_purchase);
}
async function proposal(action, id, version, payload, reason) {
    const r = await api('/approvals', {
        action, target_id: Number(id), target_version: Number(version), payload, reason
    });
    toast('Proposal #' + r.id + ' saved. A different authorized person must review it.');
    return r;
}
async function cancelOrder(id) {
    const r=await api('/order?id='+Number(id)),o=r.order;
    if(o.status!=='pending'){
        page='orders';shell();await orderDetail(id);
        toast('Order #'+o.id+' is already '+o.status+'. Its saved details are shown.');
        return;
    }
    if(r.payment)throw new Error('This order has a payment. Review its saved details before continuing.');
    let reconcile=false;
    dialog('Cancel order #'+o.id,`<p>Cancel this unpaid order for <strong>${money(o.total_amount)}</strong>?</p><p class="hint">The order stays in history with your name and reason. You can cancel it even after its business day has closed.</p>${field('reason','Reason for cancellation','text','','required maxlength="255" placeholder="e.g. Customer did not proceed with the order"')}${check('confirm','I confirm that this unpaid order should be cancelled.').replace('name="confirm"','name="confirm" required')}`,async d=>{
        const reason=String(d.reason||'').trim();
        if(!reason)throw new Error('Enter a reason for cancelling this order.');
        if(d.confirm!==true)throw new Error('Confirm that this unpaid order should be cancelled.');
        if(reconcile){
            const latest=await api('/order?id='+Number(id));
            if(latest.order.status==='cancelled'){
                await orderDetail(id);toast('Order #'+id+' is cancelled.');return;
            }
            if(latest.order.status!=='pending'||latest.payment||Number(latest.order.record_version)!==Number(o.record_version))throw new Error('This order changed. Close this form and reopen the order to review it.');
        }
        try{
            await api('/orders/cancel',{id:Number(o.id),version:Number(o.record_version),confirm:true,reason});
            reconcile=true;
        }catch(error){if(error.uncertain)reconcile=true;throw error;}
        await orderDetail(id);toast('Order #'+id+' cancelled.');
    },'Cancel order');
    $('button[data-act="close-modal"]', $('.modal-actions',modal)).textContent='Keep order';
    $('button[type="submit"]',modal).className='danger';
}
async function orderEditDialog(id,cancel=false) {
    if(cancel)return cancelOrder(id);
    const r=await api('/order?id='+id),menu=cancel?{items:[]}:await api('/menu'),flavors=cancel?[]:await api('/flavors');
    const choices=r.items.map((x,index)=>({index,id:Number(x.menu_item_id),name:x.name,quantity:Number(x.quantity),options:x.options?.selected_options||{},label:x.options?.option_label||'',student:Number(x.options?.student_rate||0)}));
    const extra=menu.items.filter(x=>x.status==='available');
    dialog(cancel?'Request order cancellation':'Request order edit',`<p>Order #${id} stays unchanged until independent approval is executed.</p>${cancel?'':choices.map(x=>field('qty_'+x.index,x.name+(x.label?' · '+x.label:''),'number',x.quantity,'required min="0" max="1000"')).join('')+select('add_item','Optional additional item',[['','No additional item'],...extra.map(x=>[x.id,x.name+' · '+money(x.price)])])+field('add_quantity','Additional quantity','number',0,'min="0" max="1000" required')+'<div id="edit-flavor-choice"></div><div id="edit-student-evidence" hidden>'+check('student_verified','I checked current student evidence for every student-rate participant included in this edit.')+'</div>'}${field('reason','Reason for the change','text','','required maxlength="255"')}<p class="hint">${cancel?'Cancelling a pending order does not refund a payment.':'Existing flavor choices are retained. Add another item if needed; set a line to zero to remove it. The server rechecks current prices and discounts require revalidation.'}</p>`,async d=>{
        const payload=cancel?{confirm:true}:{items:choices.map(x=>({menu_item_id:x.id,quantity:Number(d['qty_'+x.index]),options:{...x.options,...(x.student?{student_verified:!!d.student_verified}:{})}})).filter(x=>x.quantity>0)};
        if(!cancel){const add=extra.find(x=>Number(x.id)===Number(d.add_item));if(add&&Number(d.add_quantity)>0)payload.items.push({menu_item_id:Number(add.id),quantity:Number(d.add_quantity),options:{...(add.flavor_family?{flavor_id:Number(d.add_flavor)}:{}),...(Number(add.student_rate)?{student_verified:!!d.student_verified}:{})}});if(!payload.items.length)throw new Error('Keep at least one item in the order.');}
        if(!cancel){
            if(d.add_item&&Number(d.add_quantity)<1)throw Object.assign(new Error('Enter a quantity for the additional item.'),{fields:{add_quantity:'Enter at least 1, or choose No additional item.'}});
            if(Number(d.add_quantity)>0&&!d.add_item)throw new Error('Choose the additional menu item or set its quantity to zero.');
            if(payload.items.some(x=>x.options.student_verified===false))throw new Error('Confirm student evidence for every included student-rate participant before proposing this edit.');
            const merged=new Map();for(const line of payload.items){const identity=line.menu_item_id+':'+(line.options.flavor_id||0)+':'+(line.options.student_verified?'student':'');const existing=merged.get(identity);if(existing)existing.quantity+=line.quantity;else merged.set(identity,line);}
            payload.items=[...merged.values()];if(payload.items.some(x=>x.quantity>1000))throw new Error('Each combined menu/flavor line must contain at most 1000 items.');
        }
        await proposal(cancel?'order.cancel':'order.edit',Number(id),r.order.record_version,payload,d.reason);page='approvals';await renderPage();
    },'Request approval');
    if(!cancel){
        const updateStudent=()=>{const add=extra.find(x=>Number(x.id)===Number($('[name=add_item]',modal).value)),needed=choices.some(x=>x.student&&Number($('[name=qty_'+x.index+']',modal).value)>0)||Number(add?.student_rate)>0;const box=$('#edit-student-evidence',modal);box.hidden=!needed;$('[name=student_verified]',box).required=needed;};
        $('[name=add_item]',modal).addEventListener('change',e=>{const item=extra.find(x=>Number(x.id)===Number(e.target.value)),quantity=$('[name=add_quantity]',modal);quantity.value=item?Math.max(1,Number(quantity.value)||0):0;quantity.min=item?'1':'0';quantity.disabled=!item;$('#edit-flavor-choice').innerHTML=item?.flavor_family?select('add_flavor','Flavor',flavors.filter(f=>f.status==='available'&&(item.flavor_family==='fries'?f.family==='fries':['wing','heat'].includes(f.family||'wing'))).map(f=>[f.id,f.name])):'';updateStudent();});
        $('[name=add_quantity]',modal).disabled=true;$$('input[name^=qty_]',modal).forEach(x=>x.addEventListener('input',updateStudent));updateStudent();
    }
}
let receiptRetryToken = null, receiptDownloadState = null;
async function receipt(id, secret = null) {
    clearReceiptDownload();
    receiptRetryToken = null;
    const s = await api('/invoice?id=' + id);
    cache.receipt = s;
    cache.receipt_token = null;
    renderReceipt(s, id, secret);
    if (secret)
        await renderQr(secret);
}
function renderReceipt(s, id, secret = null) {
    const totals = s.tax_totals || {};
    $('#content') ? $('#content').innerHTML = receiptHtml(s, id, secret) : root.innerHTML = `<main class="content">${receiptHtml(s, id, secret)}</main>`;
}
function receiptIdentity(d) {
    if (!d.identity)
        return '';
    let p;
    try {
        p = typeof d.identity === 'string' ? JSON.parse(d.identity) : d.identity;
    }
    catch {
        return '<p class="hint">Protected evidence could not be displayed.</p>';
    }
    return `<p class="hint">Beneficiary: ${esc(p.cardholder_name)}<br>${esc(p.type)} identification: ${esc(p.id_number)}<br>Issuing office: ${esc(p.issuing_office)}<br>Eligible portion: ${money(d.eligible_amount)}</p>`;
}

function paymentSummaryHtml(s,id,secret,customerView=false) {
    const p=s.billing_profile||{},t=s.tax_totals||{};
    const line=(name,value)=>`<div class="total-line"><span>${esc(name)}</span><span>${money(value)}</span></div>`;
    const actions=customerView?'':`<div class="receipt-actions no-print actions"><div id="receipt-download-slot">${btn('Download PDF','invoice-pdf','','primary')}</div>${state.user&&!cache.receipt_token?btn('Create receipt QR','qr-rotate',id):''}${state.user?btn('Order history','go-orders'):''}</div>`;
    return actions+`<article class="receipt payment-summary"><div class="receipt-brand">ECLISSI CAFE</div><h1>${esc(p.trade_name||'Eclissi Cafe')}</h1><div class="receipt-meta">${esc(s.business_name||p.business_name||'Eclissi Cafe and Unlimited Wings')}<br>${esc(s.business_address||p.business_address||'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600')}<h2>Payment summary</h2><strong>${esc(s.invoice_number)}</strong><br>${esc(date(s.issued_at))} · Asia/Manila<br>${s.order_id?'Order #'+esc(s.order_id):'Assessment #'+esc(s.penalty_id)}</div><div class="subsection">${table(['Item','Qty','Price','Amount'],(s.items||[]).map(x=>[esc(x.name)+((x.options?.option_label||x.option_label)?'<br><small>'+esc(x.options?.option_label||x.option_label)+'</small>':''),esc(x.quantity),money(x.unit_price),money(x.line_total)]))}</div>${line('Subtotal',t.subtotal??s.total_due)}${(s.discounts||[]).map(d=>line(d.kind==='senior'?'Senior Citizen discount':d.kind==='pwd'?'PWD discount':d.name,-Number(d.applied_amount))).join('')}<div class="total-line final"><span>Total paid</span><strong>${money(s.total_due)}</strong></div>${line((s.method||'Payment').toUpperCase()+' received',s.tender)}${line('Change',s.change)}<div id="receipt-qr">${secret?'<p class="hint">Preparing customer QR…</p>':''}</div><p class="receipt-note">${esc(p.footer_note??'Thank you for dining with us.')}<br>Customer payment summary · Not a tax invoice</p></article>`;
}
function receiptHtml(s,id,secret,customerView=false) {
    if(s.document_kind==='customer_summary'||s.billing_profile?.document_kind==='customer_summary')return paymentSummaryHtml(s,id,secret,customerView);
    const t=s.tax_totals||{},p=s.billing_profile||{},vat=Number(p.vat_registered??s.vat_registered??0)===1;
    const registered=s.billing_mode==='verified'||(s.legacy_profile&&s.billing_mode==='live'),buyer=s.privacy_reduced?{}:s.buyer||{},penalty=Boolean(s.penalty_id);
    const display=value=>{
        if(registered)return value;
        const labels={'Eclissi Cafe - Demonstration':'Eclissi Cafe','Demonstration environment':'','DEMO Business Owner (simulation)':'Business Owner','Employee1 Demonstration':'Employee 1','Employee2 Demonstration':'Employee 2'};
        return Object.prototype.hasOwnProperty.call(labels,value)?labels[value]:value;
    };
    const line=(label,value)=>`<div class="total-line"><span>${esc(label)}</span><span>${money(value)}</span></div>`;
    const registration=registered?[p.permit_reference?'Permit / authority: '+p.permit_reference:'',p.permit_date?'Permit date: '+p.permit_date:'',p.machine_id?'MIN: '+p.machine_id:'',p.machine_serial?'Machine serial: '+p.machine_serial:'',p.supplier_name?'Supplier: '+p.supplier_name:'',p.supplier_address||'',p.supplier_tin?'Supplier TIN: '+p.supplier_tin:'',p.accreditation_reference?'Accreditation: '+p.accreditation_reference:'',p.accreditation_date?'Accreditation date: '+p.accreditation_date:'',p.accreditation_valid_until?'Accreditation valid until: '+p.accreditation_valid_until:''].filter(Boolean):[];
    const special=(s.discounts||[]).some(d=>['senior','pwd'].includes(d.kind));
    return `${customerView?'':`<div class="receipt-actions no-print actions"><div id="receipt-download-slot">${btn('Download PDF receipt','invoice-pdf','','primary')}</div>${state.user&&!cache.receipt_token?btn('Create receipt QR','qr-rotate',id):''}${state.user?btn('Order history','go-orders'):''}</div>`}<article class="receipt"><h1>${esc(display(s.business_name||'Eclissi Cafe'))}</h1><div class="receipt-meta">${p.trade_name&&p.trade_name!==s.business_name?esc(p.trade_name)+'<br>':''}${esc(display(s.business_address))}<br>${registered?`${vat?'VAT':'NON-VAT'} registered · TIN ${esc(s.tin||p.tin||'')}${p.branch_code?' · Branch '+esc(p.branch_code):''}`:'Tax registration not verified'}<h2>${penalty?'Payment acknowledgment':!registered?'Sales receipt':vat?'VAT INVOICE':'INVOICE'}</h2>No. ${esc(s.invoice_number)}<br>${esc(date(s.issued_at))} (Asia/Manila)<br>${s.order_id?'Order #'+esc(s.order_id):'Assessment #'+esc(s.penalty_id)}${!s.privacy_reduced&&s.cashier?' · Operator '+esc(display(s.cashier)):''}<br><strong>${s.privacy_reduced?'CUSTOMER COPY — PRIVATE DETAILS REMOVED':'REPRINT / DIGITAL COPY'}</strong></div>
    ${!registered?'<p class="receipt-status'+(customerView?' receipt-status-preview':'')+'">Sample receipt · Not valid for tax</p>':''}${s.legacy_profile?'<p class="receipt-note">Historical saved invoice profile; registration has not been reverified by this revision.</p>':''}${buyer.name||buyer.tin||buyer.address?`<div class="subsection"><strong>${penalty?'Received from':'Buyer'}</strong><p>${esc(buyer.name)}${buyer.tin?'<br>TIN '+esc(buyer.tin):''}${buyer.address?'<br>'+esc(buyer.address):''}</p></div>`:''}
    <div class="subsection">${table(['Description','Qty','Unit price','Amount'],(s.items||[]).map(x=>[esc(x.name)+((x.options?.option_label||x.option_label)?'<br><small>'+esc(x.options?.option_label||x.option_label)+'</small>':''),esc(x.quantity),money(x.unit_price),money(x.line_total)]))}</div>
    ${line(penalty?'Assessment amount':'Gross item total',t.subtotal??s.total_due)}${!penalty&&Number(t.vat_removed)?line('Less VAT on eligible portion',t.vat_removed):''}
    ${(s.discounts||[]).map(d=>line(d.name,-Number(d.applied_amount))+(s.privacy_reduced?'':receiptIdentity(d))).join('')}
    ${penalty?'':vat?line('VATable sales',t.vatable_sales)+line('VAT amount',t.vat_amount)+line('VAT-exempt sales',t.vat_exempt_sales)+line('Zero-rated sales',t.zero_rated_sales):line('Non-VAT sales',t.non_vat_sales??s.total_due)}
    ${penalty?'':line('Less withholding tax',t.withholding_tax||0)}<div class="total-line final"><span>Total amount due</span><strong>${money(s.total_due)}</strong></div>${line((s.method||'Payment')+' tendered',s.tender)}${line('Change',s.change)}
    ${special&&!s.privacy_reduced&&!p.defense_sample?'<div class="receipt-signature">Senior Citizen / PWD beneficiary signature: ____________________<br>Retain the signed record as required for the actual transaction.</div>':''}
    ${!vat&&!penalty?'<p class="receipt-note">THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.</p>':''}${registration.length?`<div class="receipt-registration">${registration.map(esc).join('<br>')}</div>`:''}<div id="receipt-qr">${secret?'<p class="hint">Preparing invoice access QR…</p>':''}</div><div class="receipt-note">Thank you for dining with us.<br>This copy uses the original saved ${penalty?'payment acknowledgment':'invoice'} and does not record another sale.${s.privacy_reduced?'<br>Request the complete original invoice from the café when buyer or beneficiary details are required.':''}</div></article>`;
}
async function renderQr(secret) {
    cache.receiptQrSecret=secret;
    const box = $('#receipt-qr');
    if (!box)
        return;
    try {
        const r = await api('/invoices/qr-render', { token: secret });
        if (box.isConnected)
            box.innerHTML = `<img src="${esc(r.data_uri)}" alt="Scan to open the receipt download page"><p class="hint">Scan, then tap <strong>Download PDF receipt</strong> on your phone while the café server is available. Keep this receipt link private.</p>`;
    }
    catch (error) {
        if (isAccessError(error) || error.code === 'STALE_RESPONSE')
            throw error;
        if (box.isConnected)
            box.innerHTML = `<div class="notice">The QR could not be displayed. Your saved receipt is still available.</div>${btn('Retry QR display','receipt-qr-retry')}`;
    }
}

function receiptEntry() {
    startView();clearReceiptDownload();receiptRetryToken=null;cache.receipt=null;cache.receipt_token=null;
    root.innerHTML=`<main class="content customer-receipt"><section class="card receipt-download-panel"><div class="eyebrow">Eclissi Cafe</div><h1>Your payment summary</h1><p>Scan the QR shown by the cashier to open and download your copy. No customer account is needed.</p><p class="hint">Staff can find saved copies in Order history.</p>${btn('Staff sign-in','backoffice','','primary')}</section></main>`;
}
function receiptAccessFailure(error,secret=null) {
    clearReceiptDownload();
    cache.receipt=null;cache.receipt_token=null;
    const unavailable=['RECEIPT_UNAVAILABLE','RECEIPT_INVALID'].includes(error?.code);
    receiptRetryToken=!unavailable&&/^[A-Za-z0-9_-]{24,256}$/.test(secret||'')?secret:null;
    const heading=unavailable?'Receipt link unavailable':'Your receipt could not be opened';
    const message=unavailable?'This code may be invalid, expired or replaced. Ask the café for a new receipt QR code.':error?.code==='THROTTLED'?'Too many requests were made. Wait a few minutes, then try again.':'Check your network connection and that the café server is available. Try again or ask a staff member for help.';
    root.innerHTML=`<main class="content customer-receipt"><section class="card receipt-download-panel" aria-labelledby="receipt-title"><div class="eyebrow">Eclissi Cafe · Customer copy</div><h1 id="receipt-title" tabindex="-1">${heading}</h1><p role="alert">${message}</p><div class="actions">${receiptRetryToken?btn('Try again','receipt-retry','','primary'):''}</div><p class="hint">Opening or downloading a copy never creates another sale or charge.</p></section></main>`;
    $('#receipt-title')?.focus();
}
async function receiptToken(secret) {
    const navigation=startView(),epoch=authEpoch;
    clearReceiptDownload();cache.receipt=null;cache.receipt_token=null;receiptRetryToken=null;
    if(!/^[A-Za-z0-9_-]{24,256}$/.test(secret||'')){receiptAccessFailure({code:'RECEIPT_INVALID'});return;}
    root.innerHTML='<main class="content customer-receipt"><section class="card receipt-download-panel"><h1>Opening your receipt…</h1><p role="status">Keep this page open while your saved copy loads.</p></section></main>';
    try {
        // A fresh same-origin CSRF session is enough; no customer account is created.
        state=await api('/state');
        const s=await api('/receipt/token',{token:secret});
        if(navigation!==viewEpoch||epoch!==authEpoch)throw staleResponse();
        cache.receipt=s;cache.receipt_token=secret;
        const sample=!(s.billing_mode==='verified'||(s.legacy_profile&&s.billing_mode==='live'));
        const brand=s.billing_profile?.trade_name||s.business_name||'Eclissi Cafe';
        const receiptBrand=sample&&brand==='Eclissi Cafe - Demonstration'?'Eclissi Cafe':brand;
        root.innerHTML=`<main class="content customer-receipt"><section class="card receipt-download-panel no-print" aria-labelledby="receipt-title"><div class="eyebrow">${esc(receiptBrand)} · Customer copy</div><h1 id="receipt-title" tabindex="-1">Save your receipt</h1><p>Tap <strong>Download PDF receipt</strong> when the file is ready. Your phone may ask where to save it or open a PDF preview.</p><div class="receipt-download-summary"><span>Receipt ${esc(s.invoice_number)}</span><strong>${money(s.total_due)}</strong></div>${sample&&s.document_kind!=='customer_summary'?'<p class="receipt-status">Sample receipt · Not valid for tax</p>':''}<div id="receipt-download-slot" aria-live="polite"><p role="status">Preparing your PDF…</p></div><p class="hint">Your copy shows the items, payment and any applied discount. Private staff and beneficiary ID details are omitted.</p></section><details class="receipt-preview"><summary>View receipt details</summary>${receiptHtml(s,s.invoice_id,null,true)}</details><p class="receipt-access-note">Keep your customer link private. If it expires, ask the café for a new QR. Downloading this saved copy does not create another sale or charge.</p></main>`;
        $('#receipt-title')?.focus();
        await downloadInvoicePdf();
    } catch(error) {
        if(error.code==='STALE_RESPONSE'||navigation!==viewEpoch||epoch!==authEpoch)return;
        receiptAccessFailure(error,secret);
    }
}
async function sessions() {
    cache.sessions_page = pageData(await api('/sessions?' + queryString(browsing.sessions)));
    cache.sessions = cache.sessions_page.items;
    cache.queueCheckedAt=Date.now();cache.queueStale=false;
    renderSessions();
}
function timer(s) {
    if (s.effective_status === 'not_started')
        return 'Not started';
    if (s.effective_status !== 'active')
        return 'Finished';
    const n = Math.max(0, Number(s.remaining_seconds));
    return `${Math.floor(n / 3600)}:${String(Math.floor(n / 60) % 60).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
}
function dinerCards(s) {
    if (s.roster_required && !s.roster_registered) return `<div class="notice"><strong>Name each paid diner before service.</strong><p>${esc(s.participants)} names or nicknames are needed. Each person's two hours begin at their actual first-serving handoff.</p>${btn('Register diners','diner-register',s.id,'primary')}</div>`;
    if (!s.roster_registered) return `<p class="hint">Preserved earlier group: original shared timer.</p><div class="timer" data-seconds="${s.effective_status==='active'?s.remaining_seconds:-1}" data-at="${performance.now()}">${timer(s)}</div>`;
    return `<div class="diner-grid">${(s.diners||[]).map(d=>`<article class="diner-card ${d.effective_status==='active'&&Number(d.remaining_seconds)<=600?'ending-soon':''}"><div class="card-header"><strong>${esc(d.display_name)} <small>#${esc(d.slot_number)}</small></strong>${badge(d.effective_status)}</div><p class="hint">${esc(d.package_name)}${Number(d.includes_fries)?' · Fries included':''}</p><div class="timer diner-timer" data-seconds="${d.effective_status==='active'?d.remaining_seconds:-1}" data-at="${performance.now()}">${d.status==='waiting'?'Awaiting first serving':timer(d)}</div>${d.deadline?`<p class="hint">Until ${esc(date(d.deadline))}</p>`:''}<div class="actions">${!s.released_at?btn('Edit name','diner-rename',s.id+':'+d.id):''}${!s.released_at&&d.effective_status==='active'?btn('End dining','diner-end',s.id+':'+d.id):''}</div></article>`).join('')}</div>`;
}
function renderSessions() {
    const rows=cache.sessions;
    $('#content').innerHTML=title('Dining sessions','Names, package inclusions and two-hour timers for each diner. A shared table stays occupied until every group is released.',btn('Refresh','refresh'))+`<div class="tabs">${hasCapability('sessions')?'<button data-page="tables">Tables</button>':'<button data-page="kitchen">Kitchen queue</button>'}<span class="tab-current" aria-current="page">Unli diners</span></div>`+
      `${browsing.sessions.table_id?`<div class="notice session-scope"><span>Showing Unli groups for ${rows[0]?.table_number?'Table '+esc(rows[0].table_number):'the selected table'}.</span>${btn('Show all diners','go-sessions')}</div>`:''}${queueStatusMarkup()}${queueTabs('sessions',browsing.sessions.view)}${pager(cache.sessions_page,'sessions')}<div class="session-grid">${rows.map(s=>`<section class="card session-card"><div class="card-header"><h2>Table ${esc(s.table_number)}</h2>${badge(s.effective_status)}</div><p class="hint">Group #${s.id} · Order #${s.order_id} · ${s.participants} diners${Number(s.table_session_count)>1?' · '+s.table_session_count+' groups share this table':''}</p><div class="session-packages">${(s.entitlements||[]).map(e=>`<p>${esc(e.participants)} × ${esc(e.package_name)}</p>`).join('')}</div>${dinerCards(s)}${!s.released_at&&['ended','expired'].includes(s.effective_status)?'<p class="notice">Dining time has ended. Check leftovers and settle any assessment before releasing this group.</p>':''}<p class="hint">Initial batch: ${esc(statusLabel(s.batch_status))}</p>${s.service_hold?'<div class="notice error">Service held for refund/reconciliation.</div>':''}<div class="actions">${!s.released_at&&hasCapability('orders')?btn('Add order to table','session-add-order',s.table_id,'small primary'):''}${s.batch_status==='pending_kitchen'&&s.status==='not_started'&&!Number(s.service_hold)?btn('First serving flavors','initial-flavors',s.id):''}${!Number(s.service_hold)&&s.batch_status==='ready'&&(!s.roster_required||s.roster_registered)?btn(s.roster_registered?'Serve selected diners':'Confirm handoff','initial-served',s.id,'small primary'):''}${!Number(s.service_hold)&&(s.roster_registered?Number(s.active_diners)>0:s.effective_status==='active')?btn('Choose diners & refill','refill-add',s.id,'small primary'):''}${btn('Refill history','refill-history',s.id)}${canAssessSession(s)?btn('Record leftovers','penalty-new',s.id):''}${hasCapability('sessions')&&!s.released_at&&['active','awaiting_diners','not_started'].includes(s.effective_status)?btn('End whole group','session-end',s.id):''}${hasCapability('sessions')&&!s.released_at&&['ended','cancelled'].includes(s.effective_status)?btn('Release group','session-release',s.id):''}</div></section>`).join('')||'<section class="card empty">No matching sessions.</section>'}</div>${pager(cache.sessions_page,'sessions')}`;
}
async function freshDining(id) {
    const data=pageData(await api('/sessions?view=all&session_id='+Number(id)));
    const s=data.items.find(x=>Number(x.id)===Number(id));
    if(!s)throw new Error('This dining group is unavailable. Refresh the queue.');
    cache.sessions=cache.sessions||[];const at=cache.sessions.findIndex(x=>Number(x.id)===Number(id));
    if(at<0)cache.sessions.push(s);else cache.sessions[at]=s;
    return s;
}
async function registerDiners(id) {
    const s=await freshDining(id);
    if(s.roster_registered){toast('Names are already registered; edit individual names without resetting their timers.');return;}
    const slots=(s.entitlements||[]).flatMap(e=>Array.from({length:Number(e.participants)},(_,i)=>({entitlement_id:Number(e.id),name:'diner_'+e.id+'_'+i,label:e.package_name+' — diner '+(i+1)})));
    dialog('Register diners · Table '+s.table_number,`<p>One name or nickname per paid Unli customer. No legal ID is needed for timing. Names appear on staff service screens, not shared receipts.</p>`+slots.map(x=>field(x.name,x.label,'text','','required maxlength="80" autocomplete="off"')).join('')+'<p class="hint">Each timer starts only when that diner receives their first serving. Changing a name later never resets a timer.</p>',async d=>{
        await api('/sessions/diners',{session_id:Number(s.id),version:Number(s.record_version),diners:slots.map(x=>({entitlement_id:x.entitlement_id,display_name:d[x.name]}))});
        toast('Diners registered. Prepare the first batch, then confirm handoff.');page=hasCapability('sessions')?'sessions':'kitchen';await renderPage();
    },'Save diner names');
}
function dinerChoicesMarkup(diners, selected = null) {
    const ids=selected||new Set(diners.length===1?[Number(diners[0].id)]:[]);
    return `<fieldset class="diner-choice-list"><legend>Select diners</legend>${diners.length>1?'<label class="check diner-select-all"><input type="checkbox" data-diner-all><span>Select all eligible diners</span></label>':''}${diners.map(d=>`<label class="check"><input type="checkbox" name="diner_${d.id}" ${ids.has(Number(d.id))?'checked':''}><span><strong>${esc(d.display_name)}</strong><small>${esc(d.package_name||'Unli wings')}</small></span></label>`).join('')||'<p class="notice">No active diner is eligible for this refill.</p>'}<p class="hint" data-diner-count role="status"></p></fieldset>`;
}
function bindDinerChoices(container,onChange=()=>{}) {
    const list=container.querySelector('.diner-choice-list');if(!list)return;
    const boxes=$$('input[name^=diner_]',list),all=$('[data-diner-all]',list);
    const update=()=>{const chosen=boxes.filter(x=>x.checked);if(all){all.checked=boxes.length>0&&chosen.length===boxes.length;all.indeterminate=chosen.length>0&&chosen.length<boxes.length;}$('[data-diner-count]',list).textContent=chosen.length+' of '+boxes.length+' diners selected';onChange(new Set(chosen.map(x=>Number(x.name.slice(6)))));};
    list.addEventListener('change',event=>{if(event.target===all)boxes.forEach(x=>x.checked=all.checked);update();});update();
}
async function dinerHandoff(id) {
    const s=await freshDining(id);if(s.roster_required&&!s.roster_registered){await registerDiners(id);return;}
    if(!s.roster_registered){await batchTransition(id,'served');return;}
    const waiting=s.diners.filter(d=>d.status==='waiting');
    if(!waiting.length)throw new Error('Every diner has already started or departed.');
    dialog('Confirm first-serving handoff',`<p>Table ${esc(s.table_number)} · Group #${s.id}. Select only the diners receiving their first six wing pieces now.</p>`+dinerChoicesMarkup(waiting)+check('handoff_confirmed','These selected diners have received their initial serving.')+'<p class="hint">Each selected diner gets a fixed two-hour deadline. Other diners keep their own start times.</p>',async d=>{
        const ids=waiting.filter(x=>d['diner_'+x.id]).map(x=>Number(x.id));if(!ids.length)throw new Error('Select at least one diner.');
        await api('/sessions/diner-handoff',{session_id:Number(s.id),version:Number(s.record_version),diner_ids:ids,handoff_confirmed:!!d.handoff_confirmed});toast('Selected diner timers started.');await renderPage();
    },'Confirm handoff & start timers');
    bindDinerChoices(modal);$('[name=handoff_confirmed]',modal).required=true;
}
async function dinerAction(composite,end=false) {
    const [sid,id]=String(composite).split(':').map(Number),s=await freshDining(sid),d=s.diners.find(x=>Number(x.id)===id);
    if(!d)throw new Error('Diner not found.');
    dialog(end?'End dining for '+d.display_name:'Edit diner name',end?`<p>End service for ${esc(d.display_name)} only. Other diners keep their own timers. Previously accepted kitchen requests remain recorded.</p>${check('confirmed','This diner has finished or departed.')}`:field('display_name','Name or nickname','text',d.display_name,'required maxlength="80"')+'<p class="hint">The paid package, service history and two-hour deadline stay unchanged.</p>',async v=>{
        await api(end?'/sessions/diner-end':'/sessions/diner-name',{id,version:Number(d.record_version),...(end?{confirmed:!!v.confirmed}:{display_name:v.display_name})});toast(end?'Diner ended.':'Name updated; timer retained.');await renderPage();
    },end?'End this diner':'Save name');
}

function refillDescription(r) {
    const food=(!r.service_kind||r.service_kind==='wings')?(r.flavors||[]).map(x=>esc(x.name)+' × '+esc(x.pieces)).join(' · ')+' wing pieces':esc(r.service_kind)+' · '+esc(r.quantity)+' × '+esc(starterLabel(r.portion_label||'serving'))+(r.flavor_name?' · '+esc(r.flavor_name):'');
    return food+(r.diners?.length?'<br><strong>For '+r.diners.map(d=>esc(d.display_name)+' #'+esc(d.slot_number)).join(', ')+'</strong>':'');
}
async function refillKindDialog(id) {
    const s=await freshDining(id),active=(s.diners||[]).filter(d=>d.effective_status==='active');
    if(s.roster_required&&!s.roster_registered){await registerDiners(id);return;}
    const kinds=[['wings','Wings'],...['rice','drinks','fries'].filter(k=>Number(s[k+'_participants'])>0).map(k=>[k,k[0].toUpperCase()+k.slice(1)])];
    dialog('Choose diners and refill',`<p>Table ${esc(s.table_number)} · Group #${s.id}. Choose who this round is for.</p>`+select('kind','Refill type',kinds)+(s.roster_registered?'<div id="refill-diner-choices"></div>':'<p class="hint">This preserved earlier group uses its original shared timer.</p>'),async d=>{
        const eligible=active.filter(x=>d.kind==='wings'||Number(x['includes_'+d.kind])===1);
        const ids=s.roster_registered?eligible.filter(x=>d['diner_'+x.id]).map(x=>Number(x.id)):[];
        if(s.roster_registered&&!ids.length)throw new Error('Select an active diner entitled to this refill.');
        if(d.kind==='wings'){await flavorForm(id,false,ids);return;}
        const kind=d.kind,max=s.roster_registered?ids.length:Number(s[kind+'_participants']),flavors=kind==='fries'?(await api('/flavors')).filter(f=>f.family==='fries'&&f.status==='available'):[],subkey=key();
        if(kind==='fries'&&!flavors.length)throw new Error('No fries flavor is currently available.');
        const names=active.filter(x=>ids.includes(Number(x.id))).map(x=>x.display_name).join(', ');
        dialog('Request '+kind,`<p>Table ${esc(s.table_number)} · ${esc(names||'Group #'+id)}</p><p class="hint">Up to one portion per selected entitled diner in this round. Record ingredient usage separately in Inventory.</p>`+field('quantity','Portions this round','number',max,'required min="1" max="'+max+'"')+(kind==='fries'?select('flavor_id','Fries flavor',flavors.map(f=>[f.id,f.name])):''),async v=>{
            await api('/refills',{session_id:Number(id),submission_key:subkey,kind,quantity:Number(v.quantity),...(ids.length?{diner_ids:ids}:{}),...(kind==='fries'?{flavor_id:Number(v.flavor_id)}:{})});toast('Refill sent with the selected diner names.');await sessions();
        },'Send refill');
    },'Choose flavors');
    let selected=new Set(active.length===1?[Number(active[0].id)]:[]);
    const update=()=>{
        const kind=$('[name=kind]',modal).value,eligible=active.filter(x=>kind==='wings'||Number(x['includes_'+kind])===1);
        const submit=$('button[type=submit]',modal);submit.textContent=kind==='wings'?'Choose flavors':'Choose portions';
        if(s.roster_registered){
            const remembered=new Set([...selected].filter(id=>eligible.some(x=>Number(x.id)===id)));
            if(eligible.length===1)remembered.add(Number(eligible[0].id));
            $('#refill-diner-choices',modal).innerHTML=dinerChoicesMarkup(eligible,remembered);
            bindDinerChoices($('#refill-diner-choices',modal),ids=>{selected=ids;submit.disabled=ids.size===0;});
        }
    };
    $('[name=kind]',modal).addEventListener('change',update);update();
}
async function flavorForm(sessionId,initial=false,dinerIds=[]) {
    const s=await freshDining(sessionId);
    const f=(await api('/flavors')).filter(x=>x.status==='available'&&['wing','heat'].includes(x.family||'wing')),subkey=key();
    if(!initial&&s.roster_registered&&!dinerIds.length){await refillKindDialog(sessionId);return;}
    const names=(s.diners||[]).filter(d=>dinerIds.includes(Number(d.id))).map(d=>d.display_name).join(', ');
    const diners=initial?Number(s.participants):(s.roster_registered?dinerIds.length:Number(s.participants));
    dialog(initial?'First serving flavors':'Refill flavors',`<p>Table ${esc(s.table_number)}${names?' · '+esc(names):''}</p>`+flavorPickerMarkup(f,initial?s.batch_flavors||[]:[],diners*6,esc,{mode:initial?'initial':'refill',diners}),async d=>{
        const flavors=readFlavorChoices(modal);
        if(initial)await api('/initial/flavors',{batch_id:Number(s.batch_id),version:Number(s.batch_version),flavors});
        else await api('/refills',{session_id:Number(s.id),submission_key:subkey,flavors,...(dinerIds.length?{diner_ids:dinerIds}:{})});
        toast(initial?'First flavors saved.':'Refill sent to the kitchen.');if(page==='kitchen')await kitchen();else await sessions();
    },initial?'Save flavors':'Send refill');bindFlavorPicker(modal);
}

async function kitchen() {
    cache.regularKitchen=await api('/service/kitchen');
    const [initial, refills] = await Promise.all([api('/sessions?' + queryString(browsing.initial)), api('/refills?' + queryString(browsing.refills))]);
    cache.initial_page = pageData(initial);
    cache.refills_page = pageData(refills);
    cache.sessions = cache.initial_page.items;
    cache.refills = cache.refills_page.items;
    cache.queueCheckedAt=Date.now();cache.queueStale=false;
    renderKitchen();
}
function renderKitchen() {
    const initial = cache.sessions;
    const refills = cache.refills;
    $('#content').innerHTML = title('Kitchen queue', 'Track preparation, handoff and refill requests.', btn('Active Unli diners','go-sessions')+btn('Refresh', 'refresh')) + queueStatusMarkup() + regularKitchenMarkup(cache.regularKitchen||{items:[]},esc,can) + `<div class="two-col"><section class="card"><h2>Initial batches · ${cache.initial_page.total} unfinished</h2>${pager(cache.initial_page, 'initial')}${initial.map(s => `<div class="cart-line"><div class="card-header"><strong>Table ${s.table_number} · Group #${s.id} · ${s.expected_pieces} pieces</strong>${badge(s.batch_status)}</div>${s.roster_required&&!s.roster_registered?btn('Register diners','diner-register',s.id):''}<p class="hint">${s.batch_flavors.map(x => esc(x.name) + ' × ' + x.pieces).join(' · ') || 'Waiting for initial flavors'}${s.service_hold ? ' · SERVICE HELD' : ''}</p><div class="actions">${!Number(s.service_hold)&&s.status==='not_started'&&s.batch_status === 'pending_kitchen' && can('lead','kitchen') ? btn('Choose flavors','initial-flavors',s.id,'small') : ''}${!Number(s.service_hold)&&s.batch_status === 'pending_kitchen' && (s.batch_flavors||[]).reduce((n,x)=>n+Number(x.pieces),0)===Number(s.expected_pieces) && can('lead', 'kitchen') ? btn('Start preparation', 'batch-prep', s.id, 'small primary') : ''}${!Number(s.service_hold)&&s.batch_status === 'in_progress' && can('lead', 'kitchen') ? btn('Mark ready', 'batch-ready', s.id, 'small primary') : ''}${!Number(s.service_hold)&&s.batch_status === 'ready' && can('cashier','kitchen') ? btn(s.roster_registered?'Serve selected diners':'Register / serve diners', 'initial-served', s.id, 'small primary') : ''}${can('lead', 'kitchen') ? btn('Cancel', 'batch-cancel', s.id, 'small danger') : ''}</div></div>`).join('') || '<div class="empty">No matching initial batches on this page.</div>'}</section><section class="card"><h2>Refill requests · ${cache.refills_page.total}</h2>${queueTabs('refills', browsing.refills.view)}${pager(cache.refills_page, 'refills')}${refills.map(r => `<div class="cart-line"><div class="card-header"><strong>Table ${r.table_number} · Group #${r.session_id} · Refill ${r.refill_number}</strong>${badge(r.status)}</div><p class="hint">${refillDescription(r)}${r.service_hold ? ' · SERVICE HELD' : ''}</p><div class="actions">${!Number(r.service_hold)&&r.status === 'pending_kitchen' && can('lead', 'kitchen') ? btn('Start preparation', 'refill-prep', r.id, 'small primary') : ''}${!Number(r.service_hold)&&r.status === 'in_progress' && can('lead', 'kitchen') ? btn('Confirm served', 'refill-complete', r.id, 'small primary') : ''}${!['completed', 'cancelled'].includes(r.status) && can('lead', 'kitchen') ? btn('Cancel', 'refill-cancel', r.id, 'small danger') : ''}</div></div>`).join('') || '<div class="empty">No matching refills on this page.</div>'}</section></div>`;
}
async function refillHistory(id, current = 0) {
    const result = pageData(await api('/refills?session_id=' + id + '&view=all&page=' + current));
    dialog('Refill history · Session #' + id, table(['Refill', 'Food / quantity', 'State', 'Requested'], result.items.map(x => [esc(x.refill_number), refillDescription(x), badge(x.status), esc(date(x.created_at))])) + `<div class="pager"><span>${result.total} refill records</span><div class="actions"><button type="button" data-history-page="${current - 1}" ${current === 0 ? 'disabled' : ''}>Previous</button><button type="button" data-history-page="${current + 1}" ${!result.has_more ? 'disabled' : ''}>Next</button></div></div>`, null);
    $$('[data-history-page]', modal).forEach(b => b.onclick = () => refillHistory(id, Number(b.dataset.historyPage)).catch(handleError));
}
async function sessionTransition(id, action) {
    const s = cache.sessions.find(x => Number(x.id) === Number(id));
    const end = action === 'end';
    dialog(end ? 'End this dining session?' : 'Release this dining group?', `<p>Table ${s.table_number} · Session #${s.id}</p><div class="notice">${end ? 'New refills will be blocked. Previously accepted requests may still finish. The table stays occupied.' : 'Check leftovers before release. Accepted food must be finished/cancelled and any penalty settled/voided. Expired groups can still have leftovers recorded.'}</div>${check('confirm', end ? 'I confirm that this session should end.' : 'I checked leftovers, completed any required assessment and settlement, and this group has departed. Other groups keep their own service.')}`, async (d) => {
        if (!d.confirm)
            throw new Error('Confirm the action before continuing.');
        await api('/sessions/' + (end ? 'end' : 'release'), {
            id: Number(id), version: Number(s.record_version), ...(end ? { confirmed: true } : { group_departed: true })
        });
        toast(end ? 'Refill eligibility ended.' : 'Group released; remaining groups keep the table occupied.');
        await sessions();
    }, end ? 'End session' : 'Release group');
}
async function batchTransition(id, status) {
    const s = cache.sessions.find(x => Number(x.id) === Number(id));
    dialog('Update initial batch', `<p>Table ${s.table_number}: ${badge(s.batch_status)} → ${badge(status)}</p><div class="notice">${status === 'served' ? 'Confirm actual first-batch handoff. The two-hour timer starts now.' : status === 'cancelled' ? 'Record any discarded ingredients as waste in Inventory.' : status === 'ready' ? 'Confirm the initial batch is prepared and ready for handoff. Diner timers start when the food is handed over.' : 'Start preparing this batch. Ingredient usage is recorded separately in Inventory.'}</div>`, async () => {
        await api('/initial/status', {
            id: Number(s.batch_id), version: Number(s.batch_version), status, handoff_confirmed: status === 'served'
        });
        toast('Initial batch updated.');
        if (page === 'sessions')
            await sessions();
        else
            await kitchen();
    }, 'Confirm');
}
async function refillTransition(id, status) {
    const r = cache.refills.find(x => Number(x.id) === Number(id));
    dialog('Update refill #' + r.refill_number, `<p>Table ${r.table_number}: ${badge(r.status)} → ${badge(status)}</p><p class="hint">${status === 'cancelled' ? 'Record any discarded ingredients as waste in Inventory.' : status === 'completed' ? 'Confirm the prepared refill was handed to the group.' : 'Start preparing this refill. Ingredient usage is recorded separately in Inventory.'}</p>`, async () => {
        await api('/refills/status', {
            id: Number(id), version: Number(r.record_version), status
        });
        toast('Refill updated.');
        await kitchen();
    }, 'Confirm');
}
async function penalties() {
    const data = pageData(await api('/penalties?' + queryString(browsing.penalties)));
    cache.penalties_page = data;
    cache.penalties = data.items;
    $('#content').innerHTML = title('Leftover charges', 'Record the assessment, then collect or review its separate payment.', can('lead') ? btn('Record assessment', 'penalty-new', '', 'primary') : '') + queueTabs('penalties', browsing.penalties.view) + `<section class="card">${pager(data, 'penalties')}${table(['Assessment', 'Table / session', 'Pieces', 'Amount', 'Status', 'Actions'], data.items.map(p => ['#' + p.id, `Table ${p.table_number}<span class="sub">Session #${p.session_id}</span>`, esc(p.pieces), money(p.penalty_amount), badge(p.status), `<div class="actions">${p.status === 'assessed' && can('cashier') ? btn('Collect', 'penalty-pay', p.id) : ''}${state.scope === 'normal' && p.status === 'assessed' && can('owner') ? btn('Request void', 'penalty-void', p.id) : ''}${p.payment_id && can('cashier', 'administrator', 'owner') ? btn('Payment summary', 'invoice-retry', p.payment_id) : ''}</div>`]))}${pager(data, 'penalties')}</section>`;
}
function canAssessSession(s) {
    if(!can('lead'))return false;
    return !s.released_at && s.status!=='cancelled' && !s.service_hold && Boolean(s.start_time||(s.diners||[]).some(d=>d.start_time));
}
async function penaltyNew(sessionId=0) {
    const selectedId=Number(sessionId||0),submissionKey=key();
    let savedPayload=null,uncertain=false;
    const candidates=await allSelectionPages('/penalties/candidates'+(selectedId?'?session_id='+selectedId:''));
    if(!candidates.length){dialog('No group awaiting a leftover check',`<p>${selectedId?'This group is no longer eligible for a new assessment. Refresh its session before continuing.':'No served, unreleased dining group is available for assessment.'}</p><p class="hint">A two-hour expiry does not prevent recording leftovers. Record any violation before releasing the group.</p>`);return;}
    const candidateLabel=s=>'Table '+s.table_number+' · Group #'+(s.session_id||s.id)+' · Order #'+s.order_id+' · '+(['ended','expired'].includes(s.effective_status||s.status)?'Time ended / awaiting checkout':'Service in progress')+((s.diner_names||[]).length?' · '+s.diner_names.join(', '):'');
    dialog('Record confirmed leftovers',select('session_id','Dining group',candidates.map(s=>[s.session_id||s.id,candidateLabel(s)]),selectedId||candidates[0].session_id||candidates[0].id)+'<p id="penalty-context" class="notice"></p><p class="notice">Ended and expired groups remain eligible until they are released. Confirm the actual leftovers; elapsed time alone is not a penalty.</p><p id="penalty-existing" class="hint"></p>'+field('pieces','Observed leftover pieces','number','1','min="1" max="1000" required')+field('violation_details','Observed details','text','','required maxlength="255"')+check('warning_only','Warning only — no money will be collected.')+check('confirmed','I confirmed the actual violation. The configured, disclosed penalty policy applies.'),async(d,f)=>{
        if(!savedPayload){
            const selected=candidates.find(s=>Number(s.session_id||s.id)===Number(d.session_id));
            if(!selected)throw new Error('Choose a current dining group.');
            savedPayload={...d,session_id:Number(d.session_id),version:Number(selected.record_version),pieces:Number(d.pieces),submission_key:submissionKey};
        }
        try{const result=await api('/penalties',savedPayload);toast('Assessment recorded: '+money(result.amount));page='penalties';await renderPage();}
        catch(error){if(error.uncertain){uncertain=true;$$('input,select',f).forEach(x=>x.disabled=true);$('button[type=submit]',f).textContent='Check / retry this assessment';}else if(!uncertain){savedPayload=null;if(error.code==='STALE_RECORD')error.message='This dining group changed while the form was open. Close and reopen Record leftovers, review any earlier assessments, then confirm again.';}throw error;}
    },'Record assessment');
    const update=()=>{const s=candidates.find(x=>Number(x.session_id||x.id)===Number($('[name=session_id]',modal).value));$('#penalty-context',modal).innerHTML=s?'<strong>Table '+esc(s.table_number)+' · Group #'+esc(s.session_id||s.id)+' · Order #'+esc(s.order_id)+'</strong><br>'+esc((s.diner_names||[]).join(', ')||'Earlier group without diner names')+(s.deadline?'<br>Group deadline: '+esc(date(s.deadline)):''):'';$('#penalty-existing',modal).textContent=s&&Number(s.assessment_count||s.assessed_count)?`${s.assessment_count||s.assessed_count} earlier assessment(s) · ${money(s.outstanding_amount)} still due. Do not record the same violation twice.`:'';};
    $('[name=session_id]',modal).addEventListener('change',update);update();
}

async function inventory() {return mountInventory({api,esc,money,stock,field,select,check,dialog,toast,can,state});}
function renderInventory() {
    const d=cache.inventory,owner=can('owner');
    const tabs=[['stock','Stock on hand'],['receiving','Receiving history'],['usage','Usage & waste'],['counts','Physical counts'],['movements','Stock movements']];
    const matching=d.items.filter(i=>(inventoryStatus==='all'||(inventoryStatus==='legacy'?i.legacy_sample:inventoryStatus==='active'?i.status==='active'&&!i.legacy_sample:i.status==='inactive'))&&[i.name,i.unit].join(' ').toLowerCase().includes(inventoryQuery.toLowerCase()));
    browsing.stock.page=Math.min(browsing.stock.page,Math.max(0,Math.ceil(matching.length/20)-1));
    const rows=matching.slice(browsing.stock.page*20,(browsing.stock.page+1)*20);
    const stockPage={items:rows,page:browsing.stock.page,page_size:20,total:matching.length,has_more:(browsing.stock.page+1)*20<matching.length};
    const movementLabel=type=>({purchase:'Received',usage:'Used in preparation',waste:'Waste',adjustment:'Stock correction',sale:'Earlier sale usage',initial:'Earlier initial-batch usage',refill:'Earlier refill usage'}[type]||String(type).replaceAll('_',' '));
    let body='';
    if(inventoryTab==='stock')body=`<section class="card"><div class="card-header"><h2>Stock on hand</h2>${btn('Check stock ledger','stock-reconcile')}</div><p class="hint">Track purchased ingredients and packaging in their counting units. Record quantities used or wasted; receiving and recorded movements determine the balance. Menu availability is set separately by staff. Starting-list items are proposed definitions with no assumed stock; review them, receive actual quantities and archive unused items.</p><div class="toolbar inventory-toolbar"><input id="inventory-search" type="search" placeholder="Search ingredients or packaging" aria-label="Search inventory" value="${esc(inventoryQuery)}"><label>Show <select id="inventory-status"><option value="active" ${inventoryStatus==='active'?'selected':''}>Current items</option><option value="legacy" ${inventoryStatus==='legacy'?'selected':''}>Earlier setup items</option><option value="inactive" ${inventoryStatus==='inactive'?'selected':''}>Archived items</option><option value="all" ${inventoryStatus==='all'?'selected':''}>All items</option></select></label></div>${pager(stockPage,'stock')}${table(['Item','Unit','On hand','Reorder at','State',''],rows.map(i=>[`<strong>${esc(starterLabel(i.name))}</strong>${i.suggested_definition?'<span class="sub">Starting list · review the item and unit</span>':i.legacy_sample?'<span class="sub">Earlier setup record · history retained</span>':''}`,esc(i.unit),stock(i.current_stock),Number(i.reorder_level)>0?stock(i.reorder_level):'<span class="hint">Off</span>',badge(i.status)+(i.status==='active'&&Number(i.reorder_level)>0&&Number(i.current_stock)<=Number(i.reorder_level)?' <span class="badge pending">Low stock</span>':''),`<div class="actions">${i.status==='active'?btn('Use / waste','stock-use',i.id)+btn('Count','stock-count',i.id):''}${btn('Edit','stock-edit',i.id)}${owner?btn('Adjust','stock-adjust',i.id):''}</div>`]),'No inventory items match these filters.')}</section>`;
    if(inventoryTab==='receiving')body=`<section class="card"><h2>Receiving history</h2><p class="hint">Each delivery keeps its supplier, quantity and supporting photo. Internal references are generated automatically.</p>${table(['Date / reference','Item','Supplier','Received','Unit cost','Recorded by','Receipt'],(d.receipts||[]).map(r=>[esc(r.purchase_date)+'<span class="sub">'+esc(r.internal_reference||r.reference)+'</span>',esc(starterLabel(r.item_name)),esc(r.supplier_name||'Not recorded'),stock(r.quantity)+' '+esc(r.unit),r.unit_cost===null?'—':money(r.unit_cost),esc(r.recorded_by_name),r.receipt_image_id?btn('View photo','receipt-image',r.id):'<span class="hint">No photo</span>']))}${pager(d.receipts_page,'receipts')}</section>`;
    if(inventoryTab==='usage')body=`<section class="card"><div class="card-header"><h2>Usage & waste</h2>${btn('Record usage / waste','stock-use','','primary')}</div><p class="hint">Record what the café actually used or discarded. These entries reduce stock once and retain the employee, time and reason. Sales and refills do not deduct ingredients automatically.</p>${table(['Time','Item','Event','Quantity','Reason','Recorded by'],(d.usage_entries||[]).map(u=>[esc(date(u.recorded_at||u.created_at)),esc(starterLabel(u.item_name)),esc(movementLabel(u.kind)),stock(u.quantity)+' '+esc(u.unit),esc(u.reason),esc(u.recorded_by_name)]))}${d.usage_page?pager(d.usage_page,'usage'):''}</section>`;
    if(inventoryTab==='counts')body=`<section class="card"><h2>Physical counts</h2><p class="hint">A count records what was observed. Stock corrections retain a separate owner-reviewed adjustment.</p>${table(['Time','Item','Expected','Counted','Variance','Employee','Notes'],(d.counts||[]).map(c=>[esc(date(c.counted_at)),esc(c.item_name),stock(c.expected_stock),stock(c.counted_stock),stock(c.variance),esc(c.recorded_by_name),esc(c.notes)]))}${d.counts_page?pager(d.counts_page,'counts'):''}</section>`;
    if(inventoryTab==='movements')body=`<section class="card"><h2>Stock movements</h2>${table(['Time','Item','Event','Change','Balance','Reference'],d.movements.map(t=>[esc(date(t.created_at)),esc(t.item_name),esc(movementLabel(t.type)),stock(t.quantity_delta),stock(t.balance_after),esc(t.source_key)]))}${d.movements_page?pager(d.movements_page,'movements'):''}</section>`;
    $('#content').innerHTML=title('Inventory','Receive supplies, record their use and check the quantities on hand.',btn('Receive stock','stock-receive','','primary')+btn('New item','stock-new'))+`<div class="tabs section-tabs">${tabs.map(([id,label])=>`<button data-act="inventory-tab" data-id="${id}" class="${inventoryTab===id?'active':''}" aria-pressed="${inventoryTab===id}">${label}</button>`).join('')}</div>`+body;
}
async function inventoryUse(id=0) {
    const current=await api('/inventory'),items=current.items.filter(i=>i.status==='active');
    if(!items.length){dialog('Record usage or waste','<p>Create an inventory item and receive its opening quantity before recording its use.</p>');return;}
    const chosen=items.find(i=>Number(i.id)===Number(id))||items[0],submissionKey=key();
    let savedPayload=null,uncertain=false;
    dialog('Record usage or waste',select('inventory_id','Inventory item',items.map(i=>[i.id,starterLabel(i.name)+' · '+i.unit]),chosen.id)+'<p id="usage-balance" class="notice"></p>'+select('kind','What happened?',[['usage','Used in preparation'],['waste','Wasted or damaged']])+field('quantity','Quantity used or wasted','text','','required inputmode="decimal"')+field('reason','Details / reason','text','','required maxlength="255" placeholder="e.g. Rice prepared for lunch service"')+'<p class="hint">Enter a positive quantity in the item’s counting unit. This reduces the recorded stock once. It does not change which menu items are available.</p>',async(d,f)=>{
        if(!savedPayload){const item=items.find(i=>Number(i.id)===Number(d.inventory_id));if(!item)throw new Error('Choose an active inventory item.');savedPayload={inventory_id:Number(item.id),version:Number(item.record_version),quantity:d.quantity,kind:d.kind,reason:d.reason,submission_key:submissionKey};}
        try{const result=await api('/inventory/use',savedPayload);inventoryTab='usage';await inventory();toast(result.message||'Stock usage recorded.');}
        catch(error){if(error.uncertain){uncertain=true;$$('input,select',f).forEach(x=>x.disabled=true);$('button[type=submit]',f).textContent='Check / retry this entry';}else if(!uncertain){savedPayload=null;}throw error;}
    },'Record stock use');
    const update=()=>{const item=items.find(i=>Number(i.id)===Number($('[name=inventory_id]',modal).value));$('#usage-balance',modal).textContent=item?`Recorded on hand: ${stock(item.current_stock)} ${item.unit}.`:'';};
    $('[name=inventory_id]',modal).addEventListener('change',update);update();
}
async function receiptImageData(file) {
    if(!file||!file.size)return null;
    if(file.size>2*1024*1024)throw new Error('Choose a receipt photo no larger than 2 MB.');
    if(!['image/jpeg','image/png','image/webp'].includes(file.type))throw new Error('Use a JPG, PNG or WebP receipt photo.');
    const data_url=await new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=()=>reject(new Error('The photo could not be read. Choose it again.'));reader.readAsDataURL(file);});
    return {name:file.name,data_url};
}
function inventoryCount(id) {
    const item = cache.inventory.items.find(x => Number(x.id) === id), submissionKey = key();
    if (!item) throw new Error('Refresh inventory before recording this count.');
    dialog('Record a physical stock count', `<p><strong>${esc(starterLabel(item.name))}</strong> · ${esc(item.unit)}</p><p>Recorded on hand: ${stock(item.current_stock)}</p>` + field('counted_quantity', 'Quantity physically counted', 'text', '', 'required inputmode="decimal"') + field('notes', 'Count notes', 'text', '', 'maxlength="255"') + '<p class="notice">This saves a count observation. It does not overwrite stock or create an automatic adjustment.</p>', async (d) => {
        const result = await api('/inventory/count', {inventory_id:id, version:Number(item.record_version), counted_quantity:d.counted_quantity, notes:d.notes, submission_key:submissionKey});
        toast(result.message || 'Physical count recorded.');
        await inventory();
    }, 'Save count');
}

function inventoryForm(mode,id=0) {
    const submissionKey=key(),data=cache.inventory,i=data.items.find(x=>Number(x.id)===Number(id));
    if(mode==='create')dialog('New inventory item',field('name','Item name','text','','required maxlength="100"')+select('unit','Unit used for counting',['piece','gram','millilitre','unit','portion','bottle'])+field('reorder_level','Alert when stock reaches','text','0','required inputmode="decimal"')+'<p class="hint">The item starts at zero. Receive stock to record its quantity and supplier. A zero alert level disables low-stock alerts.</p>',async d=>{await api('/inventory',d);await inventory();toast('Inventory item created.');},'Create item');
    if(mode==='edit')dialog('Edit inventory item',(i.suggested_definition?'<p class="notice">This is a suggested starting item. Check its name, counting unit and reorder level with the kitchen. Saving records that the definition was reviewed; it does not add stock.</p>':i.legacy_sample?'<p class="hint">This item came from an earlier setup. Its stock and history are preserved. Create a separate item when a different ingredient or unit is needed.</p>':'')+field('name','Item name','text',i.name,'required maxlength="100"')+select('status','Status',[['active','Active'],['inactive','Archived']],i.status)+field('reorder_level','Low-stock alert level','text',stock(i.reorder_level).replaceAll(',',''),'required inputmode="decimal"')+`<p class="hint">Counting unit: ${esc(i.unit)}. Create a separate item if a different counting unit is needed. A zero alert level disables low-stock alerts. Stock quantities change through receiving, usage, waste and approved adjustments; counts record observations. An item can be archived when its stock is zero. Existing receiving and movement records remain available.</p>`,async d=>{await api('/inventory/edit',{...d,id:Number(id),version:Number(i.record_version)});await inventory();toast('Item updated.');});
    if(mode==='receive') {
        if(!data.items.some(x=>x.status==='active'))throw new Error('Create an inventory item first.');
        let savedPayload=null,receivingUncertain=false;
        dialog('Receive stock',select('inventory_id','Inventory item',data.items.filter(x=>x.status==='active').map(x=>[x.id,starterLabel(x.name)+' · '+x.unit]))+`<div class="form-grid">${field('quantity','Quantity received','text','','required inputmode="decimal"')}${field('unit_cost','Cost per counting unit (optional)','text','','inputmode="decimal"')}</div>`+select('supplier_choice','Supplier',[['','Not recorded'],...data.suppliers.map(x=>[String(x.id),x.name]),['new','Type a new supplier…']])+`<div id="new-supplier-field" class="hidden">${field('supplier_name','Supplier name','text','','maxlength="100"')}</div>`+field('purchase_date','Date received','date',today(),'required')+'<div class="field"><label for="supplier-photo">Supplier receipt photo (optional)</label><input id="supplier-photo" name="receipt_photo" type="file" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG or WebP · up to 2 MB. Saved with the receiving record for owner review.</small></div>'+`<details class="configuration-notes"><summary>Additional reference</summary>${field('supplier_reference','Number printed on supplier receipt (optional)','text','','maxlength="100"')}</details><p class="hint">The system creates its own receiving reference. Submit once; an interrupted request can safely be checked by retrying this form.</p>`,async(d,f)=>{
            if(!savedPayload){const image=await receiptImageData($('[name=receipt_photo]',f).files?.[0]);savedPayload={inventory_id:Number(d.inventory_id),quantity:d.quantity,unit_cost:d.unit_cost,purchase_date:d.purchase_date,supplier_id:d.supplier_choice&&d.supplier_choice!=='new'?Number(d.supplier_choice):null,supplier_name:d.supplier_choice==='new'?d.supplier_name:'',supplier_reference:d.supplier_reference,submission_key:submissionKey,...(image?{receipt_image:image}:{})};}
            try{const r=await api('/inventory/receive',savedPayload);inventoryTab='receiving';await inventory();toast('Stock received · '+r.internal_reference);}
            catch(error){if(error.uncertain){receivingUncertain=true;$$('input,select',f).forEach(x=>x.disabled=true);$('button[type=submit]',f).textContent='Check / retry this receipt';}else if(!receivingUncertain&&error.status!==428){savedPayload=null;}throw error;}
        },'Save receiving');
        $('[name=supplier_choice]',modal).addEventListener('change',e=>{const show=e.target.value==='new';$('#new-supplier-field').classList.toggle('hidden',!show);$('[name=supplier_name]',modal).required=show;});
    }
    if(mode==='adjust')dialog('Request stock adjustment',`<p>${esc(starterLabel(i.name))} · ${stock(i.current_stock)} ${esc(i.unit)} on hand</p>`+select('type','Adjustment type',['adjustment','waste'])+field('delta','Signed change in counting units','text','','required placeholder="e.g. -2 or 10"')+field('reason','Evidence / reason','text','','required'),async d=>{await proposal('inventory.adjust',i.id,i.record_version,{delta:d.delta,type:d.type},d.reason);page='approvals';await renderPage();},'Request owner approval');
}
function menuCategoryLabel(id) {
    const rows=cache.menu?.categories||[],names=[],seen=new Set();
    while(id&&!seen.has(Number(id))){seen.add(Number(id));const r=rows.find(x=>Number(x.id)===Number(id));if(!r)break;names.unshift(starterLabel(r.name));id=r.parent_id;}
    return names.join(' / ');
}

async function catalog() {
    [cache.flavors,cache.menu]=await Promise.all([api('/flavors'),api('/menu')]);renderCatalog();
}
function renderCatalog() {
    const d=cache.menu,owner=can('owner'),tabs=[['items','Menu items'],['flavors','Flavors'],...(owner?[['portions','Refill portions'],['tables','Dining tables']]:[])];
    if(!tabs.some(x=>x[0]===catalogTab))catalogTab='items';
    let body='';
    if(catalogTab==='items'){
        const rows=d.items.filter(x=>[x.name,x.subcategory,x.section,x.menu_group].join(' ').toLowerCase().includes(catalogQuery.toLowerCase()));
        body=`<section class="card"><div class="card-header"><h2>Menu items</h2><span class="hint">${rows.length} items</span></div><div class="toolbar"><input id="catalog-search" type="search" placeholder="Search a menu item or category" aria-label="Search menu setup" value="${esc(catalogQuery)}"></div>${table(['Item','Category','Price','Availability',''],rows.map(m=>[`<strong>${esc(m.name)}</strong>`,esc([m.section,m.subcategory].filter(Boolean).join(' / ')),money(m.price),badge(m.status)+(m.status==='unavailable'&&m.availability_reason?'<span class="sub">'+esc(m.availability_reason)+'</span>':''),`<div class="actions">${owner?btn('Edit','menu-edit',m.id):''}${btn(m.status==='available'?'Mark unavailable':'Mark available','menu-availability',m.id)}</div>`]))}</section>`;
    }
    if(catalogTab==='flavors')body=[['wing','Wing flavors'],['heat','Extreme Heat'],['fries','Fries flavors']].map(([family,label])=>`<section class="card"><div class="card-header"><h2>${label}</h2>${owner?btn('Add flavor','flavor-new',family):''}</div>${table(['Flavor','Availability',''],cache.flavors.filter(f=>(f.family||'wing')===family).map(f=>[esc(f.name),badge(f.status),'<div class="actions">'+btn(f.status==='available'?'Mark unavailable':'Mark available','flavor-status',f.id)+'</div>']))}</section>`).join('');
    if(catalogTab==='portions')body=`<section class="card"><h2>Refill portions</h2><p class="hint">Describe the serving offered for rice, drinks and fries. Package inclusions and each diner’s two-hour timer control refill eligibility. Inventory is recorded separately.</p>${['rice','drinks','fries'].map(kind=>{const r=d.service_portions.find(x=>x.service_kind===kind);return `<div class="catalog-section"><div class="card-header"><h3>${esc(kind[0].toUpperCase()+kind.slice(1))}</h3>${btn(r?'Edit portion':'Set portion','portion-edit',kind)}</div><p>${esc(starterLabel(r?.portion_label||'Serving size not set'))} · ${badge(r?.status==='confirmed'?'available':r?.status||'pending')}</p>${r?.recipe_notes?'<p class="hint">'+esc(r.recipe_notes)+'</p>':''}</div>`}).join('')}</section>`;
    if(catalogTab==='tables')body=`<section class="card"><div class="card-header"><h2>Dining tables</h2>${btn('Add table','table-new')}</div>${table(['Table','Availability','Groups at table',''],d.tables.map(t=>[esc(t.table_number),badge(t.status),esc(t.active_session_count||0),!Number(t.active_session_count)&&!t.visit_id&&t.status!=='occupied'?btn('Edit','table-edit',t.id):'<span class="hint">Release the table and its dining groups before editing.</span>']))}</section>`;
    $('#content').innerHTML=title('Menu',owner?'Keep prices and serving options up to date. Staff set availability after checking the kitchen.':'Set item and flavor availability after checking the kitchen. Stock levels do not hide menu items automatically.',owner&&catalogTab==='items'?btn('Add menu item','menu-new','','primary'):'')+`<div class="tabs section-tabs">${tabs.map(([id,label])=>`<button data-act="catalog-tab" data-id="${id}" class="${catalogTab===id?'active':''}" aria-pressed="${catalogTab===id}">${label}</button>`).join('')}</div>`+body;
}
function menuForm(id=0) {
    const m=cache.menu.items.find(x=>Number(x.id)===Number(id)),isNew=!m;
    const categoryOptions=[...new Set(cache.menu.items.map(x=>x.subcategory).filter(Boolean))];
    const toggle=(name,label,value)=>select(name,label,[['0','No'],['1','Yes']],String(value||0));
    dialog(id?'Edit menu item':'Add menu item',field('name','Item name','text',m?.name||'','required maxlength="100"')+field('description','Short description','text',m?.description||'','maxlength="300"')+field('size_label','Serving size','text',m?.size_label||'','maxlength="40" placeholder="e.g. 12 oz or For sharing"')+`<div class="form-grid">${field('price','Price (PHP)','text',fixed(m?.price||0),'required inputmode="decimal"')}${select('status','Availability',[['available','Available'],['unavailable','Unavailable']],m?.status||'available')}</div><div class="form-grid">${select('section','Section',['Food','Drinks'],m?.section||'Food')}${field('category','Category','text',m?.subcategory||'','required maxlength="100" list="menu-category-options"')}</div><datalist id="menu-category-options">${categoryOptions.map(x=>'<option value="'+esc(x)+'"></option>').join('')}</datalist><div id="food-menu-fields">${select('menu_group','Meal group',[['','No meal group'],['Solo Meals','Solo meals'],['Group Meals','Group meals'],['Unli Packages','Unli packages']],m?.menu_group||'')}${select('food_serving','Serving',[['solo','Solo'],['group','Group'],['unspecified','Not specified']],m?.serving||'unspecified')}<details class="configuration-notes" ${m?.flavor_family||Number(m?.is_unli)?'open':''}><summary>Wings, fries & package options</summary>${select('flavor_family','Flavor choice',[['','No flavor selection'],['wing','Wing flavor'],['fries','Fries flavor']],m?.flavor_family||'')}<div class="form-grid">${field('wing_pieces','Wings per item (0 for Unli)','number',m?.wing_pieces||0,'required min="0" max="1000"')}${field('chicken_pieces','Fried chicken pieces','number',m?.chicken_pieces||0,'required min="0" max="1000"')}</div>${toggle('is_unli','Unlimited package',m?.is_unli)}<div id="unli-menu-fields">${toggle('student_rate','Student rate',m?.student_rate)}${select('regular_menu_item_id','Regular package for comparison',[['','Not a student package'],...cache.menu.items.filter(x=>Number(x.is_unli)&&!Number(x.student_rate)&&Number(x.id)!==Number(id)).map(x=>[x.id,x.name])],m?.regular_menu_item_id||'')}<div class="form-grid">${toggle('includes_rice','Includes rice',m?.includes_rice)}${toggle('includes_drinks','Includes drinks',m?.includes_drinks)}${toggle('includes_fries','Includes fries',m?.includes_fries)}</div></div></details></div><div id="drink-menu-fields" class="form-grid">${select('drink_serving','Serving',[['solo','Solo'],['pitcher','Pitcher'],['unspecified','Not specified']],m?.serving||'solo')}${select('temperature','Temperature',[['hot','Hot'],['cold','Cold'],['unspecified','Not specified']],m?.temperature||'unspecified')}</div><p class="hint">Saved orders keep their original prices and options. Record ingredient use separately in Inventory; staff control menu availability.</p>`,async d=>{
        const food=d.section==='Food',unli=food&&d.is_unli==='1';
        const values={id:Number(id),version:Number(m?.record_version||0),name:d.name,description:d.description,size_label:d.size_label,price:d.price,section:d.section,category:d.category,status:d.status,menu_group:food?d.menu_group:'',serving:food?d.food_serving:d.drink_serving,temperature:food?'unspecified':d.temperature};
        if(isNew||food)Object.assign(values,{flavor_family:food?(d.flavor_family||null):null,wing_pieces:food?Number(d.wing_pieces):0,chicken_pieces:food?Number(d.chicken_pieces):0,is_unli:unli?1:0,student_rate:unli?Number(d.student_rate):0,regular_menu_item_id:unli&&d.regular_menu_item_id?Number(d.regular_menu_item_id):null,includes_rice:unli?Number(d.includes_rice):0,includes_drinks:unli?Number(d.includes_drinks):0,includes_fries:unli?Number(d.includes_fries):0});
        const r=await api('/catalog/menu-save',values);await catalog();toast(r.message);
    },'Save menu item');
    const update=()=>{const food=$('[name=section]',modal).value==='Food';$('#food-menu-fields').classList.toggle('hidden',!food);$('#drink-menu-fields').classList.toggle('hidden',food);$('#unli-menu-fields').classList.toggle('hidden',$('[name=is_unli]',modal).value!=='1');};
    $('[name=section]',modal).addEventListener('change',update);$('[name=is_unli]',modal).addEventListener('change',update);update();
}
function menuCategoryForm(id=0) {
    const c=cache.menu.categories.find(x=>Number(x.id)===Number(id));
    dialog(id?'Edit menu category':'Create menu category',field('name','Category name','text',c?.name||'','required maxlength="100"')+select('parent_id','Parent category',[['','Top level'],...cache.menu.categories.filter(x=>Number(x.id)!==Number(id)&&x.status==='active').map(x=>[x.id,menuCategoryLabel(x.id)])],c?.parent_id||'')+select('status','Availability',['active','inactive'],c?.status||'active')+field('sort_order','Sort order','number',c?.sort_order||0,'min="0" max="10000" required'),async d=>{
        await api('/catalog/category',{...d,id:Number(id),version:Number(c?.record_version||0),parent_id:d.parent_id?Number(d.parent_id):null,sort_order:Number(d.sort_order)});await catalog();toast('Menu category saved.');
    });
}


async function portionForm(kind) {
    const r=cache.menu.service_portions.find(x=>x.service_kind===kind);
    dialog('Set '+kind+' refill portion',field('portion_label','Serving size / portion label','text',r?.portion_label||'','required maxlength="100"')+field('recipe_notes','Serving notes (optional)','text',r?.recipe_notes||'','maxlength="500"')+select('status','Availability',[['confirmed','Ready for use'],['inactive','Inactive']],r?.status==='inactive'?'inactive':'confirmed')+'<p class="hint">Describe what the kitchen serves for one refill. This does not link the refill to inventory or deduct ingredients.</p>',async d=>{await api('/catalog/portion-save',{id:Number(r?.id||0),version:Number(r?.record_version||0),service_kind:kind,portion_label:d.portion_label,recipe_notes:d.recipe_notes,status:d.status});await catalog();toast('Refill portion saved.');},'Save portion');
}
function menuAvailability(id) {
    const m=cache.menu.items.find(x=>Number(x.id)===Number(id));
    if(!m)throw new Error('Refresh the menu before changing availability.');
    const unavailable=m.status==='available';
    dialog(unavailable?'Mark menu item unavailable':'Make menu item available',`<p><strong>${esc(m.name)}</strong></p>`+(unavailable?field('reason','Why unavailable? (optional)','text','','maxlength="255" placeholder="e.g. Milk tea powder is out of stock"')+'<p class="hint">The item will be hidden from new POS orders until staff mark it available again. Inventory records remain unchanged.</p>':(m.availability_reason?'<p>Earlier note: '+esc(m.availability_reason)+'</p>':'')+'<p class="hint">Confirm with the kitchen that this item can be served. The earlier unavailable note will be cleared.</p>'),async d=>{
        await api('/catalog/availability',{id:Number(id),version:Number(m.record_version),status:unavailable?'unavailable':'available',reason:unavailable?d.reason:''});
        await catalog();toast('Menu availability updated.');
    },unavailable?'Mark unavailable':'Mark available');
}
async function approvals() {
    const data = pageData(await api('/approvals?' + queryString(browsing.approvals)));
    cache.approvals_page = data;
    cache.approvals = data.items;
    $('#content').innerHTML = title('Approvals', 'Review the exact change. Only the requester can execute an approved proposal.', btn('Refresh', 'refresh')) + queueTabs('approvals', browsing.approvals.view) + `<section class="card">${pager(data, 'approvals')}${table(['Proposal', 'Action / target', 'Requested by', 'Consent', 'State / expiry', 'Actions'], data.items.map(p => ['#' + p.id, `${esc(actionLabel(p.action))}<span class="sub">Target #${p.target_id} · Version ${p.target_version}</span>`, esc(p.requester), `${p.valid_consents ?? p.decisions.filter(x => x.decision === 'approve').length} / ${p.quorum}${p.owner_only ? ' owners' : ''}`, badge(p.effective_status || p.status) + `<span class="sub">${esc(date(p.expires_at))}</span>`, `<div class="actions">${btn(p.action==='order.cancel'?'Open order':'Review', 'approval-review', p.id)}${p.can_execute&&p.action!=='order.cancel' ? btn('Execute', 'approval-execute', p.id, 'small primary') : ''}</div><span class="sub">${esc(p.action==='order.cancel'?'Open the order to review its current status or cancel it directly.':p.execution_note || 'Server authorization required')}</span>`]))}${pager(data, 'approvals')}</section>`;
}
async function reviewApproval(id) {
    const p = cache.approvals.find(x => Number(x.id) === Number(id));
    if(p.action==='order.cancel')return cancelOrder(p.target_id);
    const signer = p.can_decide === true;
    const identityReview=p.action==='discount.identity';
    if(identityReview&&can('owner')&&!(await ensureFreshFactor()))return;
    const identity=identityReview?await api('/orders/discount-review?id='+Number(id)):null;
    const identityEvidence=identity?'<section class="notice"><h3>Protected identity evidence</h3>'+describePayload(identity.proof||identity.evidence||{})+'<p>This is staff-recorded evidence. Confirm the actual holder and accepted document independently before approving.</p></section>':'';
    dialog('Review proposal #' + id, `<section class="record-section"><h3>${esc(actionLabel(p.action))}</h3><dl class="record-summary"><div><dt>Target record</dt><dd>#${p.target_id}</dd></div><div><dt>Record version</dt><dd>${p.target_version}</dd></div></dl><div class="record-note"><strong>Reason for this change</strong><p>${esc(p.reason)}</p></div></section>${identityEvidence}<section class="record-section"><h3>Proposed values</h3>${describePayload(identityReview?JSON.parse(p.payload).summary||{action:'Independent identity review'}:JSON.parse(p.payload))}</section>${identityReview?'':`<details class="record-disclosure"><summary>Technical evidence</summary><pre class="json-view">${esc(JSON.stringify(JSON.parse(p.payload), null, 2))}</pre><p class="hint mono">Payload digest: ${esc(p.payload_hash)}</p></details>`}<section class="record-section"><h3>Review history</h3>${table(['Reviewer', 'Decision'], p.decisions.map(x => [esc(x.full_name), badge(x.decision)]))}</section>${signer ? select('decision', 'Your decision', [['approve', 'Approve this exact change'], ['reject', 'Reject']]) + (identityReview?check('identity_review_confirmed','I independently checked the holder and accepted evidence and resolved the recorded concern.'):'') + factorFields() : '<p class="notice">This proposal requires an independent authorized reviewer. A pending approval does not grant permission by itself.</p>'}`, signer ? async (d) => {
        if (signer) {
            const f = await factorFrom(d, 'approval:' + p.id + ':' + p.payload_hash);
            await api('/approvals/decide', {
                id: Number(id), decision: d.decision, factor: {...f,...(identityReview?{identity_review_confirmed:!!d.identity_review_confirmed}:{})}
            });
            toast('Review recorded.');
            await approvals();
        }
    } : null, 'Record decision');
}
async function executeProposal(id) {
    const p = cache.approvals.find(x => Number(x.id) === Number(id));
    if(p.action==='order.cancel')return cancelOrder(p.target_id);
    const v = JSON.parse(p.payload);
    let route, d = {
        id: Number(p.target_id), version: Number(p.target_version), approval_id: Number(id)
    };
    if (p.action === 'discount.identity') {
        route='/orders/discount-review/execute';d={approval_id:Number(id)};
    }
    else if (p.action === 'order.edit') {
        route = '/orders/edit';
        d = { ...d, ...v };
    }
    else if (p.action === 'order.cancel') {
        route = '/orders/cancel';
        d = { ...d, ...v };
    }
    else if (p.action === 'catalog.portion') {
        route='/catalog/portion';d={...d,values:v};
    }
    else if (p.action.startsWith('catalog.')) {
        route = '/catalog';
        d = {
            ...d, kind: p.action.split('.')[1], values: v
        };
    }
    else if (p.action === 'inventory.adjust') {
        route = '/inventory/adjust';
        d = { ...d, ...v };
    }
    else if (p.action === 'penalty.void') {
        route = '/penalties/void';
        d = { ...d, ...v };
    }
    else if (p.action === 'day.close') {
        route = '/days/close';
        d = {
            ...d, day_id: d.id, confirm: true, ...v
        };
    }
    else if (p.action === 'payment.refund' || p.action === 'payment.tender') {
        route = '/adjustments';
        d = {
            ...d, payment_id: d.id, kind: p.action === 'payment.refund' ? 'full_refund' : 'tender_correction', ...v
        };
    }
    else if (p.action === 'payment.edit') {
        route = '/payments/edit';
        d = {
            ...d, ...v, merchant_verified: v.method === 'cash'
        };
    }
    else {
        route = '/governance/execute';
        d = { approval_id: Number(id) };
    }
    dialog('Execute approved change', `<div class="record-note"><strong>${esc(actionLabel(p.action))}</strong><p>Proposal #${id}</p></div>${describePayload(p.action==='discount.identity'?v.summary||{action:'Independently reviewed identity check'}:v)}${p.action==='discount.identity'?'':`<details class="record-disclosure"><summary>Technical payload</summary><pre class="json-view">${esc(JSON.stringify(v, null, 2))}</pre></details>`}<div class="notice">The server rechecks the target version, signer access, expiry and exact payload before saving. A refund reservation does not itself return funds.</div>${p.action === 'payment.edit' && v.method !== 'cash' ? check('merchant_verified', 'I verified the actual corrected merchant-side payment.') : ''}`, async (extra) => {
        const r = await api(route, { ...d, ...extra });
        toast(r.message || 'Approved operation completed.');
        await approvals();
    }, 'Execute');
}
async function adjustments() {
    cache.adjustments_page = pageData(await api('/adjustments?' + queryString(browsing.adjustments)));
    cache.adjustments = cache.adjustments_page.items;
    $('#content').innerHTML = title('Payment adjustments', 'Review payment-method corrections and retained adjustment history.') + `<p class="hint">New refunds are deferred. Existing refund records remain visible, and owners can reconcile an outcome already in progress. Payment-method corrections start from the paid order.</p>${queueTabs('adjustments', browsing.adjustments.view)}<section class="card">${pager(cache.adjustments_page, 'adjustments')}${table(['Adjustment', 'Payment', 'Kind', 'Net amount', 'State', 'Actions'], cache.adjustments.map(x => ['#' + x.id, '#' + x.payment_id, esc(x.kind.replaceAll('_', ' ')), money(x.amount), badge(x.status), `<div class="actions">${x.kind !== 'full_refund' && x.status === 'reserved' && (can('owner') || Number(x.recorded_by) === Number(state.user.id)) ? btn('Begin settlement', 'adjust-settling', x.id) : ''}${((x.status === 'settling' && (can('owner') || Number(x.recorded_by) === Number(state.user.id))) || (x.status === 'reconciliation_required' && can('owner'))) ? btn('Record settled', 'adjust-settled', x.id) : ''}${x.status === 'settling' && (can('owner') || Number(x.recorded_by) === Number(state.user.id)) ? btn('Outcome uncertain', 'adjust-uncertain', x.id) : ''}${['reserved', 'reconciliation_required'].includes(x.status) && can('owner') ? btn('Verified no settlement', 'adjust-failed', x.id) : ''}</div>`]))}</section>`;
}
function adjustmentProposal(paymentId, tender = false, supplied = null) {
    if(!tender)throw new Error('New refunds are deferred in this release.');
    const p = supplied || cache.order?.payment;
    if (!p || Number(p.id) !== Number(paymentId))
        throw new Error('Open the paid record first.');
    dialog(tender ? 'Correct payment method' : 'Request a full refund', `<div class="notice">Net settled amount: <strong>${money(p.settled_amount)}</strong>. Original tender: ${money(p.amount_paid)}. A payment-method correction keeps the original sale amount.</div>${tender ? select('to_method', 'Corrected method', [['cash', 'Cash'], ['gcash', 'GCash'], ['card', 'Card']].filter(x => x[0] !== p.method)) : ''}${field('reason', 'Reason and verified evidence', 'text', '', 'required maxlength="255"')}`, async (d) => {
        await proposal(tender ? 'payment.tender' : 'payment.refund', p.id, p.record_version, { amount: fixed(p.settled_amount), ...(tender ? { to_method: d.to_method } : {}) }, d.reason);
        page = 'approvals';
        await renderPage();
    }, 'Request independent approval');
}
function adjustmentTransition(id, status) {
    const a = cache.adjustments.find(x => Number(x.id) === Number(id));
    dialog('Record adjustment outcome', `<p>Adjustment #${id} · ${money(a.amount)} · ${badge(status)}</p><div class="notice">${status === 'settling' ? 'Begin the approved payment-method correction once. Reconcile an uncertain outcome before retrying.' : status === 'reconciliation_required' ? 'The result is unknown. Keep the hold until a business owner verifies the actual settlement.' : 'Confirm the real outcome from cash or merchant evidence. This does not automatically return prepared food to inventory.'}</div>${['settled', 'failed'].includes(status) ? field('settlement_reference', 'Unique cash/merchant evidence reference', 'text', '', 'required') + check('verified', 'I verified the actual settlement outcome.') : ''}`, async (d) => {
        await api('/adjustments/status', {
            ...d, id: Number(id), version: Number(a.record_version), status
        });
        toast('Adjustment state updated.');
        await adjustments();
    }, 'Confirm outcome');
}
async function reports() {return mountReports({api,esc,money,stock,field,select,check,dialog,toast,can,state,openDay:actions['day-open'],previewDay:dayPreview,onDaysLoaded:days=>{cache.days=days;}});}
async function dayPreview(id, draft = null) {
    const r=await api('/days/preview?id='+id),cached=(cache.days||[]).find(x=>Number(x.id)===Number(id));
    const d=r.current_day||cached;
    if(!d)throw new Error('Reload the business-day list before opening this day.');
    if(cached&&r.current_day)Object.assign(cached,r.current_day);
    cache.close=r;
    const open=d.status==='open',blockers=open?(r.operational_blockers||[]):[],canClose=open&&!blockers.length;
    const destinations={TABLE_VISITS:['tables','Tables & dining'],REGULAR_KITCHEN:['kitchen','Food & drinks'],PENDING_ORDERS:['orders','Unpaid orders'],DINING_GROUPS:['sessions','Unli diners'],INITIAL_KITCHEN:['kitchen','Kitchen'],REFILL_KITCHEN:['kitchen','Kitchen'],UNPAID_PENALTIES:['penalties','Leftover charges']};
    const nextSteps=[...new Map(blockers.filter(b=>destinations[b.code]).map(b=>[destinations[b.code][0],destinations[b.code]])).values()];
    const blockerNotice=blockers.length?'<section class="notice" id="closing-blockers"><h3>Finish these before closing</h3><ul>'+blockers.map(b=>'<li>'+esc(b.message)+' <strong>('+Number(b.count)+')</strong></li>').join('')+'</ul><div class="actions">'+nextSteps.map(([dest,label])=>btn(label,'closing-task',dest)).join('')+'</div></section>':'';
    const refreshed=draft?'<p class="notice">'+(open?'Latest figures loaded. Your cash count and explanation are kept. Review the figures and confirm again.':'This day has already been closed. The saved closing record is shown below.')+'</p>':'';
    dialog('Business day '+d.business_date,refreshed+blockerNotice+table(['Measure','Amount'],[['Food sales',money(r.food_sales)],['Leftover-charge collections',money(r.penalty_collections)],...(Number(r.refunds)?[['Historical refunds',money(r.refunds)]]:[]),['Net cash movement',money(r.methods.cash)],['Expected drawer cash',money(r.expected_cash)],...(!open?[['Counted cash',money(r.counted_cash)],['Variance',money(r.variance)]]:[])])+ '<p class="hint">Includes opening float and net cash. Change returned to customers is excluded.</p>'+ (open?'<button type="button" class="quiet" data-closing-refresh>Refresh figures</button>':'')+(canClose?field('counted_cash','Physically counted drawer cash','text',draft?.counted_cash??'','required inputmode="decimal"')+'<p class="hint" id="close-variance"></p>'+field('variance_reason','Variance explanation','text',draft?.variance_reason??'','maxlength="255"')+check('confirm','I completed the physical count and reviewed these business-day figures.') : !open?'<p class="notice">This is the saved closing snapshot.</p>':''),canClose?async x=>{
        if(!x.confirm)throw new Error('Confirm the physical count and review before continuing.');
        const counted=centsFromText(x.counted_cash);
        if(counted===null)throw Object.assign(new Error('Enter a valid nonnegative cash amount with up to two decimals.'),{fields:{counted_cash:'Enter the actual drawer count with up to two decimal places.'}});
        const payload={counted_cash:fixed(counted),variance_reason:x.variance_reason.trim(),snapshot_hash:r.snapshot_hash};
        try{
            if(counted!==Number(r.expected_cash)){
                if(!payload.variance_reason)throw Object.assign(new Error('Explain the cash difference for the owner to review.'),{fields:{variance_reason:'Explain why the drawer differs from the expected cash.'}});
                await proposal('day.close',Number(id),d.record_version,payload,payload.variance_reason);
                toast('Cash difference sent for owner approval. The day remains open.');page='approvals';await renderPage();
            }else{
                const result=await api('/days/close',{day_id:Number(id),version:Number(d.record_version),confirm:true,...payload});toast(result.message||'Business day closed.');await reports();
            }
        }catch(error){
            if(['STALE_REPORT','STALE_RECORD','DAY_CLOSED','OPERATIONS_PENDING'].includes(error.code)){
                const submit=$('button[type=submit]',modal);submit.disabled=true;submit.dataset.preserveDisabled='true';error.message+=' Refresh the figures before confirming again.';error.focusTarget=$('[data-closing-refresh]',modal);
            }
            throw error;
        }
    }:null,'Close business day');
    $('[data-closing-refresh]',modal)?.addEventListener('click',async event=>{
        const button=event.currentTarget;if(button.disabled)return;button.disabled=true;
        const kept={counted_cash:$('[name=counted_cash]',modal)?.value??draft?.counted_cash??'',variance_reason:$('[name=variance_reason]',modal)?.value??draft?.variance_reason??''};
        try{await dayPreview(id,kept);}catch(error){const message=$('.form-error',modal);message.textContent=error.message;message.focus();}finally{if(button.isConnected)button.disabled=false;}
    });
    if(canClose){
        $('[name=confirm]',modal).required=true;
        const update=()=>{const value=centsFromText($('[name=counted_cash]',modal).value),different=value!==null&&value!==Number(r.expected_cash);$('#close-variance',modal).textContent=value===null?'Enter the amount you actually counted.':different?'Difference: '+money(value-Number(r.expected_cash))+'. Explain it for owner approval.':'The drawer balances. Review and confirm to close.';$('[name=variance_reason]',modal).required=different;$('button[type=submit]',modal).textContent=different?'Request approval for cash difference':'Close business day';};
        $('[name=counted_cash]',modal).addEventListener('input',update);update();
    }
}

async function users() {return mountStaff({root:$('#content'),api,toast,reauthenticate:ensureFreshFactor,onSignedOut:message=>lockWorkspace(message||'Sign in again.')});}
function userChange(){return users();}
function invite(){toast('Employees can choose Create employee account on the sign-in page.');return users();}
function inviteOwner(){toast('The first owner is set up from the homepage using the configured business email.');return users();}
function registrationReview(){return users();}
function assistedProposal(){toast('Staff recover their own accounts through Forgot your password. An owner cannot set another employee’s password.');}
async function account() {return mountAccount({root:$('#content'),api,toast,onSignedOut:message=>lockWorkspace(message || 'Sign in again.'),onUpdated:async()=>{state=await api('/state');}});}
async function paymentSettings() {return mountPaymentSettings({root:$('#content'),api,esc,toast,reauthenticate:ensureFreshFactor});}
function passwordChange(){return account();}
function emailChange(){return account();}
function factorChange(retireId = null) {
    dialog(retireId ? 'Verify hardware key retirement' : state.user.is_owner ? 'Verify hardware replacement' : 'Prepare owner hardware keys', field('current_password', 'Current password', 'password', '', 'required autocomplete="current-password"') + factorFields()  + `<p class="hint">${retireId ? 'Two verified owner credentials must remain.' : state.user.is_owner ? 'Existing sessions will end. Complete replacement-factor enrollment immediately.' : 'Verify your email and enroll two eligible hardware keys. Your profile remains Lead Operator until both owners approve promotion.'}</p>`, async (d) => {
        const epoch = authEpoch;
        const factor = d.recovery_code ? { recovery_code: d.recovery_code } : await factorFrom(d, 'factor_change');
        const request = await api('/account/factor-request', { current_password: d.current_password, factor });
        let grant = null;
        dialog('Email verification', field('code', 'Code sent to your verified email', 'text', '', 'required inputmode="numeric" maxlength="8"') + (retireId ? factorFields() : ''), async (x) => {
            if (!grant) {
                const g = await api('/auth/verify-email', { challenge_id: request.challenge_id, code: x.code });
                grant = g.proof;
            }
            try {
                if (retireId) {
                    await api('/account/key-revoke', {
                        proof: grant, authenticator_id: Number(retireId), factor: await factorFrom(x, 'owner_key_remove')
                    });
                    await boot();
                }
                else {
                    await api('/account/factor-enroll', { proof: grant });
                    await enrollment();
                }
            }
            catch (error) {
                if (error.uncertain && epoch === authEpoch) {
                    const current = await api('/state', undefined, { background: true });
                    if (['factor_enrollment', 'assisted_enrollment'].includes(current.scope)) {
                        state = current;
                        modal.close();
                        await enrollment();
                        return;
                    }
                }
                // Keep a verified grant in this flow; a transient failure must not re-use its consumed email code.
                throw error;
            }
        }, retireId ? 'Retire key' : 'Begin enrollment');
    }, 'Send verification');
}
async function security() {
    const d = await api('/security?' + queryString(browsing.audit));
    $('#content').innerHTML = title('Security evidence', 'Application permissions do not make a server-root compromise impossible. Retain independent audit checkpoints.') + `<div class="stats"><div class="stat"><label>Audit events</label><strong>${d.state.audit_sequence}</strong><small>HMAC chained in application storage</small></div><div class="stat"><label>Owner setup</label><strong>${d.state.bootstrap_complete ? 'Sealed' : 'Pending'}</strong><small>Private bootstrap ceremony</small></div></div><section class="card"><h2>Email transport queue</h2>${table(['Purpose', 'Status', 'Count'], d.mail.map(x => [esc(x.purpose), badge(x.status), esc(x.count)]))}<p class="hint">Accepted means SMTP accepted the message, not that it reached the inbox. Consult the business-owned provider dashboard for delivery and bounces.</p></section><section class="card"><h2>Audit event history</h2>${d.audit_page ? pager(d.audit_page, 'audit') : ''}${table(['Event', 'Actor', 'Action', 'Target', 'Time'], d.audit.map(x => [esc(x.id), x.actor_id ? '#' + x.actor_id : 'System', esc(x.action), esc(x.target), esc(date(x.created_at))]))}</section>`;
}
function discountDefinition(id = 0) {
    const current = id ? cache.menu.discounts.find(x => Number(x.id) === Number(id)) : null;
    const kind = current?.kind || 'percentage';
    dialog(current ? 'Propose discount edit' : 'Propose a discount', field('name', 'Discount name', 'text', current?.name || '', 'required') + select('kind', 'Computation', [['percentage', 'Percentage'], ['fixed', 'Fixed PHP amount'], ['senior', 'Senior Citizen'], ['pwd', 'PWD']], kind) + field('value', 'Discount value', 'text', current ? fixed(current.value) : '0', 'required inputmode="decimal"') + '<p class="hint" id="discount-unit"></p>' + select('status', 'Availability', ['active', 'inactive'], current?.status || 'active') + field('reason', 'Reason', 'text', '', 'required'), async (d) => {
        const { reason, ...values } = d;
        const cents = centsFromText(values.value);
        if (cents === null)
            throw new Error('Enter a nonnegative value with at most two decimals.');
        if (values.kind !== 'fixed') {
            if (cents > 10000)
                throw new Error('A percentage cannot exceed 100%.');
            values.value = cents;
        }
        await proposal('catalog.discount', current?.id || 0, current?.record_version || 0, values, reason);
        page = 'approvals';
        await renderPage();
    }, 'Request owner approval');
    const update = () => {
        const k = $('[name=kind]', modal).value;
        const fixedAmount = k === 'fixed';
        $('#discount-unit', modal).textContent = fixedAmount ? 'Enter a Philippine peso amount.' : 'Enter a normal percentage, for example 20 for 20%. Senior Citizen and PWD definitions require 20%.';
        const input = $('[name=value]', modal);
        input.readOnly = ['senior', 'pwd'].includes(k);
        if (input.readOnly)
            input.value = '20';
    };
    $('[name=kind]', modal).addEventListener('change', update);
    update();
}
// Operator workflows, with request identities kept in memory for one signed-in session.
async function allSelectionPages(path) {
    const rows = [];
    for (let n = 0; n < 100; n++) {
        const p = pageData(await api(path + (path.includes('?') ? '&' : '?') + 'page=' + n + '&page_size=100'));
        rows.push(...p.items);
        if (!p.has_more)
            return rows;
    }
    throw new Error('Too many selectable records. Narrow the operational queue before continuing.');
}
async function paymentComplete(result) {
    const owner=authEpoch,navigation=startView();
    modal.close();
    modal.innerHTML = '';
    toast('Payment recorded. Change: ' + money(result.change));
    // The write has committed. Keep that outcome visible even if a later read fails.
    const savedState=loading=>{
        const content=$('#content');if(!content)return;
        content.innerHTML=title('Payment recorded','This payment is saved. Do not collect it again.')+
            `<section class="card payment-result"><div class="notice success" role="status"><strong>Payment #${esc(result.payment_id)} is saved.</strong><p>Change to give: ${money(result.change)}</p></div><p data-payment-copy-status>${loading?'Preparing the customer copy…':'The customer copy could not be opened. Retry the saved copy when the connection is ready.'}</p><div class="actions">${loading?'':btn('Retry customer copy','invoice-retry',result.payment_id,'primary')}${btn('Order history','go-orders')}</div></section>`;
        const heading=$('#content h1');if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
    };
    const current=()=>owner===authEpoch&&navigation===viewEpoch;
    savedState(Boolean(result.invoice));
    if(result.invoice){
        try{await receipt(result.invoice.invoice_id,result.invoice.qr_secret);}
        catch(error){
            if(!current()||isAccessError(error)||error.code==='STALE_RESPONSE')throw error;
            savedState(false);
            toast('Payment is saved. Retry only its customer copy.',true);
        }
    }
    if(!current())return;
    if(result.dining_session?.roster_required&&!result.dining_session.roster_registered){
        try{await registerDiners(result.dining_session.session_id);}
        catch(error){
            if(!current()||isAccessError(error)||error.code==='STALE_RESPONSE')throw error;
            $('#content')?.insertAdjacentHTML('afterbegin',`<section class="notice payment-next-step" role="status"><div><strong>Payment is saved. Diner names are still needed.</strong><p>Register each diner before the kitchen hands over the first serving.</p></div>${btn('Register diner names','diner-register',result.dining_session.session_id)}</section>`);
            toast('Payment is saved. Register the diners when the connection is ready.',true);
        }
    }
}
async function saveCart() {
    if (cartSaving)
        return;
    if (!cart.length && !cartAttempt)
        throw new Error('Add at least one menu item.');
    const epoch = authEpoch;
    if (!cartAttempt && cart.some(x=>Number(x.student_rate) && !x.options?.student_verified)) {
        dialog('Confirm student package eligibility', '<p>Check current student evidence for every participant charged a student rate in this order. No ID photo or number is stored here.</p>'+check('student_verified','I verified student eligibility for every student-rate participant.'), async d=>{
            if(!d.student_verified)throw new Error('Verify student eligibility or choose the regular package.');
            cart.forEach(x=>{if(Number(x.student_rate))x.options={...(x.options||{}),student_verified:true};});
            modal.close();await saveCart();
        },'Confirm and save order');
        return;
    }
    if(!cartAttempt){
        const people=cart.filter(x=>Number(x.is_unli)).reduce((n,x)=>n+x.quantity,0);
        if(people&&!cartTableId)throw new Error('Select a dining table for the Unli order.');
        if(people&&!validFlavorChoices(cartFirstFlavors,people)){await chooseCartFirstFlavors(true);return;}
    }
    cartSaving = true;
    cartAttempt ??= { payload: { items: cart.map(x => ({ menu_item_id: Number(x.id), quantity: x.quantity, options:x.options||{} })), table_id:cartTableId||null,visit_id:cartVisitId||null,first_flavors:cartFirstFlavors,service_note:cartServiceNote,submission_key: key() }, uncertain: false };
    if (page === 'pos')
        renderPos();
    try {
        let saved = null;
        if (cartAttempt.uncertain) {
            const status = await api('/orders/status', { submission_key: cartAttempt.payload.submission_key });
            if (status.found)
                saved = status;
        }
        saved ??= await api('/orders', cartAttempt.payload);
        if (epoch !== authEpoch)
            return;
        cart = [];cartFirstFlavors=[];cartServiceNote='';cartTableId=0;cartVisitId=0;
        cartAttempt = null;
        cartOpen = false;
        cartSaving = false;
        page = 'orders';
        shell();
        $('#content').innerHTML=title('Order saved','Review its total before collecting payment.')+
            `<section class="card payment-result"><div class="notice success" role="status">Order #${esc(saved.id)} is saved.</div><p>Open this saved order to review its items and amount.</p><div class="actions">${btn('Open saved order','order-open',saved.id,'primary')}${btn('Order history','go-orders')}</div></section>`;
        try{
            await orderDetail(saved.id);
            toast('Order saved. Review its total before payment.');
        }catch(error){
            if(epoch!==authEpoch||isAccessError(error)||error.code==='STALE_RESPONSE')throw error;
            toast('Order #'+saved.id+' is saved. Reopen its details when the connection is ready.',true);
            const heading=$('#content h1');if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
        }
    }
    catch (error) {
        if (epoch === authEpoch) {
            if (error.uncertain)
                cartAttempt.uncertain = true;
            else if (error.code !== 'REAUTH_REQUIRED' && !cartAttempt?.uncertain)
                cartAttempt = null;
            cartSaving = false;
            if (page === 'pos' && ['normal','pos'].includes(state.scope))
                renderPos();
        }
        throw error;
    }
    finally {
        if (epoch === authEpoch)
            cartSaving = false;
    }
}
function cartMutable() {
    if (cartSaving || cartAttempt?.uncertain) {
        toast('Finish checking the saved order before changing this cart.', true);
        return false;
    }
    return true;
}
async function navigate(destination, options = {}) {
    if (pendingWrites || cartSaving) {
        toast('Wait for the current operation to finish.', true);
        return;
    }
    if (cartAttempt?.uncertain) {
        toast('Check the saved order from this cart before leaving it.', true);
        return;
    }
    closeNavigation();
    cartOpen = false;
    if(destination==='sessions'&&options.sessionsTableId!==undefined){
        browsing.sessions={page:0,view:'active',...(Number(options.sessionsTableId)?{table_id:Number(options.sessionsTableId)}:{})};
    }
    page = destination;
    await renderPage();
    window.scrollTo(0, 0);
    const heading = $('#content h1');
    if (heading) {heading.tabIndex = -1; heading.focus({preventScroll:true});}
}
async function browse(scope, delta = 0, view = null) {
    if (!browsing[scope])
        return;
    if (view !== null) {
        browsing[scope].view = view;
        browsing[scope].page = 0;
    }
    else
        browsing[scope].page = Math.max(0, browsing[scope].page + delta);
    await renderPage();
}
async function paymentEditProposal(paymentId) {
    const p = cache.order?.payment;
    if (!p || Number(p.id) !== Number(paymentId))
        throw new Error('Open the corresponding paid order.');
    if (cache.order.invoice)
        throw new Error('This invoice is already issued. Request a financial adjustment instead.');
    dialog('Request pre-invoice payment correction', `<div class="notice">Payment #${p.id}: ${money(p.settled_amount)} net. This does not change the food sale. An issued invoice or closed business day blocks this operation.</div>` + select('method', 'Corrected method', [['cash', 'Cash'], ['gcash', 'GCash'], ['card', 'Card']], p.method) + field('amount', 'Corrected tender / exact verified amount', 'text', fixed(p.amount_paid), 'required inputmode="decimal"') + field('merchant_reference', 'Corrected merchant reference (noncash)', 'text', '', 'maxlength="100"') + field('reason', 'Reason and evidence', 'text', '', 'required maxlength="255"'), async (d) => {
        const n = centsFromText(d.amount);
        if (n === null || n < Number(p.settled_amount) || (d.method !== 'cash' && n !== Number(p.settled_amount)))
            throw new Error('Corrected cash must cover the sale; noncash must equal the exact settlement.');
        if (d.method !== 'cash' && !d.merchant_reference.trim())
            throw new Error('Enter the verified merchant reference.');
        await proposal('payment.edit', p.id, p.record_version, {
            method: d.method, amount: fixed(n), merchant_reference: d.method === 'cash' ? '' : d.merchant_reference.trim()
        }, d.reason);
        page = 'approvals';
        await renderPage();
    }, 'Request independent approval');
}
async function categoryList() {
    cache.inventory = await api('/inventory');
    dialog('Inventory categories', table(['Category', 'Description', 'State', 'Action'], cache.inventory.categories.map(c => [esc(c.name), esc(c.description), badge(c.status), btn('Edit', 'category-edit', c.id)])) + btn('Create category', 'category-new'), null);
}
function categoryEdit(id) {
    const c = cache.inventory.categories.find(x => Number(x.id) === Number(id));
    if (!c)
        throw new Error('Reload the category list.');
    dialog('Edit inventory category', field('name', 'Category name', 'text', c.name, 'required') + field('description', 'Description', 'text', c.description || '') + select('status', 'State', ['active', 'inactive'], c.status) + '<p class="hint">A category with active items cannot be deactivated.</p>', async (d) => {
        await api('/categories', {
            ...d, id: Number(id), version: Number(c.record_version)
        });
        await inventory();
        toast('Category updated.');
    });
}

function closeCart() {
    cartOpen = false;
    if (page === 'pos')
        renderPos();
    $('.mobile-cart-bar [data-act=cart-open]')?.focus();
}
const actions = {
    'boot': boot,
    'login': authLogin,
    'register': authRegister,
    'resume-enrollment': resumeEnrollment,
    'forgot': authForgot,
    'assisted': authAssisted,
    'close-modal': closeDialog,
    'reauth': reauth,
    'owner-security': ownerSecurity,
    'nav': () => $('.sidebar')?.classList.contains('open') ? closeNavigation() : openNavigation(),
    'logout': async () => {
        if (pendingWrites || cartSaving) {
            toast('Wait for the current save to finish.', true);
            return;
        }
        if (['normal','pos'].includes(state.scope) && !confirm('Lock or sign out? Unsaved drafts will be cleared.'))
            return;
        lockWorkspace('Signing out...', false);
        const epoch = authEpoch;
        const buttons = $$('button', root);
        buttons.forEach(b => b.disabled = true);
        try {
            await api('/auth/logout', {}, { background: true });
            notifyAccessChange();
            await boot();
            toast('Signed out.');
        }
        catch (error) {
            if (epoch === authEpoch) {
                authFrame('This register is locked.', 'The server has not confirmed sign-out. Reconnect and retry before sharing this device.', '<button class="primary" data-act="logout">Retry sign-out</button>');
                toast('The screen is locked, but the server did not confirm logout. Reconnect and sign out before sharing this device.', true);
            }
        }
        finally {
            buttons.forEach(b => b.disabled = false);
        }
    },
    'login-hardware': async () => {
        const r = await webProof('login');
        await api('/auth/mfa', r);
        await boot();
    },
    'enroll-totp': beginTotp,
    'enroll-hardware': async () => {
        const proof = await webProof('enroll', true);
        const label = prompt('Label this hardware credential (e.g. primary or spare)', 'Hardware key');
        if (!label)
            return;
        await api('/auth/webauthn-register', { ...proof, label });
        toast('Hardware credential enrolled. Add a separate spare when required.');
    },
    'enroll-finish': async () => {
        const r = await api('/auth/enroll-complete', {});
        toast(r.message);
        if (state.user?.is_owner) {
            $('#enroll-details').innerHTML = '<div class=notice>After both owners finish enrollment, review the joint manifest and record your hardware-authenticated consent. The local sealing step still follows.</div>' + btn('Review owner manifest', 'owner-consent', '', 'primary');
        }
        else {
            await api('/auth/logout', {});
            authLogin();
        }
    },
    'resend-email': async () => {
        if (!flow.request)
            throw new Error('Return to the original form to request another code.');
        const r = await api(flow.request.path, flow.request.data);
        flow.challenge_id = r.challenge_id;
        toast(r.message);
        emailStep();
    },
    'refresh': renderPage,
    'new-order': () => navigate('pos'),
    'go-orders': () => navigate('orders'),
    'go-sessions': () => navigate('sessions',{sessionsTableId:0}),
    'go-kitchen': () => navigate('kitchen'),
    'go-reports': () => navigate('reports'),
    'cart-add': addCartItem,
    'cart-plus': id => {
        if(!cartMutable())return;
        const line=cart.find(x=>x.cart_key===id);if(!line)return;
        if(line.quantity>=MAX_CART_LINE_QUANTITY){toast('Each menu and flavor line can contain at most 1,000 items.',true);return;}
        line.quantity++;
        if(Number(line.student_rate))line.options={...(line.options||{}),student_verified:false};
        cartAttempt=null;renderPos();
    },
    'cart-minus': id => {
        if(!cartMutable())return;
        const line=cart.find(x=>x.cart_key===id);if(!line)return;
        line.quantity--;cart=cart.filter(x=>x.quantity>0);
        if(!cart.some(x=>Number(x.is_unli)))cartFirstFlavors=[];
        cartAttempt=null;renderPos();
    },
    'cart-clear': () => {
        if (!cartMutable())
            return;
        if (!cart.length || confirm('Clear this unsaved order?')) {
            cart = [];cartFirstFlavors=[];cartServiceNote='';
            cartAttempt = null;
            renderPos();
        }
    },
    'cart-save': saveCart,
    'order-open': orderDetail,
    'order-search': async () => {
        const f = $('#order-filters');
        if(!validateForm(f))return;
        const d = dataOf(f);
        if(d.order_from&&d.order_to&&d.order_from>d.order_to){setFieldError($('[name=order_to]',f),'Choose an end date on or after the start date.');$('[name=order_to]',f).focus();return;}
        browsing.orders = {
            page: 0, id: d.order_search, status: d.order_status, from: d.order_from, to: d.order_to
        };
        await renderPage();
    },
    'order-edit': id => orderEditDialog(id, false),
    'order-cancel': id => orderEditDialog(id, true),
    'checkout': checkout,
    'discount': discountDialog,
    'buyer-details': buyerDialog,
    'invoice-retry': async (id) => {
        const r = await api('/invoices', { payment_id: Number(id) });
        await receipt(r.invoice_id, r.qr_secret);
    },
    'print': () => window.print(),
    'qr-rotate': id => dialog('Create a new receipt QR', '<p>This creates a new customer link. Any receipt link previously shared for this transaction will stop working.</p><p class="hint">The saved receipt and sale remain unchanged.</p>', async()=>{
        const r=await api('/invoices/qr',{id:Number(id)});await renderQr(r.qr_secret);toast('New receipt QR ready.');
    },'Create new receipt link'),
    'receipt-qr-retry': ()=>cache.receiptQrSecret?renderQr(cache.receiptQrSecret):Promise.reject(new Error('Create a receipt QR first.')),
    'initial-flavors': id => flavorForm(id, true),
    'refill-add': refillKindDialog,
    'refill-history': refillHistory,
    'session-end': id => sessionTransition(id, 'end'),
    'session-release': id => sessionTransition(id, 'release'),
    'batch-prep': id => batchTransition(id, 'in_progress'),
    'batch-ready': id => batchTransition(id, 'ready'),
    'batch-cancel': id => batchTransition(id, 'cancelled'),
    'initial-served': dinerHandoff,
    'refill-prep': id => refillTransition(id, 'in_progress'),
    'refill-complete': id => refillTransition(id, 'completed'),
    'refill-cancel': id => refillTransition(id, 'cancelled'),
    'penalty-new': penaltyNew,
    'penalty-pay': id => checkout(id, 'penalty'),
    'penalty-void': id => {
        const p = cache.penalties.find(x => Number(x.id) === Number(id));
        dialog('Request penalty void', field('reason', 'Why should this unpaid assessment be voided?', 'text', '', 'required'), async (d) => {
            await proposal('penalty.void', p.id, p.record_version, { confirm: true }, d.reason);
            page = 'approvals';
            await renderPage();
        }, 'Request approval');
    },
    'stock-new': () => inventoryForm('create'),
    'stock-receive': () => inventoryForm('receive'),
    'stock-count': id => inventoryCount(Number(id)),
    'stock-use': id => inventoryUse(Number(id||0)),
    'stock-edit': id => inventoryForm('edit', id),
    'stock-adjust': id => inventoryForm('adjust', id),
    'stock-reconcile': async () => {
        const r = await api('/inventory/reconcile');
        dialog('Inventory ledger check', r.length ? table(['Item', 'Stored stock', 'Ledger stock'], r.map(x => [esc(x.name), stock(x.current_stock), stock(x.ledger_stock)])) : '<div class="notice success">All stored balances match their recorded movements.</div>', null);
    },
    'category-new': () => dialog('Create inventory category', field('name', 'Category name', 'text', '', 'required') + field('description', 'Description'), async (d) => {
        await api('/categories', d);
        await inventory();
    }),
    'supplier-new': () => dialog('Create supplier', field('name', 'Supplier name', 'text', '', 'required') + field('contact', 'Contact number') + field('address', 'Address'), async (d) => {
        await api('/suppliers', d);
        await inventory();
    }),
    'menu-new': () => menuForm(),
    'menu-edit': menuForm,
    'menu-category-new':()=>menuCategoryForm(),
    'menu-category-edit':menuCategoryForm,
    'portion-edit':portionForm,
    'discount-new': discountDefinition,
    'flavor-new': (family='wing') => dialog('Create flavor', field('name', 'Flavor name', 'text', '', 'required') + select('family','Food family',[['wing','Wings'],['heat','Extreme Heat wings'],['fries','Fries']],family) + field('spice_level', 'Spice indicator (0–10)', 'number', '0', 'min="0" max="10" required'), async (d) => {
        await api('/flavors', d);
        await catalog();
    }),
    'flavor-status': async (id) => {
        const f = cache.flavors.find(x => Number(x.id) === Number(id));
        await api('/flavors', {
            id: Number(id), version: Number(f.record_version), status: f.status === 'available' ? 'unavailable' : 'available'
        });
        await catalog();
    },
    'table-new': () => dialog('Create dining table', field('table_number', 'Unique table number', 'number', '', 'min="1" required'), async (d) => {
        await api('/tables', d);
        await catalog();
    }),
    'approval-review': reviewApproval,
    'approval-execute': executeProposal,
    'refund': id => adjustmentProposal(id, false),
    'tender-correction': id => adjustmentProposal(id, true),
    'adjust-settling': id => adjustmentTransition(id, 'settling'),
    'adjust-settled': id => adjustmentTransition(id, 'settled'),
    'adjust-uncertain': id => adjustmentTransition(id, 'reconciliation_required'),
    'adjust-failed': id => adjustmentTransition(id, 'failed'),
    'day-open': () => dialog('Open today’s business day', field('opening_float', 'Opening cash float', 'text', '0.00', 'required inputmode="decimal"') + '<p class="hint">The server uses the cafe date in Asia/Manila. Opening float is not revenue.</p>', async (d) => {
        await api('/days/open', d);
        toast('Business day opened.');
        await reports();
    }, 'Open day'),
    'day-preview': dayPreview,
    'closing-task': async dest => {
        if (!['orders','tables','sessions','kitchen','penalties'].includes(dest)) return;
        closeDialog();
        page = dest;
        await renderPage();
    },
    'user-change': userChange,
    'invite': invite,
    'invite-owner': inviteOwner,
    'registration-review': registrationReview,
    'user-recovery': assistedProposal,
    'user-hold': id => dialog('Temporary incident quarantine', field('reason', 'Incident reason', 'text', '', 'required') + '<div class="notice">A maximum 30-minute hold; at most three targets per Business Owner in a rolling 30-minute window. No repeat hold on the same target within 24 hours. Owners cannot be targeted here.</div>', async (d) => {
        await api('/users/quarantine', { staff_id: Number(id), reason: d.reason });
        toast('Temporary quarantine recorded; owners notified.');
        await users();
    }, 'Apply temporary hold'),
    'user-clear': id => dialog('Clear temporary quarantine', '<p>Clearing a temporary hold does not reactivate an inactive account.</p>', async () => {
        await api('/users/clear-quarantine', { staff_id: Number(id) });
        await users();
    }, 'Clear hold'),
    'password-change': passwordChange,
    'email-change': emailChange,
    'factor-change': () => factorChange(),
    'owner-key-retire': id => factorChange(id),
    'revoke-session': async (id) => {
        await api('/account/revoke-session', { id: Number(id) });
        toast('Session revoked.');
        await boot();
    },
    'nav-close': closeNavigation,
    'cart-open': () => {
        cartOpen = true;
        renderPos();
        $('.cart-close')?.focus();
    },
    'cart-close': closeCart,
    'order-reset': async () => {
        browsing.orders = {
            page: 0, id: '', status: '', from: '', to: ''
        };
        await renderPage();
    },
    'page-next': scope => browse(scope, 1),
    'page-back': scope => browse(scope, -1),
    'queue-view': value => {
        const [scope, view] = value.split(':');
        return browse(scope, 0, view);
    },
    'payment-edit': paymentEditProposal,
    'penalty-refund': async (id) => {
        const r = await api('/penalty?id=' + id);
        if (!r.payment)
            throw new Error('This penalty has not been paid.');
        adjustmentProposal(r.payment.id, false, r.payment);
    },
    'category-list': categoryList,
    'category-edit': categoryEdit,
    'receipt-token': receiptToken,
    'receipt-retry': () => receiptRetryToken ? receiptToken(receiptRetryToken) : receiptEntry()
};
// Keep button visibility a convenience, never a replacement for server authorization.
modal.addEventListener('cancel', event => {
    event.preventDefault();
    closeDialog();
});
modal.addEventListener('close', () => {
    if (!modal.open) {
        modal.innerHTML = '';
        modal.dataset.busy = 'false';
        modal.dataset.uncertain = 'false';
        if(dialogReturnFocus?.isConnected)dialogReturnFocus.focus({preventScroll:true});
        else {const heading=$('#content h1');if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}}
        dialogReturnFocus=null;
    }
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !document.querySelector('dialog[open]')) {
        if ($('.sidebar.open')) {
            event.preventDefault();
            closeNavigation();
        }
        else if (cartOpen) {
            event.preventDefault();
            closeCart();
        }
    }
    if (event.key === 'Tab' && cartOpen && matchMedia('(max-width:600px)').matches && !document.querySelector('dialog[open]')) {
        const controls = $$('button:not([disabled]),input:not([disabled]):not([type=hidden]),select:not([disabled]),textarea:not([disabled]),a[href]', $('#pos-cart')).filter(x=>!x.closest('[hidden],.hidden'));
        if (event.shiftKey && document.activeElement === controls[0]) {
            event.preventDefault();
            controls.at(-1).focus();
        }
        else if (!event.shiftKey && document.activeElement === controls.at(-1)) {
            event.preventDefault();
            controls[0].focus();
        }
    }
    if (event.key === 'Tab' && $('.sidebar.open') && matchMedia('(max-width:900px)').matches) {
        const focusable = $$('button:not([disabled])', $('.sidebar'));
        if (event.shiftKey && document.activeElement === focusable[0]) {
            event.preventDefault();
            focusable.at(-1).focus();
        }
        else if (!event.shiftKey && document.activeElement === focusable.at(-1)) {
            event.preventDefault();
            focusable[0].focus();
        }
    }
});
document.addEventListener('click', async (event) => {
    const nav = event.target.closest('[data-page]');
    if (nav) {
        event.preventDefault();
        if(nav.disabled)return;
        try{await navigate(nav.dataset.page);}catch(error){handleError(error);}
        return;
    }
    const cat = event.target.closest('[data-category]');
    if (cat) {
        category = cat.dataset.category;
        menuFilters={subcategory:'All',group:'All',temperature:'All',serving:'All'};
        renderPos();
        return;
    }
    const button = event.target.closest('[data-act]');
    if (!button || button.disabled)
        return;
    const action = actions[button.dataset.act];
    if (!action)
        return;
    event.preventDefault();
    const disabled = button.disabled;
    button.disabled = true;
    try {
        await action(button.dataset.id);
    }
    catch (error) {
        handleError(error);
    }
    finally {
        button.disabled = disabled;
    }
});
document.addEventListener('input', e => {
    if(e.target.id==='inventory-search'){const start=e.target.selectionStart;inventoryQuery=e.target.value;browsing.stock.page=0;renderInventory();const f=$('#inventory-search');f.focus();f.setSelectionRange(start,start);}
    if(e.target.id==='catalog-search'){const start=e.target.selectionStart;catalogQuery=e.target.value;renderCatalog();const f=$('#catalog-search');f.focus();f.setSelectionRange(start,start);}
    if (e.target.id === 'menu-search') {
        const start = e.target.selectionStart;
        query = e.target.value;
        renderPos();
        const f = $('#menu-search');
        f.focus();
        f.setSelectionRange(start, start);
    }
});
document.addEventListener('submit', async (e) => {
    const f = e.target;
    if (f.id === 'order-filters') {
        e.preventDefault();
        try {
            await actions['order-search']();
        }
        catch (error) {
            handleError(error);
        }
        return;
    }
    if (!f.matches('form[data-form]'))
        return;
    e.preventDefault();
    if(!validateForm(f))return;
    if(f.dataset.busy==='true')return;
    const name = f.dataset.form, d = dataOf(f), button = $('button[type=submit]', f),originalButtonLabel=button.textContent;
    let formErrorFocus=null;
    f.dataset.busy='true';f.setAttribute('aria-busy','true');f.inert=true;
    button.disabled = true;
    if(['summary-settings','billing-settings'].includes(name))button.textContent='Saving…';
    $('.form-error', f).textContent = '';
    try {
        if (name === 'pin-login') {
            await api('/terminal/unlock', {staff_id:Number(d.staff_id),pin:d.pin});
            authEpoch++;startView();cache={};cart=[];flow={};page='dashboard';
            notifyAccessChange();
            await boot();
        }
        if (name === 'login') {
            const r = await api('/auth/login', d);
            flow.factor_kind = r.factor_kind;
            state = await api('/state');
            if (state.scope === 'normal') { notifyAccessChange(); await boot(); } else authMfa();
        }
        if (name === 'login-mfa') {
            await api('/auth/mfa', { code: d.code });
            notifyAccessChange();
            await boot();
        }
        if (name === 'register' || name === 'reset-request' || name === 'assisted-request') {
            const path = name === 'register' ? '/auth/register' : name === 'reset-request' ? '/auth/reset-request' : '/auth/assisted-request';
            flow.request = { path, data: d };
            const r = await api(path, d);
            flow.challenge_id = r.challenge_id;
            flow.is_owner = Boolean(r.is_owner);
            emailStep();
        }
        if (name === 'verify-email') {
            const r = await api('/auth/verify-email', { challenge_id: flow.challenge_id, code: d.code });
            flow.proof = r.proof;
            passwordStep();
        }
        if (name === 'set-password') {
            if (flow.kind === 'password_reset') {
                const factor = d.hardware ? await webProof('password_reset', false, flow.proof) : {};
                const r = await api('/auth/reset-complete', {
                    proof: flow.proof, password: d.password, confirmation: d.confirmation, factor
                });
                toast(r.message);
                await boot();
            }
            else if (flow.kind === 'assisted_recovery') {
                const r = await api('/auth/assisted-complete', {
                    proof: flow.proof, password: d.password, confirmation: d.confirmation
                });
                await boot(); toast(r.message || 'Recovery completed. Sign in with your new password.');
            }
            else {
                const r = await api('/auth/register-password', {
                    proof: flow.proof, password: d.password, confirmation: d.confirmation, pin: d.pin, pin_confirmation: d.pin_confirmation
                });
                if (r.scope === 'onboarding') await enrollment();
                else { await boot(); toast(r.message || 'Your employee account is ready. Sign in with your password or use your PIN on the cafe terminal.'); }
            }
        }
        if (name === 'totp-confirm') {
            const r = await api('/auth/totp-confirm', { authenticator_id: flow.authenticator_id, code: d.code });
            $('#enroll-details').innerHTML = `<div class="notice success">Authenticator verified. Save these one-use recovery codes offline now. They will not be displayed again.</div><div class="secret-list">${r.recovery_codes.map(c => `<code>${esc(c)}</code>`).join('')}</div><p class="hint subsection">Select Finish enrollment only after you have safely saved the codes.</p>`;
        }
        if (name === 'billing-settings') await saveBilling(f);
        if (name === 'summary-settings') {const r=await api('/billing/summary-settings',{...dataOf(f),version:Number(cache.billing.version)});await billing();toast(r.message||'Café details saved.');}
        if (name === 'report') {
            const r = await api('/reports', d);
            cache.report = r;
            renderReport(r);
        }
    }
    catch (err) {
        if (name === 'pin-login' && $('[name=pin]',f)) $('[name=pin]',f).value='';
        if ($('.form-error', f)){
            $('.form-error', f).textContent = err.message;
            for(const [fieldName,message]of Object.entries(err.fields||{})){const input=[...f.elements].find(x=>x.name===fieldName&&x.type!=='hidden');if(input&&typeof message==='string'){setFieldError(input,message);formErrorFocus ||= input;}}
            formErrorFocus ||= $('.form-error', f);
        }
        handleError(err);
    }
    finally {
        f.dataset.busy='false';f.removeAttribute('aria-busy');f.inert=false;
        button.disabled = false;button.textContent=originalButtonLabel;
        if(formErrorFocus?.isConnected){for(let d=formErrorFocus.closest('details');d;d=d.parentElement?.closest('details'))d.open=true;formErrorFocus.focus();}
    }
});
function reportColumns(r) {
    return r.columns?.length?r.columns:(r.rows.length?Object.keys(r.rows[0]).map(key=>({key,label:key.replaceAll('_',' '),unit:key==='amount'||key.endsWith('_amount')?'money':key.endsWith('_q4')?'quantity':null})):[]);
}
function reportCell(value,column,exporting=false) {
    if(value===null||value===undefined)return '';
    if(column.unit==='money')return exporting?(Number(value)/100).toFixed(2):money(value);
    if(column.unit==='quantity')return exporting?(Number(value)/10000).toFixed(4):stock(value);
    if(column.unit==='seconds')return exporting?String(value):Math.floor(Number(value)/60)+' min';
    return String(value);
}
function renderReport(r) {
    const cols=reportColumns(r),labels={sales:'Sales and tender movements',inventory:'Inventory movements',session:'Dining groups',flavor_demand:'Refill flavor demand'};
    const summary=r.type==='sales'&&r.summary?`<div class="report-summary">${[['Food collections',r.summary.food_collections],['Penalty collections',r.summary.penalty_collections],...(Number(r.summary.refunds)?[['Historical refund movements',r.summary.refunds]]:[]),['Net receipts',r.summary.net_receipts]].map(([label,value])=>`<div><span>${esc(label)}</span><strong>${money(value)}</strong></div>`).join('')}</div>`:'';
    $('#report-result').innerHTML=`<section class="card" id="report-output"><div class="card-header"><h2>${esc(labels[r.type]||r.type)}</h2><div class="actions">${btn('Print this report','print')}${btn('Download this report CSV','report-csv')}</div></div><p class="hint">${esc(r.from)} through ${esc(r.to)} · Generated ${esc(date(r.generated_at))} · Asia/Manila</p><p class="hint">${esc(r.scope||'')}</p>${summary}${table(cols.map(c=>c.label+(c.unit==='money'?' (PHP)':'')),r.rows.map(row=>cols.map(c=>esc(reportCell(row[c.key],c)))),'No matching activity in this date range.')}<p class="hint">${r.rows.length} report row${r.rows.length===1?'':'s'}. Re-generating or downloading this report does not record another sale.</p></section>`;
}
actions['report-csv']=()=>{
    const r=cache.report;if(!r)return;const cols=reportColumns(r);
    const safe=v=>{let text=String(v??'');if(/^[=+\-@\t\r]/.test(text))text="'"+text;return '"'+text.replaceAll('"','""')+'"';};
    const headings=cols.map(c=>c.label+(c.unit==='money'?' (PHP)':c.unit==='quantity'?' (base units)':c.unit==='seconds'?' (seconds)':''));
    const rows=[headings,...r.rows.map(row=>cols.map(c=>reportCell(row[c.key],c,true)))];
    const csv=rows.map(row=>row.map(safe).join(',')).join('\r\n');
    const url=URL.createObjectURL(new Blob(['\uFEFF'+csv],{type:'text/csv;charset=utf-8;'})),a=document.createElement('a');a.href=url;a.download='EC-IPOMS-'+r.type+'-'+r.from+'-to-'+r.to+'.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
};
// Actual human events may refresh idle activity; status polling never does.
['pointerdown', 'keydown', 'input'].forEach(type => document.addEventListener(type, event => {
    if (event.isTrusted)
        lastHumanAt = Date.now();
}, { passive: true }));
let polling = false;

// POS terminal is authorized independently of whichever employee is currently working.
// The device bearer secret is an HttpOnly cookie; JavaScript never reads or stores it.
const accessChannel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('ecipoms-operator') : null;
function notifyAccessChange() { accessChannel?.postMessage({kind:'operator-changed'}); }
if (accessChannel) accessChannel.onmessage = async () => {
    lockWorkspace('Access changed in another tab. Unlock this screen before continuing.');
    try {
        const fresh=await api('/state',undefined,{background:true});
        state.csrf=fresh.csrf;state.terminal=fresh.terminal;
        if (state.terminal) await terminalLogin(); else authLogin();
    } catch { /* Remain locked. No business write is retried. */ }
};
async function terminalLogin() {
    startView();const screenVersion=viewEpoch;
    flow={};
    if (!state.terminal) { authLogin(); return; }
    authFrame('Unlock the register.', 'Use your personal six-digit PIN. No email or authenticator is needed for ordinary cafe work.', '<div role="status">Loading staff choices...</div>');
    let people;
    try { people=await api('/terminal/staff'); }
    catch(error) {
        if(error.code==='STALE_RESPONSE'||screenVersion!==viewEpoch)return;
        if(error.code==='TERMINAL_REQUIRED') { state.terminal=null;authLogin();return; }
        throw error;
    }
    if(screenVersion!==viewEpoch)return;
    const body=`<div class="terminal-label">${esc(state.terminal.label)}</div>`+
        (people.length ? form('pin-login',select('staff_id','Who is working?',people.map(u=>[u.id,staffDisplayName(u)+' — '+profileLabel(u)]))+
        field('pin','Your POS PIN','password','','required inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="off" class="code-input"')+
        '<div class="pin-pad" aria-label="PIN keypad">'+['1','2','3','4','5','6','7','8','9','clear','0','back'].map(n=>`<button type="button" data-act="pin-digit" data-id="${n}" aria-label="${n==='back'?'Delete last digit':n==='clear'?'Clear PIN':n}">${n==='back'?'Back':n==='clear'?'Clear':n}</button>`).join('')+'</div>','Unlock'):
        '<div class="notice">No active staff PINs are configured yet. New employees choose a personal PIN during approved invitation setup. Existing employees can set their PIN from My account after password sign-in.</div>')+
        '<div class="auth-links"><button class="quiet" data-act="backoffice">Account sign-in</button><button class="quiet" data-act="pin-help">Forgot / set up PIN</button></div><p class="hint">Locks after two minutes without activity. A staff PIN cannot open owner account or security settings.</p>';
    authFrame('Unlock the register.','Choose your name and enter your personal PIN.',body);
}
actions['terminal-login']=async()=>{await actions['logout']();};
actions['pin-digit']=digit=>{
    const input=$('[name=pin]');if(!input)return;
    if(digit==='clear')input.value='';else if(digit==='back')input.value=input.value.slice(0,-1);else if(input.value.length<6)input.value+=digit;
    input.dispatchEvent(new Event('input',{bubbles:true}));
};
actions['pin-help']=()=>{
    dialog('Set or recover your POS PIN','<p>Use Account sign-in with your own username and password. Open <strong>My account → Personal POS PIN</strong>. Confirm your current password, then choose and confirm your new six-digit PIN.</p><p>Forgot your account password? Use its separate email recovery process. A manager cannot view your old PIN or set a password for you.</p>',null);
};
actions['backoffice']=async()=>{
    if(pendingWrites||cartSaving){toast('Wait for the current save to finish.',true);return;}
    if(cart.length&&!confirm('Continue to account sign-in? Unsaved items will be discarded.'))return;
    lockWorkspace('Opening full sign-in...', false);
    try {
        await api('/auth/logout',{}, {background:true});
        notifyAccessChange();
        const fresh=await api('/state',undefined,{background:true});
        state={...fresh,user:null,scope:null};authLogin();
    } catch (error) {
        authFrame('This register is locked.', 'Account sign-in is waiting for confirmed server sign-out. Reconnect and retry.', '<button class="primary" data-act="backoffice">Retry account sign-in</button>');
        toast(error.message,true);
    }
};
async function terminals() {
    const rows=await api('/terminals');
    $('#content').innerHTML=title('Device & PIN access','Enable quick staff PIN sign-in on a café-controlled phone, tablet or counter computer.',btn('Enroll this browser','terminal-enroll','','primary')+btn('Connect a phone / tablet','deployment-access'))+
        '<div class="notice">Optional setup: authorize this browser once so staff can select their name and enter their PIN. Normal username/password sign-in works without this. Authorization lasts 30 days; you can revoke it below. Enrolling signs out this owner session.</div>'+
        '<section class="card">'+table(['Terminal','Enrolled','Expires','State','Action'],rows.map(t=>[esc(t.label),esc(date(t.created_at)),esc(date(t.expires_at)),t.revoked_at?'Revoked':parseServerTime(t.expires_at)<=Date.now()+serverOffset?'Expired':'Authorized',!t.revoked_at?btn('Revoke','terminal-revoke',t.id,'small danger'):'']))+'</section>';
}
actions['terminal-enroll']=()=>dialog('Enroll this cafe browser',field('label','Terminal name','text','','required maxlength="100" placeholder="Front counter tablet"')+
    check('confirm','This is a cafe-controlled browser, not a personal or public device. Management access will be signed out.'),async d=>{
        await api('/terminals/enroll',d);notifyAccessChange();await boot();
    },'Enroll and lock');
actions['terminal-revoke']=id=>dialog('Revoke terminal?','<p>The terminal and every PIN session created on it will stop working. Business Owner sign-in with a hardware key is required to enroll it again.</p>',async()=>{
    await api('/terminals/revoke',{id:Number(id)});await terminals();
},'Revoke terminal');
function pinChange(){return account();}
actions['pin-change']=pinChange;

function queueStatusMarkup() {
    const last=cache.queueCheckedAt?new Date(cache.queueCheckedAt).toLocaleTimeString('en-PH',{hour:'numeric',minute:'2-digit',second:'2-digit',timeZone:'Asia/Manila'}):'just now';
    return `<div class="queue-update-status" data-queue-status data-stale="${!!cache.queueStale}" role="status">${cache.queueStale?'Updates paused. Showing the last loaded records. Check the connection or use Refresh.':'Updates automatically while this page is open.'}<span>Last checked ${esc(last)}</span></div>`;
}
function renderQueuePreservingFocus(render) {
    const active=document.activeElement,inside=$('#content')?.contains(active),act=active?.dataset?.act,id=active?.dataset?.id;
    render();
    if(inside&&act){const replacement=$$('[data-act]',$('#content')).find(x=>x.dataset.act===act&&x.dataset.id===id&&!x.disabled);replacement?.focus({preventScroll:true});}
}
async function refreshOperationalQueue() {
    if (polling || pendingWrites || document.hidden || document.querySelector('dialog[open]') || !['normal','pos'].includes(state.scope) || !$('#content'))
        return;
    const epoch = viewEpoch, owner = authEpoch, view = page, writes=mutationEpoch;
    polling = true;
    try {
        if (view === 'kitchen') {
            const [a, b, regular] = await Promise.all([api('/sessions?' + queryString({ ...browsing.initial, poll: 1 }), undefined, { background: true }), api('/refills?' + queryString({ ...browsing.refills, poll: 1 }), undefined, { background: true }),api('/service/kitchen?poll=1',undefined,{background:true})]);
            if (epoch !== viewEpoch || owner !== authEpoch || page !== view || writes!==mutationEpoch || pendingWrites || document.querySelector('dialog[open]'))
                return;
            cache.regularKitchen=regular;
            cache.initial_page = pageData(a);
            cache.refills_page = pageData(b);
            cache.sessions = cache.initial_page.items;
            cache.refills = cache.refills_page.items;
            cache.queueCheckedAt=Date.now();cache.queueStale=false;renderQueuePreservingFocus(renderKitchen);
        }
        if (view === 'sessions') {
            const r = await api('/sessions?' + queryString({ ...browsing.sessions, poll: 1 }), undefined, { background: true });
            if (epoch !== viewEpoch || owner !== authEpoch || page !== view || writes!==mutationEpoch || pendingWrites || document.querySelector('dialog[open]'))
                return;
            cache.sessions_page = pageData(r);
            cache.sessions = cache.sessions_page.items;
            cache.queueCheckedAt=Date.now();cache.queueStale=false;renderQueuePreservingFocus(renderSessions);
        }
    }
    catch (error) {
        if (epoch === viewEpoch && owner === authEpoch && error.code !== 'STALE_RESPONSE' && !isAccessError(error)) {
            cache.queueStale=true;const status=$('[data-queue-status]');if(status)status.outerHTML=queueStatusMarkup();
        }
    }
    finally {
        polling = false;
    }
}
async function sessionWatch() {
    if (!['normal','pos'].includes(state.scope) || checkingSession)
        return;
    const now = Date.now() + serverOffset;
    const expiry = parseServerTime(state.session?.expires_at);
    const idle = parseServerTime(state.session?.idle_until);
    if ((Number.isFinite(expiry) && now >= expiry) || (Number.isFinite(idle) && now >= idle)) {
        // Clear sensitive data first even when the network is unavailable.
        lockWorkspace('Your idle session ended. Sign in again.');
        try {
            await api('/auth/logout', {}, { background: true });
        }
        catch {
        }
        return;
    }
    if (document.hidden)
        return;
    checkingSession = true;
    const epoch = authEpoch;
    try {
        if (lastHumanAt > lastHeartbeatAt && Date.now() - lastHeartbeatAt >= 60000) {
            lastHeartbeatAt = Date.now();
            await api('/auth/activity', {}, { background: true });
            if (epoch === authEpoch && state.session)
                state.session.idle_until = new Date(Date.now() + serverOffset + (state.scope === 'pos' ? 120000 : 900000)).toISOString();
        }
        if (Date.now() - sessionCheckAt >= 15000) {
            sessionCheckAt = Date.now();
            const fresh = await api('/state', undefined, { background: true });
            if (epoch !== authEpoch)
                return;
            if (!fresh.user || !['normal','pos'].includes(fresh.scope) || fresh.scope !== state.scope || Number(fresh.user.id) !== Number(state.user?.id)) {
                lockWorkspace('Your session ended or permissions changed. Sign in again.');
                return;
            }
            state = fresh;
        }
    }
    catch (error) { /* Known access errors already clear the workspace centrally. */
    }
    finally {
        checkingSession = false;
    }
}
setInterval(refreshOperationalQueue, 5000);
setInterval(sessionWatch, 1000);
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
        sessionCheckAt = 0;
        sessionWatch();
    }
});
window.addEventListener('resize', () => {
    if (!matchMedia('(max-width:900px)').matches) {
        $('.workspace')?.removeAttribute('inert');
        $('.sidebar')?.classList.remove('open');
        $('#nav-backdrop')?.classList.add('hidden');
        $('.mobile-nav')?.setAttribute('aria-expanded','false');
    }
    if(page==='pos'&&$('#pos-cart')){
        if(cartOpen&&!matchMedia('(max-width:600px)').matches){
            cartOpen=false;
            renderPos();
        }else if(!cartOpen&&matchMedia('(max-width:600px)').matches&&document.activeElement?.closest('#pos-cart')){
            $('.mobile-cart-bar [data-act=cart-open]')?.focus({preventScroll:true});
        }
    }
});
window.addEventListener('beforeunload', e => {
    if (cart.length) {
        e.preventDefault();
        e.returnValue = '';
    }
});
boot();
actions['owner-consent'] = async () => {
    const m = await api('/auth/bootstrap-manifest');
    dialog('Initial business ownership', '<p>Confirm both owners and the separately held primary and spare keys against the physical handover.</p><pre class=\"json-view\">' + esc(JSON.stringify(m.manifest, null, 2)) + '</pre><p class=mono>' + esc(m.hash) + '</p>', async () => {
        const factor = await webProof('bootstrap:' + m.hash);
        const r = await api('/auth/bootstrap-consent', { hash: m.hash, factor });
        toast(r.message);
    }, 'Confirm with hardware key');
};
function resumeEnrollment() {
    dialog('Resume security enrollment', field('username', 'Username', 'text', '', 'required') + field('password', 'Your previously chosen password', 'password', '', 'required autocomplete="current-password"') + '<p class="hint">Use this for an unfinished registration or owner security setup. Employee registration resumes after email verification and personal PIN selection.</p>', async (d) => {
        const request = await api('/auth/enrollment-resume-request', d);
        let grant = null;
        dialog('Verify enrollment resumption', field('code', 'Code sent to your email', 'text', '', 'required inputmode="numeric" maxlength="8"') + (!request.is_owner ? field('pin', 'Choose your six-digit personal PIN', 'password', '', 'required inputmode="numeric" pattern="[0-9]{6}" maxlength="6"') + field('pin_confirmation', 'Confirm PIN', 'password', '', 'required inputmode="numeric" pattern="[0-9]{6}" maxlength="6"') : ''), async (c) => {
            if (!grant)
                grant = (await api('/auth/verify-email', { challenge_id: request.challenge_id, code: c.code })).proof;
            try {
                await api('/auth/enrollment-resume', { proof: grant, ...(!request.is_owner ? {pin:c.pin, pin_confirmation:c.pin_confirmation} : {}) });
                await boot();
            }
            catch (error) {
                if (error.uncertain) {
                    const current = await api('/state', undefined, { background: true });
                    if (['onboarding', 'factor_enrollment', 'assisted_enrollment'].includes(current.scope)) {
                        state = current;
                        modal.close();
                        await enrollment();
                        return;
                    }
                }
                throw error;
            }
        }, 'Resume enrollment');
    }, 'Send verification');
}
document.addEventListener('input', e => {
    if (e.target.name === 'recovery_code') {
        const f = e.target.closest('form');
        const c = f?.querySelector('[name="factor_code"]');
        if (c)
            c.required = !e.target.value;
    }
});
actions['invoice-download'] = () => {
    const article = document.querySelector('article.receipt');
    if (!article)
        return;
    const html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>EC-IPOMS invoice copy</title><style>body{font:16px Arial,Helvetica,sans-serif;color:#252522;background:#fff;max-width:620px;margin:32px auto;padding:20px}table{width:100%;border-collapse:collapse}td,th{padding:8px;text-align:left;border-bottom:1px solid #d8d5cc}.total-line{display:flex;justify-content:space-between;margin:10px 0}.final{font-weight:bold;border-top:1px solid #b9b6ac}h1,.receipt-meta,.receipt-note{text-align:center}img{max-width:220px;display:block;margin:20px auto}.receipt-note{font-size:12px;margin-top:24px}th{background:#f4f2ec;border-bottom-color:#b9b6ac}h1{color:#8a3028}.receipt-meta,.receipt-note{color:#62615b}</style><body>' + article.outerHTML + '</body></html>';
    const url = URL.createObjectURL(new Blob([html], { type: 'text/html;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'EC-IPOMS-invoice-copy.html';
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};
setInterval(() => {
    document.querySelectorAll('.timer[data-seconds]').forEach(el => {
        const base = Number(el.dataset.seconds);
        if (base < 0)
            return;
        const n = Math.max(0, base - Math.floor((performance.now() - Number(el.dataset.at)) / 1000));
        el.textContent = n ? Math.floor(n / 3600) + ':' + String(Math.floor(n / 60) % 60).padStart(2, '0') + ':' + String(n % 60).padStart(2, '0') : 'Time elapsed';
    });
}, 1000);
// Controlled master-data editing; every proposal still needs independent approval.
actions['discount-edit'] = id => discountDefinition(Number(id));
actions['table-edit'] = id => {
    const x = cache.menu.tables.find(v => Number(v.id) === Number(id));
    if(!x||x.visit_id||Number(x.active_session_count)||x.status==='occupied')throw new Error('Release the current table visit and dining groups before editing this table.');
    dialog('Edit dining table', field('table_number', 'Table number', 'number', x.table_number, 'min="1" required') + select('status', 'State', ['available', 'inactive'], x.status), async (d) => {
        await api('/tables', {
            ...d, id: Number(id), version: Number(x.record_version)
        });
        await catalog();
    });
};
actions['owner-change'] = async (id) => {
    const r = await api('/custody/candidate?id=' + id), u = r.user;
    const retirement = Boolean(u.is_owner);
    dialog(retirement ? 'Propose custodian retirement' : 'Propose a new owner custodian', '<p>' + esc(staffDisplayName(u)) + ' / ' + esc(u.email) + '</p><div class="notice">Two existing owners must independently consent. The target cannot consent to their own change. Retirement cannot leave fewer than two enrolled owners. Promotion requires independently witnessed primary and spare approved hardware keys.</div>' + table(['Key', 'Model', 'Eligible'], r.keys.map(k => [esc(k.label), esc(k.aaguid), k.hardware_eligible ? 'Yes' : 'No'])) + (retirement ? '' : field('hardware_evidence', 'Independent hardware/ownership evidence reference', 'text', '', 'required')) + field('reason', 'Reason', 'text', '', 'required'), async (d) => {
        await proposal(retirement ? 'owner.retire' : 'owner.promote', u.id, u.record_version, retirement ? { confirmed: true } : { hardware_evidence: d.hardware_evidence, credential_hashes: r.keys.map(k => k.credential_hash) }, d.reason);
        page = 'approvals';
        await renderPage();
    }, 'Request two owner consents');
};

document.addEventListener('change',e=>{if(e.target.matches('[data-menu-filter]')){menuFilters[e.target.dataset.menuFilter]=e.target.value;renderPos();}});

function clearReceiptDownload() {
    const previous=receiptDownloadState;
    receiptDownloadState=null;
    if(!previous)return;
    previous.controller.abort();
    clearTimeout(previous.timeout);
    if(previous.url)URL.revokeObjectURL(previous.url);
}
async function downloadInvoicePdf() {
    if(!cache.receipt)throw new Error('Open an invoice first.');
    const receiptCopy=cache.receipt,token=cache.receipt_token,epoch=authEpoch,navigation=viewEpoch;
    const slot=$('#receipt-download-slot');
    if(!slot)return;
    if(receiptDownloadState?.slot===slot&&receiptDownloadState.copy===receiptCopy)return;
    clearReceiptDownload();
    const controller=new AbortController(),attempt={slot,copy:receiptCopy,controller,url:null,timeout:null};
    receiptDownloadState=attempt;
    slot.setAttribute('aria-busy','true');
    slot.innerHTML='<button class="primary" disabled>Preparing PDF…</button><p class="hint" role="status">Keep this page open. A download link will appear when the PDF is ready.</p>';
    attempt.timeout=setTimeout(()=>controller.abort(),30000);
    const current=()=>receiptDownloadState===attempt&&slot.isConnected&&cache.receipt===receiptCopy&&epoch===authEpoch&&navigation===viewEpoch;
    try {
        const path=token?'/api/receipt/pdf':'/api/invoice/pdf?id='+encodeURIComponent(receiptCopy.invoice_id);
        const response=await fetch(path,{method:token?'POST':'GET',credentials:'same-origin',cache:'no-store',referrerPolicy:'no-referrer',signal:controller.signal,headers:token?{'Content-Type':'application/json','X-CSRF-Token':state.csrf}:{},...(token?{body:JSON.stringify({token})}:{})});
        if(!current())throw staleResponse();
        if(!response.ok){let data;try{data=await response.json();}catch{}throw Object.assign(new Error('The receipt PDF could not be prepared.'),{code:data?.error?.code,status:response.status});}
        if(!response.headers.get('Content-Type')?.toLowerCase().includes('application/pdf'))throw new Error('The server did not return a PDF.');
        const blob=await response.blob();
        if(!current())throw staleResponse();
        if(!blob.size)throw new Error('The PDF was empty.');
        attempt.url=URL.createObjectURL(blob);
        const name='EC-IPOMS-'+String(receiptCopy.invoice_number).replace(/[^a-zA-Z0-9_-]/g,'_')+'-copy.pdf';
        // A real anchor lets the customer initiate the download with a fresh tap.
        // Browsers control save/preview behavior; no synthetic click claims success.
        slot.innerHTML=`<div class="receipt-download-links"><a class="primary receipt-download-link" href="${esc(attempt.url)}" download="${esc(name)}" rel="noreferrer" referrerpolicy="no-referrer">Download PDF receipt</a><a class="receipt-open-link" href="${esc(attempt.url)}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Open PDF preview</a></div><p class="hint" role="status">PDF ready. Tap Download PDF receipt to save it. If a preview opens, use your browser’s Save or Share option. You can also choose Open PDF preview above.</p>`;
    } catch(error) {
        if(!current()||error.code==='STALE_RESPONSE'){if(receiptDownloadState===attempt)clearReceiptDownload();return;}
        clearReceiptDownload();
        if(token&&error.code==='RECEIPT_UNAVAILABLE'){receiptAccessFailure(error);return;}
        if(isAccessError(error))throw error;
        slot.innerHTML=`${btn('Try PDF again','invoice-pdf','','primary')}<p class="error-text" role="alert">${error.code==='THROTTLED'?'Please wait a few minutes before trying the PDF again.':'The PDF could not be prepared. Check the café connection and try again. Your receipt details remain available below.'}</p>`;
    } finally {
        clearTimeout(attempt.timeout);
        slot.removeAttribute('aria-busy');
    }
}
// Release prepared files when their view disappears or the session changes.
// Keep a live URL while the visible links can still be used, rather than revoking
// it after an arbitrary one-second delay that can interrupt mobile previews.
new MutationObserver(()=>{
    if(receiptDownloadState&&(!receiptDownloadState.slot.isConnected||receiptDownloadState.copy!==cache.receipt))clearReceiptDownload();
}).observe(root,{childList:true,subtree:true});
window.addEventListener('pagehide',()=>{
    const slot=receiptDownloadState?.slot;
    clearReceiptDownload();
    if(slot?.isConnected&&cache.receipt)slot.innerHTML=btn('Prepare PDF again','invoice-pdf','','primary')+'<p class="hint">Tap to prepare a fresh PDF download.</p>';
});
actions['invoice-pdf']=downloadInvoicePdf;
actions['print']=()=>{
    document.body.classList.toggle('print-report',Boolean($('#report-output'))&&!$('article.receipt'));
    window.print();
};
window.addEventListener('afterprint',()=>document.body.classList.remove('print-report'));


async function billing() {
    const data=await api('/billing/settings');cache.billing=data;
    if(!data.summary_mode&&['verified','live'].includes(data.profile.mode)){await registeredBilling();return;}
    const p=data.profile;
    const purpose=p.tax_status==='non_vat'?'The business owner confirmed the café is non-VAT, as relayed by the project user on 19 November 2026. The system has not verified this with the government. This customer payment summary is not a tax invoice; official invoicing details still require review before operational deployment.':'This customer payment summary is not a tax invoice. The café’s tax registration remains unconfirmed. Tax registration and official invoicing must be reviewed with the owners before operational deployment.';
    $('#content').innerHTML=title('Payment summary settings','The café details appear automatically on every new customer copy.')+`<section class="card settings-card">${form('summary-settings',field('business_name','Business name','text',p.business_name||'Eclissi Cafe and Unlimited Wings','required maxlength="150"')+field('trade_name','Display name','text',p.trade_name||'Eclissi Cafe','required maxlength="150"')+field('business_address','Address','text',p.business_address||'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','required maxlength="500"')+field('footer_note','Thank-you message','text',p.footer_note??'Thank you for dining with us.','maxlength="200"')+'<p class="hint">Order number, date, purchased items, payment and applicable discounts are filled automatically. Existing saved copies keep their original details.</p>','Save café details')}<details class="configuration-notes"><summary>Document purpose</summary><p>${esc(purpose)}</p></details></section>`;
}
async function registeredBilling() {
    const data=await api('/billing/settings'),p=data.profile;cache.billing=data;
    const unverified=!['verified','live'].includes(p.mode);
    const business=[['business_name','Registered business name',150],['trade_name','Trade name',150],['business_address','Business address',500]];
    const tax=[['tin','Nine-digit TIN',32],['branch_code','Five-digit branch code',5]];
    const advanced=[['permit_reference','POS permit / authority reference'],['permit_date','Permit date'],['machine_id','Machine identification number (MIN)'],['machine_serial','Machine serial number'],['supplier_name','Accredited supplier name'],['supplier_address','Supplier address'],['supplier_tin','Supplier TIN'],['accreditation_reference','Accreditation reference'],['accreditation_date','Accreditation date'],['accreditation_valid_until','Accreditation valid until']];
    const registrationFields=tax.map(([k,l,max])=>field(k,l,'text',p[k]||'',`maxlength="${max}"`)).join('')+advanced.map(([k,l])=>field(k,l,k.endsWith('_date')||k.endsWith('_until')?'date':'text',p[k]||'')).join('');
    $('#content').innerHTML=title('Receipt settings','Manage café details and numbering. Issued receipts retain their original saved information.',data.can_load_defense_sample?btn('Load café details','billing-defense','','primary'):'')+
      `<section class="card">${unverified?'<p class="profile-status"><strong>Tax registration not verified.</strong> Receipts are samples and are not valid for tax.</p>':'<p class="hint">Use the actual registration and approved invoice details. Saving these settings does not register the POS or submit an electronic invoice to the government.</p>'}${form('billing-settings',`<div class="form-grid">${business.map(([k,l,max])=>field(k,l,'text',p[k]||'',`maxlength="${max}"`)).join('')}${select('mode','Receipt type',[['demo','Sample receipt — not valid for tax'],...(!state.demo_owner_simulation?[['verified','Registered invoice profile']]:[])],p.mode)}${select('vat_registered',unverified?'Tax calculation':'Tax registration',[['0',unverified?'Non-VAT calculation':'Non-VAT'],['1',unverified?'VAT calculation':'VAT registered']],String(p.vat_registered||0))}</div><h3>Receipt numbering</h3><p class="hint">A used series cannot be reset. A new series must start above any already issued number for that prefix.</p><div class="form-grid">${field('invoice_prefix','Series prefix','text',p.invoice_prefix||'EC','required maxlength="24"')}${field('series_start','First serial','number',p.series_start||1,'required min="1"')}${field('series_end','Last serial','number',p.series_end||99999999,'required min="1"')}${field('invoice_padding','Serial digits','number',p.invoice_padding||8,'required min="1" max="10"')}</div>${data.series?`<p class="hint">Next available serial: <strong>${esc(data.series.next_number)}</strong>. Reserved when a payment is saved.</p>`:''}<details class="configuration-notes"><summary>Tax registration and POS details</summary>${unverified?'<p>Stored placeholders are for layout testing. They are not verified tax identifiers and are omitted from sample receipt copies.</p>':''}<div class="form-grid subsection">${registrationFields}</div>${check('registration_reviewed','I checked the actual registration, approved invoice layout, POS details and allowed serial range for this installation.')}</details><p class="hint">Ordinary café checkout supports transactions without buyer withholding. A downloadable PDF is a saved receipt copy.</p>`,'Save receipt settings')}</section>`;
}
async function saveBilling(formElement) {
    const d=dataOf(formElement),r=await api('/billing/settings',{...d,defense_sample:d.mode==='demo'&&!!cache.billing.profile.defense_sample,version:Number(cache.billing.version),vat_registered:d.vat_registered==='1',series_start:Number(d.series_start),series_end:Number(d.series_end),invoice_padding:Number(d.invoice_padding)});
    state.billing_mode=r.profile.mode;await billing();toast(r.message);
}

// v0.5.1 operational dialogs share the same authenticated API and idle-lock behavior.
actions['diner-register']=registerDiners;
actions['diner-rename']=id=>dinerAction(id,false);
actions['diner-end']=id=>dinerAction(id,true);

actions['inventory-tab']=tab=>{inventoryTab=tab;renderInventory();};
actions['catalog-tab']=tab=>{catalogTab=tab;renderCatalog();};
actions['go-devices']=()=>navigate('terminals');
actions['menu-availability']=menuAvailability;
actions['receipt-image']=id=>{const r=cache.inventory.receipts.find(x=>Number(x.id)===Number(id));dialog('Supplier receipt',`<p>${esc(r.supplier_name||'Supplier not recorded')} · ${esc(r.purchase_date)}<br>${esc(r.internal_reference||r.reference)}</p><img class="supplier-receipt-image" src="/api/inventory/receipt-image?id=${Number(id)}" alt="Saved supplier receipt for ${esc(r.item_name)}"><p class="hint">Saved with the receiving record. Available only to signed-in staff.</p>`,null);};
actions['order-refresh-totals']=id=>{const r=cache.order;dialog('Review unpaid totals',`<p>Recalculate this unpaid order under the current customer-summary profile. Its saved items, prices and quantities stay the same. No payment is recorded.</p>`,async()=>{await api('/orders/refresh-totals',{id:Number(id),version:Number(r.order.record_version)});await orderDetail(id);toast('Unpaid totals refreshed. Review the amount before collecting payment.');},'Refresh totals');};
actions['deployment-access']=async()=>{
    const r=await api('/deployment/access');
    dialog('Open Eclissi POS on another device',`<p>${r.remote_configured?'Use this shared HTTPS address from another home, phone or laptop. Sign in with your individual account.':r.lan_configured?'Use the same café network and trust the server’s HTTPS certificate first.':'This installation is still local-only. Run configure-lan on the host before sharing an address.'}</p><p class="deployment-address"><strong>${esc(r.url)}</strong></p>${r.qr_data_uri?'<img class="access-qr" alt="QR code for the configured café POS address" src="'+esc(r.qr_data_uri)+'">':''}<ol>${r.steps.map(x=>'<li>'+esc(x)+'</li>').join('')}</ol><p class="hint">${esc(r.startup)}</p><p class="hint">This screen shows the configured address. It does not prove that another device can reach the server.</p>`,null);
};

// Lifecycle remains available on the separate control surface.

document.addEventListener('change',e=>{if(e.target.id==='inventory-status'){inventoryStatus=e.target.value;browsing.stock.page=0;renderInventory();}});

// Table, serving and shared form behavior for v0.7.
function setFieldError(input, message) {
    const parent=input.closest('.field')||input.closest('label')||input.parentElement;
    let error=parent.querySelector('.field-error');
    if(!error){error=document.createElement('small');error.className='field-error';error.id=(input.id||'field-'+input.name)+'-error';parent.append(error);}
    if(!error.id)error.id=(input.id||'field-'+input.name)+'-error';
    error.textContent=message;error.hidden=!message;input.setAttribute('aria-invalid',String(!!message));
    const descriptions=(input.getAttribute('aria-describedby')||'').split(/\s+/).filter(id=>id&&id!==error.id);
    if(message)descriptions.push(error.id);
    if(descriptions.length)input.setAttribute('aria-describedby',descriptions.join(' '));else input.removeAttribute('aria-describedby');
}
function validateForm(f) {
    let valid=true,first=null;
    $$('input,select,textarea',f).forEach(input=>{
        if(input.disabled||input.type==='hidden'||input.closest('[hidden]')||input.closest('.hidden'))return;
        const parent=input.closest('.field')||input.closest('label')||input.parentElement;
        const label=parent.querySelector('label')?.textContent?.trim()||input.getAttribute('aria-label')||input.name.replaceAll('_',' ');
        const passwordLength=input.dataset.passwordPolicy==='6-15'?[...input.value.normalize('NFC')].length:null;
        let message='';
        if(input.required&&((input.type==='checkbox'&&!input.checked)||!input.value.trim()))message=input.type==='checkbox'?'Please confirm this item.':`${input.tagName==='SELECT'?'Select':'Enter'} ${label.toLowerCase()}.`;
        else if(input.validity.badInput)message='Enter a valid number.';
        else if(input.value&&input.validity.typeMismatch)message=`Enter a valid ${label.toLowerCase()}.`;
        else if(input.value&&input.validity.patternMismatch)message=`Check the format of ${label.toLowerCase()}.`;
        else if(input.value&&passwordLength!==null&&(passwordLength<6||passwordLength>15))message='Use a 6–15 character password.';
        else if(input.value&&input.minLength>0&&input.value.length<input.minLength)message=`Use at least ${input.minLength} characters.`;
        else if(input.validity.rangeUnderflow)message=input.type==='date'?`Choose ${input.min} or later.`:`Enter ${input.min} or more.`;
        else if(input.validity.rangeOverflow)message=input.type==='date'?`Choose ${input.max} or earlier.`:`Enter ${input.max} or less.`;
        else if(input.validity.stepMismatch)message='Enter a valid quantity.';
        setFieldError(input,message);
        if(message){valid=false;first??=input;}
    });
    if(!valid){for(let detail=first?.closest('details');detail;detail=detail.parentElement?.closest('details'))detail.open=true;first?.focus();}return valid;
}
// Clear an individual old error as its field is corrected, while keeping help descriptions.
document.addEventListener('input',event=>{const input=event.target;if(input.matches('#dialog-form input[aria-invalid=true],#dialog-form select[aria-invalid=true],#dialog-form textarea[aria-invalid=true]'))setFieldError(input,'');});

function cartServiceMarkup() {
    const people=cart.filter(x=>Number(x.is_unli)).reduce((n,x)=>n+x.quantity,0);
    const selected=cartFirstFlavors.reduce((n,x)=>n+x.pieces,0), ready=validFlavorChoices(cartFirstFlavors,people);
    const disabled=cartSaving||cartAttempt?.uncertain?'disabled':'';
    return `<div class="order-service-box">${select('cart_table_id','Table / order type',[['0',people?'Choose a dining table':'Takeaway · no table'],...(cache.menu?.tables||[]).filter(x=>['available','occupied'].includes(x.status)).map(t=>[t.id,'Table '+t.table_number+(t.visit_id?' · add to current visit':' · available')])],cartTableId,disabled)}${people?`<div class="notice"><strong>${people} Unli diner${people===1?'':'s'} · ${people*6} first-batch pieces</strong><p class="hint">${ready?'Two flavors per diner selected.':'Choose 2 flavors per diner · 3 pieces each.'}</p><button type="button" class="small" data-act="cart-first-flavors" ${disabled}>${selected?'Edit first flavors':'Choose first flavors'}</button></div>`:''}${field('cart_service_note','Kitchen note (optional)','text',cartServiceNote,'maxlength="300" placeholder="e.g. Serve drinks first" '+disabled)}</div>`;
}
async function chooseCartFirstFlavors(continueSaving=false) {
    if(!cartMutable())return;
    const people=cart.filter(x=>Number(x.is_unli)).reduce((n,x)=>n+x.quantity,0);if(!people)return;
    const flavors=(await api('/flavors')).filter(x=>x.status==='available'&&['wing','heat'].includes(x.family||'wing'));
    if(!cartMutable())return;
    if(!flavors.length)throw new Error('No wing flavors are available. Ask the Lead Operator to update the menu.');
    dialog('Choose first-serving flavors',`<p>These choices go straight to the kitchen after payment.</p>`+flavorPickerMarkup(flavors,cartFirstFlavors,people*6,esc),async d=>{
        if(!cartMutable())return;
        const choices=readFlavorChoices(modal);
        cartFirstFlavors=choices;cartAttempt=null;renderPos();
        if(continueSaving){modal.close();await saveCart();}
    },continueSaving?'Save flavors & order':'Use these flavors');bindFlavorPicker(modal);
}
async function tables() {
    return mountTables({root:$('#content'),api,esc,money,dialog,toast,addOrder:startTableOrder,showUnli:tableId=>navigate('sessions',{sessionsTableId:Number(tableId||0)}),openOrder:async id=>{page='orders';shell();await orderDetail(id);}});
}
async function startTableOrder(t) {
    if(cart.length&&(cartTableId!==Number(t.id))){toast('Finish or clear the current unsaved order before switching tables.',true);return;}
    cartTableId=Number(t.id);cartVisitId=Number(t.visit_id||0);await navigate('pos');
}
actions['cart-first-flavors']=()=>chooseCartFirstFlavors();
actions['session-add-order']=async id=>{const d=await api('/service/tables');const t=d.tables.find(x=>Number(x.id)===Number(id));if(t)await startTableOrder(t);};
actions['food-ticket-status']=async value=>{const [id,version,status]=value.split(':');await api('/service/kitchen/status',{id:Number(id),version:Number(version),status});toast('Kitchen ticket updated.');await kitchen();};
actions['food-ticket-cancel']=value=>{const [id,version]=value.split(':');dialog('Cancel kitchen ticket',field('reason','Reason','text','','required maxlength="255"')+'<p class="hint">This cancels kitchen preparation. The saved payment is retained.</p>',async d=>{await api('/service/kitchen/status',{id:Number(id),version:Number(version),status:'cancelled',reason:d.reason});toast('Kitchen ticket cancelled.');await kitchen();},'Cancel ticket');};
actions['go-tables']=()=>navigate('tables');
const previousNewOrder=actions['new-order'];
actions['new-order']=async()=>{if(!cart.length){cartTableId=0;cartVisitId=0;cartFirstFlavors=[];cartServiceNote='';}await previousNewOrder();};
document.addEventListener('change',e=>{if(e.target.name==='cart_table_id'){if(!cartMutable())return;cartTableId=Number(e.target.value);cartVisitId=Number(cache.menu.tables.find(x=>Number(x.id)===cartTableId)?.visit_id||0);cartAttempt=null;}});
document.addEventListener('input',e=>{if(e.target.name==='cart_service_note'&&cartMutable()){cartServiceNote=e.target.value;cartAttempt=null;}});
document.addEventListener('click',e=>{
    const toggle=e.target.closest('[data-password-toggle]');if(!toggle)return;
    e.preventDefault();const input=document.getElementById(toggle.dataset.passwordToggle);if(!input)return;
    const visible=input.type==='password';input.type=visible?'text':'password';toggle.setAttribute('aria-label',visible?'Hide password':'Show password');toggle.setAttribute('aria-pressed',String(visible));const svg=toggle.querySelector('svg');svg?.querySelector('.eye-slash')?.remove();if(visible&&svg){const line=document.createElementNS('http://www.w3.org/2000/svg','path');line.setAttribute('class','eye-slash');line.setAttribute('d','M3 3L21 21');svg.append(line);}toggle.innerHTML=visible?'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M10 10a3 3 0 004 4M9.5 5.4A11 11 0 0112 5c6 0 10 7 10 7a17 17 0 01-3.6 4.3M6.2 6.2A20 20 0 002 12s4 7 10 7a11 11 0 005-1.2"/></svg>':'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
});

// Saved unpaid orders can update the first serving after quantities are edited.
actions['order-first-flavors']=async id=>{
    const r=await api('/order?id='+id),expected=r.items.filter(x=>Number(x.is_unli)).reduce((n,x)=>n+Number(x.quantity)*6,0);
    const flavors=(await api('/flavors')).filter(x=>x.status==='available'&&['wing','heat'].includes(x.family||'wing'));
    dialog('First serving flavors',flavorPickerMarkup(flavors,r.service_plan?.first_flavors||[],expected,esc),async(d,f)=>{
        const chosen=readFlavorChoices(modal);
        await api('/orders/service',{order_id:Number(id),version:Number(r.order.record_version),first_flavors:chosen,service_note:r.service_plan?.service_note||''});
        await orderDetail(id);toast('First serving flavors saved.');
    },'Save flavors');bindFlavorPicker(modal);
};
