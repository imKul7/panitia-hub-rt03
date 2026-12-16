/**
 * PANITIA HUB RT 03 — Civic Motion Interactive Engine (2027)
 *
 * - Subtle 3D tilt & pointer-follow radial highlight strictly on showcase cards
 *   (feature-tile, competition-card, gallery-card, metric-card) under pointer:fine.
 *   Never applied to tables, forms, or finance rows.
 * - First-visit numeric KPI count-up on dashboard metric cards (never hides content).
 * - Smooth swap-entrance transition & bottom-sheet scroll lock.
 * - Strictly respects prefers-reduced-motion and cleans up on SPA swap.
 */

const TILT_SELECTOR = '.feature-tile, .competition-card, .gallery-card, .metric-card';

function prefersReducedMotion() {
  try {
    return window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches ?? false;
  } catch {
    return false;
  }
}

function hasFinePointer() {
  try {
    return window.matchMedia?.('(hover: hover) and (pointer: fine)')?.matches ?? false;
  } catch {
    return false;
  }
}

function bindCardTilt(root = document) {
  if (prefersReducedMotion() || !hasFinePointer()) return;

  root.querySelectorAll(TILT_SELECTOR).forEach((card) => {
    if (card.dataset.rt03TiltBound === '1') return;
    if (card.closest('table, form, .data-table, .finance-table')) return;
    card.dataset.rt03TiltBound = '1';
    card.classList.add('rt03-tilt-card');

    let rafId = 0;

    const onMove = (event) => {
      if (rafId) cancelAnimationFrame(rafId);
      rafId = requestAnimationFrame(() => {
        const rect = card.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        const px = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width));
        const py = Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height));
        const rx = (0.5 - py) * 4.5; // restrained max ±2.25deg
        const ry = (px - 0.5) * 4.5;
        card.style.setProperty('--rt03-mx', `${(px * 100).toFixed(1)}%`);
        card.style.setProperty('--rt03-my', `${(py * 100).toFixed(1)}%`);
        card.style.setProperty('--rt03-rx', `${rx.toFixed(2)}deg`);
        card.style.setProperty('--rt03-ry', `${ry.toFixed(2)}deg`);
      });
    };

    const onLeave = () => {
      if (rafId) cancelAnimationFrame(rafId);
      card.style.setProperty('--rt03-rx', '0deg');
      card.style.setProperty('--rt03-ry', '0deg');
    };

    card.addEventListener('pointermove', onMove, { passive: true });
    card.addEventListener('pointerleave', onLeave, { passive: true });
  });
}

function animateKpiCounters(root = document) {
  if (prefersReducedMotion()) return;

  root.querySelectorAll('.metric-number').forEach((el) => {
    if (el.dataset.rt03Counted === '1') return;
    const raw = (el.textContent || '').trim();
    if (!/^\d{1,6}$/.test(raw)) return;
    const target = Number(raw);
    el.dataset.rt03Counted = '1';
    if (!Number.isFinite(target) || target <= 1) return;

    const start = performance.now();
    const duration = Math.min(620, 260 + target * 8);

    const tick = (now) => {
      const progress = Math.min(1, (now - start) / duration);
      const eased = 1 - Math.pow(1 - progress, 3);
      el.textContent = String(Math.round(target * eased));
      if (progress < 1) {
        requestAnimationFrame(tick);
      } else {
        el.textContent = raw;
      }
    };

    requestAnimationFrame(tick);
  });
}

function pulseSwapEntrance(selector) {
  if (prefersReducedMotion()) return;
  const target = document.querySelector(selector);
  if (!target) return;
  target.classList.remove('rt03-page-entering');
  // Force reflow so subsequent rapid swaps re-trigger cleanly
  void target.offsetWidth;
  target.classList.add('rt03-page-entering');
}

function initCivicMotion() {
  if (typeof window === 'undefined' || typeof document === 'undefined') return;
  if (window.__rt03CivicMotionInit) return;
  window.__rt03CivicMotionInit = true;

  const hydrate = () => {
    bindCardTilt(document);
    animateKpiCounters(document);
    const lazySlides = document.querySelectorAll('[data-rt03-lazy-bg]');
    if (lazySlides.length > 0) {
      setTimeout(() => {
        lazySlides.forEach((el) => {
          const url = el.getAttribute('data-rt03-lazy-bg');
          if (url && !el.style.backgroundImage) {
            el.style.backgroundImage = `url('${url}')`;
            el.removeAttribute('data-rt03-lazy-bg');
          }
        });
      }, 900);
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', hydrate, { once: true });
  } else {
    hydrate();
  }

  document.addEventListener('rt03:public:after-swap', () => {
    hydrate();
    pulseSwapEntrance('main#main');
  });

  document.addEventListener('rt03:workspace:after-swap', () => {
    hydrate();
    pulseSwapEntrance('main.page-content');
  });
}

initCivicMotion();
