@php
  $isMoreActive = request()->is('informasi/pengumuman') || request()->routeIs('public.gallery');
@endphp
<div class="rt03-mobile-nav-shell rt03-mobile-nav-shell--public"
     x-data="{ sheetOpen: false }"
     @keydown.escape.window="if (sheetOpen) { sheetOpen = false; $nextTick(() => $refs.moreBtn?.focus()); }">
  <nav class="rt03-bottom-bar" data-rt03-public-bottom-nav aria-label="Navigasi utama mobile warga">
    <a href="{{ route('public.home') }}"
       class="rt03-bottom-tab {{ request()->routeIs('public.home') ? 'is-active' : '' }}"
       data-rt03-tab-path="/"
       @if(request()->routeIs('public.home')) aria-current="page" @endif
       @click="sheetOpen = false">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="house" aria-hidden="true"></i>
      <span>Beranda</span>
    </a>
    <a href="{{ route('public.section', 'lomba') }}"
       class="rt03-bottom-tab {{ request()->is('informasi/lomba') ? 'is-active' : '' }}"
       data-rt03-tab-path="/informasi/lomba"
       @if(request()->is('informasi/lomba')) aria-current="page" @endif
       @click="sheetOpen = false">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="trophy" aria-hidden="true"></i>
      <span>Lomba</span>
    </a>
    <a href="{{ route('public.section', 'jadwal') }}"
       class="rt03-bottom-tab {{ request()->is('informasi/jadwal') ? 'is-active' : '' }}"
       data-rt03-tab-path="/informasi/jadwal"
       @if(request()->is('informasi/jadwal')) aria-current="page" @endif
       @click="sheetOpen = false">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="calendar-days" aria-hidden="true"></i>
      <span>Jadwal</span>
    </a>
    <a href="{{ route('public.section', 'hasil') }}"
       class="rt03-bottom-tab {{ request()->is('informasi/hasil') ? 'is-active' : '' }}"
       data-rt03-tab-path="/informasi/hasil"
       @if(request()->is('informasi/hasil')) aria-current="page" @endif
       @click="sheetOpen = false">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="medal" aria-hidden="true"></i>
      <span>Hasil</span>
    </a>
    <button type="button"
            x-ref="moreBtn"
            class="rt03-bottom-tab {{ $isMoreActive ? 'is-active' : '' }}"
            data-rt03-sheet-open
            data-rt03-more-trigger
            :aria-expanded="sheetOpen.toString()"
            aria-controls="rt03-public-more-sheet"
            @click="sheetOpen = !sheetOpen">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="menu" aria-hidden="true"></i>
      <span>Lainnya</span>
    </button>
  </nav>

  <div class="rt03-sheet-backdrop" x-show="sheetOpen" x-cloak x-transition.opacity.duration.180ms @click="sheetOpen = false" role="presentation"></div>
  <section id="rt03-public-more-sheet"
           class="rt03-bottom-sheet"
           data-lenis-prevent
           x-show="sheetOpen"
           x-cloak
           x-transition.duration.200ms
           role="dialog"
           aria-modal="true"
           aria-label="Menu lainnya portal warga">
    <div class="rt03-sheet-handle" aria-hidden="true"></div>
    <div class="rt03-sheet-head">
      <div>
        <span class="eyebrow">PORTAL WARGA RT 03</span>
        <h2>Menu &amp; Pengaturan</h2>
      </div>
      <button type="button" class="icon-button" data-rt03-sheet-close aria-label="Tutup menu" @click="sheetOpen = false; $nextTick(() => $refs.moreBtn?.focus())">
        <i data-lucide="x" aria-hidden="true"></i>
      </button>
    </div>

    <div class="rt03-sheet-links" data-rt03-public-sheet-links>
      <a href="{{ route('public.section', 'pengumuman') }}"
         class="rt03-sheet-link {{ request()->is('informasi/pengumuman') ? 'is-active' : '' }}"
         data-rt03-tab-path="/informasi/pengumuman"
         @if(request()->is('informasi/pengumuman')) aria-current="page" @endif
         @click="sheetOpen = false">
        <span class="rt03-sheet-link-icon"><i data-lucide="megaphone" aria-hidden="true"></i></span>
        <span><strong>Pengumuman</strong><small>Informasi resmi panitia RT 03</small></span>
      </a>
      <a href="{{ route('public.gallery') }}"
         class="rt03-sheet-link {{ request()->routeIs('public.gallery') ? 'is-active' : '' }}"
         data-rt03-tab-path="/galeri"
         @if(request()->routeIs('public.gallery')) aria-current="page" @endif
         @click="sheetOpen = false">
        <span class="rt03-sheet-link-icon"><i data-lucide="images" aria-hidden="true"></i></span>
        <span><strong>Galeri Foto</strong><small>Dokumentasi kegiatan warga</small></span>
      </a>
      <a href="{{ route('login') }}"
         class="rt03-sheet-link rt03-sheet-link--accent"
         data-rt03-full-navigation
         @click="sheetOpen = false">
        <span class="rt03-sheet-link-icon"><i data-lucide="log-in" aria-hidden="true"></i></span>
        <span><strong>Area Panitia</strong><small>Masuk ke workspace internal RT 03</small></span>
      </a>
    </div>

    <x-preferences-panel :compact="true" />
  </section>
</div>
