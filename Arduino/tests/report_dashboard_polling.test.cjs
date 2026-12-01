const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Execute the shipped polling wrapper with a delayed base status request.
// No radio, hardware, browser profile or network connection is used.
const source = fs.readFileSync(path.join(__dirname, '../Arduino/shared/report_dashboard.h'), 'utf8');
const start = source.indexOf("  const latestHeading=");
const end = source.indexOf('\n})();', start);
assert(start >= 0 && end > start, 'Locate the actual dashboard polling wrapper');
const script = source.slice(start, end);
const settle = () => new Promise(resolve => setImmediate(resolve));

function harness(hidden = false) {
  const requests = [], intervals = [], listeners = new Map(), heading = { textContent: 'Latest report' };
  const elements = new Map(['created', 'status'].map(id => [id, { textContent: '' }]));
  elements.set('msgid', { closest: selector => {
    assert.equal(selector, '.card');
    return { querySelector: selector => { assert.equal(selector, 'h3'); return heading; } };
  } });
  const context = vm.createContext({
    Date, Promise, lastStatus: {}, retryUntil: 0, paints: 0,
    document: { hidden, addEventListener: (name, listener) => listeners.set(name, listener) },
    setInterval: (callback, delay) => { intervals.push({ callback, delay }); return intervals.length; },
    byId: id => elements.get(id),
    radioDetails: { querySelector: () => ({ textContent: '' }) },
    paint: () => { context.paints++; },
    fetch: (url, options) => new Promise((resolve, reject) => requests.push({ url, options, resolve, reject })),
  });
  context.refresh = async () => {
    const response = await context.fetch('/status', { cache: 'no-store' });
    return response.json();
  };
  context.window = context;
  vm.runInContext(script, context, { filename: 'report_dashboard.h polling' });
  const complete = (index, data = { radio_ready: true, queued_reports: 0 }) => requests[index].resolve({ json: async () => data });
  const visible = async value => { context.document.hidden = !value; listeners.get('visibilitychange')(); await settle(); };
  return { context, requests, intervals, heading, elements, complete, visible };
}

test('initial/manual/timer refreshes share one status request and consume its returned data', async () => {
  const h = harness();
  assert.equal(h.requests.length, 1);
  assert.equal(h.intervals.length, 1);
  assert.equal(h.intervals[0].delay, 2000);
  const first = h.context.refresh();
  assert.equal(h.context.refresh(), first, 'Concurrent callers await the same pending work');
  for (let index = 0; index < 5; index++) h.intervals[0].callback();
  assert.equal(h.requests.length, 1, 'Slow status checks do not overlap or queue extra fetches');
  const status = { radio_ready: true, outbox_full: true, queued_reports: 16, verification: 'Confirmed', report_status: 'ACKNOWLEDGED' };
  h.complete(0, status);
  assert.equal(await first, status);
  assert.equal(h.context.lastStatus, status);
  assert.equal(h.requests.length, 1, 'Shared wrapper does not fetch the same status a second time');
  assert.equal(h.elements.get('status').textContent, 'ACKNOWLEDGED · Confirmed');
  assert.equal(h.heading.textContent, 'Latest report on this node');
  h.intervals[0].callback();
  assert.equal(h.requests.length, 2, 'The next completed interval can check again');
  h.complete(1); await h.context.refresh();
});

test('hidden pages skip initial/timer/manual polls and resume once when made visible', async () => {
  const h = harness(true);
  assert.equal(h.requests.length, 0);
  h.intervals[0].callback(); await h.context.refresh();
  assert.equal(h.requests.length, 0);
  await h.visible(true);
  assert.equal(h.requests.length, 1);
  await h.visible(false);
  h.intervals[0].callback();
  assert.equal(h.requests.length, 1, 'Hiding an in-flight page never starts another request');
  h.complete(0); await settle();
  await h.visible(true);
  assert.equal(h.requests.length, 2);
  h.complete(1); await h.context.refresh();
});

test('failed and empty base responses release the pending guard and preserve last valid state', async () => {
  const h = harness();
  h.complete(0, { radio_ready: true, queued_reports: 2 }); await h.context.refresh();
  const saved = h.context.lastStatus;
  const failed = h.context.refresh();
  h.requests[1].reject(new Error('Wi-Fi interrupted'));
  assert.equal(await failed, null);
  assert.equal(h.context.lastStatus, saved);
  const empty = h.context.refresh(); h.complete(2, null);
  assert.equal(await empty, null);
  assert.equal(h.context.lastStatus, saved);
  const retry = h.context.refresh(); h.complete(3, { radio_ready: true, queued_reports: 3 });
  assert.equal((await retry).queued_reports, 3);
});

test('two phones keep separate in-flight guards and neither blocks the other phone', async () => {
  const first = harness(), second = harness();
  assert.equal(first.requests.length, 1); assert.equal(second.requests.length, 1);
  first.intervals[0].callback(); second.intervals[0].callback();
  assert.equal(first.requests.length, 1); assert.equal(second.requests.length, 1);
  second.complete(0, { queued_reports: 1 }); await second.context.refresh();
  second.intervals[0].callback();
  assert.equal(second.requests.length, 2); assert.equal(first.requests.length, 1);
  second.complete(1); first.complete(0);
  await Promise.all([first.context.refresh(), second.context.refresh()]);
});
