const MAX_QR_BYTES = 2 * 1024 * 1024;
const QR_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

export function openPaymentQr(qr, amount, esc, returnFocus = document.activeElement) {
    if (!qr?.configured || !qr.image_data_url) return;
    const preview = document.createElement('dialog');
    preview.className = 'payment-qr-expanded';
    preview.setAttribute('aria-labelledby', 'payment-qr-expanded-title');
    preview.innerHTML = `<div class="payment-qr-expanded-head"><h2 id="payment-qr-expanded-title">Scan to pay</h2><button type="button" aria-label="Close large QR">×</button></div><img src="${esc(qr.image_data_url)}" alt="Payment QR for ${esc(qr.recipient_name || 'the café receiving account')}"><p class="payment-qr-payee">${esc(qr.recipient_name || 'Check the recipient name in your payment app')}</p>${amount ? `<p class="payment-qr-amount">Amount due: <strong>${esc(amount)}</strong></p>` : ''}<p class="hint">Check the recipient and enter the exact amount in your payment app.</p>`;
    preview.querySelector('button').addEventListener('click', () => preview.close());
    preview.addEventListener('close', () => {preview.remove(); if (returnFocus?.isConnected) returnFocus.focus();}, {once:true});
    document.body.append(preview);
    preview.showModal();
}

export function validateQrFile(file) {
    if (!file) return 'Choose a QR image.';
    if (!QR_MIME_TYPES.includes(file.type)) return 'Choose a JPEG, PNG or WebP image.';
    if (file.size <= 20 || file.size > MAX_QR_BYTES) return 'Choose an image up to 2 MB.';
    return '';
}

function readImage(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            const image = new Image();
            image.onload = () => {
                if (image.naturalWidth > 8192 || image.naturalHeight > 8192 || image.naturalWidth * image.naturalHeight > 24000000) reject(new Error('Choose an image up to 8192 pixels per side and 24 megapixels.'));
                else resolve({name: file.name.slice(0, 120), data_url: String(reader.result)});
            };
            image.onerror = () => reject(new Error('This image could not be opened. Choose the original QR image again.'));
            image.src = String(reader.result);
        };
        reader.onerror = () => reject(new Error('This image could not be read. Choose it again.'));
        reader.readAsDataURL(file);
    });
}

export async function mountPaymentSettings(ctx) {
    const target = typeof ctx.container === 'string' ? document.querySelector(ctx.container) : ctx.container || document.querySelector('#content') || ctx.root;
    if (!target) return;
    let saved = await ctx.api('/payment-qr');
    if (!target.isConnected) return;
    const esc = ctx.esc;
    let draftImage = null, busy = false, fileGeneration = 0, savedNeedsReload = false;
    target.innerHTML = `<header class="page-title"><div><h1>GCash payment QR</h1><p>Manage the receiving account QR shown at checkout.</p></div></header>
        <div class="payment-settings-grid"><section class="card"><header class="payment-settings-head"><h2>Receiving account</h2><p>Save the account name and the original receiving QR.</p></header>
        <form id="payment-qr-form" novalidate>${saved.source === 'bundled' ? '<p class="notice">The supplied QR is ready at checkout. Its masked recipient name is filled in from the QR. Confirm it matches the receiving account before first use.</p>' : ''}
        <div class="field"><label for="qr-recipient">Recipient name</label><input id="qr-recipient" name="recipient_name" value="${esc(saved.recipient_name || '')}" maxlength="120" autocomplete="off" aria-describedby="qr-name-help qr-name-error" required><p class="hint" id="qr-name-help">Use the name shown when customers scan this QR in GCash.</p><p class="field-error error-text" id="qr-name-error"></p></div>
        <div class="field payment-qr-upload"><label for="qr-image">${saved.configured ? 'Replace QR image' : 'GCash Receive Money QR image'}</label><input id="qr-image" type="file" name="qr_image" accept="image/jpeg,image/png,image/webp" aria-describedby="qr-upload-help qr-file-error"><p class="hint" id="qr-upload-help">Upload the original QR image. JPEG, PNG or WebP, up to 2 MB.</p><p class="field-error error-text" id="qr-file-error"></p></div>
        <p class="form-error error-text" role="alert" tabindex="-1"></p><div class="actions"><button class="primary" type="submit">Save payment QR</button>${saved.configured ? '<button type="button" class="quiet" data-qr-action="remove">Remove QR</button>' : ''}<button type="button" data-qr-action="reload" hidden>Reload saved QR</button></div>
        <section class="payment-qr-remove hidden" id="qr-remove-confirm" aria-label="Confirm QR removal"><h3>Remove payment QR?</h3><p>The saved QR will no longer appear at checkout.</p><div class="actions"><button type="button" data-qr-action="confirm-remove">Remove QR</button><button type="button" data-qr-action="keep">Keep QR</button></div></section>
        </form></section>
        <section class="card payment-qr-preview"><header class="payment-settings-head"><h2>Checkout preview</h2><p>Shown to the customer when paying with GCash.</p></header><div class="payment-qr-recipient"><span>Recipient</span><p class="payment-qr-payee" id="qr-preview-name"></p></div><div id="qr-preview-image"></div><button type="button" class="quiet" id="qr-preview-expand">Enlarge QR</button><div class="payment-qr-instructions"><h3>Before marking the order paid</h3><p>Customers enter the amount in GCash. Confirm receipt in the receiving account, then record the payment.</p></div><p class="hint payment-qr-updated" id="qr-updated"></p></section></div>`;
    const form = target.querySelector('#payment-qr-form');
    const nameInput = form.querySelector('[name=recipient_name]');
    const fileInput = form.querySelector('[name=qr_image]');
    const errorBox = form.querySelector('.form-error');
    const renderPreview = () => {
        const source = draftImage?.data_url || saved.image_data_url;
        target.querySelector('#qr-preview-expand').hidden = !source;
        target.querySelector('#qr-preview-image').innerHTML = source ? `<img class="payment-qr-image" src="${esc(source)}" alt="GCash receiving QR image">` : '<div class="payment-qr-placeholder"><strong>No QR uploaded</strong><span>Choose the café owner’s actual GCash Receive Money image.</span></div>';
        target.querySelector('#qr-preview-name').textContent = nameInput.value.trim() || (saved.configured ? 'Check the recipient name in your payment app' : 'Recipient name');
        target.querySelector('#qr-updated').textContent = draftImage ? 'Preview of your selected image. Save to update checkout.' : saved.source === 'bundled' ? 'Owner-provided QR · original image' : saved.updated_at ? 'Last saved: ' + new Date(saved.updated_at.replace(' ', 'T') + 'Z').toLocaleString('en-PH', {timeZone: 'Asia/Manila'}) : '';
    };
    target.querySelector('#qr-preview-expand').addEventListener('click', event => openPaymentQr({configured:true,image_data_url:draftImage?.data_url || saved.image_data_url,recipient_name:nameInput.value.trim()}, '', esc, event.currentTarget));
    const setBusy = value => {
        busy = value;
        form.querySelectorAll('input,button').forEach(el => {el.disabled = value || (savedNeedsReload && el.dataset.qrAction !== 'reload');});
        form.querySelector('[type=submit]').textContent = savedNeedsReload ? 'Changes saved' : value ? 'Saving…' : 'Save payment QR';
    };
    const reloadSaved = async () => {
        try {await mountPaymentSettings(ctx);}
        catch (error) {
            if (!form.isConnected || error.code === 'STALE_RESPONSE') return;
            errorBox.textContent = 'Your changes were saved. The latest QR settings could not be loaded. Reload the saved QR to continue.';
            form.querySelector('[data-qr-action=reload]').hidden = false;
            errorBox.focus();
        }
    };
    const committed = async message => {
        savedNeedsReload = true;
        // A successful write is final even if the following read fails. Hide the
        // obsolete image and prevent another write with the previous version.
        setBusy(true);
        target.querySelector('#qr-preview-image').innerHTML = '<div class="payment-qr-placeholder"><strong>Saved QR awaiting refresh</strong><span>Load the latest saved image before showing it to a customer.</span></div>';
        target.querySelector('#qr-preview-expand').hidden = true;
        target.querySelector('#qr-preview-name').textContent = 'Saved details awaiting refresh';
        target.querySelector('#qr-updated').textContent = 'Your changes were saved.';
        form.querySelector('#qr-remove-confirm').classList.add('hidden');
        ctx.toast(message);
        await reloadSaved();
    };
    const clearErrors = () => {errorBox.textContent = ''; form.querySelector('#qr-name-error').textContent = ''; form.querySelector('#qr-file-error').textContent = ''; nameInput.removeAttribute('aria-invalid'); fileInput.removeAttribute('aria-invalid');};
    const fail = async error => {
        if (!target.isConnected || error.code === 'STALE_RESPONSE') return;
        if (error.status === 428 && typeof ctx.reauthenticate === 'function') {
            const verified = await ctx.reauthenticate();
            if (target.isConnected) errorBox.textContent = verified ? 'Password confirmed. Review the details, then save again.' : 'Password confirmation was cancelled. Your changes have not been saved.';
        } else errorBox.textContent = error.message || 'The QR settings could not be saved. Reload to check the current image.';
        errorBox.focus();
    };
    nameInput.addEventListener('input', () => {form.querySelector('#qr-name-error').textContent = ''; nameInput.removeAttribute('aria-invalid'); renderPreview();});
    fileInput.addEventListener('change', async () => {
        clearErrors(); const token = ++fileGeneration; draftImage = null;
        const file = fileInput.files?.[0];
        if (!file) {renderPreview(); return;}
        const message = validateQrFile(file);
        if (message) {form.querySelector('#qr-file-error').textContent = message; fileInput.setAttribute('aria-invalid', 'true'); renderPreview(); return;}
        try {
            const image = await readImage(file);
            if (target.isConnected && token === fileGeneration) {draftImage = image; renderPreview();}
        } catch (error) {if (target.isConnected && token === fileGeneration) {form.querySelector('#qr-file-error').textContent = error.message; fileInput.setAttribute('aria-invalid', 'true'); renderPreview();}}
    });
    form.addEventListener('submit', async event => {
        event.preventDefault(); event.stopPropagation(); if (busy || savedNeedsReload) return;
        clearErrors(); let valid = true;
        if (!nameInput.value.trim()) {form.querySelector('#qr-name-error').textContent = 'Enter the recipient name.'; nameInput.setAttribute('aria-invalid', 'true'); valid = false;}
        if (!saved.configured && !draftImage) {form.querySelector('#qr-file-error').textContent = 'Choose the café’s GCash Receive Money image.'; fileInput.setAttribute('aria-invalid', 'true'); valid = false;}
        if (fileInput.files?.length && !draftImage) {form.querySelector('#qr-file-error').textContent = 'Wait for the image preview or choose a valid image.'; fileInput.setAttribute('aria-invalid', 'true'); valid = false;}
        if (!valid) {form.querySelector('[aria-invalid]')?.focus(); return;}
        setBusy(true);
        try {
            const result = await ctx.api('/payment-qr', {recipient_name: nameInput.value.trim(), image: draftImage, version: Number(saved.version || 0)});
            if (!target.isConnected) return;
            await committed(result.message || 'GCash payment QR saved.');
        } catch (error) {await fail(error);} finally {if (form.isConnected) setBusy(false);}
    });
    form.addEventListener('click', async event => {
        const button = event.target.closest('[data-qr-action]'); if (!button || busy) return;
        event.preventDefault(); event.stopPropagation(); clearErrors();
        const action = button.dataset.qrAction;
        if (action === 'reload') {setBusy(true); try {await reloadSaved();} finally {if (form.isConnected) setBusy(false);} return;}
        if (savedNeedsReload) return;
        if (action === 'remove') {form.querySelector('#qr-remove-confirm').classList.remove('hidden'); form.querySelector('[data-qr-action=keep]').focus(); return;}
        if (action === 'keep') {form.querySelector('#qr-remove-confirm').classList.add('hidden'); return;}
        if (action === 'confirm-remove') {
            setBusy(true);
            try {const result = await ctx.api('/payment-qr', {remove: true, version: Number(saved.version || 0)}); if (target.isConnected) await committed(result.message || 'GCash QR removed.');}
            catch (error) {await fail(error);} finally {if (form.isConnected) setBusy(false);}
        }
    });
    renderPreview();
}
