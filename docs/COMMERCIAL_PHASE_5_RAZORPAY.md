# Commercial Phase 5 — Razorpay Subscriptions

## Pricing configured

The initial monthly list prices are:

| Plan | Monthly price |
|---|---:|
| Basic | ₹299 |
| Standard | ₹599 |
| Premium | ₹999 |

The values are seeded by the Phase 5 SQL migration. Annual pricing and plan quotas are intentionally left NULL: do not expose an annual purchase option or enforce guessed student/staff limits. Configure those separately when the business rules are decided.

## Deployment order

1. Back up the MySQL database.
2. Confirm Phase 1/2 multi-tenant migration and Phase 4 onboarding migration have been applied.
3. Import `database/migrations/20261205_003_razorpay_subscriptions.sql` in phpMyAdmin.
4. Deploy this PHP application.
5. Enable PHP cURL and HTTPS.
6. Add the Razorpay credentials to the server-side `.env` file. Never commit real secrets or expose them to Flutter/browser code.

```dotenv
RAZORPAY_KEY_ID=rzp_test_xxxxxxxxxxxxx
RAZORPAY_KEY_SECRET=server-side-key-secret
RAZORPAY_WEBHOOK_SECRET=separate-webhook-signing-secret
```

Use Test Mode credentials first. Replace them with Live Mode credentials only after successful end-to-end tests and merchant account activation.

## API contract

All `/tenant/*` endpoints require an Authorization bearer token and the tenant permission noted below.

### List plans

`GET /api/v1/tenant/plans`

Requires `tenant.read`. Returns enabled plans with current prices and configured quotas.

### Start checkout

`POST /api/v1/tenant/billing/subscriptions`

Requires `tenant.update`.

```json
{
  "plan_code": "basic",
  "interval": "monthly"
}
```

The backend creates/caches an immutable Razorpay Plan for the selected amount, creates a Razorpay Subscription, stores its ID against the authenticated tenant, and returns:

- `key_id` / `checkout.key`
- `subscription_id` / `checkout.subscription_id`
- plan name, price, currency and interval
- prefilled account name and email

Pass those values to Razorpay Standard Checkout using `subscription_id` (a subscription checkout does not need an order ID). Do not put the Key Secret in the client.

### Verify Checkout response

`POST /api/v1/tenant/billing/verify`

Requires `tenant.update`.

```json
{
  "razorpay_subscription_id": "sub_xxxxxxxxx",
  "razorpay_payment_id": "pay_xxxxxxxxx",
  "razorpay_signature": "signature-from-checkout"
}
```

The backend checks that the subscription ID is already stored for the current tenant, verifies the Razorpay Subscriptions HMAC signature as `HMAC-SHA256(payment_id + "|" + subscription_id, key_secret)`, fetches the subscription from Razorpay and only then changes the local subscription to active.

### Read subscription status

`GET /api/v1/tenant/billing/status`

Requires `tenant.read`. Does not expose the external subscription ID.

### Webhook receiver

`POST /api/v1/webhooks/razorpay`

Configure this full HTTPS URL in Razorpay Dashboard (include the app base path if deployed in a subfolder).

The receiver:
- verifies `X-Razorpay-Signature` against the untouched raw request body using `RAZORPAY_WEBHOOK_SECRET`;
- uses `x-razorpay-event-id` for duplicate-event protection;
- uses the subscription's tenant metadata / stored subscription mapping to locate the tenant;
- stores the event in `tenant_billing_events`;
- updates subscription status and period dates based on recognised events.

Subscribe to at least:
- `subscription.activated`
- `subscription.charged`
- `subscription.halted`
- `subscription.cancelled`
- `subscription.paused`
- `subscription.resumed`
- `payment.failed`

Failed payment produces a 3-day grace period. A halted/paused subscription is suspended. A cancelled subscription retains access only until its paid period end when that date is supplied by Razorpay. The event receiver is idempotent and accepts repeated delivery without repeating state changes.

## Important implementation boundaries

- Razorpay API plan creation is lazy: the backend creates a remote plan on first checkout and caches its ID. Razorpay plans are immutable, so a changed amount creates a new remote plan ID.
- Local plan prices are INR and converted to paise for the Razorpay Plans API.
- The initial configured price values do not include an explicit GST/invoice policy. Confirm tax display and invoicing obligations before production.
- No API credentials were available during implementation; no real Razorpay request or charge has been made.
- Payment checkout endpoints and webhooks are implemented, but there is not yet a complete plan-selection/checkout page in the PHP web UI or Flutter screen. The API can be integrated by those clients next.
- Customer self-service cancellation, plan upgrades/downgrades/proration, refunds, GST invoices, payment reconciliation dashboard and notification emails are not implemented.
- Student/staff limits remain NULL until the plan policy is approved. Set `tenant_plans.max_students` and `max_staff` through a controlled admin operation after deciding the quotas.
- Do not disable Firebase in the existing Flutter app as part of this payment step. The Firebase-to-PHP data/auth cutover remains a separate phase.

## Validation checklist

1. Use Razorpay Test Mode keys and a staging tenant.
2. Create Basic, Standard and Premium subscriptions.
3. Complete the checkout authorization and verify the callback.
4. Confirm a forged signature is rejected.
5. Replay the same webhook event and confirm the second delivery is marked duplicate.
6. Send payment.failed and verify 3-day grace; then send subscription.halted and verify access is blocked.
7. Test subscription.cancelled with and without a future current_end.
8. Confirm the paid plan and period appear in `GET /api/v1/tenant/billing/status`.
9. Confirm test secrets are replaced only during the reviewed production release.
