<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <title>Sedang Menyiapkan Layanan · PANITIA HUB RT 03</title>
  <style>
    :root { --bg: #f7f6f3; --card: #ffffff; --ink: #152941; --muted: #4f5d6d; --border: #e2e8f0; --red: #c62934; --red-dark: #a61e29; }
    @media (prefers-color-scheme: dark) {
      :root { --bg: #0b1220; --card: #111c2e; --ink: #edf2f7; --muted: #9fb0c6; --border: rgba(148,174,206,.18); --red: #f04b59; --red-dark: #d93846; }
    }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: var(--bg); color: var(--ink); font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
    .card { width: 100%; max-width: 460px; background: var(--card); border: 1px solid var(--border); border-top: 4px solid var(--red); border-radius: 18px; padding: 32px 28px; box-shadow: 0 18px 44px rgba(13,27,45,.12); text-align: center; }
    .badge { display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: .14em; color: var(--red); text-transform: uppercase; margin-bottom: 10px; }
    h1 { font-size: 22px; line-height: 1.25; margin: 0 0 10px; }
    p { font-size: 14px; line-height: 1.65; color: var(--muted); margin: 0 0 22px; }
    .actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
    .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 20px; border-radius: 12px; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; border: 1px solid transparent; }
    .btn-red { background: var(--red); color: #fff; }
    .btn-red:hover { background: var(--red-dark); }
    .btn-outline { background: transparent; border-color: var(--border); color: var(--ink); }
    .foot { margin-top: 22px; font-size: 11px; letter-spacing: .12em; color: var(--muted); font-weight: 700; }
  </style>
</head>
<body>
  <main class="card" role="main">
    <span class="badge">PANITIA HUB · RT 03</span>
    <h1>{{ !empty($isWriteAttempt) && ($writePhase ?? null) === 'in_progress' ? 'Koneksi terputus saat memproses' : 'Sedang menyiapkan layanan' }}</h1>
    <p>
      @if(!empty($isWriteAttempt) && ($writePhase ?? null) === 'in_progress')
        Status penyimpanan belum dapat dipastikan. Periksa kembali riwayat data sebelum mengirim ulang.
      @elseif(!empty($isWriteAttempt))
        Server sedang mempersiapkan koneksi database sebelum penyimpanan dijalankan. Silakan kembali dan coba kirim ulang sebentar lagi.
      @else
        Server sedang mempersiapkan koneksi. Silakan tunggu sebentar lalu muat ulang halaman ini.
      @endif
    </p>
    <div class="actions">
      @if(!empty($isWriteAttempt))
        <a href="{{ $safeReturn['url'] ?? '/' }}" class="btn btn-red">{{ $safeReturn['label'] ?? 'Kembali ke Halaman Sebelumnya' }}</a>
        @if(($safeReturn['secondary_url'] ?? '/') !== ($safeReturn['url'] ?? '/'))
          <a href="{{ $safeReturn['secondary_url'] ?? '/' }}" class="btn btn-outline">{{ $safeReturn['secondary_label'] ?? 'Ke Beranda' }}</a>
        @endif
      @else
        <a href="{{ request()->fullUrl() }}" class="btn btn-red">Coba Lagi</a>
        <a href="/" class="btn btn-outline">Ke Beranda</a>
      @endif
    </div>
    <div class="foot">BERSAMA · BERGERAK · BERKARYA</div>
  </main>
</body>
</html>
