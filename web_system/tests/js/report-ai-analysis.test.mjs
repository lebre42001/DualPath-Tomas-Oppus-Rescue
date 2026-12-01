import test from 'node:test';
import assert from 'node:assert/strict';
import { severityReviewHtml, preserveReviewDraft } from '../../resources/js/report-ai-analysis.js';

test('each report-review copy selects its own simple or full response layout', () => {
    const result = { review_html: '<div>Full form</div>', simple_review_html: '<div>Simple form</div>' };
    assert.equal(severityReviewHtml(result, { dataset: { severityReviewMode: 'simple' } }), result.simple_review_html);
    assert.equal(severityReviewHtml(result, { dataset: { severityReviewMode: 'full' } }), result.review_html);
    assert.equal(severityReviewHtml(result, { dataset: {} }), result.review_html, 'Existing full-page wrappers remain supported');
});

test('a missing simple response fails clearly instead of silently expanding the modal', () => {
    for (const value of [undefined, null, '', '  ', {}]) {
        assert.throws(() => severityReviewHtml({ review_html: '<div>Full form</div>', simple_review_html: value },
            { dataset: { severityReviewMode: 'simple' } }), /incomplete result.*retry/i);
    }
    assert.throws(() => severityReviewHtml({ simple_review_html: '<div>Simple form</div>' }, { dataset: {} }), /incomplete result/i);
});

function review({ notes = '', publicNote = '', approval = false, language = '', severity = 'critical',
    defaultSeverity = 'critical', edited = false, disclosureStates = [false, false, false], hash = 'fresh-description-hash', incidentType = 'Road Accident' } = {}) {
    const fields = {
        severity_review_notes: { value: notes }, severity_public_note: { value: publicNote },
        approve_ai_training: { type: 'checkbox', checked: approval, indeterminate: false },
        training_language: { value: language }, training_description_sha256: { value: hash },
        training_incident_type: { value: incidentType },
        severity_review_label: { value: severity, options: ['minor', 'serious', 'critical', 'needs_review'].map(value => ({ value, defaultSelected: value === defaultSeverity })) },
    };
    const notices = [];
    const details = ['AI details', 'Sender explanation', 'AI training'].map((textContent, i) => ({
        open: disclosureStates[i], querySelector: selector => selector === 'summary' ? { textContent } : null,
        append: notice => notices.push(notice),
    }));
    return { fields, details, notices, dataset: edited ? { selectionEdited: 'true' } : {},
        ownerDocument: { createElement: () => ({ dataset: {}, attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } }) },
        append: notice => notices.push(notice),
        querySelector: selector => fields[selector.match(/^\[name="([^"]+)"\]$/)?.[1]] ?? null,
        querySelectorAll: selector => selector === 'details' ? details : [],
    };
}

test('cleared notes, sender explanation, training draft and open/closed details survive reanalysis', () => {
    const current = review({ notes: '', publicNote: 'Sender-safe draft.', approval: true, language: 'ceb',
        disclosureStates: [true, false, true], hash: 'current-server-hash' });
    const replacement = review({ notes: 'Server-saved note to clear.', publicNote: 'Server note',
        disclosureStates: [false, true, false], hash: 'current-server-hash' });
    preserveReviewDraft(current, replacement);
    assert.equal(replacement.fields.severity_review_notes.value, '', 'An intentional clearing must not restore old notes');
    assert.equal(replacement.fields.severity_public_note.value, 'Sender-safe draft.');
    assert.equal(replacement.fields.approve_ai_training.checked, true);
    assert.equal(replacement.fields.training_language.value, 'ceb');
    assert.deepEqual(replacement.details.map(item => item.open), [true, false, true]);
    assert.equal(replacement.fields.training_description_sha256.value, 'current-server-hash', 'Keep server validation bindings fresh');
    assert.equal(replacement.fields.training_incident_type.value, 'Road Accident');
    assert.equal(replacement.notices.length, 0, 'Unchanged description and incident type retain the existing consent');
});

test('untouched severity follows the new suggestion while explicit edits remain selected', () => {
    const untouched = review(), updated = review({ severity: 'serious', defaultSeverity: 'serious' });
    preserveReviewDraft(untouched, updated);
    assert.equal(updated.fields.severity_review_label.value, 'serious');
    for (const current of [review({ severity: 'minor' }), review({ edited: true })]) {
        const next = review({ severity: 'serious', defaultSeverity: 'serious' });
        preserveReviewDraft(current, next);
        assert.equal(next.fields.severity_review_label.value, current.fields.severity_review_label.value);
        assert.equal(next.dataset.selectionEdited, 'true');
    }
});

test('different full-page and modal copies retain independent current drafts', () => {
    const full = review({ notes: 'Full-page draft.', language: 'en' });
    const modal = review({ notes: 'Modal draft edited during analysis.', publicNote: '', language: 'mixed', approval: true });
    const nextFull = review(), nextModal = review({ publicNote: 'Saved explanation' });
    preserveReviewDraft(full, nextFull);
    preserveReviewDraft(modal, nextModal);
    assert.equal(nextFull.fields.severity_review_notes.value, 'Full-page draft.');
    assert.equal(nextModal.fields.severity_review_notes.value, 'Modal draft edited during analysis.');
    assert.equal(nextModal.fields.severity_public_note.value, '');
    assert.equal(nextFull.fields.approve_ai_training.checked, false);
    assert.equal(nextModal.fields.approve_ai_training.checked, true);
    assert.equal(nextFull.fields.training_language.value, 'en');
    assert.equal(nextModal.fields.training_language.value, 'mixed');
});

test('changed description or incident type clears prior training consent and opens a review notice', () => {
    for (const change of [{ hash: 'changed-description-hash' }, { incidentType: 'Fire Incident' }]) {
        const current = review({ notes: 'Keep my internal note.', publicNote: 'Keep sender explanation.', approval: true,
            language: 'ceb', disclosureStates: [false, false, false] });
        current.fields.approve_ai_training.indeterminate = true;
        const replacement = review({ ...change, approval: true, language: 'en' });
        preserveReviewDraft(current, replacement);
        assert.equal(replacement.fields.approve_ai_training.checked, false);
        assert.equal(replacement.fields.approve_ai_training.indeterminate, false);
        assert.equal(replacement.fields.training_language.value, '');
        assert.equal(replacement.fields.training_description_sha256.value, change.hash ?? 'fresh-description-hash');
        assert.equal(replacement.fields.training_incident_type.value, change.incidentType ?? 'Road Accident');
        assert.equal(replacement.fields.severity_review_notes.value, 'Keep my internal note.');
        assert.equal(replacement.fields.severity_public_note.value, 'Keep sender explanation.');
        assert.equal(replacement.details[2].open, true);
        assert.equal(replacement.notices[0].attributes.role, 'status');
        assert.equal(replacement.notices[0].textContent, 'Report details changed. Review the description before approving AI training again.');
    }
});

test('missing or empty description/type bindings never carry training approval forward', () => {
    for (const name of ['training_description_sha256', 'training_incident_type']) {
        for (const side of ['source', 'replacement']) {
            for (const missing of [true, false]) {
                const current = review({ approval: true, language: 'mixed' });
                const replacement = review({ approval: true, language: 'en' });
                const target = side === 'source' ? current : replacement;
                if (missing) delete target.fields[name]; else target.fields[name].value = '  ';
                preserveReviewDraft(current, replacement);
                assert.equal(replacement.fields.approve_ai_training.checked, false);
                assert.equal(replacement.fields.training_language.value, '');
                assert.equal(replacement.details[2].open, true);
                assert.equal(replacement.notices.length, 1);
            }
        }
    }
});

test('the full-page form also shows an inline notice when changed content invalidates consent', () => {
    const current = review({ approval: true, language: 'en' });
    const replacement = review({ hash: 'updated-server-hash', approval: true, language: 'en' });
    replacement.querySelectorAll = () => [];
    preserveReviewDraft(current, replacement);
    assert.equal(replacement.fields.approve_ai_training.checked, false);
    assert.equal(replacement.fields.training_language.value, '');
    assert.equal(replacement.notices.length, 1);
    assert.equal(replacement.notices[0].dataset.aiTrainingFeedback, '');
});
