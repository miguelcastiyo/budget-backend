ALTER TABLE password_reset_requests
  ADD COLUMN delivery_after DATETIME NULL AFTER used_at,
  ADD KEY idx_password_reset_delivery (status, delivery_after, id);
