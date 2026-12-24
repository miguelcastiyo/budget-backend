-- Each DDL statement commits separately. Add only the columns missing on retry.
SET @session_columns = (
  SELECT CONCAT_WS(', ',
    IF(COUNT(CASE WHEN COLUMN_NAME = 'recent_auth_token_hash' THEN 1 END) = 0,
      'ADD COLUMN recent_auth_token_hash CHAR(64) NULL AFTER last_authenticated_at', NULL),
    IF(COUNT(CASE WHEN COLUMN_NAME = 'recent_auth_expires_at' THEN 1 END) = 0,
      'ADD COLUMN recent_auth_expires_at DATETIME NULL AFTER recent_auth_token_hash', NULL)
  )
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_sessions'
);
SET @session_alter = IF(@session_columns = '', 'DO 0', CONCAT('ALTER TABLE user_sessions ', @session_columns));
PREPARE session_alter FROM @session_alter;
EXECUTE session_alter;
DEALLOCATE PREPARE session_alter;

CREATE TABLE IF NOT EXISTS google_session_challenges (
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
