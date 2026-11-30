-- Keep the imported display phone and enforce normalized uniqueness on all new writes.
ALTER TABLE SmartDine.USER_ACCOUNT
    ADD COLUMN IF NOT EXISTS login_phone VARCHAR(32) GENERATED ALWAYS AS (REGEXP_REPLACE(phone,'[^0-9]','')) VIRTUAL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_account_login_phone (login_phone);
