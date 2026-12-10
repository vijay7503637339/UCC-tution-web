# UCC Super Admin Web Portal

## URLs

For an application deployed in the /ucc subfolder:
- Login: https://YOUR-DOMAIN/ucc/platform-admin/login
- Dashboard after login: https://YOUR-DOMAIN/ucc/platform-admin

For a root deployment, omit the /ucc segment. PHP derives the base path from APP_URL or APP_BASE_PATH.

## Access

After applying database/migrations/20261210_004_platform_admin.sql, create the first platform admin using cPanel Terminal or SSH from the project root:

    php bin/create-platform-admin.php --name="Platform Owner" --email="owner@example.com"

The CLI prompts for the password. No public admin-registration route exists.

## Screens

- Dashboard: global centre/user/student/subscription metrics, processed payment event revenue, plan mix, latest tenant sign-ups, recent billing events and upcoming trial/period expirations.
- Tuition Centres: search/filter/paginated list, centre profile, owners/memberships, usage, current subscription, billing events and profile/status updates.
- User Management: global account directory, enable/disable, global session revocation, per-centre role/status/permission overrides and API session metadata.
- Plan Management: create/edit plans, monthly/annual prices, quotas, JSON feature flags, visibility and safe plan removal.
- Subscription Management: filter/list, details, provider event history and controlled manual plan/status/interval/date changes requiring a reason.
- Audit Logs: administrator sign-ins and sensitive platform changes.

## Security

The UI uses a separate session name (ucc_platform_admin_session) from the tenant-owner web session. It stores only the platform admin ID server-side, reloads the enabled account from MySQL for each request, uses an HTTP-only SameSite Strict cookie, rotates the session ID after sign-in, validates CSRF tokens on POST forms and rate-limits password login. Module access and update actions check platform role permissions.

Use HTTPS in production. Keep .env and database files outside the public document root.

This is a Super Admin backend management UI. It does not yet include a global all-tenant refund/settlement reconciliation screen or support-ticket module.

 
## Tuition-centre data inspection

The Tuition Centre profile now has read-only drill-down links for:
- Student directory (active, inactive and all student profiles), searchable and paginated.
- Individual student profiles with parent/family account details, sibling/student records, academic placement, total recorded payments, payment count and fee-payment history.
- Batch directory with assigned teacher, schedule and active student count.
- Teacher directory with subject, phone, assigned batch count and active student count.
- Fee payment ledger with total collected, current-month collections, fee month, payment date, method and note.

These are platform-admin, tenant-scoped read-only screens. Fee payments are linked to the family account in the current data model, so a student profile displays the payment history of that student's family account and does not duplicate payment rows across siblings.
