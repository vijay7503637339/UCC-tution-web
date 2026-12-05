-- UCC Commercial Phase 5: Razorpay recurring subscription billing
-- Additive migration. Take a full database backup before running.
-- Razorpay plan IDs are created lazily by the backend using server-side API keys.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_plans' AND COLUMN_NAME='razorpay_monthly_plan_id')=0,
 'ALTER TABLE tenant_plans ADD COLUMN razorpay_monthly_plan_id VARCHAR(190) NULL AFTER feature_flags','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_plans' AND COLUMN_NAME='razorpay_annual_plan_id')=0,
 'ALTER TABLE tenant_plans ADD COLUMN razorpay_annual_plan_id VARCHAR(190) NULL AFTER razorpay_monthly_plan_id','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_plans' AND COLUMN_NAME='razorpay_monthly_plan_amount')=0,
 'ALTER TABLE tenant_plans ADD COLUMN razorpay_monthly_plan_amount INT UNSIGNED NULL AFTER razorpay_annual_plan_id','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_plans' AND COLUMN_NAME='razorpay_annual_plan_amount')=0,
 'ALTER TABLE tenant_plans ADD COLUMN razorpay_annual_plan_amount INT UNSIGNED NULL AFTER razorpay_monthly_plan_amount','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_subscriptions' AND COLUMN_NAME='grace_ends_at')=0,
 'ALTER TABLE tenant_subscriptions ADD COLUMN grace_ends_at DATETIME NULL AFTER current_period_ends_at','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Accepted initial monthly prices: Basic ₹299, Standard ₹599, Premium ₹999.
-- Annual prices and plan quotas intentionally remain NULL until separately approved/configured.
INSERT INTO tenant_plans(plan_code,name,description,monthly_price,annual_price,max_students,max_staff,feature_flags,is_active)
VALUES
 ('basic','Basic','For a small tuition centre',299.00,NULL,NULL,NULL,JSON_OBJECT(),1),
 ('standard','Standard','For a growing tuition centre',599.00,NULL,NULL,NULL,JSON_OBJECT(),1),
 ('premium','Premium','For a larger tuition operation',999.00,NULL,NULL,NULL,JSON_OBJECT(),1)
ON DUPLICATE KEY UPDATE
 name=VALUES(name),
 description=VALUES(description),
 monthly_price=VALUES(monthly_price),
 is_active=1;

INSERT IGNORE INTO schema_migrations(version) VALUES('20261205_003_razorpay_subscriptions');
