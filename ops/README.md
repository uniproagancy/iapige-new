# Facebook feed freshness guard (separate hosting task)
The ordinary Laravel scheduler launched the hourly Facebook job in the background but the process stopped without producing a new complete XML at 19:02 Tbilisi. Same PHP binary foreground generation succeeded 19:14:11 in 43 seconds. The hosting account's **additive** independent cron guard was explicitly approved and enabled at 19:31: every ten minutes at minutes 5,15,25,35,45,55; it only generates if the complete feed is missing or at least 55 minutes old, and the primary generator is not active. Existing cron jobs were not modified. Automatic guard execution itself remains to be observed; do not promise every hourly run completed based on successful foreground test.

`feed-guard.sh` is a portable example of the tested server-side logic with configurable application and private directory arguments. It should stay outside public webroot; choose actual private writable paths. Do not commit private hosting paths or secrets, and do not install a second guard if the existing one is active. The script only touches feed generation, checks actual XML mtime and new output, writes technical logs, uses flock, foreground timeout, and skips healthy files.

Example (adjust paths with operational owner; cron minute list is 5,15,25,35,45,55):
```cron
5,15,25,35,45,55 * * * * /bin/bash /PRIVATE/feed-guard.sh /APP/ROOT /PRIVATE
```
Verify with a controlled staging run and the next automatic scheduled source generation. Check resulting source mtime and success log, not just a successful Meta ingestion. Do not replace the existing schedule or run additional production jobs unapproved. `--force` is manual controlled testing only. Monitor stale source >90 minutes, repeated failure and actual catalog ingestion. No external alert email was enabled in this change.

The independent public HTTP Last-Modified monitor was also verified against actual source mtime. This establishes the monitor can see freshness; future automatic runs still need observation.
