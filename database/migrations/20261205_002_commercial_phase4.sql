-- UCC Commercial Phase 4: staff invitations and billing audit foundation
-- Additive migration; back up the database before running.
CREATE TABLE IF NOT EXISTS tenant_invitations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 email VARCHAR(190) NOT NULL,
 role ENUM('admin','manager','teacher','accountant','staff') NOT NULL DEFAULT 'staff',
 token_hash CHAR(64) NOT NULL,
 invited_by BIGINT UNSIGNED NOT NULL,
 status ENUM('pending','accepted','revoked','expired') NOT NULL DEFAULT 'pending',
 expires_at DATETIME NOT NULL,
 accepted_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invitation_token(token_hash),
 KEY idx_invitation_tenant_status(tenant_id,status,expires_at),
 KEY idx_invitation_email(email),
 CONSTRAINT fk_invitation_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_invitation_inviter FOREIGN KEY(invited_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_billing_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(40) NOT NULL,
 event_type VARCHAR(100) NOT NULL,
 provider_event_id VARCHAR(190) NULL,
 amount DECIMAL(12,2) NULL,
 currency CHAR(3) NOT NULL DEFAULT 'INR',
 status VARCHAR(40) NOT NULL DEFAULT 'received',
 payload JSON NULL,
 processed_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_billing_provider_event(provider,provider_event_id),
 KEY idx_billing_tenant_created(tenant_id,created_at),
 CONSTRAINT fk_billing_event_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations(version) VALUES('20261205_002_commercial_phase4');
