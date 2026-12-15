# Commercial Backend — Phase 1 & Phase 2

**Status:** Implemented on main  
**Migration:** database/migrations/20261205_001_commercial_multitenancy.sql  
**Fresh-install schema:** database/schema.sql

## Phase 1 — PHP API foundation

- Kept the existing versioned PHP REST API under /api/v1.
- Standardized API success envelopes as {"ok":true,"data":...}.
- Standardized API failures as {"ok":false,"error":{"code":"...","message":"..."}}.
- Validation/runtime errors on API requests return 422; database/internal errors return a generic 500 response and are logged server-side.
- Added tenant-aware bearer authentication. API tokens are tied to a tenant and a tenant membership, not merely to a global user.
- Added /auth/tenants to list a signed-in user's active tuition-centre memberships.
- Added /auth/switch-tenant to issue a token for a different centre the user belongs to and revoke the previous token.
- Added tenant details, subscription and member endpoints.
- Added the missing fee-adjustments resource and Attendance list, detail, create, update and delete API routes.
- Added a MySQL-backed sequence allocator that serializes ID allocation per resource and re-checks existing IDs. This accommodates legacy/imported IDs and avoids relying only on MAX(id)+1.
- At the time Phase 1/2 was delivered, the existing Flutter screens had not yet been connected. The subsequent commercial client integration is tracked separately in `TutionApp:commercialize-ucc`; the Flutter `main` branch is intentionally kept separate.

## Phase 2 — Multi-tenant foundation

- Added tenants and tenant_memberships.
- Added configurable roles: owner, admin, manager, teacher, accountant and staff.
- Added centralized role permission policy and applied it to API and web routes/navigation.
- Added tenant subscription and plan metadata tables. Initial plan pricing/limits are intentionally unset; no commercial price has been assumed.
- Added tenant settings and shared ID sequence tables.
- Added tenant_id to current business tables, backfilled existing UCC data to tenant ID 1, and added tenant foreign keys / indexes.
- Added tenant-scoped read, write, delete, report, attendance, relationship and aggregate queries.
- Cross-tenant references are rejected for student/batch/teacher/payment/attendance relationships.
- Added fee_adjustments as a first-class table and applied selected-month adjustments to dashboard, analytics and reminder calculations.

### Default existing centre

The migration creates:

| Field | Value |
|---|---|
| Tenant ID | 1 |
| Name | Unique Coaching Classes |
| Slug | unique-coaching-classes |
| Time zone | Asia/Kolkata |
| Currency | INR |

Existing records in the current UCC database remain assigned to tenant 1. Existing users are given memberships in that tenant; existing admin users are mapped to owner membership. Existing API tokens are linked to the corresponding membership where possible.

## Apply migration to an existing database with phpMyAdmin

> Take a full backup/export before any production schema change. Run this against the exact existing UCC database, not a new/empty database.

1. Open phpMyAdmin and select the existing UCC MySQL database.
2. Use Export to download a full SQL backup and store it outside the public web folder.
3. Open the Import tab and select database/migrations/20261205_001_commercial_multitenancy.sql from this repository; alternatively, download the SQL file and upload it into phpMyAdmin.
4. Keep the import format as SQL and execute the import.
5. Wait for phpMyAdmin to report completion. The migration is additive and guarded so it can be re-run after a partial timeout. It does not drop existing tables or existing rows.
6. Verify the default tenant and the record backfill with the queries below.

### Verification SQL

~~~sql
SELECT id, name, slug, status
FROM tenants
ORDER BY id;

SELECT tenant_id, COUNT(*) AS family_count
FROM students
GROUP BY tenant_id;

SELECT t.id, t.name, COUNT(m.id) AS member_count
FROM tenants t
LEFT JOIN tenant_memberships m ON m.tenant_id = t.id
GROUP BY t.id, t.name
ORDER BY t.id;

SELECT version, applied_at
FROM schema_migrations
WHERE version = '20261205_001_commercial_multitenancy';

SELECT resource_name, next_id
FROM tenant_id_sequences
ORDER BY resource_name;
~~~

Expected for the current single-centre UCC database: one default tenant with ID 1, and existing student/family data assigned to tenant 1. Do not manually change tenant IDs after migration.

### Deployment order

1. Back up the existing database.
2. Run the migration SQL.
3. Deploy the PHP code from main.
4. Confirm /api/v1/health reports database connected.
5. Sign in through the existing admin account. If an admin membership needs to be repaired or an admin account needs to be created, use the CLI command below.
6. Test tenant-scoped list/detail/create/update, fee adjustments, attendance and reports before connecting the Flutter app.

The SQL file has been pushed to GitHub; it has not been executed against your hosting database. You must run it in phpMyAdmin.

## Fresh database installation

For a brand-new empty database, run database/schema.sql once. That file contains the base tables and the commercial tenant extension. Do not run the fresh-install schema over a live production database as a substitute for the additive migration.

## Create another tuition centre

Run this only from cPanel Terminal/SSH or another trusted CLI, never through a browser:

~~~sh
php bin/create-tenant.php \
  --name="ABC Coaching Centre" \
  --slug="abc-coaching-centre" \
  --owner-name="Centre Owner" \
  --owner-email="owner@example.com"
~~~

If the email already belongs to a user, the CLI adds an owner membership to that user. Otherwise it prompts for a new password (minimum 12 characters). A trial pilot subscription is created. Configure final plan price, student/staff limits, trial policy and billing provider before selling subscriptions.

## API reference additions

Base: /api/v1

| Method | Route | Permission / purpose |
|---|---|---|
| POST | /auth/login | Login; optional tenant_id |
| GET | /auth/me | Current user and selected centre |
| GET | /auth/tenants | Centres available to current user |
| POST | /auth/switch-tenant | Switch to an existing membership; request {"tenant_id":2} |
| POST | /auth/logout | Revoke current bearer token |
| GET | /tenant | Current centre details |
| PUT | /tenant | Update centre contact/settings fields |
| GET | /tenant/subscription | Current plan/subscription metadata |
| GET | /tenant/members | Centre members |
| GET | /fee-adjustments | Monthly fee adjustment list |
| POST / PUT / DELETE | /fee-adjustments[/{id}] | Create/update/delete monthly adjustment |
| GET | /attendance | Attendance session list with filters |
| GET | /attendance/{session_id} | Attendance session detail |
| POST | /attendance | Create attendance session |
| PUT | /attendance/{session_id} | Update attendance session |
| DELETE | /attendance/{session_id} | Delete attendance session |

All protected API routes require Authorization: Bearer <token>. All resource queries derive tenant_id from the validated token membership; a client-supplied tenant_id is never used to select records in ordinary CRUD calls.

## Important limitations / next phase

- The commercial Flutter branch is now being migrated separately to PHP-only runtime operation; the original Flutter `main` branch is not part of that change.
- API clients can list and switch tenant memberships. The commercial Flutter branch now includes a tenant-switch action; effective permission overrides are returned from `/auth/me` for matching client-side navigation.
- Phase 1/2 originally added subscription metadata and plan tables. Razorpay checkout/webhook integration and plan provisioning enforcement were delivered in later phases; advanced self-service plan changes and invoicing remain separate work.
- Role permissions are implemented as a backend policy baseline; detailed per-screen/per-action business policies may be refined before opening access to external centres.
- Firestore export/import remains a point-in-time snapshot workflow, not live sync. Retain the source project and a final export for rollback/reconciliation; the commercial Flutter runtime must not read or write Firestore.
