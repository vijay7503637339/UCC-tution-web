# Commercial API integration

This change adds the tenant-scoped application settings and owner registration endpoints used by the Flutter commercial branch.

## Flutter API configuration

Build/run the commercial Flutter client with:

```sh
flutter run --dart-define=UCC_API_BASE_URL=https://your-domain.example/path/
```

The base URL must point to the PHP application directory (the API client appends `api/v1/...`). `UCC_API_BASE_URL` is required at runtime; if omitted or invalid, the commercial Flutter app fails fast rather than selecting a Firebase repository. Firebase is not a runtime fallback for the `commercialize-ucc` branch.

## Authentication

- `POST /api/v1/auth/login` accepts `email` and `password`, and returns the bearer token session envelope.
- `POST /api/v1/auth/register` accepts `owner_name`, `tuition_centre_name`, `mobile_number`, `email` and `password`; it creates the owner account, tuition centre, owner membership and a 30-day Pilot trial in one database transaction, then returns a bearer token session. Successful registration signs the owner in immediately so Flutter routes to the dashboard.
- `GET /api/v1/auth/me` validates a restored bearer token.
- `POST /api/v1/auth/logout` revokes the current bearer token.
- `GET /api/v1/auth/tenants` lists the authenticated user's active tuition-centre memberships.
- `POST /api/v1/auth/switch-tenant` issues a token for another centre to which the user belongs and revokes the previous token.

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


## Server-side Dashboard, Analytics and Reports

All three endpoints require a valid tenant bearer token. Every active member of the selected tuition centre has the same application-module access:

- `GET /api/v1/dashboard?month=YYYY-MM` — selected fee-month expected, collected, pending, overdue, paid/partial/unpaid counts; current-day receiving; selected-month daily receiving; current calendar week and current calendar month receipt totals; expenses, net and enquiry count.
- `GET /api/v1/analytics?month=YYYY-MM` — tenant-scoped family/student/class totals, batch and teacher counts, expected/collected fees, and class-wise attendance totals (present/absent/leave).
- `GET /api/v1/reports/fees?month=YYYY-MM` — fee-report aggregate using the same server-side dashboard calculation.

Dashboard response additions:

- `active_students`, `new_admissions`, `student_families`
- `today_transactions`
- `week_receiving`, `week_transactions`, `week_daily_receiving`
- `calendar_month_receiving`, `calendar_month_transactions`
- `daily_receiving` for the selected fee month

The selected `month` controls the fee expectation/collection report. The week and calendar-month receiving totals always describe the current calendar week and month and are calculated from the actual receipt date in Asia/Kolkata. All queries are restricted by the authenticated tenant; Flutter may still load individual records for drill-down lists, but headline financial totals come from PHP.

## Billing API contract

- `GET /api/v1/tenant/plans` returns configured plan prices, limits and feature flags.
- `GET /api/v1/tenant/billing/status` returns the current plan/status, `subscription_locked` and `access_locked`. The provider's subscription ID is never exposed to Flutter.
- `POST /api/v1/tenant/billing/subscriptions` creates a Razorpay subscription for `plan_code` and `interval` (`monthly` or `annual`) and returns the native Checkout options.
- `POST /api/v1/tenant/billing/verify` accepts `razorpay_subscription_id`, `razorpay_payment_id` and `razorpay_signature`. PHP validates the HMAC signature and fetches the authoritative Razorpay subscription status before activating the paid plan.
- `POST /api/v1/webhooks/razorpay` receives signed provider lifecycle events.

Any authenticated member of the selected tuition centre can access Billing endpoints. Subscription status and checkout verification rules remain enforced independently of member roles. A `created` pending checkout can be resumed with the same plan/interval and existing Razorpay subscription ID.

The currently seeded annual prices remain unconfigured (null) until the plan/pricing policy is approved. The mobile Checkout screen disables an interval when the API reports no positive price. Razorpay Checkout is native Android/iOS; a Flutter web build remains view-only.

## Subscription entitlement enforcement

The PHP API blocks business-resource saves/deletes and tenant app-setting writes when the current tenant subscription is expired, suspended or outside the permitted trial/paid/grace period. Existing reads and billing/renewal endpoints remain available. The billing status response's `access_locked` flag lets the Flutter client switch to a read-only explanation; PHP remains authoritative.

## Tenant team and invitation flow

The commercial Flutter Team screen lists members and pending invitations using `GET /api/v1/tenant/members` and `GET /api/v1/tenant/invitations`. Any authenticated member can create and revoke pending invitations. Invitation role values are retained only as display metadata; they do not limit application access. New invitees can use the login page's invitation form; the client calls `POST /api/v1/auth/invitations/accept`, then obtains a bearer session scoped to the invited tenant.

The API also supports an existing signed-in account accepting an invitation through `POST /api/v1/tenant/invitations/accept`; a dedicated client UI for that existing-account flow, and tenant-owner edit/remove controls for active memberships, are not included yet. The Platform Super Admin membership controls remain separate.



## Simplified tenant member access

Fine-grained role permissions have been removed from the application API. Once a user has a valid bearer token and an active membership in a tuition centre, the user can read and create/update/delete all tuition application resources, including students, fees, fee adjustments, attendance, enquiries, expenses, reminders, analytics and reports.

The API still authenticates every protected request and scopes all business queries to the authenticated tenant. One tenant's members cannot read or modify another tenant's records unless they also have an active membership in that tenant.

The legacy membership `role` and `permissions` columns remain in the database for compatibility with existing accounts and Team screens. Roles are informational only; the API returns an effective `permissions: ["*"]` value to older Flutter clients so they show all application modules. No database migration is required for this change.

Subscription entitlement checks remain separate from user permissions. When a tenant's subscription is expired or suspended, existing billing rules may still make write operations read-only until the subscription is renewed.
