#!/bin/sh
# Tests docker/php/scheduler.sh with a stub `php` (Phase 2.3). Runs NO Laravel task.
# Usage: sh tests/Integration/scheduler-loop-test.sh [seconds=200]
# Works in the gfs_scheduler image (Debian dash) and in any POSIX sh with date/sleep.
#
# The stub's first run takes 65 s (longer than a minute), later runs take 1 s. Expected:
#   - never two runs at the same time;
#   - every wall-clock minute after the first is covered by exactly one run start;
#   - after the overrun, the next run starts at once (same second it ended);
#   - SIGTERM stops the loop within 2 s with exit code 0.
set -u
DURATION=${1:-200}
SCRIPT=$(cd "$(dirname "$0")/../.." && pwd)/docker/php/scheduler.sh
WORK=$(mktemp -d)
mkdir -p "$WORK/bin"
cat > "$WORK/bin/php" <<'STUB'
#!/bin/sh
d=$(dirname "$0")/..
n=$(cat "$d/count" 2>/dev/null || echo 0); n=$((n+1)); echo $n > "$d/count"
echo "start $(date +%s) $(date +%Y%m%d%H%M) $n" >> "$d/log"
if [ "$n" -eq 1 ]; then sleep 65; else sleep 1; fi
echo "end $(date +%s) $(date +%Y%m%d%H%M) $n" >> "$d/log"
STUB
chmod +x "$WORK/bin/php"

PATH="$WORK/bin:$PATH" sh "$SCRIPT" > "$WORK/out" 2>&1 &
pid=$!
sleep "$DURATION"
t0=$(date +%s); kill -TERM "$pid"; wait "$pid"; rc=$?; t1=$(date +%s)

fail=0
check() { if [ "$2" = ok ]; then echo "PASS $1"; else echo "FAIL $1 ($2)"; fail=1; fi; }

# overlap: every start after the first must come at or after the previous end
prev_end=0; overlap=ok
while read -r kind ts minute n; do
  if [ "$kind" = start ] && [ "$ts" -lt "$prev_end" ]; then overlap="run $n started before run $((n-1)) ended"; fi
  if [ "$kind" = end ]; then prev_end=$ts; fi
done < "$WORK/log"
check "no overlapping schedule:run" "$overlap"

# one start per minute, no duplicate minute
dups=$(awk '$1=="start"{print $3}' "$WORK/log" | sort | uniq -d | wc -l)
[ "$dups" -eq 0 ] && check "at most one run per minute" ok || check "at most one run per minute" "$dups duplicate minute(s)"

# Every minute between the first and the last start is covered: a run STARTED in it, or a
# run was still IN PROGRESS during it (an overrun; Laravel never catches those minutes up).
first=$(awk '$1=="start"{print $2; exit}' "$WORK/log"); last=$(awk '$1=="start"{t=$2} END{print t}' "$WORK/log")
missing=0; t=$(( (first / 60 + 1) * 60 ))
while [ "$t" -le "$last" ]; do
  covered=$(awk -v a="$t" -v b=$((t + 60)) '
    $1=="start"{s[$4]=$2} $1=="end"{e[$4]=$2}
    END{for (n in s){ if ((s[n] >= a && s[n] < b) || (s[n] < a && (e[n] == "" || e[n] >= a))) { print 1; exit } } print 0 }' "$WORK/log")
  [ "$covered" = 1 ] || missing=$((missing+1))
  t=$((t + 60))
done
[ "$missing" -eq 0 ] && check "no minute left without a run (overruns excepted)" ok || check "no minute left without a run" "$missing minute(s) without a run"

# immediate run after the overrun
e1=$(awk '$1=="end" && $4==1{print $2}' "$WORK/log"); s2=$(awk '$1=="start" && $4==2{print $2}' "$WORK/log")
if [ -n "$e1" ] && [ -n "$s2" ] && [ $((s2 - e1)) -le 2 ]; then check "next run starts right after an overrun" ok
else check "next run starts right after an overrun" "end1=$e1 start2=$s2"; fi

[ "$rc" -eq 0 ] && [ $((t1 - t0)) -le 2 ] && check "SIGTERM stops the loop promptly" ok || check "SIGTERM stops the loop promptly" "rc=$rc after $((t1-t0)) s"

echo "--- log"; cat "$WORK/log"
rm -rf "$WORK"
exit $fail
