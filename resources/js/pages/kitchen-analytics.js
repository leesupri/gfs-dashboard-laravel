// resources/js/pages/kitchen-analytics.js
//
// Kitchen Analytics dashboard charts (docs/kitchen-operations/phase6c2-implementation.md). Draws ONLY what the server
// put in the page's JSON payload (#kitchen-analytics-data): every number is a KitchenMetrics figure, and a section the
// viewer may not see is not in the payload at all. Nothing is calculated here except unit conversion for display
// (seconds to minutes on duration axes) and the choice of statistic (average, median, P90, P95 are all computed by the
// server; the control only selects one of them). No polling: the page is refreshed by the viewer.
//
// Chart.js comes from the same CDN build as the Dashboard (window.Chart). The animation defaults are CHANGED, never
// replaced (the v1.1.4 fix: replacing Chart.defaults.animation dropped its `type` and froze every chart), and turned
// off under prefers-reduced-motion. Each canvas is drawn once; an existing chart on it is destroyed first.

const P = {
    green: '#527C42', teal: '#4E8A7C', blue: '#427B91', amber: '#B88632', red: '#A64B36', purple: '#7D6A9A',
    slate: '#7F8A7A', lime: '#8FA65A', orange: '#C07A3C', pink: '#B0647A',
};

const theme = () => (document.documentElement.classList.contains('dark')
    ? { text: '#B9C5B6', grid: 'rgba(168,195,142,0.10)' }
    : { text: '#606B5C', grid: 'rgba(48,85,58,0.08)' });

const count = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('en-GB'));

export function formatDuration(s) {
    if (s === null || s === undefined || !Number.isFinite(Number(s))) return '—';
    s = Math.round(Number(s));
    if (s < 60) return `${s} s`;
    if (s < 3600) return `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s`;
    return `${Math.floor(s / 3600)} h ${String(Math.floor((s % 3600) / 60)).padStart(2, '0')} min`;
}

const minutes = (s) => (s === null || s === undefined ? null : Math.round((Number(s) / 60) * 10) / 10);

function readPayload() {
    const el = document.getElementById('kitchen-analytics-data');
    if (!el) return null;
    try {
        return JSON.parse(el.textContent || 'null');
    } catch {
        return null;
    }
}

function setDefaults(Chart) {
    Chart.defaults.font.family = "'Sora', ui-sans-serif, system-ui, sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.color = theme().text;
    Object.assign(Chart.defaults.animation, { duration: 500, easing: 'easeOutQuart' });
    Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(39,53,42,0.92)';
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.tooltip.padding = 10;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) Chart.defaults.animation = false;
}

function draw(Chart, id, config, summary) {
    const canvas = document.getElementById(id);
    if (!canvas) return null;
    Chart.getChart(canvas)?.destroy();
    if (summary) canvas.setAttribute('aria-label', summary);
    return new Chart(canvas, config);
}

const grid = () => ({ color: theme().grid, lineWidth: 1 });
const bar = { borderRadius: 4, borderSkipped: false, maxBarThickness: 36 };

function stationLabel(chart, v) {
    const name = String(chart.getLabelForValue(v) ?? '');
    const max = chart.chart.width < 480 ? 14 : 28;
    return name.length > max ? `${name.slice(0, max - 1)}…` : name;
}

function durationAxis() {
    return { grid: grid(), beginAtZero: true, title: { display: true, text: 'minutes' }, ticks: { maxTicksLimit: 6 } };
}

function statTooltip(rows, stat, stats) {
    return {
        callbacks: {
            label: (ctx) => {
                const r = rows[ctx.dataIndex] || {};
                return `${stats[stat]}: ${formatDuration(r[stat])}`;
            },
            afterLabel: (ctx) => {
                const r = rows[ctx.dataIndex] || {};
                return `${count(r.n)} measured · ${count((r.excluded || 0) + (r.outstanding || 0))} not measurable`;
            },
        },
    };
}

function buildCharts(Chart, d, stat) {
    const charts = {};
    const n = (arr) => arr.reduce((a, b) => a + (b || 0), 0);

    // Orders by hour (distinct bills, WIB send hour, first to last active hour, empty hours kept).
    if (d.hourly && d.hourly.hours.length) {
        const h = d.hourly;
        charts.hourly = draw(Chart, 'anHourly', {
            type: 'bar',
            data: { labels: h.labels, datasets: [{ label: 'Orders', data: h.bills, backgroundColor: P.green, ...bar }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: {
                    label: (ctx) => `${count(ctx.raw)} order${ctx.raw === 1 ? '' : 's'}`,
                    afterLabel: (ctx) => `${count(h.sends[ctx.dataIndex])} sends · ${count(h.items[ctx.dataIndex])} items`,
                } } },
                scales: { x: { grid: { display: false } }, y: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } } },
            },
        }, `Orders by hour: ${h.labels.map((l, i) => `${l} ${h.bills[i]}`).join(', ')}`);
    }

    // Daily activity and completion (multi-day periods).
    if (d.daily) {
        const y = d.daily;
        charts.daily = draw(Chart, 'anDaily', {
            type: 'bar',
            data: { labels: y.labels, datasets: [
                { label: 'Orders', data: y.bills, backgroundColor: P.green, ...bar },
                { label: 'Kitchen sends', data: y.sends, backgroundColor: P.blue, ...bar },
            ] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } }, tooltip: { callbacks: { afterBody: (items) => `${count(y.items[items[0].dataIndex])} items` } } },
                scales: { x: { grid: { display: false } }, y: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } } },
            },
        }, `Daily activity over ${y.labels.length} days: ${n(y.bills)} orders, ${n(y.sends)} sends`);
        charts.completion = draw(Chart, 'anCompletion', {
            type: 'line',
            data: { labels: y.labels, datasets: [{ label: 'Completion rate', data: y.completion_rate.map((r) => (r === null ? null : Math.round(r * 1000) / 10)),
                borderColor: P.teal, backgroundColor: P.teal, pointRadius: 3, pointHoverRadius: 5, borderWidth: 2, spanGaps: false }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: {
                    label: (ctx) => `${ctx.raw}% completed`,
                    afterLabel: (ctx) => `${count(y.completed[ctx.dataIndex])} completed · ${count(y.outstanding[ctx.dataIndex])} outstanding · ${count(y.undetermined[ctx.dataIndex])} not determinable`,
                } } },
                scales: { x: { grid: { display: false } }, y: { grid: grid(), min: 0, max: 100, ticks: { callback: (v) => `${v}%`, maxTicksLimit: 6 } } },
            },
        }, 'Service completion rate per day');
    }

    // Workload by station (station requirements; colours follow the station).
    const st = d.stations || [];
    if (st.length) {
        charts.workload = draw(Chart, 'anWorkload', {
            type: 'bar',
            data: { labels: st.map((s) => s.name), datasets: [{ label: 'Station requirements', data: st.map((s) => s.work_items), backgroundColor: st.map((s) => s.colour), ...bar }] },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${count(ctx.raw)} requirements` } } },
                scales: { x: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } }, y: { grid: { display: false }, ticks: { callback(v) { return stationLabel(this, v); } } } },
            },
        }, `Workload by station: ${st.map((s) => `${s.name} ${s.work_items}`).join(', ')}`);
    }

    // Preparation by station, journey stages: the selected statistic, in minutes on the axis.
    const prepRows = st.filter((s) => s.prep && s.prep.n > 0);
    if (prepRows.length) {
        charts.prep = draw(Chart, 'anPrep', {
            type: 'bar',
            data: { labels: prepRows.map((s) => s.name), datasets: [{ label: 'Preparation', data: prepRows.map((s) => minutes(s.prep[stat])), backgroundColor: prepRows.map((s) => s.colour), ...bar, minBarLength: 2 }] },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: statTooltip(prepRows.map((s) => s.prep), stat, d.stats) },
                scales: { x: durationAxis(), y: { grid: { display: false }, ticks: { callback(v) { return stationLabel(this, v); } } } },
            },
        });
        if (charts.prep) charts.prep.$rows = prepRows.map((s) => s.prep);
    }
    if (d.journey) {
        const rows = Object.values(d.journey).filter((j) => j.n > 0);
        if (rows.length) {
            charts.journey = draw(Chart, 'anJourney', {
                type: 'bar',
                data: { labels: rows.map((j) => j.label), datasets: [{ label: 'Stage', data: rows.map((j) => minutes(j[stat])), backgroundColor: P.teal, ...bar, minBarLength: 2 }] },   // a measured 0 s stays visible
                options: {
                    indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: statTooltip(rows, stat, d.stats) },
                    scales: { x: durationAxis(), y: { grid: { display: false }, ticks: { callback(v) { return stationLabel(this, v); } } } },
                },
            });
            if (charts.journey) charts.journey.$rows = rows;
        }
    }
    if (d.distribution && d.distribution.n > 0) {
        const x = d.distribution;
        charts.dist = draw(Chart, 'anCollectDist', {
            type: 'bar',
            data: { labels: x.labels, datasets: [{ label: 'Items', data: x.counts, backgroundColor: P.amber, ...bar }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${count(ctx.raw)} items` } } },
                scales: { x: { grid: { display: false } }, y: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } } },
            },
        }, `Collection waiting: ${x.labels.map((l, i) => `${l} ${x.counts[i]}`).join(', ')}`);
    }

    // Whole-kitchen evidence (present only with the permission).
    if (d.oversight) {
        const days = Object.keys(d.oversight.by_day);
        const v = Object.values(d.oversight.by_day);
        charts.missing = draw(Chart, 'anMissing', {
            type: 'bar',
            data: { labels: days, datasets: [
                { label: 'Bills with missing kitchen records (system-detected)', data: v.map((r) => r.Q6_bills_with_missing_records), backgroundColor: P.purple, ...bar },
                { label: 'Staff-reported incidents', data: v.map((r) => r.Q6b_staff_reported_incidents), backgroundColor: P.orange, ...bar },
            ] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } },
                scales: { x: { grid: { display: false } }, y: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } } },
            },
        }, 'Missing-ticket incidents per day');
        const q = d.oversight.q14;
        if (q.length) {
            const top = q.slice(0, 9);
            const rest = q.slice(9);
            if (rest.length) top.push({ title: `Other (${rest.length} types)`, total: n(rest.map((r) => r.total)), active_now: n(rest.map((r) => r.active_now)),
                active_at_end: rest.some((r) => r.active_at_end === null) ? null : n(rest.map((r) => r.active_at_end)) });
            charts.exceptions = draw(Chart, 'anExceptions', {
                type: 'bar',
                data: { labels: top.map((r) => r.title), datasets: [{ label: 'Exceptions', data: top.map((r) => r.total), backgroundColor: P.slate, ...bar }] },
                options: {
                    indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${count(ctx.raw)} first observed`, afterLabel: (ctx) => {
                        const r = top[ctx.dataIndex];
                        return (r.active_at_end === null ? [] : [`${count(r.active_at_end)} active at the end of the period`]).concat([`${count(r.active_now)} still active now`]);
                    } } } },
                    scales: { x: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } }, y: { grid: { display: false }, ticks: { callback(v2) { return stationLabel(this, v2); } } } },
                },
            }, `Exception breakdown: ${top.map((r) => `${r.title} ${r.total}`).join(', ')}`);
        }
    }
    if (d.recovery && d.recovery.length) {
        const r = d.recovery;
        charts.recovery = draw(Chart, 'anRecovery', {
            type: 'bar',
            data: { labels: r.map((s) => s.name), datasets: [{ label: 'Recovery requests', data: r.map((s) => s.requested), backgroundColor: r.map((s) => s.colour), ...bar }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${count(ctx.raw)} requested`, afterLabel: (ctx) => `${count(r[ctx.dataIndex].outcome_unknown)} outcome unknown` } } },
                scales: { x: { grid: { display: false }, ticks: { callback(v) { return stationLabel(this, v); } } }, y: { grid: grid(), beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } } },
            },
        }, `Recovery requests by station: ${r.map((s) => `${s.name} ${s.requested}`).join(', ')}`);
    }
    if (d.coverage && d.coverage.length) {
        const c = d.coverage;
        charts.coverage = draw(Chart, 'anCoverage', {
            type: 'bar',
            data: { labels: c.map((s) => s.stream), datasets: [{ label: 'Monitored', data: c.map((s) => (s.rate === null ? null : Math.round(s.rate * 1000) / 10)), backgroundColor: P.blue, ...bar }] },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${ctx.raw}% of the elapsed period`, afterLabel: (ctx) => `${formatDuration(c[ctx.dataIndex].covered_seconds)} monitored` } } },
                scales: { x: { grid: grid(), min: 0, max: 100, ticks: { callback: (v) => `${v}%`, maxTicksLimit: 6 } }, y: { grid: { display: false } } },
            },
        }, `Monitoring coverage: ${c.map((s) => `${s.stream} ${s.rate === null ? 'unavailable' : `${Math.round(s.rate * 1000) / 10}%`}`).join(', ')}`);
    }

    return charts;
}

function applyStat(charts, d, stat) {
    document.querySelectorAll('[data-analytics-stat-control] [data-stat]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.stat === stat)));
    document.querySelectorAll('[data-kpi-stats]').forEach((card) => {
        let stats = null;
        try { stats = JSON.parse(card.dataset.kpiStats); } catch { stats = null; }
        const el = card.querySelector('[data-kpi-value]');
        if (stats && el) el.textContent = formatDuration(stats[stat]);
    });
    document.querySelectorAll('[data-stat-label]').forEach((el) => { el.textContent = `· ${d.stats[stat]}`; });
    document.querySelectorAll('[data-analytics-stat-input]').forEach((el) => { el.value = stat; });
    for (const key of ['prep', 'journey']) {
        const c = charts[key];
        if (!c) continue;
        c.data.datasets[0].data = c.$rows.map((r) => minutes(r[stat]));
        c.options.plugins.tooltip = statTooltip(c.$rows, stat, d.stats);
        c.update();
    }
    const url = new URL(window.location.href);
    if (url.searchParams.has('preset') || url.searchParams.has('stat')) {
        url.searchParams.set('stat', stat);
        window.history.replaceState(null, '', url);
    }
}

export default function registerKitchenAnalytics() {
    const start = () => {
        const d = readPayload();
        const Chart = window.Chart;
        if (!d) return;
        let stat = d.stat;
        let charts = {};
        const ready = () => document.querySelectorAll('[data-analytics-charts] canvas').forEach((c) => c.parentElement.classList.add('gfs-chart-ready'));
        if (Chart) {
            setDefaults(Chart);
            (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve())
                .then(() => { charts = buildCharts(Chart, d, stat); })
                .finally(() => {
                    ready();
                    performance.mark('kitchen-analytics-charts-drawn');   // browser rendering time (phase6c2-implementation.md, performance)
                });
        } else {
            ready();
        }
        document.querySelectorAll('[data-analytics-stat-control] [data-stat]').forEach((b) => b.addEventListener('click', () => {
            stat = b.dataset.stat;
            applyStat(charts, d, stat);
        }));
        document.querySelectorAll('[data-stat-label]').forEach((el) => { el.textContent = `· ${d.stats[stat]}`; });
        window.addEventListener('gfs-theme-change', () => {
            if (!Chart) return;
            const t = theme();
            Chart.defaults.color = t.text;
            Object.values(charts).forEach((chart) => {
                if (!chart) return;
                Object.values(chart.options.scales || {}).forEach((sc) => {
                    if (sc.ticks) sc.ticks.color = t.text;
                    if (sc.title) sc.title.color = t.text;
                    if (sc.grid && sc.grid.display !== false) sc.grid.color = t.grid;
                });
                if (chart.options.plugins?.legend?.labels) chart.options.plugins.legend.labels.color = t.text;
                chart.update('none');
            });
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}
