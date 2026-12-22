"""Re-validate stored MariaDB concurrency evidence against the fail-closed rules of Phase 5A (no database access).

Reads report-*.json and rounds/*.json of this folder only. Re-derives every rule from the per-call rows rather than
trusting the stored summaries, and exits 1 if any rule fails.

    python harness/revalidate.py after-fix      (default)
    python harness/revalidate.py before-fix
    python harness/revalidate.py final          (2026-12-23 run of the refined code: also the Phase 5A refinement rounds)
    python harness/revalidate.py retest-p4r5    (2026-12-23 targeted P4 R5 retest after the settings fix, no reset)
    python harness/revalidate.py retest-p4r5-run1   (its first pass: rounds valid, compared against the older baseline)
    python harness/revalidate.py complete       (2026-12-23 final complete run with the settings fix: 18 rounds + named-lock rounds)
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
RETEST_ROUNDS = [f'p4-r5-mode-switch-during-preparation-retest{j}' for j in range(1, 6)]
NO_ROW_FILE = {'p4-f2-injected-failure', 'p5-f4-f5-injected-failures', 'p5-c1-cooldown-expiry'}   # sequential injected-failure steps: summary and expectations only
ITEMS_PER_CALL = {'p4-r2-overlapping-selections': 2}                    # p4act calls with two items print two rows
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
    which = sys.argv[1] if len(sys.argv) > 1 else 'after-fix'
    suffix = {'after-fix': '', 'before-fix': '-before-fix', 'final': '-final', 'retest-p4r5': '', 'retest-p4r5-run1': '-run1', 'complete': '-complete'}[which]
    report = json.load(open(os.path.join(HERE, f'report-{which}.json'), encoding='utf-8'))
    summaries = {r['round']: r for r in report['rounds']}
    retest = which.startswith('retest-p4r5')
    complete = which == 'complete'
    final = which == 'final' or retest or complete   # a retest audits the whole database the final run left, refinement checks included

    required = RETEST_ROUNDS if retest else REQUIRED_ROUNDS + (FINAL_ROUNDS if final else []) + (NL_ROUNDS if complete else [])
    for name in required:
        rule(f'{name}: round present in the report', name in summaries, 'missing')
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
            continue
        path = os.path.join(HERE, 'rounds', name + suffix + '.json')
        if not os.path.isfile(path):
            rule(f'{name}: per-call rows stored', False, 'no rounds file')
            continue
        rows = json.load(open(path, encoding='utf-8'))
        expected = s['calls'] * ITEMS_PER_CALL.get(name, 1)
        rule(f'{name}: one result row per worker item (worker completeness)', len(rows) == expected, f'{len(rows)} rows, {expected} expected')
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
        elif 'lock-timeout' in name:
            rule(f'{name}: only lock timeouts, nothing applied', all(r['result'] == 'error:lock_timeout' for r in rows), json.dumps([r['result'] for r in rows]))

    audit = report.get('audit')
    if audit is None:
        rule('audit present', False, 'the run stopped before the audit')
    else:
        for k in AUDIT_ZERO + (FINAL_AUDIT_ZERO if final else []):
            rule(f'audit: {k} = 0', audit.get(k) == 0, str(audit.get(k)))
        rule('audit: no lost work-item updates', audit.get('work_item_lost_updates') == [], json.dumps(audit.get('work_item_lost_updates')))
    for e in report.get('expectations', []):
        if e['check'] != 'application and Quinos databases unchanged':
            rule(f"harness expectation: {e['check']}", e['ok'], e.get('detail', ''))
    changed = (report.get('existing_data') or {}).get('tables_changed')
    rule('existing data: .env unchanged', (report.get('existing_data') or {}).get('env_unchanged') is True)
    rule('existing data: application and Quinos databases unchanged', changed == [], ', '.join(changed or []) or 'not compared')

    failed = [r for r in RESULTS if not r['ok']]
    for r in RESULTS:
        print(('PASS ' if r['ok'] else 'FAIL ') + r['rule'] + ('' if r['ok'] or not r['detail'] else ' -- ' + r['detail'][:300]))
    print(f'\n{which}: {len(RESULTS)} rule(s), {len(failed)} failed')
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
