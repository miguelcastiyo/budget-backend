-- encrypted_record_changes was an append-only copy of every revision of every
-- encrypted record, including the ciphertext of records the user had since
-- updated or deleted. Nothing read it: sync is served from
-- encrypted_financial_records, which keeps only each record's latest revision.
-- Dropping it stops the server retaining superseded ciphertext.

DROP TABLE IF EXISTS encrypted_record_changes;
