-- UCC API performance optimization
-- Version: 20261217_001_api_performance
-- Back up the production database before running this migration.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS tenant_dashboard_cache (
 tenant_id BIGINT UNSIGNED NOT NULL,
 cache_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 payload_json JSON NOT NULL,
 expires_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,cache_key),
 KEY idx_dashboard_cache_expiry(expires_at),
 CONSTRAINT fk_dashboard_cache_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payments' AND INDEX_NAME='idx_fees_tenant_paid_on')=0,
 'ALTER TABLE fee_payments ADD KEY idx_fees_tenant_paid_on(tenant_id,paid_on)',
 'SELECT 1'
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payments' AND INDEX_NAME='idx_fees_tenant_student_paid_on')=0,
 'ALTER TABLE fee_payments ADD KEY idx_fees_tenant_student_paid_on(tenant_id,student_id,paid_on)',
 'SELECT 1'
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND INDEX_NAME='idx_students_tenant_status_joined')=0,
 'ALTER TABLE students ADD KEY idx_students_tenant_status_joined(tenant_id,status,joined_on)',
 'SELECT 1'
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_children' AND INDEX_NAME='idx_children_tenant_family_active')=0,
 'ALTER TABLE student_children ADD KEY idx_children_tenant_family_active(tenant_id,family_id,is_active)',
 'SELECT 1'
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;

INSERT IGNORE INTO schema_migrations(version) VALUES('20261217_001_api_performance');
