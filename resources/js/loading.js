// resources/js/loading.js
//
// Shows the layout's blurred loading overlay (body x-data "loading") whenever a filter reloads
// the page: any GET form submit (including selects that call form.submit()) and any link to
// the same page with different query parameters (quick ranges, tabs, pagination, "Clear").
//
// Never for: exports/downloads, print links, other pages' links, POST forms, new tabs,
// modifier/middle clicks, or anything a handler already prevented. Opt out with data-no-loading.
// The overlay hides again on pageshow (back/forward cache) and on Escape (stopped navigation).

function setLoading(Alpine, value) {
    const data = Alpine.$data(document.body);
    if (data && "loading" in data) data.loading = value;
}

// Export routes (/…/export) and same-page exports (?export=csv) return a file, not a page:
// the browser stays where it is, so the overlay would never go away.
const DOWNLOAD_PARAMS = ["export", "download", "print", "pdf"];

function isDownloadUrl(url) {
    return /\/(export|download|print)(\/|$)/i.test(url.pathname)
        || DOWNLOAD_PARAMS.some((p) => url.searchParams.has(p));
}

function formReloads(form, submitter) {
    if (!(form instanceof HTMLFormElement) || form.hasAttribute("data-no-loading")) return false;
    const method = (submitter?.getAttribute("formmethod") || form.getAttribute("method") || "get").toLowerCase();
    const target = submitter?.getAttribute("formtarget") || form.getAttribute("target") || "";
    if (method !== "get" || (target && target !== "_self")) return false;

    const url = new URL(submitter?.getAttribute("formaction") || form.action || location.href, location.href);
    if (submitter?.name && DOWNLOAD_PARAMS.includes(submitter.name)) return false;   // <button name="export">
    return url.origin === location.origin && !isDownloadUrl(url)
        && !DOWNLOAD_PARAMS.some((p) => form.elements.namedItem(p));               // hidden export field
}

function linkReloads(link, event) {
    if (!link || link.hasAttribute("data-no-loading") || link.hasAttribute("download")) return false;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (link.target && link.target !== "_self") return false;

    const href = link.getAttribute("href");
    if (!href || href.startsWith("#") || href.startsWith("javascript:")) return false;

    const url = new URL(link.href, location.href);
    return url.origin === location.origin
        && url.pathname === location.pathname      // same report, other filters
        && url.search !== location.search          // not just an anchor jump
        && !isDownloadUrl(url);
}

export default function registerFilterLoading(Alpine) {
    // Bubble phase: Alpine's @submit.prevent / @click.prevent on the element run first.
    document.addEventListener("submit", (e) => {
        if (!e.defaultPrevented && formReloads(e.target, e.submitter)) setLoading(Alpine, true);
    });

    document.addEventListener("click", (e) => {
        if (e.defaultPrevented) return;
        const link = e.target instanceof Element ? e.target.closest("a[href]") : null;
        if (linkReloads(link, e)) setLoading(Alpine, true);
    });

    // form.submit() (e.g. onchange="this.form.submit()") does not fire a submit event.
    const nativeSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (formReloads(this, null)) setLoading(Alpine, true);
        return nativeSubmit.call(this);
    };

    window.addEventListener("pageshow", () => setLoading(Alpine, false));
    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape") setLoading(Alpine, false);
    });
}
