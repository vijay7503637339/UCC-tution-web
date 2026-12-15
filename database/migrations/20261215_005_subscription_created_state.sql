-- UCC Commercial: allow a tenant subscription to be in pending Razorpay checkout state.
-- Required for existing databases that have already applied Phase 1/2 and Phase 5.
-- Safe to re-run. Take a database backup before applying in production.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE tenant_subscriptions
 MODIFY COLUMN status ENUM(
  'trial',
  'created',
  'active',
  'past_due',
  'suspended',
  'cancelled',
  'expired'
 ) NOT NULL DEFAULT 'trial';

INSERT IGNORE INTO schema_migrations(version)
VALUES('20261215_005_subscription_created_state');
