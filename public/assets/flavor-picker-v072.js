/* Unli wings are chosen in three-piece flavor portions, never one piece at a time. */
const PIECES = 3;
const PER_DINER = 6;

export function validFlavorChoices(choices, diners, refill = false) {
    if (!Number.isInteger(diners) || diners < 1 || !Array.isArray(choices) || !choices.length) return false;
    const seen = new Set();
    let total = 0;
    for (const choice of choices) {
        const id = Number(choice.flavor_id), pieces = Number(choice.pieces);
        if (!Number.isInteger(id) || id < 1 || seen.has(id) || !Number.isInteger(pieces) || pieces < PIECES || pieces % PIECES || pieces > diners * PIECES) return false;
        seen.add(id); total += pieces;
    }
    return refill ? total <= diners * PER_DINER : total === diners * PER_DINER;
}

export function flavorPickerMarkup(flavors, selected = [], expected = 0, esc = String, options = {}) {
    const refill = options.mode === 'refill';
    const diners = Number(options.diners || expected / PER_DINER || 1);
    const maximum = diners * PER_DINER;
    const available = [...flavors].sort((a, b) => (a.family === 'heat') - (b.family === 'heat') || String(a.name).localeCompare(String(b.name), 'en', {numeric:true, sensitivity:'base'}));
    const unavailable = selected.some(x => !available.some(f => Number(f.id) === Number(x.flavor_id)));
    return `<section class="flavor-picker" data-expected="${maximum}" data-diners="${diners}" data-mode="${refill ? 'refill' : 'initial'}" aria-label="Wing flavor selection">
        <div class="flavor-rule"><strong>${refill ? 'Choose up to 2 flavors per diner' : 'Choose 2 flavors per diner'}</strong><span>3 pieces per flavor · ${diners === 1 ? '1 diner' : diners + ' diners'}</span></div>
        <p class="hint flavor-picker-help">Tap a flavor to add 3 pieces. Tap it again to remove it.${diners > 1 ? ' For shared flavors, enter how many diners want that flavor.' : ''}</p>
        <div class="flavor-total" role="status" aria-live="polite" aria-atomic="true"><strong data-flavor-count>0</strong><div><span>${refill ? 'of up to ' : 'of '}${maximum} pieces selected</span><small data-flavor-help></small></div></div>
        ${unavailable ? '<p class="notice" data-flavor-unavailable>A previously selected flavor is unavailable. Choose a replacement before saving.</p>' : ''}
        ${available.length > 8 ? '<div class="flavor-search"><label for="flavor-search">Find a flavor</label><input id="flavor-search" type="search" autocomplete="off" placeholder="Search flavors" data-flavor-search></div>' : ''}
        <div class="flavor-options">${available.map(f => {
            const pieces = Number(selected.find(x => Number(x.flavor_id) === Number(f.id))?.pieces || 0);
            const chosen = pieces > 0;
            return `<div class="flavor-choice${chosen ? ' selected' : ''}" data-flavor-card="${f.id}" data-flavor-name="${esc(f.name)}">
                <button type="button" class="flavor-choice-button" data-flavor-toggle="${f.id}" aria-pressed="${chosen}" aria-label="${esc(f.name)} — 3 pieces per diner">
                    <span class="flavor-choice-check" aria-hidden="true">${chosen ? '✓' : '+'}</span><span class="flavor-choice-copy"><strong>${esc(f.name)}</strong><small>${f.family === 'heat' ? 'Spicy wings' : 'Wing flavor'}</small></span><span class="flavor-choice-pieces" data-flavor-pieces>${chosen ? pieces : PIECES} pieces</span>
                </button>
                <input type="hidden" name="flavor_${f.id}" value="${pieces}">
                ${diners > 1 ? `<div class="flavor-diner-count" ${chosen ? '' : 'hidden'}><label for="flavor-diners-${f.id}">Diners choosing ${esc(f.name)}</label><input id="flavor-diners-${f.id}" type="text" inputmode="numeric" pattern="[1-9][0-9]*" required maxlength="6" value="${chosen ? pieces / PIECES : 1}" data-flavor-diners="${f.id}" aria-describedby="flavor-diner-limit-${f.id}" ${chosen ? '' : 'disabled'}><small id="flavor-diner-limit-${f.id}">1–${diners} diners · 3 pieces each</small></div>` : ''}
            </div>`;
        }).join('')}</div>
        ${!available.length ? '<p class="notice">No wing flavors are available. Ask the Lead Operator to update flavor availability.</p>' : !refill && available.length < 2 ? '<p class="notice">Two different flavors must be available for a first serving. Ask the Lead Operator to update flavor availability.</p>' : ''}
        <p class="empty" data-flavor-no-results hidden>No flavors match your search. <button type="button" class="quiet" data-flavor-search-clear>Clear search</button></p>
        <div class="flavor-picker-actions actions">${diners > 1 ? '<button type="button" data-flavor-for-all>Use these 2 flavors for everyone</button>' : ''}<button type="button" class="quiet" data-flavor-clear>Clear choices</button></div>
        <p class="error-text" data-flavor-error role="alert" tabindex="-1" hidden></p>
    </section>`;
}

function selections(picker) {
    return [...picker.querySelectorAll('input[name^="flavor_"]')].map(input => ({flavor_id:Number(input.name.slice(7)), pieces:Number(input.value)})).filter(x => x.pieces !== 0);
}

export function readFlavorChoices(container) {
    const picker = container.querySelector('.flavor-picker');
    if (!picker) throw new Error('Open the flavor selector again.');
    const choices = selections(picker), diners = Number(picker.dataset.diners), refill = picker.dataset.mode === 'refill';
    if (!validFlavorChoices(choices, diners, refill)) {
        const message = refill ? 'Choose one or two 3-piece flavor portions per selected diner. A flavor can be chosen once per diner.' : 'Complete two different flavors per diner, with 3 pieces of each flavor.';
        const output = picker.querySelector('[data-flavor-error]');
        output.textContent = message; output.hidden = false;
        throw Object.assign(new Error(message), {focusTarget:output});
    }
    return choices;
}

export function bindFlavorPicker(container) {
    const picker = container.querySelector('.flavor-picker');
    if (!picker || picker.dataset.bound) return;
    picker.dataset.bound = 'true';
    const diners = Number(picker.dataset.diners), maximum = diners * PER_DINER, refill = picker.dataset.mode === 'refill';
    const cards = [...picker.querySelectorAll('[data-flavor-card]')];
    const form = picker.closest('form');
    const piecesInput = id => picker.querySelector(`[name="flavor_${id}"]`);
    const update = () => {
        const choices = selections(picker), total = choices.reduce((n, x) => n + x.pieces, 0), valid = validFlavorChoices(choices, diners, refill);
        const invalid = choices.some(x => !Number.isInteger(x.pieces) || x.pieces < PIECES || x.pieces % PIECES || x.pieces > diners * PIECES) || total > maximum;
        picker.querySelector('[data-flavor-count]').textContent = Number.isFinite(total) ? total : '—';
        const summary = picker.querySelector('.flavor-total');
        summary.classList.toggle('complete', valid); summary.classList.toggle('over', invalid);
        picker.querySelector('[data-flavor-help]').textContent = invalid ? 'Review the diner counts. Each flavor gives 3 pieces per diner.' : valid ? (refill ? 'Ready to send. You can choose another flavor if needed.' : 'First serving ready.') : `${Math.max(0, (maximum - total) / PIECES)} flavor portion${maximum - total === PIECES ? '' : 's'} ${refill ? 'available' : 'left to choose'}.`;
        if (refill && valid && total === maximum) picker.querySelector('[data-flavor-help]').textContent = 'Refill ready. All selected diners have two flavor portions.';
        cards.forEach(card => {
            const id = card.dataset.flavorCard, input = piecesInput(id), pieces = Number(input.value), toggle = card.querySelector('[data-flavor-toggle]');
            const selected = toggle.getAttribute('aria-pressed') === 'true';
            card.classList.toggle('selected', selected);
            card.classList.toggle('invalid', selected && (!Number.isInteger(pieces) || pieces < PIECES || pieces % PIECES || pieces > diners * PIECES));
            toggle.disabled = !selected && Number.isFinite(total) && total >= maximum;
            toggle.querySelector('.flavor-choice-check').textContent = selected ? '✓' : '+';
            card.querySelector('[data-flavor-pieces]').textContent = selected ? (Number.isFinite(pieces) ? pieces : '—') + ' pieces' : '3 pieces';
        });
        picker.querySelector('[data-flavor-clear]').disabled = !cards.some(card => card.querySelector('[data-flavor-toggle]').getAttribute('aria-pressed') === 'true');
        const all = picker.querySelector('[data-flavor-for-all]');
        if (all) all.disabled = choices.length !== 2 || invalid || choices.every(x => x.pieces === diners * PIECES);
        const submit = form?.querySelector('button[type="submit"]');
        if (submit && form.getAttribute('aria-busy') !== 'true') submit.disabled = !valid;
        const error = picker.querySelector('[data-flavor-error]'); error.hidden = true; error.textContent = '';
        if (valid) picker.querySelector('[data-flavor-unavailable]')?.remove();
    };
    const choose = (id, selected, pieces = PIECES) => {
        const card = cards.find(x => x.dataset.flavorCard === String(id));
        if (!card) return;
        card.querySelector('[data-flavor-toggle]').setAttribute('aria-pressed', String(selected));
        piecesInput(id).value = selected ? pieces : 0;
        const count = card.querySelector('[data-flavor-diners]');
        if (count) {count.value = selected ? pieces / PIECES : 1; count.disabled = !selected; count.closest('.flavor-diner-count').hidden = !selected; count.removeAttribute('aria-invalid'); card.querySelector('.field-error')?.remove();}
    };
    const search = () => {
        const term = (picker.querySelector('[data-flavor-search]')?.value || '').trim().toLocaleLowerCase();
        cards.forEach(card => card.hidden = !card.dataset.flavorName.toLocaleLowerCase().includes(term));
        picker.querySelector('[data-flavor-no-results]').hidden = !cards.length || cards.some(card => !card.hidden);
    };
    picker.addEventListener('click', event => {
        const toggle = event.target.closest('[data-flavor-toggle]');
        if (toggle && !toggle.disabled) {choose(toggle.dataset.flavorToggle, toggle.getAttribute('aria-pressed') !== 'true'); update();}
        if (event.target.closest('[data-flavor-clear]')) {cards.forEach(card => choose(card.dataset.flavorCard, false)); update(); cards.find(card => !card.hidden)?.querySelector('button')?.focus();}
        const all = event.target.closest('[data-flavor-for-all]');
        if (all && !all.disabled) {selections(picker).forEach(choice => choose(choice.flavor_id, true, diners * PIECES)); update();}
        if (event.target.closest('[data-flavor-search-clear]')) {const input = picker.querySelector('[data-flavor-search]'); input.value = ''; search(); input.focus();}
    });
    picker.addEventListener('input', event => {
        if (event.target.matches('[data-flavor-search]')) {search(); return;}
        if (event.target.matches('[data-flavor-diners]')) {piecesInput(event.target.dataset.flavorDiners).value = event.target.value.trim() === '' ? 'NaN' : Number(event.target.value) * PIECES; update();}
    });
    update();
}
