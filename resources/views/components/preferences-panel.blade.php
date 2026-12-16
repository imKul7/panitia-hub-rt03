@props(['compact' => false])
<div class="rt03-prefs-card {{ $compact ? 'rt03-prefs-card--compact' : '' }}" data-rt03-prefs-panel>
  <div class="rt03-prefs-section">
    <div class="rt03-prefs-head">
      <span class="rt03-prefs-title">Tampilan</span>
      <span class="rt03-prefs-value" data-rt03-theme-current-label>Sistem</span>
    </div>
    <div class="rt03-theme-segmented" role="group" aria-label="Pilih tema tampilan">
      <button type="button" class="rt03-seg-btn" data-rt03-theme-option="light" aria-pressed="false">
        <i data-lucide="sun" aria-hidden="true"></i>
        <span>Terang</span>
      </button>
      <button type="button" class="rt03-seg-btn" data-rt03-theme-option="dark" aria-pressed="false">
        <i data-lucide="moon" aria-hidden="true"></i>
        <span>Gelap</span>
      </button>
      <button type="button" class="rt03-seg-btn" data-rt03-theme-option="system" aria-pressed="true">
        <i data-lucide="monitor" aria-hidden="true"></i>
        <span>Sistem</span>
      </button>
    </div>
  </div>

  <div class="rt03-prefs-section">
    <div class="rt03-prefs-head">
      <span class="rt03-prefs-title">Suara UI</span>
      <span class="rt03-prefs-value" data-rt03-sound-status>Aktif · 15%</span>
    </div>
    <div class="rt03-sound-row">
      <button type="button" class="rt03-sound-mute-btn" data-rt03-sound-toggle aria-pressed="true" aria-label="Matikan suara UI">
        <i data-lucide="volume-2" class="rt03-sound-icon-on" aria-hidden="true"></i>
        <i data-lucide="volume-x" class="rt03-sound-icon-off" aria-hidden="true"></i>
      </button>
      <input type="range" class="rt03-sound-slider" data-rt03-sound-slider min="0" max="100" step="5" value="15" aria-label="Volume suara UI">
      <span class="rt03-sound-pct" data-rt03-sound-value>15%</span>
      <button type="button" class="rt03-sound-test-btn" data-rt03-sound-test>Coba</button>
    </div>
  </div>
</div>
