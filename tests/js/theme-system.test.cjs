const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

async function loadThemeModule() {
  const fileUrl = pathToFileURL(path.resolve(__dirname, '../../resources/js/theme-system.js')).href;
  return import(fileUrl);
}

function makeFakeEnv({ initialStorage = {}, darkOs = false, throwStorage = false } = {}) {
  const store = { ...initialStorage };
  const listeners = new Map();
  let mqlListener = null;
  const mql = {
    matches: darkOs,
    addEventListener: (_ev, fn) => { mqlListener = fn; },
  };
  const root = { dataset: {}, style: {} };
  const meta = { content: '#f7f6f3', setAttribute(k, v) { if (k === 'content') this.content = v; } };
  const doc = {
    documentElement: root,
    querySelector: sel => (sel === 'meta[name="theme-color"]' ? meta : null),
    querySelectorAll: () => [],
    addEventListener: (ev, fn) => { listeners.set(ev, fn); },
    dispatchEvent: () => true,
  };
  const winListeners = new Map();
  const win = {
    addEventListener: (ev, fn) => { winListeners.set(ev, fn); },
  };
  const storage = throwStorage
    ? { getItem() { throw new Error('Blocked'); }, setItem() { throw new Error('Blocked'); } }
    : {
        getItem: k => (Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null),
        setItem: (k, v) => { store[k] = String(v); },
      };

  return {
    env: { window: win, document: doc, storage, matchMedia: () => mql },
    root,
    meta,
    store,
    triggerOsDark(isDark) {
      mql.matches = isDark;
      if (mqlListener) mqlListener();
    },
    triggerStorage(key, newValue) {
      const fn = winListeners.get('storage');
      if (fn) fn({ key, newValue });
    },
  };
}

test('defaults to system preference and follows prefers-color-scheme live', async () => {
  const { createThemeController } = await loadThemeModule();
  const fake = makeFakeEnv({ darkOs: false });
  const ctrl = createThemeController(fake.env);
  ctrl.mount();

  assert.equal(ctrl.getPreference(), 'system');
  assert.equal(ctrl.getEffective(), 'light');
  assert.equal(fake.root.dataset.theme, 'light');

  fake.triggerOsDark(true);
  assert.equal(ctrl.getEffective(), 'dark');
  assert.equal(fake.root.dataset.theme, 'dark');
  assert.equal(fake.root.style.colorScheme, 'dark');
  assert.equal(fake.meta.content, '#0b1220');
});

test('explicit dark or light choice persists and ignores OS changes', async () => {
  const { createThemeController, THEME_STORAGE_KEY } = await loadThemeModule();
  const fake = makeFakeEnv({ darkOs: false });
  const ctrl = createThemeController(fake.env);
  ctrl.mount();

  ctrl.setPreference('dark');
  assert.equal(fake.store[THEME_STORAGE_KEY], 'dark');
  assert.equal(ctrl.getEffective(), 'dark');

  fake.triggerOsDark(false);
  assert.equal(ctrl.getEffective(), 'dark');
});

test('handles blocked localStorage without throwing and syncs across tabs', async () => {
  const { createThemeController, THEME_STORAGE_KEY } = await loadThemeModule();
  const blocked = makeFakeEnv({ darkOs: true, throwStorage: true });
  const ctrlBlocked = createThemeController(blocked.env);
  ctrlBlocked.mount();
  assert.equal(ctrlBlocked.getEffective(), 'dark');
  assert.doesNotThrow(() => ctrlBlocked.setPreference('light'));
  assert.equal(ctrlBlocked.getEffective(), 'light');

  const synced = makeFakeEnv({ darkOs: false });
  const ctrlSync = createThemeController(synced.env);
  ctrlSync.mount();
  synced.triggerStorage(THEME_STORAGE_KEY, 'dark');
  assert.equal(ctrlSync.getPreference(), 'dark');
  assert.equal(ctrlSync.getEffective(), 'dark');
});
