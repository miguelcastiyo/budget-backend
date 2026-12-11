-- Passkey sign-in: discoverable WebAuthn credentials that sign a user in
-- (an add-on to password/Google; never counted as the last sign-in method).
-- Only public keys, counters and metadata are stored.

CREATE TABLE passkey_credentials (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  passkey_id VARCHAR(64) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  credential_id VARBINARY(512) NOT NULL,
  credential_record JSON NOT NULL,
  signature_counter BIGINT UNSIGNED NOT NULL DEFAULT 0,
  user_handle VARBINARY(64) NOT NULL COMMENT 'random WebAuthn user.id for this user; never derived from the user id or email',
  name VARCHAR(80) NOT NULL,
  backup_eligible TINYINT(1) NOT NULL DEFAULT 0,
  backed_up TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_passkey_id (passkey_id),
  UNIQUE KEY uq_passkey_credential_id (credential_id),
  KEY idx_passkey_user (user_id),
  CONSTRAINT fk_passkey_user FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT chk_passkey_user_handle_length CHECK (OCTET_LENGTH(user_handle) BETWEEN 16 AND 64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE passkey_challenges (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  challenge_id VARCHAR(64) NOT NULL,
  purpose ENUM('registration', 'authentication', 'reauthentication') NOT NULL,
  user_id BIGINT UNSIGNED NULL COMMENT 'NULL for sign-in: the user is unknown until the passkey answers',
  session_id VARCHAR(64) NULL,
  challenge VARBINARY(64) NOT NULL,
  options_json JSON NOT NULL,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_passkey_challenge_id (challenge_id),
  KEY idx_passkey_challenges_expiry (expires_at),
  KEY idx_passkey_challenges_user (user_id),
  CONSTRAINT fk_passkey_challenges_user FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT chk_passkey_challenge_length CHECK (OCTET_LENGTH(challenge) >= 16)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
