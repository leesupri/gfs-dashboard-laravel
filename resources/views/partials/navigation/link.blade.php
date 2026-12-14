{{-- A page link in the sidebar. data-tip feeds the shared tooltip layer (icon-only states);
     the label stays in the accessibility tree in every state. --}}
<a href="{{ $item['href'] }}"
   class="gfs-nav-link gfs-nav-item group{{ $item['active'] ? ' is-active' : '' }}"
   data-tip="{{ $item['label'] }}"
   @if($item['active']) aria-current="page" @endif
   @click="if ($store.nav.follow($event)) loading = true">
  <span class="gfs-nav-pill" aria-hidden="true"></span>
  <x-nav-icon :name="$item['icon']" :active="$item['active']" />
  <span class="gfs-nav-label">{{ $item['label'] }}</span>
</a>
