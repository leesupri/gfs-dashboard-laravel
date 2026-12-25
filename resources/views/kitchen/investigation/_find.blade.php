{{-- Phase 6E.2 (Part E): Find bill. Exact references only; shown only to staff who may open a bill investigation.
     $fid keeps the field id unique when a page has another search box. --}}
@php $fid = $fid ?? 'find-bill'; @endphp
@if ($currentStaffUser?->hasAccess('kitchen.investigation.view'))
  <form method="GET" action="{{ route('kitchen.investigation.find') }}" role="search" aria-label="Find a bill"
    class="rounded-2xl border bg-white p-3 shadow-sm sm:p-4" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
    <label for="{{ $fid }}" class="block text-sm font-medium" style="color:var(--text-primary)">Find a bill</label>
    <p id="{{ $fid }}-hint" class="text-xs" style="color:var(--text-secondary)">Bill, invoice or order number, or an exception reference (KEX-000123). Exact matches only.</p>
    <div class="mt-2 flex flex-col gap-2 sm:flex-row">
      <input id="{{ $fid }}" name="bill" value="{{ old('bill', $value ?? '') }}" maxlength="40" autocomplete="off" spellcheck="false" required
        aria-describedby="{{ $fid }}-hint{{ $errors->has('bill') ? ' ' . $fid . '-error' : '' }}" @if ($errors->has('bill')) aria-invalid="true" autofocus @endif
        class="min-h-11 w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20 sm:max-w-xs"
        style="border-color:var(--card-border); color:var(--text-primary)">
      <button type="submit" class="min-h-11 rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Find bill</button>
      <a href="{{ route('kitchen.investigation') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-green-700 hover:underline sm:ml-1">Full search</a>
    </div>
    @error('bill')<p id="{{ $fid }}-error" class="mt-1.5 text-sm" style="color:var(--gfs-status-bad)" role="alert">{{ $message }}</p>@enderror
  </form>
@endif
