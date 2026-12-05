-- UCC Tuition Manager: commercial multi-tenant foundation
-- Version: 20261205_001
-- Target: MySQL 8.0+ / compatible MariaDB (InnoDB, JSON support)
-- Safe for an existing UCC database: additive changes only; no data/table drops.
-- Take a full database backup before running this script in phpMyAdmin.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS tenants (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(160) NOT NULL,
 slug VARCHAR(100) NOT NULL,
 contact_name VARCHAR(160) NULL,
 contact_email VARCHAR(190) NULL,
 contact_phone VARCHAR(30) NULL,
 timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
 currency CHAR(3) NOT NULL DEFAULT 'INR',
 status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
 metadata JSON NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tenants_slug(slug),
 KEY idx_tenants_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO tenants (id,name,slug,timezone,currency,status)
VALUES (1,'Unique Coaching Classes','unique-coaching-classes','Asia/Kolkata','INR','active')
ON DUPLICATE KEY UPDATE id=VALUES(id);

CREATE TABLE IF NOT EXISTS tenant_plans (
 plan_code VARCHAR(40) NOT NULL PRIMARY KEY,
 name VARCHAR(100) NOT NULL,
 description VARCHAR(500) NULL,
 monthly_price DECIMAL(12,2) NULL,
 annual_price DECIMAL(12,2) NULL,
 max_students INT UNSIGNED NULL,
 max_staff INT UNSIGNED NULL,
 feature_flags JSON NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO tenant_plans(plan_code,name,description,monthly_price,annual_price,max_students,max_staff,feature_flags,is_active)
VALUES ('pilot','Pilot','Initial commercial rollout plan; limits and pricing can be configured before launch',NULL,NULL,NULL,NULL,JSON_OBJECT(),1)
ON DUPLICATE KEY UPDATE plan_code=VALUES(plan_code);

CREATE TABLE IF NOT EXISTS tenant_memberships (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 role ENUM('owner','admin','manager','teacher','accountant','staff') NOT NULL DEFAULT 'staff',
 status ENUM('invited','active','suspended','removed') NOT NULL DEFAULT 'active',
 is_default TINYINT(1) NOT NULL DEFAULT 0,
 permissions JSON NULL,
 invited_by BIGINT UNSIGNED NULL,
 joined_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tenant_membership(tenant_id,user_id),
 KEY idx_membership_user_status(user_id,status),
 KEY idx_membership_tenant_role(tenant_id,role),
 CONSTRAINT fk_membership_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_membership_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_subscriptions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 plan_code VARCHAR(40) NOT NULL DEFAULT 'pilot',
 status ENUM('trial','active','past_due','suspended','cancelled','expired') NOT NULL DEFAULT 'trial',
 billing_interval ENUM('monthly','annual','custom') NOT NULL DEFAULT 'custom',
 starts_at DATETIME NULL,
 trial_ends_at DATETIME NULL,
 current_period_starts_at DATETIME NULL,
 current_period_ends_at DATETIME NULL,
 cancelled_at DATETIME NULL,
 external_customer_id VARCHAR(190) NULL,
 external_subscription_id VARCHAR(190) NULL,
 metadata JSON NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_subscription_tenant(tenant_id),
 KEY idx_subscription_status_period(status,current_period_ends_at),
 CONSTRAINT fk_subscription_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_subscription_plan FOREIGN KEY(plan_code) REFERENCES tenant_plans(plan_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_settings (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 setting_key VARCHAR(100) NOT NULL,
 setting_value JSON NOT NULL,
 updated_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tenant_setting(tenant_id,setting_key),
 CONSTRAINT fk_tenant_settings_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_tenant_settings_user FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_id_sequences (
 resource_name VARCHAR(60) NOT NULL PRIMARY KEY,
 next_id BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add tenant ownership columns to all existing tenant-owned business data.
-- Dynamic metadata checks make the script safe to re-run if phpMyAdmin times out.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teachers' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE teachers ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batches' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE batches ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE students ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_children' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE student_children ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payments' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE fee_payments ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enquiries' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE enquiries ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_sessions' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE attendance_sessions ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_records' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE attendance_records ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expenses' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE expenses ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='action_logs' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE action_logs ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE firestore_document_archive ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='migration_runs' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE migration_runs ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Existing API tokens are assigned to the default tenant and linked to a membership.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_tokens' AND COLUMN_NAME='tenant_id')=0,'ALTER TABLE api_tokens ADD COLUMN tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_tokens' AND COLUMN_NAME='membership_id')=0,'ALTER TABLE api_tokens ADD COLUMN membership_id BIGINT UNSIGNED NULL','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Legacy UCC rows stay in tenant #1. Existing users become members of that tenant.
UPDATE teachers SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE batches SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE students SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE student_children SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE fee_payments SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE enquiries SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE attendance_sessions SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE attendance_records SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE expenses SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE action_logs SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE firestore_document_archive SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;
UPDATE migration_runs SET tenant_id=1 WHERE tenant_id IS NULL OR tenant_id=0;

INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,joined_at)
SELECT 1,u.id,CASE WHEN u.role='admin' THEN 'owner' ELSE 'staff' END,'active',1,UTC_TIMESTAMP()
FROM users u
ON DUPLICATE KEY UPDATE
 role=IF(tenant_memberships.role='owner','owner',tenant_memberships.role),
 status='active';

UPDATE api_tokens tok
JOIN tenant_memberships m ON m.user_id=tok.user_id AND m.tenant_id=tok.tenant_id
SET tok.membership_id=m.id
WHERE tok.membership_id IS NULL;

-- Fee adjustments are part of the existing Flutter business model and need a first-class table.
CREATE TABLE IF NOT EXISTS fee_adjustments (
 id BIGINT NOT NULL PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
 student_id BIGINT NOT NULL,
 fee_month DATE NOT NULL,
 adjusted_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
 reason VARCHAR(500) NOT NULL DEFAULT '',
 raw_data JSON NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_fee_adjustment_month(tenant_id,student_id,fee_month),
 KEY idx_fee_adjustments_tenant_month(tenant_id,fee_month),
 CONSTRAINT fk_fee_adjustment_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO tenant_subscriptions(tenant_id,plan_code,status,billing_interval,starts_at)
VALUES(1,'pilot','active','custom',UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE tenant_id=VALUES(tenant_id);

-- Tenant indexes make the new isolation predicates efficient.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teachers' AND INDEX_NAME='idx_teachers_tenant')=0,'ALTER TABLE teachers ADD KEY idx_teachers_tenant(tenant_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batches' AND INDEX_NAME='idx_batches_tenant')=0,'ALTER TABLE batches ADD KEY idx_batches_tenant(tenant_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND INDEX_NAME='idx_students_tenant')=0,'ALTER TABLE students ADD KEY idx_students_tenant(tenant_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_children' AND INDEX_NAME='idx_children_tenant')=0,'ALTER TABLE student_children ADD KEY idx_children_tenant(tenant_id,family_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payments' AND INDEX_NAME='idx_fees_tenant_month')=0,'ALTER TABLE fee_payments ADD KEY idx_fees_tenant_month(tenant_id,fee_month)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enquiries' AND INDEX_NAME='idx_enquiries_tenant')=0,'ALTER TABLE enquiries ADD KEY idx_enquiries_tenant(tenant_id,created_at)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_sessions' AND INDEX_NAME='idx_attendance_tenant')=0,'ALTER TABLE attendance_sessions ADD KEY idx_attendance_tenant(tenant_id,session_date)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_records' AND INDEX_NAME='idx_attendance_records_tenant')=0,'ALTER TABLE attendance_records ADD KEY idx_attendance_records_tenant(tenant_id,session_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expenses' AND INDEX_NAME='idx_expenses_tenant_date')=0,'ALTER TABLE expenses ADD KEY idx_expenses_tenant_date(tenant_id,expense_date)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='action_logs' AND INDEX_NAME='idx_action_logs_tenant_date')=0,'ALTER TABLE action_logs ADD KEY idx_action_logs_tenant_date(tenant_id,log_date)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_tokens' AND INDEX_NAME='idx_api_tokens_tenant')=0,'ALTER TABLE api_tokens ADD KEY idx_api_tokens_tenant(tenant_id,membership_id)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Seed global integer ID allocators above current IDs. Global IDs remain unique across tenants.
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'teachers',COALESCE(MAX(id),0)+1 FROM teachers
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'batches',COALESCE(MAX(id),0)+1 FROM batches
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'students',COALESCE(MAX(id),0)+1 FROM students
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'student_children',GREATEST(COALESCE((SELECT MAX(id) FROM student_children),0),COALESCE((SELECT MAX(id) FROM students),0))+1 FROM dual
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'fee_payments',COALESCE(MAX(id),0)+1 FROM fee_payments
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'fee_adjustments',COALESCE(MAX(id),0)+1 FROM fee_adjustments
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'enquiries',COALESCE(MAX(id),0)+1 FROM enquiries
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'expenses',COALESCE(MAX(id),0)+1 FROM expenses
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));
INSERT INTO tenant_id_sequences(resource_name,next_id) SELECT 'action_logs',COALESCE(MAX(id),0)+1 FROM action_logs
ON DUPLICATE KEY UPDATE next_id=GREATEST(next_id,VALUES(next_id));

CREATE TABLE IF NOT EXISTS schema_migrations (
 version VARCHAR(80) NOT NULL PRIMARY KEY,
 applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Migration version is recorded only after all tables, data updates, indexes and constraints finish.

-- Referential integrity: every tenant-owned row must point to a valid tuition centre.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teachers' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE teachers ADD CONSTRAINT fk_teachers_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batches' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE batches ADD CONSTRAINT fk_batches_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE students ADD CONSTRAINT fk_students_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_children' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE student_children ADD CONSTRAINT fk_student_children_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payments' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE fee_payments ADD CONSTRAINT fk_fee_payments_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enquiries' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE enquiries ADD CONSTRAINT fk_enquiries_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_sessions' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE attendance_sessions ADD CONSTRAINT fk_attendance_sessions_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_records' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE attendance_records ADD CONSTRAINT fk_attendance_records_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expenses' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE expenses ADD CONSTRAINT fk_expenses_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='action_logs' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE action_logs ADD CONSTRAINT fk_action_logs_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE firestore_document_archive ADD CONSTRAINT fk_firestore_document_archive_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='migration_runs' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE migration_runs ADD CONSTRAINT fk_migration_runs_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_adjustments' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE fee_adjustments ADD CONSTRAINT fk_fee_adjustments_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_tokens' AND COLUMN_NAME='tenant_id' AND REFERENCED_TABLE_NAME='tenants')=0,'ALTER TABLE api_tokens ADD CONSTRAINT fk_api_tokens_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Firestore document paths may repeat across centres, so archive uniqueness includes tenant_id.
SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND INDEX_NAME='uq_archive_tenant_doc')=0
 AND
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND INDEX_NAME='uq_archive_doc')>0,
 'ALTER TABLE firestore_document_archive DROP INDEX uq_archive_doc, ADD UNIQUE KEY uq_archive_tenant_doc(tenant_id,collection_path(220),document_id,parent_document_path(100))',
 IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND INDEX_NAME='uq_archive_tenant_doc')=0,
  'ALTER TABLE firestore_document_archive ADD UNIQUE KEY uq_archive_tenant_doc(tenant_id,collection_path(180),document_id,parent_document_path(80))',
  'SELECT 1'
 )
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Token membership must belong to the same tenant. Null memberships are retained
-- only for unusual historic rows that could not be mapped; auth rejects those tokens.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_tokens' AND COLUMN_NAME='membership_id' AND REFERENCED_TABLE_NAME='tenant_memberships')=0,'ALTER TABLE api_tokens ADD CONSTRAINT fk_api_tokens_membership FOREIGN KEY(membership_id) REFERENCES tenant_memberships(id) ON DELETE CASCADE','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Indexes for the long-tail tenant-owned migration/archive tables.
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='firestore_document_archive' AND INDEX_NAME='idx_firestore_archive_tenant')=0,'ALTER TABLE firestore_document_archive ADD KEY idx_firestore_archive_tenant(tenant_id,collection_path(100))','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
SET @ucc_sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='migration_runs' AND INDEX_NAME='idx_migration_runs_tenant')=0,'ALTER TABLE migration_runs ADD KEY idx_migration_runs_tenant(tenant_id,started_at)','SELECT 1');
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

-- Verification queries (run separately after the script if desired):
-- SELECT id,name,slug,status FROM tenants;
-- SELECT tenant_id,COUNT(*) AS student_families FROM students GROUP BY tenant_id;
-- SELECT t.name,COUNT(m.id) AS users FROM tenants t LEFT JOIN tenant_memberships m ON m.tenant_id=t.id GROUP BY t.id;
-- SELECT * FROM tenant_id_sequences ORDER BY resource_name;

-- Record completion last; a visible marker means the full migration reached its end.
INSERT IGNORE INTO schema_migrations(version) VALUES('20261205_001_commercial_multitenancy');
