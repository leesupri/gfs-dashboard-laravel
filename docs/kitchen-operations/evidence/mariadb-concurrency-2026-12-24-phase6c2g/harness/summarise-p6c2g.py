"""Phase 6C.2G: sanitised summary of a concurrency run (no credentials, no hostnames, no staff names).

    python summarise-p6c2g.py <out-dir> <summary.json>

Reads report.json and the per-round result files the run wrote; prints a table and writes the summary JSON:
rounds and calls, results per round, deadlocks and lock timeouts, median / P95 / maximum execution time (overall, builder
calls, all timed calls), the server's lock counters, and the audit counters.
"""
import json
import os
import sys


def pct(xs, q):
    xs = sorted(xs)
    return xs[min(len(xs) - 1, int(round(q * (len(xs) - 1))))] if xs else None


def rows_of(path):
    with open(path, encoding='utf-8') as f:
        d = json.load(f)
    if isinstance(d, dict):   # the termination round stores a dict
        return d.get('second_builder', [])
    return d


def main(out, dst):
    with open(os.path.join(out, 'report.json'), encoding='utf-8') as f:
        rep = json.load(f)
    timed, builder, per_round = [], [], []
    for r in rep['rounds']:
        path = os.path.join(out, r['round'] + '.json')
        ms = []
        if os.path.isfile(path):
            for x in rows_of(path):
                if isinstance(x.get('ms'), (int, float)) and not str(x.get('result', '')).startswith('error:worker_'):
                    ms.append(float(x['ms']))
                    if x.get('action') in ('wbsync', 'wbcollector', 'wbreuse') and str(x.get('result')) in ('synced', 'collected'):
                        builder.append(float(x['ms']))
        timed += ms
        per_round.append({'round': r['round'], 'calls': r.get('calls'), 'results': r.get('results'), 'deadlocks': r.get('deadlocks', 0),
                          'lock_timeouts': r.get('lock_timeouts', 0), 'db_errors': r.get('db_errors', 0), 'worker_failures': r.get('worker_failures', 0),
                          'median_ms': pct(ms, 0.5), 'p95_ms': pct(ms, 0.95), 'max_ms': max(ms) if ms else r.get('max_ms')})
    audit = rep.get('audit') or {}
    zero = {k: v for k, v in audit.items() if isinstance(v, int)}
    s = {'mode': rep.get('mode'), 'result': rep.get('result'), 'started_at': rep.get('started_at'), 'finished_at': rep.get('finished_at'),
         'rounds': len(rep['rounds']), 'calls': sum(r.get('calls') or 0 for r in rep['rounds']),
         'timed_results': len(timed), 'expectations': len(rep['expectations']), 'expectations_failed': rep.get('expectations_failed'),
         'totals': rep.get('totals'), 'server_status_delta': rep.get('server_status_delta'), 'builder_phase_status_delta': rep.get('wb_server_status_delta'),
         'all_timed_ms': {'median': pct(timed, 0.5), 'p95': pct(timed, 0.95), 'max': max(timed) if timed else None},
         'builder_calls_ms': {'n': len(builder), 'median': pct(builder, 0.5), 'p95': pct(builder, 0.95), 'max': max(builder) if builder else None},
         'audit_counters': zero, 'work_item_lost_updates': audit.get('work_item_lost_updates'), 'work_items_checked_for_lost_updates': audit.get('work_items_checked'),
         'existing_data': rep.get('existing_data'), 'wb_termination': rep.get('wb_termination'), 'wb_a7_modes': rep.get('wb_a7_modes'),
         'wb_connection_reuse': rep.get('wb_connection_reuse'), 'wb_lock_probes': len(rep.get('wb_lock_probes') or []),
         'wb_lock_probes_clean': all(p.get('result') == 'no_leaked_locks' for p in rep.get('wb_lock_probes') or []),
         'per_round': per_round}
    with open(dst, 'w', encoding='utf-8', newline='\n') as f:
        json.dump(s, f, indent=1)
    print(f"{s['result']}: {s['rounds']} rounds, {s['calls']} calls, {s['timed_results']} timed results, {s['expectations']} expectations, failed {s['expectations_failed']}")
    print('all timed ms', s['all_timed_ms'], '| builder calls ms', s['builder_calls_ms'])
    print('totals', s['totals'], '| status delta', s['server_status_delta'])
    for r in per_round:
        print(f"  {r['round']:<58} calls {r['calls']:>3}  dl {r['deadlocks']}  lt {r['lock_timeouts']}  err {r['db_errors']}  med {r['median_ms']}  p95 {r['p95_ms']}  max {r['max_ms']}")


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
