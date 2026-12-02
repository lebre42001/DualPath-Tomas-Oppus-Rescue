const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../Arduino/shared/portal_browser.h'), 'utf8');
const script = source.match(/<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(script, 'Execute the shipped browser entry script');
const localUrl = 'http://192.168.4.1/';

function harness({ agent = 'Mozilla/5.0', clipboard, legacyCopy = false, legacyThrows = false, missingPanel = false } = {}) {
  const listeners = new Map();
  const state = { copied: [], legacyCalls: 0, selections: 0, focused: false, navigations: 0, launches: 0 };
  const element = id => ({
    href: localUrl, target: '_blank', hidden: id === 'openAndroidBrowser', value: localUrl,
    textContent: '',
    addEventListener: (name, callback) => listeners.set(id + ':' + name, callback),
    focus: () => { state.focused = true; },
    select: () => { state.selections++; },
    setSelectionRange: (start, end) => { assert.equal(start, 0); assert.equal(end, localUrl.length); },
  });
  const ids = ['openNodeBrowser', 'nodeBrowserAddress', 'copyNodeAddress', 'nodeBrowserStatus', 'openAndroidBrowser'];
  const elements = new Map(ids.map(id => [id, element(id)]));
  const context = vm.createContext({
    navigator: { userAgent: agent, clipboard: clipboard && { writeText: async value => {
      state.copied.push(value); if (clipboard === 'denied') throw new Error('HTTP origin cannot use clipboard');
    } } },
    document: {
      getElementById: id => missingPanel ? null : elements.get(id),
      execCommand: command => { assert.equal(command, 'copy'); state.legacyCalls++; if (legacyThrows) throw new Error('Unsupported'); return legacyCopy; },
    },
    location: { assign: () => { state.navigations++; } },
    open: () => { state.launches++; },
    setTimeout: () => { throw new Error('Do not force an app launch on a timer'); },
    encodeURIComponent,
  });
  vm.runInContext(script, context, { filename: 'portal_browser.h' });
  return { state, elements, click: id => listeners.get(id + ':click')?.() };
}

for (const agent of ['Mozilla/5.0 (Linux; Android 14; SAMSUNG)', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18)', 'Desktop browser']) {
  test('plain HTTP entry works without choosing an app: ' + agent, () => {
    const h = harness({ agent });
    assert.equal(h.elements.get('openNodeBrowser').href, localUrl);
    assert.equal(h.elements.get('openNodeBrowser').target, '_blank');
    assert.equal(h.state.navigations, 0);
    assert.equal(h.state.launches, 0);
    h.click('openNodeBrowser');
    assert.match(h.elements.get('nodeBrowserStatus').textContent, /copy the address/);
    assert.equal(h.state.launches, 0, 'The real tap follows the link; script never forces a browser');
  });
}

test('Android offers a separate optional VIEW intent with no browser package dependency', () => {
  const h = harness({ agent: 'Android' });
  const alternate = h.elements.get('openAndroidBrowser');
  assert.equal(alternate.hidden, false);
  assert.match(alternate.href, /^intent:\/\/192\.168\.4\.1\/#Intent;/);
  assert.match(alternate.href, /action=android.intent.action.VIEW/);
  assert.match(alternate.href, /category=android.intent.category.BROWSABLE/);
  assert.ok(alternate.href.includes('S.browser_fallback_url=' + encodeURIComponent(localUrl)));
  assert.doesNotMatch(alternate.href, /package=|component=/);
  assert.equal(h.elements.get('openNodeBrowser').href, localUrl);
  assert.equal(harness({ agent: 'iPhone' }).elements.get('openAndroidBrowser').hidden, true);
});

test('clipboard success copies the exact local address', async () => {
  const h = harness({ clipboard: 'available' });
  await h.click('copyNodeAddress');
  assert.deepEqual(h.state.copied, [localUrl]);
  assert.equal(h.state.legacyCalls, 0);
  assert.match(h.elements.get('nodeBrowserStatus').textContent, /^Link copied/);
});

test('HTTP/denied clipboard falls back to selection and legacy copy', async () => {
  const h = harness({ clipboard: 'denied', legacyCopy: true });
  await h.click('copyNodeAddress');
  assert.equal(h.state.focused, true);
  assert.equal(h.state.selections, 1);
  assert.equal(h.state.legacyCalls, 1);
  assert.match(h.elements.get('nodeBrowserStatus').textContent, /^Link copied/);
});

test('unsupported clipboard keeps the address selected without falsely claiming copied', async () => {
  const h = harness({ legacyThrows: true });
  await h.click('copyNodeAddress');
  assert.equal(h.state.selections, 1);
  assert.match(h.elements.get('nodeBrowserStatus').textContent, /^Address selected/);
  assert.doesNotMatch(h.elements.get('nodeBrowserStatus').textContent, /^Link copied/);
});

test('a page without the panel exits safely', () => {
  assert.doesNotThrow(() => harness({ missingPanel: true }));
});
