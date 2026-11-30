(() => {
    const text = (tag, value, className = '') => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = value == null || value === '' ? 'Not supplied' : String(value);
        return element;
    };

    const formatTime = (value) => {
        if (!value) return 'Not recorded';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? 'Not available' : new Intl.DateTimeFormat('en-PH', {
            dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila',
        }).format(date);
    };

    const addField = (list, label, value) => {
        const wrapper = document.createElement('div');
        wrapper.append(text('dt', label), text('dd', value));
        list.append(wrapper);
    };

    const renderCandidate = (candidate) => {
        const article = document.createElement('article');
        article.className = 'lora-related-candidate';
        const title = text('h4', `${candidate.candidate.report_code} · ${candidate.candidate.origin_node}`);
        article.append(title);

        const metadata = document.createElement('dl');
        metadata.className = 'lora-related-metadata';
        addField(metadata, 'Reporter name (self-declared)', candidate.candidate.reporter_name || 'Not supplied');
        addField(metadata, 'Registered origin-node location', candidate.candidate.location_text || 'Not configured');
        addField(metadata, 'Registered node coordinates', candidate.candidate.registered_coordinates || 'Not available');
        addField(metadata, 'Incident landmark', candidate.candidate.landmark || 'Not supplied');
        addField(metadata, candidate.candidate.receipt_label, formatTime(candidate.candidate.receipt_at));
        addField(metadata, 'Existing verification', candidate.candidate.verification.replaceAll('_', ' '));
        article.append(metadata);

        if (candidate.candidate.missing_information?.length) {
            article.append(text('h5', 'Missing information to check'));
            const missing = document.createElement('ul');
            candidate.candidate.missing_information.forEach((item) => missing.append(text('li', item)));
            article.append(missing);
        }

        article.append(text('h5', 'Original description'));
        article.append(text('p', candidate.candidate.description || 'No description provided.', 'lora-review-description'));

        if (candidate.reasons?.length) {
            article.append(text('h5', 'Why it was suggested'));
            const reasons = document.createElement('ul');
            candidate.reasons.forEach((reason) => reasons.append(text('li', reason)));
            article.append(reasons);
        }
        if (candidate.cautions?.length) {
            const cautions = document.createElement('ul');
            cautions.className = 'lora-related-cautions';
            candidate.cautions.forEach((caution) => cautions.append(text('li', caution)));
            article.append(cautions);
        }

        const action = document.createElement('a');
        action.className = 'btn btn-secondary';
        action.href = candidate.compare_url;
        action.textContent = 'Compare original reports';
        article.append(action);
        return article;
    };

    document.addEventListener('click', async (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-lora-related-load]') : null;
        if (!button) return;

        const section = button.closest('[data-lora-related-reports]');
        const results = section?.querySelector('[data-lora-related-results]');
        const windowLine = section?.querySelector('[data-lora-related-window]');
        if (!section || !results) return;

        button.disabled = true;
        button.textContent = 'Checking…';
        results.replaceChildren(text('p', 'Comparing the available LoRa reports…', 'section-copy'));

        try {
            const response = await fetch(section.dataset.endpoint, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error(`Related-report request failed (${response.status}).`);
            const data = await response.json();

            if (windowLine && data.search_window?.start && data.search_window?.end) {
                windowLine.textContent = `Search window: ${formatTime(data.search_window.start)} to ${formatTime(data.search_window.end)} (server receipt/record time, not incident time).`;
            }

            results.replaceChildren(text('p', data.message || 'Related-report analysis is unavailable.', 'section-copy'));
            if (data.state === 'matches') {
                const list = document.createElement('div');
                list.className = 'lora-related-candidates';
                data.candidates.forEach((candidate) => list.append(renderCandidate(candidate)));
                results.append(list);
            }
        } catch {
            results.replaceChildren(text('p', 'Related-report analysis is unavailable right now. You can still review and verify this report using the existing controls.', 'section-copy'));
        } finally {
            button.disabled = false;
            button.textContent = 'Refresh suggestions';
        }
    });
})();
