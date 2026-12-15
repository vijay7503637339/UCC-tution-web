-- UCC Commercial: persist owner mobile numbers on user accounts.
-- Safe to run on existing installations; does not modify existing user data.
SET NAMES utf8mb4;
SET @ucc_sql = IF(
 (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='phone')=0,
 'ALTER TABLE users ADD COLUMN phone VARCHAR(30) NULL AFTER name',
 'SELECT 1'
);
PREPARE ucc_stmt FROM @ucc_sql; EXECUTE ucc_stmt; DEALLOCATE PREPARE ucc_stmt;
INSERT IGNORE INTO schema_migrations(version) VALUES('20261215_006_owner_mobile_number');
