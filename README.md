# UCC Tuition Manager Web

Independent PHP + MySQL web administration panel and REST API for Unique Coaching Classes.

## Important separation

- The Flutter production/source branch **main** remains separate from the commercial client branch.
- The commercial Flutter client lives in **vijay7503637339/TutionApp**, branch **commercialize-ucc**. That branch is being migrated to PHP/MySQL as its single runtime data source and requires `UCC_API_BASE_URL`; it does not use a Firebase runtime fallback.
- This repository provides the shared PHP/MySQL REST API and web administration panel.
- The Firestore importer is an optional, operator-triggered, one-time snapshot migration utility only. It is not a live sync, dual write, or runtime dependency.

## Included modules

- Dashboard with month selector, admissions, fee collection, pending and overdue summaries, expenses and net receipts.
- Student / family profiles with child profiles, class, guardian, batch, teacher, fee settings and transaction history.
- Batch and teacher management.
- Fee transactions, partial payments and fee-month allocation.
- Attendance registers per batch and date, with present / absent / leave statuses and history.
- Enquiries and conversion to student admissions.
- Expense tracking and activity logs.
- Fee reminders with pre-filled WhatsApp drafts (manual review and Send required).
- Fee analysis assistant with deterministic MySQL calculations (not an external LLM integration).
- CSV fee transaction export.
- Versioned REST API (/api/v1) with tenant-aware token authentication and role permissions.
- Multi-tenant foundation: tuition centres, memberships, roles, subscription/plan metadata, tenant settings and tenant-scoped data isolation.
- Monthly fee adjustments stored in MySQL and included in dashboard, analytics and reminder calculations.
- Firestore recursive JSONL snapshot export, MySQL import and count verification utilities.

## Requirements

- PHP 8.2 or newer.
- PDO and PDO MySQL extensions.
- MySQL 8.0+ or compatible MariaDB with InnoDB and JSON column support.
- HTTPS in production.
- Python 3.10+ and access to the new MySQL database only when running the optional migration importer on your Mac.

## Local setup

1. Create a fresh empty MySQL database for this web project.
2. Copy .env.example to .env and fill in the MySQL connection values. Never commit .env.
3. Import database/schema.sql into that new database.
4. Create the first admin from the project root:

   ~~~sh
   php bin/create-admin.php --name="UCC Admin" --email="admin@example.com"
   ~~~

   The script prompts for a password (minimum 12 characters). There is no public registration route.
5. Set the web document root to the project's public/ directory.
6. Enable HTTPS, then open /login.

For local development:

~~~sh
cp .env.example .env
# edit .env
mysql -u YOUR_USER -p YOUR_DATABASE < database/schema.sql
php bin/create-admin.php --name="UCC Admin" --email="admin@example.com"
php -S 127.0.0.1:8000 -t public public/index.php
~~~

## cPanel / MilesWeb deployment

1. Create a separate database and database user in cPanel. Grant only that database the required privileges.
2. Upload the repository outside the public web directory where possible.
3. Configure the domain/subdomain document root to project/public/, not the project root.
4. Copy .env.example to .env in the project root and set the actual cPanel database name, username, password and host. Set APP_URL to the full public URL, including any subfolder (for example https://example.com/ucc). The application derives its base path from APP_URL. Optionally set APP_BASE_PATH=/ucc to override it.
5. Import database/schema.sql using phpMyAdmin.
6. Use cPanel Terminal / SSH (if enabled) to run the CLI admin creation command. Do not expose the bin/ directory over HTTP.
7. Confirm /ucc/api/v1/health returns JSON and /ucc/login displays the sign-in page when deployed under /ucc. For a root deployment, omit the /ucc prefix.
8. Keep PHP error display disabled in production and use HTTPS.

If running the importer from your Mac, the hosting account must allow MySQL connections from your current public IP (or use an approved SSH tunnel). Do not open MySQL to all IPs. If remote MySQL is unavailable, deploy a controlled importer on the server instead; do not put database credentials into browser JavaScript.

## Firestore snapshot migration

This step is optional and separate from normal web operation.

1. On your Mac, create a Python virtual environment in the project directory.
2. Install migration packages:

   ~~~sh
   python3 -m venv .venv
   source .venv/bin/activate
   pip install -r migration/requirements.txt
   ~~~

3. Download a Firebase service account key with read-only Firestore access. Keep it outside the repository and set:

   ~~~sh
   export GOOGLE_APPLICATION_CREDENTIALS="$HOME/.config/ucc-migration/firebase-admin.json"
   export FIREBASE_PROJECT_ID="your-firebase-project-id"
   ~~~

4. Export every root collection and nested subcollection to a local JSONL snapshot:

   ~~~sh
   python migration/export_firestore.py --include-collections students fees batches teachers attendance enquiries expenses
   ~~~

This exports the seven collections already used by the UCC migration. Large actionLogs and unrelated root collections are excluded; nested subcollections under the selected roots are still exported.

5. Preview document counts without database writes:

   ~~~sh
   python migration/import_mysql.py migration/exports/FIRESTORE_EXPORT.jsonl --dry-run
   ~~~

6. For a **first import into a fresh database**, verify that .env points to that new web MySQL database and run:

   ~~~sh
   python migration/import_mysql.py migration/exports/FIRESTORE_EXPORT.jsonl
   ~~~

   For an **incremental import into an already populated database** (add only new Firestore IDs and leave existing rows untouched), run:

   ~~~sh
   python migration/import_mysql.py migration/exports/FIRESTORE_EXPORT.jsonl --only-new
   ~~~

   In --only-new mode, duplicate IDs/unique keys are skipped instead of updated. Existing attendance sessions and their attendance rows are preserved. If an existing family/student document now contains additional child profiles, previously unseen child IDs can still be inserted. The command output reports inserted and skipped-existing row counts by table. Do not omit --only-new when the requirement is strictly new records only.

7. Compare the source snapshot counts with MySQL after import:

   ~~~sh
   python migration/verify_migration.py migration/exports/FIRESTORE_EXPORT.jsonl
   ~~~

The exporter is read-only. The importer preserves original Firestore document IDs, imports the app's known collections into typed tables, and archives root and nested documents in firestore_document_archive. Run the importer only after the SQL schema is installed and a full backup is available. The --dry-run option parses/counts the snapshot only; it does not connect to MySQL or calculate duplicate IDs.

**Important:** a JSONL export is a point-in-time snapshot, not a live mirror. New source changes made after export are not copied to MySQL. Retain the source Firebase project and a final read-only export only for migration reconciliation/rollback until sign-off. The commercial Flutter runtime on `TutionApp:commercialize-ucc` does not read or write Firebase.

## REST API

Base path: /api/v1

- GET /health – service and DB status.
- POST /auth/login – email/password; returns a bearer token.
- GET /auth/me, GET /auth/tenants, POST /auth/switch-tenant and POST /auth/logout.
- GET /tenant, PUT /tenant, GET /tenant/subscription and GET /tenant/members.
- GET /dashboard?month=YYYY-MM.
- GET /analytics?month=YYYY-MM.
- GET /reminders?month=YYYY-MM.
- GET /reports/fees?month=YYYY-MM.
- CRUD endpoints for students, batches, teachers, fees, fee-adjustments, enquiries, expenses and action-logs.
- Attendance: GET /attendance, GET /attendance/students?batch_id=ID, POST /attendance, GET/PUT/DELETE /attendance/{session_id}.

Protected routes require Authorization: Bearer <token>. JSON keys use snake_case. Example:

~~~sh
curl -X POST https://YOUR-DOMAIN/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"YOUR_PASSWORD"}'
~~~

Then pass the returned token in the Authorization header. Never store an API token in a public website script.

## Validation

GitHub Actions runs PHP syntax checks, Composer metadata validation and Python bytecode compilation on pushes to main.

## Commercialization rollout — Phase 1 & Phase 2

The PHP backend on main now includes the Phase 1 API foundation and Phase 2 tenant-isolation foundation. Full implementation notes and the phpMyAdmin checklist are in [docs/COMMERCIAL_PHASE_1_2.md](docs/COMMERCIAL_PHASE_1_2.md).

**Existing UCC database (phpMyAdmin):**

1. Export a full database backup first.
2. Select the existing UCC database in phpMyAdmin.
3. Import this additive migration: [20261205_001_commercial_multitenancy.sql](database/migrations/20261205_001_commercial_multitenancy.sql).
4. Verify the tenants row, tenant_id backfill and schema_migrations marker using the documentation.
5. Deploy PHP code after the SQL migration completes.

The migration preserves existing UCC rows under tenant ID 1 and adds the tenant/membership/subscription foundation. It does not drop existing tables or rows. It has not been executed against your hosting database as part of this GitHub change.

**New empty database:** use database/schema.sql, which includes the base schema plus the commercial extension. Do not use the fresh-install schema as a replacement for the additive migration on a live database.

**Create another tuition centre:** use bin/create-tenant.php through a trusted CLI only. Do not expose the bin directory through the web root.


## Commercial Phase 4 — staff onboarding and plan limits

Phase 4 adds secure tenant invitations and quota checks. See [docs/COMMERCIAL_PHASE_3_4.md](docs/COMMERCIAL_PHASE_3_4.md) for exact rollout and API contracts.

Existing database migration: [database/migrations/20261205_002_commercial_phase4.sql](database/migrations/20261205_002_commercial_phase4.sql). Run it in phpMyAdmin after taking a full backup and after Phase 1/2 migration is present. Fresh installs use database/schema.sql.

Routes:
- POST /api/v1/tenant/invitations — owner/admin invite
- GET /api/v1/tenant/invitations — list invitations
- POST /api/v1/tenant/invitations/{id}/revoke — revoke pending invitation
- POST /api/v1/auth/invitations/accept — new invited staff registration
- POST /api/v1/tenant/invitations/accept — existing signed-in user accepts invitation

New admissions and staff invitations enforce configured plan status and max_students/max_staff limits. No plan pricing is assumed. Payment checkout/webhooks and outbound invitation email are not enabled until provider credentials and business policies are configured.

## Security checklist

- Keep .env, Firebase service account keys, Firestore JSONL exports and SQL backups out of Git.
- Do not put backups or exports under public/.
- Use strong admin passwords and HTTPS.
- Restrict MySQL remote access to a single trusted IP or use an SSH tunnel.
- Keep APP_DEBUG=false in production.
- Retain the original Firebase project/service-account only for the approved migration and rollback window; never commit credentials or exports.
- Keep Flutter `main` untouched. Deploy the PHP-only commercial client from `TutionApp:commercialize-ucc` only after `UCC_API_BASE_URL`, required MySQL migrations, backups and reconciliation are ready.


## Commercial Phase 5 — Razorpay subscription billing

The PHP API includes the Razorpay Subscriptions backend. Apply [20261205_003_razorpay_subscriptions.sql](database/migrations/20261205_003_razorpay_subscriptions.sql) after Phase 1/2 and Phase 4 migrations, then apply [20261215_005_subscription_created_state.sql](database/migrations/20261215_005_subscription_created_state.sql) to add the pending `created` checkout state to existing databases. For a new database, import `database/schema.sql` (which already includes this state) and then apply the separate Platform Super Admin migration if that portal is required. Back up the database before migrations.

Initial monthly prices are Basic ₹299, Standard ₹599 and Premium ₹999. Annual prices and student/staff quotas remain unconfigured until approved; the API will reject an annual checkout until an annual price is set. Quotas remain nullable/configurable rather than being guessed.

Add the following values to the server-side `.env` file (never commit real credentials):

~~~dotenv
RAZORPAY_KEY_ID=rzp_test_xxxxxxxxxxxxx
RAZORPAY_KEY_SECRET=your_server_side_key_secret
RAZORPAY_WEBHOOK_SECRET=your_webhook_endpoint_secret
~~~

Enable PHP cURL and HTTPS. The backend creates Razorpay Plans on first use, caches their IDs, creates up to 10 years of recurring subscription cycles, and returns the Subscription Checkout configuration to the client. The client must pass the Checkout response to the server verification endpoint. Paid access is granted only after the server validates the subscription signature and fetches the subscription state from Razorpay.

API routes (all tenant routes require a bearer token):
- GET `/api/v1/tenant/plans` — active available tiers.
- GET `/api/v1/tenant/billing/status` — current tenant subscription summary.
- POST `/api/v1/tenant/billing/subscriptions` — body: `{"plan_code":"basic","interval":"monthly"}`; returns the `subscription_id` and Checkout options.
- POST `/api/v1/tenant/billing/verify` — body: `{"razorpay_subscription_id":"sub_...","razorpay_payment_id":"pay_...","razorpay_signature":"..."}`.
- POST `/api/v1/webhooks/razorpay` — public webhook receiver; validates `X-Razorpay-Signature` against the raw request body and deduplicates using `x-razorpay-event-id`.

Configure the webhook URL in Razorpay Dashboard as `https://YOUR-DOMAIN/api/v1/webhooks/razorpay` and subscribe at least to `subscription.activated`, `subscription.charged`, `subscription.halted`, `subscription.cancelled`, `subscription.paused`, `subscription.resumed` and `payment.failed`. Test mode must be used first. The backend currently maps failed payments to a 3-day grace period and halted/paused subscriptions to suspended access.

Important: the backend routes and verification/webhook handling are implemented, but a complete customer-facing plan selection/checkout screen in the PHP admin UI and Flutter UI is a separate frontend task. No live payment has been attempted and Razorpay credentials/webhook setup are not available in this repository change. Refunds, invoices/GST, automated plan changes and customer self-service cancellation are not included yet.


## Platform Super Admin API — Phase 6

A separate Platform Super Admin authentication boundary and global management API is available for the UCC SaaS owner. It is independent of tenant-owner login and does not use tenant membership tokens.

**Apply the migrations after commercial Phase 1/2, Phase 4 and Phase 5 migrations:**

- \`database/migrations/20261215_005_subscription_created_state.sql\` (if not already applied; enables pending checkout state).
- \`database/migrations/20261210_004_platform_admin.sql\`

Then create the first platform Super Admin using a trusted cPanel Terminal / SSH session from the project root:

\`\`\`sh
php bin/create-platform-admin.php --name="Platform Owner" --email="owner@example.com"
\`\`\`

The CLI prompts for a password of at least 16 characters. It is never exposed as a public web route. Additional platform roles can be provisioned with \`--role=finance_admin\`, \`operations_admin\`, \`support_admin\` or \`viewer\`.

Base path: \`/api/v1/platform-admin\`. Login is \`POST /auth/login\`; all other routes require the platform-admin bearer token. Main modules:

- Global dashboard: \`GET /dashboard\`
- Tuition centres: \`GET /tenants\`, \`GET /tenants/{id}\`, \`PATCH /tenants/{id}\`
- Global users: \`GET /users\`, \`GET /users/{id}\`, \`PATCH /users/{id}\`
- Centre memberships: \`PATCH /users/{user_id}/memberships/{membership_id}\`
- Plans: \`GET/POST /plans\`, \`GET/PATCH/DELETE /plans/{plan_code}\`
- Subscriptions: \`GET /subscriptions\`, \`GET/PATCH /subscriptions/{tenant_id}\`
- Audit trail: \`GET /audit-logs\`

Tenant suspension/closure revokes tenant API tokens. Global user deactivation/session revocation also revokes tokens. The last active tuition-centre owner cannot be demoted or removed. Manual subscription changes require a reason and are audited. Plan deletion is soft-deactivation when centres are assigned; the built-in Pilot plan is protected.

Full API contracts, permission roles and rollout instructions: [docs/PLATFORM_ADMIN_API.md](docs/PLATFORM_ADMIN_API.md).

This phase provides the backend APIs only. A separate Super Admin browser UI is still required to consume these endpoints.


## Platform Super Admin Web Portal

The separate browser portal uses a dedicated PHP session cookie and the platform_admins table. It does not share tenant-owner login credentials or tenant API bearer tokens.

After the Phase 6 platform-admin migration is applied and the first platform administrator is created with the CLI utility, open:

- /platform-admin/login — Super Admin web login
- /platform-admin — Platform overview dashboard after login

The portal includes global dashboard, tuition-centre management, global users and per-centre memberships, subscription plan catalogue, subscription lifecycle management and audit logs. The session cookie is HTTP-only, SameSite Strict and scoped to the configured application base path. State-changing forms use CSRF tokens. Sensitive actions are recorded in the platform audit log.

The UI is server-rendered PHP and is served by public/index.php; CSS and small navigation JavaScript are in public/assets/platform-admin.css and public/assets/platform-admin.js. No browser bearer token is stored in local storage.

The portal is a management UI for the Phase 6 APIs. A separate all-tenant payment/refund reconciliation module, support ticketing and advanced operations modules are not included in this UI release.
