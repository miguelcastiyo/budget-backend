ALTER TABLE user_sessions
  ADD COLUMN recent_auth_token_hash CHAR(64) NULL AFTER last_authenticated_at,
  ADD COLUMN recent_auth_expires_at DATETIME NULL AFTER recent_auth_token_hash;

CREATE TABLE google_session_challenges (
  challenge_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  nonce_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  session_id VARCHAR(64) NULL,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  PRIMARY KEY (challenge_id),
  KEY idx_google_session_challenges_expiry (expires_at),
  CONSTRAINT fk_google_session_challenges_session
    FOREIGN KEY (session_id) REFERENCES user_sessions (session_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
