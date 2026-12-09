@php
  use App\Helpers\PublicUrl;
  use App\Models\MenuCostAlert;
  $tz = config('app.timezone');
  // Same brand and severity colours as emails/menu-cost-alert (text pairs at least 5:1).
  $c = ['page' => '#EFF1E8', 'card' => '#FFFDF7', 'panel' => '#F6F4EA', 'line' => '#E3E1D5', 'head' => '#30553A',
        'text' => '#27352A', 'muted' => '#5B6657', 'kicker' => '#CFE0BE', 'headSub' => '#DCE6D3'];
  $sevStyle = [
      'critical'   => ['critical', '#A3291B', '#F9E0DA'],
      'high'       => ['high', '#A4480F', '#FBE7D5'],
      'warning'    => ['warning', '#7F5A0C', '#F5EACB'],
      'data_issue' => ['data', '#4D5A4F', '#E8EBE3'],
      'ok'         => ['ok', '#2F6B3C', '#DFEEDD'],
  ];
  $sv = fn ($s) => $sevStyle[$s] ?? $sevStyle['data_issue'];
  $th = 'padding:8px 0 8px 6px;font-size:10px;font-weight:bold;letter-spacing:.3px;text-transform:uppercase;color:' . $c['muted'] . ';border-bottom:2px solid ' . $c['line'] . ';';
  $td = 'padding:10px 0 10px 6px;border-bottom:1px solid ' . $c['line'] . ';';
  $listUrl = PublicUrl::route('reports.menuCostAlerts');
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="color-scheme" content="light dark">
  <meta name="supported-color-schemes" content="light dark">
  <title>Unresolved menu cost alerts</title>
  <!--[if mso]><style>table,td,th,div,p,a,span{font-family:Arial,sans-serif !important;}</style><![endif]-->
  <style>
    :root { color-scheme: light dark; supported-color-schemes: light dark; }
    @media only screen and (max-width:480px) {
      .px { padding-left:12px !important; padding-right:12px !important; }
      .outer { padding:8px 0 !important; }
    }
    @media (prefers-color-scheme: dark) {
      .d-page { background-color:#0F1511 !important; }
      .d-card { background-color:#172019 !important; border-color:#314034 !important; }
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
    }
    [data-ogsc] .d-text { color:#E6ECE2 !important; }
    [data-ogsc] .d-muted { color:#A7B3A3 !important; }
  </style>
</head>
<body class="d-page" style="margin:0;padding:0;background-color:{{ $c['page'] }};font-family:Arial,Helvetica,sans-serif;color:{{ $c['text'] }};">
<table role="presentation" class="d-page" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['page'] }}" style="background-color:{{ $c['page'] }};">
  <tr>
    <td class="outer" align="center" style="padding:20px 4px;">
      <!--[if mso]><table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
      <table role="presentation" class="d-card" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['card'] }}" style="max-width:640px;background-color:{{ $c['card'] }};border:1px solid {{ $c['line'] }};table-layout:fixed;">
        <tr>
          <td class="px d-head" bgcolor="{{ $c['head'] }}" style="background-color:{{ $c['head'] }};padding:22px 20px;">
            <p style="margin:0;font-size:11px;letter-spacing:1px;text-transform:uppercase;color:{{ $c['kicker'] }};">Gundaling Farmstead · {{ config('brand.name') }}</p>
            <h1 style="margin:6px 0 0;font-size:20px;line-height:26px;color:#FFFDF7;">Unresolved menu cost alerts</h1>
            <p style="margin:4px 0 0;font-size:12px;color:{{ $c['headSub'] }};">{{ now($tz)->format('d M Y, H:i') }} WIB · System</p>
          </td>
        </tr>
        <tr>
          <td class="px" style="padding:20px 20px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:12px;border-collapse:collapse;table-layout:fixed;">
              <tr>
                <th class="d-muted d-line" width="46%" align="left" style="{{ $th }}padding-left:0;">Reference · Created</th>
                <th class="d-muted d-line" width="36%" align="left" style="{{ $th }}">Severity · Status</th>
                <th class="d-muted d-line" width="18%" align="right" style="{{ $th }}">Items</th>
              </tr>
              @foreach ($alerts as $a)
                @php($url = PublicUrl::route('reports.menuCostAlerts.show', $a))
                <tr>
                  <td class="d-line" valign="top" style="{{ $td }}padding-left:0;word-wrap:break-word;overflow-wrap:anywhere;">
                    @if ($url)
                      <a class="d-link" href="{{ $url }}" style="color:{{ $c['head'] }};font-weight:bold;">{{ $a->reference }}</a><br>
                    @else
                      <strong class="d-text" style="color:{{ $c['text'] }};">{{ $a->reference }}</strong><br>
                    @endif
                    <span class="d-muted" style="font-size:11px;color:{{ $c['muted'] }};">{{ $a->created_at->timezone($tz)->format('d M Y') }}</span>
                  </td>
                  <td class="d-line" valign="top" style="{{ $td }}">
                    <span class="b-{{ $sv($a->severity)[0] }} s-{{ $sv($a->severity)[0] }}" style="display:inline-block;padding:1px 6px;font-size:11px;line-height:16px;font-weight:bold;background-color:{{ $sv($a->severity)[2] }};color:{{ $sv($a->severity)[1] }};">{{ MenuCostAlert::SEVERITIES[$a->severity] ?? $a->severity }}</span><br>
                    <span class="d-muted" style="font-size:11px;color:{{ $c['muted'] }};">{{ MenuCostAlert::WORKFLOW[$a->workflow_status] ?? $a->workflow_status }}</span>
                  </td>
                  <td class="d-text d-line" valign="top" align="right" style="{{ $td }}color:{{ $c['text'] }};">{{ number_format($a->item_count, 0, ',', '.') }}</td>
                </tr>
              @endforeach
            </table>
            <p class="d-text" style="margin:14px 0 0;font-size:12px;line-height:17px;color:{{ $c['text'] }};">
              Please acknowledge, review, resolve or dismiss these alerts on their pages{{ $listUrl ? '' : ' (' . config('brand.name') . ': Reports → Menu Cost Alerts)' }}.
              @if ($listUrl)<a class="d-link" href="{{ $listUrl }}" style="color:{{ $c['head'] }};">All menu cost alerts</a>@endif
            </p>
            <p class="d-muted" style="margin:8px 0 0;font-size:11px;line-height:16px;color:{{ $c['muted'] }};">Prices, price and cost sources, thresholds and calculation times are on each alert page. Recipe costs there are current calculated costs, not the actual historical cost of past sales. Sign-in and the menu cost alert permission are required.</p>
          </td>
        </tr>
        <tr>
          <td class="px d-muted d-line" align="center" style="padding:12px 20px 16px;border-top:1px solid {{ $c['line'] }};font-size:11px;color:{{ $c['muted'] }};">Gundaling Farmstead · Automated reminder. Do not reply to this email.</td>
        </tr>
      </table>
      <!--[if mso]></td></tr></table><![endif]-->
    </td>
  </tr>
</table>
</body>
</html>
