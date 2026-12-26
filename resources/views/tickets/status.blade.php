@extends('layouts.error')

{{--
  Public ticket status lookup. Phase 6E.4 (RM-17): portal tokens and components on the light public frame. The lookup
  (number plus the submitter's email, posted), the result rules, the privacy note and "Forget this ticket" are unchanged.
--}}
@php
  $field = 'block min-h-11 w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base sm:text-sm transition focus:border-green-400';
  $label = 'mb-1.5 block text-xs font-semibold uppercase tracking-wider';
@endphp

@section('content')
<div class="slide-up-1 mx-auto w-full max-w-lg text-left">

  <div class="gfs-card overflow-hidden">

    <div class="flex items-start gap-3 border-b px-5 py-5 sm:px-8" style="border-color:var(--card-border); background:var(--content-bg)">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-green-600" aria-hidden="true">
        <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
          <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
        </svg>
      </div>
      <div class="min-w-0">
        <h1 class="text-xl font-semibold sm:text-2xl" style="color:var(--text-primary)">Check Ticket Status</h1>
        <p class="mt-1 text-sm" style="color:var(--text-secondary)">Enter your ticket number and the email address you used when you submitted it.</p>
      </div>
    </div>

    @if(session('success'))
      <div class="mx-5 mt-5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 sm:mx-8" role="status">
        {{ session('success') }}
      </div>
    @endif

    {{-- RM-03: too many lookups (429) --}}
    @if(!empty($throttled))
      <div role="alert" class="mx-5 mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 sm:mx-8">
        {{ $throttled }}
      </div>
    @endif

    {{-- Lookup Form: the number and the submitter's email (RM-03). The email is posted, never put in the URL. --}}
    <form method="POST" action="{{ route('tickets.statusCheck') }}" class="space-y-4 px-5 pb-4 pt-6 sm:px-8">
      @csrf
      @include('tickets._honeypot')
      @php
        // After a refused lookup, focus returns to the field to change and the message is tied to it.
        $statusFocus = $errors->has('email') && ! $errors->hasAny(['ticket_number', 'lookup']) ? 'email' : 'ticket_number';
        $statusAttrs = fn ($f) => $errors->any()
          ? 'aria-describedby="status-errors"' . ($errors->hasAny([$f === 'email' ? 'email' : 'ticket_number', 'lookup']) ? ' aria-invalid="true"' : '') . ($statusFocus === $f ? ' autofocus' : '')
          : '';
      @endphp
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <label for="ticket_number" class="{{ $label }}" style="color:var(--text-muted)">Ticket number</label>
          <input type="text" id="ticket_number" name="ticket_number" required {!! $statusAttrs('ticket_number') !!}
            value="{{ old('ticket_number', $number) }}"
            placeholder="TKT-202605-0001" autocapitalize="characters" spellcheck="false"
            class="{{ $field }} font-mono uppercase">
        </div>
        <div>
          <label for="lookup_email" class="{{ $label }}" style="color:var(--text-muted)">Email used for the ticket</label>
          <input type="email" id="lookup_email" name="email" required autocomplete="email" {!! $statusAttrs('email') !!}
            value="{{ old('email') }}"
            placeholder="email@example.com"
            class="{{ $field }}">
        </div>
      </div>
      <div id="status-errors" class="space-y-1">
      @foreach (['ticket_number', 'email', 'lookup'] as $field_)
        @error($field_)
          <p class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p>
        @enderror
      @endforeach
      </div>
      <div class="flex justify-end">
        <button type="submit"
          class="inline-flex min-h-11 items-center justify-center rounded-xl bg-green-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-green-700">
          Look up ticket
        </button>
      </div>
    </form>

    {{-- Result: only for a ticket this session submitted or looked up with the matching email --}}
    @if($number !== '')
      @if($ticket)
        @php
          // Text label first; the colour and the shape only repeat it.
          $statusStyles = [
            'open'        => 'border-blue-200 bg-blue-50 text-blue-700',
            'in_progress' => 'border-amber-200 bg-amber-50 text-amber-800',
            'resolved'    => 'border-green-200 bg-green-50 text-green-700',
            'closed'      => 'border-gray-300 bg-gray-100 text-gray-700',
          ];
          $sc = $statusStyles[$ticket->status] ?? $statusStyles['closed'];
        @endphp

        <div class="slide-up-2 space-y-4 px-5 pb-6 sm:px-8">

          <div class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-4 py-3 {{ $sc }}">
            <span class="text-xs font-semibold uppercase tracking-wider">Status</span>
            <span class="text-base font-semibold">{{ $statusLabels[$ticket->status] ?? $ticket->status }}</span>
            <span class="ml-auto font-mono text-sm" style="color:var(--text-secondary)">{{ $ticket->ticket_number }}</span>
          </div>

          @php
            $rows = [
              ['Subject',      $ticket->subject],
              ['Category',     $categoryLabels[$ticket->category] ?? $ticket->category],
              ['Submitted',    $ticket->created_at->format('d M Y, H:i')],
              ['Last updated', $ticket->updated_at->format('d M Y, H:i')],
            ];
            if ($ticket->resolved_at)
              $rows[] = ['Resolved', $ticket->resolved_at->format('d M Y, H:i')];
          @endphp
          <dl class="divide-y overflow-hidden rounded-xl border bg-white" style="border-color:var(--card-border)">
            @foreach($rows as [$rowLabel, $value])
              <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:items-baseline sm:gap-4">
                <dt class="shrink-0 text-xs font-semibold uppercase tracking-wider sm:w-32" style="color:var(--text-muted)">{{ $rowLabel }}</dt>
                <dd class="min-w-0 break-words text-sm" style="color:var(--text-primary)">{{ $value }}</dd>
              </div>
            @endforeach
          </dl>

          <p class="text-sm" style="color:var(--text-secondary)">
            For privacy, ticket descriptions and replies are not shown here. Contact support if you need further assistance.
          </p>

          {{-- K-2: shared computers. The permission to see this ticket also ends by itself after a few minutes. --}}
          <form method="POST" action="{{ route('tickets.forget') }}" class="flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
            @csrf
            <input type="hidden" name="number" value="{{ $ticket->ticket_number }}">
            <p class="min-w-0 flex-1 text-sm" style="color:var(--text-secondary)">On a shared computer, remove this ticket from the screen when you finish. It is removed automatically after {{ $viewMinutes }} minutes.</p>
            <button type="submit"
              class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-semibold transition hover:bg-gray-50"
              style="color:var(--text-primary)">
              Forget this ticket on this computer
            </button>
          </form>
        </div>

      @elseif(! $errors->any() && empty($throttled))
        <div class="slide-up-2 px-5 pb-6 sm:px-8">
          <p class="text-sm" style="color:var(--text-secondary)">To see the status of <span class="font-mono">{{ $number }}</span>, enter the email address used for the ticket and choose Look up ticket.</p>
        </div>
      @endif
    @endif

    <div class="flex flex-col gap-1 border-t px-5 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-8" style="border-color:var(--card-border)">
      <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center text-sm hover:underline" style="color:var(--text-secondary)">Back to sign-in</a>
      <a href="{{ route('tickets.create') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-green-700 hover:underline">Submit a new ticket</a>
    </div>

  </div>

</div>
@endsection
