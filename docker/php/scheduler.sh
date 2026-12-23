#!/bin/sh
# Stands in for cron in the optional "scheduler" service: tracking sync every 10 minutes, orders on
# hold every 15 and the low stock report once a day from 07:00 UTC. A job that fails does not stop
# the loop. The output goes to the container log.

trap 'exit 0' TERM INT

minute=0
reported=''
while true; do
    if [ $((minute % 10)) -eq 0 ]; then
        php bin/sync-tracking.php
    fi
    if [ $((minute % 15)) -eq 0 ]; then
        php bin/retry-on-hold.php
    fi
    today=$(date -u +%F)
    if [ "$reported" != "$today" ] && [ "$(date -u +%H)" -ge 7 ]; then
        # A report that failed is tried again on the next minute.
        if php bin/low-stock-report.php; then
            reported=$today
        fi
    fi

    # 30 is the shortest cycle that holds both intervals.
    minute=$(((minute + 1) % 30))
    # In the background, so a stop signal is handled at once.
    sleep 60 &
    wait $!
done
