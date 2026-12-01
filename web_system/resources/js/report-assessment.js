const reviewSelector = '[data-severity-review-for]';
const formSelector = '[data-assessment-form]';
const uncertainSave = 'Save could not be confirmed. Reopen this report to check the saved assessment before retrying.';
const incompleteResult = () => new Error(uncertainSave);

function feedback(form, state, message) {
    const target = form.querySelector('[data-assessment-feedback]');
    if (!target) return;
    if (target.dataset.assessmentState !== state) target.dataset.assessmentState = state;
    // Replacing identical text on textarea blur can move the mobile scroll anchor.
    if (target.textContent !== message) target.textContent = message;
    if (target.hidden !== !message) target.hidden = !message;
}

function clearErrors(form) {
    form.querySelectorAll('[data-assessment-error]').forEach(error => error.remove());
    form.querySelectorAll('[data-assessment-invalid]').forEach(field => {
        field.removeAttribute('aria-invalid');
        delete field.dataset.assessmentInvalid;
    });
}

function clearTraining(root) {
    const approval = root.querySelector('[name="approve_ai_training"]');
    if (approval) { approval.checked = false; approval.defaultChecked = false; approval.indeterminate = false; }
    const language = root.querySelector('[name="training_language"]');
    if (language) {
        language.value = '';
        Array.from(language.options ?? []).forEach(option => { option.defaultSelected = option.value === ''; });
    }
}

// A confirmed save uses server fields, not the draft that was submitted.
export function prepareSavedReview(source, replacement, message) {
    const disclosures = new Map(Array.from(source.querySelectorAll('details')).map(details => [
        details.querySelector('summary')?.textContent.trim(), details.open,
    ]));
    replacement.querySelectorAll('details').forEach(details => {
        const label = details.querySelector('summary')?.textContent.trim();
        if (disclosures.has(label)) details.open = disclosures.get(label);
    });
    clearTraining(replacement);
    delete replacement.dataset.selectionEdited;
    replacement.dataset.assessmentSaved = 'true';
    const form = replacement.querySelector(formSelector);
    clearErrors(form);
    feedback(form, 'saved', message);
    return replacement;
}

export function resetAssessment(form) {
    form.reset();
    try {
        const baseline = JSON.parse(form.dataset.assessmentBaseline || '{}');
        for (const name of ['severity_review_label', 'severity_review_notes', 'severity_public_note']) {
            const field = form.querySelector(`[name="${name}"]`);
            if (field && typeof baseline[name] === 'string') field.value = baseline[name];
        }
    } catch { /* Older cached markup can still reset to its rendered defaults. */ }
    clearTraining(form);
    clearErrors(form);
    const review = form.closest(reviewSelector);
    if (review) delete review.dataset.selectionEdited;
    feedback(form, review?.dataset.assessmentSaved === 'true' ? 'saved' : '',
        review?.dataset.assessmentSaved === 'true' ? 'Assessment saved.' : '');
}

function parseRoot(doc, html, selector, key, reportId) {
    if (typeof html !== 'string' || !html.trim()) throw incompleteResult();
    const template = doc.createElement('template');
    template.innerHTML = html;
    const root = template.content.querySelector(selector);
    if (!root || root.dataset[key] !== reportId) throw incompleteResult();
    return root;
}

// Validate all variants before replacing anything, even if a variant is offscreen.
export function prepareAssessmentUpdates(doc, result, reportId) {
    if (!result || String(result.report_id) !== reportId || typeof result.message !== 'string' || !result.message.trim()
        || typeof result.current_severity_category !== 'string' || !result.current_severity_category.trim()) throw incompleteResult();
    const analyses = {};
    for (const [mode, key] of [['full', 'analysis_html'], ['compact', 'compact_html']]) {
        const root = parseRoot(doc, result[key], '[data-ai-analysis-for]', 'aiAnalysisFor', reportId);
        if (root.dataset.aiAnalysisLayout !== mode) throw incompleteResult();
        analyses[mode] = root;
    }
    const reviews = {};
    for (const [mode, key] of [['full', 'review_html'], ['simple', 'simple_review_html']]) {
        const root = parseRoot(doc, result[key], reviewSelector, 'severityReviewFor', reportId);
        const form = root.querySelector(formSelector);
        if (root.dataset.severityReviewMode !== mode || form?.dataset.reportId !== reportId
            || !form.querySelector('[name="severity_review_notes"]') || !form.querySelector('[name="severity_review_label"]')
            || !form.querySelector('[data-assessment-feedback]')) throw incompleteResult();
        reviews[mode] = root;
    }
    return {
        analyses: Array.from(doc.querySelectorAll('[data-ai-analysis-for]')).filter(target => target.dataset.aiAnalysisFor === reportId)
            .map(target => ({ target, replacement: analyses[target.dataset.aiAnalysisLayout === 'compact' ? 'compact' : 'full'].cloneNode(true) })),
        reviews: Array.from(doc.querySelectorAll(reviewSelector)).filter(target => target.dataset.severityReviewFor === reportId)
            .map(target => ({ target, replacement: prepareSavedReview(target,
                reviews[target.dataset.severityReviewMode === 'simple' ? 'simple' : 'full'].cloneNode(true), result.message) })),
    };
}

export function assessmentErrorMessage(status) {
    if (status === 422) return 'Check the highlighted fields, then save again.';
    if (status === 409) return 'Report details changed. Reopen this report to review the latest details before saving again. Your changes are still shown here.';
    if ([401, 403, 419].includes(status)) return 'Your session may have expired. Sign in again and reopen this report before saving. Your changes are still shown here.';
    return uncertainSave;
}

function showValidationErrors(doc, form, errors) {
    if (!errors || typeof errors !== 'object') return;
    const allowed = ['severity_review_label', 'severity_review_notes', 'severity_public_note', 'approve_ai_training',
        'training_language', 'training_description_sha256', 'training_incident_type'];
    for (const name of allowed) {
        const messages = Array.isArray(errors[name]) ? errors[name] : [errors[name]];
        const text = messages.filter(message => typeof message === 'string').join(' ');
        if (!text) continue;
        const error = doc.createElement('p');
        error.dataset.assessmentError = '';
        error.setAttribute('role', 'alert');
        error.textContent = text;
        form.insertBefore(error, form.querySelector('[data-assessment-feedback]'));
        const field = form.querySelector(`[name="${name}"]`);
        if (field) {
            field.setAttribute('aria-invalid', 'true');
            field.dataset.assessmentInvalid = '';
            const details = field.closest('details');
            if (details) details.open = true;
        }
    }
}

export function initializeReportAssessments({ document: doc = globalThis.document, fetchImpl = globalThis.fetch,
    FormDataImpl = globalThis.FormData, AbortControllerImpl = globalThis.AbortController,
    MutationObserverImpl = globalThis.MutationObserver,
    setTimeoutImpl = globalThis.setTimeout, clearTimeoutImpl = globalThis.clearTimeout, timeoutMs = 30000 } = {}) {
    const pending = new Map();
    const analyses = new Map();
    let serial = 0;
    const matchingForms = (reportId) => Array.from(doc.querySelectorAll(`${formSelector}, [data-ai-analyze-form]`))
        .filter(form => form.dataset.reportId === reportId);
    const lock = (reportId) => {
        const token = String(++serial);
        const controls = [];
        const forms = new Set();
        const lockCopies = () => matchingForms(reportId).forEach(form => {
            if (forms.has(form)) return;
            forms.add(form);
            form.dataset.assessmentBusy = 'true';
            form.setAttribute('aria-busy', 'true');
            form.querySelectorAll('input, select, textarea, button, fieldset').forEach(control => {
                if (control.dataset.assessmentLock === token) return;
                control.dataset.assessmentLock = token;
                control.dataset.assessmentWasDisabled = String(control.disabled);
                if (form.matches(formSelector) && control.matches('button[type="submit"]')) {
                    control.dataset.assessmentOriginalLabel = control.textContent;
                    control.textContent = 'Saving…';
                }
                control.disabled = true;
                controls.push(control);
            });
            if (form.matches(formSelector)) { clearErrors(form); feedback(form, 'saving', 'Saving…'); }
        });
        lockCopies();
        // A reopened history result can contain fresh HTML rather than a locked clone.
        const observer = MutationObserverImpl ? new MutationObserverImpl(lockCopies) : null;
        observer?.observe(doc.body ?? doc.documentElement, { childList: true, subtree: true });
        return () => {
            observer?.disconnect();
            // Include copies cloned into the modal while this request was pending.
            const current = Array.from(doc.querySelectorAll('[data-assessment-lock]'));
            new Set([...controls, ...current]).forEach(control => {
                if (control.dataset.assessmentLock !== token) return;
                control.disabled = control.dataset.assessmentWasDisabled === 'true';
                if (control.dataset.assessmentOriginalLabel !== undefined) control.textContent = control.dataset.assessmentOriginalLabel;
                delete control.dataset.assessmentLock;
                delete control.dataset.assessmentWasDisabled;
                delete control.dataset.assessmentOriginalLabel;
            });
            matchingForms(reportId).forEach(form => { delete form.dataset.assessmentBusy; form.removeAttribute('aria-busy'); });
        };
    };
    const save = async (form) => {
        const reportId = form.dataset.reportId;
        if (!reportId || pending.has(reportId)) return;
        if (analyses.get(reportId)?.dataset.busy === 'true'
            || matchingForms(reportId).some(candidate => candidate.matches('[data-ai-analyze-form]') && candidate.dataset.busy === 'true')) {
            feedback(form, 'error', 'Wait for description analysis to finish, then save your assessment.');
            return;
        }
        pending.set(reportId, true);
        let release = () => {}, timer;
        try {
            // Disabled controls are omitted from FormData, so collect the draft first.
            const body = new FormDataImpl(form);
            release = lock(reportId);
            const controller = new AbortControllerImpl();
            timer = setTimeoutImpl(() => controller.abort(), timeoutMs);
            const response = await fetchImpl(form.action, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body,
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || response.redirected) {
                const status = response.redirected ? 419 : response.status;
                matchingForms(reportId).filter(candidate => candidate.matches(formSelector)).forEach(candidate => {
                    clearErrors(candidate);
                    showValidationErrors(doc, candidate, result.errors);
                    feedback(candidate, 'error', assessmentErrorMessage(status));
                });
                return;
            }
            const updates = prepareAssessmentUpdates(doc, result, reportId);
            updates.analyses.forEach(({ target, replacement }) => target.replaceWith(replacement));
            updates.reviews.forEach(({ target, replacement }) => target.replaceWith(replacement));
            doc.querySelectorAll('[data-current-category-for]').forEach(target => {
                if (target.dataset.currentCategoryFor !== reportId) return;
                target.textContent = result.current_severity_category;
                target.classList.remove('red', 'amber', 'green', 'blue', 'neutral');
                target.classList.add(({ Critical: 'red', Serious: 'amber', Minor: 'green' })[result.current_severity_category] ?? 'blue');
            });
        } catch {
            matchingForms(reportId).filter(candidate => candidate.matches(formSelector))
                .forEach(candidate => feedback(candidate, 'error', uncertainSave));
        } finally {
            clearTimeoutImpl(timer);
            release();
            pending.delete(reportId);
        }
    };
    const submit = (event) => {
        const form = event.target.closest?.(`${formSelector}, [data-ai-analyze-form]`);
        if (!form) return;
        if (form.matches('[data-ai-analyze-form]')) {
            if (pending.has(form.dataset.reportId)) {
                event.preventDefault();
                event.stopImmediatePropagation();
            } else {
                // Retain the initiating form if its modal is closed mid-analysis.
                if (analyses.get(form.dataset.reportId)?.dataset.busy !== 'true') analyses.set(form.dataset.reportId, form);
            }
            return;
        }
        event.preventDefault();
        return save(form);
    };
    const changed = (event) => {
        const form = event.target.closest?.(formSelector);
        if (!form || pending.has(form.dataset.reportId)) return;
        clearErrors(form);
        feedback(form, 'unsaved', 'Unsaved changes.');
    };
    const cancel = (event) => {
        const button = event.target.closest?.('[data-assessment-cancel]');
        const form = button?.closest(formSelector);
        if (!form) return;
        event.preventDefault();
        if (pending.has(form.dataset.reportId) || button.disabled) return;
        resetAssessment(form);
        form.closest('[data-report-detail-modal]')?.querySelector('[data-report-detail-modal-close]')?.click();
    };
    // Capture prevents the existing AI listener from starting during a save.
    doc.addEventListener('submit', submit, true);
    doc.addEventListener('input', changed);
    doc.addEventListener('change', changed);
    doc.addEventListener('click', cancel);
    return { save, submit, changed, cancel };
}

if (typeof document !== 'undefined') initializeReportAssessments();
