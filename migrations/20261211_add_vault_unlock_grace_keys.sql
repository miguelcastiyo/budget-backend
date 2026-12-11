-- Vault unlock grace: short-lived server half of a split key that lets a
-- client reopen its Vault after a page reload without re-running Quick Unlock.

CREATE TABLE vault_unlock_grace_keys (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  grace_id VARCHAR(64) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  session_id VARCHAR(64) NOT NULL,
  device_id VARCHAR(64) NOT NULL,
  grace_key VARBINARY(32) NOT NULL COMMENT 'server half of the split unlock grace; the wrapped vault key stays on the device',
  created_at DATETIME NOT NULL,
  last_active_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vault_unlock_grace_id (grace_id),
  UNIQUE KEY uq_vault_unlock_grace_session (session_id),
  KEY idx_vault_unlock_grace_user_device (user_id, device_id),
  CONSTRAINT fk_vault_unlock_grace_user FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT fk_vault_unlock_grace_session FOREIGN KEY (session_id) REFERENCES user_sessions (session_id) ON DELETE CASCADE,
  CONSTRAINT chk_vault_unlock_grace_key_length CHECK (OCTET_LENGTH(grace_key) = 32)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
