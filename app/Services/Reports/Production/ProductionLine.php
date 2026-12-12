<?php

namespace App\Services\Reports\Production;

/**
 * Classification and costing of one Quinos production line (tbl_production_lines), as Quinos 7 stores it:
 *
 *  - A line with no parent_id is an OUTPUT (product) line; a line with a parent_id is an INGREDIENT line of
 *    that product line. Lines are never nested deeper, and a parent is always in the same production
 *    (checked on the data). The type comes from this relationship, never from the quantity sign.
 *  - Every line quantity is in the line item's RECIPE unit. Ingredient consumption is stored negative;
 *    a positive ingredient line is an addition entered by hand (it adds stock and lowers the product cost).
 *  - Ingredient unitCost: the ingredient's cost per INVENTORY unit, recorded when the line was entered.
 *    Output unitCost: the product's cost per RECIPE unit, recorded when the production was saved.
 *  - Quinos stores no conversion factor with the transaction. Anything that needs one (inventory quantities,
 *    ingredient cost) uses the item's CURRENT inventoryToRecipeConversion and is an estimate if that factor
 *    has changed since. Output value (quantity × unitCost) needs no conversion and is the recorded value.
 *
 * Nothing here substitutes today's averageCost for a recorded unitCost, and a value that cannot be
 * calculated is null, never 0.
 */
final class ProductionLine
{
    public const OUTPUT = 'output';
    public const INGREDIENT = 'ingredient';

    public const TYPES = [
        self::OUTPUT     => 'Output (finished product)',
        self::INGREDIENT => 'Ingredient',
    ];

    /** Data-quality flags: key => label. */
    public const FLAGS = [
        'positive_ingredient' => 'Ingredient added back (positive quantity)',
        'negative_output'     => 'Negative output quantity',
        'zero_quantity'       => 'Zero quantity',
        'zero_cost'           => 'Recorded unit cost is zero',
        'negative_cost'       => 'Recorded unit cost is negative',
        'invalid_conversion'  => 'Inventory-to-recipe conversion missing or not positive',
        'missing_item'        => 'Item not found in Quinos',
    ];

    /**
     * @param  array{parent_id: mixed, quantity: mixed, unit_cost: mixed, conversion: mixed, item_exists?: bool}  $line
     * @return array{type: string, quantity: float, readable: float, inventory_quantity: ?float, unit_cost: float,
     *               cost_basis: string, extended: ?float, estimated: bool, flags: list<string>}
     */
    public static function evaluate(array $line): array
    {
        $type = $line['parent_id'] === null ? self::OUTPUT : self::INGREDIENT;
        $qty = (float) $line['quantity'];
        $unitCost = (float) $line['unit_cost'];
        $c = $line['conversion'] === null ? null : (float) $line['conversion'];
        $validConversion = $c !== null && $c > 0;
        $itemExists = $line['item_exists'] ?? true;

        // Readable quantity: produced for output lines, consumed for ingredient lines (positive = consumption).
        $readable = $type === self::OUTPUT ? $qty : -$qty;

        $flags = self::flags($type, $qty, $unitCost, $validConversion, $itemExists);

        if ($type === self::OUTPUT) {
            // Recorded: quantity (recipe units) × unitCost (per recipe unit).
            $extended = $qty * $unitCost;
            $estimated = false;
            $basis = 'per recipe unit';
        } else {
            // Recipe quantity ÷ inventory-to-recipe conversion × recorded inventory unit cost.
            $extended = $validConversion ? $readable * $unitCost / $c : null;
            $estimated = true;
            $basis = 'per inventory unit';
        }

        return [
            'type'               => $type,
            'quantity'           => $qty,
            'readable'           => $readable,
            'inventory_quantity' => $validConversion ? $readable / $c : null,
            'unit_cost'          => $unitCost,
            'cost_basis'         => $basis,
            'extended'           => $extended,
            'estimated'          => $estimated,
            'flags'              => $flags,
        ];
    }

    /** @return list<string> */
    private static function flags(string $type, float $qty, float $unitCost, bool $validConversion, bool $itemExists): array
    {
        $flags = $itemExists ? [] : ['missing_item'];
        if ($qty == 0.0) {
            $flags[] = 'zero_quantity';
        } elseif ($type === self::INGREDIENT && $qty > 0) {
            $flags[] = 'positive_ingredient';
        } elseif ($type === self::OUTPUT && $qty < 0) {
            $flags[] = 'negative_output';
        }
        if ($unitCost == 0.0) {
            $flags[] = 'zero_cost';
        } elseif ($unitCost < 0) {
            $flags[] = 'negative_cost';
        }
        if (!$validConversion) {
            $flags[] = 'invalid_conversion';
        }

        return $flags;
    }

    /** Labels for a list of flag keys. @return list<string> */
    public static function flagLabels(array $flags): array
    {
        return array_values(array_map(fn ($f) => self::FLAGS[$f] ?? $f, $flags));
    }

    /** Does this evaluated line have a quantity but no usable recorded cost (zero/negative, or no item)? */
    public static function lacksCost(array $e): bool
    {
        return $e['quantity'] != 0.0 && array_intersect($e['flags'], ['zero_cost', 'negative_cost', 'missing_item']) !== [];
    }

    /**
     * How far the recorded output total and the recalculated ingredient total can be trusted, and what their
     * difference means. A total is incomplete when any line in it has a quantity but no usable cost (or, for
     * ingredients, no valid conversion); then the totals are lower bounds and the difference is not a check.
     * A product line with no ingredient lines at all also leaves the ingredient side incomplete (its value has
     * nothing to be compared with). Agreement within tolerance is not proof that every record is right:
     * ingredient cost uses today's conversions (an estimate) and offsetting errors cancel out.
     *
     * @return array{status: string, outputComplete: bool, ingredientComplete: bool, difference: ?float, message: string}
     */
    public static function reconciliation(?float $output, ?float $ingredients, int $outputIncomplete, int $ingredientIncomplete,
        int $productsWithoutIngredients = 0): array
    {
        $outputComplete = $outputIncomplete === 0;
        $ingredientComplete = $ingredientIncomplete === 0 && $productsWithoutIngredients <= 0;
        $difference = $output !== null && $ingredients !== null ? $output - $ingredients : null;

        if ($output === null && $ingredients === null) {
            [$status, $message] = ['none', 'No costed production lines in this selection.'];
        } elseif (!$outputComplete || !$ingredientComplete) {
            $parts = array_filter([
                $outputComplete ? null : $outputIncomplete . ' output line(s) without a usable recorded cost',
                $ingredientIncomplete > 0 ? $ingredientIncomplete . ' ingredient line(s) without a usable cost or conversion' : null,
                $productsWithoutIngredients > 0 ? $productsWithoutIngredients . ' product line(s) with no ingredient lines' : null,
            ]);
            [$status, $message] = ['incomplete', 'Incomplete: ' . implode('; ', $parts)
                . '. The totals leave those lines out, so they are not complete and their difference is not a check.'];
        } elseif (self::reconciles($output, $ingredients)) {
            [$status, $message] = ['agrees', 'Within tolerance (Rp 1 or 0.1 %). The ingredient total is an estimate at today\'s conversions;'
                . ' agreement does not prove every record is correct.'];
        } else {
            [$status, $message] = ['differs', 'The recorded output value differs from the ingredient cost at today\'s conversions:'
                . ' a conversion changed since, or a record was edited after saving.'];
        }

        return compact('status', 'outputComplete', 'ingredientComplete', 'difference', 'message');
    }

    /**
     * Does a product line's recorded value agree with its ingredient lines valued with today's conversions?
     * Quinos computed the product unitCost from the same lines, so a difference means a conversion factor
     * changed since, or the record was edited after saving. Tolerance: Rp 1 or 0.1 %, whichever is larger.
     */
    public static function reconciles(?float $outputValue, ?float $ingredientCost): ?bool
    {
        if ($outputValue === null || $ingredientCost === null) {
            return null;
        }

        return abs($outputValue - $ingredientCost) <= max(1.0, abs($outputValue) * 0.001);
    }
}
