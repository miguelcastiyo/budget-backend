-- Existing replay rows lack the original request and cannot be backfilled.
ALTER TABLE encrypted_record_batches
  ADD COLUMN request_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER idempotency_key;
