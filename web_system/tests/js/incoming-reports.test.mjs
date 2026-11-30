import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { IncomingReportState, IncomingReportPoller } from '../../resources/js/incoming-reports.js';
import { ReportAlarm } from '../../resources/js/report-alarm.js';
const report = (id, severity = 'Minor') => ({ action: 'created', report: { id, severity, transmission_type: 'lora', lora_sender_id: `NODE_${id}` } });
test('all severities notify; Echo and polling duplicates notify only once', () => {
    const state = new IncomingReportState({ cursor: 0 });
    assert.equal(state.accept(report(4)), true);
    assert.equal(state.accept(report(3, 'Serious')), true);
    assert.equal(state.accept(report(4)), false);
    assert.equal(state.unread.size, 2);
    assert.equal(state.cursor, 0, 'Echo cannot advance the poll cursor past an unseen arrival');
});
test('marking arrivals seen survives reload and never changes rescue status', () => {
    const state = new IncomingReportState(); state.accept(report(3)); state.unread.clear();
    const restored = new IncomingReportState(state.snapshot());
    assert.equal(restored.accept(report(3)), false); assert.equal(restored.unread.size, 0);
});
test('initial unreviewed history is visible without treating status updates as new arrivals', () => {
    const state = new IncomingReportState({ cursor: 10 });
    assert.equal(state.accept(report(3), true), true);
    assert.equal(state.accept(report(5)), false);
    assert.equal(state.accept({ action: 'updated', report: { id: 11 } }), false);
});
test('malformed optional saved data does not disable the feed', () => {
    const state = new IncomingReportState({ cursor: -1, seen: {}, unread: [null] });
    assert.equal(state.cursor, null); assert.equal(state.accept(report(2)), true);
});
const echoSource = readFileSync(new URL('../../resources/js/echo.js', import.meta.url), 'utf8')
    .replace(/^import .*;\r?\n/gm, '').replaceAll('import.meta.env', '({})');
test('missing realtime configuration cannot prevent the polling module from loading', () => {
    const context = { window: {}, Pusher: {}, Echo: function () { throw new Error('must not construct'); } };
    assert.doesNotThrow(() => vm.runInNewContext(echoSource, context));
    assert.equal(context.window.Echo, null);
});
test('a realtime constructor failure is isolated from the rest of the application', () => {
    const context = { window: { __STITCH_RUNTIME__: { reverb: { key: 'test' } } }, Pusher: {},
        Echo: function () { throw new Error('invalid config'); }, console: { warn() {} } };
    assert.doesNotThrow(() => vm.runInNewContext(echoSource, context));
    assert.equal(context.window.Echo, null);
});

const incomingSource = readFileSync(new URL('../../resources/js/incoming-reports.js', import.meta.url), 'utf8').replace(/^import .*;\r?\n/gm, '').replaceAll('export ', '');
function pageFixture(saved = new Map(), userId = '701', rejectAudio = false, options = {}) {
    class Node extends EventTarget {
        dataset = {}; hidden = false; textContent = ''; children = []; classList = { toggle() {} };
        hasAttribute(name) { return this.attributes?.includes(name) ?? false; }
        closest() { return null; }
        append(...items) { this.children.push(...items); }
        replaceChildren(...items) { this.children = items; }
    }
    const doc = new EventTarget(), win = new EventTarget(), audio = [], sound = new Node(), mute = new Node(), stop = new Node(), toolbar = new Node(), soundStatus = new Node();
    const list = new Node(), feedStatus = new Node(), clear = new Node(), banner = new Node(), count = new Node(), panel = new Node();
    panel.dataset = { userId, alarmUrl: '/sounds/admin-report-alarm-993.wav', feedUrl: '/feed' };
    panel.querySelector = selector => ({ '[data-alert-list]': list, '[data-incoming-status]': feedStatus, '[data-incoming-clear]': clear })[selector];
    banner.querySelector = () => new Node();
    doc.querySelector = selector => selector === '[data-incoming-reports]' ? panel : selector === '[data-incoming-banner]' ? banner : null;
    doc.querySelectorAll = selector => ({ '[data-incoming-sound]': [sound], '[data-incoming-sound-stop]': [stop], '[data-incoming-sound-mute]': [mute], '.incoming-alarm-toolbar': [toolbar], '[data-incoming-sound-status]': [soundStatus], '[data-alert-count]': [count] })[selector] ?? [];
    doc.createElement = () => new Node();
    doc.hidden = options.hidden ?? false;
    win.location = { origin: 'https://app.test' };
    win.navigator = { onLine: true };
    win.setTimeout = options.clock?.setTimeout ?? setTimeout; win.clearTimeout = options.clock?.clearTimeout ?? clearTimeout;
    win.Audio = class extends EventTarget {
        starts = []; pauses = 0; currentTime = 0;
        constructor(url) { super(); this.url = url; audio.push(this); }
        play() { this.starts.push({ muted: this.muted, loop: this.loop }); return rejectAudio ? Promise.reject(new Error('Blocked')) : Promise.resolve(); }
        pause() { this.pauses++; }
    };
    const context = { document: doc, window: win, ReportAlarm, URL, AbortController,
        localStorage: { getItem: key => saved.get(key) ?? null, setItem: (key, value) => saved.set(key, value) },
        fetch: options.fetch ?? (async () => ({ status: 200, ok: true, json: async () => ({ cursor: 0, initial: true, items: [] }) })),
    };
    vm.runInNewContext(incomingSource, context);
    context.initializeIncomingReports(() => {});
    return { sound, mute, stop, soundStatus, toolbar, audio, saved, win, doc, feedStatus,
        receive: item => context.receiveIncomingReport(item), close: () => win.dispatchEvent(new Event('pagehide')) };
}
const settleAudio = () => new Promise(resolve => setImmediate(resolve));

test('Sound on survives full navigation and restores the new WAV silently without another Enable step', async () => {
    const saved = new Map(), first = pageFixture(saved);
    await settleAudio();
    assert.equal(first.sound.textContent, 'Test sound');
    assert.equal(first.audio[0].url, '/sounds/admin-report-alarm-993.wav');
    assert(first.audio[0].starts.every(start => start.muted), 'restoration never emits a sample');
    first.close();
    const next = pageFixture(saved); await settleAudio();
    assert.equal(next.sound.textContent, 'Test sound');
    assert.match(next.soundStatus.textContent, /Sound ready/);
    next.receive(report(14)); await settleAudio();
    assert.equal(next.audio[0].starts.filter(start => !start.muted).length, 1);
    next.close();
});

test('Mute persists across pages and accounts remain independent; re-enabling primes without a stale alarm', async () => {
    const saved = new Map(), first = pageFixture(saved); await settleAudio();
    first.mute.dispatchEvent(new Event('click')); first.close();
    const next = pageFixture(saved); await settleAudio();
    assert.equal(next.sound.textContent, 'Enable sound'); assert.equal(next.audio[0].starts.length, 0);
    assert.match(next.soundStatus.textContent, /muted/);
    next.sound.dispatchEvent(new Event('click')); await settleAudio();
    assert.equal(next.sound.textContent, 'Test sound'); assert(next.audio[0].starts.every(start => start.muted));
    next.close();
    const anotherOfficer = pageFixture(saved, '702'); await settleAudio();
    assert.equal(anotherOfficer.sound.textContent, 'Test sound'); anotherOfficer.close();
});

test('a browser rejection retains Sound on and offers an explicit Test instead of pretending the preference reset', async () => {
    const page = pageFixture(new Map(), '703', true); await settleAudio();
    assert.equal(page.sound.textContent, 'Test sound');
    assert.match(page.soundStatus.textContent, /Sound is on and remembered/);
    assert.match(page.soundStatus.textContent, /browser blocked/);
    assert.equal(JSON.parse(page.saved.get('aksyr-report-alarm-703')).enabled, true);
    page.sound.dispatchEvent(new Event('click')); await settleAudio();
    assert(page.audio[0].starts.some(start => !start.muted), 'explicit test retries audible playback within the gesture');
    page.close();
});

function fakeClock() {
    let next = 0;
    const jobs = new Map();
    return {
        jobs,
        setTimeout: (callback, delay) => { jobs.set(++next, { callback, delay }); return next; },
        clearTimeout: id => jobs.delete(id),
        nextDelay: () => Math.min(...[...jobs.values()].map(job => job.delay)),
        tick() {
            const [id, job] = [...jobs.entries()].sort((a, b) => a[1].delay - b[1].delay)[0] ?? [];
            assert(job, 'a check must be scheduled');
            jobs.delete(id); job.callback();
        },
    };
}

test('background feed checks continue every 15s and restore the 5s visible cadence', async () => {
    const clock = fakeClock();
    let hidden = false, checks = 0;
    const poller = new IncomingReportPoller(async () => { checks++; return { ok: true }; }, {
        timers: clock, isHidden: () => hidden, isOnline: () => true,
    });
    poller.start(); await settleAudio();
    assert.equal(checks, 1); assert.equal(clock.nextDelay(), 5000);
    hidden = true; poller.visibilityChanged();
    assert.equal(clock.nextDelay(), 15000);
    clock.tick(); await settleAudio();
    assert.equal(checks, 2, 'hidden tabs still receive alarms through the fallback feed');
    assert.equal(clock.nextDelay(), 15000);
    hidden = false; poller.visibilityChanged(); await settleAudio();
    assert.equal(checks, 3, 'returning to the tab checks immediately');
    assert.equal(clock.nextDelay(), 5000);
    poller.stop(); assert.equal(clock.jobs.size, 0);
});

test('slow checks do not overlap and multiple recovery events coalesce into one catch-up', async () => {
    const clock = fakeClock();
    let resolve, checks = 0;
    const poller = new IncomingReportPoller(() => {
        checks++;
        return checks === 1 ? new Promise(done => { resolve = done; }) : Promise.resolve({ ok: true });
    }, { timers: clock, isHidden: () => false, isOnline: () => true });
    poller.start(); poller.wake(); poller.wake(); poller.visibilityChanged();
    assert.equal(checks, 1); assert.equal(clock.jobs.size, 0);
    resolve({ ok: true }); await settleAudio();
    assert.equal(clock.nextDelay(), 0); assert.equal(clock.jobs.size, 1);
    clock.tick(); await settleAudio();
    assert.equal(checks, 2); assert.equal(clock.nextDelay(), 5000);
    poller.stop();
});

test('failed checks back off to a bounded 60s and success restores freshness', async () => {
    const clock = fakeClock(); let success = false;
    const poller = new IncomingReportPoller(async () => ({ ok: success }), {
        timers: clock, isHidden: () => false, isOnline: () => true,
    });
    poller.start(); await settleAudio();
    for (const delay of [10000, 20000, 40000, 60000, 60000]) {
        assert.equal(clock.nextDelay(), delay); clock.tick(); await settleAudio();
    }
    success = true; clock.tick(); await settleAudio();
    assert.equal(clock.nextDelay(), 5000); poller.stop();
});

test('offline checks stop sending requests and online recovery checks immediately', async () => {
    const clock = fakeClock(); let online = false, checks = 0; const reasons = [];
    const poller = new IncomingReportPoller(async () => { checks++; return { ok: true }; }, {
        timers: clock, isHidden: () => false, isOnline: () => online,
        onSchedule: (_, reason) => reasons.push(reason),
    });
    poller.start(); await settleAudio();
    assert.equal(checks, 0); assert.equal(clock.jobs.size, 0); assert.equal(reasons.at(-1), 'offline');
    online = true; poller.wake(); await settleAudio();
    assert.equal(checks, 1); assert.equal(clock.nextDelay(), 5000);
    online = false; poller.request();
    assert.equal(clock.jobs.size, 0); assert.equal(checks, 1); poller.stop();
});

const response = data => ({ status: 200, ok: true, json: async () => data });

test('background fallback arrivals remain audible and full pages drain without skipping the cursor', async () => {
    const clock = fakeClock(), urls = [];
    const pages = [
        { cursor: 2, initial: true, items: [] },
        { cursor: 52, initial: false, items: Array.from({ length: 50 }, (_, index) => report(index + 3)) },
        { cursor: 54, initial: false, items: [report(53), report(54)] },
    ];
    const page = pageFixture(new Map(), '704', false, { hidden: true, clock, fetch: async url => { urls.push(String(url)); return response(pages.shift()); } });
    await settleAudio();
    assert.equal(clock.nextDelay(), 15000);
    clock.tick(); await settleAudio();
    assert.equal(clock.nextDelay(), 0, '50-report pages catch up promptly even while hidden');
    clock.tick(); await settleAudio();
    assert([...clock.jobs.values()].some(job => job.delay === 15000), 'background monitoring stays scheduled alongside the bounded sound timer');
    assert.equal(new URL(urls[1]).searchParams.get('after'), '2');
    assert.equal(new URL(urls[2]).searchParams.get('after'), '52');
    const snapshot = JSON.parse(page.saved.get('aksyr-incoming-704'));
    assert.equal(snapshot.cursor, 54); assert.equal(snapshot.unread.length, 52);
    assert.equal(page.audio[0].starts.filter(start => !start.muted).length, 1, 'one bounded alarm covers the incoming burst');
    assert.match(page.feedStatus.textContent, /15 seconds.*background/);
    page.close();
});

test('a failed poll preserves its cursor and a visible catch-up retries the same arrivals', async () => {
    const clock = fakeClock(), urls = []; let calls = 0;
    const page = pageFixture(new Map(), '705', false, { clock, fetch: async url => {
        urls.push(String(url)); calls++;
        if (calls === 2) throw new Error('Network unavailable');
        return response(calls === 1 ? { cursor: 9, initial: true, items: [] } : { cursor: 10, initial: false, items: [report(10)] });
    } });
    await settleAudio(); clock.tick(); await settleAudio();
    assert.equal(JSON.parse(page.saved.get('aksyr-incoming-705')).cursor, 9);
    assert.match(page.feedStatus.textContent, /retrying in 10 seconds/);
    page.doc.dispatchEvent(new Event('visibilitychange')); await settleAudio();
    assert.equal(new URL(urls[1]).searchParams.get('after'), '9');
    assert.equal(new URL(urls[2]).searchParams.get('after'), '9');
    assert.equal(JSON.parse(page.saved.get('aksyr-incoming-705')).cursor, 10);
    page.close();
});

test('an invalid feed cannot advance the cursor or repeatedly drain a full nonadvancing page', async () => {
    const clock = fakeClock(); let requests = 0;
    const page = pageFixture(new Map(), '707', false, { clock, fetch: async () => {
        requests++;
        return response(requests === 1 ? { cursor: 60, initial: true, items: [] }
            : requests === 2 ? { cursor: 99, initial: false, items: null }
            : { cursor: 60, initial: false, items: Array.from({ length: 50 }, (_, index) => report(index + 1)) });
    } });
    await settleAudio(); clock.tick(); await settleAudio();
    assert.equal(JSON.parse(page.saved.get('aksyr-incoming-707')).cursor, 60);
    assert.equal(clock.nextDelay(), 10000);
    clock.tick(); await settleAudio();
    assert.equal(clock.nextDelay(), 5000, 'a full but nonadvancing page cannot create a rapid retry loop');
    assert.equal(requests, 3); page.close();
});

test('authorization failure stops polling and cannot restart through connectivity or BFCache events', async () => {
    const clock = fakeClock(); let requests = 0;
    const page = pageFixture(new Map(), '706', false, { clock, fetch: async () => {
        requests++; return { status: 401, ok: false };
    } });
    await settleAudio();
    assert.equal(clock.jobs.size, 0); assert.match(page.feedStatus.textContent, /Sign in again/);
    page.win.dispatchEvent(new Event('online')); page.doc.dispatchEvent(new Event('visibilitychange'));
    const show = new Event('pageshow'); show.persisted = true; page.win.dispatchEvent(show);
    await settleAudio(); assert.equal(requests, 1); page.close();
});
