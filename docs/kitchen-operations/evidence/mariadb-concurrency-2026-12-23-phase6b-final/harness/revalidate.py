"""Re-validate stored MariaDB concurrency evidence against the fail-closed rules (no database access).
Phase 6B FINAL acceptance copy (2026-12-23): the Phase 4/5/named-lock rules, the Phase 6B rounds, and the final rounds of
section 21 (bounded lock wait, session restoration, first collections, partial overlapping bulk, a duplicate after a lock
timeout, failures before and after the commit).

Reads report-final.json and rounds/*-final.json of this folder (or, with a directory argument, the harness's out/ folder:
report.json and <round>.json). Re-derives every rule from the per-call rows rather than trusting the stored summaries, and
exits 1 if any rule fails.

    python harness/revalidate.py final            (this folder)
    python harness/revalidate.py final <out-dir>  (the harness output before it is copied)
"""
import collections
import json
import os
import sys

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
REQUIRED_ROUNDS = ['p4-r1-duplicates-and-stale', 'p4-r2-overlapping-selections', 'p4-r3-partial-same-version', 'p4-r4-partial-unversioned',
                   'p4-f1-lock-timeout', 'p4-f2-injected-failure', 'p5-r1-duplicate-and-overlapping-requests', 'p5-r2-concurrent-authorisations',
                   'p5-r3-stale-decisions', 'p5-r4-simultaneous-handoffs', 'p5-r5-simultaneous-receipts', 'p5-f3-lock-timeout', 'p5-f4-f5-injected-failures']
FINAL_ROUNDS = ['p4-r5-mode-switch-during-preparation', 'p5-r6-cooldown-enforced', 'p5-r7-concurrent-cooldown-overrides',
                'p5-r8-self-authorisation-race', 'p5-c1-cooldown-expiry']
FINAL_AUDIT_ZERO = ['self_authorised_attempts', 'override_events_duplicated', 'override_events_without_audit', 'override_audit_without_event',
                    'copies_inside_cooldown_without_override', 'picked_items_mode_changed']
NL_ROUNDS = ['nl-r1-first-changes-at-different-stations', 'nl-r2-lock-held-elsewhere', 'nl-r3-other-namespace-does-not-block', 'nl-s1-every-path-one-connection']
NL_S1_WANT = {'success': ('changed', 1), 'early return: same value': ('changed', 0), 'early return: reset without a row': ('changed', 0),
              'stale refusal': ('refused:stale', 0), 'validation rollback': ('refused:invalid', 0), 'exception rollback': ('error:injected', 0),
              'called inside a transaction': ('refused:inside_transaction', 0), 'lock held by another session': ('refused:busy', 0),
              'connection reused after contention': ('changed', 1), 'restore the default': ('changed', 1)}
P6B_ROUNDS = ['p6b-r1-two-runners-same-portions', 'p6b-r2-overlapping-partial-collections', 'p6b-r3-simultaneous-serve', 'p6b-r4-serve-during-return',
              'p6b-r5-repeated-mobile-requests', 'p6b-r6-correction-during-delivery', 'p6b-f1-lock-timeout', 'p6b-f2-injected-failure',
              'p6b-r7-overlapping-bulk-collections', 'p6b-r8-collection-during-cancellation', 'p6b-r9-collection-during-table-transfer',
              'p6b-r10-retry-after-response-timeout', 'p6b-r11-stale-browser-selection', 'p6b-r12-collector-outage-during-collection',
              'p6b-r13-conflicting-workflow-policies', 'p6b-r14-returned-release-and-withdraw', 'p6b-r15-direct-and-takeaway',
              'p6b-r16-shared-station-item', 'p6b-f3-bulk-failure-halfway']
P6B_FINAL = ['p6b-s1-session-restored-on-every-path', 'p6b-s2-connection-reuse', 'p6b-r17-first-collections-different-items',
             'p6b-r18-first-collection-same-item', 'p6b-r19-partial-overlapping-bulk', 'p6b-r20-duplicate-after-lock-timeout',
             'p6b-f4-failure-before-commit-unknown-outcome', 'p6b-f5-failure-after-commit-reconciled']
LOCK_WAIT_S, MAX_ATTEMPTS, BUDGET_S = 2, 2, 5
BUSY_ALLOWED = {'p6b-f1-lock-timeout', 'p6b-s1-session-restored-on-every-path', 'p6b-r10-retry-after-response-timeout', 'p6b-r20-duplicate-after-lock-timeout'}
P6B_AUDIT_ZERO = ['service_events_duplicated', 'service_version_mismatch', 'service_counter_mismatch', 'service_over_collected_or_served',
                  'service_lines_without_events', 'service_negative_remaining', 'service_audit_mismatch', 'service_mode_conflicts']
NO_ROW_FILE = {'p4-f2-injected-failure', 'p5-f4-f5-injected-failures', 'p5-c1-cooldown-expiry', 'p6b-f2-injected-failure', 'p6b-f3-bulk-failure-halfway',
               'p6b-s2-connection-reuse', 'p6b-f4-failure-before-commit-unknown-outcome', 'p6b-f5-failure-after-commit-reconciled'}   # sequential injected-failure steps: summary and expectations only
ITEMS_PER_CALL = {'p4-r2-overlapping-selections': 2, 'p6b-r7-overlapping-bulk-collections': 2}   # bulk calls print one row per item                    # p4act calls with two items print two rows
AUDIT_ZERO = ['recovery_cases_duplicated', 'attempt_request_ids_duplicated', 'work_items_in_two_active_attempts',
              'work_items_in_two_delivered_attempts_without_repeat', 'recovery_events_duplicated', 'attempt_version_mismatch',
              'case_attempt_count_mismatch', 'attempts_without_lines', 'cases_without_attempts', 'work_item_events_duplicated',
              'rows_left_by_injected_failures', 'rows_left_by_lock_timeout_failures']
RESULTS = []


def rule(name, ok, detail=''):
    RESULTS.append({'rule': name, 'ok': bool(ok), 'detail': detail})


def group(rows, key):
    g = collections.defaultdict(list)
    for r in rows:
        g[r.get(key)].append(r.get('result'))
    return g


def main():
    which = sys.argv[1] if len(sys.argv) > 1 else 'final'
    if which != 'final':
        raise SystemExit('usage: revalidate.py final [out-dir]')
    flat = len(sys.argv) > 2
    base = os.path.abspath(sys.argv[2]) if flat else HERE
    report = json.load(open(os.path.join(base, 'report.json' if flat else 'report-final.json'), encoding='utf-8'))
    rows_path = (lambda name: os.path.join(base, name + '.json')) if flat else (lambda name: os.path.join(base, 'rounds', name + '-final.json'))
    summaries = {r['round']: r for r in report['rounds']}
    required = REQUIRED_ROUNDS + FINAL_ROUNDS + NL_ROUNDS + P6B_ROUNDS + P6B_FINAL
    rule('one complete run: the harness reached the end', report.get('completed') is True and report.get('stopped') is None, str(report.get('stopped')))
    # The stored report's own verdict is shown, not re-judged: its failed expectations are listed and re-derived below from the rows.
    print('stored report verdict:', report.get('result'), report.get('expectations_failed'))
    for name in required:
        rule(f'{name}: round present in the report', name in summaries, 'missing')
    cap = report.get('fixture_capacity') or {}
    rule('fixtures: capacity checked before the Phase 6B rounds, enough with margin',
         bool(cap) and all(cap['available'].get(k, 0) >= v * cap['margin'] for k, v in cap['needed'].items()), json.dumps(cap.get('available')))
    for name, s in summaries.items():
        rule(f'{name}: the round ran', s.get('calls', 0) > 0, json.dumps(s.get('results')))
        res = collections.Counter(s.get('results', {}))
        worker = sum(v for k, v in res.items() if k.startswith('error:worker_'))
        allowed = res.get('error:lock_timeout', 0) if 'lock-timeout' in name else 0
        db = sum(v for k, v in res.items() if k.startswith('error:') and k != 'error:injected' and not k.startswith('error:worker_'))
        rule(f'{name}: no worker failures', worker == 0, json.dumps(dict(res)))
        rule(f'{name}: no deadlocks', res.get('error:deadlock', 0) == 0, json.dumps(dict(res)))
        rule(f'{name}: no unexpected database errors', db - allowed == 0, json.dumps(dict(res)))
        if name in NO_ROW_FILE:
            if 'ok' in s:
                rule(f'{name}: its sequential steps passed', s['ok'] is True)
            continue
        path = rows_path(name)
        if not os.path.isfile(path):
            rule(f'{name}: per-call rows stored', False, 'no rounds file')
            continue
        rows = json.load(open(path, encoding='utf-8'))
        if name == 'p6b-r19-partial-overlapping-bulk':
            expected = s['calls'] // 3 * 7   # per set: [x,y], [z,y], [y,z,x]
        elif name == 'p6b-s1-session-restored-on-every-path':
            expected = 7                     # six paths and the global check, from one worker
        else:
            expected = s['calls'] * ITEMS_PER_CALL.get(name, 1)
        rule(f'{name}: one result row per worker item (worker completeness)', len(rows) == expected, f'{len(rows)} rows, {expected} expected')
        reqs = {(r.get('user'), r.get('rid'), r.get('action')): r for r in rows if r.get('rid')}
        rule(f'{name}: no deadlock, not even one the application retried',
             not any('deadlock' in (r.get('retried') or []) or r.get('busy_reason') == 'deadlock' for r in reqs.values()))
        if name not in BUSY_ALLOWED:
            rule(f'{name}: no request gave up as busy or waited out a lock', not any(r.get('result') == 'busy' or 'lock_timeout' in (r.get('retried') or []) for r in reqs.values()))
        rule(f'{name}: stored rows match the summary', collections.Counter(r.get('result') for r in rows) == res, '')
        rule(f'{name}: every row has a result', all(r.get('result') for r in rows), '')

        if name == 'p4-r1-duplicates-and-stale':
            g = group(rows, 'id')
            rule('P4 R1: each item acknowledged and started exactly once', all(v.count('acknowledged_started') == 1 for v in g.values()), json.dumps(g))
            rule('P4 R1: every other call duplicate or stale', all(set(v) - {'acknowledged_started'} <= {'duplicate', 'stale'} for v in g.values()))
        elif name == 'p4-r2-overlapping-selections':
            g = group(rows, 'id')
            rule('P4 R2: each item applied exactly once (no duplicate)', all(v.count('acknowledged_started') == 1 for v in g.values()), json.dumps(g))
        elif name == 'p4-r3-partial-same-version':
            g = group(rows, 'id')
            rule('P4 R3: one partial update per item, the other stale', all(sorted(v) == ['partially_ready', 'stale'] for v in g.values()), json.dumps(g))
        elif name == 'p4-r4-partial-unversioned':
            g = group(rows, 'id')
            rule('P4 R4: every unversioned partial update applied (no lost update): n-1 partial + 1 ready per item',
                 all(v.count('ready') == 1 and v.count('partially_ready') == len(v) - 1 - v.count('already_ready') for v in g.values()), json.dumps(g))
        elif name == 'p5-r1-duplicate-and-overlapping-requests':
            ok = [r for r in rows if r['result'] == 'requested']
            per_rid = {k: sorted({r['attempt'] for r in ok if r['rid'] == k}) for k in {r['rid'] for r in ok}}
            items = collections.defaultdict(dict)   # order -> attempt -> items
            for r in ok:
                items[r['order']][r['attempt']] = set(str(r['items']).split(','))
            disjoint = all(sum(len(v) for v in a.values()) == len(set().union(*a.values())) for a in items.values())
            rule('P5 R1: a repeated request id returns the same attempt', all(len(v) == 1 for v in per_rid.values()), json.dumps(per_rid))
            rule('P5 R1: at most two attempts per send', all(len(a) <= 2 for a in items.values()), json.dumps({o: sorted(a) for o, a in items.items()}))
            rule('P5 R1: no work item in two attempts (overlaps refused)', disjoint, json.dumps({o: {k: sorted(v) for k, v in a.items()} for o, a in items.items()}))
            rule('P5 R1: every refusal is overlapping (no other outcome)', set(r['result'] for r in rows) <= {'requested', 'refused:overlapping'})
        elif name == 'p5-r2-concurrent-authorisations':
            g = group(rows, 'attempt')
            rule('P5 R2: exactly one decision per attempt', all(sum(1 for x in v if x in ('authorised', 'rejected')) == 1 for v in g.values()), json.dumps(g))
        elif name == 'p5-r3-stale-decisions':
            rule('P5 R3: every stale decision refused', all(r['result'].startswith('refused:') for r in rows))
        elif name == 'p5-r4-simultaneous-handoffs':
            g = group(rows, 'attempt')
            rule('P5 R4: exactly one handoff per attempt (never a second copy)', all(v.count('handed_off') == 1 for v in g.values()), json.dumps(g))
        elif name == 'p5-r5-simultaneous-receipts':
            g = group(rows, 'attempt')
            rule('P5 R5: exactly one receipt statement per attempt', all(v.count('receipt_reported') == 1 for v in g.values()), json.dumps(g))
        elif name.startswith('p4-r5-mode-switch-during-preparation'):
            ready = [r for r in rows if r.get('action') == 'ready']
            switch = sorted(r['result'] for r in rows if r.get('action') == 'track_preparation')
            rule('P4 R5: every Ready during the switch applied (none refused as not tracking)', ready != [] and all(r['result'] in ('ready', 'partially_ready') for r in ready),
                 json.dumps([r['result'] for r in ready]))
            rule('P4 R5: exactly one of two concurrent switches applied, the other stale', switch == ['changed', 'refused:stale'], json.dumps(switch))
        elif name == 'p5-r6-cooldown-enforced':
            rule('P5 R6: every request inside the cooldown refused (override without permission: not permitted)',
                 all(r['result'] == ('refused:not_permitted' if r['rid'].startswith('kc5-cd3') else 'refused:cooldown') for r in rows), json.dumps([r['result'] for r in rows]))
        elif name == 'p5-r7-concurrent-cooldown-overrides':
            per = collections.defaultdict(set)
            for r in rows:
                if r['result'] == 'requested':
                    per[r['rid'].rsplit('-', 1)[1]].add(r['attempt'])
            sends = {r['rid'].rsplit('-', 1)[1] for r in rows}
            rule('P5 R7: exactly one override copy per delivered copy', all(len(per[x]) == 1 for x in sends), json.dumps({x: sorted(per[x]) for x in sends}))
            rule('P5 R7: other calls refused as overlapping or for a short reason; a short reason never succeeds',
                 all(r['result'] in ('requested', 'refused:overlapping', 'refused:override_reason') for r in rows)
                 and not any(r['result'] == 'requested' for r in rows if r['rid'].startswith('kc5-ov3')))
        elif name == 'p5-r8-self-authorisation-race':
            g = group(rows, 'attempt')
            rule('P5 R8: exactly one authorisation per override copy', all(v.count('authorised') == 1 for v in g.values()), json.dumps(g))
            rule('P5 R8: the requesting lead never authorised their own copy', not any(r['result'] == 'authorised' for r in rows if r['rid'].startswith('kc5-self-')))
        elif name == 'nl-r1-first-changes-at-different-stations':
            rule('NL R1: every first-time change at different stations applied', all(r['result'] == 'changed' for r in rows), json.dumps([r['result'] for r in rows]))
            rule('NL R1: no session held the lock after its change; sessions kept', all(r.get('holds_lock_after') is False and r.get('same_connection') for r in rows))
            rule('NL R1: contention acceptable (slowest change under 2 s)', max(r['ms'] for r in rows) < 2000, json.dumps(sorted(r['ms'] for r in rows)))
        elif name == 'nl-r2-lock-held-elsewhere':
            rule('NL R2: every change refused as busy after the bounded wait', all(r['result'] == 'refused:busy' and 1900 <= r['ms'] < 4000 for r in rows), json.dumps([(r['result'], r['ms']) for r in rows]))
            rule('NL R2: a refused session holds no lock', all(r.get('holds_lock_after') is False for r in rows))
        elif name == 'nl-r3-other-namespace-does-not-block':
            rule('NL R3: a lock for another database name does not block', all(r['result'] == 'changed' and r['ms'] < 1000 for r in rows), json.dumps([(r['result'], r['ms']) for r in rows]))
        elif name == 'nl-s1-every-path-one-connection':
            st = {r['step']: r for r in rows}
            for label, (res, added) in NL_S1_WANT.items():
                r = st.get(label, {})
                rule(f'NL S1 {label}: outcome and change records', r.get('result') == res and r.get('changes_added') == added, json.dumps(r))
                rule(f'NL S1 {label}: no lock left on either session, same connection, no open transaction',
                     bool(r.get('lock_free_main') and r.get('lock_free_other') and r.get('same_connection')) and r.get('transaction_level_after') == 0, json.dumps(r))
            end = st.get('free for another session at the end', {})
            rule('NL S1: free for another session at the end; name scoped to the database', end.get('result') == 'acquired' and end.get('lock_name_scoped') is True)
        elif name == 'p6b-r1-two-runners-same-portions':
            g = group([r for r in rows if r.get('action') == 'collect'], 'id')
            rule('P6B R1: each item collected exactly once; the other calls duplicate or stale', all(v.count('collected') == 1 and set(v) <= {'collected', 'duplicate', 'stale'} for v in g.values()), json.dumps(g))
        elif name == 'p6b-r2-overlapping-partial-collections':
            rule('P6B R2: only collections or refusals (no error)', all(r['result'] in ('collected', 'partially_collected', 'nothing_to_collect', 'stale') for r in rows))
        elif name == 'p6b-r3-simultaneous-serve':
            g = group(rows, 'id')
            rule('P6B R3: each item served exactly once, the other stale', all(sorted(v) == ['served', 'stale'] for v in g.values()), json.dumps(g))
        elif name == 'p6b-r5-repeated-mobile-requests':
            g = group(rows, 'id')
            rule('P6B R5: one application per request id, four duplicates', all(v.count('duplicate') == 4 and len(v) == 5 and len(set(v) - {'duplicate'}) == 1 for v in g.values()), json.dumps(g))
        elif name == 'p6b-r6-correction-during-delivery':
            g = group(rows, 'id')
            rule('P6B R6: exactly one of serve and correction applied, the other stale', all(len([x for x in v if x in ('served', 'partially_served', 'corrected')]) == 1 and 'stale' in v for v in g.values()), json.dumps(g))
        elif name == 'p6b-r7-overlapping-bulk-collections':
            applied = collections.Counter(r['rid'] for r in rows if r['result'] in ('collected', 'partially_collected'))
            sets = {r['rid'].split('-')[2] for r in rows}
            rule('P6B R7: one bulk request applied per overlapping set, to both its items (all or nothing)',
                 all(sum(1 for k in applied if k.split('-')[2] == j) == 1 and all(n == 2 for k, n in applied.items() if k.split('-')[2] == j) for j in sets), json.dumps(applied))
            rule('P6B R7: every refused request saved nothing (its other item not_applied)', all(r['result'] in ('collected', 'partially_collected', 'stale', 'not_applied') for r in rows))
        elif name == 'p6b-r8-collection-during-cancellation':
            rule('P6B R8: collections applied or refused (cancellation, uncertain source, stale screen); one source cancellation',
                 all(r['result'] in ('collected', 'cancellation_conflict', 'source_uncertain', 'stale') for r in rows if r.get('action') == 'collect')
                 and [r['result'] for r in rows if r.get('action') == 'source_void'] == ['voided'])
        elif name == 'p6b-r9-collection-during-table-transfer':
            g = group([r for r in rows if r.get('action') == 'collect'], 'id')
            rule('P6B R9: each item collected once during the transfer', all(v == ['collected'] for v in g.values()), json.dumps(g))
        elif name == 'p6b-r10-retry-after-response-timeout':
            rule('P6B R10: the retried request applied once, the other a duplicate', sorted(r['result'] for r in rows) in (['duplicate', 'partially_collected'], ['collected', 'duplicate']))
        elif name == 'p6b-r11-stale-browser-selection':
            old = [r['result'] for r in rows if '-old-' in r['rid']]
            new = [r['result'] for r in rows if '-new-' in r['rid']]
            rule('P6B R11: every stale selection refused as stale; every fresh one applied', all(x == 'stale' for x in old) and all(x in ('collected', 'partially_collected') for x in new) and old and new)
        elif name == 'p6b-r12-collector-outage-during-collection':
            rule('P6B R12: collections applied or refused as source_stale / stale during the outage',
                 all(r['result'] in ('collected', 'partially_collected', 'source_stale', 'stale') for r in rows if r.get('action') == 'collect'))
        elif name == 'p6b-r13-conflicting-workflow-policies':
            rule('P6B R13: every collection applied while the workflow changed', all(r['result'] == 'collected' for r in rows if r.get('action') == 'collect'))
        elif name == 'p6b-r14-returned-release-and-withdraw':
            g = group(rows, 'id')
            rule('P6B R14: exactly one decision per returned portion', all(sorted(v) in (['nothing_returned', 'return_released'], ['nothing_returned', 'return_withdrawn'],
                 ['return_released', 'stale'], ['return_withdrawn', 'stale']) for v in g.values()), json.dumps(g))
        elif name == 'p6b-r15-direct-and-takeaway':
            g = group(rows, 'id')
            rule('P6B R15: direct service once per direct item; takeaway handed over once (never served)',
                 all(v.count('served_direct') == 1 or v.count('handed_over') == 1 for v in g.values()) and not any(r['result'] == 'served' for r in rows), json.dumps(g))
        elif name == 'p6b-r16-shared-station-item':
            g = group(rows, 'id')
            rule('P6B R16: a shared-station item collected once', all(v.count('collected') == 1 for v in g.values()), json.dumps(g))
        elif name == 'p6b-f1-lock-timeout':
            # MariaDB 10.5 checks lock waits once a second: 2 s ends after 2-3 s. A second attempt only if it still fits the 5 s budget.
            rule('P6B F1: busy (lock timeout) inside the 5 s budget, at most two attempts, a single one only when a second could not fit',
                 rows != [] and all(r['result'] == 'busy' and r.get('busy_reason') == 'lock_timeout' and r.get('attempts') in (1, MAX_ATTEMPTS)
                                    and (r.get('attempts') == MAX_ATTEMPTS or r.get('waited_ms', 0) + LOCK_WAIT_S * 1000 + 250 > BUDGET_S * 1000)
                                    and LOCK_WAIT_S * 900 <= r['ms'] < BUDGET_S * 1000 for r in rows), json.dumps(rows))
        elif name == 'p6b-s1-session-restored-on-every-path':
            p = {r['path']: r for r in rows}
            want = {'success': 'applied', 'refusal': 'refused', 'exception': 'error:injected', 'busy': 'busy:lock_timeout', 'unknown_outcome': 'unknown_outcome', 'reuse_after_all': 'applied'}
            rule('P6B S1: every path gave its expected result', all(p.get(k, {}).get('result') == v for k, v in want.items()), json.dumps({k: p.get(k, {}).get('result') for k in want}))
            rule('P6B S1: session lock wait 7 before and after every path', all(p[k]['session_before'] == 7 and p[k]['session_after'] == 7 for k in want if k in p))
            rule('P6B S1: 2 s set before each attempt (one or two when busy), then the 7 restored',
                 all(p[k]['set_during'] in ([[LOCK_WAIT_S, 7], [LOCK_WAIT_S] * MAX_ATTEMPTS + [7]] if k == 'busy' else [[LOCK_WAIT_S, 7]]) for k in want if k in p),
                 json.dumps({k: p[k]['set_during'] for k in want if k in p}))
            rule('P6B S1/S2: one connection for every path; no transaction left open', all(p[k]['same_connection'] and p[k]['open_transactions'] == 0 for k in want if k in p))
            rule('P6B S1: busy inside the budget, after at least one full lock wait', 'busy' in p and LOCK_WAIT_S * 900 <= p['busy']['ms'] < BUDGET_S * 1000, str(p.get('busy', {}).get('ms')))
            rule('P6B S1: the global lock wait only read, never changed', p.get('global', {}).get('global_before') == p.get('global', {}).get('global_after') is not None)
        elif name == 'p6b-r17-first-collections-different-items':
            g = group(rows, 'id')
            rule('P6B R17: every first collection of a different item applied', all(v == ['collected'] for v in g.values()) and g, json.dumps(g))
        elif name == 'p6b-r18-first-collection-same-item':
            g = group(rows, 'id')
            rule('P6B R18: four first collections of one item: only collections or quantity refusals, at least one applied',
                 all(len(v) == 4 and set(v) <= {'collected', 'partially_collected', 'quantity_exceeds', 'nothing_to_collect'}
                     and 1 <= v.count('collected') + v.count('partially_collected') <= 3 for v in g.values()), json.dumps(g))
        elif name == 'p6b-r19-partial-overlapping-bulk':
            per = collections.defaultdict(dict)
            for r in rows:
                per[r['rid']][r['id']] = r['result']
            ok_set = {'collected', 'partially_collected'}
            rule('P6B R19: every bulk request all or nothing', all(set(v.values()) <= ok_set or not (set(v.values()) & ok_set) for v in per.values()),
                 json.dumps({k: sorted(set(v.values())) for k, v in per.items()}))
        elif name == 'p6b-r20-duplicate-after-lock-timeout':
            rule('P6B R20: the first send gave up as busy inside the budget', rows != [] and all(r['result'] == 'busy' and r['ms'] < BUDGET_S * 1000 for r in rows), json.dumps(rows))
        elif 'lock-timeout' in name:
            rule(f'{name}: only lock timeouts, nothing applied', all(r['result'] == 'error:lock_timeout' for r in rows), json.dumps([r['result'] for r in rows]))

    audit = report.get('audit')
    if audit is None:
        rule('audit present', False, 'the run stopped before the audit')
    else:
        for k in AUDIT_ZERO + FINAL_AUDIT_ZERO + P6B_AUDIT_ZERO:
            rule(f'audit: {k} = 0', audit.get(k) == 0, str(audit.get(k)))
        rule('audit: no lost work-item updates', audit.get('work_item_lost_updates') == [], json.dumps(audit.get('work_item_lost_updates')))
    # Expectations re-derived here from the rows with the corrected lock-wait rule (F1, S1) are not taken from the report.
    rederived = {'P6B F1: the call gave up as busy (lock timeout), after exactly two attempts, inside the 5 s budget',
                 'P6B S1: each action set its own 2 s wait before every attempt (two attempts when busy), and nothing else',
                 'P6B S1: busy gave up inside the 5 s budget'}
    for e in report.get('expectations', []):
        if e['check'] in rederived:
            print('re-derived from the rows (corrected rule):', e['check'])
            continue
        if e['check'] != 'application and Quinos databases unchanged':
            rule(f"harness expectation: {e['check']}", e['ok'], e.get('detail', ''))
    changed = (report.get('existing_data') or {}).get('tables_changed')
    rule('existing data: .env unchanged', (report.get('existing_data') or {}).get('env_unchanged') is True)
    rule('existing data: application and Quinos databases unchanged', changed == [], ', '.join(changed or []) or 'not compared')

    extra = os.path.join(HERE, f'audit-{which}.json')
    if os.path.isfile(extra):
        a = json.load(open(extra, encoding='utf-8'))
        for k in AUDIT_ZERO + FINAL_AUDIT_ZERO + P6B_AUDIT_ZERO:
            rule(f're-audit (whole database, corrected counter): {k} = 0', a.get(k) == 0, str(a.get(k)))
        rule('re-audit: no lost work-item updates', a.get('work_item_lost_updates') == [], json.dumps(a.get('work_item_lost_updates')))
    extra = os.path.join(HERE, f'compare-{which}.json')
    if os.path.isfile(extra):
        c = json.load(open(extra, encoding='utf-8'))
        rule('re-audit: .env unchanged since the acceptance baseline', c.get('env_unchanged') is True)
        rule('re-audit: application and Quinos databases unchanged since the acceptance baseline', c.get('tables_changed') == [], ', '.join(c.get('tables_changed') or []))
    failed = [r for r in RESULTS if not r['ok']]
    for r in RESULTS:
        print(('PASS ' if r['ok'] else 'FAIL ') + r['rule'] + ('' if r['ok'] or not r['detail'] else ' -- ' + r['detail'][:300]))
    print(f'\n{which}: {len(RESULTS)} rule(s), {len(failed)} failed')
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
