@php
  use App\Helpers\PublicUrl;
  use App\Models\MenuCostAlert;
  use App\Services\MenuCost\MenuCostAlertService as Svc;
  use App\Services\MenuCost\MenuCostEvaluator as Ev;

  $n   = fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d, ',', '.');
  $p   = fn ($v, $d = 1) => $v === null ? '—' : number_format((float) $v, $d, ',', '.') . '%';
  $rp  = fn ($v) => Svc::rupiah($v === null ? null : (float) $v);
  $tz  = config('app.timezone');
  $sum = $alert->summary ?? [];
  $sev = $alert->severity;
  $withSales = $alert->period_from !== null;
  $single = $items->count() === 1;
  $title = match ($alert->type) {
      'digest'    => 'Menu Cost Digest',
      'detection' => 'Menu Cost Change Alert',
      default     => 'Menu Cost Alert',
  };

  // Brand: forest green on cream (resources/css/theme.css). Text pairs are at least 5:1 (WCAG AA).
  $c = [
      'page' => '#EFF1E8', 'card' => '#FFFDF7', 'panel' => '#F6F4EA', 'line' => '#E3E1D5', 'head' => '#30553A',
      'text' => '#27352A', 'muted' => '#5B6657', 'kicker' => '#CFE0BE', 'headSub' => '#DCE6D3', 'loss' => '#B42318',
  ];
  // Severity: [CSS class suffix, text colour, badge background]
  $sevStyle = [
      'critical'   => ['critical', '#A3291B', '#F9E0DA'],
      'high'       => ['high', '#A4480F', '#FBE7D5'],
      'warning'    => ['warning', '#7F5A0C', '#F5EACB'],
      'data_issue' => ['data', '#4D5A4F', '#E8EBE3'],
      'ok'         => ['ok', '#2F6B3C', '#DFEEDD'],
  ];
  $sv = fn ($s) => $sevStyle[$s] ?? $sevStyle['data_issue'];

  $kpis = [
      ['Items', $n($sum['items'] ?? $alert->item_count), null],
      ['Critical', $n($sum['critical'] ?? 0), ($sum['critical'] ?? 0) > 0 ? 'critical' : null],
      ['High cost', $n($sum['high'] ?? 0), ($sum['high'] ?? 0) > 0 ? 'high' : null],
      ['Warning', $n($sum['warning'] ?? 0), null],
      ['Data issues', $n($sum['data_issue'] ?? 0), null],
      ['Avg cost %', $p($sum['avg_cost_pct'] ?? null), null],
  ];

  // Everything an item shows, in one place, for the single-item card and the batch table alike.
  $view = function ($i) use ($n, $p, $rp, $tz, $alert, $sv, $withSales) {
      $complete = (bool) $i->complete;
      $cost = $i->cost === null ? null : (float) $i->cost;
      $change = $i->previous['cost_change_pct'] ?? null;
      $costNote = match (true) {
          $complete                                => 'Verified recipe cost',
          $i->cost_source === 'recipe_incomplete'  => ((float) $cost > 0 ? 'Recipe incomplete: partial cost, a lower bound' : 'Recipe incomplete: not verified'),
          $i->cost_source === 'unknown'            => 'No cost data: not verified',
          default                                  => Svc::costSourceShort($i->cost_source) . ': no recipe, not verified',
      };
      $evidence = $complete ? [] : Ev::evidence(['ingredients' => $i->ingredients, 'reasons' => $i->reasons]);

      return [
          'name'      => $i->item_name,
          'code'      => $i->item_code,
          'category'  => $i->category ?: 'No category',
          'sev'       => $sv($i->severity),
          'sevLabel'  => MenuCostAlert::SEVERITIES[$i->severity] ?? $i->severity,
          'threshold' => 'Alert ' . Svc::thresholdLabel($i->thresholds),
          'context'   => collect([$i->class ? Svc::classLabel($i->class) : null, $withSales ? 'Qty sold ' . $n($i->qty, 0) : null])->filter()->implode(' · '),
          'price'     => $rp($i->price),
          'priceSrc'  => Svc::priceSourceLabel((string) $i->price_source),
          'fallback'  => $i->price_source === 'price1_fallback',
          'cost'      => Svc::costRupiah($cost, $complete),
          'costSrc'   => Svc::costSourceShort($i->cost_source),
          'costNote'  => $costNote,
          'complete'  => $complete,
          'change'    => $change === null ? null : [
              'text' => ($change > 0 ? '+' : '') . $p($change) . ' vs ' . \Carbon\Carbon::parse($i->previous['previous']['calculated_at'])->timezone($tz)->format('d M'),
              'up'   => $change > 0,
          ],
          'pct'       => $complete ? $p($i->cost_pct) : null,
          'margin'    => $complete ? $rp($i->margin) : null,
          'loss'      => $complete && $i->margin !== null && (float) $i->margin < 0,
          'why'       => collect($i->reasons)->reject(fn ($r) => $r === 'negative_margin')->map(fn ($r) => Ev::reasonLabel($r))->values()->all(),
          'drivers'   => collect($i->previous['ingredients'] ?? [])->take(3)->map(fn ($d) => $d['name'] . ' ' . ($d['delta'] > 0 ? '+' : '') . $rp($d['delta']))->implode(', '),
          'evidenceHead' => 'Full cost cannot be verified' . ((float) $cost <= 0 ? '' : ($i->cost_source === 'recipe_incomplete'
              ? ' (partial cost ' . Svc::costRupiah($cost, true) . ' is a lower bound)'
              : ' (' . Svc::costRupiah($cost, true) . ' is a reference cost, not a recipe cost)')),
          'evidence'  => array_map(fn ($e) => Ev::evidenceText($e, $i->item_name), array_slice($evidence, 0, 4)),
          'moreEvidence' => max(0, count($evidence) - 4),
      ];
  };

  $alertUrl = PublicUrl::route('reports.menuCostAlerts.show', $alert);
  $engineeringUrl = PublicUrl::route('reports.itemEngineering');
  $label = 'margin:0 0 8px;font-size:11px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;color:' . $c['muted'] . ';';
  $th = 'padding:8px 0 8px 6px;font-size:10px;font-weight:bold;letter-spacing:.3px;text-transform:uppercase;color:' . $c['muted'] . ';border-bottom:2px solid ' . $c['line'] . ';';
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="color-scheme" content="light dark">
  <meta name="supported-color-schemes" content="light dark">
  <title>{{ $alert->subject }}</title>
  <!--[if mso]><style>table,td,th,div,p,a,span{font-family:Arial,sans-serif !important;}</style><![endif]-->
  {{-- Progressive enhancement only: without these rules the layout is still fluid and wraps. --}}
  <style>
    :root { color-scheme: light dark; supported-color-schemes: light dark; }
    @media only screen and (max-width:480px) {
      .px { padding-left:12px !important; padding-right:12px !important; }
      .outer { padding:8px 0 !important; }
      .lbl { width:42% !important; }
      .num { font-size:11px !important; padding-left:4px !important; }
      .metric { font-size:17px !important; }
    }
    @media (prefers-color-scheme: dark) {
      .d-page { background-color:#0F1511 !important; }
      .d-card { background-color:#172019 !important; border-color:#314034 !important; }
      .d-panel { background-color:#1F2A22 !important; border-color:#314034 !important; }
      .d-head { background-color:#1E3A27 !important; }
      .d-line { border-color:#314034 !important; }
      .d-text { color:#E6ECE2 !important; }
      .d-muted { color:#A7B3A3 !important; }
      .d-link { color:#93D0A0 !important; }
      .s-critical { color:#F19A8A !important; } .b-critical { background-color:#3B1E1A !important; }
      .s-high { color:#F2B07A !important; } .b-high { background-color:#3A2716 !important; }
      .s-warning { color:#E6C873 !important; } .b-warning { background-color:#352C14 !important; }
      .s-data { color:#B9C3B5 !important; } .b-data { background-color:#2A332B !important; }
      .s-ok { color:#93D0A0 !important; } .b-ok { background-color:#1D3324 !important; }
      .s-loss { color:#FF8A7A !important; }
    }
    [data-ogsc] .d-text { color:#E6ECE2 !important; }
    [data-ogsc] .d-muted { color:#A7B3A3 !important; }
    [data-ogsc] .s-loss { color:#FF8A7A !important; }
  </style>
</head>
<body class="d-page" style="margin:0;padding:0;background-color:{{ $c['page'] }};font-family:Arial,Helvetica,sans-serif;color:{{ $c['text'] }};">
<table role="presentation" class="d-page" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['page'] }}" style="background-color:{{ $c['page'] }};">
  <tr>
    <td class="outer" align="center" style="padding:20px 4px;">
      <!--[if mso]><table role="presentation" width="720" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
      <table role="presentation" class="d-card" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['card'] }}" style="max-width:720px;background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};table-layout:fixed;">

        {{-- Header --}}
        <tr>
          <td class="px d-head" bgcolor="{{ $c['head'] }}" style="background-color:{{ $c['head'] }};padding:22px 20px;">
            <p style="margin:0;font-size:11px;letter-spacing:1px;text-transform:uppercase;color:{{ $c['kicker'] }};">Gundaling Farmstead · {{ config('brand.name') }}</p>
            <h1 style="margin:6px 0 0;font-size:20px;line-height:26px;color:#FFFDF7;font-weight:bold;">{{ $title }}</h1>
            <p style="margin:4px 0 0;font-size:12px;color:{{ $c['headSub'] }};">Reference <strong style="color:#FFFDF7;">{{ $alert->reference }}</strong></p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:12px;">
              <tr>
                <td class="b-{{ $sv($sev)[0] }}" bgcolor="{{ $sv($sev)[2] }}" style="background-color:{{ $sv($sev)[2] }};padding:5px 12px;font-size:12px;font-weight:bold;color:{{ $sv($sev)[1] }};">
                  <span class="s-{{ $sv($sev)[0] }}" style="color:{{ $sv($sev)[1] }};">Severity: {{ MenuCostAlert::SEVERITIES[$sev] ?? $sev }}</span>
                </td>
              </tr>
            </table>
          </td>
        </tr>

        {{-- Alert details --}}
        <tr>
          <td class="px" style="padding:20px 20px 6px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:13px;table-layout:fixed;">
              @foreach ([
                  ['Created', $alert->created_at->timezone($tz)->format('d M Y, H:i') . ' WIB'],
                  ['Sender', $alert->source === 'schedule' ? 'System (scheduled)' : ($alert->sender_name ?: 'System')],
                  ['Reporting period', $withSales ? $alert->period_from->format('d M Y') . ' – ' . $alert->period_to->format('d M Y') : 'No sales period (costs only)'],
                  ['Recipe costing calculated', $alert->calculated_at ? $alert->calculated_at->timezone($tz)->format('d M Y, H:i') . ' WIB' : '—'],
                  ['Price used', 'Price ' . $alert->price_level . ' (Price 1 where Price ' . $alert->price_level . ' is missing; marked)'],
              ] as [$k, $v])
                <tr>
                  <td class="lbl d-muted d-line" width="34%" valign="top" style="padding:7px 8px 7px 0;border-bottom:1px solid {{ $c['line'] }};color:{{ $c['muted'] }};">{{ $k }}</td>
                  <td class="d-text d-line" valign="top" style="padding:7px 0;border-bottom:1px solid {{ $c['line'] }};font-weight:bold;color:{{ $c['text'] }};word-wrap:break-word;overflow-wrap:anywhere;">{{ $v }}</td>
                </tr>
              @endforeach
            </table>
          </td>
        </tr>

        {{-- Severity summary: two rows of three table cells, so every client keeps the grid and it fits a phone --}}
        <tr>
          <td class="px" style="padding:12px 14px 4px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="6" border="0" style="table-layout:fixed;">
              @foreach (array_chunk($kpis, 3) as $row)
                <tr>
                  @foreach ($row as [$k, $v, $tone])
                    <td width="33%" valign="top" class="d-panel" bgcolor="{{ $c['panel'] }}" style="background-color:{{ $c['panel'] }};padding:9px 8px;border:1px solid {{ $c['line'] }};">
                      <p class="d-muted" style="margin:0;font-size:9px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">{{ $k }}</p>
                      <p class="{{ $tone ? 's-' . $sv($tone)[0] : 'd-text' }}" style="margin:4px 0 0;font-size:17px;font-weight:bold;color:{{ $tone ? $sv($tone)[1] : $c['text'] }};">{{ $v }}</p>
                    </td>
                  @endforeach
                </tr>
              @endforeach
            </table>
            @if (isset($sum['total_items'], $sum['listed']) && $sum['listed'] < ($sum['items'] ?? 0))
              <p class="d-muted" style="margin:6px 6px 0;font-size:11px;color:{{ $c['muted'] }};">Showing the {{ $sum['listed'] }} most severe of {{ $sum['items'] }} flagged items ({{ $sum['total_items'] }} sales items checked).</p>
            @endif
          </td>
        </tr>

        @if ($single)
          {{-- One item: a detail card with the four figures as a labelled 2 × 2 block --}}
          @php($v = $view($items->first()))
          <tr>
            <td class="px" style="padding:16px 20px 4px;">
              <p class="d-muted" style="{{ $label }}">Item</p>
              <table role="presentation" class="d-panel" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['panel'] }}" style="background-color:{{ $c['panel'] }};border:1px solid {{ $c['line'] }};border-left:4px solid {{ $v['sev'][1] }};table-layout:fixed;">
                <tr>
                  <td style="padding:14px 16px 4px;word-wrap:break-word;overflow-wrap:anywhere;">
                    <p class="d-text" style="margin:0;font-size:17px;line-height:23px;font-weight:bold;color:{{ $c['text'] }};">{{ $v['name'] }}</p>
                    <p class="d-muted" style="margin:3px 0 0;font-size:12px;line-height:17px;color:{{ $c['muted'] }};">{{ $v['code'] }} · {{ $v['category'] }}</p>
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;">
                      <tr>
                        <td class="b-{{ $v['sev'][0] }}" bgcolor="{{ $v['sev'][2] }}" style="background-color:{{ $v['sev'][2] }};padding:4px 10px;font-size:12px;font-weight:bold;">
                          <span class="s-{{ $v['sev'][0] }}" style="color:{{ $v['sev'][1] }};">{{ $v['sevLabel'] }}</span>
                        </td>
                      </tr>
                    </table>
                    <p class="d-muted" style="margin:8px 0 0;font-size:12px;line-height:17px;color:{{ $c['muted'] }};">{{ $v['threshold'] }}{{ $v['context'] !== '' ? ' · ' . $v['context'] : '' }}</p>
                  </td>
                </tr>
                <tr>
                  <td style="padding:8px 10px 4px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="6" border="0" style="table-layout:fixed;">
                      <tr>
                        <td width="50%" valign="top" class="d-card" bgcolor="{{ $c['card'] }}" style="background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};padding:10px 12px;">
                          <p class="d-muted" style="margin:0;font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">Selling price</p>
                          <p class="metric d-text" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $c['text'] }};">{{ $v['price'] }}</p>
                          <p class="{{ $v['fallback'] ? 's-warning' : 'd-muted' }}" style="margin:3px 0 0;font-size:11px;line-height:15px;color:{{ $v['fallback'] ? '#7F5A0C' : $c['muted'] }};">{{ $v['fallback'] ? 'Price 1 fallback: Price ' . $alert->price_level . ' missing' : $v['priceSrc'] }}</p>
                        </td>
                        <td width="50%" valign="top" class="d-card" bgcolor="{{ $c['card'] }}" style="background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};padding:10px 12px;">
                          <p class="d-muted" style="margin:0;font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">{{ $v['complete'] ? 'Recipe cost' : 'Cost (not verified)' }}</p>
                          <p class="metric {{ $v['complete'] ? 'd-text' : 's-warning' }}" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $v['complete'] ? $c['text'] : '#7F5A0C' }};">{{ $v['cost'] }}</p>
                          <p class="{{ $v['complete'] ? 'd-muted' : 's-warning' }}" style="margin:3px 0 0;font-size:11px;line-height:15px;color:{{ $v['complete'] ? $c['muted'] : '#7F5A0C' }};">{{ $v['costNote'] }}</p>
                          @if ($v['change'])
                            <p class="{{ $v['change']['up'] ? 's-critical' : 's-ok' }}" style="margin:2px 0 0;font-size:11px;line-height:15px;color:{{ $v['change']['up'] ? '#A3291B' : '#2F6B3C' }};">{{ $v['change']['text'] }}</p>
                          @endif
                        </td>
                      </tr>
                      <tr>
                        <td width="50%" valign="top" class="d-card" bgcolor="{{ $c['card'] }}" style="background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};padding:10px 12px;">
                          <p class="d-muted" style="margin:0;font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">Cost %</p>
                          @if ($v['complete'])
                            <p class="metric s-{{ $v['sev'][0] }}" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $v['sev'][1] }};">{{ $v['pct'] }}</p>
                            <p class="d-muted" style="margin:3px 0 0;font-size:11px;line-height:15px;color:{{ $c['muted'] }};">of the selling price</p>
                          @else
                            <p class="metric d-muted" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $c['muted'] }};">—</p>
                            <p class="d-muted" style="margin:3px 0 0;font-size:11px;line-height:15px;color:{{ $c['muted'] }};">Not shown: cost not verified</p>
                          @endif
                        </td>
                        <td width="50%" valign="top" class="d-card" bgcolor="{{ $c['card'] }}" style="background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};padding:10px 12px;">
                          <p class="d-muted" style="margin:0;font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">Margin</p>
                          @if ($v['complete'])
                            <p class="metric {{ $v['loss'] ? 's-loss' : 'd-text' }}" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $v['loss'] ? $c['loss'] : $c['text'] }};">{{ $v['margin'] }}</p>
                            <p class="{{ $v['loss'] ? 's-loss' : 'd-muted' }}" style="margin:3px 0 0;font-size:11px;line-height:15px;{{ $v['loss'] ? 'font-weight:bold;' : '' }}color:{{ $v['loss'] ? $c['loss'] : $c['muted'] }};">{{ $v['loss'] ? 'Loss on every portion sold' : 'per portion' }}</p>
                          @else
                            <p class="metric d-muted" style="margin:4px 0 0;font-size:19px;line-height:24px;font-weight:bold;color:{{ $c['muted'] }};">—</p>
                            <p class="d-muted" style="margin:3px 0 0;font-size:11px;line-height:15px;color:{{ $c['muted'] }};">Not shown: cost not verified</p>
                          @endif
                        </td>
                      </tr>
                    </table>
                  </td>
                </tr>
                <tr>
                  <td style="padding:6px 16px 14px;word-wrap:break-word;overflow-wrap:anywhere;font-size:12px;line-height:18px;">
                    <p class="d-muted" style="margin:0;font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:{{ $c['muted'] }};">Why this alert</p>
                    <p class="d-text" style="margin:3px 0 0;color:{{ $c['text'] }};">
                      <strong class="s-{{ $v['sev'][0] }}" style="color:{{ $v['sev'][1] }};">{{ $v['sevLabel'] }}</strong>@if ($v['why']) · {{ implode('; ', $v['why']) }}@endif
                    </p>
                    @if ($v['drivers'] !== '')
                      <p class="d-muted" style="margin:4px 0 0;color:{{ $c['muted'] }};">Cost drivers: {{ $v['drivers'] }}</p>
                    @endif
                    @if ($v['evidence'])
                      <p class="s-warning" style="margin:8px 0 0;color:#7F5A0C;font-weight:bold;">{{ $v['evidenceHead'] }}:</p>
                      @foreach ($v['evidence'] as $line)
                        <p class="d-muted" style="margin:2px 0 0;color:{{ $c['muted'] }};">– {{ $line }}</p>
                      @endforeach
                      @if ($v['moreEvidence'])<p class="d-muted" style="margin:2px 0 0;color:{{ $c['muted'] }};">– and {{ $v['moreEvidence'] }} more on the alert page</p>@endif
                    @endif
                  </td>
                </tr>
              </table>
            </td>
          </tr>
        @else
          {{-- Several items: one table, five columns; each item's figures sit on its own line under the column headers --}}
          <tr>
            <td class="px" style="padding:16px 20px 4px;">
              <p class="d-muted" style="{{ $label }}">Items</p>
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:12px;border-collapse:collapse;">
                <tr>
                  <th class="d-muted d-line" width="31%" align="left" style="{{ $th }}padding-left:0;">Item{{-- keeps the column readable on narrow screens without media queries --}}<div style="width:64px;height:0;line-height:0;font-size:0;"></div></th>
                  <th class="num d-muted d-line" width="18%" align="right" style="{{ $th }}">Selling Price</th>
                  <th class="num d-muted d-line" width="18%" align="right" style="{{ $th }}">Recipe Cost</th>
                  <th class="num d-muted d-line" width="13%" align="right" style="{{ $th }}">Cost %</th>
                  <th class="num d-muted d-line" width="20%" align="right" style="{{ $th }}">Margin</th>
                </tr>
                @foreach ($items as $item)
                  @php($v = $view($item))
                  @php($hasMore = $v['why'] || $v['drivers'] !== '' || $v['evidence'])
                  @php($sep = 'border-bottom:1px solid ' . $c['line'] . ';')
                  <tr>
                    <td class="d-line" valign="top" style="padding:11px 6px {{ $hasMore ? '4px' : '11px' }} 0;{{ $hasMore ? '' : $sep }}word-wrap:break-word;overflow-wrap:anywhere;">
                      <strong class="d-text" style="font-size:13px;line-height:18px;color:{{ $c['text'] }};">{{ $v['name'] }}</strong><br>
                      <span class="d-muted" style="font-size:11px;line-height:16px;color:{{ $c['muted'] }};">{{ $v['code'] }} · {{ $v['category'] }}</span><br>
                      <span class="b-{{ $v['sev'][0] }} s-{{ $v['sev'][0] }}" style="display:inline-block;margin-top:4px;padding:1px 6px;font-size:11px;line-height:16px;font-weight:bold;background-color:{{ $v['sev'][2] }};color:{{ $v['sev'][1] }};">{{ $v['sevLabel'] }}</span>
                    </td>
                    <td class="num d-text d-line" valign="top" align="right" style="padding:11px 0 {{ $hasMore ? '4px' : '11px' }} 6px;{{ $hasMore ? '' : $sep }}color:{{ $c['text'] }};">
                      {{ $v['price'] }}
                      @if ($v['fallback'])<br><span class="s-warning" style="font-size:10px;color:#7F5A0C;">Price 1 fallback</span>@endif
                    </td>
                    <td class="num d-line" valign="top" align="right" style="padding:11px 0 {{ $hasMore ? '4px' : '11px' }} 6px;{{ $hasMore ? '' : $sep }}">
                      <span class="{{ $v['complete'] ? 'd-text' : 's-warning' }}" style="color:{{ $v['complete'] ? $c['text'] : '#7F5A0C' }};">{{ $v['cost'] }}</span>
                      <br><span class="{{ $v['complete'] ? 'd-muted' : 's-warning' }}" style="font-size:10px;color:{{ $v['complete'] ? $c['muted'] : '#7F5A0C' }};">{{ $v['costSrc'] }}</span>
                      @if ($v['change'])<br><span class="{{ $v['change']['up'] ? 's-critical' : 's-ok' }}" style="font-size:10px;color:{{ $v['change']['up'] ? '#A3291B' : '#2F6B3C' }};">{{ $v['change']['text'] }}</span>@endif
                    </td>
                    <td class="num d-line" valign="top" align="right" style="padding:11px 0 {{ $hasMore ? '4px' : '11px' }} 6px;{{ $hasMore ? '' : $sep }}font-weight:bold;">
                      @if ($v['complete'])
                        <span class="s-{{ $v['sev'][0] }}" style="white-space:nowrap;color:{{ $v['sev'][1] }};">{{ $v['pct'] }}</span>
                      @else
                        <span class="d-muted" style="color:{{ $c['muted'] }};">—</span><br><span class="d-muted" style="font-size:10px;font-weight:normal;color:{{ $c['muted'] }};">not verified</span>
                      @endif
                    </td>
                    <td class="num d-line" valign="top" align="right" style="padding:11px 0 {{ $hasMore ? '4px' : '11px' }} 6px;{{ $hasMore ? '' : $sep }}">
                      @if ($v['complete'])
                        <span class="{{ $v['loss'] ? 's-loss' : 'd-text' }}" style="color:{{ $v['loss'] ? $c['loss'] : $c['text'] }};{{ $v['loss'] ? 'font-weight:bold;' : '' }}">{{ $v['margin'] }}</span>
                        @if ($v['loss'])<br><span class="s-loss" style="font-size:10px;font-weight:bold;color:{{ $c['loss'] }};">loss per portion</span>@endif
                      @else
                        <span class="d-muted" style="color:{{ $c['muted'] }};">—</span><br><span class="d-muted" style="font-size:10px;color:{{ $c['muted'] }};">not verified</span>
                      @endif
                    </td>
                  </tr>
                  @if ($hasMore)
                    <tr>
                      <td colspan="5" class="d-muted d-line" style="padding:0 0 11px;{{ $sep }}font-size:11px;line-height:16px;color:{{ $c['muted'] }};word-wrap:break-word;overflow-wrap:anywhere;">
                        {{ $v['threshold'] }}{{ $v['context'] !== '' ? ' · ' . $v['context'] : '' }}@if ($v['why']) · {{ implode('; ', $v['why']) }}@endif
                        @if ($v['drivers'] !== '')<br>Cost drivers: {{ $v['drivers'] }}@endif
                        @if ($v['evidence'])
                          <br><span class="s-warning" style="color:#7F5A0C;font-weight:bold;">{{ $v['evidenceHead'] }}:</span>
                          @foreach ($v['evidence'] as $line)
                            <br>– {{ $line }}
                          @endforeach
                          @if ($v['moreEvidence'])<br>– and {{ $v['moreEvidence'] }} more on the alert page @endif
                        @endif
                      </td>
                    </tr>
                  @endif
                @endforeach
              </table>
            </td>
          </tr>
        @endif

        <tr>
          <td class="px" style="padding:8px 20px 0;">
            <p class="d-muted" style="margin:0;font-size:11px;line-height:16px;color:{{ $c['muted'] }};">
              Recipe cost is the <strong>current calculated recipe cost</strong> at the time above, not the actual historical cost of the sales
              in the period. Margin = selling price − current recipe cost.@if ($withSales) Quantities are from the reporting period.@endif
              Cost % and margin are shown only for verified recipe costs. * = incomplete calculation or a reference cost of an item without a recipe (data issue): not a verified cost. The line under each cost names its source.
            </p>
          </td>
        </tr>

        @if ($alert->notes)
          <tr>
            <td class="px" style="padding:16px 20px 0;">
              <p class="d-muted" style="{{ $label }}margin-bottom:6px;">Notes from {{ $alert->sender_name ?: 'the sender' }}</p>
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;"><tr>
                <td class="d-panel d-text" bgcolor="{{ $c['panel'] }}" style="background-color:{{ $c['panel'] }};border:1px solid {{ $c['line'] }};padding:10px 12px;font-size:13px;line-height:19px;color:{{ $c['text'] }};word-wrap:break-word;overflow-wrap:anywhere;">{!! nl2br(e($alert->notes)) !!}</td>
              </tr></table>
            </td>
          </tr>
        @endif

        <tr>
          <td class="px" style="padding:16px 20px 0;">
            <p class="d-muted" style="{{ $label }}margin-bottom:6px;">Recommended actions</p>
            <ul class="d-text" style="margin:0;padding-left:18px;font-size:12px;line-height:18px;color:{{ $c['text'] }};">
              @foreach ($actions as $a)
                <li style="margin-bottom:4px;">{{ $a }}</li>
              @endforeach
            </ul>
          </td>
        </tr>

        <tr>
          <td class="px" style="padding:18px 20px 22px;">
            @if ($alertUrl)
              {{-- Outlook draws the VML button; every other client the table button --}}
              <!--[if mso]>
              <v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="{{ $alertUrl }}" style="height:40px;v-text-anchor:middle;width:300px;" arcsize="8%" stroke="f" fillcolor="{{ $c['head'] }}">
                <w:anchorlock/>
                <center style="color:#FFFDF7;font-family:Arial,sans-serif;font-size:14px;font-weight:bold;">Open alert {{ $alert->reference }}</center>
              </v:roundrect>
              <![endif]-->
              <!--[if !mso]><!-->
              <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
                <td class="d-head" bgcolor="{{ $c['head'] }}" style="background-color:{{ $c['head'] }};border-radius:4px;">
                  <a href="{{ $alertUrl }}" style="display:inline-block;padding:11px 20px;color:#FFFDF7;font-size:14px;font-weight:bold;text-decoration:none;">Open alert {{ $alert->reference }}</a>
                </td>
              </tr></table>
              <!--<![endif]-->
            @else
              <p class="d-text" style="margin:0;font-size:13px;color:{{ $c['text'] }};">Open alert <strong>{{ $alert->reference }}</strong> in {{ config('brand.name') }}: Reports → Menu Cost Alerts.</p>
            @endif
            @if ($engineeringUrl)
              <p style="margin:12px 0 0;font-size:12px;"><a class="d-link" href="{{ $engineeringUrl }}" style="color:{{ $c['head'] }};">Open Menu Engineering</a></p>
            @else
              <p class="d-muted" style="margin:12px 0 0;font-size:12px;color:{{ $c['muted'] }};">Menu Engineering: Reports → Menu Engineering.</p>
            @endif
            <p class="d-muted" style="margin:6px 0 0;font-size:11px;color:{{ $c['muted'] }};">Sign-in and the menu cost alert permission are required to open these pages.</p>
          </td>
        </tr>

        <tr>
          <td class="px d-muted d-line" align="center" style="padding:12px 20px 16px;border-top:1px solid {{ $c['line'] }};font-size:11px;color:{{ $c['muted'] }};">
            Gundaling Farmstead · {{ config('brand.name') }} · {{ $alert->source === 'schedule' ? 'Automated alert' : 'Sent by ' . ($alert->sender_name ?: 'staff') }}. Do not reply to this email.
          </td>
        </tr>
      </table>
      <!--[if mso]></td></tr></table><![endif]-->
    </td>
  </tr>
</table>
</body>
</html>
