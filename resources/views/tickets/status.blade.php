@extends('layouts.error')

@section('content')
<div class="w-full max-w-lg mx-auto text-left slide-up-1">

  {{-- Card --}}
  <div class="rounded-2xl overflow-hidden" style="background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.12);box-shadow:0 8px 32px rgba(0,0,0,0.3);">

    {{-- Header --}}
    <div class="px-8 py-6" style="border-bottom:1px solid rgba(255,255,255,0.08);">
      <div class="flex items-center gap-3 mb-1">
        <div class="flex h-9 w-9 items-center justify-center rounded-xl" style="background:rgba(168,195,142,0.15);">
          <svg class="h-5 w-5" style="color:#A8C38E;" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
          </svg>
        </div>
        <h1 class="text-lg font-semibold text-white">Check Ticket Status</h1>
      </div>
      <p class="text-sm" style="color:rgba(255,255,255,0.65);">Enter your ticket number and the email address you used when you submitted it.</p>
    </div>

    {{-- Flash --}}
    @if(session('success'))
      <div class="mx-8 mt-6 rounded-xl px-4 py-3 text-sm" style="background:rgba(168,195,142,0.15);border:1px solid rgba(168,195,142,0.3);color:#A8C38E;">
        {{ session('success') }}
      </div>
    @endif

    {{-- RM-03: too many lookups (429) --}}
    @if(!empty($throttled))
      <div role="alert" class="mx-8 mt-6 rounded-xl px-4 py-3 text-sm" style="background:rgba(184,90,67,0.15);border:1px solid rgba(184,90,67,0.3);color:#EDC2B6;">
        {{ $throttled }}
      </div>
    @endif

    {{-- Lookup Form: the number and the submitter's email (RM-03). The email is posted, never put in the URL. --}}
    <form method="POST" action="{{ route('tickets.statusCheck') }}" class="px-8 pt-6 pb-4 space-y-3">
      @csrf
      @include('tickets._honeypot')
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
          <label for="ticket_number" class="block text-xs font-semibold mb-1.5 uppercase tracking-wide" style="color:rgba(255,255,255,0.65);">Ticket number</label>
          @php
            // After a refused lookup, focus returns to the field to change and the message is tied to it.
            $statusFocus = $errors->has('email') && ! $errors->hasAny(['ticket_number', 'lookup']) ? 'email' : 'ticket_number';
            $statusAttrs = fn ($f) => $errors->any()
              ? 'aria-describedby="status-errors"' . ($errors->hasAny([$f === 'email' ? 'email' : 'ticket_number', 'lookup']) ? ' aria-invalid="true"' : '') . ($statusFocus === $f ? ' autofocus' : '')
              : '';
          @endphp
          <input type="text" id="ticket_number" name="ticket_number" required {!! $statusAttrs('ticket_number') !!}
            value="{{ old('ticket_number', $number) }}"
            placeholder="e.g. TKT-202605-0001"
            class="w-full rounded-xl px-4 py-2.5 text-sm text-white placeholder-white/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-400 font-mono uppercase transition"
            style="background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.15);">
        </div>
        <div>
          <label for="lookup_email" class="block text-xs font-semibold mb-1.5 uppercase tracking-wide" style="color:rgba(255,255,255,0.65);">Email used for the ticket</label>
          <input type="email" id="lookup_email" name="email" required autocomplete="email" {!! $statusAttrs('email') !!}
            value="{{ old('email') }}"
            placeholder="you@example.com"
            class="w-full rounded-xl px-4 py-2.5 text-sm text-white placeholder-white/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-400 transition"
            style="background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.15);">
        </div>
      </div>
      <div class="flex justify-end">
        <button type="submit"
          class="rounded-xl px-5 py-2.5 text-sm font-semibold text-white transition-all hover:-translate-y-0.5"
          style="background:#30553A;" onmouseover="this.style.background='#284A31'" onmouseout="this.style.background='#30553A'">
          Look Up
        </button>
      </div>
      <div id="status-errors">
      @foreach (['ticket_number', 'email', 'lookup'] as $field)
        @error($field)
          <p class="text-xs" role="alert" style="color:#EDC2B6;">{{ $message }}</p>
        @enderror
      @endforeach
      </div>
    </form>

    {{-- Result: only for a ticket this session submitted or looked up with the matching email --}}
    @if($number !== '')
      @if($ticket)
        @php
          $statusColors = [
            'open'        => ['bg' => 'rgba(59,130,246,0.15)', 'border' => 'rgba(59,130,246,0.3)', 'text' => '#93c5fd', 'dot' => '#5089A0'],
            'in_progress' => ['bg' => 'rgba(245,158,11,0.15)', 'border' => 'rgba(245,158,11,0.3)', 'text' => '#fcd34d', 'dot' => '#C4953E'],
            'resolved'    => ['bg' => 'rgba(168,195,142,0.15)',  'border' => 'rgba(168,195,142,0.3)',  'text' => '#A8C38E', 'dot' => '#527C42'],
            'closed'      => ['bg' => 'rgba(107,114,128,0.15)','border' => 'rgba(107,114,128,0.3)','text' => '#d1d5db', 'dot' => '#6b7280'],
          ];
          $sc = $statusColors[$ticket->status] ?? $statusColors['closed'];
        @endphp

        <div class="px-8 pb-8 space-y-4 slide-up-2">

          {{-- Status badge prominent --}}
          <div class="flex items-center gap-3 rounded-xl px-4 py-3"
            style="background:{{ $sc['bg'] }};border:1px solid {{ $sc['border'] }};">
            <span class="inline-block h-2.5 w-2.5 rounded-full flex-shrink-0" style="background:{{ $sc['dot'] }};"></span>
            <span class="text-sm font-semibold" style="color:{{ $sc['text'] }};">
              {{ $statusLabels[$ticket->status] ?? $ticket->status }}
            </span>
            <span class="ml-auto text-xs font-mono" style="color:rgba(255,255,255,0.4);">{{ $ticket->ticket_number }}</span>
          </div>

          {{-- Ticket info table --}}
          <div class="rounded-xl overflow-hidden" style="background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.08);">
            @php
              $rows = [
                ['Subject',    $ticket->subject],
                ['Category',   $categoryLabels[$ticket->category] ?? $ticket->category],
                ['Submitted',  $ticket->created_at->format('d M Y, H:i')],
                ['Last Updated', $ticket->updated_at->format('d M Y, H:i')],
              ];
              if ($ticket->resolved_at)
                $rows[] = ['Resolved At', $ticket->resolved_at->format('d M Y, H:i')];
            @endphp

            @foreach($rows as $i => [$label, $value])
              <div class="flex items-start px-4 py-3 {{ $i < count($rows)-1 ? '' : '' }}"
                style="{{ $i < count($rows)-1 ? 'border-bottom:1px solid rgba(255,255,255,0.06);' : '' }}">
                <span class="w-32 flex-shrink-0 text-xs font-semibold uppercase tracking-wide" style="color:rgba(255,255,255,0.4);">{{ $label }}</span>
                <span class="text-sm" style="color:rgba(255,255,255,0.85);">{{ $value }}</span>
              </div>
            @endforeach
          </div>

          <p class="text-xs" style="color:rgba(255,255,255,0.3);">
            For privacy, ticket descriptions and replies are not shown here. Contact support if you need further assistance.
          </p>

          {{-- K-2: shared computers. The permission to see this ticket also ends by itself after a few minutes. --}}
          <form method="POST" action="{{ route('tickets.forget') }}" class="flex flex-wrap items-center justify-between gap-3 pt-1">
            @csrf
            <input type="hidden" name="number" value="{{ $ticket->ticket_number }}">
            <p class="text-xs flex-1 min-w-[12rem]" style="color:rgba(255,255,255,0.75);">On a shared computer, remove this ticket from the screen when you finish. It is removed automatically after {{ $viewMinutes }} minutes.</p>
            <button type="submit"
              class="min-h-[44px] rounded-xl px-4 py-2 text-xs font-semibold text-white transition hover:bg-white/10 active:bg-white/20 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-400"
              style="border:1px solid rgba(255,255,255,0.35);">
              Forget this ticket on this computer
            </button>
          </form>
        </div>

      @elseif(! $errors->any() && empty($throttled))
        <div class="px-8 pb-8 slide-up-2">
          <p class="text-xs" style="color:rgba(255,255,255,0.65);">To see the status of <span class="font-mono">{{ $number }}</span>, enter the email address used for the ticket and choose Look Up.</p>
        </div>
      @endif
    @endif

    {{-- Footer links --}}
    <div class="px-8 py-4" style="border-top:1px solid rgba(255,255,255,0.06);">
      <div class="flex items-center justify-between">
        <a href="{{ route('login') }}" class="text-xs transition" style="color:rgba(255,255,255,0.35);"
          onmouseover="this.style.color='rgba(255,255,255,0.65)'" onmouseout="this.style.color='rgba(255,255,255,0.35)'">
          &larr; Back to login
        </a>
        <a href="{{ route('tickets.create') }}" class="text-xs transition" style="color:rgba(168,195,142,0.7);"
          onmouseover="this.style.color='#A8C38E'" onmouseout="this.style.color='rgba(168,195,142,0.7)'">
          Submit new ticket &rarr;
        </a>
      </div>
    </div>

  </div>

</div>
@endsection
