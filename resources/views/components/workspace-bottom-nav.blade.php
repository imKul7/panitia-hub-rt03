@props(['navigation', 'period'])
@php
  // Concise mobile tab labels while preserving full accessible names & distinguishing Dana vs Kas.
  $shortLabels = [
    'dashboard' => 'Beranda',
    'people.index' => 'Panitia',
    'tasks.index' => 'Tugas',
    'notes.index' => 'Catatan',
    'competitions.index' => 'Lomba',
    'registrations.index' => 'Peserta',
    'results.index' => 'Hasil',
    'prizes.index' => 'Hadiah',
    'inventory.index' => 'Alat',
    'schedules.index' => 'Jadwal',
    'announcements.index' => 'Info',
    'gallery.index' => 'Galeri',
    'documents.index' => 'Dokumen',
    'guides.index' => 'SOP',
    'mentor.index' => 'Mentor',
    'archive.index' => 'Arsip',
    'expenses.index' => 'Dana',
    'finance.index' => 'Kas',
    'periods.index' => 'Periode',
    'profile.index' => 'Profil',
  ];

  $primaryItems = collect($navigation['primary'] ?? [])->unique('route')->values();
  $moreItems = collect($navigation['more'] ?? [])->unique('route')->values();

  // Up to 4 top permitted primary destinations in server priority order.
  $tabItems = $primaryItems->take(4);
  $tabRoutes = $tabItems->pluck('route')->all();
  $overflowPrimary = $primaryItems->reject(fn ($item) => in_array($item['route'], $tabRoutes, true))->values();
  $overflowMore = $moreItems->reject(fn ($item) => in_array($item['route'], $tabRoutes, true))->values();
  $isMoreActive = $overflowPrimary->merge($overflowMore)->contains(fn ($item) => request()->routeIs($item['route']));
@endphp

<div class="rt03-mobile-nav-shell rt03-mobile-nav-shell--workspace"
     x-data="{ sheetOpen: false }"
     @keydown.escape.window="if (sheetOpen) { sheetOpen = false; $nextTick(() => $refs.moreBtn?.focus()); }">
  <nav class="rt03-bottom-bar" data-rt03-workspace-bottom-nav aria-label="Navigasi utama mobile panitia">
    @foreach($tabItems as $item)
      @php($short = $shortLabels[$item['route']] ?? $item['label'])
      <a href="{{ route($item['route']) }}"
         class="rt03-bottom-tab {{ request()->routeIs($item['route']) ? 'is-active' : '' }}"
         data-rt03-tab-path="{{ parse_url(route($item['route']), PHP_URL_PATH) }}"
         aria-label="{{ $short }} — {{ $item['label'] }}"
         @if(request()->routeIs($item['route'])) aria-current="page" @endif
         @click="sheetOpen = false">
        <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
        <i data-lucide="{{ $item['icon'] }}" aria-hidden="true"></i>
        <span>{{ $short }}</span>
      </a>
    @endforeach
    <button type="button"
            x-ref="moreBtn"
            class="rt03-bottom-tab {{ $isMoreActive ? 'is-active' : '' }}"
            data-rt03-sheet-open
            data-rt03-workspace-more-trigger
            :aria-expanded="sheetOpen.toString()"
            aria-controls="rt03-workspace-more-sheet"
            @click="sheetOpen = !sheetOpen">
      <span class="rt03-bottom-tab-pill" aria-hidden="true"></span>
      <i data-lucide="menu" aria-hidden="true"></i>
      <span>Lainnya</span>
    </button>
  </nav>

  <div class="rt03-sheet-backdrop" x-show="sheetOpen" x-cloak x-transition.opacity.duration.180ms @click="sheetOpen = false" role="presentation"></div>
  <section id="rt03-workspace-more-sheet"
           class="rt03-bottom-sheet"
           data-lenis-prevent
           x-show="sheetOpen"
           x-cloak
           x-transition.duration.200ms
           role="dialog"
           aria-modal="true"
           aria-label="Menu lengkap workspace panitia">
    <div class="rt03-sheet-handle" aria-hidden="true"></div>
    <div class="rt03-sheet-head">
      <div>
        <span class="eyebrow">{{ $navigation['label'] }} · {{ $period->year }}</span>
        <h2>Semua Menu &amp; Pengaturan</h2>
      </div>
      <button type="button" class="icon-button" data-rt03-sheet-close aria-label="Tutup menu" @click="sheetOpen = false; $nextTick(() => $refs.moreBtn?.focus())">
        <i data-lucide="x" aria-hidden="true"></i>
      </button>
    </div>

    <div class="rt03-sheet-scroll" data-rt03-workspace-sheet-links>
      @if($overflowPrimary->isNotEmpty())
        <div class="rt03-sheet-group-label">PRIORITAS PERAN</div>
        <div class="rt03-sheet-links">
          @foreach($overflowPrimary as $item)
            <a href="{{ route($item['route']) }}"
               class="rt03-sheet-link {{ request()->routeIs($item['route']) ? 'is-active' : '' }}"
               data-rt03-tab-path="{{ parse_url(route($item['route']), PHP_URL_PATH) }}"
               @if(request()->routeIs($item['route'])) aria-current="page" @endif
               @click="sheetOpen = false">
              <span class="rt03-sheet-link-icon"><i data-lucide="{{ $item['icon'] }}" aria-hidden="true"></i></span>
              <span><strong>{{ $item['label'] }}</strong><small>{{ $item['hint'] }}</small></span>
            </a>
          @endforeach
        </div>
      @endif

      @if($overflowMore->isNotEmpty())
        <div class="rt03-sheet-group-label">MODUL LAINNYA</div>
        <div class="rt03-sheet-links">
          @foreach($overflowMore as $item)
            <a href="{{ route($item['route']) }}"
               class="rt03-sheet-link {{ request()->routeIs($item['route']) ? 'is-active' : '' }}"
               data-rt03-tab-path="{{ parse_url(route($item['route']), PHP_URL_PATH) }}"
               @if(request()->routeIs($item['route'])) aria-current="page" @endif
               @click="sheetOpen = false">
              <span class="rt03-sheet-link-icon"><i data-lucide="{{ $item['icon'] }}" aria-hidden="true"></i></span>
              <span><strong>{{ $item['label'] }}</strong><small>{{ $item['hint'] }}</small></span>
            </a>
          @endforeach
        </div>
      @endif

      <div class="rt03-sheet-group-label">TAMPILAN &amp; SUARA</div>
      <x-preferences-panel :compact="true" />

      <div class="rt03-sheet-actions">
        <a href="{{ route('public.home') }}" target="_blank" rel="noopener noreferrer" class="btn btn-navy btn-small">
          <i data-lucide="external-link" aria-hidden="true"></i> Portal Warga
        </a>
        <form method="post" action="{{ route('logout') }}" class="rt03-sheet-logout-form">
          @csrf
          <button type="submit" class="btn btn-red btn-small btn-block">
            <i data-lucide="log-out" aria-hidden="true"></i> Keluar
          </button>
        </form>
      </div>
    </div>
  </section>
</div>
