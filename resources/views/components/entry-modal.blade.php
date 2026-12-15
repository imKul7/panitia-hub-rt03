@props(['title'=>'Tambah data','label'=>'Tambah baru','openOnError'=>false,'icon'=>'plus','buttonClass'=>'btn btn-red'])
<div x-data="{open: {{ $openOnError ? 'true' : 'false' }}, openModal() { this.open = true; this.$nextTick(() => { this.$refs.dialog?.querySelector('input:not([type=hidden]),select,textarea,button')?.focus(); }); }, closeModal() { this.open = false; this.$nextTick(() => { this.$refs.trigger?.focus(); }); }}" class="entry-modal-wrap">
  <button type="button" x-ref="trigger" class="{{ $buttonClass }}" @click="openModal()"><i data-lucide="{{ $icon }}" aria-hidden="true"></i> {{ $label }}</button>
  <template x-teleport="body">
    <div x-show="open" x-transition.opacity class="modal-overlay" x-cloak @keydown.escape.window="if(open) closeModal()" @click.self="closeModal()" role="presentation">
      <section x-ref="dialog" x-show="open" x-transition.scale.90 class="modal-dialog" data-lenis-prevent role="dialog" aria-modal="true" aria-label="{{ $title }}">
        <div class="modal-heading"><div><span class="eyebrow">PANITIA HUB / FORMULIR</span><h2>{{ $title }}</h2></div><button type="button" class="icon-button" aria-label="Tutup" @click="closeModal()"><i data-lucide="x"></i></button></div>
        <div class="modal-content">{{ $slot }}</div>
      </section>
    </div>
  </template>
</div>
