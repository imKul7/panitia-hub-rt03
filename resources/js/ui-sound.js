/**
 * PANITIA HUB RT 03 — Original Web Audio UI Sound Engine.
 *
 * Synthesizes subtle, tactile micro-interaction sounds natively via Web Audio API:
 * - Zero external audio files / zero licensing risk / zero network overhead.
 * - Completely separate from the Indonesia Raya anthem player.
 * - Defaults to ON at gentle 15% volume; unlocks only on trusted user gesture.
 * - Ducks softly when the anthem player is active.
 * - Rate-limited (>= 45ms) and strictly single-fire per semantic user action.
 */

export const SOUND_MUTED_KEY = 'rt03.uiSound.muted';
export const SOUND_VOLUME_KEY = 'rt03.uiSound.volume';
export const DEFAULT_VOLUME = 15; // 0..100

export function createUiSoundController(env = {}) {
  const win = env.window ?? (typeof window !== 'undefined' ? window : null);
  const doc = env.document ?? (typeof document !== 'undefined' ? document : null);
  const storage = env.storage ?? (() => {
    try { return win?.localStorage ?? null; } catch { return null; }
  })();
  const AudioCtx = env.AudioContext
    ?? win?.AudioContext
    ?? win?.webkitAudioContext
    ?? null;
  const nowMs = env.nowMs ?? (() => Date.now());
  const isAnthemPlaying = env.isAnthemPlaying ?? (() => {
    const anthem = doc?.querySelector?.('[data-rt03-anthem-audio]');
    return Boolean(anthem && !anthem.paused && !anthem.ended);
  });

  let ctx = null;
  let lastPlayedAt = 0;
  let playCount = 0;
  let muted = readMuted();
  let volume = readVolume();

  function readMuted() {
    try {
      const saved = storage?.getItem?.(SOUND_MUTED_KEY);
      if (saved === '1' || saved === 'true') return true;
      if (saved === '0' || saved === 'false') return false;
    } catch {
      // Blocked storage -> default active (muted=false).
    }
    return false;
  }

  function readVolume() {
    try {
      const raw = storage?.getItem?.(SOUND_VOLUME_KEY);
      if (raw !== null && raw !== undefined && raw !== '') {
        const parsed = Number(raw);
        if (Number.isFinite(parsed)) return Math.min(100, Math.max(0, Math.round(parsed)));
      }
    } catch {
      // Fallback to default gentle 15%.
    }
    return DEFAULT_VOLUME;
  }

  function saveState() {
    try {
      storage?.setItem?.(SOUND_MUTED_KEY, muted ? '1' : '0');
      storage?.setItem?.(SOUND_VOLUME_KEY, String(volume));
    } catch {
      // Ignore storage errors cleanly.
    }
  }

  function ensureContext() {
    if (!AudioCtx) return null;
    try {
      if (!ctx) ctx = new AudioCtx();
      if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
        const p = ctx.resume();
        if (p && typeof p.catch === 'function') p.catch(() => {});
      }
      return ctx;
    } catch {
      return null;
    }
  }

  function computeGain(basePeak) {
    if (muted || volume <= 0) return 0;
    const scaled = (volume / 100) * basePeak;
    return isAnthemPlaying() ? scaled * 0.55 : scaled;
  }

  function scheduleTone(audioCtx, { type = 'sine', fStart, fEnd, startOffset = 0, duration = 0.06, peak = 0.14, cutoff = 2600 }) {
    const t0 = audioCtx.currentTime + startOffset;
    const osc = audioCtx.createOscillator();
    const gain = audioCtx.createGain();
    osc.type = type;
    osc.frequency.setValueAtTime(fStart, t0);
    if (fEnd && fEnd !== fStart) {
      osc.frequency.exponentialRampToValueAtTime(Math.max(40, fEnd), t0 + duration);
    }
    gain.gain.setValueAtTime(0.0001, t0);
    gain.gain.linearRampToValueAtTime(Math.max(0.0002, Math.min(0.32, peak)), t0 + Math.min(0.012, duration * 0.25));
    gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duration);

    if (typeof audioCtx.createBiquadFilter === 'function') {
      const filter = audioCtx.createBiquadFilter();
      filter.type = 'lowpass';
      filter.frequency.setValueAtTime(cutoff, t0);
      osc.connect(filter);
      filter.connect(gain);
    } else {
      osc.connect(gain);
    }

    gain.connect(audioCtx.destination);
    osc.start(t0);
    osc.stop(t0 + duration + 0.005);
  }

  function play(kind = 'click', { force = false } = {}) {
    if (muted || volume <= 0) return false;
    const t = nowMs();
    if (!force && t - lastPlayedAt < 45) return false;

    const audioCtx = ensureContext();
    if (!audioCtx) return false;

    const g = computeGain(0.24);
    if (g <= 0) return false;

    try {
      switch (kind) {
        case 'bottomTab':
          scheduleTone(audioCtx, { type: 'triangle', fStart: 380, fEnd: 185, duration: 0.06, peak: g * 0.82, cutoff: 2100 });
          break;
        case 'nav':
          scheduleTone(audioCtx, { type: 'triangle', fStart: 460, fEnd: 210, duration: 0.065, peak: g * 0.85, cutoff: 2300 });
          break;
        case 'toggleOn':
          scheduleTone(audioCtx, { type: 'sine', fStart: 560, fEnd: 820, duration: 0.055, peak: g * 0.85 });
          break;
        case 'toggleOff':
          scheduleTone(audioCtx, { type: 'sine', fStart: 580, fEnd: 360, duration: 0.055, peak: g * 0.8 });
          break;
        case 'open':
          scheduleTone(audioCtx, { type: 'sine', fStart: 340, fEnd: 520, duration: 0.105, peak: g * 0.72, cutoff: 2200 });
          break;
        case 'close':
          scheduleTone(audioCtx, { type: 'sine', fStart: 480, fEnd: 290, duration: 0.095, peak: g * 0.68, cutoff: 2000 });
          break;
        case 'success':
          scheduleTone(audioCtx, { type: 'triangle', fStart: 523.25, fEnd: 523.25, startOffset: 0, duration: 0.09, peak: g * 0.82, cutoff: 2600 });
          scheduleTone(audioCtx, { type: 'triangle', fStart: 783.99, fEnd: 783.99, startOffset: 0.075, duration: 0.13, peak: g * 0.86, cutoff: 2800 });
          break;
        case 'warning':
          scheduleTone(audioCtx, { type: 'sine', fStart: 392, fEnd: 350, startOffset: 0, duration: 0.08, peak: g * 0.75, cutoff: 2000 });
          scheduleTone(audioCtx, { type: 'sine', fStart: 350, fEnd: 320, startOffset: 0.09, duration: 0.09, peak: g * 0.72, cutoff: 1900 });
          break;
        case 'error':
          scheduleTone(audioCtx, { type: 'sine', fStart: 270, fEnd: 205, duration: 0.13, peak: g * 0.85, cutoff: 1800 });
          break;
        case 'delete':
          scheduleTone(audioCtx, { type: 'triangle', fStart: 360, fEnd: 240, duration: 0.085, peak: g * 0.8, cutoff: 2100 });
          break;
        case 'click':
        default:
          scheduleTone(audioCtx, { type: 'sine', fStart: 740, fEnd: 260, duration: 0.055, peak: g * 0.8, cutoff: 2500 });
          break;
      }
      lastPlayedAt = nowMs();
      playCount += 1;
      return true;
    } catch {
      return false;
    }
  }

  function syncControls() {
    if (!doc) return;
    const active = !muted && volume > 0;
    doc.querySelectorAll?.('[data-rt03-sound-toggle]').forEach(btn => {
      btn.setAttribute('aria-pressed', String(active));
      btn.setAttribute('aria-label', active ? 'Matikan suara UI' : 'Aktifkan suara UI');
      btn.classList.toggle('is-muted', !active);
    });
    doc.querySelectorAll?.('[data-rt03-sound-slider]').forEach(input => {
      if (String(input.value) !== String(volume)) input.value = String(volume);
    });
    doc.querySelectorAll?.('[data-rt03-sound-value]').forEach(el => {
      el.textContent = `${muted ? 0 : volume}%`;
    });
    doc.querySelectorAll?.('[data-rt03-sound-status]').forEach(el => {
      el.textContent = active ? `Aktif · ${volume}%` : 'Nonaktif';
    });
  }

  function setMuted(nextMuted) {
    muted = Boolean(nextMuted);
    saveState();
    syncControls();
    if (!muted && volume > 0) play('toggleOn', { force: true });
  }

  function setVolume(nextVolume) {
    const clamped = Math.min(100, Math.max(0, Math.round(Number(nextVolume) || 0)));
    volume = clamped;
    if (clamped > 0 && muted) muted = false;
    saveState();
    syncControls();
  }

  function classifyClickTarget(target) {
    if (!(target instanceof Element)) return null;
    if (target.closest('[data-rt03-no-sound], [data-rt03-anthem-toggle]')) return null;

    const control = target.closest(
      'button, a[href], summary, [role="button"], input[type="checkbox"], input[type="radio"]'
    );
    if (!control) return null;
    if (control.hasAttribute('disabled') || control.getAttribute('aria-disabled') === 'true') return null;

    if (control.matches('[data-rt03-sound-toggle], [data-rt03-sound-test], [data-rt03-sound-slider]')) {
      return null; // Handled directly by dedicated control handlers.
    }
    if (control.matches('[data-rt03-theme-option], [data-rt03-theme-cycle]')) {
      return 'toggleOn';
    }
    if (control.matches('input[type="checkbox"], input[type="radio"]')) {
      return control.checked ? 'toggleOn' : 'toggleOff';
    }
    if (control.matches('.rt03-bottom-tab')) {
      return 'bottomTab';
    }
    if (control.matches('.sidebar-link, .public-nav a')) {
      return 'nav';
    }
    if (control.matches('[data-rt03-sheet-open], [data-rt03-prefs-toggle], .entry-modal-wrap > button')) {
      return 'open';
    }
    if (control.matches('[data-rt03-sheet-close], [data-rt03-confirm-cancel], [data-rt03-feedback-close], .modal-heading .icon-button')) {
      return 'close';
    }
    if (control.matches('[data-rt03-confirm-proceed]')) {
      return 'delete';
    }
    if (control.matches('summary')) {
      const details = control.closest('details');
      return details?.open ? 'close' : 'open';
    }
    return 'click';
  }

  function mount() {
    syncControls();

    doc?.addEventListener?.('click', event => {
      const target = event.target instanceof Element ? event.target : null;
      if (!target) return;

      const toggleBtn = target.closest('[data-rt03-sound-toggle]');
      if (toggleBtn) {
        setMuted(!muted);
        return;
      }

      const testBtn = target.closest('[data-rt03-sound-test]');
      if (testBtn) {
        if (muted) setMuted(false);
        play('success', { force: true });
        return;
      }

      const kind = classifyClickTarget(target);
      if (kind) play(kind);
    });

    doc?.addEventListener?.('input', event => {
      const target = event.target instanceof Element ? event.target : null;
      if (target?.matches?.('[data-rt03-sound-slider]')) {
        setVolume(target.value);
      }
    });

    doc?.addEventListener?.('change', event => {
      const target = event.target instanceof Element ? event.target : null;
      if (target?.matches?.('[data-rt03-sound-slider]')) {
        play('toggleOn', { force: true });
      }
    });

    win?.addEventListener?.('storage', event => {
      if (event?.key === SOUND_MUTED_KEY) {
        muted = readMuted();
        syncControls();
      } else if (event?.key === SOUND_VOLUME_KEY) {
        volume = readVolume();
        syncControls();
      }
    });

    doc?.addEventListener?.('rt03:public:after-swap', syncControls);
    doc?.addEventListener?.('rt03:workspace:after-swap', syncControls);

    // Server-confirmed feedback sound on first load (only if AudioContext is already unlocked).
    const playServerFeedback = () => {
      if (!ctx || ctx.state !== 'running') return;
      if (doc?.querySelector?.('.notice-success')) play('success');
      else if (doc?.querySelector?.('.notice-error')) play('error');
    };
    doc?.addEventListener?.('rt03:workspace:after-swap', playServerFeedback);
  }

  return {
    isMuted: () => muted,
    getVolume: () => volume,
    getPlayCount: () => playCount,
    setMuted,
    setVolume,
    play,
    classifyClickTarget,
    syncControls,
    mount,
  };
}

if (typeof window !== 'undefined' && typeof document !== 'undefined' && !window.rt03Sound) {
  window.rt03Sound = createUiSoundController();
  window.rt03Sound.mount();
}
