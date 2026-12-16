/**
 * PANITIA HUB RT 03 — Unified Theme Controller (Light / Dark / System).
 *
 * Single source of truth across public portal, login, workspace, and error pages.
 * Handles blocked localStorage gracefully, responds live to prefers-color-scheme,
 * synchronizes across browser tabs, and never resets forms, scroll, or audio.
 */

export const THEME_STORAGE_KEY = 'rt03.theme.preference';
export const VALID_PREFERENCES = ['light', 'dark', 'system'];

export function createThemeController(env = {}) {
  const win = env.window ?? (typeof window !== 'undefined' ? window : null);
  const doc = env.document ?? (typeof document !== 'undefined' ? document : null);
  const storage = env.storage ?? (() => {
    try { return win?.localStorage ?? null; } catch { return null; }
  })();
  const matchMediaFn = env.matchMedia ?? (win?.matchMedia ? q => win.matchMedia(q) : null);

  let mediaQuery = null;
  try {
    mediaQuery = matchMediaFn ? matchMediaFn('(prefers-color-scheme: dark)') : null;
  } catch {
    mediaQuery = null;
  }

  function readSavedPreference() {
    try {
      const value = storage?.getItem?.(THEME_STORAGE_KEY);
      if (VALID_PREFERENCES.includes(value)) return value;
    } catch {
      // Blocked storage (private browsing / iframe policy) -> fallback to system.
    }
    return 'system';
  }

  function writeSavedPreference(pref) {
    try {
      storage?.setItem?.(THEME_STORAGE_KEY, pref);
    } catch {
      // Ignore storage write errors cleanly.
    }
  }

  function resolveEffective(pref) {
    if (pref === 'light' || pref === 'dark') return pref;
    return mediaQuery?.matches ? 'dark' : 'light';
  }

  let preference = readSavedPreference();
  let effective = resolveEffective(preference);

  function syncDom() {
    if (!doc?.documentElement) return;
    const root = doc.documentElement;
    root.dataset.themePreference = preference;
    root.dataset.theme = effective;
    root.style.colorScheme = effective;

    const meta = doc.querySelector?.('meta[name="theme-color"]');
    if (meta) {
      meta.setAttribute('content', effective === 'dark' ? '#0b1220' : '#f7f6f3');
    }

    doc.querySelectorAll?.('[data-rt03-theme-option]').forEach(btn => {
      const active = btn.dataset.rt03ThemeOption === preference;
      btn.setAttribute('aria-pressed', String(active));
      btn.classList.toggle('is-active', active);
    });

    const labelMap = { light: 'Terang', dark: 'Gelap', system: 'Sistem' };
    doc.querySelectorAll?.('[data-rt03-theme-current-label]').forEach(el => {
      el.textContent = labelMap[preference] ?? 'Sistem';
    });
  }

  function setPreference(next, { persist = true, notify = true } = {}) {
    if (!VALID_PREFERENCES.includes(next)) return effective;
    preference = next;
    effective = resolveEffective(preference);
    if (persist) writeSavedPreference(preference);
    syncDom();
    if (notify && doc?.dispatchEvent && typeof CustomEvent === 'function') {
      doc.dispatchEvent(new CustomEvent('rt03:theme:changed', {
        detail: { preference, effective },
      }));
    }
    return effective;
  }

  function cycle() {
    const order = ['system', 'light', 'dark'];
    const idx = order.indexOf(preference);
    return setPreference(order[(idx + 1) % order.length]);
  }

  function handleMediaChange() {
    if (preference !== 'system') return;
    effective = resolveEffective('system');
    syncDom();
  }

  function handleStorage(event) {
    if (event?.key !== THEME_STORAGE_KEY) return;
    const incoming = VALID_PREFERENCES.includes(event.newValue) ? event.newValue : 'system';
    setPreference(incoming, { persist: false, notify: true });
  }

  function mount() {
    syncDom();
    if (mediaQuery?.addEventListener) {
      mediaQuery.addEventListener('change', handleMediaChange);
    } else if (mediaQuery?.addListener) {
      mediaQuery.addListener(handleMediaChange);
    }
    win?.addEventListener?.('storage', handleStorage);

    doc?.addEventListener?.('click', event => {
      const target = event.target instanceof Element ? event.target : null;
      if (!target) return;
      const option = target.closest('[data-rt03-theme-option]');
      if (option) {
        setPreference(option.dataset.rt03ThemeOption);
        return;
      }
      const cycler = target.closest('[data-rt03-theme-cycle]');
      if (cycler) {
        cycle();
      }
    });

    doc?.addEventListener?.('rt03:public:after-swap', syncDom);
    doc?.addEventListener?.('rt03:workspace:after-swap', syncDom);
  }

  return {
    getPreference: () => preference,
    getEffective: () => effective,
    setPreference,
    cycle,
    syncDom,
    mount,
  };
}

if (typeof window !== 'undefined' && typeof document !== 'undefined' && !window.rt03Theme) {
  window.rt03Theme = createThemeController();
  window.rt03Theme.mount();
}
