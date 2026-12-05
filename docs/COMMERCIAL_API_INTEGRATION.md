# Commercial API integration

This change adds the tenant-scoped application settings and owner registration endpoints used by the Flutter commercial branch.

## Flutter API configuration

Build/run the commercial Flutter client with:

```sh
flutter run --dart-define=UCC_API_BASE_URL=https://your-domain.example/path/
```

The base URL must point to the PHP application directory (the API client appends `api/v1/...`). When the define is omitted, the app keeps its legacy Firebase repositories for local/backward-compatible runs.

## Authentication

- `POST /api/v1/auth/login` accepts `email` and `password`, and returns the bearer token session envelope.
- `POST /api/v1/auth/register` creates a tenant owner and a 14-day Pilot trial, then returns a bearer token session.
- `GET /api/v1/auth/me` validates a restored bearer token.
- `POST /api/v1/auth/logout` revokes the current bearer token.

Registration uses the email prefix as the initial user and tuition-centre display name because the existing login screen collects only email and password. The centre name can be updated later through the tenant API.

## Existing application data endpoints

The Flutter API repository uses the existing tenant-scoped resources:

- `/api/v1/students`, `batches`, `teachers`
- `/api/v1/fees`, `fee-adjustments`, `expenses`, `action-logs`, `enquiries`
- `/api/v1/attendance`

The Flutter widget tree and visible screen layouts are not changed. A REST-backed repository replaces Firestore for these domains when `UCC_API_BASE_URL` is provided. The repository refreshes the REST snapshots after writes and periodically so screens that previously relied on Firestore streams continue to receive updated state.

## Tenant application settings

- `GET /api/v1/tenant/app-settings/reminders`
- `PUT /api/v1/tenant/app-settings/reminders`
- `GET /api/v1/tenant/app-settings/expenseCategories`
- `PUT /api/v1/tenant/app-settings/expenseCategories`

Both keys are stored in the existing `tenant_settings` table and isolated by the authenticated tenant. No additional table migration is required beyond the already-created commercial multi-tenancy migration.

## Deployment note

Apply the existing commercial migrations to the target MySQL database before enabling the API build. Do not configure production Razorpay keys until Test Mode checkout and webhook verification have been exercised.
