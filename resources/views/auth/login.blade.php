<!DOCTYPE html><html lang="id"><head>
<!-- PANITIAHUB-FAVICON -->
  <link rel="icon" type="image/jpeg" href="{{ asset('images/rt03/logo.jpeg') }}?v=20261123"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="color-scheme" content="light dark"><meta name="theme-color" content="#11233a"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">@if(is_file(public_path('images/rt03/optimized/panitia-01-960.webp')))<link rel="preload" as="image" type="image/webp" href="{{ asset('images/rt03/optimized/panitia-01-960.webp') }}" fetchpriority="high">@endif<script src="{{ asset('js/rt03-theme-init.js') }}"></script><title>Masuk · PANITIA HUB RT 03</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="login-body"><main class="login-shell">
  <section class="login-scene" aria-label="Foto kegiatan panitia RT 03">
    @php($photos = collect([
      ['orig' => collect(['panitia-01.jpg','panitia-01.jpeg','panitia-01.webp'])->first(fn($f)=>file_exists(public_path('images/rt03/'.$f))), 'webp' => is_file(public_path('images/rt03/optimized/panitia-01-960.webp')) ? 'optimized/panitia-01-960.webp' : null],
      ['orig' => collect(['panitia-02.jpg','panitia-02.jpeg','panitia-02.webp'])->first(fn($f)=>file_exists(public_path('images/rt03/'.$f))), 'webp' => is_file(public_path('images/rt03/optimized/panitia-02-960.webp')) ? 'optimized/panitia-02-960.webp' : null],
      ['orig' => collect(['panitia-03.jpg','panitia-03.jpeg','panitia-03.webp'])->first(fn($f)=>file_exists(public_path('images/rt03/'.$f))), 'webp' => is_file(public_path('images/rt03/optimized/panitia-03-960.webp')) ? 'optimized/panitia-03-960.webp' : null],
    ])->filter(fn($p) => !empty($p['orig']))->values())
    <div class="login-photo-stack" data-login-gallery>
      @forelse($photos as $idx=>$photo)
      @if($idx === 0)
        <div class="login-photo active" data-login-slide style="background-image:url('{{ asset('images/rt03/'.$photo['orig']) }}');@if($photo['webp'])background-image:image-set(url('{{ asset('images/rt03/'.$photo['webp']) }}') type('image/webp'),url('{{ asset('images/rt03/'.$photo['orig']) }}') type('image/jpeg'));@endif"></div>
      @else
        <div class="login-photo" data-login-slide data-rt03-lazy-bg="{{ asset('images/rt03/'.($photo['webp'] ?? $photo['orig'])) }}"></div>
      @endif
      @empty
      <div class="login-art"><div class="login-circle login-circle-a"></div><div class="login-circle login-circle-b"></div><span class="art-year">17<span>08</span></span></div>
      @endforelse
    </div>
    <div class="login-scene-overlay"></div>
    <a href="{{route('public.home')}}" class="login-back"><i data-lucide="arrow-left"></i> Kembali ke portal warga</a>
    <div class="login-scene-copy"><span class="login-scene-kicker"><span class="live-dot"></span> RUANG KERJA KITA</span><h1 data-word-reveal>Bergerak bersama.<br>Mewariskan cerita.</h1><p>Untuk panitia yang belajar, berproses, dan menyiapkan perayaan terbaik bagi lingkungan kita.</p><div class="login-chapter">RT 03 / EST. UNTUK GENERASI BERIKUTNYA</div></div>
  </section>
  <section class="login-form-side"><div class="rt03-login-prefs-bar"><x-preferences-popover align="right" /></div><div class="login-form-content"><div class="brand login-brand"><span class="brand-mark">@php($rtLogo = is_file(public_path('images/rt03/optimized/logo-96.webp')) ? 'optimized/logo-96.webp' : collect(['logo.png','logo.jpg','logo.jpeg','logo.webp'])->first(fn($f) => file_exists(public_path('images/rt03/'.$f))))@if($rtLogo)<img src="{{ asset('images/rt03/'.$rtLogo) }}" alt="Logo RT 03" width="46" height="46" decoding="async">@else<span>03</span>@endif</span><span class="brand-text"><strong>PANITIA HUB</strong><small>RUANG PANITIA</small></span></div><div class="login-intro"><span class="eyebrow">SELAMAT DATANG KEMBALI</span><h2>Masuk ke ruang panitia<span class="red-period">.</span></h2><p>Masuk dengan ID RT03 dan kata sandi.</p></div>
  @if($errors->any())<div class="notice notice-error" role="alert">{{ $errors->first() }}</div>@endif
  <form method="post" action="{{route('login.submit')}}" class="form-stack">@csrf
    <label class="field"><span>ID Login</span><input type="text" name="login_id" value="{{old('login_id')}}" placeholder="Contoh: RT03-01" autocomplete="username" autocapitalize="characters" spellcheck="false" maxlength="24" required autofocus></label>
    <label class="field"><span>Kata sandi</span><span class="rt03-profile-password-field"><input type="password" name="password" placeholder="Masukkan kata sandi" autocomplete="current-password" required><button type="button" data-toggle-password aria-label="Tampilkan kata sandi" aria-pressed="false" title="Lihat kata sandi"><i data-lucide="eye" aria-hidden="true"></i></button></span></label>
    <button type="submit" class="btn btn-red btn-block login-submit">Masuk ke Dashboard <i data-lucide="arrow-up-right"></i></button>
  </form><p class="login-help">Belum punya ID? Hubungi ketua atau admin RT 03.</p></div><div class="login-form-footer">© {{date('Y')}} PANITIA HUB RT 03 <span>BERSAMA, LEBIH TERARAH.</span></div></section>
</main><x-form-feedback /><x-loading-animation />
</body></html>
