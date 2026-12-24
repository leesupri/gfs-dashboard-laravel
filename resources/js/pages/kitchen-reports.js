// resources/js/pages/kitchen-reports.js
//
// Kitchen Reports (Phase 6C.3, docs/kitchen-operations/phase6c3-implementation.md): client-side sorting of a report's
// secondary tables. The main table of each report is sorted and paged on the server (it can be long); the secondary
// tables are small breakdowns already complete on the page, so they sort in place. No request, no polling.
//
// Each cell carries its sort value in data-sort (a number, or text). An unavailable value (empty data-sort) always
// sorts last, in both directions: "Not available" is never ordered as if it were zero.

export default function registerKitchenReports(Alpine) {
    Alpine.data("kitchenReportTable", () => ({
        col: null,
        dir: 1,
        sort(index) {
            this.dir = this.col === index ? -this.dir : 1;
            this.col = index;
            const body = this.$root.querySelector("tbody");
            if (!body) return;
            const value = (row) => {
                const cell = row.children[index];
                const raw = cell ? cell.dataset.sort ?? cell.textContent.trim() : "";
                if (raw === "") return null;
                const n = Number(raw);
                return Number.isFinite(n) && raw.trim() !== "" ? n : raw.toLowerCase();
            };
            const rows = Array.from(body.querySelectorAll(":scope > tr"));
            rows.sort((a, b) => {
                const x = value(a);
                const y = value(b);
                if (x === null || y === null) return (x === null) - (y === null);
                const c = typeof x === "number" && typeof y === "number" ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
                return c * this.dir;
            });
            rows.forEach((r) => body.appendChild(r));
        },
        ariaSort(index) {
            return this.col !== index ? "none" : this.dir === 1 ? "ascending" : "descending";
        },
    }));
}
