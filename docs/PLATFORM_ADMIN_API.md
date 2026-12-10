# UCC Platform Super Admin API

The Platform Super Admin API is intentionally separate from tenant-owner authentication. It manages all tuition centres in the shared UCC database and never relies on a tenant membership token.

## Database rollout

1. Take a full MySQL backup.
2. Confirm the commercial tenant foundation and Razorpay billing migrations are already applied:
   - \`20261205_001_commercial_multitenancy.sql\`
   - \`20261205_002_commercial_phase4.sql\`
   - \`20261205_003_razorpay_subscriptions.sql\`
3. Apply \`database/migrations/20261210_004_platform_admin.sql\`.
4. From the backend project root, create the first platform account using CLI:
   \`\`\`sh
   php bin/create-platform-admin.php --name="Platform Owner" --email="owner@example.com"
   \`\`\`
   The command prompts for a password (minimum 16 characters). The password is hashed. Do not run this command through a web URL.
5. Use HTTPS for all requests.

Fresh databases can import the updated \`database/schema.sql\`, which now includes the platform administrator tables.

## Authentication

- \`POST /api/v1/platform-admin/auth/login\`
  Body: \`{"email":"owner@example.com","password":"..."}\`
  Returns a platform-admin bearer token. Tokens expire after 8 hours.
- \`GET /api/v1/platform-admin/auth/me\`
- \`POST /api/v1/platform-admin/auth/logout\`

Send the returned token as \`Authorization: Bearer <token>\`. Login attempts are rate-limited by email/IP.

## Dashboard

- \`GET /api/v1/platform-admin/dashboard\`

Returns global tuition-centre, user, membership, student and subscription counts; collected Razorpay subscription revenue from processed \`subscription.charged\` / \`payment.captured\` ledger events; recent registrations and billing events; plan distribution; and subscriptions expiring within 14 days.

Revenue figures are based on payment events recorded in \`tenant_billing_events\`; they are not a substitute for Razorpay settlement reconciliation or accounting reports.

## Tuition centres

- \`GET /api/v1/platform-admin/tenants?page=1&per_page=25&q=&status=&plan_code=&subscription_status=\`
- \`GET /api/v1/platform-admin/tenants/{tenant_id}\`
- \`PATCH /api/v1/platform-admin/tenants/{tenant_id}\`

Allowed update fields: \`name\`, \`contact_name\`, \`contact_email\`, \`contact_phone\`, \`timezone\`, \`currency\`, \`status\`. Tenant status is \`active\`, \`suspended\` or \`closed\`. Suspending/closing a centre revokes its tenant API tokens. Centre deletion is deliberately not exposed; use soft closure to preserve billing and business records.

## Global users and tenant memberships

- \`GET /api/v1/platform-admin/users?page=1&per_page=25&q=&is_active=1\`
- \`GET /api/v1/platform-admin/users/{user_id}\`
- \`PATCH /api/v1/platform-admin/users/{user_id}\`
  Body may contain \`name\`, \`is_active\` and/or \`revoke_sessions\`.
- \`PATCH /api/v1/platform-admin/users/{user_id}/memberships/{membership_id}\`
  Body may contain \`role\`, \`status\` and/or \`permissions\`.

Membership roles: \`owner\`, \`admin\`, \`manager\`, \`teacher\`, \`accountant\`, \`staff\`. Membership status: \`invited\`, \`active\`, \`suspended\`, \`removed\`. The API prevents removal/demotion of a centre's final active owner. Disabling a global user or revoking sessions deletes the user's tenant API tokens.

## Plans

- \`GET /api/v1/platform-admin/plans?is_active=1\`
- \`POST /api/v1/platform-admin/plans\`
- \`GET /api/v1/platform-admin/plans/{plan_code}\`
- \`PATCH /api/v1/platform-admin/plans/{plan_code}\`
- \`DELETE /api/v1/platform-admin/plans/{plan_code}\`

Create/update fields: \`plan_code\`, \`name\`, \`description\`, \`monthly_price\`, \`annual_price\`, \`max_students\`, \`max_staff\`, \`feature_flags\`, \`is_active\`. Plan codes are immutable after creation. Price changes clear cached Razorpay plan IDs so future checkout creates a new provider plan; existing Razorpay subscriptions are not rewritten. A plan assigned to any centre is deactivated rather than physically deleted. Built-in \`pilot\` cannot be deleted/deactivated.

## Subscriptions

- \`GET /api/v1/platform-admin/subscriptions?page=1&per_page=25&q=&status=&plan_code=\`
- \`GET /api/v1/platform-admin/subscriptions/{tenant_id}\`
- \`PATCH /api/v1/platform-admin/subscriptions/{tenant_id}\`

Manual update body requires a \`reason\` (at least five characters). Supported fields: \`plan_code\`, \`status\`, \`billing_interval\`, \`starts_at\`, \`trial_ends_at\`, \`current_period_starts_at\`, \`current_period_ends_at\`, \`grace_ends_at\`. A gateway-managed subscription cannot have its local plan code changed while the gateway subscription is in progress. Every override is retained in subscription metadata and the platform audit log. Provider webhooks may subsequently refresh provider-controlled statuses.

## Audit log

- \`GET /api/v1/platform-admin/audit-logs?page=1&per_page=25&admin_id=&entity_type=&action=\`

Sensitive platform operations and platform-admin sign-in/out activity are recorded with the admin identity, timestamp, IP address, user agent and before/after data where relevant.

## Platform admin roles

The CLI supports \`super_admin\`, \`finance_admin\`, \`operations_admin\`, \`support_admin\` and \`viewer\`. Default permissions are enforced server-side. To create an additional least-privilege platform administrator, run the CLI with \`--role=finance_admin\`, \`--role=operations_admin\`, \`--role=support_admin\` or \`--role=viewer\`.

No public platform-admin registration endpoint exists.

 
## Tuition-centre academic and fee inspection

The web Super Admin portal exposes tenant-scoped read-only inspection pages under the tuition-centre profile:
- `/platform-admin/tenants/{tenant_id}/students` — searchable and paginated student directory; optional `status=active|inactive|all`.
- `/platform-admin/tenants/{tenant_id}/students/{student_id}` — student profile, parent/family account, siblings, total recorded fee paid and payment history.
- `/platform-admin/tenants/{tenant_id}/batches` — batch, subject, schedule, assigned teacher and active student count.
- `/platform-admin/tenants/{tenant_id}/teachers` — teacher directory, subject, phone, assigned batches and active student count.
- `/platform-admin/tenants/{tenant_id}/fees` — paginated fee ledger; optional `q` and `month=YYYY-MM` filters with collection totals.

All pages require the Super Admin `tenants.read` permission and constrain academic and fee queries by tenant ID. Student fee transactions belong to the family account in the database; student profile payment history therefore shows the full family-account ledger without multiplying payment records for siblings. These screens are read-only and do not alter centre data.
