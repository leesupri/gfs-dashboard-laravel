#!/bin/sh
# Laravel scheduler loop for the gfs_scheduler container (Phase 2.2).
#
#  - Exactly ONE `php artisan schedule:run` at a time: the loop waits for each run to finish,
#    so the scheduler can never pile up processes. Tasks marked withoutOverlapping() stay
#    single on top of that (their mutex lives in the app database).
#  - Aligned to the start of each minute (Asia/Jakarta is applied by Laravel, not here). The old
#    "run; sleep 60" loop drifted by the run time and now and then skipped a whole minute.
#  - If a run takes longer than a minute, the current minute is run as soon as it ends; the
#    minutes in between are not caught up (Laravel never catches up missed minutes).
#  - Stops promptly on `docker compose stop` (SIGTERM).
set -u

trap 'echo "scheduler: stop requested"; exit 0' TERM INT

last=""
while true; do
  now=$(date +%Y%m%d%H%M)
  if [ "$now" != "$last" ]; then
    last=$now
    php artisan schedule:run --verbose --no-interaction
    continue
  fi
  s=$(date +%S)
  s=${s#0}
  sleep $((60 - s)) &
  wait $!
done
