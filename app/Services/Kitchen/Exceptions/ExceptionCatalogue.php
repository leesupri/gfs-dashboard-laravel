<?php

namespace App\Services\Kitchen\Exceptions;

/**
 * Codes, statuses, transitions, resolution reasons and evidence classes of the Exception
 * Management Centre (exception-management.md, 4 and 7; order-integrity.md, 3.6).
 * Wording rule: "expected kitchen record not observed", never "unsent order".
 */
final class ExceptionCatalogue
{
    /** code => [title, check_type, severity, explanation] */
    public const CODES = [
        'TXN_EXPECTED_NOT_OBSERVED' => ['Expected kitchen record not observed', 'transaction', 'warning',
            'A saved sales line routed to a Kitchen Display printer has no matching kitchen record after the grace period, inside monitoring coverage.'],
        'TXN_PROBABLE_NOT_OBSERVED' => ['Probable missing kitchen record', 'transaction', 'warning',
            'A saved sales line has no matching kitchen record, inside monitoring coverage. The configuration at send time was not observed (collector outage), but kitchen records written at the time show the line\'s printers were Kitchen Display printers. Inferred, not confirmed.'],
        'TXN_POSSIBLE_NOT_OBSERVED' => ['Possible missing kitchen record (routing unknown)', 'transaction', 'review',
            'A saved sales line has no matching kitchen record, but whether it was routed to Kitchen Display at send time is unknown: the configuration was not observed (collector outage), or the sending terminal may still have used the previous routing after a change. Kept for investigation; not counted as a confirmed failure.'],
        'TXN_SALES_LINE_ORPHANED' => ['Sales line without an identifiable bill', 'transaction', 'review',
            'A saved sales line whose bill cannot be identified (Quinos sales_id 0, or a bill the collector never observed). Its table, sends and transfers cannot be checked, so it is kept for investigation as orphaned or incomplete evidence and never counted as a missing kitchen record.'],
        'TXN_UNLOGGED_MOVE_CANDIDATE' => ['Possible bill movement without a transfer record', 'transaction', 'review',
            'A kitchen record on one bill and a sales line on another bill have the same item and quantity, the sales line has no kitchen record, and the first bill no longer has that item. Quinos may have moved the line without a transfer record. Nothing is linked automatically.'],
        'TXN_GROUP_SHORT' => ['Kitchen records short for a repeated item', 'transaction', 'warning',
            'A bill has more sales lines of this item than kitchen lines. Which line is missing cannot be determined.'],
        'TXN_DUPLICATE_KITCHEN_RECORD' => ['Possible duplicate kitchen record', 'transaction', 'warning',
            'A bill has more kitchen lines of this item than sales lines: possible duplicate preparation.'],
        'TXN_QUANTITY_MISMATCH' => ['Kitchen quantity differs from the bill', 'transaction', 'review',
            'The kitchen records were matched, but their total quantity differs from the sales lines.'],
        'TXN_LINK_LOW_CONFIDENCE' => ['Ambiguous kitchen match', 'transaction', 'review',
            'A kitchen line has several equally good sales-line candidates, or was matched only by the same table (pass 3).'],
        'TXN_KITCHEN_LINE_UNLINKED' => ['Kitchen record without a sales line', 'transaction', 'warning',
            'A kitchen line has no sales-line candidate (for example a test record, or a line removed from the bill).'],
        'TXN_KITCHEN_LINE_MOVED_OUT' => ['Kitchen record of a line moved to an unnamed bill', 'transaction', 'info',
            'A kitchen line has no sales line on its bill because a logged transfer moved the item, with the same quantity, off that bill after it was sent, to a bill the log does not name (for example "#000000", a split bill, or a table). The portal saw the bill only afterwards. Nothing is linked automatically.'],
        'TXN_SOURCE_REMOVED_UNEXPECTEDLY' => ['Kitchen record removed unexpectedly', 'transaction', 'warning',
            'Quinos removed a kitchen record that its 7-day cleanup would not remove (not bumped, or younger than 7 days). The local copy is kept.'],
        'ROUTING_STATION_UNRESOLVED' => ['Kitchen station string not resolved', 'routing', 'review',
            'The station string on kitchen lines does not map to exactly one printer in the configuration snapshot at send time.'],
        'TXN_ROUTING_UNCERTAIN' => ['Kitchen routing at send time uncertain', 'routing', 'info',
            'The routing that applied when the line was sent cannot be established with certainty: the configuration changed within minutes of the send, or the kitchen record does not fit the item routing in force at that time. No missing-record exception is raised for it.'],
        'ROUTING_PREVIOUS_IN_USE' => ['Terminal still using previous routing', 'routing', 'info',
            'After an observed item or printer change, kitchen records from POS terminals still follow the routing in force before it. Quinos terminals load the configuration at start-up, so a change applies after the terminal is restarted. The records are not reported as routing errors.'],
        'CFG_LEGACY_PRINTER_ROUTED' => ['Items still routed to a legacy printer', 'configuration', 'info',
            'A printer classified as legacy in the portal still has Kitchen Display on and is in items\' Printer 1-4 slots, so Quinos keeps writing kitchen records for it. They are shown as legacy routing, not as unassigned work.'],
        'ROUTING_LEGACY_PRINTER_ACTIVITY' => ['New kitchen records on a legacy printer', 'routing', 'review',
            'Kitchen records sent after the printer was classified legacy still name it. Records sent before the classification stay as historical evidence; these new ones may mean an item or terminal still routes to the old printer. No station work is created from the legacy printer.'],
        'ROUTING_CAUSE' => ['Probable routing cause', 'routing', 'review',
            'Several routing exceptions share one probable configuration cause. They are listed under it; each keeps its own status.'],
        'ROUTING_NAME_SUBSTRING' => ['Printer name contained in another', 'configuration', 'warning',
            'One printer name is part of another. Quinos station screens match by substring, so one screen can show the other printer\'s records.'],
        'ROUTING_NAME_CONCAT_COLLISION' => ['Printer name equals a combination of others', 'configuration', 'error',
            'A printer name equals other printer names written together. A kitchen record naming it cannot be told apart from a record sent to those printers.'],
        'ROUTING_NAME_WHITESPACE' => ['Printer name with leading or trailing spaces', 'configuration', 'info',
            'The name has spaces at the start or end. Quinos compares names exactly, so the spaces are part of the name.'],
        'ROUTING_DUPLICATE_NAME' => ['Two printers with the same name', 'configuration', 'error',
            'Kitchen records name printers, not ids. Two printers with one name cannot be told apart.'],
        'ROUTING_UNMAPPED_PRINTER' => ['Kitchen Display printer without a portal station', 'configuration', 'review',
            'A printer flagged Kitchen Display has no portal station assignment, so its records belong to no station.'],
        'ROUTING_KDS_INACTIVE' => ['Kitchen Display printer marked inactive', 'configuration', 'info',
            'Quinos ignores the active flag when it writes kitchen records, so this printer still receives them. Explanation only.'],
        'CFG_NO_KDS_PRINTER' => ['Expected at a station, but no Kitchen Display route', 'configuration', 'error',
            'Items expected at this station (through a paper printer mapped to it) have no Kitchen Display printer for the station in Printer 1-4, so no kitchen record can appear for them.'],
        'CFG_KDS_ONLY_SLOT_5_6' => ['Kitchen Display printer only in Printer 5-6', 'configuration', 'error',
            'Quinos reads Kitchen Display printers from Printer 1-4 only. A Kitchen Display printer in slot 5 or 6 produces no kitchen record.'],
        'CFG_KDS_WRONG_STATION' => ['Kitchen Display route goes to another station', 'configuration', 'warning',
            'Items expected at one station reach a Kitchen Display printer mapped to a different station.'],
        'CFG_ONLY_INACTIVE_PRINTERS' => ['Only inactive printers assigned', 'configuration', 'warning',
            'Every printer in the items\' slots is marked inactive. Whether Quinos still prints paper to an inactive printer was not verified.'],
        'CFG_NO_PRINTER_NOT_EXCLUDED' => ['Active items with no printer', 'configuration', 'info',
            'Active sales items have no printer at all and no no-preparation rule. Either they are never prepared (add a rule) or a printer is missing.'],
        'CFG_MODIFIER_OWN_ROUTING' => ['Modifier with its own Kitchen Display printer', 'configuration', 'info',
            'A modifier with its own Kitchen Display printer produces a separate kitchen line instead of appearing in its parent\'s modifiers.'],
        'CFG_SLOTS_FULL' => ['Printer 1-4 all used', 'configuration', 'info',
            'Printer 1-4 are all filled, so a Kitchen Display printer cannot be added without replacing one.'],
        'CFG_PRINTER_UNKNOWN_REF' => ['Item refers to an unknown printer', 'configuration', 'warning',
            'Items name a printer id that does not exist in the printer configuration snapshots (deleted printer?).'],
        'CFG_PRINTER_NO_TERMINAL' => ['Paper printer on no POS terminal', 'configuration', 'warning',
            'Items print to a paper printer that no POS terminal lists in Printer 1-10, so Quinos prints no item ticket to it from any terminal.'],
        'CFG_SNAPSHOT_STALE' => ['Configuration evidence stale or unavailable', 'configuration', 'warning',
            'The printer, item and terminal configuration has not been read recently. Routing checks rely on the last snapshot, which may be out of date.'],
        'WF_ACK_OVERDUE' => ['Station order not acknowledged in time', 'workflow', 'warning',
            'Kitchen records of a station order were observed and became eligible for display, but nobody acknowledged them on the portal monitor within the overdue threshold. This concerns acknowledgement only: the kitchen record exists. It does not say whether paper printed or whether the food was prepared.'],
        'MONITOR_CAUSE' => ['Several orders waiting at one station', 'workflow', 'review',
            'Several station orders were not acknowledged in time at the same station. One cause (an unwatched or switched-off screen) is more likely than separate failures. Each keeps its own status.'],
        'TXN_VOID_AFTER_SEND' => ['Cancelled in Quinos after it was sent to the kitchen', 'transaction', 'info',
            'Quinos recorded a void (voidQuantity, or the whole bill) after the kitchen record was observed. The cancelled quantity is taken once, from voidQuantity; the negative kitchen and sales lines Quinos adds are evidence only. Whether the station saw the cancellation is shown separately.'],
        'WF_VOID_AFTER_PREP_START' => ['Cancellation after preparation started', 'workflow', 'warning',
            'A confirmed cancellation reached a station after preparation started (or after the item was ready). Recorded progress is kept. Whether food was wasted, reused or given away is a supervisor decision; the portal does not classify waste or loss.'],
        'WF_CANCEL_NOTICE_UNACKNOWLEDGED' => ['Cancellation notice not confirmed at the station', 'workflow', 'warning',
            'A cancellation that reached a station after work began has not been confirmed there within the threshold. A cancellation existing in Quinos does not mean the station saw it.'],
        'WF_PREP_OVERDUE' => ['Preparation taking longer than the approved threshold', 'workflow', 'warning',
            'Preparation started at a station that has an approved preparation threshold, and the order is not ready within it. Raised only where a threshold was set; none is assumed.'],
        'WF_PROGRESS_QUANTITY_INCONSISTENT' => ['Recorded progress does not fit the Quinos quantity', 'workflow', 'review',
            'Portions recorded as started or ready exceed the quantity Quinos now shows for the line, without a confirmed cancellation that explains it (or the quantity rose after the item was ready). A supervisor checks and corrects the progress.'],
        'WF_SOURCE_IDENTITY_UNCERTAIN' => ['Kitchen line identity uncertain after a bill change', 'workflow', 'review',
            'After a transfer, merge, split or edit in Quinos, which sales line this kitchen line now belongs to cannot be told with certainty. Its progress stays where it was recorded; nothing is moved to another line on an uncertain match.'],
        'WF_VOID_UNATTRIBUTED' => ['Void send not attributable to a kitchen line', 'workflow', 'review',
            'Quinos sent a cancellation (negative kitchen line) for an item on this bill, but no linked sales line records a matching voidQuantity. Which station item it cancels cannot be told, so no work item is changed.'],
        'WF_QUANTITY_INCREASED' => ['Quantity increased after it was sent to the kitchen', 'workflow', 'review',
            'Quinos now shows more for a sales line than the kitchen lines linked to it sent, and the rise was observed after the send. The station quantity is never increased from a sales-line change. Whether the extra reached the station (another send, paper or in person) is not known from the kitchen record.'],
        'WF_MODIFIER_AMBIGUOUS' => ['Voided modifier listed more than once', 'workflow', 'review',
            'A modifier was voided in Quinos, and the same modifier is listed more than once on its item\'s kitchen record. Which one was cancelled cannot be told, so the card is not changed.'],
        'WF_MODIFIER_TRUNCATED' => ['Voided modifier beyond the cut kitchen text', 'workflow', 'review',
            'A modifier was voided in Quinos, and the kitchen record keeps only the first 255 characters of the modifiers, which do not include it. Whether the station saw the modifier cannot be told, so the card is not changed.'],
        'TXN_VOID_NOT_OBSERVED' => ['Void recorded with no void send collected', 'transaction', 'info',
            'Quinos recorded a void line for an item that had been sent to the kitchen display, and no negative kitchen line was collected for it. This does not show that the station was not told: a paper void slip, the screen or a spoken message cannot be observed, and whether Quinos sends void lines to the display is not verified on production. The cancellation itself is taken from voidQuantity.'],
        // Phase 6A: Expo coordination (phase6a-implementation.md, section 7). Never cleared because an order became ready.
        'EXPO_PROGRESS_UNAVAILABLE' => ['Required station progress unavailable', 'workflow', 'review',
            'A line of this send must be prepared, but its station progress cannot be recorded: no station could be determined for it (routing unknown), or its station is no longer active. Expo cannot declare the order ready until a supervisor resolves it; nothing is guessed.'],
        'EXPO_READINESS_CONFLICT' => ['Readiness recorded while the line is under review', 'workflow', 'review',
            'A station recorded portions as ready, but the line is under a supervisor review (an uncertain bill movement, a quantity change or an uncertain cancellation). Expo does not release it until the review is resolved: the ready portions may belong to another bill or quantity.'],
        'EXPO_COORDINATION_INCOMPLETE' => ['Bill closed with kitchen work still open', 'workflow', 'info',
            'Informational. Quinos shows the bill as closed (for longer than the grace period), but kitchen work of this send is not ready or not acknowledged at a station. The guest may have paid before the food was ready, may have left, or the work was done without being recorded. Payment and bill closure never mark anything ready, collected or served. This is not cleared automatically when the work is later marked ready: a supervisor decides.'],
        // Phase 6B: collection, runner and serving (phase6b-implementation.md, section 10). Recorded staff actions only:
        // collection or service is never inferred, and a missing-kitchen-record exception is never resolved because food was served.
        'SERVICE_AWAITING_COLLECTION' => ['Ready food waiting for collection beyond the approved threshold', 'workflow', 'warning',
            'Portions recorded ready at every station have not been collected for longer than the approved threshold (service.collection_exception_minutes). Raised only when the business has set a threshold; off by default. Clears when the portions are collected or the item is cancelled.'],
        'SERVICE_AWAITING_DELIVERY' => ['Collected food not served beyond the approved threshold', 'workflow', 'warning',
            'Portions were collected from the pass and not recorded as served or handed over for longer than the approved threshold (service.delivery_exception_minutes). Raised only when a threshold is set; off by default.'],
        'SERVICE_CANCELLED_AFTER_COLLECTION' => ['Cancelled after the food left the pass', 'workflow', 'warning',
            'Quinos shows a cancellation of portions that were already collected (in hand or returned, not yet served). The portal does not decide what happens to the food: the runner returns it to the pass and a supervisor decides. Waste and replacements are not recorded here.'],
        'SERVICE_CANCELLED_AFTER_SERVICE' => ['Cancelled after the food was served', 'workflow', 'review',
            'Quinos shows a cancellation of portions that were already recorded as served or handed over. The service record is kept as it is; a supervisor reviews it (for example a complaint handled by voiding the item).'],
        'SERVICE_DESTINATION_CONFLICT' => ['Delivery destination changed or uncertain', 'workflow', 'review',
            'Collected food is still in hand while its bill moved after collection (a different table now), or the bill movement is uncertain. Nothing is redirected automatically: the runner confirms where it was served, and an uncertain movement waits for a supervisor.'],
        'SERVICE_INCORRECT_DELIVERY' => ['Incorrect delivery or guest complaint reported', 'workflow', 'review',
            'Staff reported that served food went to the wrong place or that the guest complained. The service record is not changed; a supervisor reviews it. Not cleared automatically.'],
        'SERVICE_RETURN_REVIEW' => ['Returned food awaiting a decision', 'workflow', 'review',
            'Collected food was returned to the pass. It is not delivered again until someone at the pass confirms it is fit to deliver, or it is withdrawn. Waste classification and replacement orders are outside the portal.'],
        'SERVICE_PROVISIONAL_RECORD' => ['Service recorded on provisional evidence', 'workflow', 'review',
            'Staff recorded food as already taken (or served directly) while collection from Quinos was stale, so the record could not be checked against cancellations or bill movements made in the meantime. The record stays labelled provisional; a supervisor checks it against Quinos once collection is current and resolves the review.'],
        'SERVICE_QUANTITY_INCONSISTENT' => ['Service quantities do not add up', 'workflow', 'review',
            'The recorded collection, service and return quantities of an item are inconsistent (for example more returned than collected). A supervisor corrects the record with a reason; nothing is deleted.'],
        'COL_COVERAGE_GAP' => ['Monitoring coverage gap', 'coverage', 'warning',
            'The collector did not monitor Quinos for longer than the coverage limit. Missing records in the gap cannot be assessed.'],
        'TXN_CHANGED_AFTER_CLOSE' => ['Bill changed after it closed', 'transaction', 'review',
            'A bill was reopened, or its lines or values changed while it stayed closed (seen by the bounded re-read of recently closed bills). The time shown is when the portal first observed the change, not when it was made. Nothing is corrected or backdated, and kitchen work already recorded is not changed; a supervisor decides what it was. Never cleared automatically.'],
        'COL_KITCHEN_STREAM_DELAYED' => ['Kitchen records arriving late', 'coverage', 'warning',
            'Kitchen records are arriving later than their orders for everyone (a shared delay, measured from linked records or from no records at all while orders continue). Missing-record findings wait for verification for that delay, at most the escalation limit beyond the grace period, and are then raised. One finding for the whole kitchen, not one per item; it clears by itself when the delay is over.'],
        'COL_COLLECTOR_STALE' => ['Collector not running', 'coverage', 'error',
            'No successful collection for longer than the coverage limit. Monitoring is currently not reliable.'],
        'BURST' => ['Burst of exceptions', 'burst', 'error',
            'Many exceptions of one type that happened in a short time (grouped by when they happened, not when they were found). This usually means a collector, Quinos or configuration problem rather than separate failures.'],
        'BILL_INCIDENT' => ['Bill incident: items without kitchen records', 'transaction', 'warning',
            'Two or more missing-record findings on one bill that happened close together (one incident). Lists the items, the modifiers that follow them and the save batches; every line keeps its own finding and status, and a decision here changes none of them. Separate incidents on the same bill are kept apart.'],
    ];

    /** Suggested investigation steps for each code (shown with every finding unless a finding has its own). */
    public const STEPS = [
        'TXN_EXPECTED_NOT_OBSERVED' => ['Open the bill in Order Investigation and check the timeline around the send.',
            'Ask the station whether the item was prepared from the paper ticket.', 'Check for a later kitchen record on a related bill (transfer or merge).'],
        'TXN_PROBABLE_NOT_OBSERVED' => ['Open the bill in Order Investigation and check the timeline around the send.',
            'Check the kitchen records written around the same time from the same terminal.', 'Ask the station whether the item was prepared.'],
        'TXN_POSSIBLE_NOT_OBSERVED' => ['Check whether the item was routed to Kitchen Display at that time (Routing diagnostics, change history).',
            'Check whether the sending terminal was restarted after the last configuration change.', 'Ask the station whether the item arrived.'],
        'TXN_SALES_LINE_ORPHANED' => ['Look the line up in Quinos (Back Office) by its sales line id: find whether its bill was voided, deleted or never saved.',
            'Ask the terminal\'s cashier what happened to the order at that time.', 'Resolve as "Cannot determine" when the bill cannot be found; nothing is counted as missing.'],
        'TXN_UNLOGGED_MOVE_CANDIDATE' => ['Open both bills in Order Investigation and compare their timelines.',
            'Ask the cashier whether the bills were merged or moved.', 'Resolve as "Configuration is intended" or "Cannot determine"; nothing is linked automatically.'],
        'TXN_KITCHEN_LINE_MOVED_OUT' => ['Open the bill in Order Investigation: the transfer is on its timeline.', 'Find the bill the item went to (same table or a split bill) if the kitchen work needs to be traced.'],
        'ROUTING_PREVIOUS_IN_USE' => ['Restart the listed POS terminals so they load the current configuration.', 'Confirm the change was intended.'],
        'CFG_LEGACY_PRINTER_ROUTED' => ['With the Quinos administrator, decide whether the listed items should still route to the legacy printer (a Quinos change, outside the portal).',
            'Or reclassify the printer if it is not legacy.'],
        'ROUTING_LEGACY_PRINTER_ACTIVITY' => ['Open the listed records in Order Investigation and check which item and terminal sent them.',
            'With the Quinos administrator, remove the legacy printer from the item routing or restart the terminal (a Quinos change, outside the portal).',
            'Or reclassify the printer if it is still in use.'],
        'TXN_GROUP_SHORT' => ['Compare the bill\'s repeated lines with the kitchen records in Order Investigation.', 'Ask the station how many were prepared.'],
        'TXN_DUPLICATE_KITCHEN_RECORD' => ['Check whether the item was sent twice (reprint or re-send) in the timeline.', 'Ask the station whether it was prepared twice.'],
        'TXN_QUANTITY_MISMATCH' => ['Compare quantities at send time with later voids in the cancellation history.'],
        'TXN_LINK_LOW_CONFIDENCE' => ['Review the candidates on the exception and confirm or reject the match.'],
        'TXN_KITCHEN_LINE_UNLINKED' => ['Check whether it was a test record.', 'Look for the item on another bill at the same table.'],
        'TXN_SOURCE_REMOVED_UNEXPECTEDLY' => ['Ask whether someone cleared kitchen orders in Quinos.', 'Use the local copy shown on the bill.'],
        'TXN_ROUTING_UNCERTAIN' => ['Open Routing diagnostics for the item and compare its routing history around the send time.',
            'Check the Quinos administrator\'s change notes for that time.', 'Ask the station whether the item arrived.'],
        'ROUTING_CAUSE' => ['Review the listed exceptions together: fix or confirm the configuration cause once.',
            'Resolve each child exception separately; resolving this group does not change them.'],
        'ROUTING_STATION_UNRESOLVED' => ['Compare the station text with the printer names in Printer inventory (exact spelling and spaces).',
            'Ask the Quinos administrator whether a printer was renamed.', 'Rename printers so that no name is part of another.'],
        'ROUTING_NAME_SUBSTRING' => ['Check whether either printer is used on a Quinos station screen.', 'Ask the Quinos administrator to give the printers distinct names.'],
        'ROUTING_NAME_CONCAT_COLLISION' => ['Ask the Quinos administrator to rename the printer so no name equals others written together.'],
        'ROUTING_NAME_WHITESPACE' => ['Confirm the spaces are intended; if not, ask the Quinos administrator to remove them.'],
        'ROUTING_DUPLICATE_NAME' => ['Ask the Quinos administrator to give each printer a unique name.'],
        'ROUTING_UNMAPPED_PRINTER' => ['Assign the printer to a station in Station Management (a draft first), or assign it with role Ignore.'],
        'ROUTING_KDS_INACTIVE' => ['Confirm with the Quinos administrator whether the printer should still receive kitchen records.'],
        'CFG_NO_KDS_PRINTER' => ['Decide whether these items should reach the station\'s Kitchen Display (gate G2).',
            'If yes, the Quinos administrator assigns the Kitchen Display printer in Printer 1-4; if not, add a no-preparation rule or change the station mapping.'],
        'CFG_KDS_ONLY_SLOT_5_6' => ['Ask the Quinos administrator to move the Kitchen Display printer into Printer 1-4.'],
        'CFG_KDS_WRONG_STATION' => ['Check the station mapping of both printers in Station Management.', 'Confirm with the kitchen which station prepares the items.'],
        'CFG_ONLY_INACTIVE_PRINTERS' => ['Check with the kitchen whether these items still print paper tickets.', 'Ask the Quinos administrator whether the printers are retired.'],
        'CFG_NO_PRINTER_NOT_EXCLUDED' => ['Review the items in Routing diagnostics.', 'Add a no-preparation rule for items never prepared, or ask the Quinos administrator to assign a printer.'],
        'CFG_MODIFIER_OWN_ROUTING' => ['Confirm the separate kitchen line is intended for this modifier.'],
        'CFG_SLOTS_FULL' => ['Keep in mind when planning a Kitchen Display printer for these items.'],
        'CFG_PRINTER_UNKNOWN_REF' => ['Ask the Quinos administrator whether the printer was deleted, and reassign the items.'],
        'CFG_PRINTER_NO_TERMINAL' => ['Check with the kitchen whether tickets for these items print anywhere.', 'Ask the Quinos administrator to add the printer to the order terminals, or reassign the items.'],
        'CFG_SNAPSHOT_STALE' => ['Check System Health: is the collector running and reading the configuration?'],
        'WF_ACK_OVERDUE' => ['Open the station on the Live Kitchen Monitor: is its screen on, connected and watched?',
            'Ask the station whether the order was prepared from the paper ticket (paper stays the production system).',
            'Open the bill in Order Investigation to check the kitchen records, voids and later sends.'],
        'MONITOR_CAUSE' => ['Check the station screen and its connection first, then review the listed orders.',
            'Resolve each order separately; resolving this group does not change them.'],
        'TXN_VOID_AFTER_SEND' => ['Open the bill in Order Investigation: the station stages show whether each station saw the cancellation.',
            'If a station had already started, see the related cancellation-after-preparation exception.'],
        'WF_VOID_AFTER_PREP_START' => ['Ask the station what happened to the prepared portions.', 'Record the decision (reused, given away, discarded) in a note; the portal does not classify waste.'],
        'WF_CANCEL_NOTICE_UNACKNOWLEDGED' => ['Tell the station about the cancellation now (screen or in person).', 'Check that the station screen is on and watched.'],
        'WF_PREP_OVERDUE' => ['Ask the station about the order.', 'Review the preparation threshold if it does not fit this item.'],
        'WF_PROGRESS_QUANTITY_INCONSISTENT' => ['Compare the recorded portions with the quantity in Order Investigation.', 'Correct the progress on the monitor (supervisor correction, with a reason).'],
        'WF_SOURCE_IDENTITY_UNCERTAIN' => ['Check the transfer, merge or split in Order Investigation (activity log, bill relations).',
            'Confirm with the station which order the prepared portions belong to; correct or resolve the review on the monitor.'],
        'WF_VOID_UNATTRIBUTED' => ['Open the bill in Order Investigation and compare the void sends with the sales lines.', 'Ask the station whether it stopped the item.'],
        'WF_QUANTITY_INCREASED' => ['Open the bill in Order Investigation and compare the sales-line quantity with the kitchen sends.',
            'Ask the station whether it was told about the extra portions; if not, send them from Quinos (the portal never adds them).'],
        'WF_MODIFIER_AMBIGUOUS' => ['Ask the cashier which of the repeated modifiers was cancelled.', 'Tell the station in person; the card is not changed.'],
        'WF_MODIFIER_TRUNCATED' => ['Check the full modifier list on the bill in Quinos.', 'Tell the station in person whether this modifier applies; the card is not changed.'],
        'TXN_VOID_NOT_OBSERVED' => ['Open the bill in Order Investigation: the station stages and paper evidence show what can be seen.',
            'Ask the station whether it was told about the cancellation (paper void slip, screen or in person). No action is needed if it was.'],
        'EXPO_PROGRESS_UNAVAILABLE' => ['Open the send on the Expo coordination view and check which line has no active station.',
            'Ask the kitchen which station prepares it; fix the station mapping or reactivate the station (new work only: nothing is moved).'],
        'EXPO_READINESS_CONFLICT' => ['Resolve the review on the Live Kitchen Monitor (supervisor correction, with a reason).',
            'Confirm at the pass which bill and quantity the ready portions belong to before releasing them.'],
        'EXPO_COORDINATION_INCOMPLETE' => ['Ask the pass and the station whether the work was served, still being prepared or cancelled.',
            'Record what happened in a note; correct the station progress on the monitor if it was done without being recorded.'],
        'SERVICE_AWAITING_COLLECTION' => ['Open the Expo collection view and check whether the food is still at the pass.', 'Ask a runner to collect it, or ask the station whether it was cancelled.'],
        'SERVICE_AWAITING_DELIVERY' => ['Ask the runner who collected it (runner page or Order Investigation) whether it was served.', 'Record the service, or return it to the pass.'],
        'SERVICE_CANCELLED_AFTER_COLLECTION' => ['Ask the runner who holds it to return it to the pass.', 'Decide at the pass whether the returned food is withdrawn (it is not delivered again without a confirmation).'],
        'SERVICE_CANCELLED_AFTER_SERVICE' => ['Open the bill in Order Investigation: compare the void with the service time.', 'Resolve the service review with a reason once checked.'],
        'SERVICE_DESTINATION_CONFLICT' => ['Check the bill movement in Order Investigation (transfer, merge, split).', 'Tell the runner where the food goes; nothing is redirected automatically.'],
        'SERVICE_INCORRECT_DELIVERY' => ['Talk to the runner and the guest; record what happened in a note.', 'Resolve the service review (supervisor) once settled.'],
        'SERVICE_RETURN_REVIEW' => ['Check the returned food at the pass.', 'Confirm it fit to deliver again, or withdraw it (supervisor, with a reason).'],
        'SERVICE_PROVISIONAL_RECORD' => ['Once collection from Quinos is current, open the bill in Order Investigation and check for cancellations or bill moves since the food was taken.', 'Resolve the service review (supervisor) with what was found; the record stays labelled provisional.'],
        'SERVICE_QUANTITY_INCONSISTENT' => ['Compare the service history of the item in Order Investigation.', 'Correct the service record (supervisor, with a reason).'],
        'COL_COVERAGE_GAP' => ['Check System Health for the cause of the gap.', 'Treat missing records in the gap as cannot be assessed.'],
        'TXN_CHANGED_AFTER_CLOSE' => ['Open the bill in Order Investigation and compare the changes with the payment.', 'Ask the cashier whether the bill was corrected after payment.',
            'Check any kitchen work on the changed lines: it is not changed automatically.'],
        'COL_KITCHEN_STREAM_DELAYED' => ['Ask a station whether tickets are reaching the Kitchen Display on time.', 'Check System Health for the collector and Quinos connection.',
            'Items still waiting are raised on their own when the verification time ends.'],
        'COL_COLLECTOR_STALE' => ['Check System Health and the collector logs.'],
        'BURST' => ['Check System Health and recent configuration changes before working the individual exceptions.'],
        'BILL_INCIDENT' => ['Open the bill in Order Investigation: the save batches and the kitchen sends are on its timeline.',
            'Ask the terminal\'s cashier and the station whether the items were prepared; record the outcome on each line.'],
        'INCIDENT' => ['Open the suggested records and accept those that belong to the report.', 'Ask the reporter and the station for details; add notes.'],
    ];

    /** @return list<string> */
    public static function steps(string $code): array
    {
        return self::STEPS[str_starts_with($code, 'INCIDENT_') ? 'INCIDENT' : $code] ?? [];
    }

    public const SEVERITIES = ['error' => 'Error', 'warning' => 'Warning', 'review' => 'Review', 'info' => 'Info'];

    public const STATUSES = [
        'open' => 'Open', 'investigating' => 'Investigating', 'confirmed' => 'Confirmed',
        'rejected' => 'Rejected', 'resolved' => 'Resolved', 'auto_cleared' => 'AutoCleared',
    ];

    public const ACTIVE = ['open', 'investigating', 'confirmed'];
    public const CLOSED = ['rejected', 'resolved', 'auto_cleared'];

    /** Parents that only group other exceptions; they are not counted as exceptions themselves. */
    public const GROUP_CODES = ['BURST', 'ROUTING_CAUSE', 'MONITOR_CAUSE', 'BILL_INCIDENT'];

    /**
     * Phase 6C.2B: findings that are uncertain by definition (the routing or the bill at send time is not known).
     * A burst of them keeps their own severity and says so: it is never shown as a confirmed failure.
     */
    public const UNCERTAIN_CODES = ['TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_UNLOGGED_MOVE_CANDIDATE', 'TXN_SALES_LINE_ORPHANED'];

    /**
     * Staff transitions: target => [allowed from statuses, permission level, reason required].
     * 'work' = kitchen.exceptions.work, 'decide' = kitchen.exceptions.decide (supervisor).
     * auto_cleared is set by the system only (from open).
     */
    public const TRANSITIONS = [
        'investigating' => [['open'], 'work', false],
        'confirmed' => [['investigating'], 'decide', false],
        'rejected' => [['open', 'investigating'], 'decide', true],
        'resolved' => [['investigating', 'confirmed'], 'decide', true],
        'open' => [['resolved', 'rejected', 'auto_cleared'], 'decide', true],   // reopen
    ];

    public const RESOLUTION_REASONS = [
        'late_sync' => 'Late sync (record arrived later)',
        'prepared_from_paper' => 'Prepared from the paper ticket',
        'not_required' => 'Not required (no preparation)',
        'config_corrected' => 'Configuration corrected',
        'config_intended' => 'Configuration is intended',
        'pos_operator_error' => 'POS operator error',
        'printer_fault' => 'Printer fault',
        'paper_ticket_lost' => 'Paper ticket lost',
        'item_voided' => 'Item voided',
        'duplicate_prepared' => 'Duplicate prepared',
        'test_transaction' => 'Test transaction',
        'removed_by_quinos_cleanup' => 'Removed by Quinos cleanup',
        'recovered' => 'Recovered (cites a handed-off recovery attempt)',
        'inconclusive' => 'Inconclusive: insufficient evidence',
        'cannot_determine' => 'Cannot determine',
        'other' => 'Other',
    ];

    /** Resolution reasons that need a note in any case. */
    public const NOTE_REQUIRED_REASONS = ['other', 'cannot_determine', 'recovered', 'inconclusive'];

    /**
     * Phase 6E.4B.1 (Part A): reasons kept for closures made before, never offered again. "Cannot determine" became
     * "Inconclusive: insufficient evidence", which also records the four separate facts below. Old closures keep their
     * reason and label: they were not made under the new rules, so they are not relabelled.
     */
    public const RETIRED_RESOLUTIONS = ['cannot_determine'];

    /**
     * Phase 6E.4B.1 (Part A): what each resolution reason says. A closure names one reason; the Exception page shows four
     * separate facts: the technical finding (from the integrity check, never changed by a closure), the operational outcome
     * staff reported, the root cause, and the closure itself. Every reason closes with status Resolved, which keeps the
     * finding counted as missing in Analytics; only Rejected (not a problem) and AutoCleared leave that count.
     *   root_cause     the reason names the cause
     *   operational    the reason names what happened at the station or with the guest; the cause stays not recorded
     *   finding_review the reason says the finding needs no further action (record arrived later, not required, ...)
     *   undetermined   closed without a determination
     */
    public const RESOLUTION_FACETS = [
        'late_sync' => 'finding_review', 'not_required' => 'finding_review', 'config_intended' => 'finding_review',
        'item_voided' => 'finding_review', 'test_transaction' => 'finding_review', 'removed_by_quinos_cleanup' => 'finding_review',
        'config_corrected' => 'root_cause', 'pos_operator_error' => 'root_cause', 'printer_fault' => 'root_cause', 'paper_ticket_lost' => 'root_cause',
        'prepared_from_paper' => 'operational', 'duplicate_prepared' => 'operational', 'recovered' => 'operational',
        'inconclusive' => 'undetermined', 'cannot_determine' => 'undetermined',
        'other' => 'other',
    ];

    public const RESOLUTION_FACET_LABELS = [
        'root_cause' => 'Root cause identified', 'operational' => 'Operational outcome', 'finding_review' => 'Finding reviewed',
        'undetermined' => 'No determination', 'other' => 'Other',
    ];

    /** @return array<string, array<string, string>> facet label => [code => label], the reasons a supervisor may choose now */
    public static function resolutionChoices(): array
    {
        $out = [];
        foreach (self::RESOLUTION_FACET_LABELS as $facet => $label) {
            foreach (self::RESOLUTION_FACETS as $code => $f) {
                if ($f === $facet && ! in_array($code, self::RETIRED_RESOLUTIONS, true)) {
                    $out[$label][$code] = self::RESOLUTION_REASONS[$code];
                }
            }
        }

        return $out;
    }

    public const INCIDENT_CATEGORIES = [
        'missing_item' => 'Item never arrived',
        'late_item' => 'Item late',
        'wrong_item' => 'Wrong item prepared',
        'duplicate_prepared' => 'Item prepared twice',
        'wrong_station' => 'Wrong station',
        'paper_ticket_missing' => 'Paper ticket missing',
        'paper_ticket_unreadable' => 'Paper ticket unreadable',
        'printer_fault' => 'Printer fault',
        'screen_fault' => 'Screen fault',
        'other' => 'Other',
    ];

    public const EVIDENCE_CLASSES = [
        'confirmed' => ['Confirmed', 'Directly recorded evidence'],
        'inferred' => ['Inferred', 'Derived from recorded evidence by a versioned rule'],
        'uncertain' => ['Uncertain', 'Ambiguous or insufficient matching evidence'],
        'outside_coverage' => ['Outside coverage', 'The collector was not reliably monitoring this period'],
        'unavailable' => ['Unavailable', 'The source does not provide this information'],
    ];

    public const ORIGINS = ['integrity_check' => 'Integrity check', 'collector' => 'Collector', 'manual' => 'Staff report', 'system' => 'System grouping'];

    public static function title(string $code): string
    {
        if (str_starts_with($code, 'INCIDENT_')) {
            return 'Staff report: ' . (self::INCIDENT_CATEGORIES[strtolower(substr($code, 9))] ?? 'Incident');
        }

        return self::CODES[$code][0] ?? $code;
    }

    public static function explanation(string $code): ?string
    {
        return self::CODES[$code][3] ?? null;
    }

    /** @return list<string> codes a person can filter by (incidents included) */
    public static function filterCodes(): array
    {
        $codes = array_keys(self::CODES);
        foreach (array_keys(self::INCIDENT_CATEGORIES) as $c) {
            $codes[] = 'INCIDENT_' . strtoupper($c);
        }

        return $codes;
    }
}
