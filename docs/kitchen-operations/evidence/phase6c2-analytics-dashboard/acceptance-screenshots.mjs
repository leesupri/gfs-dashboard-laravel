// Scratch: screenshots of the ANALYTICS simulation profile server (127.0.0.1:8096) as its synthetic accounts, headless Edge over CDP.
// node analytics6c2acc.mjs <outDir> [filter]   (Phase 6C.2 acceptance: realistic deterministic analytics scenario)
import { spawn, spawnSync } from 'node:child_process';
import { readFileSync, writeFileSync, mkdirSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
const dir = fileURLToPath(new URL('.', import.meta.url));
const out = process.argv[2] || dir + 'shots';
const only = process.argv[3] ? new RegExp(process.argv[3]) : null;
mkdirSync(out, { recursive: true });
const BASE = 'http://127.0.0.1:8096';   // KITCHEN_SIMULATION_PROFILE=analytics server: synthetic analytics databases only
const pw = Object.fromEntries(readFileSync('F:/aab/app/gfs-dashboard-laravel/storage/app/kitchen-simulation-analytics/accounts.txt', 'utf8').split(/\r?\n/)
  .filter((l) => /^ana_/.test(l)).map((l) => l.trim().split(/\s+/).slice(0, 2)));   // never printed
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const AD = 'ana_manager', HA = 'ana_hot', HB = 'ana_hot_bar', AO = 'ana_analytics_only', UN = 'ana_unassigned';
const S = 'sim_supervisor', H = 'sim_hot', B = 'sim_bar', V = 'sim_viewer', R = 'sim_restricted', M = 'sim_manager';
const E = 'sim_expo_bar', U = 'sim_runner', P = 'sim_pass_screen', SV = 'sim_service_viewer';
const SW = "(async () => { for (let i = 0; i < 60; i++) { const d = document.getElementById('f')?.contentDocument || document; const el = d.querySelector('[x-data^=kitchenService]'); if (el && el._x_dataStack && el._x_dataStack[0].loaded) break; await new Promise((r) => setTimeout(r, 250)); } await new Promise((r) => setTimeout(r, 400)); return true; })()";
const CLICKV = (label, exact) => `(() => { const d = document.getElementById('f')?.contentDocument || document; const t = ${JSON.stringify(label)}; const b = [...d.querySelectorAll('button')].filter((x) => x.offsetParent !== null).find((x) => ${exact ? 1 : 0} ? x.textContent.trim() === t : x.textContent.trim().startsWith(t)); b && b.click(); return !!b; })()`;
const W = "(async () => { for (let i = 0; i < 60; i++) { const d = document.getElementById('f')?.contentDocument || document; const el = d.querySelector('[x-data^=kitchenExpo]'); if (el && el._x_dataStack && el._x_dataStack[0].loaded) break; await new Promise((r) => setTimeout(r, 250)); } await new Promise((r) => setTimeout(r, 400)); return true; })()";
const CLICK = (label) => `(() => { const d = document.getElementById('f')?.contentDocument || document; const b = [...d.querySelectorAll('button')].find((x) => x.textContent.trim().startsWith(${JSON.stringify(label)})); b && b.click(); return !!b; })()`;
const MW = "(async () => { for (let i = 0; i < 60; i++) { const d = document.getElementById('f')?.contentDocument || document; const el = d.querySelector('[x-data^=kitchenMonitor]'); if (el && el._x_dataStack && el._x_dataStack[0].loaded) break; await new Promise((r) => setTimeout(r, 250)); } await new Promise((r) => setTimeout(r, 600)); return true; })()";
const shots = [
  [AD, '/kitchen/analytics?preset=last_7', 390, 0, 'r-manager-390-last7-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 390, 1, 'r-manager-390-last7-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 768, 0, 'r-manager-768-last7-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 768, 1, 'r-manager-768-last7-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 0, 'r-manager-1440-last7-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 1, 'r-manager-1440-last7-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1920, 0, 'r-manager-1920-last7-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1920, 1, 'r-manager-1920-last7-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 2560, 0, 'r-manager-2560-last7-light', { h: 1440, full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 2560, 1, 'r-manager-2560-last7-dark', { h: 1440, full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 390, 0, 'r-hot-390-last7-light', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 390, 1, 'r-hot-390-last7-dark', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 768, 0, 'r-hot-768-last7-light', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 768, 1, 'r-hot-768-last7-dark', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 1440, 0, 'r-hot-1440-last7-light', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 1440, 1, 'r-hot-1440-last7-dark', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 1920, 0, 'r-hot-1920-last7-light', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 1920, 1, 'r-hot-1920-last7-dark', { full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 2560, 0, 'r-hot-2560-last7-light', { h: 1440, full: 1 }],
  [HA, '/kitchen/analytics?preset=last_7', 2560, 1, 'r-hot-2560-last7-dark', { h: 1440, full: 1 }],
  [AD, '/kitchen/analytics?preset=today', 1440, 0, 'r-manager-1440-today-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=yesterday&stat=p90', 1440, 1, 'r-manager-1440-yesterday-p90-dark', { full: 1, stat: 'p90' }],
  [AD, '/kitchen/analytics?preset=last_14', 1920, 0, 'r-manager-1920-last14-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7&stations[]=3', 1440, 0, 'r-manager-1440-bar-thresholds-light', { full: 1 }],
  [AD, '/kitchen/analytics/earlier', 1440, 0, 'r-manager-1440-earlier-light', { full: 1 }],
  [AD, '/kitchen/analytics/earlier', 390, 1, 'r-manager-390-earlier-dark', { full: 1 }],
  [HA, '/kitchen/analytics/earlier', 768, 0, 'r-hot-768-earlier-light', { full: 1 }],
  [HB, '/kitchen/analytics?preset=last_7', 1440, 1, 'r-hotbar-1440-last7-dark', { full: 1 }],
  [AO, '/kitchen/analytics?preset=last_7', 1440, 0, 'r-analyticsonly-1440-last7-light', { full: 1 }],
  [UN, '/kitchen/analytics?preset=last_7', 768, 0, 'r-unassigned-768-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 320, 1, 'g-manager-320-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 360, 0, 'g-manager-360-bottom-light', { full: 1, mobile: 'bottom' }],
  [AD, '/kitchen/analytics?preset=last_7', 430, 1, 'g-manager-430-pill-dark', { full: 1, mobile: 'pill' }],
  [AD, '/kitchen/analytics?preset=last_7', 1024, 1, 'g-manager-1024-dark', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1280, 0, 'g-manager-1280-light', { full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 3440, 0, 'g-manager-3440-ultrawide-light', { h: 1440, full: 1 }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 0, 'g-layout-classic', { desktop: 'classic' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 1, 'g-layout-overlay', { desktop: 'overlay' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 0, 'g-layout-push', { desktop: 'push' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 1, 'g-layout-reveal', { desktop: 'reveal' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 0, 'g-layout-rail', { desktop: 'rail' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 1, 'g-layout-expanding', { desktop: 'expanding' }],
  [AD, '/kitchen/analytics?preset=last_7', 1440, 0, 'g-layout-floating', { desktop: 'floating' }],
  [AD, '/kitchen/analytics?preset=custom&from=2026-11-01&to=2026-12-20', 1280, 0, 'g-manager-over31-light', {}],
  [AD, '/welcome', 1024, 1, 'g-welcome-1024-dark', {}],
].filter((s) => !only || only.test(s[4]));

const measure = `(doc) => { let extra = 0; for (const el of doc.querySelectorAll('*')) { const cs = doc.defaultView.getComputedStyle(el);
  if (/(auto|scroll)/.test(cs.overflowY) && el.scrollHeight > el.clientHeight + 2) extra = Math.max(extra, el.scrollHeight - el.clientHeight); }
  return Math.max(doc.documentElement.scrollHeight, doc.defaultView.innerHeight + extra); }`;

async function session(user, list, port) {
  const prof = dir + 'profiles/' + user + '-' + Date.now();
  const edge = spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', ['--headless=new', '--remote-debugging-port=' + port,
    '--user-data-dir=' + prof, '--force-prefers-reduced-motion', '--hide-scrollbars', '--window-size=1440,900', '--no-first-run', 'about:blank'], { stdio: 'ignore' });
  let ver;
  for (let i = 0; i < 100 && !ver; i++) { try { ver = await (await fetch(`http://127.0.0.1:${port}/json/version`)).json(); } catch { await sleep(200); } }
  const tab = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
  const ws = new WebSocket(tab.webSocketDebuggerUrl);
  await new Promise((r) => ws.addEventListener('open', r));
  let id = 0; const pending = new Map(); const waiters = []; const errors = [];
  ws.addEventListener('message', (e) => { const m = JSON.parse(e.data);
    if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); }
    if (m.method === 'Runtime.exceptionThrown') errors.push(m.params.exceptionDetails?.exception?.description || m.params.exceptionDetails?.text);
    if (m.method === 'Log.entryAdded' && m.params.entry.level === 'error') errors.push(m.params.entry.text + ' ' + (m.params.entry.url || ''));
    if (m.method) waiters.filter((w) => w.method === m.method).forEach((w) => { w.resolve(m); waiters.splice(waiters.indexOf(w), 1); }); });
  const send = (method, params = {}) => new Promise((r) => { const i = ++id; pending.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
  const once = (method) => new Promise((resolve) => waiters.push({ method, resolve }));
  const evalJs = async (expr) => (await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result?.result?.value;
  await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable');
  const go = async (url) => { const l = once('Page.loadEventFired'); await send('Page.navigate', { url }); await Promise.race([l, sleep(15000)]); await sleep(900); };
  const metrics = (w, h, scale = 1) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: scale, mobile: false });

  // Browser polling probe: feed requests per phase, counted from the network (visible, hidden, visible again, online burst).
  const probe = async () => {
    const reqs = [];
    const inflight = new Set(); let maxInflight = 0;
    const onMsg = (e) => { const m = JSON.parse(e.data);
      if (m.method === 'Network.requestWillBeSent' && /\/kitchen\/(expo|monitor)\/feed/.test(m.params.request.url)) { reqs.push({ t: Date.now(), url: m.params.request.url.replace(BASE, '') }); inflight.add(m.params.requestId); maxInflight = Math.max(maxInflight, inflight.size); }
      if ((m.method === 'Network.loadingFinished' || m.method === 'Network.loadingFailed') && inflight.has(m.params.requestId)) inflight.delete(m.params.requestId); };
    ws.addEventListener('message', onMsg);
    await send('Network.enable');
    const phase = async (label, ms, before) => { if (before) await evalJs(before); const from = reqs.length; const t0 = Date.now(); await sleep(ms); return { phase: label, seconds: Math.round((Date.now() - t0) / 1000), feed_requests: reqs.length - from, with_since: reqs.slice(from).filter((r) => r.url.includes('since=')).length }; };
    const hide = (h) => `(() => { Object.defineProperty(document, 'hidden', { configurable: true, get: () => ${h} }); Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => ${h ? "'hidden'" : "'visible'"} }); document.dispatchEvent(new Event('visibilitychange')); return true; })()`;
    const out = [];
    out.push(await phase('visible', 60000));
    out.push(await phase('hidden', 125000, hide(true)));
    out.push(await phase('visible again (first 10 s)', 10000, hide(false)));
    out.push(await phase('online event x5 within 50 ms', 10000, "(() => { for (let i = 0; i < 5; i++) window.dispatchEvent(new Event('online')); return true; })()"));
    ws.removeEventListener('message', onMsg);
    await send('Network.disable');
    return { phases: out, max_feed_requests_in_flight: maxInflight, other_endpoints: [...new Set(reqs.map((r) => r.url.split('?')[0]))] };
  };

  await metrics(1440, 900);
  await go(BASE + '/login');
  const l = once('Page.loadEventFired');
  await evalJs(`(() => { const f = document.querySelector('form input[name=username]').form; f.username.value = ${JSON.stringify(user)}; f.password.value = ${JSON.stringify(pw[user])}; f.submit(); return true; })()`);
  await Promise.race([l, sleep(15000)]); await sleep(800);
  console.log(user, 'logged in at', await evalJs('location.pathname'));
  const report = [];
  for (const [, path, w, dark, name, o = {}] of list) {
    errors.length = 0;
    await metrics(1440, 900);
    await go(BASE + '/robots.txt');
    await go(BASE + path);   // read the staff member's nav key from the page itself
    const status = await evalJs(`document.title`);
    const nav = { v: 1, desktop: o.desktop || 'classic', org: o.org || 'standard', mobile: o.mobile || 'drawer', expand: 'hover', collapsed: false, pinned: false, motion: false, sections: [] };
    await evalJs(`(() => { if (window.gfsNav) localStorage.setItem(window.gfsNav.key, ${JSON.stringify(JSON.stringify(nav))}); ${dark ? "localStorage.setItem('gfs-theme','dark')" : "localStorage.setItem('gfs-theme','light')"}; return true; })()`);
    errors.length = 0;
    let clip, docExpr = 'document';
    if (w < 600) {
      const h = 844;
      await metrics(800, h, 2);
      await go(BASE + '/robots.txt');
      const l2 = once('Page.frameStoppedLoading');
      await evalJs(`(() => { document.open(); document.write('<!doctype html><body style="margin:0;background:#888"><iframe id="f" src="${path}" style="border:0;width:${w}px;height:${h}px;display:block"></iframe></body>'); document.close(); return true; })()`);
      await Promise.race([l2, sleep(15000)]);
      for (let i = 0; i < 40 && !(await evalJs(`document.getElementById('f')?.contentDocument?.readyState === 'complete'`)); i++) await sleep(250);
      await sleep(800);
      if (o.clickv) { console.log('click', o.clickv, await evalJs(CLICKV(o.clickv, o.exact))); await sleep(700); }
      if (o.click) { await evalJs(CLICK(o.click)); await sleep(500); await evalJs(W); }
      docExpr = "document.getElementById('f').contentDocument";
      if (o.open) { await evalJs(`(() => { const d = ${docExpr}; const b = d.querySelector('[aria-controls=gfs-sidebar], .gfs-mobile-bar button'); b && b.click(); return !!b; })()`); await sleep(700); }
      let hh = h;
      if (o.full) {
        hh = Math.min(await evalJs(`(${measure})(${docExpr})`), 7000);
        await evalJs(`document.getElementById('f').style.height='${hh}px'; true`);
        await metrics(800, hh, 1); await sleep(600);
      }
      clip = { x: 0, y: 0, width: w, height: hh, scale: 1 };
    } else {
      await metrics(w, o.h || 900, o.scale || 1);
      await go(BASE + path);
      if (o.js) { await sleep(1500); await evalJs(o.js); await sleep(900); }
      if (o.stat) { await sleep(800); await evalJs(`(() => { const b = document.querySelector('[data-stat=${'${o.stat}'}]'); b && b.click(); return !!b; })()`); await sleep(700); }
      if (o.filters) { await evalJs(`(() => { const b = [...document.querySelectorAll('button')].find((x) => x.textContent.trim() === 'Filters'); b && b.click(); return !!b; })()`); await sleep(700); }
      if (o.click) { await evalJs(CLICK(o.click)); await sleep(500); await evalJs(W); await sleep(600); }
      if (o.clickv) { console.log('click', o.clickv, await evalJs(CLICKV(o.clickv, o.exact))); await sleep(700); }
      if (o.probe) { report.push({ name, probe: await probe() }); console.log('probe', JSON.stringify(report[report.length - 1].probe)); continue; }
      if (o.open) { await evalJs(`(() => { const b = document.querySelector('[aria-controls=gfs-sidebar]'); b && b.click(); return true; })()`); await sleep(600); }
      if (o.full) {
        const h = Math.min(await evalJs(`(${measure})(document)`), 7000);
        await metrics(w, Math.max(h, o.h || 0), o.scale || 1); await sleep(600);
      }
    }
    if (o.focus && !clip) {
      const r = await evalJs(`(() => { const b = [...document.querySelectorAll('button')].find((x) => x.textContent.trim() === ${JSON.stringify(o.focus)}); const a = b && (b.closest('article') || b.closest('li') || b.parentElement); if (!a) return null; const q = a.getBoundingClientRect(); return { y: Math.max(0, q.top + scrollY - 16), h: q.height + 32 }; })()`);
      if (r) clip = { x: 0, y: r.y, width: w, height: Math.min(r.h, 1600), scale: 1 };
    }
    if (o.focusText && !clip) {
      const r = await evalJs(`(() => { const a = [...document.querySelectorAll('article')].find((x) => x.textContent.includes(${JSON.stringify(o.focusText)})); if (!a) return null; const q = a.getBoundingClientRect(); return { y: Math.max(0, q.top + scrollY - 16), h: q.height + 32 }; })()`);
      if (r) clip = { x: 0, y: r.y, width: w, height: Math.min(r.h, 1600), scale: 1 };
    }
    if (o.hover && !clip) {
      const r = await evalJs(`(() => { const p = [...document.querySelectorAll('.gfs-module-title')].find((x) => x.textContent.trim().startsWith(${JSON.stringify(o.hover)})); const a = p && p.closest('a'); if (!a) return null; a.scrollIntoView({ block: 'center' }); const q = a.getBoundingClientRect(); return { x: q.left + q.width / 2, y: q.top + q.height / 2, top: q.top, h: q.height }; })()`);
      if (r) { await sleep(300); await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: r.x, y: r.y }); await sleep(500); clip = { x: 0, y: Math.max(0, r.top - 120), width: w, height: r.h + 240, scale: 1 }; }
    }
    const info = await evalJs(`(() => { const d = ${docExpr}; const de = d.documentElement; const over = [...d.querySelectorAll('main *')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.right > d.defaultView.innerWidth + 1 && getComputedStyle(el).position !== 'fixed'; }).slice(0, 5).map((el) => { const r = el.getBoundingClientRect(); return el.tagName + '.' + String(el.className).slice(0, 40) + ' [' + Math.round(r.left) + '-' + Math.round(r.right) + ' y' + Math.round(r.top) + '] ' + el.textContent.trim().slice(0, 60); });
      return { drawnMs: (() => { const m = d.defaultView.performance.getEntriesByName('kitchen-analytics-charts-drawn')[0]; return m ? Math.round(m.startTime) : null; })(), dclMs: Math.round(d.defaultView.performance.getEntriesByType('navigation')[0]?.domContentLoadedEventEnd || 0), charts: d.defaultView.Chart ? Object.keys(d.defaultView.Chart.instances).length : null, canvases: d.querySelectorAll('[data-analytics-charts] canvas').length, kpiClipped: [...d.querySelectorAll('[data-kpi-value]')].filter((e) => e.scrollWidth > e.clientWidth + 1).map((e) => e.textContent.trim()), kpis: [...d.querySelectorAll('[data-kpi]')].map((e) => e.dataset.kpi + '=' + e.querySelector('[data-kpi-value]')?.textContent.trim()).slice(0, 14), empty: [...d.querySelectorAll('[data-empty-state]')].map((e) => e.dataset.emptyState), alert: d.querySelector('[role=alert]')?.textContent.replace(/\s+/g, ' ').trim().slice(0, 160), title: d.title, theme: de.classList.contains('dark') || de.dataset.theme === 'dark' ? 'dark' : 'light', nav: de.getAttribute('data-nav-desktop') + '/' + de.getAttribute('data-nav-mobile'), hscroll: de.scrollWidth > d.defaultView.innerWidth + 1, overflow: over, h1: d.querySelector('h1')?.textContent.trim().slice(0, 60), kitchen: (() => { const k = d.getElementById('welcome-kitchen-operations'); return k ? { cards: k.querySelectorAll('a[href]').length, badge: [...k.querySelectorAll('span')].map((x) => x.textContent.trim()).find((t) => /module/.test(t)) } : null; })(), kitchenLinksInMain: [...d.querySelectorAll('main a[href*="/kitchen"]')].length,
      titles: (() => { const ts = [...d.querySelectorAll('.gfs-module-title')]; const per = ts.map((p) => { const cs = d.defaultView.getComputedStyle(p); const lh = parseFloat(cs.lineHeight); const a = p.closest('a'); return { label: p.textContent.trim(), lines: Math.round(p.getBoundingClientRect().height / lh), clipped: p.scrollHeight > p.clientHeight + 1, font: cs.fontSize, name: (a.getAttribute('aria-label') || a.textContent.replace(/\\s+/g, ' ').trim()).slice(0, 80) }; });
        const rows = new Map(); for (const g of d.querySelectorAll('.gfs-module-grid')) for (const a of g.children) { const q = a.getBoundingClientRect(); const k = g.id + Math.round(q.top + scrollY) + ':' + [...d.querySelectorAll('.gfs-module-grid')].indexOf(g); rows.set(k, [...(rows.get(k) || []), Math.round(q.height * 10) / 10]); }
        const uneven = [...rows.values()].filter((hs) => Math.max(...hs) - Math.min(...hs) > 1);
        return { count: per.length, max_lines: Math.max(0, ...per.map((x) => x.lines)), two_line: per.filter((x) => x.lines === 2).map((x) => x.label), clipped: per.filter((x) => x.clipped).map((x) => x.label), fonts: [...new Set(per.map((x) => x.font))], rows: rows.size, uneven_rows: uneven.length,
          long_names: Object.fromEntries(['Operations Overview', 'Exception Centre', 'Order Investigation', 'Production Summary', 'Production Detail', 'Consumption by'].map((n) => [n, per.filter((x) => x.label.startsWith(n)).map((x) => x.lines + ' line(s)' + (x.clipped ? ', CLIPPED' : '') + (x.name.startsWith(x.label) ? '' : ', NAME MISMATCH'))])) }; })() }; })()`);
    const shot = await send('Page.captureScreenshot', { format: 'png', ...(clip ? { clip } : {}) });
    writeFileSync(`${out}/${name}.png`, Buffer.from(shot.result.data, 'base64'));
    report.push({ name, user, path, w, ...info, errors: [...new Set(errors)].slice(0, 3) });
    console.log('shot', name, JSON.stringify(info), errors.length ? 'ERR ' + [...new Set(errors)].join(' | ').slice(0, 300) : '');
  }
  ws.close(); spawnSync('taskkill', ['/T', '/F', '/PID', String(edge.pid)], { stdio: 'ignore' });
  // Edge relaunches under another PID: stop the browser holding this debugging port too (ours only).
  try { const v = await (await fetch(`http://127.0.0.1:${port}/json/version`)).json(); if (v) await fetch(`http://127.0.0.1:${port}/json/close/${tab.id}`); } catch {}
  spawnSync('powershell', ['-NoProfile', '-Command', `Get-CimInstance Win32_Process -Filter "Name = 'msedge.exe'" | Where-Object { $_.CommandLine -like '*--remote-debugging-port=${port}*' -and $_.CommandLine -like '*scratchpad*' -and $_.CommandLine -notlike '*--type=*' } | ForEach-Object { taskkill /T /F /PID $_.ProcessId }`], { stdio: 'ignore' });
  await sleep(800); try { rmSync(prof, { recursive: true, force: true }); } catch {}
  return report;
}

const all = [];
let port = 9341;
for (const u of [AD, HA, HB, AO, UN]) { const list = shots.filter((s) => s[0] === u); if (list.length) all.push(...await session(u, list, port++)); }
writeFileSync(out + '/report.json', JSON.stringify(all, null, 1));
process.exit(0);
