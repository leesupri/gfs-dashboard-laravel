{{--
  RM-03 honeypot: people never see or reach this field (off-screen, out of the tab order, hidden from
  assistive technology); form bots fill it. The name matches no browser autofill category.
--}}
<div aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;">
  <label for="{{ \App\Http\Controllers\TicketController::HONEYPOT }}">Leave this field empty</label>
  <input type="text" id="{{ \App\Http\Controllers\TicketController::HONEYPOT }}" name="{{ \App\Http\Controllers\TicketController::HONEYPOT }}" value="" tabindex="-1" autocomplete="off">
</div>
