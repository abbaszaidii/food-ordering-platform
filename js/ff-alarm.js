/* js/ff-alarm.js — The new-order alarm: loud and hard to miss in a noisy kitchen.
   ffAlarm()       rings a two-tone bell pattern three times (about 2.5 seconds).
   ffAlarm(1)      rings once (used for reminders).
   Browsers only allow sound after the person has touched the page once, so the first tap or key press unlocks it. */
(function () {
  'use strict';
  const AC = window.AudioContext || window.webkitAudioContext;
  let ctx = null, out = null;

  function ready() {
    if (!AC) return null;
    if (!ctx) {
      ctx = new AC();
      // A compressor lets the bell play near full volume without distorting
      const comp = ctx.createDynamicsCompressor();
      comp.threshold.value = -10; comp.knee.value = 6; comp.ratio.value = 8; comp.attack.value = 0.002; comp.release.value = 0.1;
      out = ctx.createGain();
      out.gain.value = 1.0;
      comp.connect(out).connect(ctx.destination);
      out = comp;
    }
    if (ctx.state === 'suspended') ctx.resume();
    return ctx;
  }
  ['pointerdown', 'keydown', 'touchstart'].forEach(ev => addEventListener(ev, ready, { once: true, passive: true }));

  // One strike: a bright square tone with a quick attack and short ring, plus an octave for body
  function strike(at, freq) {
    [[freq, 'square', 0.55], [freq * 2, 'triangle', 0.35]].forEach(([f, type, vol]) => {
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.type = type; o.frequency.setValueAtTime(f, at);
      g.gain.setValueAtTime(0.0001, at);
      g.gain.exponentialRampToValueAtTime(vol, at + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, at + 0.22);
      o.connect(g).connect(out);
      o.start(at); o.stop(at + 0.24);
    });
  }

  window.ffAlarm = function (rings) {
    try {
      if (!ready() || ctx.state !== 'running') return false;
      const n = Math.max(1, Math.min(5, rings || 3));
      const t0 = ctx.currentTime + 0.02;
      for (let r = 0; r < n; r++) {
        const base = t0 + r * 0.85;
        // ding-dong-ding-dong: high, low, high, low
        [988, 740, 988, 740].forEach((f, i) => strike(base + i * 0.16, f));
      }
      if ('vibrate' in navigator) navigator.vibrate([300, 120, 300, 120, 500]);
      return true;
    } catch (e) { return false; }
  };
})();
