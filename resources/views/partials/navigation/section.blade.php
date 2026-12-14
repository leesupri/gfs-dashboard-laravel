{{-- One menu section (a group, or Settings): a header that expands it (or, in the
     two-level organisation, opens it) and its permitted pages. --}}
@php
  $key      = $section['key'];
  $isGroup  = $key !== 'settings';
  $panelId  = 'gfs-nav-' . $key;
@endphp
<section class="gfs-nav-section{{ $isGroup ? '' : ' gfs-nav-section--settings' }}{{ $section['active'] ? ' is-open is-current' : '' }}"
  data-section="{{ $key }}"
  :class="$store.nav.sectionClass('{{ $key }}')">
  <button type="button"
    class="gfs-nav-link gfs-nav-group{{ $isGroup ? '' : ' gfs-nav-group--settings' }}"
    aria-controls="{{ $panelId }}"
    aria-expanded="{{ $section['active'] ? 'true' : 'false' }}"
    :aria-expanded="$store.nav.isExpanded('{{ $key }}') ? 'true' : 'false'"
    @if(! $isGroup) data-tip="Settings" @endif
    @click="$store.nav.section('{{ $key }}')">
    <svg class="gfs-nav-back h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5"/>
    </svg>
    <x-nav-icon :name="$section['icon']" :class="$isGroup ? 'h-4 w-4' : 'h-5 w-5'" />
    <span class="gfs-nav-label gfs-nav-group-label"><span class="gfs-nav-back-text">Back to sections: </span>{{ $section['label'] }}</span>
    @if($isGroup)
      <span class="gfs-nav-count" aria-label="{{ count($section['items']) }} pages">{{ count($section['items']) }}</span>
    @endif
    <svg class="gfs-nav-chevron h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/>
    </svg>
  </button>
  <div class="gfs-nav-items" id="{{ $panelId }}">
    <div class="gfs-nav-items-inner" role="group" aria-label="{{ $section['label'] }}">
      @foreach($section['items'] as $item)
        @include('partials.navigation.link', ['item' => $item])
      @endforeach
    </div>
  </div>
</section>
