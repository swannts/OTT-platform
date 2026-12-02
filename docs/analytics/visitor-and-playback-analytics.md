# Visitor and playback analytics

The customer website records anonymous analytics only after the visitor accepts
the analytics preference. The preference is stored in `localStorage` as
`noor_analytics_consent`; it can be changed later from the footer's Analytics
preferences control. Declining stops future collection. Previously collected
aggregate events are not changed by that choice.

The collector posts to `POST /api/v3/analytics/events`. It accepts a fixed event
catalog and uses generated UUIDs for idempotency. Records contain a random,
tab-scoped visitor ID, an allowlisted event name, a path without query strings,
optional catalog identifiers, and optional playback progress. The analytics
event table does not store account IDs, IP addresses, full user agents, or
referrers. API throttling still applies to collection requests.

Supported events are `page_view`, `content_view`, `playback_started`,
`playback_progress`, `playback_completed`, `registration_completed`, and
`subscription_completed`. Playback milestones are recorded at 25%, 50%, and
75%; `playback_completed` means the playback session reached 90% of the media.
Progress events include the server-issued playback session UUID so sessions,
not individual milestone pings, can be counted.

Visitor reports count tab-scoped anonymous sessions. Opening another tab may
count as another visitor session. The funnel reports distinct sessions at each
stage in the selected period; it does not claim that every stage belongs to the
same ordered cohort. Anonymous analytics intentionally does not infer a
visitor's location. Existing country analytics use registered-account country
data, with small groups suppressed.

Real-time playback counts use unended playback sessions with a heartbeat in the
last two minutes. Active visitor sessions use consented page activity in the
last five minutes. The admin refreshes these counts every 30 seconds and shows
the measurement timestamp. The initial alert thresholds are 5 startup failures,
30 rebuffer events, or average startup time above 8 seconds with at least 3
samples, all measured across a rolling five-minute window.

To enable the new charts in an environment, deploy the compatible application
code and apply the additive migration with the environment's normal Laravel
migration process. Historical visitor and progress data cannot be backfilled;
those charts accumulate from the time tracking is enabled. No migration or
database command is run automatically by the web or admin applications.
No automatic event-retention purge is configured yet; set a retention period
before enabling long-running production collection.
