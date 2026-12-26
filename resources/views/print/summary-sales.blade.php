@extends('layouts.thermal')

@php
  $m   = fn ($v) => number_format((float) $v, 0, ',', '.');
  $q   = fn ($v) => number_format((float) $v, 0);
  $bill = fn ($r) => $r->invoice_id ? '#' . $r->invoice_id : 'Bill ' . ($r->sales_id ?? $r->id);
@endphp

@push('styles')
<style>
  /* Phase 6E.4 print pass: one step larger, and the greys that failed (#777, #999) are dark ink. */
  .sec   { font-weight: bold; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 1mm; break-after: avoid; page-break-after: avoid; }
  .rows  { width: 100%; border-collapse: collapse; }
  .rows td { font-size: 10.5px; padding: 0.3px 0; vertical-align: top; }
  .rows td.n  { text-align: right; white-space: nowrap; color: #333; width: 15%; }
  .rows td.a  { text-align: right; white-space: nowrap; font-weight: bold; width: 32%; }
  .rows tr.sum td { border-top: 1px solid #000; font-weight: bold; padding-top: 0.8mm; color: #000; }
  .rows tr.sub td { font-size: 10px; color: #333; padding-left: 2mm; }
  .rows tr.grp td { font-weight: bold; padding-top: 1mm; }
  .muted { color: #444; font-size: 10px; }
</style>
@endpush

@section('content')

{{-- ── Summary Totals ───────────────────────────────── --}}
<div class="sec">Summary</div>
<div class="kpi-row"><span>Subtotal</span><span class="kpi-val">{{ $m($summary->subtotal) }}</span></div>
@if($summary->discount > 0)
<div class="kpi-row" style="color:#e11d48"><span>Discount</span><span class="kpi-val">-{{ $m($summary->discount) }}</span></div>
@endif
<div class="kpi-row"><span>Net Sales</span><span class="kpi-val">{{ $m($summary->subtotal - $summary->discount) }}</span></div>
@if($summary->service > 0)
<div class="kpi-row"><span>Service</span><span class="kpi-val">{{ $m($summary->service) }}</span></div>
@endif
@if($summary->tax > 0)
<div class="kpi-row"><span>Tax</span><span class="kpi-val">{{ $m($summary->tax) }}</span></div>
@endif
@if($summary->delivery > 0)
<div class="kpi-row"><span>Delivery</span><span class="kpi-val">{{ $m($summary->delivery) }}</span></div>
@endif
@if($summary->extra > 0)
<div class="kpi-row"><span>Extra Charge</span><span class="kpi-val">{{ $m($summary->extra) }}</span></div>
@endif
@if($summary->rounding != 0)
<div class="kpi-row"><span>Rounding</span><span class="kpi-val">{{ $m($summary->rounding) }}</span></div>
@endif
<div class="kpi-row total"><span>TOTAL</span><span class="kpi-val">Rp {{ $m($summary->total) }}</span></div>
<div class="kpi-row" style="margin-top:1mm"><span class="small" style="color:#555">Transactions</span><span class="small bold">{{ $q($summary->trxCount) }}</span></div>
<div class="kpi-row"><span class="small" style="color:#555">Guests (Pax)</span><span class="small bold">{{ $q($summary->pax) }}</span></div>

@if($startEnd->first)
<table class="rows" style="margin-top:1mm">
  <tr class="sub"><td>First #{{ $startEnd->first->invoice_id }} · {{ $startEnd->first->closedTime }}</td><td class="a" style="font-weight:normal">{{ $m($startEnd->first->total) }}</td></tr>
  <tr class="sub"><td>Last #{{ $startEnd->last->invoice_id }} · {{ $startEnd->last->closedTime }}</td><td class="a" style="font-weight:normal">{{ $m($startEnd->last->total) }}</td></tr>
</table>
@endif

<hr class="t-divider">

{{-- ── Sales Type ───────────────────────────────────── --}}
<div class="sec">Sales Type</div>
<table class="rows">
  @forelse($salesTypes as $t)
    <tr><td>{{ $t->type }}</td><td class="n">{{ $q($t->qty) }}×</td><td class="a">{{ $m($t->total) }}</td></tr>
    <tr class="sub"><td colspan="3">{{ $q($t->pax) }} pax · {{ number_format($t->percent, 1) }}%</td></tr>
  @empty
    <tr><td class="muted">No data.</td></tr>
  @endforelse
</table>

@if($shifts->count() > 1)
<hr class="t-divider">
<div class="sec">Shift</div>
<table class="rows">
  @foreach($shifts as $sh)
    <tr><td>{{ $sh->label }}</td><td class="n">{{ $q($sh->qty) }}×</td><td class="a">{{ $m($sh->total) }}</td></tr>
  @endforeach
</table>
@endif

<hr class="t-divider">

{{-- ── Payment ──────────────────────────────────────── --}}
<div class="sec">Payment</div>
<table class="rows">
  @forelse($payments as $pmt)
    <tr><td>{{ $pmt->name ?: 'Unknown' }}</td><td class="n">{{ $q($pmt->qty) }}×</td><td class="a">{{ $m($pmt->amount) }}</td></tr>
  @empty
    <tr><td class="muted">No payment data.</td></tr>
  @endforelse
  @if($payments->isNotEmpty())
    <tr class="sum"><td>Total</td><td class="n">{{ $q($payments->sum('qty')) }}×</td><td class="a">{{ $m($payments->sum('amount')) }}</td></tr>
  @endif
</table>

@if($cashiers->isNotEmpty())
<hr class="t-divider">
<div class="sec">Cashier</div>
<table class="rows">
  @foreach($cashiers->groupBy('employee') as $emp => $lines)
    <tr class="grp"><td>{{ $emp }}</td><td class="n">{{ $q($lines->sum('qty')) }}×</td><td class="a">{{ $m($lines->sum('amount')) }}</td></tr>
    @foreach($lines as $ln)
      <tr class="sub"><td>{{ $ln->name }}</td><td class="n">{{ $q($ln->qty) }}×</td><td class="a" style="font-weight:normal">{{ $m($ln->amount) }}</td></tr>
    @endforeach
  @endforeach
</table>
@endif

@if($voidPayments->isNotEmpty())
<hr class="t-divider">
<div class="sec">Void Payment</div>
<table class="rows">
  @foreach($voidPayments as $vp)
    <tr><td>{{ $vp->description }} <span class="muted">{{ $bill($vp) }}</span></td><td class="a">{{ $m($vp->amount) }}</td></tr>
    @if($vp->voidEmployee)<tr class="sub"><td colspan="2">by {{ $vp->voidEmployee }}</td></tr>@endif
  @endforeach
</table>
@endif

{{-- ── Account receivable ───────────────────────────── --}}
@if($arCharges->isNotEmpty())
<hr class="t-divider">
<div class="sec">AR Charges</div>
<table class="rows">
  @foreach($arCharges as $ac)
    <tr><td>{{ $bill($ac) }} <span class="muted">{{ $ac->tableName }}</span>
      @if($ac->customer || $ac->remark)<div class="muted">{{ collect([$ac->customer, $ac->remark])->filter()->implode(' · ') }}</div>@endif</td>
      <td class="a">{{ $m($ac->amount) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total ({{ $arCharges->count() }})</td><td class="a">{{ $m($arCharges->sum('amount')) }}</td></tr>
</table>
@endif

@if($arPaymentDetails->isNotEmpty())
<hr class="t-divider">
<div class="sec">AR Payment</div>
<table class="rows">
  @foreach($arPaymentDetails as $ap)
    <tr><td>{{ $bill($ap) }} <span class="muted">{{ $ap->description }}</span>
      @if($ap->customer || $ap->remark)<div class="muted">{{ collect([$ap->customer, $ap->remark])->filter()->implode(' · ') }}</div>@endif</td>
      <td class="a">{{ $m($ap->amount) }}</td></tr>
  @endforeach
  @foreach($arPayments as $ar)
    <tr class="sub"><td>{{ $ar->description }} ({{ $q($ar->qty) }})</td><td class="a">{{ $m($ar->amount) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total</td><td class="a">{{ $m($arPaymentDetails->sum('amount')) }}</td></tr>
</table>
@endif

<hr class="t-divider">
<div class="sec">Outstanding AR <span class="muted" style="text-transform:none">(as of {{ $asOf }})</span></div>
<table class="rows">
  @forelse($outstandingAr as $oa)
    <tr><td>{{ $bill($oa) }} <span class="muted">{{ \Carbon\Carbon::parse($oa->date)->format('d/m/y') }} · {{ $oa->ageDays }}d</span>
      @if($oa->customer || $oa->remark)<div class="muted">{{ collect([$oa->customer, $oa->remark])->filter()->implode(' · ') }}</div>@endif</td>
      <td class="a">{{ $m($oa->balance) }}</td></tr>
  @empty
    <tr><td class="muted">All AR settled</td><td class="a">0</td></tr>
  @endforelse
  @if($outstandingAr->isNotEmpty())
    <tr class="sum"><td>Total ({{ $outstandingAr->count() }})</td><td class="a">{{ $m($outstandingAr->sum('balance')) }}</td></tr>
  @endif
</table>

<hr class="t-divider">

{{-- ── Department / Category ───────────────────────── --}}
@foreach([['Department', $department, 'department'], ['Category', $category, 'category']] as [$secTitle, $secRows, $secKey])
<div class="sec">{{ $secTitle }}</div>
<table class="rows">
  @forelse($secRows as $row)
    <tr><td>{{ $row->{$secKey} ?: 'N/A' }}</td><td class="n">{{ $q($row->qty) }}</td><td class="a">{{ $m($row->price) }}</td></tr>
    <tr class="sub"><td colspan="3">{{ number_format($row->percent, 1) }}% of revenue</td></tr>
  @empty
    <tr><td class="muted">No data.</td></tr>
  @endforelse
  @if($secRows->isNotEmpty())
    <tr class="sum"><td>Total</td><td class="n">{{ $q($secRows->sum('qty')) }}</td><td class="a">{{ $m($secRows->sum('price')) }}</td></tr>
  @endif
</table>
<hr class="t-divider">
@endforeach

{{-- ── Section Revenue ──────────────────────────────── --}}
@if($sectionRevenue->isNotEmpty())
<div class="sec">Section</div>
<table class="rows">
  @foreach($sectionRevenue as $sr)
    <tr><td>{{ $sr->section }}</td><td class="n">{{ $q($sr->qty) }}×</td><td class="a">{{ $m($sr->total) }}</td></tr>
    <tr class="sub"><td colspan="3">{{ $q($sr->pax) }} pax · {{ number_format($sr->percent, 1) }}%</td></tr>
  @endforeach
</table>
<hr class="t-divider">
@endif

{{-- ── Discount ─────────────────────────────────────── --}}
@if($discounts->isNotEmpty())
<div class="sec">Discount</div>
<table class="rows">
  @foreach($discounts as $d)
    <tr><td>{{ $d->description }}</td><td class="n">{{ $q($d->qty) }}×</td><td class="a">{{ $m($d->amount) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total</td><td class="n">{{ $q($discounts->sum('qty')) }}×</td><td class="a">{{ $m($discounts->sum('amount')) }}</td></tr>
</table>
@if($discountDepartments->isNotEmpty())
<div class="small bold" style="margin-top:1.5mm">By Department</div>
<table class="rows">
  @foreach($discountDepartments as $dd)
    <tr><td>{{ $dd->department }}</td><td class="n">{{ $q($dd->qty) }}</td><td class="a">{{ $m($dd->amount) }}</td></tr>
  @endforeach
</table>
@endif
<hr class="t-divider">
@endif

{{-- ── Void ─────────────────────────────────────────── --}}
@if($voids->isNotEmpty())
<div class="sec">Void Items</div>
<table class="rows">
  @foreach($voids as $v)
    <tr><td>{{ $v->description }}</td><td class="n">{{ $q($v->qty) }}</td><td class="a">{{ $m($v->price) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total</td><td class="n">{{ $q($voids->sum('qty')) }}</td><td class="a">{{ $m($voids->sum('price')) }}</td></tr>
</table>
<hr class="t-divider">
@endif

@if($voidChecks->isNotEmpty())
<div class="sec">Void Check</div>
<table class="rows">
  @foreach($voidChecks as $vc)
    <tr><td>{{ $bill($vc) }} {{ $vc->tableName }}</td><td class="a">{{ $m($vc->total) }}</td></tr>
    @if($vc->voidReason)<tr class="sub"><td colspan="2">{{ $vc->voidReason }}</td></tr>@endif
  @endforeach
  <tr class="sum"><td>Total ({{ $voidChecks->count() }})</td><td class="a">{{ $m($voidChecks->sum('total')) }}</td></tr>
</table>
<hr class="t-divider">
@endif

{{-- ── No Sales ─────────────────────────────────────── --}}
@if($noSales->isNotEmpty())
<div class="sec">No Sales</div>
<table class="rows">
  @foreach($noSales as $ns)
    @php $nsCost = $noSalesCost->firstWhere('name', $ns->name); @endphp
    <tr><td>{{ $ns->name }}</td><td class="n">{{ $q($ns->qty) }}×</td><td class="a">{{ $m($ns->amount) }}</td></tr>
    @if($nsCost)<tr class="sub"><td colspan="3">Cost {{ $m($nsCost->cost) }}</td></tr>@endif
  @endforeach
  <tr class="sum"><td>Total</td><td class="n">{{ $q($noSales->sum('qty')) }}×</td><td class="a">{{ $m($noSales->sum('amount')) }}</td></tr>
</table>
<hr class="t-divider">
@endif

{{-- ── Profit & Loss ────────────────────────────────── --}}
<div class="sec">Profit &amp; Loss</div>
<div class="kpi-row"><span>Net Sales</span><span class="kpi-val">{{ $m($profit->netSales) }}</span></div>
<div class="kpi-row"><span>Total Cost</span><span class="kpi-val">{{ $m($profit->totalCost) }}</span></div>
<div class="kpi-row" style="{{ $profit->costPercent > 45 ? 'color:#e11d48' : 'color:#15803d' }}">
  <span>Cost %</span><span class="kpi-val bold">{{ number_format($profit->costPercent, 1) }}%</span>
</div>
<div class="kpi-row total" style="{{ $profit->profit < 0 ? 'color:#e11d48' : '' }}">
  <span>Profit</span><span class="kpi-val">{{ $m($profit->profit) }}</span>
</div>

<hr class="t-divider">

{{-- ── Visitor Statistic ────────────────────────────── --}}
<div class="sec">Statistic</div>
<div class="kpi-row"><span>Guests</span><span class="kpi-val">{{ $q($stats->guest) }}</span></div>
<div class="kpi-row"><span>Avg / Guest</span><span class="kpi-val">{{ $m($stats->avgGuest) }}</span></div>
<div class="kpi-row"><span>Transactions</span><span class="kpi-val">{{ $q($stats->trans) }}</span></div>
<div class="kpi-row"><span>Avg / Transaction</span><span class="kpi-val">{{ $m($stats->avgTrans) }}</span></div>

{{-- ── Open bills ───────────────────────────────────── --}}
@if($outstanding->isNotEmpty())
<hr class="t-divider">
<div class="sec">Outstanding (Open Bills)</div>
<table class="rows">
  @foreach($outstanding as $o)
    <tr><td>{{ $bill($o) }} {{ $o->tableName }}</td><td class="n">{{ $o->type }}</td><td class="a">{{ $m($o->total) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total ({{ $outstanding->count() }})</td><td class="n"></td><td class="a">{{ $m($outstanding->sum('total')) }}</td></tr>
</table>
@endif

@if($downPayments->isNotEmpty())
<hr class="t-divider">
<div class="sec">Down Payment</div>
<table class="rows">
  @foreach($downPayments as $dp)
    <tr><td>{{ $dp->description }} <span class="muted">{{ $dp->tableName ?: $bill($dp) }}</span></td><td class="a">{{ $m($dp->amount) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total</td><td class="a">{{ $m($downPayments->sum('amount')) }}</td></tr>
</table>
@endif

{{-- ── Month to Date ────────────────────────────────── --}}
@if($monthToDate->isNotEmpty())
<hr class="t-divider">
<div class="sec">Month to Date <span class="muted" style="text-transform:none">({{ $mtdLabel }})</span></div>
<table class="rows">
  @foreach($monthToDate as $md)
    <tr><td>{{ \Carbon\Carbon::parse($md->day)->format('d/m') }}</td><td class="n">{{ $q($md->qty) }}×</td><td class="a">{{ $m($md->total) }}</td></tr>
  @endforeach
  <tr class="sum"><td>Total</td><td class="n">{{ $q($monthToDate->sum('qty')) }}×</td><td class="a">{{ $m($monthToDate->sum('total')) }}</td></tr>
</table>
@endif

{{-- ── Item per Category (only with ?items=1) ─────────── --}}
@if($withItems && $itemsPerCategory->isNotEmpty())
<hr class="t-divider">
<div class="sec">Item per Category</div>
<table class="rows">
  @foreach($itemsPerCategory as $ic)
    <tr class="grp"><td>{{ $ic->category }}</td><td class="n">{{ $q($ic->qty) }}</td><td class="a">{{ $m($ic->price) }}</td></tr>
    @foreach($ic->items as $it)
      <tr class="sub"><td>{{ $it->description }}</td><td class="n">{{ $q($it->qty) }}</td><td class="a" style="font-weight:normal">{{ $m($it->price) }}</td></tr>
    @endforeach
  @endforeach
</table>
@endif

@endsection
