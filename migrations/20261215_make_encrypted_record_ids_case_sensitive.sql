-- Encrypted record IDs are part of the client's authenticated data.
-- Change comparisons and uniqueness without rewriting any stored IDs.
ALTER TABLE encrypted_financial_records
  MODIFY COLUMN record_id VARCHAR(96) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
