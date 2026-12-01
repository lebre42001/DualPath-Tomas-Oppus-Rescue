import test from 'node:test';
import assert from 'node:assert/strict';
import { initializeReportAssessments, prepareAssessmentUpdates, resetAssessment } from '../../resources/js/report-assessment.js';

const dataKey = name => name.replace(/^data-/, '').replace(/-([a-z])/g, (_, char) => char.toUpperCase());
class Element {
    constructor(tag = 'div', attributes = {}) {
        this.tagName = tag; this.dataset = {}; this.attributes = {}; this.children = []; this.parentElement = null;
        this.disabled = false; this.checked = false; this.defaultChecked = false; this.indeterminate = false;
        this.value = ''; this.defaultValue = ''; this.textContent = ''; this.open = false; this.hidden = false;
        this.clicks = 0; this.classList = new Set();
        this.classList.remove = (...names) => names.forEach(name => this.classList.delete(name));
        Object.entries(attributes).forEach(([name, value]) => this.setAttribute(name, value));
    }
    setAttribute(name, value) { if (name.startsWith('data-')) this.dataset[dataKey(name)] = value; else this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
    get name() { return this.attributes.name; }
    get type() { return this.attributes.type; }
    get options() { return this.tagName === 'select' ? this.children : undefined; }
    matches(selector) {
        return selector.split(',').some(part => {
            const tag = part.trim().match(/^[a-z]+/)?.[0];
            if (tag && this.tagName !== tag) return false;
            return [...part.matchAll(/\[([^=\]]+)(?:="([^"]*)")?\]/g)].every(([, name, value]) => {
                const actual = name.startsWith('data-') ? this.dataset[dataKey(name)] : this.attributes[name];
                return actual !== undefined && (value === undefined || actual === value);
            });
        });
    }
    querySelectorAll(selector) { return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]); }
    querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }
    closest(selector) { return this.matches(selector) ? this : this.parentElement?.closest(selector) ?? null; }
    append(...nodes) { nodes.forEach(node => { node.parentElement = this; node.ownerDocument = this.ownerDocument; this.children.push(node); }); }
    insertBefore(node, before) { node.parentElement = this; this.children.splice(this.children.indexOf(before), 0, node); }
    remove() { if (this.parentElement) this.parentElement.children = this.parentElement.children.filter(child => child !== this); this.parentElement = null; }
    replaceWith(node) { const parent = this.parentElement; const index = parent.children.indexOf(this); this.parentElement = null; node.parentElement = parent; parent.children[index] = node; }
    cloneNode(deep) {
        const node = new Element(this.tagName, this.attributes);
        node.dataset = { ...this.dataset };
        for (const key of ['disabled', 'checked', 'defaultChecked', 'indeterminate', 'value', 'defaultValue', 'textContent', 'open', 'hidden', 'defaultSelected', 'action']) node[key] = this[key];
        if (deep) node.append(...this.children.map(child => child.cloneNode(true)));
        return node;
    }
    reset() { this.querySelectorAll('input, select, textarea').forEach(field => { field.value = field.defaultValue; field.checked = field.defaultChecked; }); }
    click() { this.clicks++; }
}
const field = (tag, name, value, type) => {
    const node = new Element(tag, { name, ...(type ? { type } : {}) }); node.value = value; node.defaultValue = value; return node;
};
function review(mode, { id = '7', saved = false, note = 'unsaved draft', approval = true } = {}) {
    const wrapper = new Element('div', { 'data-severity-review-for': id, 'data-severity-review-mode': mode, 'data-assessment-saved': String(saved) });
    const form = new Element('form', { 'data-assessment-form': '', 'data-report-id': id,
        'data-assessment-baseline': JSON.stringify({ severity_review_label: 'serious', severity_review_notes: saved ? note : '', severity_public_note: '' }) });
    form.action = '/reports/7/severity-review';
    const select = field('select', 'severity_review_label', 'serious');
    const checkbox = field('input', 'approve_ai_training', '1', 'checkbox'); checkbox.checked = approval; checkbox.defaultChecked = approval;
    const language = field('select', 'training_language', 'ceb');
    language.append(...['', 'en', 'ceb'].map(value => { const option = new Element('option'); option.value = value; option.defaultSelected = value === 'ceb'; return option; }));
    const details = new Element('details'); const summary = new Element('summary'); summary.textContent = 'AI training'; details.append(summary, checkbox, language);
    const feedback = new Element('p', { 'data-assessment-feedback': '', 'data-assessment-state': saved ? 'saved' : '' });
    const save = new Element('button', { type: 'submit' }); save.textContent = 'Save assessment';
    form.append(field('input', '_token', 'csrf-token', 'hidden'), select, field('textarea', 'severity_review_notes', note),
        field('textarea', 'severity_public_note', 'draft sender note'), field('input', 'training_description_sha256', 'fresh-server-hash', 'hidden'),
        field('input', 'training_incident_type', 'Road Accident', 'hidden'), details, feedback, save,
        new Element('button', { type: 'button', 'data-assessment-cancel': '' }));
    const ai = new Element('form', { 'data-ai-analyze-form': '', 'data-report-id': id }); ai.append(new Element('button', { type: 'submit' }));
    wrapper.append(ai, form); return wrapper;
}
function fixture({ responses = [], MutationObserverImpl } = {}) {
    const doc = new Element('document'), listeners = [], requests = [], templates = new Map();
    doc.addEventListener = (...args) => listeners.push(args);
    doc.createElement = tag => {
        const node = new Element(tag); node.ownerDocument = doc;
        if (tag === 'template') Object.defineProperty(node, 'innerHTML', { set(value) {
            this.content = new Element('fragment'); if (templates.has(value)) this.content.append(templates.get(value).cloneNode(true));
        } });
        return node;
    };
    const full = review('full'), simple = review('simple'); simple.querySelector('details').open = true;
    const parentModal = new Element('div', { 'data-online-reports-modal': '' });
    const modal = new Element('div', { 'data-report-detail-modal': '' });
    const close = new Element('button', { 'data-report-detail-modal-close': '' }); modal.append(close, simple); parentModal.append(modal);
    const other = review('simple', { id: '8', note: 'another report draft' });
    const analysis = mode => new Element('div', { 'data-ai-analysis-for': '7', 'data-ai-analysis-layout': mode });
    const badge = new Element('span', { 'data-current-category-for': '7' }); badge.textContent = 'Serious';
    doc.append(full, parentModal, other, analysis('full'), analysis('compact'), badge);
    templates.set('full-analysis', analysis('full')); templates.set('compact-analysis', analysis('compact'));
    templates.set('full-review', review('full', { saved: true, note: 'server saved note' }));
    templates.set('simple-review', review('simple', { saved: true, note: 'server saved note' }));
    const result = { report_id: 7, message: 'Assessment saved.', current_severity_category: 'Critical',
        analysis_html: 'full-analysis', compact_html: 'compact-analysis', review_html: 'full-review', simple_review_html: 'simple-review' };
    class FormDataImpl {
        constructor(form) { this.values = Object.fromEntries(form.querySelectorAll('input, select, textarea')
            .filter(input => !input.disabled && (input.type !== 'checkbox' || input.checked)).map(input => [input.name, input.value])); }
    }
    const controller = initializeReportAssessments({ document: doc, FormDataImpl, MutationObserverImpl, fetchImpl: async (url, options) => {
        requests.push({ url, options });
        const next = responses.shift();
        if (typeof next === 'function') return next();
        return { status: 200, ok: true, redirected: false, json: async () => result, ...next };
    } });
    const form = simple.querySelector('[data-assessment-form]');
    const event = target => ({ target, prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; } });
    return { doc, full, simple, other, form, modal, close, badge, templates, result, controller, requests, listeners, event };
}

test('confirmed save refreshes full and modal copies, preserves disclosure only and clears training consent', async () => {
    const f = fixture(); await f.controller.submit(f.event(f.form));
    assert.equal(f.requests.length, 1); assert.equal(f.requests[0].options.credentials, 'same-origin');
    assert.equal(f.requests[0].options.headers.Accept, 'application/json'); assert.equal(f.requests[0].options.cache, 'no-store');
    assert.equal(f.requests[0].options.body.values.severity_review_notes, 'unsaved draft', 'Collect FormData before disabling the fields');
    assert.equal(f.requests[0].options.body.values.approve_ai_training, '1');
    const copies = f.doc.querySelectorAll('[data-severity-review-for]').filter(copy => copy.dataset.severityReviewFor === '7');
    assert.deepEqual(copies.map(copy => copy.dataset.severityReviewMode), ['full', 'simple']);
    assert.deepEqual(copies.map(copy => copy.querySelector('details').open), [false, true]);
    for (const copy of copies) {
        assert.equal(copy.dataset.assessmentSaved, 'true');
        assert.equal(copy.querySelector('[name="severity_review_notes"]').value, 'server saved note');
        assert.equal(copy.querySelector('[name="approve_ai_training"]').checked, false);
        assert.equal(copy.querySelector('[name="approve_ai_training"]').defaultChecked, false);
        assert.equal(copy.querySelector('[name="training_language"]').value, '');
        assert.equal(copy.querySelector('[data-assessment-feedback]').dataset.assessmentState, 'saved');
        assert.equal(copy.querySelector('[data-assessment-feedback]').textContent, 'Assessment saved.');
    }
    assert.equal(f.badge.textContent, 'Critical'); assert(f.badge.classList.has('red'));
    assert.equal(f.other.querySelector('[name="severity_review_notes"]').value, 'another report draft');
    assert.equal(f.close.clicks, 0, 'Saving stays in the open report');
});

test('missing or mismatched result variants never partially replace the report', async () => {
    for (const key of ['analysis_html', 'compact_html', 'review_html', 'simple_review_html', 'report_id', 'current_severity_category']) {
        const f = fixture(); delete f.result[key];
        await f.controller.save(f.form);
        assert.equal(f.form.querySelector('[name="severity_review_notes"]').value, 'unsaved draft');
        assert.equal(f.form.parentElement, f.simple); assert.equal(f.simple.parentElement, f.modal);
        assert.match(f.form.querySelector('[data-assessment-feedback]').textContent, /could not be confirmed.*check/i);
        assert.equal(f.form.querySelector('button[type="submit"]').disabled, false);
    }
    const f = fixture(); f.templates.get('simple-review').dataset.severityReviewFor = '999';
    assert.throws(() => prepareAssessmentUpdates(f.doc, f.result, '7'), /could not be confirmed/);
});

test('all same-report forms and Cancel are locked once; reanalysis and duplicate submissions are blocked', async () => {
    let finish; const response = new Promise(resolve => { finish = resolve; });
    const f = fixture({ responses: [() => response] });
    const save = f.controller.save(f.form);
    assert.equal(f.form.querySelector('[data-assessment-feedback]').textContent, 'Saving…');
    assert.equal(f.form.querySelector('[data-assessment-cancel]').disabled, true);
    assert.equal(f.full.querySelector('[name="severity_review_notes"]').disabled, true);
    assert.equal(f.simple.querySelector('[data-ai-analyze-form]').querySelector('button').disabled, true);
    const aiEvent = f.event(f.simple.querySelector('[data-ai-analyze-form]')); f.controller.submit(aiEvent);
    assert(aiEvent.prevented && aiEvent.stopped);
    await f.controller.save(f.full.querySelector('[data-assessment-form]')); assert.equal(f.requests.length, 1);
    f.controller.cancel(f.event(f.form.querySelector('[data-assessment-cancel]'))); assert.equal(f.close.clicks, 0);
    finish({ status: 500, ok: false, json: async () => ({}) }); await save;
    for (const wrapper of [f.full, f.simple]) {
        assert(wrapper.querySelectorAll('input, select, textarea, button').every(control => !control.disabled));
        assert.equal(wrapper.querySelector('[data-assessment-form]').querySelector('button[type="submit"]').textContent, 'Save assessment');
    }
});

test('analysis already running blocks save, including when its original modal has been removed', async () => {
    const f = fixture(), ai = f.simple.querySelector('[data-ai-analyze-form]');
    f.controller.submit(f.event(ai)); ai.dataset.busy = 'true'; ai.remove();
    await f.controller.save(f.form);
    assert.equal(f.requests.length, 0); assert.match(f.form.querySelector('[data-assessment-feedback]').textContent, /analysis to finish/);
    delete ai.dataset.busy; await f.controller.save(f.form); assert.equal(f.requests.length, 1);
});

test('422 keeps drafts, opens invalid training details, and allows corrected retry', async () => {
    const f = fixture({ responses: [{ status: 422, ok: false, json: async () => ({ errors: { training_language: ['Choose a language.'] } }) }] });
    f.simple.querySelector('details').open = false;
    await f.controller.save(f.form);
    assert.equal(f.form.querySelector('[name="severity_review_notes"]').value, 'unsaved draft');
    assert.equal(f.form.querySelector('[name="approve_ai_training"]').checked, true);
    assert.equal(f.form.querySelector('[name="training_language"]').attributes['aria-invalid'], 'true');
    assert.equal(f.simple.querySelector('details').open, true);
    assert.equal(f.form.querySelector('[data-assessment-error]').textContent, 'Choose a language.');
    f.controller.changed(f.event(f.form.querySelector('[name="training_language"]')));
    assert.equal(f.form.querySelector('[data-assessment-error]'), null);
    assert.equal(f.form.querySelector('[data-assessment-feedback]').dataset.assessmentState, 'unsaved');
    await f.controller.save(f.form); assert.equal(f.requests.length, 2);
});

test('session, conflict, server and network failures retain edits and enable retry without navigation', async () => {
    const failures = [401, 403, 409, 419, 500].map(status => ({ status, ok: false, json: async () => ({}) }));
    failures.push(() => { throw new TypeError('Network unavailable'); });
    for (const failure of failures) {
        const f = fixture({ responses: [failure] }); await f.controller.save(f.form);
        assert.equal(f.form.querySelector('[name="severity_review_notes"]').value, 'unsaved draft');
        assert.equal(f.form.querySelector('[name="training_language"]').value, 'ceb');
        assert.equal(f.form.querySelector('[data-assessment-feedback]').dataset.assessmentState, 'error');
        assert.equal(f.form.querySelector('button[type="submit"]').disabled, false);
        assert.equal(f.close.clicks, 0);
        await f.controller.save(f.form); assert.equal(f.requests.length, 2);
    }
});

test('Cancel restores database baseline over rendered old input, keeps fresh bindings, clears consent and closes only the detail', () => {
    const f = fixture(); f.simple.dataset.assessmentSaved = 'true'; f.simple.dataset.selectionEdited = 'true';
    f.form.dataset.assessmentBaseline = JSON.stringify({ severity_review_label: 'minor', severity_review_notes: 'saved internal note', severity_public_note: 'saved explanation' });
    f.form.querySelector('[name="severity_review_notes"]').value = 'new edit';
    f.controller.cancel(f.event(f.form.querySelector('[data-assessment-cancel]')));
    assert.equal(f.form.querySelector('[name="severity_review_notes"]').value, 'saved internal note');
    assert.equal(f.form.querySelector('[name="severity_public_note"]').value, 'saved explanation');
    assert.equal(f.form.querySelector('[name="severity_review_label"]').value, 'minor');
    assert.equal(f.form.querySelector('[name="training_description_sha256"]').value, 'fresh-server-hash');
    assert.equal(f.form.querySelector('[name="approve_ai_training"]').checked, false);
    assert.equal(f.form.querySelector('[name="training_language"]').value, '');
    assert.equal(f.simple.dataset.selectionEdited, undefined); assert.equal(f.close.clicks, 1);
    assert.equal(f.form.querySelector('[data-assessment-feedback]').dataset.assessmentState, 'saved');
    const inline = f.full.querySelector('[data-assessment-form]'); resetAssessment(inline);
    assert.equal(inline.querySelector('[name="severity_review_notes"]').value, '');
    assert.equal(inline.querySelector('[data-assessment-feedback]').hidden, true);
});

test('controls copied while pending unlock on failure and previously disabled controls remain disabled', async () => {
    let finish; const response = new Promise(resolve => { finish = resolve; });
    const f = fixture({ responses: [() => response] });
    const alwaysDisabled = f.form.querySelector('[name="severity_public_note"]'); alwaysDisabled.disabled = true;
    const save = f.controller.save(f.form);
    const cloned = f.simple.cloneNode(true); f.doc.append(cloned);
    finish({ status: 500, ok: false, json: async () => ({}) }); await save;
    assert.equal(alwaysDisabled.disabled, true);
    assert.equal(cloned.querySelector('[name="severity_review_notes"]').disabled, false);
    assert.equal(cloned.querySelector('[name="severity_public_note"]').disabled, true);
    assert.equal(cloned.querySelector('[data-assessment-cancel]').disabled, false);
    assert.equal(cloned.querySelector('[data-assessment-feedback]').dataset.assessmentState, 'error');
});

test('fresh report HTML opened mid-request is locked before edits and the observer is disconnected afterwards', async () => {
    let finish, mutated, disconnected = false;
    const response = new Promise(resolve => { finish = resolve; });
    class Observer {
        constructor(callback) { mutated = callback; }
        observe() {}
        disconnect() { disconnected = true; }
    }
    const f = fixture({ responses: [() => response], MutationObserverImpl: Observer });
    const save = f.controller.save(f.form);
    const reopened = review('simple'); f.doc.append(reopened); mutated(); mutated();
    assert.equal(reopened.querySelector('[name="severity_review_notes"]').disabled, true);
    assert.equal(reopened.querySelector('[data-assessment-cancel]').disabled, true);
    finish({ status: 500, ok: false, json: async () => ({}) }); await save;
    assert.equal(reopened.querySelector('[name="severity_review_notes"]').disabled, false);
    assert.equal(reopened.querySelector('[data-assessment-cancel]').disabled, false);
    assert(disconnected);
});

test('a bounded request abort preserves edits and reports uncertain save, then unlocks', async () => {
    const f = fixture(); let abort;
    const controller = initializeReportAssessments({ document: f.doc, FormDataImpl: class {},
        setTimeoutImpl: callback => { abort = callback; return 1; }, clearTimeoutImpl: () => {},
        fetchImpl: async (_url, { signal }) => new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new Error('aborted')))) });
    const save = controller.save(f.form); abort(); await save;
    assert.match(f.form.querySelector('[data-assessment-feedback]').textContent, /could not be confirmed/);
    assert.equal(f.form.querySelector('[name="severity_review_notes"]').value, 'unsaved draft');
    assert.equal(f.form.querySelector('[data-assessment-cancel]').disabled, false);
    assert(f.listeners.some(([name, , capture]) => name === 'submit' && capture === true));
});

test('repeated input and blur/change keep an identical unsaved indicator DOM untouched', () => {
    const f = fixture(), target = f.form.querySelector('[data-assessment-feedback]');
    let text = '', state = '', hidden = true;
    const writes = { text: 0, state: 0, hidden: 0 };
    Object.defineProperty(target, 'textContent', { get: () => text, set: value => { text = value; writes.text++; } });
    Object.defineProperty(target, 'hidden', { get: () => hidden, set: value => { hidden = value; writes.hidden++; } });
    Object.defineProperty(target.dataset, 'assessmentState', { get: () => state, set: value => { state = value; writes.state++; } });
    const event = f.event(f.form.querySelector('[name="severity_review_notes"]'));
    f.controller.changed(event);
    assert.equal(text, 'Unsaved changes.'); assert.equal(hidden, false);
    assert.deepEqual(writes, { text: 1, state: 1, hidden: 1 });
    f.controller.changed(event); f.controller.changed(event);
    assert.deepEqual(writes, { text: 1, state: 1, hidden: 1 }, 'A later textarea change must not recreate the existing status text node or move its scroll anchor');
});
