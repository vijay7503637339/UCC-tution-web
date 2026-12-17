# API performance and diagnostics

## Slow request / SQL profiling

Profiling is disabled by default. Temporarily add these settings to the PHP backend `.env`:

```dotenv
APP_PROFILE=true
SLOW_QUERY_THRESHOLD_MS=200
SLOW_REQUEST_THRESHOLD_MS=500
```

The PHP error log records:
- `[UCC_API_PROFILE]`: method, route, HTTP status, total request duration and peak memory for slow API requests.
- `[UCC_SQL]`: normalized prepared SQL and execution duration for slow statements. Bound values, authorization headers and request bodies are never logged.

For the slow Teacher Add operation, reproduce one Teacher add and search the PHP error log for `POST /api/v1/teachers`. Its SQL entries show whether tenant validation, ID allocation or the insert is slow. Disable profiling with `APP_PROFILE=false` after a short sample.

## Fee collection

The Flutter client uses `POST /api/v1/fees/collect` to create a payment and `PUT /api/v1/fees/{id}/collect` to edit one. The fee row, affected students' `last_payment_date` values and the `Fee` activity log commit in one InnoDB transaction.

## Database migration

Back up production, then run `database/migrations/20261217_001_api_performance.sql`. It creates the tenant dashboard cache and adds tenant/date indexes. The migration is additive and idempotent; fresh installs include the same objects in `database/schema.sql`.

## Query and cache changes

- Dashboard aggregates are cached per tenant, month and filters for 30 seconds.
- Tuition writes invalidate the current tenant's dashboard cache.
- Student lists and dashboard aggregates bulk-load child profiles instead of issuing one child query per family.
- Today, week and calendar-month receipt totals reuse one bounded current-window payment query.
- Cache read/write failures fall back to the live dashboard query while the database migration is being rolled out.
