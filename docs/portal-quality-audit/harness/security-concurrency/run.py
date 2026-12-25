"""GFS Portal, Phase 6E.3A (Part G), extended in Phase 6E.3B and 6E.3C: isolated concurrency test of ticket numbering
and durable submission keys, staff safeguards, password changes, session revocation, rate-limit enforcement, deadlocks,
audit completeness and the Audit History index benchmark (orchestrator).

    python -I run.py check                    server, database and account checks only (read-only)
    python -I run.py all                      check, prepare, fingerprint, every round, fingerprint, report
    SCONC_SELFTEST=1 python -I run.py all     the same rounds on a new SQLite file (harness self-test only)
    SCONC_SELFTEST=1 python -I run.py failclosed   sabotaged workers must make a round fail
    python -I run.py limiter                  after "all", on the same preparation: ExactRateLimiter on the prepared
                                              "limiter" store, checks l1 to l8 (Phase 6E.3C run 2)

Environment: SCONC_OUT (a new folder under storage/app/portal-quality-audit/phase6e3a/), and for MariaDB
SCONC_EXPECTED_HOST plus the restricted account's credentials (SCONC_DB_USERNAME + SCONC_DB_PASSWORD, or
SCONC_CREDENTIALS_FILE). Credentials are inherited by the PHP processes only: never on a command line, never printed.
Nothing here creates, drops or resets a database.

Fail closed: a round passes only when every worker exits 0 and returns exactly one result row for itself; a run
passes only when every required round ran and passed. A missing, extra, malformed or unexpected row is a failure.
"""
import json
import os
import subprocess
import sys
import time

D = os.path.dirname(os.path.abspath(__file__))
PHP = os.path.join(D, 'sconc.php')
APP = os.path.abspath(os.path.join(D, '..', '..', '..', '..'))
SELFTEST = os.environ.get('SCONC_SELFTEST') == '1'
OUT = os.environ.get('SCONC_OUT', '')
TIMEOUT = int(os.environ.get('SCONC_WORKER_TIMEOUT', '90'))
ENV = {k: v for k, v in os.environ.items() if k != 'KITCHEN_SIMULATION'}
REPORT = {'mode': 'selftest (SQLite file)' if SELFTEST else 'MariaDB gfs_portal_security_disposable',
          'started_at': time.strftime('%Y-%m-%d %H:%M:%S'), 'rounds': [], 'expectations': []}

REQUIRED = ['t1-distinct-forms', 't2-same-form', 't3-mail-failure', 't4-ticket-rollback',
            'a1-parallel-replacements', 'a2-last-security-admin', 'a3-last-staff-admin', 'a4-deactivate-holders',
            'a5-separated-roles', 'a6-audit-rollback', 'l1-lock-timeout',
            # Phase 6E.3B
            't5-number-after-9999', 't6-month-rollover', 't7-retry-after-interruption',
            'p1-own-password-race', 'p2-reset-and-own-change', 'c1-rate-limiter', 'a7-self-deactivation',
            # Phase 6E.3C
            't8-late-resends-durable-key', 's1-reset-revokes-sessions', 's2-deactivation-revokes-sessions',
            'c2-route-limit-enforced', 'c3-staff-limits-separate', 'c4-sign-in-reservations', 'd1-forced-deadlock',
            'z1-audit-completeness', 'b1-audit-index-benchmark']
AUDIT_SEEN = {'rows': 0}   # Phase 6E.3C: audit rows the rounds found for their own accounts, summed for z1


def stop(msg):
    print('STOPPED: ' + msg)
    REPORT['stopped'] = msg
    write_report()
    sys.exit(1)


def parse(text):
    rows = []
    for line in text.splitlines():
        line = line.strip()
        if line.startswith('{'):
            try:
                rows.append(json.loads(line))
            except ValueError:
                rows.append({'malformed': True})
    return rows


def php(*args, extra=None):
    p = subprocess.run(['php', PHP, *map(str, args)], cwd=APP, env={**ENV, **(extra or {})}, capture_output=True, text=True, timeout=TIMEOUT * 4)
    if p.returncode != 0:
        refused = [l for l in p.stderr.splitlines() if l.startswith('refused:')]
        stop(f'{args[0]}: ' + (refused[0] if refused else f'exit {p.returncode}'))
    rows = parse(p.stdout)
    if len(rows) != 1:
        stop(f'{args[0]}: expected one result row, got {len(rows)}')
    return rows[0]


def concurrent(name, calls, extra=None, delay=3.0, holder=None):
    """Start every call at the same instant; returns (rows, failures). calls: list of argument lists (after the index)."""
    start_us = int((time.time() + delay) * 1e6)
    procs = []
    hold = None
    if holder:
        hold = subprocess.Popen(['php', PHP, 'hold', name, str(holder)], cwd=APP, env={**ENV, **(extra or {})}, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        line = hold.stdout.readline()
        if '"held":true' not in line.replace(' ', ''):
            hold.kill()
            stop(f'{name}: the lock holder did not start')
        start_us = int((time.time() + delay) * 1e6)
    for i, call in enumerate(calls):
        procs.append(subprocess.Popen(['php', PHP, 'worker', name, str(i), str(start_us), *map(str, call)], cwd=APP,
                                      env={**ENV, **(extra or {})}, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True))
    rows, failures = [], []
    for i, p in enumerate(procs):
        try:
            so, se = p.communicate(timeout=TIMEOUT)
        except subprocess.TimeoutExpired:
            p.kill()
            failures.append({'index': i, 'problem': 'timeout'})
            continue
        got = parse(so)
        mine = [r for r in got if r.get('round') == name and r.get('index') == i and not r.get('malformed')]
        if p.returncode != 0:
            failures.append({'index': i, 'problem': f'exit {p.returncode}'})
        elif len(got) != 1 or len(mine) != 1:
            failures.append({'index': i, 'problem': f'{len(got)} rows, {len(mine)} for this worker'})
        else:
            rows.append(mine[0])
    if hold:
        hold.wait(timeout=TIMEOUT)
    return rows, failures


def expect(rnd, name, ok, detail=''):
    REPORT['expectations'].append({'round': rnd, 'expectation': name, 'ok': bool(ok), 'detail': detail})
    print(('  ok    ' if ok else '  FAIL  ') + name + (f'  ({detail})' if detail else ''))
    return bool(ok)


def results(rows):
    out = {}
    for r in rows:
        out[r['result']] = out.get(r['result'], 0) + 1
    return out


def record(name, rows, failures, state, n):
    os.makedirs(os.path.join(OUT, 'rounds'), exist_ok=True)
    with open(os.path.join(OUT, 'rounds', name + '.json'), 'w', encoding='utf-8') as f:
        json.dump({'round': name, 'workers': n, 'rows': rows, 'failures': failures, 'state': state}, f, indent=1)
    REPORT['rounds'].append({'round': name, 'workers': n, 'results': results(rows), 'worker_failures': len(failures),
                             'ms_max': max([r.get('ms', 0) for r in rows] or [0])})


def common(name, rows, failures, n, allowed_errors=()):
    expect(name, 'the round had workers (an empty round never passes)', n > 0, str(n))
    expect(name, 'every worker returned exactly one row', n > 0 and not failures and len(rows) == n, f'{len(rows)}/{n}, failures {failures[:3]}')
    bad = [r['result'] for r in rows if r['result'].startswith('error:') and r['result'] not in allowed_errors]
    expect(name, 'no unexpected database or application error', not bad, ', '.join(sorted(set(bad))))


def ticket_round(name, n, key_mode, mail='ok', fail_on=None, layout='none', at=None, delays=None, extra=None):
    php('seed', name, layout)
    # Form keys are unique per round: a key reused from an earlier round is (correctly) answered "already submitted".
    tag = REQUIRED.index(name) + 1
    keys = [f'00000000-0000-4000-8{tag:03d}-{i:012d}' for i in range(n)] if key_mode == 'distinct' else [f'00000000-0000-4000-8{tag:03d}-000000000001'] * n
    extra = dict(extra or {}, **({'SCONC_FAIL_ON': fail_on} if fail_on else {}))
    rows, failures = concurrent(name, [['ticket', k, mail, (at[i] if at else '-'), (delays[i] if delays else 0)] for i, k in enumerate(keys)], extra or None)
    state = php('state', name)
    record(name, rows, failures, state, n)
    print(f'{name}: {results(rows)}; tickets {state["tickets"]}')
    common(name, rows, failures, n)
    expect(name, 'no ticket number used twice in the whole table', state['duplicate_numbers_in_table'] == 0)
    expect(name, 'success notices equal saved tickets', sum(1 for r in rows if r['result'] == 'saved') == state['tickets'] or key_mode == 'same')
    return rows, state


def admin_round(name, layout, n, calls, extra=None, holder=None, allowed=(), audited_refusals=True):
    php('seed', name, layout, n)
    before = php('state', name)
    rows, failures = concurrent(name, calls, extra, holder=holder)
    state = php('state', name)
    record(name, rows, failures, state, len(calls))
    print(f'{name}: {results(rows)}; security holders {state["round_security_holders"]}, staff holders {state["round_staff_holders"]}')
    common(name, rows, failures, len(calls), allowed)
    done = sum(1 for r in rows if r['result'] == 'done')
    refused = sum(1 for r in rows if r['result'].startswith('refused:'))
    audit = state['audit'] if isinstance(state['audit'], dict) else {}
    if not isinstance(state['audit'], (dict, list)) or (isinstance(state['audit'], list) and state['audit']):
        stop(f'{name}: malformed audit summary')
    AUDIT_SEEN['rows'] += sum(audit.values())
    done_rows = sum(v for k, v in audit.items() if not k.endswith('.refused'))
    refused_rows = sum(v for k, v in audit.items() if k.endswith('.refused'))
    expect(name, 'one audit row per completed change', done_rows == done, f'{done_rows} rows, {done} done')
    if audited_refusals:
        expect(name, 'one refusal row per refused change', refused_rows == refused, f'{refused_rows} rows, {refused} refused')
    else:   # a refused Change Password is not audited (as before Phase 6E.3B)
        expect(name, 'no refusal rows for refused password changes', refused_rows == 0, f'{refused_rows} rows')
    return rows, state, before


def suffixes(numbers, prefix):
    return sorted(int(x[len(prefix):]) for x in numbers if x.startswith(prefix))


def contiguous(values):
    return bool(values) and len(set(values)) == len(values) and values[-1] - values[0] + 1 == len(values)


def run_all():
    print('check:', json.dumps(php('check'))[:400])
    php('prepare')
    REPORT['fingerprint_before'] = php('fingerprint')['tables']
    n = int(os.environ.get('SCONC_WORKERS', '25'))

    rows, st = ticket_round('t1-distinct-forms', n, 'distinct')
    expect('t1-distinct-forms', 'every form saved once with its own number', st['tickets'] == n and st['distinct_numbers'] == n, f'{st["tickets"]} tickets')
    expect('t1-distinct-forms', 'two mails per saved ticket, sent after saving', sum(r['mails'] for r in rows) == 2 * st['tickets'])

    rows, st = ticket_round('t2-same-form', n, 'same')
    r = results(rows)
    expect('t2-same-form', 'one form sent many times makes one ticket', st['tickets'] == 1)
    expect('t2-same-form', 'one success, every other copy told it was already submitted (or still being sent)',
           r.get('saved', 0) == 1 and r.get('repeated', 0) + r.get('still_pending', 0) == n - 1, json.dumps(r))
    expect('t2-same-form', 'one pair of mails in total', sum(x['mails'] for x in rows) == 2)

    rows, st = ticket_round('t3-mail-failure', 5, 'distinct', mail='fail')
    expect('t3-mail-failure', 'a mail failure never loses a ticket', st['tickets'] == 5 and results(rows).get('saved', 0) == 5)
    expect('t3-mail-failure', 'no mail reported sent', sum(x['mails'] for x in rows) == 0)

    rows, st = ticket_round('t4-ticket-rollback', 5, 'distinct', fail_on='tickets')
    expect('t4-ticket-rollback', 'a failed insert saves nothing and reports "not saved"', st['tickets'] == 0 and results(rows).get('not_saved', 0) == 5, json.dumps(results(rows)))
    expect('t4-ticket-rollback', 'no mail for an unsaved ticket', sum(x['mails'] for x in rows) == 0)

    k = 10
    rows, st, _ = admin_round('a1-parallel-replacements', 'targets', k, [['replace', 'actor', f't{i}'] for i in range(1, k + 1)])
    expect('a1-parallel-replacements', 'every replacement applied in full', results(rows).get('done', 0) == k
           and all(st['permissions'][f't{i}'] == ['dashboard', 'reports.void', 'sales.index'] for i in range(1, k + 1)))

    h = 5
    cross = lambda action: [[action, f'h{i}', f'h{i % h + 1}'] for i in range(1, h + 1)]
    rows, st, _ = admin_round('a2-last-security-admin', 'holders', h, cross('strip-security'))
    expect('a2-last-security-admin', 'at least one active security administrator remains', st['round_security_holders'] >= 1, str(st['round_security_holders']))
    expect('a2-last-security-admin', 'refusals give the last-security reason', all(x['result'] in ('done', 'refused:last_security_admin') for x in rows))

    rows, st, _ = admin_round('a3-last-staff-admin', 'holders', h, cross('strip-staff'))
    expect('a3-last-staff-admin', 'at least one active staff administrator remains', st['round_staff_holders'] >= 1, str(st['round_staff_holders']))
    expect('a3-last-staff-admin', 'refusals give the last-staff reason', all(x['result'] in ('done', 'refused:last_staff_admin') for x in rows))

    rows, st, _ = admin_round('a4-deactivate-holders', 'holders', h, cross('deactivate'))
    expect('a4-deactivate-holders', 'both permissions keep an active holder', st['round_security_holders'] >= 1 and st['round_staff_holders'] >= 1)

    rows, st, _ = admin_round('a5-separated-roles', 'separate', 1, [['strip-security', 'staff', 'sec'], ['strip-staff', 'sec', 'staff']])
    expect('a5-separated-roles', 'neither sole holder can be removed', results(rows).get('done', 0) == 0
           and st['permissions']['sec'] == ['settings.security'] and st['permissions']['staff'] == ['settings.staff'], json.dumps(results(rows)))

    # Phase 6E.3B: every holder tries to deactivate their own account at the same moment.
    rows, st, before = admin_round('a7-self-deactivation', 'holders', h, [['deactivate', f'h{i}', f'h{i}'] for i in range(1, h + 1)])
    expect('a7-self-deactivation', 'every self-deactivation is refused with its own reason', results(rows).get('refused:self_deactivate', 0) == h, json.dumps(results(rows)))
    expect('a7-self-deactivation', 'nobody was deactivated', st['round_security_holders'] == before['round_security_holders']
           and st['round_staff_holders'] == before['round_staff_holders'], f'{st["round_security_holders"]} / {st["round_staff_holders"]}')

    rows, st, before = admin_round('a6-audit-rollback', 'targets', 3, [['replace', 'actor', f't{i}'] for i in range(1, 4)], extra={'SCONC_FAIL_ON': 'staff_audit_logs'}, allowed=('error:injected',))
    expect('a6-audit-rollback', 'an audit failure rolls the whole change back', results(rows).get('error:injected', 0) == 3
           and all(st['permissions'][f't{i}'] == before['permissions'][f't{i}'] for i in range(1, 4)))

    lock_err = 'error:sqlite_busy' if SELFTEST else 'error:lock_timeout'
    # Phase 6E.3C MariaDB acceptance: StaffAdministration retries a change up to 3 times on a lock wait timeout, so the
    # lock is held (12 s, workers start 3 s in) well past 3 x 1 s; the first MariaDB run held it 6 s and the third try won.
    rows, st, before = admin_round('l1-lock-timeout', 'targets', 3, [['replace', 'actor', f't{i}'] for i in range(1, 4)],
                                   extra={'SCONC_LOCK_WAIT': '1', 'SCONC_BUSY_MS': '1000'}, holder=12, allowed=(lock_err,))
    expect('l1-lock-timeout', 'a change that cannot get the lock in time fails and changes nothing', results(rows).get(lock_err, 0) == 3
           and all(st['permissions'][f't{i}'] == before['permissions'][f't{i}'] for i in range(1, 4)), json.dumps(results(rows)))

    # ── Phase 6E.3B ────────────────────────────────────────────────────────────────────────────────────────────
    rows, st = ticket_round('t5-number-after-9999', 12, 'distinct', layout='numbering')
    prefix = os.path.commonprefix(st['numbers'])[:11] if st['numbers'] else ''
    nums = suffixes(st['numbers'], prefix)
    expect('t5-number-after-9999', 'every form saved, numbers unique and without gaps past 9,999', results(rows).get('saved', 0) == 12 and contiguous(nums)
           and nums[0] > 9997 and nums[-1] >= 10000, f'{nums[:2]}..{nums[-2:]}' if nums else 'none')
    expect('t5-number-after-9999', 'five digits after 9999', all(len(x) - len(prefix) == (5 if int(x[len(prefix):]) >= 10000 else 4) for x in st['numbers']))

    at = ['2031-01-31_23:59:59'] * 6 + ['2031-02-01_00:00:01'] * 6
    rows, st = ticket_round('t6-month-rollover', 12, 'distinct', at=at)
    jan, feb = suffixes(st['numbers'], 'TKT-203101-'), suffixes(st['numbers'], 'TKT-203102-')
    expect('t6-month-rollover', 'each month numbered on its own, unique and without gaps', len(jan) == 6 and len(feb) == 6 and contiguous(jan) and contiguous(feb), f'{jan} / {feb}')

    rows, st = ticket_round('t7-retry-after-interruption', 4, 'same', delays=[0, 1500, 1500, 1500], extra={'SCONC_EXIT_AFTER_COMMIT': '0'})
    r = results(rows)
    expect('t7-retry-after-interruption', 'the interrupted request saved its ticket; resends add none', st['tickets'] == 1 and r.get('interrupted_after_commit', 0) == 1, json.dumps(r))
    expect('t7-retry-after-interruption', 'resends are told it is still being sent or already submitted', r.get('still_pending', 0) + r.get('repeated', 0) == 3, json.dumps(r))
    # Phase 6E.3C: the durable key finds the saved ticket, and the mails its interrupted request never sent go out once.
    expect('t7-retry-after-interruption', 'the mails the interrupted request never sent are sent once, by one resend', sum(x.get('mails', 0) for x in rows) == 2
           and st['notified'] == 1, f'{sum(x.get("mails", 0) for x in rows)} mails, notified {st["notified"]}')

    k = 6
    rows, st, _ = admin_round('p1-own-password-race', 'password', 1, [['own-password', 'u1', 'u1'] for _ in range(k)], audited_refusals=False)
    r = results(rows)
    winner = [x['index'] for x in rows if x['result'] == 'done']
    expect('p1-own-password-race', 'one change wins, every other session is refused as stale', r.get('done', 0) == 1 and r.get('refused:stale_session', 0) == k - 1, json.dumps(r))
    expect('p1-own-password-race', 'the account ends with the winner\'s password', len(winner) == 1 and st['password'] == str(winner[0] + 1), f'{st["password"]} / {winner}')

    rows, st, _ = admin_round('p2-reset-and-own-change', 'password', 1, [['reset-password', 'actor', 'u1']] + [['own-password', 'u1', 'u1'] for _ in range(3)], audited_refusals=False)
    r = results(rows)
    own_done = [x['index'] for x in rows if x['action'] == 'own-password' and x['result'] == 'done']
    reset_ok = any(x['action'] == 'reset-password' and x['result'] == 'done' for x in rows)
    expect('p2-reset-and-own-change', 'the reset always applies; at most one self-service change does', reset_ok and len(own_done) <= 1
           and r.get('done', 0) + r.get('refused:stale_session', 0) == 4, json.dumps(r))
    expect('p2-reset-and-own-change', 'the old password no longer works (every earlier session is invalid)', st['password'] in ['reset'] + [str(i + 1) for i in own_done], str(st['password']))

    rows, failures = concurrent('c1-rate-limiter', [['limiter', 100] for _ in range(8)])
    st = php('state', 'c1-rate-limiter')
    record('c1-rate-limiter', [{k: v for k, v in x.items() if k != 'values'} for x in rows], failures, {'limiter_attempts': st['limiter_attempts']}, 8)
    common('c1-rate-limiter', rows, failures, 8)
    values = [v for x in rows for v in x.get('values', [])]
    expect('c1-rate-limiter', 'no lost increment: 800 hits counted once each', st['limiter_attempts'] == 800 and len(values) == 800 and len(set(values)) == 800, f'{st["limiter_attempts"]} counted, {len(set(values))} distinct of {len(values)}')
    expect('c1-rate-limiter', 'no negative or zero count', all(v >= 1 for v in values))

    run_6e3c()
    REPORT['fingerprint_after'] = php('fingerprint')['tables']


def run_6e3c():
    # ── Phase 6E.3C ────────────────────────────────────────────────────────────────────────────────────────────
    # t8: the first request saves and dies before mailing; four resends come 10 minutes, 1 hour and 2 hours later (the
    # cache claim long expired), two of them at the same moment. One ticket, its mails sent once, every resend told.
    name = 't8-late-resends-durable-key'
    php('seed', name, 'none')
    key = f'00000000-0000-4000-8{REQUIRED.index(name) + 1:03d}-000000000001'
    rows1, f1 = concurrent(name, [['ticket', key, 'ok', '-', 0]], {'SCONC_EXIT_AFTER_COMMIT': '0'})
    rows2, f2 = concurrent(name, [['ticket', key, 'ok', at, 0] for at in ('+600s', '+3600s', '+7200s', '+7200s')])
    for r in rows2:
        r['batch'] = 'late'
    rows, failures = rows1 + rows2, f1 + [dict(x, batch='late') for x in f2]
    st = php('state', name)
    record(name, rows, failures, st, 5)
    common(name, rows1, f1, 1)
    common(name, rows2, f2, 4)
    r2 = results(rows2)
    expect(name, 'the first request saved its ticket and died before mailing', results(rows1).get('interrupted_after_commit', 0) == 1)
    expect(name, 'every late resend is told it was already submitted; no second ticket', r2.get('repeated', 0) == 4 and st['tickets'] == 1, json.dumps(r2))
    expect(name, 'the two mails are sent exactly once across the simultaneous resends', sum(x.get('mails', 0) for x in rows2) == 2 and st['notified'] == 1,
           f'{sum(x.get("mails", 0) for x in rows2)} mails, notified {st["notified"]}')

    # s1/s2: twelve sessions of one account are checked continuously while an administrator resets its password (s1)
    # or deactivates it (s2) one second after the start. Every session must end refused, and no check that began after
    # the change was committed may accept the session.
    for name, action in (('s1-reset-revokes-sessions', 'reset-password'), ('s2-deactivation-revokes-sessions', 'deactivate')):
        php('seed', name, 'password')
        calls = [['session-check', 'u1'] for _ in range(12)] + [[action, 'actor', 'u1', 1000]]
        rows, failures = concurrent(name, calls, {'SCONC_CHECK_MS': '4000'})
        st = php('state', name)
        record(name, rows, failures, st, len(calls))
        common(name, rows, failures, len(calls))
        change = [x for x in rows if x['action'] == action]
        checks = [x for x in rows if x['action'] == 'session-check']
        done_us = change[0].get('done_us') if change and change[0]['result'] == 'done' else None
        expect(name, 'the administrator change was applied', done_us is not None, json.dumps(results(change)))
        expect(name, 'every session ends refused, none accepted again after a refusal', len(checks) == 12 and all(x['result'] == 'revoked' for x in checks), json.dumps(results(checks)))
        late = [x for x in checks if done_us is not None and x.get('last_ok_us') is not None and x['last_ok_us'] > done_us]
        expect(name, 'no check that began after the change was committed accepted the session', done_us is not None and not late, f'{len(late)} late acceptances')
        expect(name, 'one audit row for the change', sum((st['audit'] or {}).values()) == 1 if isinstance(st['audit'], dict) else False, json.dumps(st['audit']))
        AUDIT_SEEN['rows'] += sum(st['audit'].values()) if isinstance(st['audit'], dict) else 0

    # c2: one route limit (throttle:50,1 through AtomicThrottle), 16 processes x 10 requests from the same client.
    name = 'c2-route-limit-enforced'
    rows, failures = concurrent(name, [['throttle', 10, 50] for _ in range(16)])
    record(name, rows, failures, {}, 16)
    common(name, rows, failures, 16)
    allowed = sum(x.get('allowed', 0) for x in rows)
    expect(name, 'exactly the limit is let through (50 of 160), the rest refused with 429', allowed == 50 and sum(x.get('refused', 0) for x in rows) == 110, f'{allowed} allowed')

    # c3: a per-staff limit (StaffThrottle, 10 a minute), two accounts at once, 8 processes each x 4 requests.
    name = 'c3-staff-limits-separate'
    php('seed', name, 'password')
    rows, failures = concurrent(name, [['staff-throttle', 4, 10, 'actor'] for _ in range(8)] + [['staff-throttle', 4, 10, 'u1'] for _ in range(8)])
    record(name, rows, failures, {}, 16)
    common(name, rows, failures, 16)
    by = {w: sum(x.get('allowed', 0) for x in rows if x.get('who') == w) for w in ('actor', 'u1')}
    expect(name, 'each account gets exactly its own 10, whatever the other does', by == {'actor': 10, 'u1': 10}, json.dumps(by))

    # c4: sixteen sign-in attempts at one account at the same moment: counted before the password check, so exactly
    # the account limit (5 a minute) may go on to it.
    name = 'c4-sign-in-reservations'
    php('seed', name, 'password')
    rows, failures = concurrent(name, [['login-reserve', 'u1'] for _ in range(16)])
    record(name, rows, failures, {}, 16)
    common(name, rows, failures, 16)
    r = results(rows)
    expect(name, 'exactly five attempts reach the password check, eleven are refused', r.get('allowed', 0) == 5 and r.get('refused', 0) == 11, json.dumps(r))

    # d1: two administrator changes take the same two account rows in reverse order. MariaDB must pick a victim
    # (1213), whose whole change and audit row roll back; the other completes. On SQLite the second waits instead.
    name = 'd1-forced-deadlock'
    rows, st, before = admin_round(name, 'targets', 2, [['deadlock', 'actor', 't1', 't2'], ['deadlock', 'actor', 't2', 't1']], allowed=('error:deadlock',))
    r = results(rows)
    replaced = ['dashboard', 'reports.void', 'sales.index']
    expect(name, 'each account is either fully changed or untouched, never partly', all(st['permissions'][t] in (replaced, before['permissions'][t]) for t in ('t1', 't2')),
           json.dumps(st['permissions']))
    if SELFTEST:
        expect(name, 'self-test: the second change waited and both completed (SQLite has one writer)', r.get('done', 0) == 2, json.dumps(r))
    else:
        expect(name, 'one change completed and one was chosen as the deadlock victim and reported, not hung', r.get('done', 0) == 1 and r.get('error:deadlock', 0) == 1, json.dumps(r))

    # z1: audit completeness over the whole run, read from the table.
    name = 'z1-audit-completeness'
    a = php('audit')
    REPORT['rounds'].append({'round': name, 'workers': 0, 'results': {}, 'worker_failures': 0, 'ms_max': 0})
    expect(name, 'every audit row has an actor, an event and a time', a['incomplete'] == 0, str(a['incomplete']))
    expect(name, 'audit rows name synthetic accounts only', a['outside_synthetic'] == 0, str(a['outside_synthetic']))
    expect(name, 'no audit row holds password data', a['with_password_data'] == 0, str(a['with_password_data']))
    expect(name, 'the table holds exactly the audit rows the rounds found for their accounts', a['rows'] == AUDIT_SEEN['rows'], f'{a["rows"]} in the table, {AUDIT_SEEN["rows"]} found by rounds')

    # b1: the Audit History index benchmark (doc 31) on this server. Synthetic rows; indexes added and removed again.
    name = 'b1-audit-index-benchmark'
    n = int(os.environ.get('SCONC_BENCH_ROWS', '3000' if SELFTEST else '100000'))
    b = php('bench-audit', n)
    with open(os.path.join(OUT, 'audit-index-benchmark.json'), 'w', encoding='utf-8') as f:
        json.dump(b, f, indent=1)
    REPORT['rounds'].append({'round': name, 'workers': 0, 'results': {'rows_added': b['rows_added']}, 'worker_failures': 0, 'ms_max': 0})
    expect(name, 'every variant was measured', sorted(b['variants']) == sorted(['current', 'created_at', 'action+created_at', 'actor+created_at', 'target+created_at']))
    expect(name, 'the candidate indexes were removed again (the table keeps its own indexes)', b['indexes_restored'] is True, ', '.join(b['indexes']))
    expect(name, 'the synthetic rows were added', b['rows_added'] == n, str(b['rows_added']))
    # Phase 6E.3C run 2: the table's whole schema (indexes with columns, foreign keys) is as before; no orphan rows.
    expect(name, 'the schema after the benchmark is identical to before (indexes and foreign keys)', b.get('schema_identical') is True,
           json.dumps({'before': b.get('schema_before'), 'after': b.get('schema_after')})[:600])
    expect(name, 'every foreign key still holds (no audit row points at a missing account)', all(v == 0 for v in (b.get('orphan_rows_by_foreign_key') or {}).values())
           and bool(b.get('orphan_rows_by_foreign_key')) == (not SELFTEST or bool(b.get('orphan_rows_by_foreign_key'))), json.dumps(b.get('orphan_rows_by_foreign_key')))


LIMITER_REQUIRED = ['l1-exact-prepared-store', 'l2-independent-counters', 'l3-window-expiry', 'l4-cleanup-during-traffic',
                    'l5-reservations-released', 'l6-unavailable-store', 'l7-general-cache', 'l8-latency-and-growth']


def run_limiter():
    """Phase 6E.3C run 2: ExactRateLimiter on the prepared "limiter" store (prefix gfs-limiter:), in the harness's
    processes only, on the same preparation as the 27 rounds (run after them). Nothing in .env changes."""
    prep = {'SCONC_LIMITER': 'prepared'}
    st0 = php('lim-state', 'l8-latency-and-growth')

    # l1: simultaneous requests through AtomicThrottle on the prepared store: 24 processes x 10 at a limit of 60.
    name = 'l1-exact-prepared-store'
    rows, failures = concurrent(name, [['throttle', 10, 60] for _ in range(24)], prep)
    record(name, rows, failures, {}, 24)
    common(name, rows, failures, 24)
    allowed = sum(x.get('allowed', 0) for x in rows)
    expect(name, 'exactly 60 of 240 let through, 180 refused', allowed == 60 and sum(x.get('refused', 0) for x in rows) == 180, f'{allowed} allowed')

    # l2: one burst, separate counters: two staff members on one route, one of them on a second route, two client
    # addresses on a public route limit, and two accounts signing in from different addresses. Limit 10 (sign-in: 5).
    name = 'l2-independent-counters'
    php('seed', name, 'password')
    groups = {'staff actor, route A': [['staff-throttle', 5, 10, 'actor', 'sconc.route.a', '-'] for _ in range(4)],
              'staff u1, route A': [['staff-throttle', 5, 10, 'u1', 'sconc.route.a', '-'] for _ in range(4)],
              'staff actor, route B': [['staff-throttle', 5, 10, 'actor', 'sconc.route.b', '-'] for _ in range(4)],
              'address .41, public route': [['throttle', 5, 10, '-', 'sconc.public', '198.51.100.41'] for _ in range(4)],
              'address .42, public route': [['throttle', 5, 10, '-', 'sconc.public', '198.51.100.42'] for _ in range(4)],
              'sign-in account p': [['login-reserve', 'p'] for _ in range(8)],
              'sign-in account q': [['login-reserve', 'q'] for _ in range(8)]}
    calls, owner = [], []
    for g, cs in groups.items():
        calls += cs
        owner += [g] * len(cs)
    rows, failures = concurrent(name, calls, prep)
    record(name, rows, failures, {}, len(calls))
    common(name, rows, failures, len(calls))
    got = {}
    for r in rows:
        g = owner[r['index']]
        got[g] = got.get(g, 0) + (r.get('allowed', 0) if r['action'] != 'login-reserve' else (1 if r['result'] == 'allowed' else 0))
    want = {g: (5 if g.startswith('sign-in') else 10) for g in groups}
    expect(name, 'each counter lets exactly its own limit through, whatever the others do', got == want, json.dumps(got))

    # l3: 16 processes hit one counter every 20 ms for 7 s with a 2-second window: windows expire and new ones are
    # created while requests keep arriving. Exact means: in every window the counts are 1, 2, 3 ... once each, so a
    # count of v appears no more often than v - 1, and every window lets exactly the limit (10) through.
    name = 'l3-window-expiry'
    rows, failures = concurrent(name, [['window', 7, 10, 2] for _ in range(16)], prep)
    record(name, [{k: v for k, v in x.items() if k != 'values'} for x in rows], failures, {}, 16)
    common(name, rows, failures, 16)
    values = [v for x in rows for v in x.get('values', [])]
    freq = {}
    for v in values:
        freq[v] = freq.get(v, 0) + 1
    windows = freq.get(1, 0)
    top = max(values) if values else 0
    monotone = all(freq.get(v, 0) <= freq.get(v - 1, 0) for v in range(2, top + 1))
    allowed = sum(x.get('allowed', 0) for x in rows)
    expect(name, 'several windows expired and were created under load', windows >= 3, f'{windows} windows, {len(values)} requests')
    expect(name, 'no count lost or repeated across window changes (each count at most once per window)', monotone and freq.get(10, 0) >= windows - 1,
           json.dumps({k: freq[k] for k in sorted(freq)[:12]}))
    expect(name, 'every window let exactly the limit through', allowed == sum(min(freq.get(v, 0), windows) for v in range(1, 11)) and freq.get(10, 0) >= windows - 1,
           f'{allowed} allowed in {windows} windows')

    # l4: the hourly clean-up, run again and again during traffic: 8 processes count on a live counter while one
    # process prunes; 300 expired counters and 40 general cache rows (20 of them expired) were seeded beforehand.
    name = 'l4-cleanup-during-traffic'
    php('lim-seed', 300)
    rows, failures = concurrent(name, [['limiter', 100] for _ in range(8)] + [['prune-loop', 4]], prep)
    st = php('lim-state', name, f'key:sconc:{name}')
    record(name, [{k: v for k, v in x.items() if k != 'values'} for x in rows], failures, st, 9)
    common(name, rows, failures, 9)
    values = [v for x in rows for v in x.get('values', [])]
    pr = next((x for x in rows if x['action'] == 'prune-loop'), {})
    expect(name, 'the live counter lost nothing while the clean-up ran (800 of 800, each count once)', len(values) == 800 and len(set(values)) == 800
           and st['counts'].get(f'key:sconc:{name}') == 800, f"{len(set(values))} distinct, counter {st['counts'].get(f'key:sconc:{name}')}")
    expect(name, 'the clean-up ran during the traffic and removed the 300 expired counters with their timers', pr.get('runs', 0) >= 5
           and st['rows']['seeded_expired_left'] == 0 and pr.get('removed', 0) >= 600, json.dumps({k: pr.get(k) for k in ('runs', 'removed', 'prune_ms_median')}))
    expect(name, 'cache rows outside the limiter prefix were never touched (live and expired)', st['rows']['general_live'] == 20 and st['rows']['general_expired'] == 20,
           json.dumps(st['rows']))

    # l5: 16 sign-in attempts from one address at once: 8 succeed and give their attempt back, 8 fail at one account.
    name = 'l5-reservations-released'
    calls = [['login-cycle', f'ok{i}', 'success', '203.0.113.55'] for i in range(8)] + [['login-cycle', 'bad', 'failure', '203.0.113.55'] for _ in range(8)]
    rows, failures = concurrent(name, calls, prep)
    st = php('lim-state', name, 'login:bad:203.0.113.55', *[f'login:ok{i}:203.0.113.55' for i in range(8)])
    record(name, rows, failures, st, 16)
    common(name, rows, failures, 16)
    res = results(rows)
    c = st['counts']
    # the address bucket (verified address) or the shared-source bucket, whichever LoginThrottle uses for this address
    ip_key = next((k for k in c if k.startswith('login:bad:203.0.113.55:') and not k.endswith(':account')), None)
    expect(name, 'the 8 successful sign-ins were released, the failing account got exactly 5 checks', res.get('released', 0) == 8 and res.get('allowed', 0) == 5 and res.get('refused', 0) == 3, json.dumps(res))
    expect(name, 'the address keeps exactly the 8 failures; every successful account is back to 0', ip_key is not None and c.get(ip_key) == 8
           and all(v == 0 for k, v in c.items() if k.startswith('login:ok') and k.endswith(':account')), json.dumps(c)[:500])

    # l6: the limiter database cannot be reached: every limited request and sign-in must be refused, never let
    # through; the same sign-in on the working store succeeds (control).
    name = 'l6-unavailable-store'
    php('seed', name, 'password')
    rows_ok, f1 = concurrent(name, [['signin', 'u1', 'sconc-pass-0']], prep)
    rows_bad, f2 = concurrent(name, [['signin', 'u1', 'sconc-pass-0'], ['login-reserve', 'u1'], ['throttle', 3, 10]], {'SCONC_LIMITER': 'unavailable'})
    record(name, rows_ok + rows_bad, f1 + f2, {}, 4)
    expect(name, 'the round had workers (an empty round never passes)', True, '4')
    expect(name, 'every worker returned exactly one row', not f1 and not f2 and len(rows_ok) == 1 and len(rows_bad) == 3, f'{len(rows_ok) + len(rows_bad)}/4')
    ok = rows_ok[0] if rows_ok else {}
    expect(name, 'control: with the store working the right password signs in', ok.get('result') == 'signed_in' and ok.get('status') == 302, json.dumps(ok))
    by = {r['action']: r for r in rows_bad}
    s_in = by.get('signin', {})
    expect(name, 'store unreachable: the right password does not sign in (500, no session)', s_in.get('result') == 'not_signed_in' and (s_in.get('status') or 0) >= 500, json.dumps(s_in))
    expect(name, 'store unreachable: the sign-in reservation fails with a database error instead of allowing', by.get('login-reserve', {}).get('result', '').startswith('error:db_'), json.dumps(by.get('login-reserve')))
    expect(name, 'store unreachable: no route request is let through', by.get('throttle', {}).get('allowed') == 0 and by.get('throttle', {}).get('result', '').startswith('error:'), json.dumps(by.get('throttle')))

    # l7: general caching: after all the limiter traffic and clean-ups, cache rows outside the prefix are intact and the
    # limiter wrote nothing outside its prefix (every new row since the start is a limiter row or a seeded row).
    name = 'l7-general-cache'
    st = php('lim-state', name)
    REPORT['rounds'].append({'round': name, 'workers': 0, 'results': {}, 'worker_failures': 0, 'ms_max': 0})
    grown = st['rows']['all'] - st0['rows']['all']
    expect(name, 'general cache rows unchanged (20 live, 20 expired, as seeded)', st['rows']['general_live'] == 20 and st['rows']['general_expired'] == 20, json.dumps(st['rows']))
    expect(name, 'the limiter wrote nothing outside its prefix (other cache rows unchanged)', st['rows']['other'] == st0['rows']['other'],
           f"other rows {st0['rows']['other']} -> {st['rows']['other']}; all {st0['rows']['all']} -> {st['rows']['all']} ({grown:+})")

    # l8: latency and contention on one counter (1, 4, 8, 16 processes x 100 hits), and on separate counters; growth.
    name = 'l8-latency-and-growth'
    lat = {}
    for n in (1, 4, 8, 16):
        rows, failures = concurrent(f'{name}-{n}', [['limiter', 100] for _ in range(n)], prep)
        values = [v for x in rows for v in x.get('values', [])]
        ms = [x['ms'] for x in rows]
        lat[f'{n} on one counter'] = {'workers_ok': len(rows), 'failures': len(failures), 'exact': len(values) == 100 * n and len(set(values)) == 100 * n,
                                      'ms_per_hit_mean': round(sum(ms) / len(ms) / 100, 2) if ms else None, 'ms_per_hit_max': round(max(ms) / 100, 2) if ms else None,
                                      'hits_per_second': round(100 * n / (max(ms) / 1000), 0) if ms else None}
    st = php('lim-state', name)
    REPORT['rounds'].append({'round': name, 'workers': 29, 'results': {}, 'worker_failures': sum(v['failures'] for v in lat.values()), 'ms_max': 0})
    REPORT['limiter_latency'] = lat
    REPORT['cache_growth'] = {'before': st0, 'after': st}
    expect(name, 'every contention level counted exactly, with no worker failure', all(v['exact'] and v['failures'] == 0 for v in lat.values()), json.dumps(lat))
    expect(name, 'two rows per counter (the counter and its timer)', st['rows']['limiter'] % 2 == 0, str(st['rows']['limiter']))


def write_report():
    if not OUT:
        return
    REPORT['finished_at'] = time.strftime('%Y-%m-%d %H:%M:%S')
    ran = [r['round'] for r in REPORT['rounds']]
    need = REQUIRED if REPORT.get('command') == 'all' else LIMITER_REQUIRED if REPORT.get('command') == 'limiter' else []
    REPORT['missing_rounds'] = [r for r in need if r not in ran]
    REPORT['failed_expectations'] = sum(1 for e in REPORT['expectations'] if not e['ok'])
    # Phase 6E.3B: a required round that ran without a single expectation does not count as passed.
    checked = {e['round'] for e in REPORT['expectations']}
    REPORT['rounds_without_expectations'] = [r for r in ran if r not in checked]
    if REPORT['rounds_without_expectations']:
        REPORT['failed_expectations'] += len(REPORT['rounds_without_expectations'])
    REPORT['result'] = 'PASS' if REPORT.get('command') in ('all', 'failclosed', 'limiter') and not REPORT['missing_rounds'] and REPORT['failed_expectations'] == 0 and 'stopped' not in REPORT else 'FAIL'
    with open(os.path.join(OUT, f'report-{REPORT.get("command", "run")}.json'), 'w', encoding='utf-8') as f:
        json.dump(REPORT, f, indent=1)


def failclosed():
    """Self-test of the harness: each sabotage must be caught (the round must not pass)."""
    php('prepare')
    for s in ('silent', 'crash', 'wrong', 'hang', 'partial', 'double'):
        name = f'fc-{s}'
        php('seed', name, 'targets', 2)
        extra = {'SCONC_SABOTAGE': s}
        global TIMEOUT
        saved, TIMEOUT = TIMEOUT, (8 if s == 'hang' else TIMEOUT)
        rows, failures = concurrent(name, [['replace', 'actor', 't1'], ['replace', 'actor', 't2']], extra, delay=2.0)
        TIMEOUT = saved
        caught = bool(failures) or len(rows) != 2
        expect(name, f'sabotage "{s}" is detected (the round fails)', caught, f'{len(rows)} rows, failures {failures}')
    # Phase 6E.3B: an empty round (no workers started) must fail, not pass with nothing checked.
    probe = []
    saved_expect = REPORT['expectations']
    REPORT['expectations'] = probe
    common('fc-empty', [], [], 0)
    REPORT['expectations'] = saved_expect
    expect('fc-empty', 'an empty round is detected (the round fails)', any(not e['ok'] for e in probe), json.dumps(probe))


def main():
    if not OUT or not os.path.isdir(OUT):
        print('SCONC_OUT must name an existing folder under storage/app/portal-quality-audit/phase6e3a/')
        sys.exit(2)
    if SELFTEST and os.path.exists(os.path.join(OUT, 'selftest.sqlite')) and (len(sys.argv) < 2 or sys.argv[1] == 'all'):
        print('SCONC_OUT already holds a self-test database: use a new folder')
        sys.exit(2)
    cmd = sys.argv[1] if len(sys.argv) > 1 else 'check'
    REPORT['command'] = cmd
    if cmd == 'check':
        print(json.dumps(php('check')))
        return
    if not SELFTEST and cmd not in ('all', 'limiter'):
        print('failclosed runs in the self-test only')
        sys.exit(2)
    if cmd == 'all':
        run_all()
    elif cmd == 'failclosed':
        failclosed()
    elif cmd == 'limiter':
        run_limiter()
    write_report()
    print(f'RESULT {REPORT["result"]}: {REPORT["failed_expectations"]} failed expectations, missing rounds {REPORT["missing_rounds"]}')
    sys.exit(0 if REPORT['result'] == 'PASS' else 1)


if __name__ == '__main__':
    main()
