# UCC Commercial — Phase 3 & Phase 4 Delivery Notes

## Phase 3 — Flutter to PHP API migration

Flutter repository: [TutionApp](https://github.com/vijay7503637339/TutionApp)

Added in the Flutter repository:
- HTTP API client with GET/POST/PUT/DELETE and JSON envelope validation.
- Bearer token support.
- Typed API exception and login session models.
- Secure bearer token persistence via flutter_secure_storage.
- API base URL configuration via UCC_API_BASE_URL dart-define.
- http and flutter_secure_storage dependencies.

Flutter API base URL:
\`\`\`sh
flutter run --dart-define=UCC_API_BASE_URL=https://YOUR-DOMAIN/
\`\`\`

**Migration status must be understood accurately:** the current Flutter runtime still starts Firebase Auth and Firestore. Existing model factories and repository/ViewModel contracts are Firestore-specific, and the existing login/register UI expects Firebase User/authStateChanges. The REST transport and secure session layer are committed, but the domain model adapters, full REST TuitionRepository, PHP auth UI wiring, feature-by-feature regression tests and Firebase removal are not yet complete. Keep Firebase enabled until those steps pass; do not call this a completed cutover.

## Phase 4 — Tenant onboarding and plan enforcement

PHP repository: [UCC-tution-web](https://github.com/vijay7503637339/UCC-tution-web)

Implemented:
- Staff invitation records with SHA-256 token hashes, 7-day expiry and single-use acceptance.
- Existing account acceptance requires the signed-in account email to match the invitation.
- New invited staff can register through a one-time invitation token; password minimum is 12 characters.
- Roles are constrained to admin, manager, teacher, accountant and staff (owner role cannot be assigned by invitation).
- Invitations can be listed and revoked by owner/admin.
- Staff capacity checked on invitation and again at acceptance.
- Active child profile count (including legacy family records without child rows) is checked against max_students before new family admission.
- Subscription status/period/trial expiry is checked before new admissions and staff invitations.
- Billing event ledger is ready for idempotent provider event records.

### API routes

| Method | Route | Purpose |
|---|---|---|
| POST | /api/v1/tenant/invitations | Owner/admin creates staff invitation |
| GET | /api/v1/tenant/invitations | List current tenant invitations |
| POST | /api/v1/tenant/invitations/{id}/revoke | Revoke pending invitation |
| POST | /api/v1/auth/invitations/accept | New invited user registers using token, name and password |
| POST | /api/v1/tenant/invitations/accept | Existing account accepts invitation after login |

Create invitation body:
\`\`\`json
{"email":"staff@example.com","role":"teacher"}
\`\`\`

New staff registration body:
\`\`\`json
{"token":"64-character-one-time-token","name":"Staff Name","password":"at-least-12-characters"}
\`\`\`

The invitation API returns the one-time token to the authorized owner/admin. It does not send email or WhatsApp automatically because no outbound email provider or WhatsApp Business sender has been configured.

### SQL migration for existing PHP database

1. Back up the production database.
2. Apply Phase 1/2 migration first if not already applied.
3. Apply [20261205_002_commercial_phase4.sql](../database/migrations/20261205_002_commercial_phase4.sql) in phpMyAdmin.
4. Deploy the updated PHP code.
5. Test invitation create, new-account accept, existing-account accept, revoke, student limit and staff limit using a non-production centre.

Fresh database: database/schema.sql now includes the Phase 4 tables.

### Payment gateway boundary

This phase adds subscription state checks, plan quotas and billing-event storage, but does not activate recurring payment collection. Payment provider selection, merchant credentials, webhook signing secret, plan prices, GST/invoice rules and refund/cancellation policy are not present in the repository configuration. Do not enable paid self-service subscriptions until those are selected and implemented. No pricing or provider credentials have been assumed.
