import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8');
const origin = 'https://rescue.example';
const target = (path, id) => `${origin}${path}?review=${id}#incident-report-${id}`;

function harness({ windows = [], matchError = false, noMatch = false, noOpen = false, openError = false, noClients = false } = {}) {
    const handlers = new Map();
    const calls = [];
    const api = {
        async matchAll(options) {
            calls.push(['matchAll', JSON.parse(JSON.stringify(options))]);
            if (matchError) throw new Error('Clients unavailable');
            return windows;
        },
        async openWindow(url) {
            calls.push(['openWindow', url]);
            if (openError) throw new Error('Window blocked');
            return {};
        },
    };
    if (noMatch) delete api.matchAll;
    if (noOpen) delete api.openWindow;
    vm.runInNewContext(source, {
        URL,
        self: {
            location: { origin },
            clients: noClients ? undefined : api,
            addEventListener: (name, handler) => handlers.set(name, handler),
        },
    });
    return {
        calls,
        async click(data, { closeError = false } = {}) {
            let closed = 0;
            const lifetimes = [];
            const notification = {
                data,
                close() {
                    closed++;
                    if (closeError) throw new Error('Already closed');
                },
            };
            handlers.get('notificationclick')({ notification, waitUntil: promise => lifetimes.push(promise) });
            assert.equal(closed, 1);
            assert.equal(lifetimes.length, 1, 'The worker keeps the click navigation alive');
            await lifetimes[0];
        },
    };
}

function windowClient(url, calls, { navigateError = false, focusError = false, noNavigate = false, noFocus = false, nullNavigation = false } = {}) {
    const client = {
        url,
        async navigate(destination) {
            calls.push(['navigate', destination]);
            if (navigateError) throw new Error('Tab closed');
            return nullNavigation ? null : client;
        },
        async focus() {
            calls.push(['focus']);
            if (focusError) throw new Error('Focus blocked');
            return client;
        },
    };
    if (noNavigate) delete client.navigate;
    if (noFocus) delete client.focus;
    return client;
}

for (const path of ['/reports', '/lora-reports']) {
    test(`notification click opens the exact ${path} review in an existing admin tab`, async () => {
        const actions = [];
        const client = windowClient(`${origin}/admin/dashboard`, actions);
        const worker = harness({ windows: [client] });
        await worker.click({ url: target(path, 42), reportId: 42 });
        assert.deepEqual(actions, [['navigate', target(path, 42)], ['focus']]);
        assert.deepEqual(worker.calls, [['matchAll', { type: 'window', includeUncontrolled: true }]]);
    });
}

test('an exact existing review tab is preferred and reloaded even if its modal was closed', async () => {
    const unrelatedActions = [], exactActions = [];
    const other = windowClient(`${origin}/monitoring`, unrelatedActions);
    const exact = windowClient(target('/reports', 7), exactActions);
    const worker = harness({ windows: [other, exact] });
    await worker.click({ url: target('/reports', 7) });
    assert.deepEqual(unrelatedActions, []);
    assert.deepEqual(exactActions, [['navigate', target('/reports', 7)], ['focus']]);
    assert.equal(worker.calls.some(call => call[0] === 'openWindow'), false);
});

test('a notification opens a new window without replacing civilian forms or unrelated sites', async () => {
    const actions = [];
    const windows = ['/reports/create', '/reports/drafts', '/account/verify', '/login'].map(path => windowClient(origin + path, actions));
    windows.push(windowClient('https://another.example/admin/dashboard', actions));
    const worker = harness({ windows });
    await worker.click({ url: target('/lora-reports', 16) });
    assert.deepEqual(actions, []);
    assert.deepEqual(worker.calls.at(-1), ['openWindow', target('/lora-reports', 16)]);
});

test('review targets discard stale filters and correct an unrelated hash', async () => {
    const worker = harness();
    await worker.click({ url: `${origin}/reports?status=resolved&page=99&review=25#incident-report-1`, reportId: '25' });
    assert.deepEqual(worker.calls.at(-1), ['openWindow', target('/reports', 25)]);
});

const invalidPayloads = [
    undefined, {}, { url: null },
    { url: 'https://another.example/reports?review=1' },
    { url: 'javascript:alert(1)' },
    { url: `${origin.replace('https://', 'https://user:pass@')}/reports?review=1` },
    { url: `${origin}:444/reports?review=1` },
    { url: '/reports?review=1' },
    { url: `${origin}/reports/create?review=1` },
    { url: `${origin}/reports?review=0` },
    { url: `${origin}/reports?review=-1` },
    { url: `${origin}/reports?review=1.5` },
    { url: `${origin}/reports?review=01` },
    { url: `${origin}/reports?review=9007199254740992` },
    { url: `${origin}/reports?review=1&review=2` },
    { url: target('/reports', 2), reportId: 3 },
];
test('legacy and invalid notification data safely fall back to monitoring', async t => {
    for (const [index, payload] of invalidPayloads.entries()) {
        await t.test(`payload ${index + 1}`, async () => {
            const worker = harness();
            await worker.click(payload);
            assert.deepEqual(worker.calls.at(-1), ['openWindow', `${origin}/monitoring`]);
        });
    }
});

test('matching a LoRa list tab navigates to the notification report rather than its old review', async () => {
    const actions = [];
    const worker = harness({ windows: [windowClient(target('/lora-reports', 10), actions)] });
    await worker.click({ url: target('/lora-reports', 11) });
    assert.deepEqual(actions, [['navigate', target('/lora-reports', 11)], ['focus']]);
});

test('navigation and focus failures fall back to a new exact review window', async t => {
    for (const options of [{ navigateError: true }, { nullNavigation: true }, { focusError: true }, { noNavigate: true }, { noFocus: true }]) {
        await t.test(JSON.stringify(options), async () => {
            const actions = [];
            const worker = harness({ windows: [windowClient(`${origin}/monitoring`, actions, options)] });
            await worker.click({ url: target('/reports', 8) });
            assert.deepEqual(worker.calls.at(-1), ['openWindow', target('/reports', 8)]);
        });
    }
});

test('missing or rejected client lookup still opens a new window', async t => {
    for (const options of [{ matchError: true }, { noMatch: true }]) {
        await t.test(JSON.stringify(options), async () => {
            const worker = harness(options);
            await worker.click({ url: target('/reports', 9) });
            assert.deepEqual(worker.calls.at(-1), ['openWindow', target('/reports', 9)]);
        });
    }
});

test('blocked or unavailable browser window APIs do not reject the worker lifetime', async t => {
    for (const options of [{ openError: true }, { noOpen: true }, { noClients: true }]) {
        await t.test(JSON.stringify(options), async () => {
            const worker = harness(options);
            await worker.click({ url: target('/reports', 9) });
        });
    }
});

test('a notification close error cannot prevent opening its report', async () => {
    const worker = harness();
    await worker.click({ url: target('/reports', 12) }, { closeError: true });
    assert.deepEqual(worker.calls.at(-1), ['openWindow', target('/reports', 12)]);
});
