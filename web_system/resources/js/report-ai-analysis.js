const incompleteResult = () => new Error('Analysis returned an incomplete result. Please retry.');
const requiredHtml = (value) => {
    if (typeof value !== 'string' || !value.trim()) throw incompleteResult();
    return value;
};

export function severityReviewHtml(result, target) {
    return requiredHtml(target.dataset.severityReviewMode === 'simple' ? result.simple_review_html : result.review_html);
}

// Preserve each copy's current draft, including changes made during the request.
// Description hashes and incident type remain the fresh server-rendered values.
export function preserveReviewDraft(source, replacement) {
    for (const name of ['severity_review_notes', 'severity_public_note']) {
        const current = source.querySelector(`[name="${name}"]`);
        const next = replacement.querySelector(`[name="${name}"]`);
        if (!current || !next) continue;
        if (current.type === 'checkbox') { next.checked = current.checked; next.indeterminate = current.indeterminate; }
        else next.value = current.value;
    }
    const sameTrainingContent = ['training_description_sha256', 'training_incident_type'].every(name => {
        const current = source.querySelector(`[name="${name}"]`)?.value;
        const next = replacement.querySelector(`[name="${name}"]`)?.value;
        return typeof current === 'string' && current.trim() !== ''
            && typeof next === 'string' && next.trim() !== '' && current === next;
    });
    const currentApproval = source.querySelector('[name="approve_ai_training"]');
    const nextApproval = replacement.querySelector('[name="approve_ai_training"]');
    if (nextApproval) {
        nextApproval.checked = sameTrainingContent && !!currentApproval?.checked;
        nextApproval.indeterminate = sameTrainingContent && !!currentApproval?.indeterminate;
    }
    const nextLanguage = replacement.querySelector('[name="training_language"]');
    if (nextLanguage) nextLanguage.value = sameTrainingContent ? source.querySelector('[name="training_language"]')?.value ?? '' : '';
    const selection = source.querySelector('[name="severity_review_label"]');
    const defaultSelection = Array.from(selection?.options ?? []).find(option => option.defaultSelected)?.value ?? '';
    if (selection && (source.dataset.selectionEdited === 'true' || selection.value !== defaultSelection)) {
        const next = replacement.querySelector('[name="severity_review_label"]');
        if (next) { next.value = selection.value; replacement.dataset.selectionEdited = 'true'; }
    }
    const disclosures = new Map(Array.from(source.querySelectorAll('details')).map(details => [
        details.querySelector('summary')?.textContent.trim(), details.open,
    ]));
    replacement.querySelectorAll('details').forEach(details => {
        const label = details.querySelector('summary')?.textContent.trim();
        if (disclosures.has(label)) details.open = disclosures.get(label);
    });
    if (!sameTrainingContent) {
        const trainingDetails = Array.from(replacement.querySelectorAll('details'))
            .find(details => details.querySelector('summary')?.textContent.trim() === 'AI training');
        if (trainingDetails) trainingDetails.open = true;
        const notice = replacement.ownerDocument.createElement('p');
        notice.dataset.aiTrainingFeedback = '';
        notice.setAttribute('role', 'status');
        notice.textContent = 'Report details changed. Review the description before approving AI training again.';
        (trainingDetails?.querySelector('.stack') ?? trainingDetails ?? nextApproval?.closest?.('.field') ?? replacement).append(notice);
    }
}

function resultRoot(html, selector, key, reportId) {
    const template = document.createElement('template');
    template.innerHTML = requiredHtml(html);
    const root = template.content.querySelector(selector);
    if (!root || root.dataset[key] !== reportId) throw incompleteResult();
    return root.cloneNode(true);
}

// Delegation also handles forms cloned into the report modal.
if (typeof document !== 'undefined') {
document.addEventListener('change', (event) => {
    if (event.target.matches?.('[name="severity_review_label"]')) {
        const review = event.target.closest('[data-severity-review-for]');
        if (review) review.dataset.selectionEdited = 'true';
    }
});
document.addEventListener('submit', async (event) => {
    const form = event.target.closest?.('[data-ai-analyze-form]');
    if (!form) return;
    event.preventDefault();
    if (form.dataset.busy === 'true') return;
    form.dataset.busy = 'true';
    const button = form.querySelector('button[type="submit"]');
    const originalLabel = button?.textContent;
    if (button) { button.disabled = true; button.textContent = 'Analyzing description…'; }
    const reportId = form.dataset.reportId;
    const modal = form.closest('[data-report-detail-modal]');
    const feedback = form.parentElement.querySelector('[data-ai-analysis-feedback]');
    if (feedback) { feedback.hidden = false; feedback.textContent = 'Analyzing description…'; }
    try {
        const response = await fetch(form.action, {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(form),
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.message || 'Analysis failed. Refresh your session and try again.');
        if (String(result.report_id) !== reportId) throw incompleteResult();
        requiredHtml(result.analysis_html); requiredHtml(result.review_html); requiredHtml(result.message);
        // Prepare and validate every needed variant before replacing any live UI.
        const analysisUpdates = Array.from(document.querySelectorAll('[data-ai-analysis-for]'))
            .filter(target => target.dataset.aiAnalysisFor === reportId).map(target => ({ target,
                replacement: resultRoot(target.dataset.aiAnalysisLayout === 'compact' ? result.compact_html : result.analysis_html,
                    '[data-ai-analysis-for]', 'aiAnalysisFor', reportId),
            }));
        const reviewUpdates = Array.from(document.querySelectorAll('[data-severity-review-for]'))
            .filter(target => target.dataset.severityReviewFor === reportId).map(target => {
                const replacement = resultRoot(severityReviewHtml(result, target), '[data-severity-review-for]', 'severityReviewFor', reportId);
                if ((target.dataset.severityReviewMode === 'simple') !== (replacement.dataset.severityReviewMode === 'simple')
                    || !replacement.querySelector('[name="severity_review_notes"]') || !replacement.querySelector('[name="severity_review_label"]')) {
                    throw incompleteResult();
                }
                preserveReviewDraft(target, replacement);
                return { target, replacement };
            });
        analysisUpdates.forEach(({ target, replacement }) => target.replaceWith(replacement));
        if (result.current_severity_category) {
            document.querySelectorAll('[data-current-category-for]').forEach((target) => {
                if (target.dataset.currentCategoryFor !== reportId) return;
                target.textContent = result.current_severity_category;
                target.classList.remove('red', 'amber', 'green', 'blue', 'neutral');
                target.classList.add(({ Critical: 'red', Serious: 'amber', Minor: 'green' })[result.current_severity_category] ?? 'blue');
            });
        }
        reviewUpdates.forEach(({ target, replacement }) => target.replaceWith(replacement));
        document.querySelectorAll('[data-ai-analysis-for], [data-severity-review-for]').forEach((target) => {
            if ((target.dataset.aiAnalysisFor ?? target.dataset.severityReviewFor) !== reportId) return;
            const message = target.querySelector('[data-ai-analysis-feedback]');
            if (message) { message.hidden = false; message.textContent = result.message; }
        });
        const visibleResult = modal?.querySelector('[data-ai-analysis-for]');
        visibleResult?.focus({ preventScroll: true });
        visibleResult?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
        if (feedback) { feedback.hidden = false; feedback.textContent = error.message || 'Unable to analyze. Please retry.'; }
    } finally {
        delete form.dataset.busy;
        if (button?.isConnected) { button.disabled = false; button.textContent = originalLabel; }
    }
});
}
