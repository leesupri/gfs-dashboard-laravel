<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 6C.2C: a portal routing rule (item or category, optionally one printer) on top of the station printer
 * mapping. Keys are Quinos ids; names are reference copies. See RoutingRules for how rules are resolved.
 *
 * Phase 6C.2F: action "add" (a station in addition to the printer's), a responsibility (preparation or information
 * only) and an optional order type, once 2027_01_02_000001 has run (RoutingRules::responsibilityReady()).
 */
class RoutingRule extends KitchenModel
{
    public const SCOPES = ['item' => 'Item', 'category' => 'Category'];

    /** action => [label, what it does] */
    public const ACTIONS = [
        'station' => ['Route to station', 'Kitchen lines go to the chosen portal station instead of the station of their printer.'],
        'add' => ['Also route to station', 'Kitchen lines go to the chosen portal station as well as the station of their printer (Phase 6C.2F).'],
        'exclude' => ['Exclude', 'No station work is created. Missing-record detection is unchanged (use a no-preparation rule for that).'],
        'follow_parent' => ['Follow parent', 'A modifier line joins the stations of its parent line and is never counted as its own item.'],
        'instruction' => ['Instruction', 'Shown with its parent line as an instruction, never counted as an item.'],
    ];

    /** Actions that name a station. */
    public const STATION_ACTIONS = ['station', 'add'];

    /** responsibility => [label, what it means] (Phase 6C.2F) */
    public const RESPONSIBILITIES = [
        'preparation' => ['Preparation required', 'The station prepares its part and records its own progress; Expo waits for it.'],
        'information' => ['Information only', 'Shown at the station for reference. Never blocks Expo, raises no overdue alert and records no preparation.'],
    ];

    public const STATES = ['draft' => 'Draft', 'applied' => 'In force', 'ended' => 'Ended', 'discarded' => 'Discarded'];

    /**
     * preparation unless the rule says information (rules written before 2027_01_02_000001 are preparation). Read from the
     * raw attributes: without the column, getAttribute('responsibility') would look for a relation of that name.
     */
    public function givenResponsibility(): string
    {
        return ($this->attributes['responsibility'] ?? null) === 'information' ? 'information' : 'preparation';
    }

    /** The order type the rule is limited to, trimmed; null for any (and always null before 2027_01_02_000001). */
    public function orderType(): ?string
    {
        $t = trim((string) ($this->attributes['order_type'] ?? ''));

        return $t === '' ? null : $t;
    }

    protected $table = 'kitchen_routing_rules';

    protected $casts = ['valid_from' => 'datetime', 'valid_to' => 'datetime', 'end_pending' => 'boolean', 'version' => 'integer'];

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }

    /** "Category Gelato (#12) on printer #2 "BILL PRINTER" → Gelato Bar" */
    public function label(): string
    {
        $subject = $this->scope === 'item' ? "item #{$this->quinos_item_id}" : "category #{$this->quinos_category_id}";
        $subject = ucfirst(($this->subject_name !== null && $this->subject_name !== '' ? ($this->scope === 'item' ? 'item ' : 'category ') . '"' . $this->subject_name . '" (#'
            . ($this->scope === 'item' ? $this->quinos_item_id : $this->quinos_category_id) . ')' : $subject));
        $printer = $this->quinos_printer_id !== null ? ' on printer #' . $this->quinos_printer_id . ($this->printer_name !== null ? ' "' . $this->printer_name . '"' : '') : ' on any printer';
        $printer .= $this->orderType() !== null ? ', order type "' . $this->orderType() . '"' : '';
        $info = $this->givenResponsibility() === 'information' ? ' (information only)' : '';
        $action = match ($this->action) {
            'station' => ' → ' . ($this->station?->name ?? "station #{$this->station_id}") . $info,
            'add' => ' → also ' . ($this->station?->name ?? "station #{$this->station_id}") . $info,
            'exclude' => ': exclude',
            'follow_parent' => ': follow parent',
            'instruction' => ': instruction',
            default => ': ' . $this->action,
        };

        return $subject . $printer . $action;
    }
}
