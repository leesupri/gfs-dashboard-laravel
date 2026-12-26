@extends('layouts.error')

{{--
  Public support-ticket form. Phase 6E.4 (RM-17): portal tokens and components on the light public frame. The fields,
  their names and ids, the honeypot, the submission key and the error handling are unchanged.
--}}
@php
  $field = 'block min-h-11 w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base sm:text-sm transition focus:border-green-400';
  $label = 'mb-1.5 block text-xs font-semibold uppercase tracking-wider';
@endphp

@section('content')
<div class="slide-up-1 mx-auto w-full max-w-xl text-left">

  <div class="gfs-card overflow-hidden">

    <div class="flex items-start gap-3 border-b px-5 py-5 sm:px-8" style="border-color:var(--card-border); background:var(--content-bg)">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-green-600" aria-hidden="true">
        <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"/>
        </svg>
      </div>
      <div class="min-w-0">
        <h1 class="text-xl font-semibold sm:text-2xl" style="color:var(--text-primary)">Submit a Support Ticket</h1>
        <p class="mt-1 text-sm" style="color:var(--text-secondary)">Describe the problem. The confirmation and any replies are sent to the email address you give.</p>
      </div>
    </div>

    @if(session('success'))
      <div class="mx-5 mt-5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 sm:mx-8" role="status">
        {{ session('success') }}
      </div>
    @endif

    {{-- RM-03: too many submissions (429) --}}
    @if(!empty($throttled))
      <div role="alert" class="mx-5 mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 sm:mx-8">
        <p class="font-semibold">Ticket not submitted yet</p>
        <p class="mt-1">{{ $throttled }} Your text is still in the form below.</p>
      </div>
    @endif

    {{-- Validation errors: announced, and focus goes to the first field that needs a change. --}}
    @php
      $ticketFields = ['submitter_name', 'submitter_email', 'subject', 'category', 'priority', 'description'];
      $firstInvalid = collect($ticketFields)->first(fn ($f) => $errors->has($f));
      $fieldState = fn ($f) => $errors->has($f)
        ? 'aria-invalid="true" aria-describedby="ticket-errors"' . ($f === $firstInvalid ? ' autofocus' : '')
        : '';
      $invalid = fn ($f) => $errors->has($f) ? ' border-red-300' : '';
    @endphp
    @if($errors->any())
      <div id="ticket-errors" role="alert" class="mx-5 mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 sm:mx-8">
        <p class="font-semibold">Please check the fields below</p>
        <ul class="mt-1 list-disc space-y-1 pl-5">
          @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
          @endforeach
        </ul>
      </div>
    @endif

    <form method="POST" action="{{ route('tickets.store') }}" class="space-y-5 px-5 py-6 sm:px-8">
      @csrf
      @include('tickets._honeypot')
      {{-- K-1: one ticket per form, however many times it is sent (App\Services\Tickets\SubmissionGuard). --}}
      @php($submissionKey = (string) old(\App\Services\Tickets\SubmissionGuard::FIELD, ''))
      <input type="hidden" name="{{ \App\Services\Tickets\SubmissionGuard::FIELD }}" value="{{ \Illuminate\Support\Str::isUuid($submissionKey) ? $submissionKey : \Illuminate\Support\Str::uuid() }}">

      <p class="text-xs" style="color:var(--text-muted)">Every field is required.</p>

      <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
        <div>
          <label for="ticket-submitter_name" class="{{ $label }}" style="color:var(--text-muted)">Your name</label>
          <input id="ticket-submitter_name" type="text" name="submitter_name" {!! $fieldState('submitter_name') !!} value="{{ old('submitter_name') }}" required
            autocomplete="name" placeholder="Full name" class="{{ $field }}{{ $invalid('submitter_name') }}">
        </div>
        <div>
          <label for="ticket-submitter_email" class="{{ $label }}" style="color:var(--text-muted)">Email</label>
          <input id="ticket-submitter_email" type="email" name="submitter_email" {!! $fieldState('submitter_email') !!} value="{{ old('submitter_email') }}" required
            autocomplete="email" placeholder="email@example.com" class="{{ $field }}{{ $invalid('submitter_email') }}">
        </div>
      </div>

      <div>
        <label for="ticket-subject" class="{{ $label }}" style="color:var(--text-muted)">Subject</label>
        <input id="ticket-subject" type="text" name="subject" {!! $fieldState('subject') !!} value="{{ old('subject') }}" required
          placeholder="One line about the problem" class="{{ $field }}{{ $invalid('subject') }}">
      </div>

      <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
        <div>
          <label for="ticket-category" class="{{ $label }}" style="color:var(--text-muted)">Category</label>
          <select id="ticket-category" name="category" {!! $fieldState('category') !!} required class="{{ $field }}{{ $invalid('category') }}">
            @foreach($categories as $value => $label_)
              <option value="{{ $value }}" {{ old('category') === $value ? 'selected' : '' }}>{{ $label_ }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="ticket-priority" class="{{ $label }}" style="color:var(--text-muted)">Priority</label>
          <select id="ticket-priority" name="priority" {!! $fieldState('priority') !!} required class="{{ $field }}{{ $invalid('priority') }}">
            @foreach($priorities as $value => $label_)
              <option value="{{ $value }}" {{ old('priority', 'medium') === $value ? 'selected' : '' }}>{{ $label_ }}</option>
            @endforeach
          </select>
        </div>
      </div>

      <div>
        <label for="ticket-description" class="{{ $label }}" style="color:var(--text-muted)">Description</label>
        <textarea id="ticket-description" name="description" {!! $fieldState('description') !!} rows="5" required
          placeholder="What happened, where, and what you expected"
          class="{{ $field }} resize-y{{ $invalid('description') }}">{{ old('description') }}</textarea>
      </div>

      <div class="flex flex-col-reverse gap-3 border-t pt-5 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
        <a href="{{ route('tickets.status') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-green-700 hover:underline">
          Check the status of a ticket
        </a>
        <button type="submit"
          class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-green-600 px-6 py-2.5 text-sm font-semibold text-white transition hover:bg-green-700">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/>
          </svg>
          Submit ticket
        </button>
      </div>
    </form>

  </div>

  <p class="mt-5 text-center">
    <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center text-sm hover:underline" style="color:var(--text-secondary)">Back to sign-in</a>
  </p>

</div>
@endsection
