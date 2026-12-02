import test from 'node:test';
import assert from 'node:assert/strict';
import { maybeShowBrowserNotification, reportNotificationUrl } from '../../resources/js/report-notifications.js';

const origin = 'https://admin.test';
const incident = (id = 701, transmission_type = 'online') => ({ id, transmission_type, incident_type: 'Road Accident' });

function fixture({ permission = 'granted', registration, workerFails = false, constructorFails = false, focusFails = false, closeFails = false } = {}) {
    const shown = [], constructed = [], navigated = [];
    let focused = 0, closed = 0;
    class BrowserNotification {
        static permission = permission;
        constructor(title, options) {
            if (constructorFails) throw new Error('Constructor not supported');
            this.title = title; this.options = options; constructed.push(this);
        }
        close() { closed++; if (closeFails) throw new Error('Already closed'); }
    }
    const win = {
        Notification: BrowserNotification,
        location: { origin, assign: url => navigated.push(url) },
        focus: () => { focused++; if (focusFails) throw new Error('Focus blocked'); },
    };
    const nav = registration === false ? {} : { serviceWorker: { getRegistration: async () => {
        if (workerFails) throw new Error('No active worker');
        return registration ?? { showNotification: async (title, options) => shown.push({ title, options }) };
    } } };
    return { win, nav, shown, constructed, navigated, focused: () => focused, closed: () => closed };
}

for (const type of ['online', 'lora']) {
    const path = type === 'lora' ? '/lora-reports' : '/reports';
    test(`${type} worker notification carries the exact report review URL and identity`, async () => {
        const f = fixture();
        await maybeShowBrowserNotification('New report', incident(87, type), f);
        assert.equal(f.shown.length, 1);
        assert.deepEqual(f.shown[0].options.data, { url: `${origin}${path}?review=87#incident-report-87`, reportId: 87 });
        assert.equal(f.constructed.length, 0);
        assert.equal(f.navigated.length, 0, 'Receiving the notification never interrupts current admin work');
    });
    test(`${type} desktop fallback click closes, focuses and goes directly to that report`, async () => {
        const f = fixture({ registration: false });
        await maybeShowBrowserNotification('New report', incident(88, type), f);
        const notification = f.constructed[0];
        assert.equal(f.navigated.length, 0);
        let prevented = 0;
        notification.onclick({ preventDefault: () => prevented++ });
        assert.equal(prevented, 1);
        assert.equal(f.closed(), 1); assert.equal(f.focused(), 1);
        assert.deepEqual(f.navigated, [`${origin}${path}?review=88#incident-report-88`]);
        notification.onclick();
        assert.equal(f.navigated.length, 2, 'A second click reloads the review even when its URL is already selected');
    });
}

test('notification links cannot inherit an external URL, stale filters or a different report ID', () => {
    const report = { ...incident(), detail_url: 'https://other.test/reports?review=999&page=12' };
    assert.equal(reportNotificationUrl(report, origin), `${origin}/reports?review=701#incident-report-701`);
    for (const id of [undefined, null, 0, -1, 0.5, Number.MAX_SAFE_INTEGER + 1, 'bad']) {
        assert.equal(reportNotificationUrl({ ...incident(), id }, origin), `${origin}/monitoring`);
    }
});

test('missing, failed and rejected worker delivery all preserve desktop click handling', async () => {
    for (const options of [{ registration: false }, { workerFails: true }, { registration: {} }, { registration: { showNotification: async () => { throw new Error('Inactive worker'); } } }]) {
        const f = fixture(options);
        await maybeShowBrowserNotification('New report', incident(), f);
        assert.equal(f.constructed.length, 1);
        f.constructed[0].onclick();
        assert.equal(f.navigated[0], `${origin}/reports?review=701#incident-report-701`);
    }
});

test('focus/close restrictions do not prevent desktop review navigation', async () => {
    const f = fixture({ registration: false, focusFails: true, closeFails: true });
    await maybeShowBrowserNotification('New report', incident(), f);
    f.constructed[0].onclick();
    assert.equal(f.navigated[0], `${origin}/reports?review=701#incident-report-701`);
});

test('denied permission and unsupported APIs never interrupt incident processing', async () => {
    for (const permission of ['denied', 'default']) {
        const f = fixture({ permission });
        await assert.doesNotReject(maybeShowBrowserNotification('New report', incident(), f));
        assert.equal(f.shown.length + f.constructed.length, 0);
    }
    await assert.doesNotReject(maybeShowBrowserNotification('New report', incident(), { win: {}, nav: {} }));
    const f = fixture({ registration: false, constructorFails: true });
    await assert.doesNotReject(maybeShowBrowserNotification('New report', incident(), f));
});
