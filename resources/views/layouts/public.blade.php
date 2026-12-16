<!DOCTYPE html>
<html lang="id">
<head>
<!-- PANITIAHUB-FAVICON -->
  @php($faviconFile = collect(['logo.jpeg','logo.jpg','logo.png','logo.webp'])->first(fn ($name) => is_file(public_path('images/rt03/'.$name))))
  @if($faviconFile)
    <link rel="icon" href="{{ asset('images/rt03/'.$faviconFile) }}">
  @else
    <link rel="icon" href="{{ asset('favicon.ico') }}">
  @endif
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <meta name="theme-color" content="#f8f6f3"><meta name="description" content="Informasi kegiatan kemerdekaan RT 03: jadwal, lomba, pengumuman, dan hasil resmi panitia.">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">
  @if(request()->routeIs('public.home') && is_file(public_path('images/rt03/optimized/hero-kemerdekaan-640.webp')))
    <link rel="preload" as="image" type="image/webp"
          imagesrcset="{{ asset('images/rt03/optimized/hero-kemerdekaan-640.webp') }} 640w, {{ asset('images/rt03/optimized/hero-kemerdekaan-1024.webp') }} 1024w, {{ asset('images/rt03/optimized/hero-kemerdekaan-1440.webp') }} 1440w"
          imagesizes="(max-width: 880px) 100vw, 52vw" fetchpriority="high">
  @endif
  <script src="{{ asset('js/rt03-theme-init.js') }}"></script>
  <title>@yield('title','Beranda') · PANITIA HUB RT 03</title>
  @vite(['resources/css/app.css','resources/js/app.js'])
  {{-- Quick same-origin navigation is handled by public-navigation.js.
       If JavaScript is unavailable, links still perform normal Laravel GET requests. --}}
</head>
<body class="public-body rt03-independence-theme {{ request()->routeIs('public.home') ? 'rt03-public-home' : 'rt03-public-inner' }}" data-rt03-public-router>
  <div class="public-topline"><span>WARGA RT 03</span><span>BERSAMA • BERGERAK • BERKARYA</span></div>
  <header class="public-header">
    <a class="brand" href="{{ route('public.home') }}" aria-label="PANITIA HUB RUKUN TETANGGA 03, beranda">
      <span class="brand-mark">@php($rtLogo = is_file(public_path('images/rt03/optimized/logo-96.webp')) ? 'optimized/logo-96.webp' : collect(['logo.png','logo.jpg','logo.jpeg','logo.webp'])->first(fn($f) => file_exists(public_path('images/rt03/'.$f))))@if($rtLogo)<img src="{{ asset('images/rt03/'.$rtLogo) }}" alt="Logo RT 03" width="46" height="46" decoding="async">@else<span>03</span>@endif</span><span class="brand-text"><strong>PANITIA HUB</strong><small>RUKUN TETANGGA 03</small></span>
    </a>
    <button class="mobile-menu-btn" type="button" data-mobile-menu aria-label="Buka navigasi" aria-expanded="false"><span></span><span></span><span></span></button>
    <nav class="public-nav" data-public-nav aria-label="Navigasi warga">
      <a class="{{ request()->routeIs('public.home')?'is-active':'' }}" href="{{ route('public.home') }}">Beranda</a>
      <a class="{{ request()->is('informasi/lomba')?'is-active':'' }}" href="{{ route('public.section','lomba') }}">Lomba</a>
      <a class="{{ request()->is('informasi/jadwal')?'is-active':'' }}" href="{{ route('public.section','jadwal') }}">Jadwal</a>
      <a class="{{ request()->is('informasi/pengumuman')?'is-active':'' }}" href="{{ route('public.section','pengumuman') }}">Pengumuman</a>
      <a class="{{ request()->is('informasi/hasil')?'is-active':'' }}" href="{{ route('public.section','hasil') }}">Hasil</a><a class="{{request()->routeIs('public.gallery')?'is-active':''}}" href="{{route('public.gallery')}}">Galeri</a>
      {{-- Mobile only: desktop has the separate Area Panitia button. Always
           use full navigation for login, never the six-page public router. --}}
      <a href="{{ route('login') }}" class="rt03-mobile-login-link"
         data-rt03-full-navigation>
        <span>Area Panitia</span>
        <span aria-hidden="true">↗</span>
      </a>
    </nav>
    <div class="header-actions" style="display:inline-flex;align-items:center;gap:10px">
      <x-preferences-popover align="right" />
      <a href="{{ route('login') }}" class="btn btn-navy btn-small header-login">Area Panitia <span aria-hidden="true">↗</span></a>
    </div>
  </header>
  <main id="main">@yield('content')</main>
  {{-- Music persists outside <main> when rapid resident navigation swaps content. --}}
  @php($rt03AudioFile = 'audio/indonesia-raya-instrumental.mp3')
  @if(is_file(public_path($rt03AudioFile)))
    <audio id="rt03-public-anthem" data-rt03-anthem-audio
           preload="auto" src="{{ asset($rt03AudioFile) }}"></audio>
    <aside class="rt03-anthem-dock" data-rt03-anthem-player aria-label="Kontrol musik kemerdekaan">
      <span class="rt03-anthem-dock-icon" aria-hidden="true"><i data-lucide="music-2"></i></span>
      <div class="rt03-anthem-dock-copy">
        <strong>Instrumental Indonesia Raya</strong>
        <span data-rt03-anthem-status>Menyiapkan musik...</span>
      </div>
      <button class="rt03-anthem-toggle" type="button" data-rt03-anthem-toggle
              aria-label="Putar musik instrumental" aria-pressed="false">
        <i data-lucide="music-2" aria-hidden="true"></i>
        <span data-rt03-anthem-label>Putar</span>
      </button>
    </aside>
  @endif

  <footer class="public-footer"><div class="footer-inner"><div><div class="brand brand--light"><span class="brand-mark">@php($rtLogo = collect(['logo.png','logo.jpg','logo.jpeg','logo.webp'])->first(fn($f) => file_exists(public_path('images/rt03/'.$f))))@if($rtLogo)<img src="{{ asset('images/rt03/'.$rtLogo) }}" alt="Logo RT 03">@else<span>03</span>@endif</span><span class="brand-text"><strong>PANITIA HUB</strong><small>UNTUK GENERASI SELANJUTNYA</small></span></div><p>Dibangun untuk kerja sama yang lebih rapi, hangat, dan berkelanjutan.</p></div><div class="footer-links"><a href="{{route('public.section','jadwal')}}">Jadwal</a><a href="{{route('public.section','lomba')}}">Lomba</a><a href="{{route('public.section','pengumuman')}}">Pengumuman</a><a href="{{route('public.gallery')}}">Galeri</a><a href="{{route('login')}}">Masuk Panitia</a></div></div><div class="footer-bottom">© {{ date('Y') }} PANITIA HUB RT 03 <span>Dirancang untuk komunitas, bukan sekadar acara.</span></div></footer>
  <x-public-bottom-nav />
<x-loading-animation />
</body></html>
