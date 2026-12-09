<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <style>
    body    { font-family:Arial,sans-serif; background:#f5f4f1; margin:0; padding:24px; color:#141414; }
    .card   { background:#fff; border-radius:12px; max-width:560px; margin:0 auto; overflow:hidden; box-shadow:0 2px 12px rgba(0,0,0,0.08); }
    .header { background:#0f1117; padding:24px 32px; }
    .header h2 { color:#fff; margin:0 0 4px; font-size:17px; }
    .header p  { color:rgba(255,255,255,0.45); margin:0; font-size:12px; }
    .body   { padding:24px 32px; font-size:13px; line-height:1.5; }
    .info-row { display:flex; justify-content:space-between; padding:7px 0; border-bottom:1px solid #f0eeeb; }
    .info-row span:first-child { color:#6b6b6b; }
    .info-row span:last-child  { font-weight:600; text-align:right; }
    .note   { background:#f5f4f1; border-radius:10px; padding:12px 14px; margin-top:16px; white-space:pre-line; }
    ul      { margin:8px 0 0; padding-left:18px; }
    .footer { text-align:center; padding:14px 32px 18px; font-size:11px; color:#a3a3a3; border-top:1px solid #f0eeeb; }
  </style>
</head>
<body>
  <div class="card">
    <div class="header">
      <h2>{{ $title ?: 'Report Export' }} — Gundaling Farmstead</h2>
      <p>{{ config('brand.name') }}</p>
    </div>
    <div class="body">
      <p style="margin-top:0">Please find the following report{{ count($labels) > 1 ? 's' : '' }} attached:</p>
      <ul>
        @foreach($files as $i => $f)
          <li><strong>{{ $labels[$i] }}</strong> — {{ $f['name'] }}</li>
        @endforeach
      </ul>

      <div style="margin-top:16px">
        @if($period)
          <div class="info-row"><span>Period</span><span>{{ $period }}</span></div>
        @endif
        <div class="info-row"><span>Generated</span><span>{{ now()->format('d M Y H:i') }}</span></div>
        <div class="info-row"><span>Sent by</span><span>{{ $sentBy ?: 'Automatic schedule' }}</span></div>
      </div>

      @if($note)
        <div class="note">{{ $note }}</div>
      @endif
    </div>
    <div class="footer">This email was sent automatically by {{ config('brand.name') }}. Please do not reply.</div>
  </div>
</body>
</html>
