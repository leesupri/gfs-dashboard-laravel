<!-- resources\views\partials\footer.blade.php -->
<footer>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3 text-xs sm:px-6 lg:px-8" style="color:var(--text-muted)">
    <span>© {{ date('Y') }} {{ config('brand.owner') }}. All rights reserved.</span>
    <span class="flex flex-wrap items-center gap-x-4 gap-y-1">
      <span>{{ config('brand.attribution') }}</span>
      <span class="tabular-nums" title="Application version">{{ config('brand.name') }} v{{ ltrim(config('app.version'), 'vV') }}</span>
    </span>
  </div>
</footer>
