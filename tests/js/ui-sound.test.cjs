const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

async function loadSoundModule() {
  const fileUrl = pathToFileURL(path.resolve(__dirname, '../../resources/js/ui-sound.js')).href;
  return import(fileUrl);
}

function makeFakeAudioCtx() {
  const peaks = [];
  class FakeAudioContext {
    constructor() {
      this.currentTime = 1;
      this.state = 'running';
      this.destination = {};
    }
    resume() { return Promise.resolve(); }
    createOscillator() {
      return {
        type: 'sine',
        frequency: { setValueAtTime() {}, exponentialRampToValueAtTime() {} },
        connect() {},
        start() {},
        stop() {},
      };
    }
    createGain() {
      return {
        gain: {
          setValueAtTime() {},
          linearRampToValueAtTime(v) { peaks.push(v); },
          exponentialRampToValueAtTime() {},
        },
        connect() {},
      };
    }
  }
  return { FakeAudioContext, peaks };
}

test('defaults to active at 15%, respects mute and zero volume, and rate-limits rapid bursts', async () => {
  const { createUiSoundController, DEFAULT_VOLUME } = await loadSoundModule();
  const { FakeAudioContext } = makeFakeAudioCtx();
  let clock = 1000;
  const store = {};
  const ctrl = createUiSoundController({
    AudioContext: FakeAudioContext,
    storage: { getItem: k => store[k] ?? null, setItem: (k, v) => { store[k] = v; } },
    nowMs: () => clock,
    isAnthemPlaying: () => false,
  });

  assert.equal(ctrl.isMuted(), false);
  assert.equal(ctrl.getVolume(), DEFAULT_VOLUME);

  assert.equal(ctrl.play('click'), true);
  assert.equal(ctrl.getPlayCount(), 1);

  // Rapid burst within 45ms cooldown is suppressed (single sound per action)
  clock += 10;
  assert.equal(ctrl.play('click'), false);
  assert.equal(ctrl.getPlayCount(), 1);

  // After cooldown passes, plays cleanly
  clock += 60;
  assert.equal(ctrl.play('nav'), true);
  assert.equal(ctrl.getPlayCount(), 2);

  // Mute immediately stops playback
  ctrl.setMuted(true);
  clock += 100;
  assert.equal(ctrl.play('click'), false);

  // Unmute with volume 0 also stays silent
  ctrl.setMuted(false);
  ctrl.setVolume(0);
  clock += 100;
  assert.equal(ctrl.play('click'), false);
});

test('ducks volume when Indonesia Raya anthem is playing and fails silently without AudioContext', async () => {
  const { createUiSoundController } = await loadSoundModule();
  const quietEnv = makeFakeAudioCtx();
  const duckedEnv = makeFakeAudioCtx();

  const c1 = createUiSoundController({
    AudioContext: quietEnv.FakeAudioContext,
    storage: { getItem: () => null, setItem() {} },
    nowMs: () => 5000,
    isAnthemPlaying: () => false,
  });
  c1.play('click');

  const c2 = createUiSoundController({
    AudioContext: duckedEnv.FakeAudioContext,
    storage: { getItem: () => null, setItem() {} },
    nowMs: () => 5000,
    isAnthemPlaying: () => true,
  });
  c2.play('click');

  assert.ok(duckedEnv.peaks[0] < quietEnv.peaks[0], 'UI sound gain should duck while anthem plays');

  const noAudio = createUiSoundController({
    AudioContext: null,
    storage: { getItem: () => null, setItem() {} },
    nowMs: () => 5000,
  });
  assert.equal(noAudio.play('click'), false);
});

test('supports bottomTab and warning cues with low-pass filter and anti-clipping gain cap', async () => {
  const { createUiSoundController } = await loadSoundModule();
  const filters = [];
  const { FakeAudioContext, peaks } = makeFakeAudioCtx();
  class FilteredAudioContext extends FakeAudioContext {
    createBiquadFilter() {
      const f = { type: '', frequency: { setValueAtTime(v) { filters.push(v); } }, connect() {} };
      return f;
    }
  }
  let clock = 2000;
  const ctrl = createUiSoundController({
    AudioContext: FilteredAudioContext,
    storage: { getItem: () => null, setItem() {} },
    nowMs: () => clock,
    isAnthemPlaying: () => false,
  });
  ctrl.setVolume(100);
  assert.equal(ctrl.play('bottomTab'), true);
  clock += 100;
  assert.equal(ctrl.play('warning'), true);
  assert.ok(filters.length >= 3, 'Expected low-pass filter on bottomTab + double-pulse warning');
  assert.ok(peaks.every(p => p <= 0.32), 'Peak gain must stay capped below clipping threshold');
});
