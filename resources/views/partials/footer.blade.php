<!-- resources\views\partials\footer.blade.php -->
<footer>
  <div class="gfs-footer flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3 text-xs sm:px-6 lg:px-8" style="color:var(--text-muted)">
    <span class="gfs-footer-copy">© {{ date('Y') }} {{ config('brand.owner') }}. All rights reserved.</span>
    <span class="gfs-footer-meta flex flex-wrap items-center gap-x-4 gap-y-1">
      <span class="gfs-footer-credit">{{ config('brand.attribution') }}</span>
      <span class="gfs-footer-version tabular-nums" title="Application version">{{ config('brand.name') }} v{{ config('brand.version') }}</span>
    </span>
  </div>
</footer>
