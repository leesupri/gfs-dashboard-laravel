<?php

namespace App\Services\Kitchen\Analytics;

use InvalidArgumentException;

/**
 * Optional filters of a cohort calculation (Phase 6C.2, analytics-architecture.md, section 15). They are applied INSIDE
 * the calculation, to the facts, never to its results:
 *
 *  - order type (send level): the type Quinos recorded on the kitchen send (kitchen_source_orders.type), exactly as
 *    recorded; NOT_RECORDED selects sends with no type. A send that does not match is not part of the cohort;
 *  - service workflow (item level): the RECORDED service mode of the item (full, direct, takeaway), or NOT_RECORDED;
 *  - department (item level): tbl_sales_lines.department of the item's linked sales line, as snapshotted, when it is a
 *    genuine department (P8: a transfer remark Quinos wrote into the column is "Department unavailable", never matched);
 *  - category (item level): the Quinos category of the item in the routing snapshot in force at send
 *    (kitchen_sales_line_snapshots.routing_snapshot_id -> kitchen_item_routing_snapshots.category_id).
 *
 * An item-level filter keeps only the matching items; a send with none left is not part of the cohort, exactly as a
 * station scope drops what the viewer cannot see. An item with no linked sales line has no department or category, so
 * it never matches those filters (it is not guessed). The station filter is not here: it narrows the station SCOPE
 * (KitchenMetrics option 'scope'), so it can never widen what a viewer may see.
 *
 * Under an item-level filter, the whole-kitchen figures that cannot be attributed to items (follower and void-send
 * lines, sends without a send time or a business date) are null, as under a scope.
 */
final class AnalyticsFilter
{
    public const NOT_RECORDED = '__not_recorded__';

    public const SERVICE_MODES = ['full', 'direct', 'takeaway', self::NOT_RECORDED];

    /**
     * @param list<string>|null $orderTypes
     * @param list<string>|null $serviceModes
     * @param list<string>|null $departments
     * @param list<int>|null $categories
     */
    public function __construct(
        public readonly ?array $orderTypes = null,
        public readonly ?array $serviceModes = null,
        public readonly ?array $departments = null,
        public readonly ?array $categories = null,
    ) {
        foreach ($serviceModes ?? [] as $m) {
            if (! in_array($m, self::SERVICE_MODES, true)) {
                throw new InvalidArgumentException("Unknown service workflow {$m}.");
            }
        }
    }

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->orderTypes === null && ! $this->restrictsItems();
    }

    /** Does the filter keep only some items of a send (so item-level whole-kitchen figures cannot be attributed)? */
    public function restrictsItems(): bool
    {
        return $this->serviceModes !== null || $this->departments !== null || $this->categories !== null;
    }

    public function needsCategory(): bool
    {
        return $this->categories !== null;
    }

    /** Does a send with this recorded order type belong to the filtered cohort? */
    public function matchesOrderType(?string $type): bool
    {
        if ($this->orderTypes === null) {
            return true;
        }
        $type = $type === null ? '' : trim($type);

        return $type === '' ? in_array(self::NOT_RECORDED, $this->orderTypes, true) : in_array($type, $this->orderTypes, true);
    }

    /** Does an item with these recorded attributes belong to the filtered cohort? */
    public function matchesItem(?string $serviceMode, ?string $department, ?int $category): bool
    {
        if ($this->serviceModes !== null && ! in_array($serviceMode ?? self::NOT_RECORDED, $this->serviceModes, true)) {
            return false;
        }
        // a department that is not a genuine recorded one (a transfer remark in the column) matches no department filter;
        // the item stays in every unfiltered total
        $department = \App\Services\Kitchen\Privacy\QuinosText::genuineDepartment($department);
        if ($this->departments !== null && ($department === null || ! in_array($department, $this->departments, true))) {
            return false;
        }

        return $this->categories === null || ($category !== null && in_array($category, $this->categories, true));
    }

    /** @return array<string, list<string|int>> the active filters, for every result and heading */
    public function describe(): array
    {
        return array_filter(['order_type' => $this->orderTypes, 'service_mode' => $this->serviceModes, 'department' => $this->departments,
            'category' => $this->categories], static fn ($v) => $v !== null);
    }
}
