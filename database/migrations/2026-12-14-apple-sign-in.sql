-- ============================================================================
-- Sign in with Apple — database support (2026-12-14)
--
-- Additive, idempotent migration:
--   Adds 'apple' to auth_accounts.auth_provider ENUM so Apple Sign-In users
--   can be stored alongside 'local' and 'google' accounts, keyed by their
--   stable Apple `sub` in auth_accounts.provider_id (and Apple refresh/access
--   tokens stored in auth_accounts.metadata for /auth/revoke on deletion).
--
-- Run once per environment:
--   mysql -u USER -p DB_NAME < database/migrations/2026-12-14-apple-sign-in.sql
-- ============================================================================

SET @sql := (
    SELECT IF(
        COLUMN_TYPE NOT LIKE '%''apple''%',
        "ALTER TABLE auth_accounts MODIFY COLUMN auth_provider ENUM('local', 'google', 'apple') NOT NULL DEFAULT 'local'",
        'SELECT 1'
    )
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'auth_accounts'
      AND column_name = 'auth_provider'
    LIMIT 1
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
