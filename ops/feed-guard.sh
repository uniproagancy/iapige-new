#!/bin/bash
# Portable ops template; install only after adapting paths and checking existing cron.
set -u
umask 077
ROOT="${1:?Laravel application root required}"
PRIVATE="${2:?existing private directory required}"
PHP_BIN="${PHP_BIN:-/usr/local/php84/bin/php}"
FEED="$ROOT/storage/app/private/feeds/facebook.xml"
LOG="$PRIVATE/a-feed-guard.log"
[ -f "$ROOT/artisan" ] && [ -d "$PRIVATE" ] || exit 2
exec 9>"$PRIVATE/feed-guard.lock"
flock -n 9 || exit 0
before=$(stat -c %Y "$FEED" 2>/dev/null || echo 0)
now=$(date +%s)
age=$((now-before))
if [ "${3:-}" != "--force" ] && [ "$age" -lt 3300 ] && [ -s "$FEED" ]; then exit 0; fi
if pgrep -f '^(/usr/local/php84/bin/php|php) artisan feed:generate --facebook$' >/dev/null 2>&1; then
  printf '%s primary generator active; skip\n' "$(date -Is)" >> "$LOG"; exit 0
fi
printf '%s START age=%ss\n' "$(date -Is)" "$age" >> "$LOG"
cd "$ROOT" || exit 1
timeout 300s nice -n 10 "$PHP_BIN" artisan feed:generate --facebook >> "$LOG" 2>&1
code=$?
after=$(stat -c %Y "$FEED" 2>/dev/null || echo 0)
size=$(stat -c %s "$FEED" 2>/dev/null || echo 0)
if [ "$code" -eq 0 ] && [ "$after" -gt "$before" ] && [ "$size" -gt 0 ]; then
  printf '%s SUCCESS mtime=%s bytes=%s\n' "$(date -Is)" "$after" "$size" >> "$LOG"; exit 0
fi
printf '%s FAILURE exit=%s prior=%s current=%s bytes=%s\n' "$(date -Is)" "$code" "$before" "$after" "$size" >> "$LOG"
exit 1
