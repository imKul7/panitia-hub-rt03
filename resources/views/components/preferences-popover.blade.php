@props(['align' => 'right', 'label' => 'Tampilan & Suara'])
<div class="rt03-prefs-popover-wrap" x-data="{ open: false }" @keydown.escape.window="open = false" @click.outside="open = false">
  <button type="button"
          class="icon-button rt03-prefs-trigger"
          data-rt03-prefs-toggle
          :aria-expanded="open.toString()"
          aria-haspopup="dialog"
          aria-label="{{ $label }}"
          title="{{ $label }}"
          @click="open = !open">
    <i data-lucide="sun-moon" aria-hidden="true"></i>
  </button>
  <div class="rt03-prefs-popover rt03-prefs-popover--{{ $align }}"
       x-show="open"
       x-cloak
       x-transition.opacity.duration.150ms
       role="dialog"
       aria-label="{{ $label }}">
    <x-preferences-panel :compact="true" />
  </div>
</div>
