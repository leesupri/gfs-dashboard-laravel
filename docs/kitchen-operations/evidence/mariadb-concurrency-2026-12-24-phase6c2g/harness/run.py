"""Isolated MariaDB concurrency test: Phase 4 preparation, Phase 5 recovery and Phase 6B service (orchestrator).

    python run.py check            verify server, database, emptiness and account privileges only (read-only)
    python run.py all [N]          check, fingerprint, seed, prepare, rounds, faults, audit, fingerprint, compare
    KCONC_SELFTEST=1 python run.py all 4    the same rounds on a scratch SQLite copy (harness self-test only)
    KCONC_WB_TAG=rt1- python run.py retest-wb [N]   the Phase 6C.2G builder rounds again on the prepared database (no reset)
    python run.py retest-p6b [N]   every Phase 6B round again on the database the acceptance run prepared (no reset)

Credentials (restricted account) come from the process environment only: KCONC_DB_USERNAME + KCONC_DB_PASSWORD,
or KCONC_CREDENTIALS_FILE. They are inherited by the PHP processes; never on a command line, never printed.
The disposable database is never dropped here.
"""
import collections
import json
import os
import subprocess
import sys
import time

D = os.path.dirname(os.path.abspath(__file__))
K = os.path.join(D, 'kconc.php')
APP = os.path.abspath(os.path.join(D, '..', '..', '..', '..'))   # the project root
SELFTEST = os.environ.get('KCONC_SELFTEST') == '1'
OUT = os.path.join(D, 'out-selftest' if SELFTEST else 'out')
os.makedirs(OUT, exist_ok=True)
ENV = {k: v for k, v in os.environ.items() if k != 'KITCHEN_SIMULATION'}
REPORT = {'mode': 'selftest (SQLite scratch copy)' if SELFTEST else 'MariaDB gfs_kitchen_conc_disposable', 'started_at': time.strftime('%Y-%m-%d %H:%M:%S'),
          'rounds': [], 'expectations': []}


def parse(text):
    return [json.loads(line) for line in text.splitlines() if line.strip().startswith('{')]


CREDENTIAL_VARS = ('KCONC_DB_USERNAME', 'KCONC_DB_PASSWORD', 'KCONC_CREDENTIALS_FILE')
WORKER_TIMEOUT = int(os.environ.get('KCONC_WORKER_TIMEOUT', '180'))
# Every round of a full run; a run that does not reach all of them fails (fail closed).
REQUIRED_ROUNDS = ['p4-r1-duplicates-and-stale', 'p4-r2-overlapping-selections', 'p4-r3-partial-same-version', 'p4-r4-partial-unversioned',
                   'p4-f1-lock-timeout', 'p4-f2-injected-failure', 'p5-r1-duplicate-and-overlapping-requests', 'p5-r2-concurrent-authorisations',
                   'p5-r3-stale-decisions', 'p5-r4-simultaneous-handoffs', 'p5-r5-simultaneous-receipts', 'p5-f3-lock-timeout', 'p5-f4-f5-injected-failures',
                   # Phase 5A refinements
                   'p4-r5-mode-switch-during-preparation', 'p5-r6-cooldown-enforced', 'p5-r7-concurrent-cooldown-overrides',
                   'p5-r8-self-authorisation-race', 'p5-c1-cooldown-expiry']
# Final Phase 5A verification: the named settings lock. nl-r1 also runs in the self-test; the others need MariaDB named locks.
NL_ROUNDS = ['nl-r1-first-changes-at-different-stations', 'nl-r2-lock-held-elsewhere', 'nl-r3-other-namespace-does-not-block', 'nl-s1-every-path-one-connection']
REQUIRED_ROUNDS += NL_ROUNDS if not SELFTEST else NL_ROUNDS[:1]
# Phase 6B collection and service (defined 2026-12-23, not yet run: needs the service migration on a re-prepared database).
P6B_ROUNDS = ['p6b-r1-two-runners-same-portions', 'p6b-r2-overlapping-partial-collections', 'p6b-r3-simultaneous-serve', 'p6b-r4-serve-during-return',
              'p6b-r5-repeated-mobile-requests', 'p6b-r6-correction-during-delivery', 'p6b-f1-lock-timeout', 'p6b-f2-injected-failure']
REQUIRED_ROUNDS += P6B_ROUNDS
# Phase 6B acceptance (2026-12-23): the additional cases the review asked for.
P6B_MORE = ['p6b-r7-overlapping-bulk-collections', 'p6b-r8-collection-during-cancellation', 'p6b-r9-collection-during-table-transfer',
            'p6b-r10-retry-after-response-timeout', 'p6b-r11-stale-browser-selection', 'p6b-r12-collector-outage-during-collection',
            'p6b-r13-conflicting-workflow-policies', 'p6b-r14-returned-release-and-withdraw', 'p6b-r15-direct-and-takeaway',
            'p6b-r16-shared-station-item', 'p6b-f3-bulk-failure-halfway']
REQUIRED_ROUNDS += P6B_MORE
# Phase 6B final acceptance (2026-12-23): the bounded lock wait (2 s, 2 attempts, 5 s), session restoration, first collections,
# partial overlapping bulk selections, a duplicate after a timeout, and failures before and after the commit.
P6B_FINAL = ['p6b-s1-session-restored-on-every-path', 'p6b-s2-connection-reuse', 'p6b-r17-first-collections-different-items',
             'p6b-r18-first-collection-same-item', 'p6b-r19-partial-overlapping-bulk', 'p6b-r20-duplicate-after-lock-timeout',
             'p6b-f4-failure-before-commit-unknown-outcome', 'p6b-f5-failure-after-commit-reconciled']
REQUIRED_ROUNDS += P6B_FINAL
LOCK_WAIT_S, MAX_ATTEMPTS, BUDGET_S = 2, 2, 5   # config/kitchen.php service.lock_wait_seconds, max_attempts, contention_budget_seconds


def busy_ok(r):
    """A busy reply honours the policy: one or two attempts, at least one full lock wait, inside the budget. MariaDB 10.5 checks lock
    waits once a second, so a 2 s wait ends after 2-3 s (3.03 s measured, final run 2026-12-23); after 3 s a second attempt cannot finish
    inside 5 s, and the application must then NOT start it. So a single attempt is right exactly when the budget rule says so."""
    attempts, ms, waited = r.get('attempts'), r.get('ms') or 0, r.get('waited_ms') or 0
    skipped_ok = attempts == MAX_ATTEMPTS or (attempts == 1 and waited + LOCK_WAIT_S * 1000 + 250 > BUDGET_S * 1000)
    return r.get('result') == 'busy' and r.get('busy_reason') == 'lock_timeout' and attempts in range(1, MAX_ATTEMPTS + 1) and skipped_ok \
        and LOCK_WAIT_S * 1000 * 0.9 <= ms < BUDGET_S * 1000


def p6b_needs(n):
    """Synthetic sends each Phase 6B round takes (p6bsetup: one item per send), by minimum quantity; checked before the first Phase 6B
    round, with a margin for targeted retests, so no round can run out halfway (fail closed)."""
    k = max(2, n // 2)
    rounds = {   # round: (count, minimum quantity, mode)
        'p6b-r1..r6 + f1': (3 * n, 3, 'full'), 'p6b-f2': (1, 1, 'full'), 'p6b-r7': (3 * k, 1, 'full'), 'p6b-r8': (n, 2, 'full'), 'p6b-r9': (n, 1, 'full'),
        'p6b-r10': (1, 2, 'full'), 'p6b-r11': (n, 2, 'full'), 'p6b-r12': (n + 1, 1, 'full'), 'p6b-r13': (n, 1, 'full'), 'p6b-r14': (n, 2, 'full'),
        'p6b-r15 direct': (k, 1, 'direct'), 'p6b-r15 takeaway': (k, 1, 'takeaway'), 'p6b-r16': (k, 1, 'shared'), 'p6b-f3': (3, 1, 'full'),
        'p6b-s1/s2': (2, 3, 'full'), 'p6b-r17': (2 * n, 1, 'full'), 'p6b-r18': (n, 2, 'full'), 'p6b-r19': (3 * k, 2, 'full'),
        'p6b-r20': (1, 2, 'full'), 'p6b-f4': (1, 1, 'full'), 'p6b-f5': (1, 1, 'full'),
    }
    need = {'hot_min3': 0, 'hot_min2': 0, 'hot_min1': 0, 'shared': 0}
    for count, minq, mode in rounds.values():
        if mode == 'shared':
            need['shared'] += count
            continue
        for m in (1, 2, 3):   # a send that fits minimum 3 also fits 2 and 1: cumulative
            if minq >= m:
                need[f'hot_min{m}'] += count
    return rounds, need


def capacity_check(n, margin=1.25):
    rounds, need = p6b_needs(n)
    have = php('p6bcapacity')
    REPORT['fixture_capacity'] = {'per_round': {r: list(v) for r, v in rounds.items()}, 'needed': need, 'margin': margin, 'available': have}
    print('fixture capacity: needed', json.dumps(need), 'x', margin, '| available', json.dumps(have))
    short = {key: (have.get(key, 0), need[key]) for key in need if have.get(key, 0) < need[key] * margin}
    expect('fixtures: enough synthetic sends for every Phase 6B round, with margin', not short, json.dumps(short))
    if short:
        raise SystemExit('stopped: not enough synthetic sends for the Phase 6B rounds (no round was started)')


def process_env(command, extra=None):
    # The fingerprint and compare processes never receive the test account's credentials: they read the existing
    # databases with the application and Quinos accounts, read-only, separately from the restricted workers.
    base = {k: v for k, v in ENV.items() if k not in CREDENTIAL_VARS} if command in ('fingerprint', 'compare') else ENV
    return {**base, **(extra or {})}


def php(*args, env=None, check=True, many=False):
    p = subprocess.run(['php', K, *map(str, args)], cwd=APP, env=process_env(args[0], env), capture_output=True, text=True, timeout=WORKER_TIMEOUT * 10)
    if check and p.returncode != 0:
        err = [line for line in p.stderr.splitlines() if line.startswith('refused:')] or ['exit ' + str(p.returncode)]
        raise SystemExit(f'stopped at {args[0]}: {err[0]}')
    rows = parse(p.stdout)
    if check and not rows:
        raise SystemExit(f'stopped at {args[0]}: no result (exit {p.returncode})')
    return rows if many else (rows[0] if len(rows) == 1 else rows)


def concurrent(name, calls, delay=None, expect_busy=False):
    """calls: list of (args, env). All start at the same instant; each prints one JSON line per result."""
    delay = delay or max(5, 2 + len(calls) * 0.25)
    start = int((time.time() + delay) * 1e6)
    procs = [subprocess.Popen(['php', K, *map(str, a), str(start)], cwd=APP, env=process_env(a[0], e), stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
             for a, e in calls]
    rows = []
    deadline = time.time() + delay + WORKER_TIMEOUT
    for (a, _), p in zip(calls, procs):
        # Fail closed: a worker must exit 0 and print one result per item it was given, before the deadline.
        expected = len(str(a[3]).split(',')) if a[0] in ('p4act', 'p6bact') else int(a[2]) if a[0] == 'wbsync' else int(a[4]) if a[0] == 'wbcollector' \
            else 3 if a[0] == 'wbreuse' else 1
        try:
            o, err = p.communicate(timeout=max(1, deadline - time.time()))
        except subprocess.TimeoutExpired:
            p.kill()
            o, err = p.communicate()
            rows.append({'result': 'error:worker_timeout', 'args': a[:2]})
            continue
        got = parse(o)
        refusal = ([x for x in err.splitlines() if x.startswith('refused:')] or [''])[0]
        if not got:
            rows.append({'result': 'error:worker_no_result', 'exit': p.returncode, 'detail': refusal, 'args': a[:2]})
            continue
        rows += got
        if p.returncode != 0:
            rows.append({'result': 'error:worker_exit', 'exit': p.returncode, 'detail': refusal, 'args': a[:2]})
        if len(got) < expected:
            rows += [{'result': 'error:worker_incomplete', 'args': a[:2]}] * (expected - len(got))
    res = collections.Counter(r.get('result', '?') for r in rows)
    late = sum(1 for r in rows if (r.get('lag_ms') or 0) > 50)
    # A deadlock the application retried (and then saved) is still a deadlock: counted once per request, from what the worker reported.
    requests = {(r.get('user'), r.get('rid'), r.get('action')): r for r in rows if r.get('rid')}
    retried_deadlocks = sum(1 for r in requests.values() if 'deadlock' in (r.get('retried') or []) or r.get('busy_reason') == 'deadlock')
    retried_lock_waits = sum(1 for r in requests.values() if 'lock_timeout' in (r.get('retried') or []))
    busy = sum(1 for r in requests.values() if r.get('result') == 'busy')
    times = sorted(float(r['ms']) for r in rows if isinstance(r.get('ms'), (int, float)) and not str(r.get('result', '')).startswith('error:worker_'))
    pct = lambda q: times[min(len(times) - 1, int(round(q * (len(times) - 1))))] if times else 0
    summary = {'round': name, 'calls': len(calls), 'results': dict(res), 'max_ms': max((r.get('ms') or 0) for r in rows) if rows else 0,
               'median_ms': pct(0.5), 'p95_ms': pct(0.95), 'timed_results': len(times),
               'late_starters': late, 'deadlocks': res.get('error:deadlock', 0) + retried_deadlocks, 'retried_deadlocks': retried_deadlocks,
               'retried_lock_waits': retried_lock_waits, 'busy_requests': busy, 'lock_timeouts': res.get('error:lock_timeout', 0),
               'worker_failures': sum(v for k, v in res.items() if k.startswith('error:worker_')),
               'db_errors': sum(v for k, v in res.items() if k.startswith('error:') and k != 'error:injected' and not k.startswith('error:worker_'))}
    REPORT['rounds'].append(summary)
    with open(os.path.join(OUT, name + '.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump(rows, f, indent=1)
    print(f"  {name}: {len(calls)} calls {dict(res)} | max {summary['max_ms']} ms | late {late}")
    expect(f'{name}: the round ran', len(calls) > 0, 'no calls: nothing to test in this round')
    expect(f'{name}: every worker completed', summary['worker_failures'] == 0, json.dumps(dict(res)))
    allowed = res.get('error:lock_timeout', 0) if 'lock-timeout' in name else 0
    expect(f'{name}: no unexpected database errors (deadlocks, other errors)', summary['db_errors'] - allowed == 0, json.dumps(dict(res)))
    expect(f'{name}: no deadlock, not even one the application retried', retried_deadlocks == 0, json.dumps({'retried_deadlocks': retried_deadlocks}))
    if not expect_busy:
        expect(f'{name}: no request gave up as busy (all contention resolved inside the lock wait)', busy == 0 and retried_lock_waits == 0,
               json.dumps({'busy': busy, 'retried_lock_waits': retried_lock_waits}))
    return rows


def expect(name, ok, detail=''):
    REPORT['expectations'].append({'check': name, 'ok': bool(ok), 'detail': detail})
    print(f"    [{'ok' if ok else 'FAIL'}] {name}{' - ' + detail if detail and not ok else ''}")
    return bool(ok)


def by(rows, key):
    g = collections.defaultdict(list)
    for r in rows:
        g[r.get(key)].append(r.get('result'))
    return g


def holder(table, rid, secs):
    p = subprocess.Popen(['php', K, 'hold', table, str(rid), str(secs)], cwd=APP, env=ENV, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    line = p.stdout.readline()
    if '"held"' not in line:
        raise SystemExit('stopped: the lock holder did not start')
    return p


def phase4(n):
    print('Phase 4: preparation')
    items = php('p4pick', n, 2)['picked']   # [[id, version, qty]]
    if len(items) < 2:
        raise SystemExit('stopped: not enough pending multi-portion HOT items in the synthetic data')
    # R1: duplicate request ids and stale versions, same instant.
    calls = []
    for i, v, q in items:
        calls += [(['p4act', 'sim_hot', 'ack_start', i, v, '-', f'kc4-A-{i}'], None), (['p4act', 'sim_hot', 'ack_start', i, v, '-', f'kc4-A-{i}'], None),
                  (['p4act', 'sim_hot', 'ack_start', i, v, '-', f'kc4-B-{i}'], None), (['p4act', 'sim_hot2', 'ack_start', i, v, '-', f'kc4-C-{i}'], None)]
    g = by(concurrent('p4-r1-duplicates-and-stale', calls), 'id')
    expect('P4 R1: each item acknowledged and started exactly once', all(g[i].count('acknowledged_started') == 1 for i, _, _ in items))
    expect('P4 R1: every other call refused as duplicate or stale', all(set(g[i]) - {'acknowledged_started'} <= {'duplicate', 'stale'} for i, _, _ in items))

    # R2: overlapping selections (three people, three overlapping pairs).
    tri = php('p4pick', 3 * max(2, n // 2), 1)['picked']
    calls = []
    for k in range(0, len(tri) - 2, 3):
        (a, va, _), (b, vb, _), (c, vc, _) = tri[k:k + 3]
        calls += [(['p4act', 'sim_hot', 'ack_start', f'{a},{b}', f'{va},{vb}', '-', f'kc4-X-{a}'], None),
                  (['p4act', 'sim_hot2', 'ack_start', f'{b},{c}', f'{vb},{vc}', '-', f'kc4-Y-{b}'], None),
                  (['p4act', 'sim_hot', 'ack_start', f'{c},{a}', f'{vc},{va}', '-', f'kc4-Z-{c}'], None)]
    g = by(concurrent('p4-r2-overlapping-selections', calls), 'id')
    used = [t[0] for t in tri[:len(tri) - len(tri) % 3]]
    expect('P4 R2: each item in overlapping selections applied exactly once', all(g[i].count('acknowledged_started') == 1 for i in used))

    # R3: partial quantities, same version (one wins). R4: partial quantities without a version (all apply in turn, none lost).
    st = {r['id']: r for r in php('p4state', ','.join(str(i) for i, _, _ in items), many=True)}
    half = len(items) // 2
    calls = []
    for i, _, _ in items[:half]:
        calls += [(['p4act', 'sim_hot', 'ready', i, st[i]['version'], 1, f'kc4-R3a-{i}'], None), (['p4act', 'sim_hot2', 'ready', i, st[i]['version'], 1, f'kc4-R3b-{i}'], None)]
    g = by(concurrent('p4-r3-partial-same-version', calls), 'id')
    expect('P4 R3: one partial update per item, the other stale', all(sorted(g[i]) == ['partially_ready', 'stale'] for i, _, _ in items[:half]), json.dumps({i: g[i] for i, _, _ in items[:half]}))
    calls = []
    for i, _, q in items[half:]:
        calls += [(['p4act', 'sim_hot' if k % 2 else 'sim_hot2', 'ready', i, '-', 1, f'kc4-R4-{i}-{k}'], None) for k in range(int(q) + 1)]
    g = by(concurrent('p4-r4-partial-unversioned', calls), 'id')
    after = {r['id']: r for r in php('p4state', ','.join(str(i) for i, _, _ in items[half:]), many=True)}
    expect('P4 R4: unversioned partial updates all counted (no lost update)', all(after[i]['ready'] == q and after[i]['status'] == 'ready'
           and g[i].count('partially_ready') == q - 1 and g[i].count('ready') == 1 for i, _, q in items[half:]), json.dumps(after))

    p4_mode_switch(n, 'p4-r5-mode-switch-during-preparation', 'P4 R5')

    # F1: lock timeout while another transaction holds the row; nothing saved; retry succeeds.
    [[f, fv, _]] = php('p4pick', 1, 1)['picked']
    h = holder('kitchen_work_items', f, 12)
    rows = concurrent('p4-f1-lock-timeout', [(['p4act', 'sim_hot', 'ack_start', f, fv, '-', 'kc-fail-lt4-1'], {'KCONC_LOCK_WAIT': '2'}),
                                             (['p4act', 'sim_hot2', 'ack_start', f, fv, '-', 'kc-fail-lt4-2'], {'KCONC_LOCK_WAIT': '2'})], delay=4)
    h.communicate()
    s = php('p4state', f)
    if not SELFTEST:
        expect('P4 F1: both calls hit the lock timeout', all(r['result'] == 'error:lock_timeout' for r in rows), json.dumps(rows))
        expect('P4 F1: the item is unchanged after the timeouts', s['version'] == fv and s['events'] == 0, json.dumps(s))
    if SELFTEST:   # SQLite ignores FOR UPDATE: the first call simply wins
        expect('P4 F1 (selftest): one call applied', [r['result'] for r in rows].count('acknowledged_started') == 1, json.dumps(rows))
    else:
        retry = php('p4act', 'sim_hot', 'ack_start', f, fv, '-', 'kc4-F1-retry', 0)
        expect('P4 F1: a retry after the lock is released succeeds', retry.get('result') == 'acknowledged_started', json.dumps(retry))

    # F2: injected failure after the item update, before its event: the whole transaction rolls back.
    [[g2, gv, _]] = php('p4pick', 1, 1)['picked']
    r = php('p4act', 'sim_hot', 'ack_start', g2, gv, '-', 'kc-fail-inj4', 0, env={'KCONC_FAIL_ON': 'kitchen_work_item_events'}, check=False)
    s = php('p4state', g2)
    expect('P4 F2: injected failure reported', isinstance(r, dict) and r.get('result') == 'error:injected', json.dumps(r))
    expect('P4 F2: the item update was rolled back with it', s['version'] == gv and s['status'] == 'pending' and s['events'] == 0, json.dumps(s))
    r = php('p4act', 'sim_hot', 'ack_start', g2, gv, '-', 'kc4-F2-retry', 0)
    expect('P4 F2: the next attempt succeeds', r.get('result') == 'acknowledged_started', json.dumps(r))
    REPORT['rounds'].append({'round': 'p4-f2-injected-failure', 'calls': 2, 'results': {'error:injected': 1, 'acknowledged_started': 1}})


def p4_mode_switch(n, name, label, restore_default=False):
    # R5 (Phase 5A refinements): HOT is switched to acknowledgement-only by two configurers at the same instant as cooks record
    # Ready on items already in preparation. Each item keeps the mode it was created with, every Ready applies, one switch wins.
    m5 = php('p4pick', 2 * max(2, n // 2), 1)['picked']
    if len(m5) < 2:
        raise SystemExit('stopped: not enough pending HOT items for the mode-switch round')
    for i, v, _ in m5:
        php('p4act', 'sim_hot', 'ack_start', i, v, '-', f'kc4-M0-{i}', 0)
    ids = ','.join(str(i) for i, _, _ in m5)
    before = {r['id']: r for r in php('p4state', ids, many=True)}
    expect(f'{label}: precondition: items recorded in preparation mode at creation, now Preparing',
           all(r['mode'] == 'preparation' and r['basis'] == 'configured_at_creation' and r['status'] == 'preparing' for r in before.values()), json.dumps(before))
    s0 = php('p4settingstate')
    expect(f'{label}: precondition: HOT tracks preparation', s0['value'] == 1, json.dumps(s0))
    calls = [(['p4act', 'sim_hot' if k % 2 else 'sim_hot2', 'ready', i, before[i]['version'], 1, f'kc4-M-{i}'], None) for k, (i, _, _) in enumerate(m5)]
    calls += [(['p4setting', 'sim_supervisor', 0, 1, 'kc4-M-set1'], None), (['p4setting', 'sim_lead1', 0, 1, 'kc4-M-set2'], None)]
    rows = concurrent(name, calls)
    item_rows = [r for r in rows if r.get('action') == 'ready']
    set_rows = [r for r in rows if r.get('action') == 'track_preparation']
    after = {r['id']: r for r in php('p4state', ids, many=True)}
    s1 = php('p4settingstate')
    expect(f'{label}: every Ready applied (none refused as not tracking)', len(item_rows) == len(m5) and all(r['result'] in ('ready', 'partially_ready') for r in item_rows), json.dumps(item_rows))
    expect(f'{label}: exactly one concurrent switch applied, the other refused as stale', sorted(r['result'] for r in set_rows) == ['changed', 'refused:stale'], json.dumps(set_rows))
    expect(f'{label}: the setting changed once (one change record)', s1['value'] == 0 and s1['changes'] == s0['changes'] + 1, json.dumps([s0, s1]))
    expect(f'{label}: every item kept its recorded mode and basis', all(after[i]['mode'] == 'preparation' and after[i]['basis'] == 'configured_at_creation' for i in after), json.dumps(after))
    expect(f'{label}: one Ready portion counted per item (no lost update)', all(after[i]['ready'] == before[i]['ready'] + 1 for i in after), json.dumps(after))
    # After the switch, the items created under preparation can still be finished.
    rest = [r for r in after.values() if r['status'] != 'ready']
    done = [php('p4act', 'sim_hot', 'ready', r['id'], r['version'], '-', f'kc4-M2-{r["id"]}', 0) for r in rest]
    expect(f'{label}: items created under preparation are still finished after the switch', all(d.get('result') == 'ready' for d in done), json.dumps(done))
    if restore_default:   # retest: back to the system default, so the next iteration again starts without a station row
        back = php('p4setting', 'sim_supervisor', '-', 0, f'kc4-M-reset-{name}', 0)
        st = php('p4settingstate')
        expect(f'{label}: HOT reset to the default for the next iteration', back.get('result') == 'changed' and st['value'] == 1 and not st['station_row'], json.dumps([back, st]))
    else:
        back = php('p4setting', 'sim_supervisor', 1, 0, 'kc4-M-restore', 0)
        expect(f'{label}: HOT switched back for the later rounds', back.get('result') == 'changed' and php('p4settingstate')['value'] == 1, json.dumps(back))


def nl_holder(secs, namespace=None):
    p = subprocess.Popen(['php', K, 'nlhold', str(secs)] + ([namespace] if namespace else []), cwd=APP, env=ENV, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    line = p.stdout.readline()
    if '"held"' not in line:
        raise SystemExit('stopped: the settings-lock holder did not start')
    return p, json.loads(line)


def phase_nl(n):
    """The named settings lock: first-time changes at different stations, contention, namespacing, every path on one connection."""
    print('Named settings lock')
    stations = ['HOT', 'BAR', 'PASTRY']
    users = ['sim_supervisor', 'sim_lead1', 'sim_lead2']
    keys = [('monitor.cancel_ack_overdue_seconds', 180), ('monitor.ack_overdue_seconds', 600)]
    # R1: every station's first change of two keys, plus a system-only key, all at the same instant (7 first-time rows).
    before = {(st, k): php('nlsettingstate', k, st) for st in stations for k, _ in keys}
    sys0 = php('nlsettingstate', 'monitor.window_hours', '-')
    calls = [(['nlsetting', users[(i + j) % 3], st, k, v, before[(st, k)]['value'], f'kc-nl1-{st}-{j}'], None)
             for i, st in enumerate(stations) for j, (k, v) in enumerate(keys)]
    calls.append((['nlsetting', 'sim_lead2', '-', 'monitor.window_hours', sys0['value'] + 1, sys0['value'], 'kc-nl1-system'], None))
    rows = concurrent('nl-r1-first-changes-at-different-stations', calls)
    after = {(st, k): php('nlsettingstate', k, st) for st in stations for k, _ in keys}
    sys1 = php('nlsettingstate', 'monitor.window_hours', '-')
    expect('NL R1: precondition: no station row existed for these keys', not any(b['row'] for b in before.values()), json.dumps({f'{a}|{b}': v for (a, b), v in before.items()}))
    expect('NL R1: every first-time change applied (no deadlock, no stale, no busy)', len(rows) == len(calls) and all(r['result'] == 'changed' for r in rows), json.dumps(rows))
    expect('NL R1: one change record and the new value per station and key', all(after[(st, k)]['value'] == v and after[(st, k)]['changes'] == before[(st, k)]['changes'] + 1
           for st in stations for k, v in keys) and sys1['changes'] == sys0['changes'] + 1, json.dumps({f'{a}|{b}': v for (a, b), v in after.items()}))
    if not SELFTEST:
        expect('NL R1: no session still holds the lock after its change, and each kept its session', all(r.get('holds_lock_after') is False and r.get('same_connection') for r in rows), json.dumps(rows))
        ms = sorted(r['ms'] for r in rows)
        REPORT['nl_r1_ms'] = ms
        expect('NL R1: contention acceptable (slowest of 7 serialised changes under 2 s)', ms[-1] < 2000, json.dumps(ms))
    if SELFTEST:
        return
    # R2: another session holds this database's settings lock: every change waits the bounded 2 s, is refused and writes nothing.
    h, held = nl_holder(8)
    k2 = 'monitor.cancel_ack_overdue_seconds'
    s0 = {st: php('nlsettingstate', k2, st) for st in stations}
    calls = [(['nlsetting', users[i], st, k2, 240, s0[st]['value'], f'kc-nl2-{st}'], {'KCONC_SETTINGS_LOCK_SECONDS': '2'}) for i, st in enumerate(stations)]
    rows = concurrent('nl-r2-lock-held-elsewhere', calls, delay=3)
    s1 = {st: php('nlsettingstate', k2, st) for st in stations}
    h.communicate()
    expect('NL R2: the holder used the application lock name for this database', held.get('same_name_as_application') is True, json.dumps(held))
    expect('NL R2: every change refused as busy after the bounded wait (about 2 s)', all(r['result'] == 'refused:busy' and 1900 <= r['ms'] < 4000 for r in rows), json.dumps(rows))
    expect('NL R2: nothing written while the lock was held elsewhere', s1 == s0, json.dumps([s0, s1]))
    expect('NL R2: a refused session holds no lock afterwards', all(r.get('holds_lock_after') is False and r.get('same_connection') for r in rows), json.dumps(rows))
    retry = [php('nlsetting', 'sim_supervisor', st, k2, 240, s0[st]['value'], f'kc-nl2-retry-{st}', 0) for st in stations]
    expect('NL R2: after the holder released it, each change succeeds', all(r.get('result') == 'changed' and r.get('holds_lock_after') is False for r in retry), json.dumps(retry))
    # R3: a lock with the same purpose for another database name does not block this database.
    h, held = nl_holder(8, 'gfs_kitchen_conc_other')
    s0 = {st: php('nlsettingstate', k2, st) for st in stations}
    calls = [(['nlsetting', users[i], st, k2, 300, s0[st]['value'], f'kc-nl3-{st}'], {'KCONC_SETTINGS_LOCK_SECONDS': '2'}) for i, st in enumerate(stations)]
    rows = concurrent('nl-r3-other-namespace-does-not-block', calls, delay=3)
    h.communicate()
    expect('NL R3: the holder used a different lock name', held.get('same_name_as_application') is False, json.dumps(held))
    expect('NL R3: every change applied without waiting for it (under 1 s)', all(r['result'] == 'changed' and r['ms'] < 1000 and r.get('holds_lock_after') is False for r in rows), json.dumps(rows))
    # S1: every path, one process and connection: success, early returns, stale, validation and exception rollbacks, a call inside
    # a transaction, a lock held by another session, reuse, restore. After each: no lock left, same session, writes as expected.
    seq = php('nlsequence', many=True)
    with open(os.path.join(OUT, 'nl-s1-every-path-one-connection.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump(seq, f, indent=1)
    by_step = {r['step']: r for r in seq}
    REPORT['rounds'].append({'round': 'nl-s1-every-path-one-connection', 'calls': len(seq), 'results': dict(collections.Counter(r['result'] for r in seq)),
                             'deadlocks': 0, 'lock_timeouts': 0, 'db_errors': sum(1 for r in seq if r['result'].startswith('error:') and r['result'] != 'error:injected'), 'worker_failures': 0})
    print(f"  nl-s1-every-path-one-connection: {len(seq)} steps {dict(collections.Counter(r['result'] for r in seq))}")
    want = {'success': ('changed', 1), 'early return: same value': ('changed', 0), 'early return: reset without a row': ('changed', 0),
            'stale refusal': ('refused:stale', 0), 'validation rollback': ('refused:invalid', 0), 'exception rollback': ('error:injected', 0),
            'called inside a transaction': ('refused:inside_transaction', 0), 'lock held by another session': ('refused:busy', 0),
            'connection reused after contention': ('changed', 1), 'restore the default': ('changed', 1)}
    for label, (res, added) in want.items():
        r = by_step.get(label, {})
        expect(f'NL S1 {label}: {res}, {added} change record(s)', r.get('result') == res and r.get('changes_added') == added, json.dumps(r))
        expect(f'NL S1 {label}: no lock left, same session, no open transaction', r.get('lock_free_main') and r.get('lock_free_other') and r.get('same_connection')
               and r.get('transaction_level_after') == 0, json.dumps(r))
        if res != 'refused:inside_transaction':
            expect(f'NL S1 {label}: GET_LOCK and RELEASE_LOCK outside any transaction', r.get('get_lock_levels') == [0] and (r.get('release_levels') == [0] or res == 'refused:busy'),
                   json.dumps(r))
        if added:
            expect(f'NL S1 {label}: the lock was held by this session while writing', r.get('held_by_this_session_while_writing') == [True], json.dumps(r))
    expect('NL S1: a refused-as-busy change released nothing it did not hold', by_step.get('lock held by another session', {}).get('release_levels') == [], json.dumps(by_step.get('lock held by another session')))
    expect('NL S1: the busy refusal waited the bounded 1 s', 900 <= (by_step.get('lock held by another session', {}).get('ms') or 0) < 3000, json.dumps(by_step.get('lock held by another session')))
    expect('NL S1: rollbacks left the values unchanged', all(by_step.get(x, {}).get('value_after') == by_step.get(x, {}).get('value_before')
           for x in ('stale refusal', 'exception rollback', 'called inside a transaction', 'lock held by another session'))
           and by_step.get('validation rollback', {}).get('row_after') is False, json.dumps(seq))
    end = by_step.get('free for another session at the end', {})
    expect('NL S1: the lock is free for another session at the end, and its name is scoped to this database', end.get('result') == 'acquired' and end.get('lock_name_scoped') is True, json.dumps(end))


def phase5(n):
    print('Phase 5: recovery')
    php('freshen')
    sends = php('p5setup', n)['sends']   # [order, station, a, b, hash a, hash b, hash ab]
    if len(sends) < 2:
        raise SystemExit('stopped: not enough recoverable synthetic sends')
    orders = ','.join(str(s[0]) for s in sends)
    calls = []
    for o, st, a, b, ha, hb, hab in sends:
        calls += [(['p5request', 'sim_hot', f'kc5-A-{o}', o, st, a, ha], None), (['p5request', 'sim_hot', f'kc5-A-{o}', o, st, a, ha], None),
                  (['p5request', 'sim_hot2', f'kc5-B-{o}', o, st, b, hb], None), (['p5request', 'sim_hot', f'kc5-C-{o}', o, st, f'{a},{b}', hab], None)]
    rows = concurrent('p5-r1-duplicate-and-overlapping-requests', calls)
    att = php('p5attempts', orders)['attempts']
    per = collections.Counter()
    for o, *_ in sends:
        ids = {r.get('attempt') for r in rows if r.get('order') == o and r.get('rid') == f'kc5-A-{o}' and r.get('result') == 'requested'}
        per[o] = len(ids)
    expect('P5 R1: a repeated request returns the same attempt', all(v <= 1 for v in per.values()))
    expect('P5 R1: at most two attempts per send (only non-overlapping selections)', len(att) <= 2 * len(sends), f'{len(att)} attempts for {len(sends)} sends')

    # R2: concurrent authorisations and a rejection on the same version.
    att = [x for x in php('p5attempts', orders)['attempts'] if x[2] == 'requested']
    calls = []
    for x, v, _ in att:
        calls += [(['p5act', 'sim_supervisor', 'authorise', x, v, f'kc5-au1-{x}'], None), (['p5act', 'sim_manager', 'authorise', x, v, f'kc5-au2-{x}'], None),
                  (['p5act', 'sim_manager', 'reject', x, v, f'kc5-rj-{x}'], None)]
    g = by(concurrent('p5-r2-concurrent-authorisations', calls), 'attempt')
    expect('P5 R2: exactly one decision applied per attempt', all(sum(1 for r in g[x] if r in ('authorised', 'rejected')) == 1 for x, _, _ in att), json.dumps(g))

    # R3: stale decisions (an old version) change nothing.
    before = php('p5attempts', orders)['attempts']
    calls = []
    for x, v, _ in before:
        calls += [(['p5act', 'sim_supervisor', 'reject', x, v - 1, f'kc5-st1-{x}'], None), (['p5act', 'sim_manager', 'authorise', x, v - 1, f'kc5-st2-{x}'], None)]
    rows = concurrent('p5-r3-stale-decisions', calls)
    expect('P5 R3: every stale decision refused', all(r.get('result', '').startswith('refused:') for r in rows))
    expect('P5 R3: no attempt changed', php('p5attempts', orders)['attempts'] == before)

    # R4: generate, then simultaneous handoffs (and a repeated submission).
    for x, v, s in php('p5attempts', orders)['attempts']:
        if s == 'authorised':
            php('p5act', 'sim_supervisor', 'generate', x, v, f'kc5-gen-{x}', 0)
    ready = [x for x in php('p5attempts', orders)['attempts'] if x[2] == 'document_generated']
    calls = []
    for x, v, _ in ready:
        calls += [(['p5act', 'sim_supervisor', 'handoff', x, v, f'kc5-h1-{x}'], None), (['p5act', 'sim_manager', 'handoff', x, v, f'kc5-h2-{x}'], None),
                  (['p5act', 'sim_supervisor', 'handoff', x, v, f'kc5-h1-{x}'], None)]
    g = by(concurrent('p5-r4-simultaneous-handoffs', calls), 'attempt')
    expect('P5 R4: exactly one handoff per attempt', all(g[x].count('handed_off') == 1 for x, _, _ in ready), json.dumps(g))

    # R5: two cooks report the receipt at once.
    off = [x for x in php('p5attempts', orders)['attempts'] if x[2] == 'handed_off']
    calls = []
    for x, v, _ in off:
        calls += [(['p5act', 'sim_hot', 'receipt', x, v, f'kc5-rc1-{x}'], None), (['p5act', 'sim_hot2', 'receipt', x, v, f'kc5-rc2-{x}'], None)]
    g = by(concurrent('p5-r5-simultaneous-receipts', calls), 'attempt')
    expect('P5 R5: exactly one receipt statement per attempt', all(g[x].count('receipt_reported') == 1 for x, _, _ in off), json.dumps(g))

    # ── Phase 5A refinements: two-minute cooldown, concurrent overrides, self-authorisation ──
    cfg = php('cfg')
    expect('P5 cooldown is the fixed 120 s from configuration, self-authorisation off', cfg == {'cooldown_seconds': 120, 'allow_self_authorise': False}, json.dumps(cfg))
    deliv = php('p5delivered', n)['delivered']   # [attempt, order, station, items, seconds left]
    if len(deliv) < 2:
        raise SystemExit('stopped: not enough delivered copies for the cooldown rounds')
    if min(d[4] for d in deliv) < 45:
        raise SystemExit('stopped: the cooldown of the delivered copies is nearly over; the rounds would not test it')
    orders5 = ','.join(sorted({str(d[1]) for d in deliv}))
    n_before = len(php('p5attempts', orders5)['attempts'])
    opts = lambda extra: {'KCONC_REQ_OPTS': json.dumps({'repeat': True, 'reason_code': 'not_received', **extra})}

    # R6: inside the cooldown, every repeat is refused, also an override flag from someone without the permission.
    calls = []
    for x, o, st, items, _ in deliv:
        calls += [(['p5request', 'sim_hot', f'kc5-cd1-{x}', o, st, items, '-'], opts({'reason_text': 'Concurrency test R6: still missing at HOT.'})),
                  (['p5request', 'sim_hot2', f'kc5-cd2-{x}', o, st, items, '-'], opts({'reason_text': 'Concurrency test R6: second cook, still missing.'})),
                  (['p5request', 'sim_hot', f'kc5-cd3-{x}', o, st, items, '-'],
                   opts({'reason_text': 'Concurrency test R6: cook tries the override.', 'override_cooldown': True, 'override_reason': 'Cook without the override permission.'}))]
    rows = concurrent('p5-r6-cooldown-enforced', calls)
    expect('P5 R6: every request inside the cooldown refused (cooldown; override without permission: not permitted)',
           all(r['result'] == ('refused:not_permitted' if r['rid'].startswith('kc5-cd3') else 'refused:cooldown') for r in rows), json.dumps([r['result'] for r in rows]))
    expect('P5 R6: no attempt created inside the cooldown', len(php('p5attempts', orders5)['attempts']) == n_before)

    # R7: concurrent overrides by two leads (one repeated submission, one with a too-short reason) on every copy but the last.
    over, keep = deliv[:-1], deliv[-1]
    calls = []
    for x, o, st, items, _ in over:
        ok_reason = {'override_cooldown': True, 'override_reason': 'HOT printer jammed again; the pass needs the copy now.'}
        calls += [(['p5request', 'sim_lead1', f'kc5-ov1-{x}', o, st, items, '-'], opts({'reason_text': 'Concurrency test R7: lead 1 overrides.', **ok_reason})),
                  (['p5request', 'sim_lead1', f'kc5-ov1-{x}', o, st, items, '-'], opts({'reason_text': 'Concurrency test R7: lead 1 overrides.', **ok_reason})),
                  (['p5request', 'sim_lead2', f'kc5-ov2-{x}', o, st, items, '-'], opts({'reason_text': 'Concurrency test R7: lead 2 overrides.', **ok_reason})),
                  (['p5request', 'sim_lead2', f'kc5-ov3-{x}', o, st, items, '-'],
                   opts({'reason_text': 'Concurrency test R7: short override reason.', 'override_cooldown': True, 'override_reason': 'too short'}))]
    rows = concurrent('p5-r7-concurrent-cooldown-overrides', calls)
    made = {}
    for x, o, *_ in over:
        mine = [r for r in rows if r['rid'].endswith(f'-{x}')]
        ids = {r['attempt'] for r in mine if r['result'] == 'requested'}
        made[x] = (ids, mine)
    expect('P5 R7: exactly one override copy per delivered copy', all(len(ids) == 1 for ids, _ in made.values()), json.dumps({x: sorted(i) for x, (i, _) in made.items()}))
    expect('P5 R7: the repeated submission returns the same attempt',
           all(len({r.get('attempt') for r in mine if r['rid'] == f'kc5-ov1-{x}' and r['result'] == 'requested'}) <= 1 for x, (_, mine) in made.items()))
    expect('P5 R7: every other call refused as overlapping, or for its short reason',
           all(r['result'] in ('requested', 'refused:overlapping', 'refused:override_reason') for r in rows)
           and all(r['result'] != 'requested' for r in rows if r['rid'].startswith('kc5-ov3')), json.dumps([r['result'] for r in rows]))
    who = {x: php('p5who', next(iter(ids))) for x, (ids, _) in made.items() if len(ids) == 1}
    expect('P5 R7: each override copy is a repeat with exactly one override event, requested by a lead',
           all(w['is_repeat'] and w['override_events'] == 1 and w['requested_by'] in ('sim_lead1', 'sim_lead2') for w in who.values()), json.dumps(who))

    # R8: self-authorisation. The requesting lead is refused alone, then races the other lead and a manager: exactly one
    # authorisation, never by the requester.
    calls = []
    race = []
    for x, w in who.items():
        a = w['attempt']
        [[_, v, _]] = [t for t in php('p5attempts', orders5)['attempts'] if t[0] == a]
        php('p5act', 'sim_supervisor', 'review', a, v, f'kc5-rv-{a}', 0)
        v += 1
        alone = php('p5act', w['requested_by'], 'authorise_confirm', a, v, f'kc5-self0-{a}', 0, check=False)
        race.append((a, w['requested_by'], alone))
        other = 'sim_lead2' if w['requested_by'] == 'sim_lead1' else 'sim_lead1'
        calls += [(['p5act', w['requested_by'], 'authorise_confirm', a, v, f'kc5-self-{a}'], None), (['p5act', other, 'authorise_confirm', a, v, f'kc5-oth-{a}'], None),
                  (['p5act', 'sim_manager', 'authorise_confirm', a, v, f'kc5-mgr-{a}'], None)]
    expect('P5 R8: the requesting lead (override holder) cannot authorise their own copy', all(r.get('result') == 'refused:self_authorise' for _, _, r in race),
           json.dumps([r for _, _, r in race]))
    g = by(concurrent('p5-r8-self-authorisation-race', calls), 'attempt')
    after = {a: php('p5who', a) for a, _, _ in race}
    expect('P5 R8: exactly one authorisation per override copy', all(g[a].count('authorised') == 1 for a, _, _ in race), json.dumps(g))
    expect('P5 R8: never authorised by its requester', all(after[a]['authorised_by'] not in (None, req) for a, req, _ in race), json.dumps(after))

    # C1: after the cooldown, a repeat on the copy kept aside needs no override (and gets none).
    x, o, st, items, _ = keep
    left = php('p5delivered', 100000, 'any')['delivered']
    left = next((d[4] for d in left if d[0] == x), 0)
    time.sleep(max(0, left) + 3)
    r = php('p5request', 'sim_hot', f'kc5-exp-{x}', o, st, items, '-', 0, env=opts({'reason_text': 'Concurrency test C1: still missing after two minutes.'}), check=False)
    w = php('p5who', r['attempt']) if r.get('result') == 'requested' else {}
    expect('P5 C1: after the cooldown a repeat is accepted without an override', r.get('result') == 'requested' and w.get('is_repeat') and w.get('override_events') == 0,
           json.dumps([r, w]))
    REPORT['rounds'].append({'round': 'p5-c1-cooldown-expiry', 'calls': 1, 'results': {r.get('result', '?'): 1}, 'waited_s': max(0, left) + 3})

    # F3: lock timeout on an attempt held by another transaction.
    php('freshen')
    [[o, st, a, b, ha, hb, hab]] = php('p5setup', 1)['sends']
    php('p5request', 'sim_hot', f'kc5-F3-{o}', o, st, a, ha, 0)
    [[x, v, _]] = php('p5attempts', o)['attempts']
    h = holder('kitchen_recovery_attempts', x, 12)
    rows = concurrent('p5-f3-lock-timeout', [(['p5act', 'sim_supervisor', 'authorise', x, v, 'kc-fail-lt5'], {'KCONC_LOCK_WAIT': '2'})], delay=4)
    h.communicate()
    if not SELFTEST:
        expect('P5 F3: the decision hit the lock timeout', rows[0]['result'] == 'error:lock_timeout', json.dumps(rows))
        expect('P5 F3: the attempt is unchanged after the timeout', php('p5attempts', o)['attempts'] == [[x, v, 'requested']])
    if SELFTEST:
        expect('P5 F3 (selftest): the decision applied', rows[0]['result'] == 'authorised', json.dumps(rows))
    else:
        r = php('p5act', 'sim_supervisor', 'authorise', x, v, 'kc5-F3-retry', 0, check=False)
        expect('P5 F3: a retry after the lock is released succeeds', r.get('result') == 'authorised', json.dumps(r))

    # F4: injected failure while snapshotting the lines of a new request: no case, attempt or event is left behind.
    php('freshen')
    [[o, st, a, b, ha, hb, hab]] = php('p5setup', 1)['sends']
    r = php('p5request', 'sim_hot', 'kc-fail-inj5r', o, st, a, ha, 0, env={'KCONC_FAIL_ON': 'kitchen_recovery_attempt_lines'}, check=False)
    expect('P5 F4: injected failure reported', isinstance(r, dict) and r.get('result') == 'error:injected', json.dumps(r))
    expect('P5 F4: nothing left behind for that send', php('p5attempts', o)['attempts'] == [])
    r = php('p5request', 'sim_hot', f'kc5-F4-{o}', o, st, a, ha, 0)
    expect('P5 F4: the next request succeeds', r.get('result') == 'requested', json.dumps(r))

    # F5: injected failure while recording the decision event: the status change rolls back.
    [[x, v, _]] = php('p5attempts', o)['attempts']
    r = php('p5act', 'sim_supervisor', 'authorise', x, v, 'kc-fail-inj5a', 0, env={'KCONC_FAIL_ON': 'kitchen_recovery_events'}, check=False)
    expect('P5 F5: injected failure reported', isinstance(r, dict) and r.get('result') == 'error:injected', json.dumps(r))
    expect('P5 F5: the attempt is unchanged', php('p5attempts', o)['attempts'] == [[x, v, 'requested']])
    r = php('p5act', 'sim_supervisor', 'authorise', x, v, 'kc5-F5-retry', 0)
    expect('P5 F5: the next decision succeeds', r.get('result') == 'authorised', json.dumps(r))
    REPORT['rounds'].append({'round': 'p5-f4-f5-injected-failures', 'calls': 4, 'results': {'error:injected': 2, 'requested': 1, 'authorised': 1}})


def phase6b(n):
    """Phase 6B collection and service (definitions written 2026-12-23; not run: the disposable database needs the
    2026_12_30_000001 migration and a re-preparation first, which needs the user's approval)."""
    print('Phase 6B: collection and service')
    php('freshen')
    items = php('p6bsetup', 3 * n, 3)['picked']   # [[line, version, fingerprint, qty]]
    if len(items) < 3 * n:
        raise SystemExit('stopped: not enough ready multi-portion HOT items for the service rounds')
    a, b, c = items[:n], items[n:2 * n], items[2 * n:]
    o = lambda d: json.dumps(d, separators=(',', ':'))

    # R1: two runners collect the same portions from the same screen, plus a repeated tap: one collection per item.
    calls = []
    for line, v, fp, q in a:
        calls += [(['p6bact', 'sim_runner', 'collect', line, v, fp, '-', f'kc6-A-{line}', '-'], None),
                  (['p6bact', 'sim_runner', 'collect', line, v, fp, '-', f'kc6-A-{line}', '-'], None),
                  (['p6bact', 'sim_runner2', 'collect', line, v, fp, '-', f'kc6-B-{line}', '-'], None)]
    g = by(concurrent('p6b-r1-two-runners-same-portions', calls), 'id')
    expect('P6B R1: each item collected exactly once', all(g[line].count('collected') == 1 for line, _, _, _ in a), json.dumps(g))
    expect('P6B R1: every other call refused as duplicate or stale', all(set(g[line]) - {'collected'} <= {'duplicate', 'stale'} for line, _, _, _ in a))
    st = {r['id']: r for r in php('p6bstate', ','.join(str(x[0]) for x in a), many=True)}
    expect('P6B R1: collected equals the ready quantity, one event per item', all(st[line]['collected'] == q and st[line]['events'] == 1 for line, _, _, q in a), json.dumps(st))

    # R2: overlapping partial collections without a version: every portion collected once, never more than were ready.
    calls = []
    for line, _, _, q in b:
        calls += [(['p6bact', 'sim_runner' if k % 2 else 'sim_runner2', 'collect', line, '-', '-', 1, f'kc6-R2-{line}-{k}', '-'], None) for k in range(int(q) + 2)]
    g = by(concurrent('p6b-r2-overlapping-partial-collections', calls), 'id')
    st = {r['id']: r for r in php('p6bstate', ','.join(str(x[0]) for x in b), many=True)}
    expect('P6B R2: exactly the ready quantity collected, the extra calls refused (no over-collection, no lost update)',
           all(st[line]['collected'] == q and g[line].count('quantity_exceeds') + g[line].count('nothing_to_collect') == 2
               and g[line].count('partially_collected') + g[line].count('collected') == int(q) for line, _, _, q in b), json.dumps({'state': st, 'results': g}))
    expect('P6B R2: the holdings add up to the collected quantity', all(abs(sum(st[line]['holdings'].values()) - q) < 0.0005 for line, _, _, q in b), json.dumps(st))

    # R3: simultaneous serve of the same portions (the collector and a head waiter, same version): served once.
    calls = []
    for line, _, _, q in a:
        s = php('p6bstate', line)
        holder_user = next(iter(s['holdings']), None)
        if holder_user is None:
            continue
        calls += [(['p6bact', holder_user, 'serve', line, s['version'], '-', '-', f'kc6-R3a-{line}', '-'], None),
                  (['p6bact', 'sim_waiter', 'serve', line, s['version'], '-', '-', f'kc6-R3b-{line}', o({'from_holder_user': holder_user})], None)]
    g = by(concurrent('p6b-r3-simultaneous-serve', calls), 'id')
    st = {r['id']: r for r in php('p6bstate', ','.join(str(x[0]) for x in a), many=True)}
    expect('P6B R3: each item served once, the other call stale; served equals collected', all(sorted(g[line]) == ['served', 'stale'] and st[line]['served'] == st[line]['collected']
           for line, _, _, _ in a), json.dumps({'state': st, 'results': g}))

    # R4: serve and return the same portions at the same moment, no version: never more served plus returned than collected.
    calls = []
    for line, _, _, q in b:
        holders = php('p6bstate', line)['holdings'] or {}   # PHP encodes an empty map as []
        for k, (u, h) in enumerate(holders.items()):
            calls += [(['p6bact', u, 'serve', line, '-', '-', h, f'kc6-R4s-{line}-{k}', '-'], None),
                      (['p6bact', u, 'return', line, '-', '-', h, f'kc6-R4r-{line}-{k}', o({'kind': 'item_problem'})], None)]
    concurrent('p6b-r4-serve-during-return', calls)
    st = {r['id']: r for r in php('p6bstate', ','.join(str(x[0]) for x in b), many=True)}
    expect('P6B R4: served plus returned equals collected for every item (one of each pair applied)', all(abs(st[line]['served'] + st[line]['returned'] - st[line]['collected']) < 0.0005
           for line, _, _, _ in b), json.dumps(st))

    # R5: a mobile retry storm: the same request id five times at once.
    calls = []
    for line, v, fp, q in c[:max(1, n // 2)]:
        calls += [(['p6bact', 'sim_runner', 'collect', line, v, fp, 1, f'kc6-R5-{line}', '-'], None) for _ in range(5)]
    g = by(concurrent('p6b-r5-repeated-mobile-requests', calls), 'id')
    expect('P6B R5: one application per request id, the repeats recognised as duplicates',
           all(g[line].count('partially_collected') == 1 and g[line].count('duplicate') == 4 for line, _, _, _ in c[:max(1, n // 2)]), json.dumps(g))

    # R6: a supervisor correction while the runner serves (same version): one wins, the other is stale.
    calls = []
    for line, _, _, _ in c[:max(1, n // 2)]:
        s = php('p6bstate', line)
        calls += [(['p6bact', 'sim_runner', 'serve', line, s['version'], '-', '-', f'kc6-R6s-{line}', '-'], None),
                  (['p6bact', 'sim_supervisor', 'correct', line, s['version'], '-', '-', f'kc6-R6c-{line}', o({'reason': 'Recount at the pass', 'target': {'collected': 0}})], None)]
    g = by(concurrent('p6b-r6-correction-during-delivery', calls), 'id')
    expect('P6B R6: exactly one of serve and correction applied per item', all(len([r for r in g[line] if r in ('served', 'partially_served', 'corrected')]) == 1 and 'stale' in g[line]
           for line, _, _, _ in c[:max(1, n // 2)]), json.dumps(g))

    # F1: lock timeout while another transaction holds the service line; nothing saved; a retry succeeds.
    line, v, fp, q = c[-1]
    first = php('p6bact', 'sim_runner', 'collect', line, v, fp, 1, f'kc6-F1-first-{line}', '-', 0)
    s0 = php('p6bstate', line)
    sid = php('p6bview', line)
    # Held 20 s: the call (lock wait 2 s, two attempts, 5 s budget, section 21.1) must give up as busy while the lock is still
    # held. The worker session starts at 50 s (the server default), so only the application's own session setting bounds it.
    h = holder('kitchen_service_lines', php('p6bsl', line)['id'], 20) if not SELFTEST else None
    rows = concurrent('p6b-f1-lock-timeout', [(['p6bact', 'sim_runner', 'collect', line, '-', '-', 1, 'kc-fail-lt6r-1', '-'], None)], delay=4, expect_busy=True)
    if h:
        h.communicate()
    s1 = php('p6bstate', line)
    if not SELFTEST:
        expect('P6B F1: the call gave up as busy (lock timeout) inside the 5 s budget, after at most two attempts, a second one only if it fits the budget',
               all(busy_ok(r) for r in rows) and rows, json.dumps(rows))
        expect('P6B F1: the service line is unchanged after the timeout', s1 == s0, json.dumps([s0, s1]))
        retry = php('p6bact', 'sim_runner', 'collect', line, '-', '-', 1, 'kc6-F1-retry', '-', 0)
        expect('P6B F1: a retry after the lock is released succeeds', retry.get('result') in ('partially_collected', 'collected'), json.dumps(retry))
    expect('P6B F1: the first collection applied', first.get('result') in ('partially_collected', 'collected'), json.dumps([first, sid]))

    # F2: injected failure after the service line is written, before its event: nothing is left (not even the new line).
    [[fl, fv, ffp, fq]] = strict_pick(1, 1)
    r = php('p6bact', 'sim_runner', 'collect', fl, fv, ffp, '-', 'kc-fail-inj6', '-', 0, env={'KCONC_FAIL_ON': 'kitchen_service_events'}, check=False)
    s = php('p6bstate', fl)
    expect('P6B F2: injected failure reported', isinstance(r, dict) and r.get('result') == 'error:injected', json.dumps(r))
    expect('P6B F2: no service line or event left behind', not s['exists'] and s['events'] == 0, json.dumps(s))
    r = php('p6bact', 'sim_runner', 'collect', fl, fv, ffp, '-', 'kc6-F2-retry', '-', 0)
    expect('P6B F2: the next attempt succeeds', r.get('result') == 'collected', json.dumps(r))
    REPORT['rounds'].append({'round': 'p6b-f2-injected-failure', 'calls': 2, 'results': {'error:injected': 1, 'collected': 1}})


def strict_pick(count, minq=1, mode='full'):
    """p6bsetup that fails closed: a round that cannot get every item it needs stops the run (never runs short)."""
    got = php('p6bsetup', count, minq, mode)['picked']
    if len(got) < count:
        raise SystemExit(f'stopped: p6bsetup gave {len(got)} of {count} {mode} items (minimum {minq} portions)')
    return got


def phase6b_more(n):
    """Phase 6B acceptance cases (2026-12-23): overlapping bulk requests, a cancellation or a table transfer during collection, a retry after a
    response timeout, a stale browser selection, a collector outage, a workflow change, release and withdrawal of the same returned portions,
    direct service and takeaway, a shared-station item, and a failure halfway through a bulk action."""
    print('Phase 6B acceptance: additional cases')
    o = lambda d: json.dumps(d, separators=(',', ':'))
    k = max(2, n // 2)
    picked = lambda count, minq=1, mode='full': strict_pick(count, minq, mode)
    state = lambda lines: {r['id']: r for r in php('p6bstate', ','.join(str(x) for x in lines), many=True)}
    view = lambda line: php('p6bview', line)
    php('freshen')

    # R7: overlapping bulk collections ([x,y], [y,z], [x,z] at once): one request per triple applies, all or nothing; nothing collected twice.
    items = picked(3 * k)
    if len(items) < 3 * k:
        raise SystemExit('stopped: not enough ready items for R7')
    triples = [items[3 * j:3 * j + 3] for j in range(k)]
    calls = []
    for j, (x, y, z) in enumerate(triples):
        for u, pair in (('sim_runner', (x, y)), ('sim_runner2', (y, z)), ('sim_waiter', (x, z))):
            calls.append((['p6bact', u, 'collect', ','.join(str(p[0]) for p in pair), ','.join(str(p[1]) for p in pair), ','.join(p[2] for p in pair), '-',
                           f'kc6-R7-{j}-{u}', '-'], None))
    rows = concurrent('p6b-r7-overlapping-bulk-collections', calls)
    applied = collections.Counter(r['rid'] for r in rows if r.get('result') in ('collected', 'partially_collected'))
    st = state([p[0] for t in triples for p in t])
    ok = True
    for j, t in enumerate(triples):
        mine = [rid for rid in applied if rid.startswith(f'kc6-R7-{j}-')]
        ok &= len(mine) == 1 and applied[mine[0]] == 2
        ok &= sum(1 for p in t if st[p[0]]['collected'] > 0) == 2 and all(st[p[0]]['events'] <= 1 for p in t)
    expect('P6B R7: exactly one bulk request applied per overlapping set (all or nothing), no item collected twice', ok, json.dumps({'applied': applied, 'state': st}))

    # R8: a Quinos cancellation reaches the item while it is being collected: refused, or collected and then held for a supervisor.
    items = picked(n, 2)
    if not items:
        raise SystemExit('stopped: no items for R8')
    calls = [(['p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-R8-{l}', '-'], None) for l, v, fp, q in items]
    calls.append((['p6bvoid', ','.join(str(l) for l, _, _, _ in items), 1], None))   # one collector cycle records every cancellation, as in production
    rows = concurrent('p6b-r8-collection-during-cancellation', calls)
    g = by([r for r in rows if r.get('action') == 'collect'], 'id')
    after = {l: view(l) for l, _, _, _ in items}
    st = state([l for l, _, _, _ in items])
    expect('P6B R8: each collection either refused (cancellation, uncertain source or stale screen) or applied and then held for a supervisor; never more than sent',
           all(set(g[l]) <= {'collected', 'cancellation_conflict', 'source_uncertain', 'stale'} and (g[l] != ['collected'] or after[l]['state'] == 'supervisor_review')
               and st[l]['collected'] <= q for l, _, _, q in items), json.dumps({'results': g, 'after': after}))

    # R9: the bill moves to another table while the food is collected: collected once, then served at the table the runner names.
    items = picked(n)
    calls = []
    for l, v, fp, q in items:
        calls += [(['p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-R9-{l}', '-'], None), (['p6btransfer', l, f'TX{l % 1000}'], None)]
    rows = concurrent('p6b-r9-collection-during-table-transfer', calls)
    g = by([r for r in rows if r.get('action') == 'collect'], 'id')
    served = {}
    for l, _, _, _ in items:
        r = php('p6bact', 'sim_runner', 'serve', l, '-', '-', '-', f'kc6-R9s-{l}', '-', 0)
        if r.get('result') == 'destination_changed':
            r = php('p6bact', 'sim_runner', 'serve', l, '-', '-', '-', f'kc6-R9t-{l}', o({'dest': {str(l): r.get('table_now')}}), 0)
        served[l] = r.get('result')
    st = state([l for l, _, _, _ in items])
    ev = {l: php('p6bevents', l)['events'] for l, _, _, _ in items}
    expect('P6B R9: each item collected once during the transfer; served at the table named (the current one); both tables kept on the events',
           all(g[l] == ['collected'] and served[l] == 'served' and st[l]['served'] == st[l]['collected'] and ev[l][-1][3] == f'TX{l % 1000}' for l, _, _, _ in items),
           json.dumps({'results': g, 'served': served, 'events': ev}))

    # R10: retry after a response timeout: the same request id while the first is still waiting on a lock, and again after it finished.
    [[l, v, fp, q]] = picked(1, 2)
    php('p6bact', 'sim_runner', 'collect', l, v, fp, 1, f'kc6-R10-first-{l}', '-', 0)
    h = holder('kitchen_service_lines', php('p6bsl', l)['id'], 4) if not SELFTEST else None
    rows = concurrent('p6b-r10-retry-after-response-timeout', [(['p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R10-{l}', '-'], None)] * 2, delay=3, expect_busy=True)
    if h:
        h.communicate()
    late = php('p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R10-{l}', '-', 0)
    st = state([l])[l]
    expect('P6B R10: the retried request applied once (the other attempt and the late retry are duplicates)',
           sorted(r['result'] for r in rows) in (['duplicate', 'partially_collected'], ['collected', 'duplicate']) and late.get('result') == 'duplicate'
           and st['events'] == 2 and st['collected'] == 2, json.dumps({'rows': rows, 'late': late, 'state': st}))

    # R11: a stale browser selection (the screen from before a partial collection) against a fresh one at the same moment.
    items = picked(n, 2)
    calls = []
    for l, v0, fp0, q in items:
        php('p6bact', 'sim_runner2', 'collect', l, v0, fp0, 1, f'kc6-R11-pre-{l}', '-', 0)
        now = view(l)
        calls += [(['p6bact', 'sim_runner', 'collect', l, v0, fp0, 1, f'kc6-R11-old-{l}', '-'], None),
                  (['p6bact', 'sim_waiter', 'collect', l, now['version'], now['fingerprint'], 1, f'kc6-R11-new-{l}', '-'], None)]
    rows = concurrent('p6b-r11-stale-browser-selection', calls)
    old = {r['id']: r['result'] for r in rows if 'old' in r['rid']}
    new = {r['id']: r['result'] for r in rows if 'new' in r['rid']}
    st = state([l for l, _, _, _ in items])
    expect('P6B R11: the stale selection is refused as stale, the fresh one applies; nothing is collected from the old screen',
           all(old[l] == 'stale' and new[l] in ('collected', 'partially_collected') and st[l]['collected'] == 2 and st[l]['events'] == 2 for l, _, _, _ in items),
           json.dumps({'old': old, 'new': new}))

    # R12: the collector goes stale during collection: each collection applies (decided while current) or is refused; none is recorded as normal on stale evidence.
    items = picked(n + 1)
    calls = [(['p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-R12-{l}', '-'], None) for l, v, fp, q in items[:-1]]
    calls.append((['p6bcollector', 'stale'], None))
    rows = concurrent('p6b-r12-collector-outage-during-collection', calls)
    g = by([r for r in rows if r.get('action') == 'collect'], 'id')
    l, v, fp, q = items[-1]
    blocked = php('p6bact', 'sim_runner', 'collect', l, '-', '-', '-', f'kc6-R12-blocked-{l}', o({'confirm': {'accept_unverified': True, 'checked_at_pass': True}}), 0)
    taken = php('p6bact', 'sim_runner', 'collect', l, '-', '-', '-', f'kc6-R12-taken-{l}', o({'already_taken': True, 'reason': 'Taken during the collector outage'}), 0)
    php('p6bcollector', 'fresh', 0)
    ev = {x: php('p6bevents', x)['events'] for x, _, _, _ in items}
    expect('P6B R12: during the outage each collection was applied or refused (no checkbox passes it); food already taken is recorded as provisional only',
           all(set(g[x]) <= {'collected', 'partially_collected', 'source_stale', 'stale'} for x, _, _, _ in items[:-1])
           and all(e[2] is None for x, _, _, _ in items[:-1] for e in ev[x]) and blocked.get('result') == 'source_stale'
           and taken.get('result') == 'collected' and ev[l] and ev[l][0][2] == 'provisional', json.dumps({'results': g, 'blocked': blocked, 'taken': taken, 'events': ev}))

    # R13: the station's workflow is changed while its items are collected: the workflow recorded at creation is the one fixed on the service record.
    items = picked(n)
    calls = [(['p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-R13-{l}', '-'], None) for l, v, fp, q in items]
    calls.append((['p6bworkflow', 'sim_supervisor', 2, 'kc6-R13-wf'], None))
    rows = concurrent('p6b-r13-conflicting-workflow-policies', calls)
    php('p6bworkflow', 'sim_supervisor', '-', 'kc6-R13-reset', 0)
    modes = {r['id']: r for r in php('p6bmodes', ','.join(str(l) for l, _, _, _ in items), many=True)}
    g = by([r for r in rows if r.get('action') == 'collect'], 'id')
    expect('P6B R13: every collection applied with the workflow recorded on the work items (full); the change applies to new work only',
           all(g[l] == ['collected'] and modes[l]['service_mode'] == 'full' and modes[l]['work_item_modes'] in (['full'], [None]) for l, _, _, _ in items),
           json.dumps({'results': g, 'modes': modes}))

    # R14: two supervisors decide on the same returned portions at once (fit to deliver again vs withdraw): one decision applies.
    items = picked(n, 2)
    calls = []
    for l, v, fp, q in items:
        php('p6bact', 'sim_runner', 'collect', l, '-', '-', '-', f'kc6-R14-c-{l}', '-', 0)
        php('p6bact', 'sim_runner', 'return', l, '-', '-', 1, f'kc6-R14-r-{l}', o({'kind': 'item_problem'}), 0)
        calls += [(['p6bact', 'sim_supervisor', 'release', l, '-', '-', '-', f'kc6-R14-rel-{l}', o({'confirm': {'fit_to_deliver': True}})], None),
                  (['p6bact', 'sim_service_lead', 'withdraw', l, '-', '-', '-', f'kc6-R14-wd-{l}', o({'reason': 'Not fit to serve'})], None)]
    rows = concurrent('p6b-r14-returned-release-and-withdraw', calls)
    g = by(rows, 'id')
    st = state([l for l, _, _, _ in items])
    expect('P6B R14: exactly one decision per returned portion (released or withdrawn); released plus withdrawn equals returned',
           all(sorted(g[l]) in (['nothing_returned', 'return_released'], ['nothing_returned', 'return_withdrawn'], ['return_released', 'stale'], ['return_withdrawn', 'stale'])
               and st[l]['returned'] == 1 for l, _, _, _ in items), json.dumps({'results': g, 'state': st}))

    # R15: direct service and takeaway: a double direct service, and two handovers of the same takeaway, apply once each.
    direct = picked(k, 1, 'direct')
    take = picked(k, 1, 'takeaway')
    if not direct or not take:
        raise SystemExit('stopped: no direct or takeaway items for R15')
    wrong = [php('p6bact', 'sim_runner', 'collect', direct[0][0], '-', '-', '-', 'kc6-R15-wrong-c', '-', 0).get('result')]
    calls = []
    for l, v, fp, q in direct:
        calls += [(['p6bact', u, 'serve_direct', l, '-', '-', '-', f'kc6-R15-d-{l}-{u}', o({'confirm': {'direct_confirmed': True}})], None) for u in ('sim_runner', 'sim_runner2')]
    for l, v, fp, q in take:
        php('p6bact', 'sim_runner', 'collect', l, '-', '-', '-', f'kc6-R15-tc-{l}', '-', 0)
        wrong.append(php('p6bact', 'sim_runner', 'serve', l, '-', '-', '-', f'kc6-R15-wrong-s-{l}', '-', 0).get('result'))
        sv = php('p6bstate', l)
        calls += [(['p6bact', 'sim_runner', 'handover', l, sv['version'], '-', '-', f'kc6-R15-h1-{l}', '-'], None),
                  (['p6bact', 'sim_waiter', 'handover', l, sv['version'], '-', '-', f'kc6-R15-h2-{l}', o({'from_holder_user': 'sim_runner'})], None)]
    rows = concurrent('p6b-r15-direct-and-takeaway', calls)
    g = by(rows, 'id')
    st = state([l for l, _, _, _ in direct + take])
    expect('P6B R15: direct service recorded once (no collection step); takeaway handed over once (never "served"); the wrong action for a workflow is refused',
           all(g[l].count('served_direct') == 1 and st[l]['collected'] == 0 for l, _, _, _ in direct)
           and all(sorted(g[l]) == ['handed_over', 'stale'] and st[l]['served'] == st[l]['collected'] for l, _, _, _ in take) and set(wrong) == {'wrong_workflow'},
           json.dumps({'results': g, 'wrong': wrong, 'state': st}))

    # R16: an item prepared at two stations (one logical item): two runners collect it at once: collected once, at its logical quantity.
    shared = picked(k, 1, 'shared')
    if not shared:
        raise SystemExit('stopped: no shared-station items for R16')
    calls = []
    for l, v, fp, q in shared:
        calls += [(['p6bact', u, 'collect', l, v, fp, '-', f'kc6-R16-{l}-{u}', '-'], None) for u in ('sim_runner', 'sim_runner2')]
    g = by(concurrent('p6b-r16-shared-station-item', calls), 'id')
    st = state([l for l, _, _, _ in shared])
    expect('P6B R16: a shared-station item is collected once, at its logical quantity (not once per station)',
           all(g[l].count('collected') == 1 and st[l]['collected'] == q and st[l]['events'] == 1 for l, _, _, q in shared), json.dumps({'results': g, 'state': st}))

    # F3: a failure halfway through a bulk collection (the second item's event): nothing of the request is left; the retry applies to all.
    items = picked(3)
    lines = ','.join(str(x[0]) for x in items)
    r = php('p6bact', 'sim_runner', 'collect', lines, '-', '-', '-', 'kc-fail-inj6b-bulk', '-', 0, env={'KCONC_FAIL_ON': 'kitchen_service_events', 'KCONC_FAIL_AFTER': '2'},
            check=False, many=True)
    st = state([x[0] for x in items])
    expect('P6B F3: the halfway failure is reported for the request', bool(r) and all(x.get('result') == 'error:injected' for x in r), json.dumps(r))
    expect('P6B F3: nothing left of the failed bulk request (no service line, no event, for any item)', all(not v['exists'] and v['events'] == 0 for v in st.values()), json.dumps(st))
    retry = php('p6bact', 'sim_runner', 'collect', lines, '-', '-', '-', 'kc6-F3-retry', '-', 0, many=True)
    expect('P6B F3: the retry applies to every item', len(retry) == len(items) and all(x.get('result') == 'collected' for x in retry), json.dumps(retry))
    REPORT['rounds'].append({'round': 'p6b-f3-bulk-failure-halfway', 'calls': 2, 'results': {'error:injected': 1, 'collected': len(retry)}})


def phase6b_final(n):
    """Phase 6B final acceptance (2026-12-23, section 21): the bounded lock wait and its session restoration, first collections on
    different and on the same item, partial overlapping bulk selections, a duplicate after a lock timeout, and database failures
    before and after the commit (unknown outcome and reconciliation)."""
    print('Phase 6B final acceptance: lock wait, first collections, failures at commit')
    state = lambda lines: {r['id']: r for r in php('p6bstate', ','.join(str(x) for x in lines), many=True)}
    k = max(2, n // 2)
    php('freshen')

    # S1 + S2: every path of an action on one connection, whose session starts at 7 s: each action sets 2 s for itself and puts 7 back.
    (ok_line, _, _, _), (busy_line, _, _, _) = strict_pick(2, 3)
    first = php('p6bact', 'sim_runner', 'collect', busy_line, '-', '-', 1, f'kc6-S1-pre-{busy_line}', '-', 0)   # the busy item has a service line to hold
    h = holder('kitchen_work_items', php('p6bwi', busy_line)['id'], 15) if not SELFTEST else None
    rows = concurrent('p6b-s1-session-restored-on-every-path', [(['p6bsession', ok_line, busy_line], None)], delay=4, expect_busy=True)
    if h:
        h.communicate()
    paths = {r['path']: r for r in rows if r.get('path')}
    want = {'success': 'applied', 'refusal': 'refused', 'exception': 'error:injected', 'busy': 'busy:lock_timeout',
            'unknown_outcome': 'unknown_outcome', 'reuse_after_all': 'applied'}
    if SELFTEST:   # SQLite: no session variables and no row locks; the paths still run on one connection
        want.update({'busy': 'applied'})
    expect('P6B S1: every path gave its expected result', all(paths.get(p, {}).get('result') == w for p, w in want.items()) and first.get('result') == 'partially_collected',
           json.dumps({'paths': paths, 'first': first}))
    if not SELFTEST:
        expect('P6B S1: the session lock wait was 7 before and after every path (success, refusal, exception, busy, unknown outcome)',
               all(paths[p]['session_before'] == 7 and paths[p]['session_after'] == 7 for p in want), json.dumps(paths))
        expect('P6B S1: each action set its own 2 s wait before every attempt (one or two when busy), then restored the 7, and nothing else',
               all(paths[p]['set_during'][-1:] == [7] and set(paths[p]['set_during'][:-1]) == {LOCK_WAIT_S}
                   and len(paths[p]['set_during'][:-1]) in ((1, MAX_ATTEMPTS) if p == 'busy' else (1,)) for p in want),
               json.dumps({p: paths[p]['set_during'] for p in want}))
        expect('P6B S1: busy gave up inside the 5 s budget, after at least one full lock wait', LOCK_WAIT_S * 1000 * 0.9 <= paths['busy']['ms'] < BUDGET_S * 1000, str(paths['busy']['ms']))
        expect('P6B S1: no transaction left open after any path', all(paths[p]['open_transactions'] == 0 for p in want), json.dumps(paths))
        expect('P6B S1: the global lock wait was only read, never changed', paths['global']['global_before'] == paths['global']['global_after'], json.dumps(paths['global']))
    st = state([ok_line, busy_line])
    expect('P6B S1: exactly the two successful collections were saved (refusal, exception and unknown outcome saved nothing); busy saved nothing',
           st[ok_line]['collected'] == 2 and st[ok_line]['events'] == 2 and st[busy_line]['events'] == (2 if SELFTEST else 1), json.dumps(st))
    REPORT['rounds'].append({'round': 'p6b-s2-connection-reuse', 'calls': len(want), 'results': {'same_connection': sum(1 for p in want if paths.get(p, {}).get('same_connection'))}})
    if not SELFTEST:
        expect('P6B S2: all six actions ran on one reused connection, and the action after all of them started from the session value again',
               all(paths[p]['same_connection'] for p in list(want) + ['global']) and paths['reuse_after_all']['session_before'] == 7
               and paths['reuse_after_all']['set_during'] == [LOCK_WAIT_S, 7], json.dumps(paths))

    # R17: first collections of different items at the same moment (each inserts a new service line): all apply, no deadlock.
    items = strict_pick(2 * n)
    calls = [(['p6bact', 'sim_runner' if j % 2 else 'sim_runner2', 'collect', l, v, fp, '-', f'kc6-R17-{l}', '-'], None) for j, (l, v, fp, q) in enumerate(items)]
    g = by(concurrent('p6b-r17-first-collections-different-items', calls), 'id')
    st = state([l for l, _, _, _ in items])
    expect('P6B R17: every first collection applied once, at its ready quantity', all(g[l] == ['collected'] and st[l]['collected'] == q and st[l]['events'] == 1
           for l, _, _, q in items), json.dumps({'results': g, 'state': st}))

    # R18: four first collections of the SAME new item at once, one portion each, unversioned: exactly the ready quantity is collected.
    items = strict_pick(n, 2)
    calls = []
    for l, v, fp, q in items:
        calls += [(['p6bact', u, 'collect', l, '-', '-', 1, f'kc6-R18-{l}-{j}', '-'], None) for j, u in enumerate(('sim_runner', 'sim_runner2', 'sim_waiter', 'sim_runner'))]
    g = by(concurrent('p6b-r18-first-collection-same-item', calls), 'id')
    st = state([l for l, _, _, _ in items])
    expect('P6B R18: the same new item, collected four times at once: exactly its ready quantity collected, the rest refused, one service line',
           all(st[l]['collected'] == min(q, 4) and st[l]['events'] == min(q, 4) and len(g[l]) == 4
               and g[l].count('partially_collected') + g[l].count('collected') == min(q, 4)
               and set(g[l]) <= {'partially_collected', 'collected', 'quantity_exceeds', 'nothing_to_collect'} for l, _, _, q in items),
           json.dumps({'results': g, 'state': st}))

    # R19: partial overlapping bulk selections listed in different orders ([x,y], [z,y], [y,z,x]), one portion each, unversioned:
    # the consistent lock order means no deadlock; every request is all or nothing and nothing exceeds the ready quantity.
    items = strict_pick(3 * k, 2)
    sets = [items[3 * j:3 * j + 3] for j in range(k)]
    calls = []
    for j, (x, y, z) in enumerate(sets):
        for u, sel in (('sim_runner', (x, y)), ('sim_runner2', (z, y)), ('sim_waiter', (y, z, x))):
            calls.append((['p6bact', u, 'collect', ','.join(str(p[0]) for p in sel), '-', '-', 1, f'kc6-R19-{j}-{u}', '-'], None))
    rows = concurrent('p6b-r19-partial-overlapping-bulk', calls)
    st = state([p[0] for t in sets for p in t])
    applied_set = {'collected', 'partially_collected'}
    per_req = collections.defaultdict(dict)
    for r in rows:
        per_req[r['rid']][r['id']] = r['result']
    whole = all(set(v.values()) <= applied_set or not (set(v.values()) & applied_set) for v in per_req.values())   # all or nothing
    applied_reqs = [v for v in per_req.values() if set(v.values()) <= applied_set]
    sums_ok = all(st[p[0]]['collected'] <= p[3] and st[p[0]]['collected'] == st[p[0]]['events'] == sum(1 for v in applied_reqs if p[0] in v)
                  for t in sets for p in t) and len(per_req) == 3 * k
    expect('P6B R19: each bulk request all or nothing; no item over its ready quantity; one event per portion', whole and sums_ok,
           json.dumps({'requests': {k2: sorted(v) for k2, v in per_req.items()}, 'state': st}))

    # R20: a duplicate after a lock timeout: the request gives up as busy (nothing saved); the screen sends the SAME request id again
    # after the lock is released: saved once; two more repeats are duplicates.
    [[l, v, fp, q]] = strict_pick(1, 2)
    php('p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R20-pre-{l}', '-', 0)
    s0 = state([l])[l]
    h = holder('kitchen_service_lines', php('p6bsl', l)['id'], 10) if not SELFTEST else None
    busy = concurrent('p6b-r20-duplicate-after-lock-timeout', [(['p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R20-{l}', '-'], None)], delay=3, expect_busy=True)
    if h:
        h.communicate()
    s1 = state([l])[l]
    again = php('p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R20-{l}', '-', 0)
    rep_rows = concurrent('p6b-r20b-repeats-after-save', [(['p6bact', 'sim_runner', 'collect', l, '-', '-', 1, f'kc6-R20-{l}', '-'], None)] * 2, delay=3)
    s2 = state([l])[l]
    if not SELFTEST:
        expect('P6B R20: the first send gave up as busy inside the budget and saved nothing', all(r['result'] == 'busy' and r['ms'] < BUDGET_S * 1000 for r in busy) and busy
               and s1 == s0, json.dumps({'busy': busy, 'before': s0, 'after': s1}))
    # Self-test: SQLite has no row locks, so the first send already saved and the resend is a duplicate.
    expect('P6B R20: the same request id sent again saved once; its repeats are duplicates',
           (again.get('result') == 'duplicate' if SELFTEST else again.get('result') in ('partially_collected', 'collected'))
           and sorted(r['result'] for r in rep_rows) == ['duplicate', 'duplicate'] and s2['events'] == s0['events'] + 1 and s2['collected'] == s0['collected'] + 1,
           json.dumps({'again': again, 'repeats': rep_rows, 'state': s2}))

    # F4: the connection drops just before the COMMIT is sent: unknown outcome (never retried), nothing saved; the read-only check
    # says not saved; the same request id is then sent once and saved once; a repeat is a duplicate.
    [[l, v, fp, q]] = strict_pick(1, 1)
    r = php('p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-F4-{l}', '-', 0, env={'KCONC_FAIL_COMMIT': 'committing'}, check=False)
    s1 = state([l])[l]
    chk = php('p6boutcome', l, f'kc6-F4-{l}')
    again = php('p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-F4-{l}', '-', 0)
    dup = php('p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-F4-{l}', '-', 0)
    chk2 = php('p6boutcome', l, f'kc6-F4-{l}')
    s2 = state([l])[l]
    ok4 = expect('P6B F4: a failure before the commit is an unknown outcome, nothing saved; checked read-only (not saved), then sent again: saved once, then duplicate',
                 isinstance(r, dict) and r.get('result') == 'unknown_outcome' and not s1['exists'] and s1['events'] == 0 and chk['result'] == 'not_saved'
                 and again.get('result') == 'collected' and dup.get('result') == 'duplicate' and chk2['result'] == 'applied' and s2['events'] == 1 and s2['collected'] == q,
                 json.dumps({'first': r, 'after_failure': s1, 'check': chk, 'again': again, 'dup': dup, 'check2': chk2, 'state': s2}))
    REPORT['rounds'].append({'round': 'p6b-f4-failure-before-commit-unknown-outcome', 'calls': 3, 'results': {'unknown_outcome': 1, 'collected': 1, 'duplicate': 1}, 'ok': ok4})

    # F5: the connection drops right after the COMMIT succeeded: the application finds the request by its id and reports it saved
    # (reconciled), never retried; the same request id again is a duplicate.
    [[l, v, fp, q]] = strict_pick(1, 1)
    r = php('p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-F5-{l}', '-', 0, env={'KCONC_FAIL_COMMIT': 'committed'}, check=False)
    dup = php('p6bact', 'sim_runner', 'collect', l, v, fp, '-', f'kc6-F5-{l}', '-', 0)
    s2 = state([l])[l]
    ok5 = expect('P6B F5: a failure after the commit is reconciled as saved (one event, one audit entry); the repeat is a duplicate',
                 isinstance(r, dict) and r.get('result') == 'applied' and r.get('reconciled') is True and dup.get('result') == 'duplicate'
                 and s2['events'] == 1 and s2['collected'] == q, json.dumps({'first': r, 'dup': dup, 'state': s2}))
    REPORT['rounds'].append({'round': 'p6b-f5-failure-after-commit-reconciled', 'calls': 2, 'results': {'applied_reconciled': 1, 'duplicate': 1}, 'ok': ok5})


# ── Phase 6C.2G: the work-item builder lock (2026-12-24) ────────────────────────────────────
WB_ROUNDS = ['wb-r0-reference-single-builder', 'wb-r1-simultaneous-first-creation', 'wb-r2-interleaved-batches-with-progress',
             'wb-r3-failure-halfway-second-waiting', 'wb-r3b-failure-halfway-alone', 'wb-r4-lock-timeout', 'wb-r5-termination-while-holding-lock',
             'wb-r6-repeated-requests-after-success', 'wb-a1-same-item-first-creation', 'wb-a2-unrelated-orders', 'wb-a6-collector-and-preparation',
             'wb-a7-configuration-change-during-creation', 'wb-a8-progress-during-repeated-collection', 'wb-a13-duplicate-responsibility-attempts',
             'wb-s1-connection-reuse-lock-timeout-and-failure']
REQUIRED_ROUNDS += WB_ROUNDS
WB_TAG = os.environ.get('KCONC_WB_TAG', '')   # a prefix for batch names: a resumed retest on the same database never reuses a name
PROGRESS_OK = {'acknowledged_started', 'partially_ready', 'ready'}


def wbn(name):
    return WB_TAG + name


def wb_state(name, ref='wb-ref', ignore='-'):
    return php('wbstate', wbn(name), wbn(ref) if ref != '-' else '-', ignore)


def wb_check(label, name, ref=True, ignore='-'):
    st = wb_state(name, 'wb-ref' if ref else '-', ignore)
    REPORT.setdefault('wb_states', {})[label + ' ' + name] = st
    d = json.dumps(st)
    expect(f'{label}: {name}: every line placed, nothing lost (work items = expected placements)',
           st['lines_without_work'] == 0 and st['work_items'] == st['expected_placements'], d)
    expect(f'{label}: {name}: no duplicate work items', st['duplicates'] == 0, d)
    p = st['patterns']
    expect(f'{label}: {name}: responsibilities as configured (multiple required stations, information only, two printers to one station)',
           p['violations'] == 0, json.dumps(p))
    if ref:
        expect(f'{label}: {name}: placements identical to the single-builder reference' + (f' (ignoring {ignore})' if ignore != '-' else ''),
               st.get('equal_to_reference') is True, json.dumps({'differing_ordinals': st.get('ordinals_differing_from_reference')}))
    return st


def wb_probe(label, names):
    r = php('wbprobe', ','.join(wbn(x) for x in names) if names else '-')
    REPORT.setdefault('wb_lock_probes', []).append({'after': label, **r})
    expect(f'{label}: no leaked locks (builder lock and every work item of the round free at once, settings lock free)',
           r.get('result') == 'no_leaked_locks' and r.get('settings_lock_free') in (True, None), json.dumps(r))


def synced(rows):
    return [r for r in rows if r.get('action') == 'wbsync' and r.get('result') == 'synced']


def wb_termination(name, label):
    """A builder is terminated (TerminateProcess) while it holds the builder lock with its first INSERT chunk written and
    uncommitted; a second builder waiting for the lock must then take it and place every line once."""
    b = php('wbbatch', wbn(name.split('|')[1]), WB_SIZE)
    rname = name.split('|')[0]
    a = subprocess.Popen(['php', K, 'wbsync', '5000', '1', '0'], cwd=APP, env=process_env('wbsync', {'KCONC_WB_HOLD_AT_INSERT': '2:90'}),
                         stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    first = a.stdout.readline()
    holding = '"holding"' in first
    rows = []
    if not holding:
        a.kill()
        a.communicate()
        rows.append({'result': 'error:worker_no_result', 'detail': 'the first builder never reached its second INSERT'})
    else:
        t_b = time.time()
        bproc = subprocess.Popen(['php', K, 'wbsync', '5000', '1', '0'], cwd=APP, env=process_env('wbsync'), stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        time.sleep(4)   # the second builder has booted and waits for the lock
        t_kill = time.time()
        a.kill()        # TerminateProcess: no rollback by the application, no goodbye to the server
        a.communicate()
        try:
            o, _ = bproc.communicate(timeout=WORKER_TIMEOUT)
            got = parse(o)
        except subprocess.TimeoutExpired:
            bproc.kill()
            bproc.communicate()
            got = [{'result': 'error:worker_timeout'}]
        t_done = time.time()
        rows += got or [{'result': 'error:worker_no_result'}]
        REPORT.setdefault('wb_termination', {})[rname] = {'killed_after_s': round(t_kill - t_b, 2), 'second_builder_done_after_kill_s': round(t_done - t_kill, 2),
                                                         'second_builder_ms': (got[0].get('ms') if got else None)}
    res = collections.Counter(r.get('result', '?') for r in rows)
    REPORT['rounds'].append({'round': rname, 'calls': 2, 'results': {'terminated_holding_lock': int(holding), **dict(res)},
                             'max_ms': max((r.get('ms') or 0) for r in rows), 'deadlocks': res.get('error:deadlock', 0), 'retried_deadlocks': 0,
                             'lock_timeouts': res.get('error:lock_timeout', 0), 'worker_failures': sum(v for k, v in res.items() if k.startswith('error:worker_')),
                             'db_errors': sum(v for k, v in res.items() if k.startswith('error:') and not k.startswith('error:worker_'))})
    with open(os.path.join(OUT, rname + '.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({'first_builder': first.strip(), 'second_builder': rows, 'timing': REPORT.get('wb_termination', {}).get(rname)}, f, indent=1)
    print(f"  {rname}: holding={holding} second={dict(res)} timing={json.dumps(REPORT.get('wb_termination', {}).get(rname))}")
    s = synced(rows)
    expect(f'{label}: the first builder was terminated while holding the lock with uncommitted rows', holding, first.strip())
    expect(f'{label}: the waiting builder took the lock after the termination and placed every line once',
           len(s) == 1 and s[0]['created'] == b['expected_placements'], json.dumps(rows))


WB_SIZE = 0


def phase_wb(n):
    """The work-item builder lock on MariaDB: seven earlier scenarios (R1-R6, R3b) and the Phase 6C.2G cases."""
    global WB_SIZE
    print('Phase 6C.2G: work-item builder lock')
    WB_SIZE = 75 * n   # 450 lines at n=6: 630 placements, so a run inserts four 200-row chunks
    s0 = php('status')
    setup = php('wbsetup')
    REPORT['wb_setup'] = setup
    expect('WB setup: no kitchen line was waiting for the builder before the rounds', setup.get('builder_behind') is False, json.dumps(setup))
    k = max(2, n // 2)

    # R0: the reference, one builder alone.
    b = php('wbbatch', wbn('wb-ref'), WB_SIZE)
    rows = concurrent('wb-r0-reference-single-builder', [(['wbsync', 5000, 1], None)])
    expect('WB R0: the single builder placed the whole batch', [r.get('created') for r in synced(rows)] == [b['expected_placements']], json.dumps(rows))
    wb_check('WB R0', 'wb-ref', ref=False)
    wb_probe('WB R0', ['wb-ref'])

    # R1: four builders at the same instant on the same new lines: one places them, the others find nothing left.
    b = php('wbbatch', wbn('wb-r1'), WB_SIZE)
    rows = concurrent('wb-r1-simultaneous-first-creation', [(['wbsync', 5000, 1], None)] * 4)
    created = sorted(r['created'] for r in synced(rows))
    expect('WB R1: exactly one builder created the work, the others none (no duplicate, no lost line)', created == [0, 0, 0, b['expected_placements']], json.dumps(created))
    wb_check('WB R1', 'wb-r1')
    wb_probe('WB R1', ['wb-r1'])

    # A1: eight builders at once on ONE new line (the same work item, first time).
    php('wbbatch', wbn('wb-a1'), 1)
    rows = concurrent('wb-a1-same-item-first-creation', [(['wbsync', 5000, 1], None)] * 8)
    expect('WB A1: the one work item was created exactly once', sorted(r['created'] for r in synced(rows)) == [0] * 7 + [1], json.dumps(rows))
    wb_check('WB A1', 'wb-a1')

    # R2: three builders with small limits interleave across orders while two stations record progress on the R1 batch.
    b = php('wbbatch', wbn('wb-r2'), WB_SIZE)
    loops = WB_SIZE // 23 + 3
    calls = [(['wbsync', lim, loops], {'KCONC_GAP_MS': '40'}) for lim in (50, 37, 23)]
    calls += [(['wbprogress', wbn('wb-r1'), u, k, 2, rem], {'KCONC_DELAY_MS': '300'}) for u, rem in (('sim_hot', 0), ('sim_hot2', 1))]
    rows = concurrent('wb-r2-interleaved-batches-with-progress', calls, delay=6)
    prog = [r for r in rows if r.get('action') == 'wbprogress']
    expect('WB R2: the interleaved builders together placed the batch exactly once', sum(r['created'] for r in synced(rows)) == b['expected_placements'],
           json.dumps([r.get('created') for r in synced(rows)]))
    expect('WB R2: every progress step was saved', prog and all(r['result'] in PROGRESS_OK for r in prog), json.dumps(prog))
    wb_check('WB R2', 'wb-r2')
    wb_check('WB R2', 'wb-r1')
    wb_probe('WB R2', ['wb-r1', 'wb-r2'])

    # R3: the first builder fails halfway (before its second INSERT chunk) while a second one waits for the lock.
    b = php('wbbatch', wbn('wb-r3'), WB_SIZE)
    rows = concurrent('wb-r3-failure-halfway-second-waiting', [(['wbsync', 5000, 1], {'KCONC_FAIL_ON': 'kitchen_work_items', 'KCONC_FAIL_AFTER': '2'}),
                                                               (['wbsync', 5000, 1], {'KCONC_DELAY_MS': '300'})])
    res = sorted(r['result'] for r in rows)
    expect('WB R3: the failing builder rolled back and the waiting builder placed every line once',
           res == ['error:injected', 'synced'] and [r['created'] for r in synced(rows)] == [b['expected_placements']], json.dumps(rows))
    wb_check('WB R3', 'wb-r3')
    wb_probe('WB R3', ['wb-r3'])

    # R3b: the failure alone: nothing of the batch is left behind; the next run places it all.
    b = php('wbbatch', wbn('wb-r3b'), WB_SIZE)
    rows = concurrent('wb-r3b-failure-halfway-alone', [(['wbsync', 5000, 1], {'KCONC_FAIL_ON': 'kitchen_work_items', 'KCONC_FAIL_AFTER': '2'})])
    st = wb_state('wb-r3b', '-')
    expect('WB R3b: the failed transaction left no work item (no partial transaction)', [r['result'] for r in rows] == ['error:injected'] and st['work_items'] == 0
           and st['lines_without_work'] == WB_SIZE, json.dumps({'rows': rows, 'state': st}))
    wb_probe('WB R3b after the failure', ['wb-r3b'])
    nxt = php('wbsync', 5000, 1, 0)
    expect('WB R3b: the next run placed the whole batch', nxt.get('result') == 'synced' and nxt.get('created') == b['expected_placements'], json.dumps(nxt))
    wb_check('WB R3b', 'wb-r3b')

    # R4: the builder lock is held longer than a builder waits (2 s): the builder gives up, saves nothing; a retry places it all.
    b = php('wbbatch', wbn('wb-r4'), WB_SIZE)
    rows = concurrent('wb-r4-lock-timeout', [(['wbhold', 8], None), (['wbsync', 5000, 1], {'KCONC_LOCK_WAIT': '2', 'KCONC_DELAY_MS': '500'})])
    sy = [r for r in rows if r.get('action') == 'wbsync']
    st = wb_state('wb-r4', '-')
    if not SELFTEST:
        expect('WB R4: the waiting builder stopped with a lock timeout after its 2 s wait, before the holder let go',
               [r['result'] for r in sy] == ['error:lock_timeout'] and 1800 <= sy[0]['ms'] < 5000, json.dumps(rows))
        expect('WB R4: nothing was saved by the timed-out builder', st['work_items'] == 0 and st['lines_without_work'] == WB_SIZE, json.dumps(st))
        retry = php('wbsync', 5000, 1, 0)
        expect('WB R4: a retry after the lock was released placed the whole batch', retry.get('created') == b['expected_placements'], json.dumps(retry))
    else:   # SQLite: the holder holds nothing (no row locks), the builder simply runs
        expect('WB R4 (selftest): the builder ran', [r['result'] for r in sy] == ['synced'], json.dumps(rows))
    wb_check('WB R4', 'wb-r4')
    wb_probe('WB R4', ['wb-r4'])

    # R5: a builder terminated while holding the lock (first chunk written, uncommitted).
    wb_termination('wb-r5-termination-while-holding-lock|wb-r5', 'WB R5')
    wb_check('WB R5', 'wb-r5')
    wb_probe('WB R5', ['wb-r5'])

    # R6: repeated requests after success: three builders and a station recording progress on the R2 batch.
    calls = [(['wbsync', lim, 3], None) for lim in (5000, 100, 7)] + [(['wbprogress', wbn('wb-r2'), 'sim_hot', k, 1, 0], None)]
    rows = concurrent('wb-r6-repeated-requests-after-success', calls)
    prog = [r for r in rows if r.get('action') == 'wbprogress']
    expect('WB R6: repeated requests after success created nothing', all(r['created'] == 0 for r in synced(rows)) and len(synced(rows)) == 9, json.dumps(rows))
    expect('WB R6: every progress step was saved', prog and all(r['result'] in PROGRESS_OK for r in prog), json.dumps(prog))
    for name in ('wb-r1', 'wb-r2'):
        wb_check('WB R6', name)
    wb_probe('WB R6', ['wb-r1', 'wb-r2'])

    # A2: unrelated orders: four builders, three orders (nine lines) per call, so different builders place different orders.
    b = php('wbbatch', wbn('wb-a2'), WB_SIZE)
    loops = WB_SIZE // 9 // 4 + 4
    rows = concurrent('wb-a2-unrelated-orders', [(['wbsync', 9, loops], {'KCONC_GAP_MS': '20'})] * 4)
    workers = {r['worker'] for r in synced(rows) if r['created'] > 0}
    expect('WB A2: the orders were placed exactly once, by several builders', sum(r['created'] for r in synced(rows)) == b['expected_placements'] and len(workers) >= 2,
           json.dumps({'workers_that_created': len(workers)}))
    wb_check('WB A2', 'wb-a2')
    wb_probe('WB A2', ['wb-a2'])

    # A6: collector cycles (lines collected and placed in one transaction), two Monitor-feed builders and two stations at once.
    cyc = 4
    calls = [(['wbcollector', wbn('wb-a6'), 30, 0, cyc], {'KCONC_GAP_MS': '150'})]
    calls += [(['wbsync', 20, 12], {'KCONC_GAP_MS': '60'})] * 2
    calls += [(['wbprogress', wbn('wb-a2'), u, k, 2, rem], {'KCONC_DELAY_MS': '200'}) for u, rem in (('sim_hot', 0), ('sim_hot2', 1))]
    rows = concurrent('wb-a6-collector-and-preparation', calls)
    col = [r for r in rows if r.get('action') == 'wbcollector']
    prog = [r for r in rows if r.get('action') == 'wbprogress']
    expect('WB A6: every collector cycle saved its lines and their work', len(col) == cyc and all(r['result'] == 'collected' for r in col), json.dumps(col))
    expect('WB A6: every progress step was saved', prog and all(r['result'] in PROGRESS_OK for r in prog), json.dumps(prog))
    expect('WB A6: collector cycles and builders together placed each line once',
           sum(r['created'] for r in synced(rows)) + sum(r.get('created', 0) for r in col) == cyc * php('wbstate', wbn('wb-a6-1'), '-')['expected_placements'],
           json.dumps({'builders': [r['created'] for r in synced(rows)], 'collector': [r.get('created') for r in col]}))
    for j in range(1, cyc + 1):
        wb_check('WB A6', f'wb-a6-{j}')
    wb_check('WB A6', 'wb-a2')
    wb_probe('WB A6', ['wb-a2'] + [f'wb-a6-{j}' for j in range(1, cyc + 1)])

    # A7: BAR's operating mode changes (Monitor settings, the named settings lock) while three builders create work.
    b = php('wbbatch', wbn('wb-a7'), WB_SIZE)
    m0 = php('nlsettingstate', 'monitor.operating_mode', 'BAR')
    calls = [(['wbsync', 30, WB_SIZE // 30 // 3 + 4], {'KCONC_GAP_MS': '60'})] * 3
    calls.append((['wbconfig', 'sim_supervisor', 'BAR', 'monitor.operating_mode', 2, m0['value'], 'kc-wb-a7-mode'], {'KCONC_DELAY_MS': '700'}))
    rows = concurrent('wb-a7-configuration-change-during-creation', calls)
    ch = [r for r in rows if r.get('action') == 'setting']
    expect('WB A7: the operating-mode change was saved once while work was created', [r['result'] for r in ch] == ['changed'] and m0['value'] == 3, json.dumps({'change': ch, 'before': m0}))
    expect('WB A7: the builders placed the batch exactly once', sum(r['created'] for r in synced(rows)) == b['expected_placements'])
    wb_check('WB A7', 'wb-a7', ignore='workflow_mode')
    fence = ch[0]['fence_work_item_id'] if ch else 0
    bar = php('wbmodes', wbn('wb-a7'), 'BAR', fence)
    hot = php('wbmodes', wbn('wb-a7'), 'HOT', fence)
    REPORT['wb_a7_modes'] = {'BAR': bar, 'HOT': hot, 'fence_work_item_id': fence, 'setting_before': m0}
    expect('WB A7: BAR work recorded the mode in force when it was created: full workflow, then acknowledgement only, never back',
           set(bar['modes']) <= {'preparation', 'acknowledgement'} and bar['mode_changes_in_creation_order'] <= 1
           and (bar['first'] == 'preparation' or bar['mode_changes_in_creation_order'] == 0), json.dumps(bar))
    expect('WB A7: every BAR item created after the change was saved records the new mode (builders that were already running included)',
           set(bar['after_fence'] or {}) <= {'acknowledgement'}, json.dumps(bar))
    expect('WB A7: work was created on both sides of the change (the round tested a change during creation)',
           (bar['modes'].get('preparation', 0) > 0 and (bar['after_fence'] or {}).get('acknowledgement', 0) > 0) or SELFTEST, json.dumps(bar))
    expect('WB A7: HOT work was not affected by the BAR change', set(hot['modes']) == {'preparation'}, json.dumps(hot))
    back = php('nlsetting', 'sim_supervisor', 'BAR', 'monitor.operating_mode', 3, 2, 'kc-wb-a7-restore', 0)
    m1 = php('nlsettingstate', 'monitor.operating_mode', 'BAR')
    bar2 = php('wbmodes', wbn('wb-a7'), 'BAR', fence)
    expect('WB A7: BAR restored; exactly two recorded changes (no duplicate audit); existing work kept the mode it was created with',
           back.get('result') == 'changed' and m1['value'] == 3 and m1['changes'] == m0['changes'] + 2 and bar2 == bar, json.dumps({'restore': back, 'after': m1, 'modes': bar2}))
    wb_probe('WB A7', ['wb-a7'])

    # A8: progress recorded on work a collector cycle then places again from an older snapshot (a repeated collection).
    php('wbbatch', wbn('wb-a8'), 60)
    calls = [(['wbcollector', wbn('wb-a8-c'), 10, 6, 1], None), (['wbsync', 5000, 1], {'KCONC_DELAY_MS': '500'})]
    calls += [(['wbprogress', wbn('wb-a8'), u, 6, 2, rem], {'KCONC_DELAY_MS': '2500'}) for u, rem in (('sim_hot', 0), ('sim_hot2', 1))]
    rows = concurrent('wb-a8-progress-during-repeated-collection', calls)
    col = [r for r in rows if r.get('action') == 'wbcollector']
    prog = [r for r in rows if r.get('action') == 'wbprogress']
    a8 = php('wbstate', wbn('wb-a8'), '-')['expected_placements']
    if not SELFTEST:
        expect('WB A8: the collector cycle placed the batch again from its older snapshot and kept every existing placement',
               len(col) == 1 and col[0]['result'] == 'collected' and col[0]['existing'] == a8 and col[0]['created'] == col[0]['appended_placements'], json.dumps(col))
        expect('WB A8: progress was recorded on the batch before the repeated collection, and saved', len(prog) >= 2 and all(r['result'] in PROGRESS_OK for r in prog), json.dumps(prog))
    else:   # SQLite: the collector holds the write lock from its first statement: it places everything, the others wait
        expect('WB A8 (selftest): the collector cycle ran', len(col) == 1 and col[0]['result'] == 'collected', json.dumps(col))
    wb_check('WB A8', 'wb-a8')
    wb_check('WB A8', 'wb-a8-c-1')
    wb_probe('WB A8', ['wb-a8', 'wb-a8-c-1'])

    # A13: six attempts to insert a second work item for one existing placement, while three builders place a new batch.
    b = php('wbbatch', wbn('wb-a13'), WB_SIZE)
    calls = [(['wbdupinsert', wbn('wb-ref')], None)] * 6 + [(['wbsync', 40, WB_SIZE // 40 // 3 + 4], {'KCONC_GAP_MS': '30'})] * 3
    rows = concurrent('wb-a13-duplicate-responsibility-attempts', calls)
    dup = [r for r in rows if r.get('action') == 'wbdupinsert']
    expect('WB A13: every duplicate responsibility was refused by the unique key, nothing left open',
           len(dup) == 6 and all(r['result'] == 'refused_by_unique_key' and r['open_transactions'] == 0 for r in dup), json.dumps(dup))
    expect('WB A13: the builders placed the batch exactly once', sum(r['created'] for r in synced(rows)) == b['expected_placements'])
    wb_check('WB A13', 'wb-a13')
    wb_check('WB A13', 'wb-ref')
    wb_probe('WB A13', ['wb-ref', 'wb-a13'])

    # S1: one connection through a lock timeout, a failure halfway and a success.
    b = php('wbbatch', wbn('wb-s1'), WB_SIZE)
    rows = concurrent('wb-s1-connection-reuse-lock-timeout-and-failure', [(['wbhold', 7], None), (['wbreuse', wbn('wb-s1')], {'KCONC_LOCK_WAIT': '2', 'KCONC_DELAY_MS': '500'})], delay=4)
    paths = {r['path']: r for r in rows if r.get('action') == 'wbreuse'}
    REPORT['wb_connection_reuse'] = paths
    want = {'lock_timeout': 'error:lock_timeout', 'failure_halfway': 'error:injected', 'success': 'synced'}
    if SELFTEST:
        want['lock_timeout'] = 'synced'   # nothing holds a lock on SQLite: the first path places the batch, the others find nothing
        want['failure_halfway'] = 'synced'
    expect('WB S1: every path gave its expected result on one connection', all(paths.get(p, {}).get('result') == w for p, w in want.items()), json.dumps(paths))
    expect('WB S1: no transaction left open after any path', all(paths[p]['open_transactions'] == 0 for p in want if p in paths), json.dumps(paths))
    if not SELFTEST:
        expect('WB S1: the same connection throughout; its session lock wait unchanged by every path',
               all(paths[p]['same_connection'] and paths[p]['session_lock_wait_after'] == paths[p]['session_lock_wait_before'] == 2 for p in want), json.dumps(paths))
        expect('WB S1: nothing saved by the timed-out or failed transaction; the success then placed the whole batch',
               paths['lock_timeout']['batch_lines_unbuilt'] == WB_SIZE and paths['failure_halfway']['batch_lines_unbuilt'] == WB_SIZE
               and paths['success']['batch_lines_unbuilt'] == 0 and paths['success']['created'] == b['expected_placements'], json.dumps(paths))
    wb_check('WB S1', 'wb-s1')
    wb_probe('WB S1', ['wb-s1'])

    s1 = php('status')
    REPORT['wb_server_status_delta'] = {x: (s1.get(x) - s0.get(x)) if isinstance(s0.get(x), int) else None for x in s0} if isinstance(s0, dict) else None
    print('  builder phase server status delta:', json.dumps(REPORT['wb_server_status_delta']))


def finish(completed, stopped=None):
    ran = {r['round'] for r in REPORT['rounds']}
    if completed is not None:
        for r in REQUIRED_ROUNDS:
            if r not in ran:
                expect(f'required round {r} completed', False, 'missing')
    REPORT['completed'] = bool(completed)
    REPORT['stopped'] = stopped
    REPORT['totals'] = {k: sum(r.get(k, 0) for r in REPORT['rounds']) for k in ('calls', 'deadlocks', 'lock_timeouts', 'db_errors', 'worker_failures')}
    REPORT['expectations_failed'] = [e['check'] for e in REPORT['expectations'] if not e['ok']]
    REPORT['result'] = 'PASS' if completed and not REPORT['expectations_failed'] else 'FAIL'
    REPORT['finished_at'] = time.strftime('%Y-%m-%d %H:%M:%S')
    with open(os.path.join(OUT, 'report.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump(REPORT, f, indent=1)
    print('totals:', json.dumps(REPORT['totals']), '| server status delta:', json.dumps(REPORT.get('server_status_delta')))
    print('expectations failed:', REPORT['expectations_failed'] or 'none')
    print('RESULT:', REPORT['result'] + (f' (stopped: {stopped})' if stopped else ''))
    return 0 if REPORT['result'] == 'PASS' else 1


def main():
    what = sys.argv[1] if len(sys.argv) > 1 else 'check'
    n = int(sys.argv[2]) if len(sys.argv) > 2 else 6
    print('check:', json.dumps(php('check')))
    if what == 'check':
        return 0
    if what == 'failclosed':
        return failclosed()
    if what == 'nl-dryrun':   # harness check only, before a reset: the named-lock phase on the database as it is (not evidence)
        global OUT
        OUT = os.path.join(D, 'out-nl-dryrun')
        os.makedirs(OUT, exist_ok=True)
        try:
            phase_nl(n)
        except SystemExit as e:
            print('stopped:', e)
            return 1
        failed = [e['check'] for e in REPORT['expectations'] if not e['ok']]
        print('dry run expectations failed:', failed or 'none')
        return 1 if failed else 0
    if what == 'retest-p6b':
        try:
            retest_p6b(n)
        except SystemExit as e:
            return finish(False, str(e))
        except Exception as e:   # noqa: BLE001 - any harness fault fails the run
            return finish(False, type(e).__name__)
        return finish(True)
    if what == 'selftest-wb':   # harness development only: the builder rounds alone on a fresh SQLite scratch copy (not evidence)
        global REQUIRED_ROUNDS
        if not SELFTEST:
            raise SystemExit('selftest-wb runs only with KCONC_SELFTEST=1')
        REQUIRED_ROUNDS = list(WB_ROUNDS)
        try:
            print('prepare:', json.dumps(php('prepare')))
            phase_wb(n)
            audit = php('audit')
            REPORT['audit'] = audit
            for k in AUDIT_ZERO():
                expect(f'audit: {k} = 0', audit[k] == 0, str(audit[k]))
            expect('audit: no lost work-item updates', audit['work_item_lost_updates'] == [], json.dumps(audit['work_item_lost_updates']))
        except SystemExit as e:
            return finish(False, str(e))
        return finish(True)
    if what == 'retest-wb':
        try:
            retest_wb(n)
        except SystemExit as e:
            return finish(False, str(e))
        except Exception as e:   # noqa: BLE001 - any harness fault fails the run
            return finish(False, type(e).__name__)
        return finish(True)
    if what == 'retest-p4r5':
        try:
            retest_p4r5(n, int(sys.argv[3]) if len(sys.argv) > 3 else 4)
        except SystemExit as e:
            return finish(False, str(e))
        except Exception as e:   # noqa: BLE001 - any harness fault fails the run
            return finish(False, type(e).__name__)
        return finish(True)
    try:
        run(what, n)
    except SystemExit as e:   # a stage stopped: the report is still written, and the run fails
        return finish(False, str(e))
    except Exception as e:   # noqa: BLE001 - any harness fault fails the run
        return finish(False, type(e).__name__)
    return finish(True)


def AUDIT_ZERO():
    """Audit counters that must be zero after a run (all phases)."""
    return (('recovery_cases_duplicated', 'attempt_request_ids_duplicated', 'work_items_in_two_active_attempts', 'work_items_in_two_delivered_attempts_without_repeat',
              'recovery_events_duplicated', 'attempt_version_mismatch', 'case_attempt_count_mismatch', 'attempts_without_lines', 'cases_without_attempts',
              'work_item_events_duplicated', 'rows_left_by_injected_failures', 'self_authorised_attempts', 'override_events_duplicated',
              'override_events_without_audit', 'override_audit_without_event', 'copies_inside_cooldown_without_override', 'picked_items_mode_changed',
              'service_events_duplicated', 'service_version_mismatch', 'service_counter_mismatch', 'service_over_collected_or_served',
              'service_lines_without_events', 'service_negative_remaining', 'service_audit_mismatch', 'service_mode_conflicts',
              # Phase 6C.2G: the work-item builder
              'work_items_duplicated', 'wb_lines_without_work', 'wb_pattern_violations', 'wb_lines_outside_registered_batches',
              'wb_batch_line_count_mismatch', 'wb_orders_without_lines')
              + (() if SELFTEST else ('rows_left_by_lock_timeout_failures',)))


def run(what, n):
    fp1, fp2 = os.path.join(OUT, 'fingerprint-before.json'), os.path.join(OUT, 'fingerprint-after.json')
    if what == 'rounds':   # resume on a prepared database; the baseline fingerprint was taken before preparation
        if not os.path.isfile(fp1):
            raise SystemExit('stopped: no baseline fingerprint')
        REPORT['resumed'] = 'rounds on a database prepared earlier; baseline fingerprint from before preparation'
    else:
        php('fingerprint', fp1)
        # Synthetic orders, created in the simulation's own SQLite files (KITCHEN_SIMULATION=1), then frozen into a snapshot copy.
        # 4n+8 HOT orders for phases 4-6B; 12n+8 more HOT and 2n SHARED (one line prepared at HOT and BAR) for the Phase 6B acceptance cases.
        # 2026-12-23 final: 32n+32 HOT (rerun 3 ran out at 16n+16); capacity_check() verifies the Phase 6B needs before its first round.
        for station, count, items in (('HOT', 32 * n + 32, 3), ('SHARED', 3 * n, 1)):
            for k in range(count):
                subprocess.run(['php', 'artisan', 'kitchen:simulate', 'order', station, f'--items={items}'], cwd=APP, env={**ENV, 'KITCHEN_SIMULATION': '1'}, capture_output=True, check=True)
        print('prepare:', json.dumps(php('prepare')))
    s1 = php('status')
    phase4(n)
    phase5(n)
    phase_nl(n)
    capacity_check(n)
    phase6b(n)
    phase6b_more(n)
    phase6b_final(n)
    phase_wb(n)
    s2 = php('status')
    audit = php('audit')
    REPORT['audit'] = audit
    expect('audit: the builder rounds registered their batches', audit.get('wb_batches', 0) >= len(WB_ROUNDS), str(audit.get('wb_batches')))
    wia = php('wbworkitemaudit', check=False)
    REPORT['work_item_audit'] = wia
    expect('kitchen:work-item-audit (the application\'s read-only audit) finds nothing on the disposable database', wia.get('result') == 'clean', json.dumps(wia))
    for k in AUDIT_ZERO():
        expect(f'audit: {k} = 0', audit[k] == 0, str(audit[k]))
    expect('audit: no lost work-item updates', audit['work_item_lost_updates'] == [], json.dumps(audit['work_item_lost_updates']))
    REPORT['server_status_delta'] = {k: (s2.get(k) - s1.get(k)) if isinstance(s1.get(k), int) else None for k in s1} if isinstance(s1, dict) else None
    php('fingerprint', fp2)
    cmp = php('compare', fp1, fp2)
    REPORT['existing_data'] = cmp
    expect('.env unchanged', cmp['env_unchanged'])
    expect('application and Quinos databases unchanged', cmp['tables_changed'] == [], ', '.join(cmp['tables_changed']))
    REPORT['drop_check'] = php('drop-check')


def retest_p4r5(k, n):
    """Targeted rerun of P4 R5 after the settings fix, on the database prepared by the final run (no reset).
    Each iteration first resets HOT to the system default, so both concurrent switches again meet a missing
    station row (the condition that deadlocked). Ends with the audit and the read-only fingerprint compare."""
    global OUT, REQUIRED_ROUNDS
    if SELFTEST:
        raise SystemExit('retest-p4r5 runs against MariaDB only')
    base = os.path.join(OUT, 'fingerprint-before.json')
    if not os.path.isfile(base):
        raise SystemExit('stopped: no baseline fingerprint from the final run')
    OUT = os.path.join(D, 'out-retest-p4r5')
    os.makedirs(OUT, exist_ok=True)
    names = [f'p4-r5-mode-switch-during-preparation-retest{j}' for j in range(1, k + 1)]
    REQUIRED_ROUNDS = list(names)
    REPORT['mode'] += ' - targeted retest of P4 R5 after the settings fix (no reset)'
    fp0 = os.path.join(OUT, 'fingerprint-before.json')   # the retest's own baseline, taken just before it, as the full run does
    php('fingerprint', fp0)
    REPORT['setting_history_before'] = php('p4settinghistory', many=True)
    print('available pending HOT items:', json.dumps(php('p4available')))
    s1 = php('status')
    for j, name in enumerate(names, 1):
        st = php('p4settingstate')
        if st['station_row']:
            r = php('p4setting', 'sim_supervisor', '-', st['value'], f'kc4-M-reset-pre{j}', 0)
            st = php('p4settingstate')
            if r.get('result') != 'changed':
                raise SystemExit('stopped: could not reset HOT to the default')
        expect(f'P4 R5 retest {j}: precondition: no HOT station row (both switches meet a missing row)', not st['station_row'] and st['value'] == 1, json.dumps(st))
        p4_mode_switch(n, name, f'P4 R5 retest {j}', restore_default=True)
    s2 = php('status')
    REPORT['setting_history_after'] = php('p4settinghistory', many=True)
    audit = php('audit')
    REPORT['audit'] = audit
    for key in ('work_item_events_duplicated', 'picked_items_mode_changed', 'rows_left_by_injected_failures', 'rows_left_by_lock_timeout_failures',
                'recovery_cases_duplicated', 'attempt_request_ids_duplicated', 'attempt_version_mismatch'):
        expect(f'audit: {key} = 0', audit[key] == 0, str(audit[key]))
    expect('audit: no lost work-item updates', audit['work_item_lost_updates'] == [], json.dumps(audit['work_item_lost_updates']))
    REPORT['server_status_delta'] = {x: (s2.get(x) - s1.get(x)) if isinstance(s1.get(x), int) else None for x in s1} if isinstance(s1, dict) else None
    # Informational only: MariaDB 10.5's global Innodb_deadlocks did not move for the deadlock the final run caught (error 1213 per call is the evidence).
    print('server status delta (informational):', json.dumps(REPORT['server_status_delta']))
    fp2 = os.path.join(OUT, 'fingerprint-after.json')
    php('fingerprint', fp2)
    cmp = php('compare', fp0, fp2)
    REPORT['existing_data'] = cmp
    expect('.env unchanged', cmp['env_unchanged'])
    expect('application and Quinos databases unchanged', cmp['tables_changed'] == [], ', '.join(cmp['tables_changed']))
    # Cross-check against the final run's baseline (taken before that run's preparation): reported, judged by hand,
    # because staff may use the running application between the two runs.
    REPORT['existing_data_since_final_run_baseline'] = php('compare', base, fp2)


def retest_wb(n):
    """The builder rounds again on the database the full run prepared (no reset), with batch names prefixed by KCONC_WB_TAG.
    Own baseline fingerprint just before; the full audit (all phases) and the read-only compare at the end."""
    global OUT, REQUIRED_ROUNDS
    if SELFTEST:
        raise SystemExit('retest-wb runs against MariaDB only')
    if not WB_TAG:
        raise SystemExit('retest-wb needs KCONC_WB_TAG (a new prefix for the batch names)')
    OUT = os.path.join(D, 'out-retest-wb-' + WB_TAG.strip('-'))
    os.makedirs(OUT, exist_ok=True)
    REQUIRED_ROUNDS = list(WB_ROUNDS)
    REPORT['mode'] += f' - builder rounds again, batch prefix {WB_TAG} (no reset)'
    fp0 = os.path.join(OUT, 'fingerprint-before.json')
    php('fingerprint', fp0)
    s1 = php('status')
    phase_wb(n)
    s2 = php('status')
    audit = php('audit')
    REPORT['audit'] = audit
    for k in AUDIT_ZERO():
        expect(f'audit: {k} = 0', audit[k] == 0, str(audit[k]))
    expect('audit: no lost work-item updates', audit['work_item_lost_updates'] == [], json.dumps(audit['work_item_lost_updates']))
    REPORT['server_status_delta'] = {x: (s2.get(x) - s1.get(x)) if isinstance(s1.get(x), int) else None for x in s1} if isinstance(s1, dict) else None
    fp2 = os.path.join(OUT, 'fingerprint-after.json')
    php('fingerprint', fp2)
    cmp = php('compare', fp0, fp2)
    REPORT['existing_data'] = cmp
    expect('.env unchanged', cmp['env_unchanged'])
    expect('application and Quinos databases unchanged', cmp['tables_changed'] == [], ', '.join(cmp['tables_changed']))


def retest_p6b(n):
    """Targeted rerun of every Phase 6B round after the lock-order fix (section 20), on the database prepared by the
    acceptance run (no reset). Own baseline fingerprint just before it; the full audit (all phases) and the read-only
    compare at the end. Items: unused synthetic orders already in the disposable database."""
    global OUT, REQUIRED_ROUNDS
    if SELFTEST:
        raise SystemExit('retest-p6b runs against MariaDB only')
    OUT = os.path.join(D, 'out-retest-p6b')
    os.makedirs(OUT, exist_ok=True)
    REQUIRED_ROUNDS = P6B_ROUNDS + P6B_MORE
    REPORT['mode'] += ' - targeted rerun of the Phase 6B rounds after the lock-order fix (no reset)'
    fp0 = os.path.join(OUT, 'fingerprint-before.json')
    php('fingerprint', fp0)
    print('available pending HOT items:', json.dumps(php('p4available')))
    s1 = php('status')
    phase6b(n)
    phase6b_more(n)
    s2 = php('status')
    audit = php('audit')
    REPORT['audit'] = audit
    for k in AUDIT_ZERO():
        expect(f'audit: {k} = 0', audit[k] == 0, str(audit[k]))
    expect('audit: no lost work-item updates', audit['work_item_lost_updates'] == [], json.dumps(audit['work_item_lost_updates']))
    REPORT['server_status_delta'] = {x: (s2.get(x) - s1.get(x)) if isinstance(s1.get(x), int) else None for x in s1} if isinstance(s1, dict) else None
    fp2 = os.path.join(OUT, 'fingerprint-after.json')
    php('fingerprint', fp2)
    cmp = php('compare', fp0, fp2)
    REPORT['existing_data'] = cmp
    expect('.env unchanged', cmp['env_unchanged'])
    expect('application and Quinos databases unchanged', cmp['tables_changed'] == [], ', '.join(cmp['tables_changed']))
    base = os.path.join(D, 'out', 'fingerprint-before.json')
    if os.path.isfile(base):   # reported, judged by hand: staff may use the running application between runs
        REPORT['existing_data_since_acceptance_run_baseline'] = php('compare', base, fp2)


def failclosed():
    """Self-test only: sabotaged workers and an empty or missing round must each make the run FAIL."""
    global WORKER_TIMEOUT
    if not SELFTEST:
        raise SystemExit('failclosed runs only with KCONC_SELFTEST=1')
    print('prepare:', json.dumps(php('prepare')))
    items = php('p4pick', 6, 1)['picked']
    (a, va, _), (b, vb, _), (c, vc, _), (d, vd, _), (e, ve, _), (f, vf, _) = items[:6]
    WORKER_TIMEOUT = 6
    cases = {
        'fc-silent-exit': [(['p4act', 'sim_hot', 'ack_start', a, va, '-', 'fc-1'], None), (['p4act', 'sim_hot2', 'ack_start', b, vb, '-', 'fc-2'], {'KCONC_SABOTAGE': 'silent'})],
        'fc-crash': [(['p4act', 'sim_hot', 'ack_start', c, vc, '-', 'fc-3'], {'KCONC_SABOTAGE': 'crash'})],
        'fc-partial-result': [(['p4act', 'sim_hot', 'ack_start', f'{d},{e}', f'{vd},{ve}', '-', 'fc-4'], {'KCONC_SABOTAGE': 'partial'})],
        'fc-hang': [(['p4act', 'sim_hot', 'ack_start', f, vf, '-', 'fc-5'], {'KCONC_SABOTAGE': 'hang'})],
        'fc-empty-round': [],
    }
    for name, calls in cases.items():
        concurrent(name, calls, delay=3)
    # Phase 6B final (section 21): contention the application absorbs must still be seen. Real application paths, with the error injected
    # where MariaDB would raise it (the SQLite copy cannot produce it): a deadlock retried and then saved, a request that gives up as busy,
    # and an unrelated database error. Each must fail its round.
    WORKER_TIMEOUT = 60
    p6 = php('p6bsetup', 5, 1)['picked']
    if len(p6) < 5:
        raise SystemExit('stopped: failclosed needs 5 ready synthetic items')
    for name, (l, v, fp, q), sab in (('fc-retried-deadlock', p6[0], 'deadlock-once'), ('fc-unexpected-busy', p6[1], 'busy'), ('fc-db-error', p6[2], 'dberror')):
        concurrent(name, [(['p6bact', 'sim_runner', 'collect', l, '-', '-', '-', f'fc6-{name}', '-'], {'KCONC_SABOTAGE': sab})], delay=3)
    # Fixtures: a run that would run short stops before its first Phase 6B round.
    try:
        capacity_check(6, margin=1000)
    except SystemExit as e:
        print('  capacity check stopped the run:', e)
    # Audit counter: one request id reused on two items at different times is NOT a mismatch (positive control); a missing audit entry IS.
    (l1, _, _, _), (l2, _, _, _) = p6[3], p6[4]
    php('p6bact', 'sim_runner', 'collect', l1, '-', '-', 1, 'fc6-reused-rid', '-', 0)
    time.sleep(1.1)
    php('p6bact', 'sim_runner2', 'collect', l2, '-', '-', 1, 'fc6-reused-rid', '-', 0)
    control = php('audit')['service_audit_mismatch']
    REPORT['audit_counter_control'] = control
    print('  audit counter after reusing one request id on two items (must be 0):', control)
    php('fcauditdrop', 'fc6-reused-rid')
    after = php('audit')['service_audit_mismatch']
    expect('fc-audit: service_audit_mismatch = 0 after an audit entry was deleted', after == 0, str(after))
    # Phase 6C.2G: a builder that stops without reporting, and a batch nobody placed, must each fail.
    php('wbsetup')
    php('wbbatch', 'fc-wb-unbuilt', 10)
    concurrent('fc-wb-silent-builder', [(['wbsync', 0, 1], {'KCONC_SABOTAGE': 'silent'})], delay=3)
    wb_check('FC WB', 'fc-wb-unbuilt', ref=False)
    fc_audit = php('audit')
    expect('fc-wb-audit: wb_lines_without_work = 0 with a batch nobody placed', fc_audit['wb_lines_without_work'] == 0, str(fc_audit['wb_lines_without_work']))
    code = finish(True)   # REQUIRED_ROUNDS are all missing here, so this must FAIL too
    failed = set(REPORT['expectations_failed'])
    want = ['fc-silent-exit: every worker completed', 'fc-crash: every worker completed', 'fc-partial-result: every worker completed',
            'fc-hang: every worker completed', 'fc-empty-round: the round ran', 'required round p4-r1-duplicates-and-stale completed',
            'fc-retried-deadlock: no deadlock, not even one the application retried',
            'fc-unexpected-busy: no request gave up as busy (all contention resolved inside the lock wait)',
            'fc-db-error: no unexpected database errors (deadlocks, other errors)',
            'fixtures: enough synthetic sends for every Phase 6B round, with margin',
            'fc-audit: service_audit_mismatch = 0 after an audit entry was deleted',
            'required round p6b-s1-session-restored-on-every-path completed',
            'fc-wb-silent-builder: every worker completed', 'FC WB: fc-wb-unbuilt: every line placed, nothing lost (work items = expected placements)',
            'fc-wb-audit: wb_lines_without_work = 0 with a batch nobody placed', 'required round wb-r5-termination-while-holding-lock completed']
    detected = [w for w in want if w in failed]
    print(f'fail-closed checks detected: {len(detected)}/{len(want)}; positive control (reused request id) counter = {control} (must be 0); '
          f'overall exit code {code} (must be 1)')
    for w in want:
        print(('   detected  ' if w in failed else '   MISSED    ') + w)
    return 0 if len(detected) == len(want) and control == 0 and code == 1 else 2


if __name__ == '__main__':
    sys.exit(main())
